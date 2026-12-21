<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php';

use Oqlos\Site\OqlosConfigDsl;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = sys_get_temp_dir() . '/oqlos-config-dsl-test-' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0750, true);

try {
    // 1. Parse & format DSL round-trip
    $dsl = <<<'DSL'
# routing oqllm
default_host = minis

[local]
max_params = 4b
gpu_reserve_mb = 2048

[remote]
host = minis
model = "qwen3.5:9b"
enabled = true
DSL;
    $parsed = OqlosConfigDsl::parseDslText($dsl);
    assertTrue(($parsed['default_host'] ?? '') === 'minis', 'default_host parsed');
    assertTrue(($parsed['local']['gpu_reserve_mb'] ?? 0) === 2048, 'int scalar parsed');
    assertTrue(($parsed['remote']['enabled'] ?? false) === true, 'bool scalar parsed');
    $canonical = OqlosConfigDsl::formatDslText($parsed);
    $reparsed = OqlosConfigDsl::parseDslText($canonical);
    assertTrue($reparsed == $parsed && OqlosConfigDsl::formatDslText($reparsed) === $canonical, 'canonical DSL round-trip matches');

    // 2. Reject raw secrets
    $secretRejected = false;
    try {
        OqlosConfigDsl::parseDslText("api_key = sk-or-v1-1234567890abcdef123456\n");
    } catch (RuntimeException $e) {
        $secretRejected = ($e->getCode() === 422);
    }
    assertTrue($secretRejected, 'raw secret must be rejected with 422');

    // 3. Atomic versioning, optimistic locking (409), history, rollback
    $v1 = OqlosConfigDsl::saveConfig($tmpDir, 'oqllm', 'routing', $dsl, null, 'admin:test@local', 'Initial');
    assertTrue($v1['version'] === 1, 'v1 version=1');
    $v2 = OqlosConfigDsl::saveConfig($tmpDir, 'oqllm', 'routing', "default_host = nvidia\n", null, 'admin:test@local', 'Update', 1);
    assertTrue($v2['version'] === 2, 'v2 version=2');

    $conflict = false;
    try {
        OqlosConfigDsl::saveConfig($tmpDir, 'oqllm', 'routing', "default_host = orin\n", null, 'admin:test@local', 'Stale', 1);
    } catch (RuntimeException $e) {
        $conflict = ($e->getCode() === 409);
    }
    assertTrue($conflict, 'stale expected_version must raise 409');

    $v3 = OqlosConfigDsl::rollbackConfig($tmpDir, 'oqllm', 'routing', 1, 'admin:test@local');
    assertTrue($v3['version'] === 3 && ($v3['data']['default_host'] ?? '') === 'minis', 'rollback restores v1 data');
    assertTrue(count(OqlosConfigDsl::history($tmpDir, 'oqllm', 'routing')) === 3, 'history has 3 versions');

    // 4. XSS-safe HTML view rendering with live data
    $html = OqlosConfigDsl::renderHtmlView(
        $v3,
        ['gpu' => ['vram_pct' => 59.5, 'note' => '<script>alert(1)</script>']]
    );
    assertTrue(str_contains($html, 'OqlOS DSL · oqllm/routing'), 'HTML title rendered');
    assertTrue(str_contains($html, '59.5'), 'live data rendered');
    assertTrue(!str_contains($html, '<script>alert(1)</script>'), 'XSS payload escaped in HTML view');

    // 5. Live HTTP test against app/api/index.php (api.oqlos.com front controller)
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    assertTrue($sock !== false, 'ephemeral port bind');
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int)substr((string)$addr, strrpos((string)$addr, ':') + 1);

    $httpStore = $tmpDir . '/http-store';
    $token = 'test-oqlos-token-12345';
    $env = array_merge($_ENV, [
        'OQLOS_CONFIG_STORE_DIR' => $httpStore,
        'OQLOS_API_TOKEN' => $token,
    ]);
    $cmd = sprintf('php -S 127.0.0.1:%d %s', $port, escapeshellarg(dirname(__DIR__) . '/app/api/index.php'));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
    assertTrue(is_resource($proc), 'php -S started');

    $base = "http://127.0.0.1:{$port}";
    $req = static function (string $method, string $path, ?string $body = null, array $headers = []) use ($base): array {
        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ];
        $raw = (string)@file_get_contents($base . $path, false, stream_context_create($opts));
        $statusLine = $http_response_header[0] ?? 'HTTP/1.1 000';
        preg_match('/\s(\d{3})\s/', $statusLine, $m);
        return [(int)($m[1] ?? 0), $raw];
    };

    try {
        for ($i = 0; $i < 40; $i++) {
            [$st] = $req('GET', '/healthz');
            if ($st === 200) {
                break;
            }
            usleep(50000);
        }
        [$st, $body] = $req('GET', '/healthz');
        assertTrue($st === 200 && str_contains($body, 'api.oqlos.com'), 'GET /healthz ok');

        [$st] = $req('GET', '/v1/configs');
        assertTrue($st === 401, 'GET /v1/configs requires auth');

        $auth = ['Authorization: Bearer ' . $token, 'Content-Type: text/plain'];
        [$st, $body] = $req('PUT', '/v1/configs/hostguard/linux-host', "[thresholds]\nswap_pct = 85\ncommit_pct = 90\n", $auth);
        assertTrue($st === 200, 'PUT /v1/configs/hostguard/linux-host ok');
        $saved = json_decode($body, true);
        assertTrue(($saved['version'] ?? 0) === 1, 'saved version 1');

        // Stale If-Match -> 409
        [$st] = $req('PUT', '/v1/configs/hostguard/linux-host', "[thresholds]\nswap_pct = 80\n", array_merge($auth, ['If-Match: "sha256:deadbeef"']));
        assertTrue($st === 409, 'stale If-Match returns 409');

        // HTML view endpoint
        [$st, $viewHtml] = $req('GET', '/v1/configs/hostguard/linux-host/view?data=' . rawurlencode('{"swap_pct":52.3}'), null, ['Authorization: Bearer ' . $token]);
        assertTrue($st === 200 && str_contains($viewHtml, 'hostguard/linux-host') && str_contains($viewHtml, '52.3'), 'GET /view renders HTML with live data');
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }

    echo "PASS: test_config_dsl.php (all DSL store, versioning, XSS, and api.oqlos.com HTTP checks)\n";
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmpDir);
}
