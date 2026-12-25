<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

// Server errors stay in the server log, wrong methods answer 405, and If-None-Match accepts a list.
require __DIR__ . '/../app/lib/OqlosHttp.php';
require __DIR__ . '/../app/lib/OqlosConfigDsl.php';
require __DIR__ . '/local_server.php';

use Oqlos\Site\OqlosConfigDsl;
use Oqlos\Site\OqlosHttp;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException("FAIL: {$what}");
    }
}

$e = '"sha256:abc"';
foreach ([$e, "W/{$e}", '*', " {$e} ", "{$e}, \"x\"", "\"x\", {$e}, \"y\"", "\"x\",{$e}", "\"x\",W/{$e}"] as $sent) {
    check(OqlosHttp::etagMatches($sent, $e), "{$sent} matches");
}
foreach (['', '"x"', '"x", "y"', 'sha256:abc', '"*"', '"sha256:abcd"', 'w/' . $e] as $sent) {
    check(!OqlosHttp::etagMatches($sent, $e), "{$sent} does not match");
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/oqlos-http-' . bin2hex(random_bytes(6));
mkdir("{$tmp}/sessions", 0700, true);
$servers = [];
$start = static function (string $script, array $env) use ($root, $tmp, &$servers): ?Closure {
    $port = localPort("{$script} over HTTP");
    if ($port === null) {
        return null;
    }
    $servers[] = proc_open(['php', '-d', "error_log={$tmp}/server.log", '-d', "session.save_path={$tmp}/sessions", '-S', "127.0.0.1:{$port}", "{$root}/app/{$script}"],
        [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $root,
        $env + ['OQLOS_PRIVATE_DIR' => "{$tmp}/private", 'PATH' => (string)getenv('PATH')]);
    for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
        usleep(50000);
    }
    check((bool)$up, "{$script} started");
    fclose($up);
    // Returns [status, body, headers in lower case]
    return static function (string $method, string $path, array $headers = [], string $body = '') use ($port): array {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
        $raw = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
        $out = [];
        foreach (array_slice($http_response_header ?? [], 1) as $line) {
            [$k, $v] = explode(':', $line, 2) + [1 => ''];
            $out[strtolower($k)] = trim($v);
        }
        return [(int)(explode(' ', $http_response_header[0] ?? 'x 0')[1]), $raw, $out];
    };
};
$log = static fn(): string => (string)@file_get_contents("{$tmp}/server.log");
$hidden = static function (array $r, string $where, string $details) use ($log, $tmp): string {
    check(preg_match('/err_[0-9a-f]{16}/', $r[1], $m) === 1, "{$where}: has an identifier");
    check(($r[2]['cache-control'] ?? '') === 'no-store', "{$where}: is not cached");
    foreach ([$tmp, 'Exception', 'Error', '.php', $details] as $secret) {
        check(!str_contains($r[1], $secret), "{$where}: does not show {$secret}");
    }
    $line = array_values(array_filter(explode("\n", $log()), static fn(string $l): bool => str_contains($l, $m[0])))[0] ?? '';
    check(str_contains($line, $details), "{$where}: the server log has the identifier with the details");
    return $m[0];
};
$auth = ['Authorization: Bearer full-access-value', 'Content-Type: text/plain'];

try {
    $env = ['OQLOS_API_TOKEN' => 'full-access-value'];
    if ($api = $start('api/index.php', $env + ['OQLOS_CONFIG_STORE_DIR' => "{$tmp}/configs"])) {
        // 405 with the exact methods, 404 for an unknown address, 401 before 405
        foreach (['/healthz' => 'GET, HEAD', '/openapi.json' => 'GET, HEAD', '/v1/configs' => 'GET, HEAD', '/v1/configs/n/k' => 'GET, HEAD, POST, PUT',
                  '/v1/configs/n/k/view' => 'GET, HEAD', '/v1/configs/n/k/history' => 'GET, HEAD', '/v1/configs/n/k/rollback' => 'POST',
                  '/v1/uribus/logs' => 'GET, HEAD, POST', '/v1/uribus/logs/x' => 'GET, HEAD', '/v1/devices' => 'GET, HEAD',
                  '/v1/devices/enroll-personauth' => 'POST', '/v1/devices/d/revoke' => 'POST'] as $path => $allow) {
            $r = $api('DELETE', $path, $auth);
            check($r[0] === 405 && ($r[2]['allow'] ?? '') === $allow, "DELETE {$path}: 405, Allow {$allow}, got {$r[0]} " . ($r[2]['allow'] ?? '-'));
            $public = in_array($path, ['/healthz', '/openapi.json'], true);
            check($api('DELETE', $path)[0] === ($public ? 405 : 401), "DELETE {$path} without a token");
        }
        foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
            foreach (['/v1/unknown', '/v1/configs/n', '/v1/configs/n/k/other', '/x'] as $path) {
                check($api($method, $path, $auth)[0] === 404 && $api($method, $path)[0] === 404, "{$method} {$path}: 404");
            }
        }

        // If-None-Match
        [$st, , $h] = $api('PUT', '/v1/configs/n/k', $auth, "[a]\nb = 1\n");
        $etag = $h['etag'] ?? '';
        check($st === 200 && $etag !== '', 'saved with an ETag');
        foreach (["{$etag}, \"x\"", "\"x\", {$etag}, \"y\"", "\"x\",{$etag}", "\"x\", W/{$etag}", '*'] as $sent) {
            $r = $api('GET', '/v1/configs/n/k', [...$auth, "If-None-Match: {$sent}"]);
            check($r[0] === 304 && $r[1] === '' && ($r[2]['etag'] ?? '') === $etag, "If-None-Match {$sent}: empty 304 with the ETag");
        }
        foreach (['"x", "y"', trim($etag, '"')] as $sent) {
            $r = $api('GET', '/v1/configs/n/k', [...$auth, "If-None-Match: {$sent}"]);
            check($r[0] === 200 && $r[1] !== '', "If-None-Match {$sent}: 200 with the content");
        }

        // 4xx messages are unchanged and have no identifier
        foreach ([[$api('GET', '/v1/configs/n/none', $auth), 404], [$api('PUT', '/v1/configs/n/k', [...$auth, 'If-None-Match: *'], "a = 1\n"), 412],
                  [$api('PUT', '/v1/configs/n/bad..key', $auth, "a = 1\n"), 422], [$api('GET', '/v1/configs'), 401]] as [$r, $code]) {
            check($r[0] === $code && !str_contains($r[1], 'err_') && (json_decode($r[1], true)['error'] ?? '') !== '', "{$code} keeps its message");
        }
        check($log() === '' || !str_contains($log(), 'err_'), 'no server error so far');

        // A damaged configuration: an exception with code 500
        file_put_contents("{$tmp}/configs/n--k.json", '{broken');
        $r = $api('PUT', '/v1/configs/n/k', $auth, "a = 1\n");
        check($r[0] === 500, 'a damaged configuration: 500');
        $one = $hidden($r, 'damaged configuration', 'RuntimeException: ');
        check($one !== $hidden($api('PUT', '/v1/configs/n/k', $auth, "a = 1\n"), 'second error', 'RuntimeException: '), 'two errors have two identifiers');
    }

    // A file in place of the directory, and a PHP error without an HTTP code
    file_put_contents("{$tmp}/a-file", 'x');
    if ($bad = $start('api/index.php', $env + ['OQLOS_CONFIG_STORE_DIR' => "{$tmp}/a-file"])) {
        $r = $bad('PUT', '/v1/configs/n/k', $auth, "a = 1\n");
        check($r[0] === 500, 'a file instead of the directory: 500');
        $hidden($r, 'file instead of the directory', 'RuntimeException: ');
    }
    foreach ([new TypeError("secret\n/path"), new RuntimeException('x', 42)] as $x) {
        check(OqlosHttp::statusOf($x) === 500, 'an error without an HTTP code is a 500');
    }
    check(OqlosHttp::statusOf(new RuntimeException('x', 409)) === 409, 'an HTTP code is kept');

    // The public site with a damaged versions file
    file_put_contents("{$tmp}/versions.json", '{broken');
    if ($site = $start('public/index.php', ['OQLOS_STORE_FILE' => "{$tmp}/versions.json"])) {
        foreach (['/', '/?op=config', '/?op=openapi'] as $path) {
            $r = $site('GET', $path);
            check($r[0] === 500 && str_starts_with($r[1], 'Przepraszamy') && !isset($r[2]['etag']), "site {$path}: 500 in Polish");
            $hidden($r, "site {$path}", 'Invalid JSON in version store.');
        }
    }
    if ($site = $start('public/index.php', ['OQLOS_STORE_FILE' => "{$tmp}/none.json"])) {
        check($site('GET', '/')[0] === 200, 'the site works');
    }
    if ($admin = $start('admin/api.php', ['OQLOS_STORE_FILE' => "{$tmp}/versions.json"])) {
        $r = $admin('GET', '/api.php?op=healthz');
        check($r[0] === 500, 'the admin panel with a damaged versions file: 500');
        $hidden($r, 'admin panel', 'Invalid JSON in version store.');
        check($admin('GET', '/api.php?op=history')[0] === 401, 'the admin panel still asks for a login');
    }
    echo "ALL_HTTP_RULES_TESTS_PASSED\n";
} catch (RuntimeException $x) {
    fwrite(STDERR, $x->getMessage() . "\n");
    $failed = true;
} finally {
    foreach ($servers as $p) {
        proc_terminate($p);
        proc_close($p);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($tmp);
}
exit(isset($failed) ? 1 : 0);
