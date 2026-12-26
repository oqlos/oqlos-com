<?php
// SPDX-License-Identifier: Apache-2.0
// Versioned data store /v1/data (PLF-086), against the real front controller.
declare(strict_types=1);

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("FAIL: {$msg}");
    }
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/oqlos-data-test-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$token = static fn(string $c): string => 'oqd_' . str_repeat($c, 43);
$row = static fn(string $t, bool $write, int $ttl = 600, string $ns = 'faktury'): array =>
    ['sha256' => hash('sha256', $t), 'namespace' => $ns, 'label' => 'test', 'write' => $write, 'expires_at' => time() + $ttl];
[$rw, $ro, $old, $other] = array_map($token, ['A', 'B', 'C', 'D']);

require __DIR__ . '/local_server.php';
$port = localPort('data store over HTTP');
if ($port === null) {
    rmdir($tmp);
    exit(0);
}
$env = ['OQLOS_PRIVATE_DIR' => $tmp, 'OQLOS_API_TOKEN' => 'full-access-value', 'PATH' => (string)getenv('PATH')];
$proc = proc_open(['php', '-S', "127.0.0.1:{$port}", $root . '/app/api/index.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
$req = static function (string $method, string $path, string $bearer, string $body = '', array $headers = []) use ($port): array {
    $lines = array_merge(["Authorization: Bearer {$bearer}", 'Content-Type: application/octet-stream'], $headers);
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
    $raw = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $head = $http_response_header ?? ['HTTP/1.1 000 '];
    preg_match('/\s(\d{3})\s/', $head[0], $m);
    return [(int)($m[1] ?? 0), $raw, implode("\n", $head)];
};
$put = static fn(string $path, string $bearer, string $body, string $prev = ''): array => $req('PUT', $path, $bearer, $body,
    ['X-Content-Sha256: ' . hash('sha256', $body), $prev === '' ? 'If-None-Match: *' : 'If-Match: "' . hash('sha256', $prev) . '"']);
$db = '/v1/data/faktury/archive';

try {
    for ($i = 0; $i < 60 && $req('GET', '/healthz', 'x')[0] !== 200; $i++) {
        usleep(50000);
    }
    check($req('GET', '/v1/data/faktury', $rw)[0] === 401, 'no token file: refused');
    file_put_contents($tmp . '/data-tokens.json', json_encode(['tokens' => [$row($rw, true), $row($ro, false), $row($old, true, -1), $row($other, true, 600, 'inne')]]));

    $one = "SQLite format 3\0" . random_bytes(300000);
    [$st, $body] = $put($db, $rw, $one);
    check($st === 200 && json_decode($body, true)['version'] === 1, 'binary content saved');
    [$st, $body, $head] = $req('GET', $db, $ro);
    check($st === 200 && $body === $one, 'read back unchanged');
    check(str_contains($head, 'octet-stream') && str_contains($head, 'nosniff') && str_contains($head, 'no-store'), 'served as an opaque private file');
    check($req('GET', $db, $ro, '', ['If-None-Match: "' . hash('sha256', $one) . '"'])[0] === 304, 'unchanged content is not sent again');
    $tag = '"' . hash('sha256', $one) . '"';
    foreach (["\"other\", {$tag}", "W/{$tag}", "\"other\", W/{$tag}", '*'] as $sent) {
        check($req('GET', $db, $ro, '', ["If-None-Match: {$sent}"])[0] === 304, "If-None-Match {$sent}: not sent again");
    }
    foreach (['"other"', 'W/"other", "another"', trim($tag, '"')] as $sent) {
        $r = $req('GET', $db, $ro, '', ["If-None-Match: {$sent}"]);
        check($r[0] === 200 && $r[1] === $one, "If-None-Match {$sent}: 200 with the content");
    }

    foreach (['full-access-value', $old, $token('E'), ''] as $bad) {
        check($req('GET', $db, $bad)[0] === 401 && $put($db, $bad, 'x', $one)[0] === 401, 'only a valid data token opens the store');
    }
    check($req('GET', $db, $other)[0] === 403 && $put($db, $other, 'x', $one)[0] === 403, 'another namespace refused');
    check($put($db, $ro, 'x', $one)[0] === 403, 'read-only token cannot write');
    check($req('GET', '/v1/configs', $rw)[0] === 401, 'a data token opens no configuration');

    check(json_decode($put($db, $rw, $one)[1], true)['version'] === 1, 'a repeated upload is not a new version');
    check($put($db, $rw, 'two', 'stale')[0] === 412 && $put($db, $rw, 'two')[0] === 412, 'a stale writer changes nothing');
    check($req('PUT', $db, $rw, 'two', ['X-Content-Sha256: ' . hash('sha256', 'two')])[0] === 428, 'a condition is required');
    check($req('PUT', $db, $rw, 'two', ['X-Content-Sha256: ' . hash('sha256', 'cut'), 'If-Match: "' . hash('sha256', $one) . '"'])[0] === 422, 'damaged upload refused');
    check($put($db, $rw, str_repeat('x', 16 * 1024 * 1024 + 1), $one)[0] === 413, 'too large refused');
    check($req('GET', $db, $rw)[1] === $one, 'refused writes changed nothing');
    check($put($db, $rw, 'two', $one)[0] === 200 && $req('GET', $db . '?version=1', $ro)[1] === $one, 'an older version stays readable');

    $prev = 'two';
    for ($v = 3; $v <= 23; $v++) {
        check($put($db, $rw, "v{$v}", $prev)[0] === 200, "version {$v}");
        $prev = "v{$v}";
    }
    $items = json_decode($req('GET', $db . '/history', $ro)[1], true)['items'];
    check(count($items) === 20 && $items[0]['version'] === 4 && $items[19]['version'] === 23, 'twenty versions kept');
    check($req('GET', $db . '?version=1', $ro)[0] === 404 && count(glob($tmp . '/data/faktury/archive/*')) === 21, 'older content removed');
    check($put('/v1/data/faktury/..%2Fx', $rw, 'x')[0] === 422 && $put('/v1/data/faktury/A.b', $rw, 'x')[0] === 422, 'names cannot leave the store');
    check(array_column(json_decode($req('GET', '/v1/data/faktury', $ro)[1], true)['items'], 'key') === ['archive'], 'list of keys');

    file_put_contents($tmp . '/data/faktury/archive/' . hash('sha256', 'v23'), 'damaged');
    check($req('GET', $db, $ro)[0] === 500, 'damaged content is not served');
    file_put_contents($tmp . '/data/faktury/archive/index.json', '{');
    check($put($db, $rw, 'new')[0] === 500, 'a damaged index is not overwritten');
    echo "data store ok\n";
} finally {
    proc_terminate($proc);
    proc_close($proc);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir((string)$f) : unlink((string)$f);
    }
    rmdir($tmp);
}
