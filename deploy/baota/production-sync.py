#!/usr/bin/python3
"""Deploy only cnmit/beijing-fitness-platform main to the dedicated ns site.
Never execute repository deployment hooks or migrations as root.
"""
import datetime
import fcntl
import hashlib
import io
import json
import os
import pathlib
import re
import shutil
import subprocess
import tarfile
import time
import urllib.request
import urllib.error

STATE = pathlib.Path('/www/server/ns-fitness')
RELEASES = pathlib.Path('/www/wwwroot/ns-releases')
CURRENT = RELEASES / 'current'
REPOSITORY = 'cnmit/beijing-fitness-platform'
PHP = '/www/server/php/84/bin/php'
DOMAIN = 'https://ns.315credit.org'
MAX_ARCHIVE = 30 * 1024 * 1024

def fetch(url, maximum=MAX_ARCHIVE):
    request = urllib.request.Request(url, headers={'User-Agent': 'ns-fitness-deployer/1.0', 'Accept': 'application/vnd.github+json'})
    with urllib.request.urlopen(request, timeout=45) as response:
        data = response.read(maximum + 1)
    if len(data) > maximum:
        raise RuntimeError('Download exceeded configured size limit')
    return data

def point_to(target):
    temporary = RELEASES / 'current.next'
    if temporary.is_symlink():
        temporary.unlink()
    elif temporary.exists():
        raise RuntimeError('Unexpected current.next path')
    temporary.symlink_to(str(target))
    os.replace(str(temporary), str(CURRENT))

def backup(old, credentials):
    when = datetime.datetime.now().strftime('%Y%m%d-%H%M%S')
    destination = pathlib.Path('/www/backup/ns-fitness') / when
    destination.mkdir(parents=True, mode=0o700)
    os.chmod(str(destination), 0o700)
    with tarfile.open(str(destination / 'code.tar.gz'), 'w:gz') as archive:
        archive.add(str(old), arcname='release')
    shutil.copy2('/www/server/panel/vhost/nginx/ns.315credit.org.conf', str(destination / 'nginx.conf'))
    with open(str(destination / 'database.sql'), 'wb') as output:
        subprocess.run(['mysqldump', '-h127.0.0.1', '-P' + credentials['FITNESS_DB_PORT'],
                        '-u' + credentials['FITNESS_DB_USER'], '--no-tablespaces',
                        '--single-transaction', '--skip-lock-tables', credentials['FITNESS_DB_NAME']],
                       env=dict(os.environ, MYSQL_PWD=credentials['FITNESS_DB_PASSWORD']),
                       stdout=output, check=True)
    hashes = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in destination.iterdir() if p.is_file()}
    (destination / 'sha256.json').write_text(json.dumps(hashes, indent=2))
    return destination

def open_health(url):
    for attempt in range(6):
        try:
            return urllib.request.urlopen(url, timeout=20)
        except (urllib.error.URLError, OSError):
            if attempt == 5:
                raise
            time.sleep(0.5)

def health(sha):
    for path in ['/', '/events.html', '/venues.html', '/guidance.html', '/coaches.html',
                 '/ranking.html', '/signup.html', '/admin/index.php', '/actions/openapi.json']:
        with open_health(DOMAIN + path) as response:
            assert response.status == 200, path
            response.read()
    with open_health(DOMAIN + '/release.json?sha=' + sha) as response:
        assert json.load(response)['sha'] == sha, 'Release marker mismatch'
    try:
        urllib.request.urlopen(DOMAIN + '/actions/categories.php', timeout=20)
    except urllib.error.HTTPError as error:
        assert error.code == 401, 'Unauthenticated API response changed'
    else:
        raise RuntimeError('API unexpectedly allowed an unauthenticated request')

