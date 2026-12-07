<?php
declare(strict_types=1);

function db(): PDO
{
    static $connection;
    if (!$connection) {
        $host = getenv('FITNESS_DB_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('FITNESS_DB_PORT') ?: 3306);
        $database = getenv('FITNESS_DB_NAME') ?: 'beijing_fitness';
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $database)) {
            throw new RuntimeException('Invalid database name');
        }
        $connection = new PDO(
            "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
            getenv('FITNESS_DB_USER'),
            getenv('FITNESS_DB_PASSWORD'),
            [PDO::ATTR_EMULATE_PREPARES => false]
        );
    }
    return $connection;
}

function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function textField(array $input, string $key, int $max, bool $required = true): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || !preg_match('//u', $value)) {
        throw new DomainException("字段格式错误：$key", 422);
    }
    $value = trim($value);
    if (($required && $value === '') || preg_match('/^.{0,' . $max . '}$/suD', $value) !== 1) {
        throw new DomainException("字段长度无效：$key", 422);
    }
    return $value;
}

function positiveId(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || is_bool($value)) {
        throw new DomainException('编号无效。', 422);
    }
    return $id;
}

function categories(): array
{
    return query('SELECT id, slug, label FROM categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

function article(int $id, bool $lock = false): array
{
    $row = query('SELECT * FROM articles WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])
        ->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new DomainException('找不到内容。', 404);
    }
    return $row;
}

function changeArticle(array $input, string $action, string $actor, ?int $id = null): array
{
    db()->beginTransaction();
    try {
        if ($id !== null) {
            $current = article($id, true);
            if ((int)$current['version'] !== positiveId($input['version'] ?? null)) {
                throw new DomainException('内容已更新，请刷新后重试。', 409);
            }
            if ($actor !== 'reviewer' && $current['state'] === 'published') {
                throw new DomainException('已发布内容须由后台审核员撤回后编辑。', 409);
            }
        }

        if ($action === 'save') {
            $category = positiveId($input['category_id'] ?? null);
            if (!query('SELECT id FROM categories WHERE id = ?', [$category])->fetchColumn()) {
                throw new DomainException('栏目不存在。', 422);
            }
            $kind = $input['media_kind'] ?? 'none';
            if (!in_array($kind, ['none', 'image', 'video', 'link'], true)) {
                throw new DomainException('媒体类型无效。', 422);
            }
            $url = null;
            if ($kind !== 'none') {
                $url = textField($input, 'media_url', 2048);
                if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
                    || parse_url($url, PHP_URL_USER) !== null) {
                    throw new DomainException('请使用不含登录信息的 HTTPS 地址。', 422);
                }
            }
            $params = [$category, textField($input, 'title', 180), textField($input, 'body', 12000), $kind, $url];
            if ($id === null) {
                query('INSERT INTO articles (category_id,title,body,media_kind,media_url) VALUES (?,?,?,?,?)', $params);
                $id = (int)db()->lastInsertId();
            } else {
                query("UPDATE articles SET category_id=?,title=?,body=?,media_kind=?,media_url=?,state='draft',is_demo=TRUE,version=version+1 WHERE id=?", [...$params, $id]);
            }
        } else {
            $state = match ([$action, $current['state']]) {
                ['submit', 'draft'], ['submit', 'rejected'] => 'pending',
                ['publish', 'pending'] => 'published',
                ['reject', 'pending'] => 'rejected',
                ['withdraw', 'published'] => 'draft',
                default => throw new DomainException('当前状态不支持此操作。', 409),
            };
            if ($action !== 'submit' && $actor !== 'reviewer') {
                throw new DomainException('只有后台审核员可以作出审核决定。', 403);
            }
            $demo = !($action === 'publish' && ($input['verified'] ?? '') === '1');
            query('UPDATE articles SET state=?, is_demo=?, version=version+1 WHERE id=?', [$state, (int)$demo, $id]);
        }
        $row = article($id);
        query('INSERT INTO article_audit (article_id,version,actor,action) VALUES (?,?,?,?)',
            [$id, $row['version'], $actor, $action]);
        db()->commit();
        return $row;
    } catch (Throwable $error) {
        db()->rollBack();
        throw $error;
    }
}

function settings(): array
{
    return query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
}
