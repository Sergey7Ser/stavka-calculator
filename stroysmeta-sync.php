<?php
// Encrypted drafts only. A browser creates the workspace capability; it is never part of a URL.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');
function reply(int $status, array $value = []): void {
    http_response_code($status);
    echo json_encode(['ok' => $status === 200] + $value);
    exit;
}
function locked(string $path) {
    $lock = fopen($path, 'c');
    if (!$lock || !flock($lock, LOCK_EX)) reply(503);
    return $lock;
}
$token = $_SERVER['HTTP_X_WORKSHOP_KEY'] ?? '';
$op = $_GET['op'] ?? '';
$id = $_GET['id'] ?? '';
$write = in_array($op, ['create','put'], true);
if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) reply(403);
if (!in_array($op, ['create','put','list','get'], true)) reply(400);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== ($write ? 'POST' : 'GET')) reply(405);
if (in_array($op, ['put','get'], true) && (!is_string($id) || !preg_match('/\Ad[a-zA-Z0-9_-]{1,90}\z/', $id))) reply(400);
if ($write && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) reply(415);
umask(0077);
$root = getenv('STROYSMETA_DATA_DIR') ?: dirname(__DIR__, 2).'/.stroysmeta-workshops-'.substr(hash('sha256', __DIR__), 0, 12);
if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) reply(503);
$dir = $root.'/'.hash('sha256', 'workspace:'.$token);
if ($op === 'create') {
    $guard = locked($root.'/.create.lock');
    if (!is_dir($dir)) {
        $dayFile = $root.'/.registrations';
        $date = gmdate('Y-m-d');
        $usage = is_file($dayFile) ? json_decode((string)file_get_contents($dayFile), true) : [];
        if (($usage['date'] ?? '') !== $date) $usage = ['date'=>$date,'count'=>0];
        if ($usage['count'] >= 100 || count(glob($root.'/*', GLOB_ONLYDIR) ?: []) >= 2000) reply(429);
        if (!mkdir($dir, 0700)) reply(503);
        $usage['count']++;
        if (file_put_contents($dayFile, json_encode($usage)) === false) reply(503);
    }
    reply(200);
}
if (!is_dir($dir)) reply(404);
$path = $dir.'/'.$id.'.json';
if ($op === 'list') {
    $files = [];
    foreach (glob($dir.'/*.json') ?: [] as $item) {
        // The revision and update time are stored in the first line, independent of the encrypted payload size.
        $file = fopen($item,'rb');
        if (!$file) reply(503);
        $header = json_decode((string)fgets($file, 512),true);
        fclose($file);
        if (!isset($header['rev'],$header['updated'])) reply(503);
        $files[] = ['id'=>basename($item,'.json'),'rev'=>$header['rev'],'updated'=>$header['updated']];
    }
    reply(200, ['files'=>$files]);
}
function readStored(string $path, bool $withPayload): array {
    $file = fopen($path,'rb');
    if (!$file) reply(503);
    $meta = json_decode((string)fgets($file,512),true);
    if (!isset($meta['rev'],$meta['updated'],$meta['change'])) reply(503);
    if ($withPayload) $meta['cipher'] = stream_get_contents($file);
    fclose($file);
    return $meta;
}
if ($op === 'get') {
    if (!is_file($path)) reply(404);
    reply(200,readStored($path,true));
}
$max = 6 * 1024 * 1024;
$length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length > $max) reply(413);
$body = file_get_contents('php://input', false, null, 0, $max+1);
if ($body===false || strlen($body)>$max) reply(413);
$doc = json_decode($body,true);
if (!is_array($doc) || !is_int($doc['rev'] ?? null) || $doc['rev']<0 ||
    !is_string($doc['change'] ?? null) || !preg_match('/\A[a-zA-Z0-9_-]{1,90}\z/',$doc['change']) ||
    !is_string($doc['cipher'] ?? null) || !preg_match('/\A[A-Za-z0-9+\/]{16}\.[A-Za-z0-9+\/=]+\z/D',$doc['cipher'])) reply(400);
$guard = locked($dir.'/.write.lock');
$old = is_file($path) ? readStored($path,false) : ['rev'=>0,'change'=>''];
if ($old['change'] === $doc['change']) reply(200,['rev'=>$old['rev']]);
if ($old['rev'] !== $doc['rev']) reply(409);
$files=glob($dir.'/*.json') ?: [];
if ((!is_file($path) && count($files)>=256) || array_sum(array_map('filesize',$files))+strlen($body)-(is_file($path)?filesize($path):0)>64*1024*1024 || disk_free_space($root)<16*1024*1024) reply(507);
$meta=['rev'=>$old['rev']+1,'change'=>$doc['change'],'updated'=>(int)round(microtime(true)*1000)];
$payload=json_encode($meta)."\n".$doc['cipher'];
$tmp=tempnam($dir,'.pending');
if ($tmp===false || file_put_contents($tmp,$payload)!==strlen($payload) || !rename($tmp,$path)) {
    if ($tmp!==false) @unlink($tmp);
    reply(503);
}
reply(200,['rev'=>$meta['rev']]);
