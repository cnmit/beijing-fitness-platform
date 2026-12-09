<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/services.php';
require dirname(__DIR__) . '/signup-queue.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (getenv('FITNESS_QUEUE_FIXTURE') !== '1') {
    exit("Set FITNESS_QUEUE_FIXTURE=1 only for an isolated database.\n");
}
if (($argv[1] ?? '') === 'worker') {
    echo "ready\n";
    fflush(STDOUT);
    check(fgets(STDIN) === "go\n", 'concurrency barrier closed');
    echo serviceRequest(['slot_id'=>$argv[2],'applicant'=>$argv[3],'form_id'=>$argv[4]],
        'event', $argv[5], '192.0.2.1');
    exit;
}

query("INSERT INTO service_slots (kind,title,starts_at,capacity) VALUES ('event','队列验收',NOW()+INTERVAL 5 DAY,1)");
$slot = (int)db()->lastInsertId();
$browser = bin2hex(random_bytes(32));
$form = bin2hex(random_bytes(16));
$input = ['slot_id'=>$slot,'applicant'=>'验收甲','form_id'=>$form];
$workers = [];
for ($i=0; $i<6; $i++) {
    $process = proc_open([PHP_BINARY,__FILE__,'worker',$slot,'验收甲',$form,$browser], [0=>['pipe','r'],1=>['pipe','w']], $pipes);
    $workers[] = [$process,$pipes[0],$pipes[1]];
}
foreach ($workers as [,,$output]) {
    stream_set_timeout($output, 10);
    check(fgets($output) === "ready\n", 'worker did not reach the concurrency barrier');
}
foreach ($workers as [,$inputPipe]) {
    fwrite($inputPipe, "go\n");
    fclose($inputPipe);
}
$codes = [];
foreach ($workers as [$process,,$pipe]) {
    $codes[] = stream_get_contents($pipe);
    fclose($pipe);
    check(proc_close($process) === 0, 'concurrent worker failed');
}
check(count(array_unique($codes)) === 1 && strlen($codes[0]) === 48, 'concurrent receipts differ');
check((int)query('SELECT COUNT(*) FROM service_requests WHERE slot_id=?', [$slot])->fetchColumn() === 1, 'duplicate rows');
$source = '192.0.2.1';
check(serviceRequest(array_replace($input,['form_id'=>bin2hex(random_bytes(16))]),'event',$browser,$source) === $codes[0], 'refresh duplicated');
check(serviceRequest($input,'event',bin2hex(random_bytes(32)),$source) !== $codes[0], 'same name shared across browsers');
for ($i=2; $i<SIGNUP_LIMIT; $i++) {
    serviceRequest(array_replace($input,['applicant'=>'验收'.$i]),'event',$browser,$source);
}
try {
    serviceRequest(array_replace($input,['applicant'=>'超限']),'event',$browser,$source);
    throw new RuntimeException('limit missing');
} catch (DomainException $error) {
    check($error->getCode() === 429, 'wrong limit status');
}
check(serviceRequest($input,'event',$browser,$source) === $codes[0], 'retry at limit failed');
check((int)query('SELECT COUNT(*) FROM service_requests WHERE slot_id=?', [$slot])->fetchColumn() === 10, 'limit wrote a row');
query('UPDATE signup_rate SET window_start=0');
serviceRequest(array_replace($input,['applicant'=>'恢复']),'event',$browser,$source);
for ($i=11; $i<121; $i++) {
    query('INSERT INTO service_requests (slot_id,applicant,lookup_hash) VALUES (?,?,?)',
        [$slot,'历史'.$i,bin2hex(random_bytes(32))]);
}
// Capture the expected IDs independently of the page query.
$expectedIds = query('SELECT id FROM service_requests WHERE slot_id=? ORDER BY id', [$slot])->fetchAll(PDO::FETCH_COLUMN);
check(count($expectedIds) === 121, 'unexpected pagination fixture size');
query("INSERT INTO service_slots (kind,title,starts_at,capacity) VALUES ('event','HTTP 告警验收',NOW()+INTERVAL 5 DAY,20)");
$alertSlot = (int)db()->lastInsertId();
for ($i=0; $i<20; $i++) {
    query('INSERT INTO service_requests (slot_id,applicant,lookup_hash) VALUES (?,?,?)',
        [$alertSlot,'告警验收'.$i,bin2hex(random_bytes(32))]);
}
$alertIds = query('SELECT id FROM service_requests WHERE slot_id=? ORDER BY id', [$alertSlot])->fetchAll(PDO::FETCH_COLUMN);
query('UPDATE service_requests SET created_at=CURRENT_TIMESTAMP-INTERVAL 24 HOUR WHERE id=?', [$alertIds[0]]);
$http = proc_open(['python3',__DIR__.'/signup-queue-http.py'], [0=>['pipe','r']], $pipes);
fwrite($pipes[0], json_encode(['slot'=>$slot,'ids'=>$expectedIds,'alert_slot'=>$alertSlot,'alert_ids'=>$alertIds], JSON_THROW_ON_ERROR));
fclose($pipes[0]);
check(proc_close($http) === 0, 'HTTP queue regression failed');

$filter = ['slot'=>$slot,'state'=>'pending'];
$seen = [];
$page = signupQueuePage($filter);
while (true) {
    array_push($seen,...array_column($page['rows'],'id'));
    if (!$page['next']) {
        break;
    }
    parse_str(parse_url($page['next'], PHP_URL_QUERY), $args);
    $page = signupQueuePage(signupQueueFilter($args));
}
check(count(array_unique($seen)) === 121 && count($seen) === 121, 'pagination missed or duplicated rows');
parse_str(parse_url($page['previous'], PHP_URL_QUERY), $args);
check(array_column(signupQueuePage(signupQueueFilter($args))['rows'],'id') === array_slice($seen,50,50), 'wrong previous page');
$alerted = static fn(): bool => in_array($slot,array_map('intval',array_column(signupBacklog(),'id')),true);
check($alerted(), 'volume alert missing');
query("UPDATE service_requests SET state='rejected' WHERE slot_id=? AND id<>?", [$slot,$seen[0]]);
check(!$alerted(), 'volume alert did not clear');
query('UPDATE service_requests SET created_at=CURRENT_TIMESTAMP-INTERVAL 25 HOUR WHERE id=?', [$seen[0]]);
check($alerted(), 'age alert missing');
reviewServiceRequest((int)$seen[0],'rejected');
check(!$alerted(), 'age alert did not clear');
check(serviceRequest($input,'event',$browser,$source) === $codes[0], 'closed form replayed');
check(serviceRequest(array_replace($input,['form_id'=>bin2hex(random_bytes(16))]),'event',$browser,$source) !== $codes[0], 'fresh reapplication failed');
echo "PASS signup concurrency, quota, paging, backlog and reapplication\n";