def main():
    credentials = json.loads((STATE / 'credentials.json').read_text())
    assert credentials['FITNESS_DB_NAME'] == 'ns_fitness'
    assert credentials['FITNESS_DB_USER'] == 'ns_fitness_app'
    meta = json.loads(fetch('https://api.github.com/repos/' + REPOSITORY + '/git/ref/heads/main', 1000000))
    sha = meta['object']['sha']
    assert re.match(r'^[0-9a-f]{40}$', sha)
    current_meta = CURRENT / 'public/release.json'
    if current_meta.exists() and json.loads(current_meta.read_text()).get('sha') == sha:
        print('UNCHANGED ' + sha, flush=True)
        return
    target = RELEASES / sha
    if not target.exists():
        raw = fetch('https://api.github.com/repos/' + REPOSITORY + '/tarball/' + sha)
        target.mkdir(mode=0o755)
        with tarfile.open(fileobj=io.BytesIO(raw), mode='r:gz') as archive:
            total_size = 0
            for member in archive:
                total_size += member.size
                if total_size > 100 * 1024 * 1024:
                    raise RuntimeError('Expanded archive exceeded size limit')
                parts = pathlib.PurePosixPath(member.name).parts[1:]
                if not parts:
                    continue
                if any(p in ('..', '') for p in parts) or member.issym() or member.islnk():
                    raise RuntimeError('Unsafe archive member')
                relative = pathlib.PurePosixPath(*parts)
                if relative.is_absolute():
                    raise RuntimeError('Absolute archive path')
                path = target.joinpath(*parts)
                if member.isdir():
                    path.mkdir(parents=True, exist_ok=True)
                    os.chmod(str(path), 0o755)
                elif member.isfile():
                    path.parent.mkdir(parents=True, exist_ok=True)
                    content = archive.extractfile(member).read()
                    path.write_bytes(content)
                    os.chmod(str(path), 0o644)
                else:
                    raise RuntimeError('Unsupported archive member')
    old = CURRENT.resolve()
    if hashlib.sha256((old / 'db/schema.sql').read_bytes()).digest() != hashlib.sha256((target / 'db/schema.sql').read_bytes()).digest():
        raise RuntimeError('Schema changed: explicit migration review required before deployment')
    for source in target.rglob('*.php'):
        subprocess.run([PHP, '-l', str(source)], stdout=subprocess.DEVNULL, check=True)
    # Run repository code only as the web worker user, with the site's existing isolation.
    environment = dict(os.environ, **{k: v for k, v in credentials.items() if k.startswith('FITNESS_')})
    subprocess.run(['runuser', '-u', 'www', '--', PHP, '-d',
                    'open_basedir=/www/wwwroot/ns-releases:/tmp', '-r',
                    'require ' + json.dumps(str(target / 'app.php')) + '; if ((int)query("SELECT 1")->fetchColumn() !== 1) exit(1);'],
                   env=environment, check=True)
    public = target / 'public'
    (public / 'release.json').write_text(json.dumps({'sha': sha, 'repository': REPOSITORY}))
    # The schema is public integration metadata and contains no credentials.
    shutil.copy2(str(target / 'docs/chatgpt-actions.openapi.json'), str(public / 'actions/openapi.json'))
    saved = backup(old, credentials)
    try:
        point_to(target)
        subprocess.run(['systemctl', 'restart', 'ns-fitness-php.service'], check=True)
        health(sha)
    except Exception:
        point_to(old)
        subprocess.run(['systemctl', 'restart', 'ns-fitness-php.service'], check=True)
        print('ROLLED BACK to ' + str(old), flush=True)
        raise
    (STATE / 'last-deploy.json').write_text(json.dumps({
        'sha': sha, 'previous': str(old), 'backup': str(saved),
        'completed_at': datetime.datetime.now().isoformat(), 'status': 'passed'}, indent=2))
    print('DEPLOYED ' + sha + ' backup=' + str(saved), flush=True)

if __name__ == '__main__':
    with open(str(STATE / 'sync.lock'), 'w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        main()
