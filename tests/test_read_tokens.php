<?php
// SPDX-License-Identifier: Apache-2.0
// Tokens limited to reading one configuration (PLF-084), against the real front controller.
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php';

use Oqlos\Site\OqlosConfigDsl;

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/oqlos-read-token-test-' . bin2hex(random_bytes(6));
mkdir($tmp . '/configs', 0700, true);
$good = 'oqr_' . str_repeat('A', 43);
$expired = 'oqr_' . str_repeat('B', 43);
$row = static fn(string $t, int $exp): array => ['sha256' => hash('sha256', $t), 'namespace' => 'faktury', 'key' => 'default', 'label' => 'x', 'expires_at' => $exp];

require __DIR__ . '/local_server.php';
$port = localPort('read tokens over HTTP');
if ($port === null) {
    rmdir($tmp . '/configs');
    rmdir($tmp);
    exit(0);
}
$env = ['OQLOS_PRIVATE_DIR' => $tmp, 'OQLOS_API_TOKEN' => 'full-access-value', 'OQLOS_URIBUS_READ_TOKEN' => 'log-read-value', 'PATH' => (string)getenv('PATH')];
$proc = proc_open(['php', '-S', "127.0.0.1:{$port}", $root . '/app/api/index.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
$req = static function (string $method, string $path, string $bearer, string $body = '') use ($port): array {
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => "Authorization: Bearer {$bearer}\r\nContent-Type: text/plain", 'content' => $body, 'ignore_errors' => true, 'timeout' => 5]]);
    $raw = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    preg_match('/\s(\d{3})\s/', ($http_response_header ?? ['HTTP/1.1 000 '])[0], $m);
    return [(int)($m[1] ?? 0), $raw];
};

try {
    for ($i = 0; $i < 60 && $req('GET', '/healthz', 'x')[0] !== 200; $i++) {
        usleep(50000);
    }
    foreach (['faktury/default', 'faktury/other', 'hostguard/linux'] as $id) {
        [$ns, $key] = explode('/', $id);
        OqlosConfigDsl::saveConfig($tmp . '/configs', $ns, $key, "[meta]\nname = {$ns}\n", null, 'test', 'test', null, null);
    }
    check($req('GET', '/v1/configs/faktury/default', $good)[0] === 401, 'no token file: refused');

    file_put_contents($tmp . '/read-tokens.json', json_encode(['tokens' => [$row($good, time() + 60), $row($expired, time() - 1)]]));
    [$st, $body] = $req('GET', '/v1/configs/faktury/default', $good);
    check($st === 200 && str_contains((string)(json_decode($body, true)['dsl_text'] ?? ''), 'name = faktury'), 'reads its own configuration');
    check($req('GET', '/v1/configs/faktury/default', $expired)[0] === 401, 'expired token refused');
    check($req('GET', '/v1/configs/faktury/default', 'oqr_' . str_repeat('C', 43))[0] === 401, 'unknown token refused');
    foreach ([['GET', '/v1/configs'], ['GET', '/v1/configs/faktury/other'], ['GET', '/v1/configs/hostguard/linux'], ['GET', '/v1/configs/faktury/default/history'],
              ['GET', '/v1/configs/faktury/default/view'], ['PUT', '/v1/configs/faktury/default'], ['POST', '/v1/configs/faktury/default/rollback']] as [$method, $path]) {
        check($req($method, $path, $good, "[a]\nb = 1\n")[0] === 403, "{$method} {$path} refused");
        check($req($method, $path, 'log-read-value', "[a]\nb = 1\n")[0] === 403, "{$method} {$path} refused for the log token");
    }
    check($req('GET', '/v1/uribus/logs', $good)[0] === 401, 'no access to device logs');
    check($req('GET', '/v1/uribus/logs', 'log-read-value')[0] === 200, 'the log token still reads logs');
    check(count(OqlosConfigDsl::history($tmp . '/configs', 'faktury', 'default')) === 1, 'nothing was changed');
    check($req('PUT', '/v1/configs/faktury/default', 'full-access-value', "[meta]\nname = new\n")[0] === 200, 'the full token works as before');

    file_put_contents($tmp . '/read-tokens.json', '{broken');
    check($req('GET', '/v1/configs/faktury/default', $good)[0] === 401, 'a damaged file refuses');
    echo "read tokens ok\n";
} finally {
    proc_terminate($proc);
    proc_close($proc);
    array_map('unlink', array_merge(glob($tmp . '/configs/{*,.lock}', GLOB_BRACE) ?: [], glob($tmp . '/*.json') ?: []));
    foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        @rmdir($d);
    }
    @rmdir($tmp);
}
