<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$regPath = $root . '/ssot/language-registry.json';
assertTrue(is_file($regPath), 'ssot/language-registry.json exists');
$reg = json_decode((string)file_get_contents($regPath), true);
assertTrue(is_array($reg) && ($reg['schema'] ?? '') === 'oqlos.language-registry/v1', 'valid schema');

$langs = $reg['languages'] ?? [];
assertTrue(is_array($langs) && count($langs) >= 15, 'at least 15 languages registered');

$byId = [];
foreach ($langs as $item) {
    assertTrue(is_string($item['id'] ?? null) && $item['id'] !== '', 'non-empty language id');
    assertTrue(is_string($item['repository'] ?? null) && str_starts_with($item['repository'], 'github:'), 'valid repository ref');
    assertTrue(in_array($item['maturity'] ?? '', ['stable', 'mature', 'core-runtime'], true), 'valid maturity');
    $byId[$item['id']] = $item;
}

foreach (['dsllm', 'oql', 'testql', 'redsl', 'nlp2cmd', 'doql', 'curllm', 'toonic', 'imgl', 'eql', 'nexu', 'intract', 'nlp2uri'] as $expected) {
    assertTrue(isset($byId[$expected]), "expected mature language {$expected} present");
}

$ssot = json_decode((string)file_get_contents($root . '/ssot/project.ssot.json'), true);
$evidenceIds = array_map(static fn(array $e): string => (string)($e['id'] ?? ''), $ssot['evidence'] ?? []);
assertTrue(in_array('language-registry', $evidenceIds, true), 'language-registry linked in project.ssot.json');

// Live HTTP test on /?op=languages
$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
assertTrue($sock !== false, 'ephemeral port bind');
$addr = stream_socket_get_name($sock, false);
fclose($sock);
$port = (int)substr((string)$addr, strrpos((string)$addr, ':') + 1);

$cmd = sprintf('php -S 127.0.0.1:%d -t %s %s', $port, escapeshellarg($root . '/app/public'), escapeshellarg($root . '/app/public/index.php'));
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
assertTrue(is_resource($proc), 'php -S started');

try {
    $raw = '';
    $status = 0;
    for ($i = 0; $i < 40; $i++) {
        $raw = (string)@file_get_contents("http://127.0.0.1:{$port}/?op=languages", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 3]]));
        $line = $http_response_header[0] ?? 'HTTP/1.1 000';
        preg_match('/\s(\d{3})\s/', $line, $m);
        $status = (int)($m[1] ?? 0);
        if ($status === 200) {
            break;
        }
        usleep(50000);
    }
    assertTrue($status === 200, 'GET /?op=languages returns 200');
    $payload = json_decode($raw, true);
    assertTrue(is_array($payload) && ($payload['registryId'] ?? '') === 'oqlos-languages-v1', 'GET /?op=languages returns registry payload');
    assertTrue(count($payload['languages'] ?? []) === count($langs), 'all languages served over HTTP');
} finally {
    proc_terminate($proc);
    proc_close($proc);
}

echo "PASS: test_language_registry.php (SSOT + autogrammar/* languages + /?op=languages HTTP)\n";
