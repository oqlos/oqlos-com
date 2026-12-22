<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosUribusLogs.php';

use Oqlos\Site\OqlosUribusLogs;

function assertTrue(bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/oqlos-uribus-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    $cmdId = str_repeat('a1', 16);
    $env = OqlosUribusLogs::ingest($tmp, [
        'schema' => 'uritime.uribus/v1',
        'actor' => 'device:sad00006d-14c19f265f30',
        'node' => 'elecrow-ai-cam-s3',
        'command_id' => $cmdId,
        'uri' => 'proc://uribus/logs/ingest',
        'meta' => ['fw' => '0.4.2', 'mac' => '14c19f265f30', 'heap_free' => 7700000],
        'logs' => [
            '{"event":"boot","fw":"0.4.2"}',
            'WIFI:T:WPA;S:fritz;P:SuperSecret123;;',
            'Authorization: Bearer abcdef123456',
            'web_url=http://10.165.36.41/?t=aa913f27',
        ],
    ], 'uribus-ingest-token');

    assertTrue($env['schema'] === 'uritime.uribus/v1', 'schema must match uritime.uribus/v1');
    assertTrue($env['ok'] === true, 'ok must be true');
    assertTrue($env['replayed'] === false, 'first write must not be replayed');
    assertTrue($env['log_event_id'] === 'uribus-log-' . substr($cmdId, 0, 16), 'deterministic log_event_id');
    assertTrue($env['plan_event_id'] === 'uribus-plan-' . substr($cmdId, 0, 16), 'deterministic plan_event_id');
    assertTrue($env['result']['accepted_lines'] === 4, '4 lines accepted');
    assertTrue($env['result']['redacted_lines'] === 3, '3 secret lines must be redacted');

    $env2 = OqlosUribusLogs::ingest($tmp, [
        'actor' => 'device:sad00006d-14c19f265f30',
        'command_id' => $cmdId,
        'logs' => ['ignored'],
    ], 'uribus-ingest-token');
    assertTrue($env2['replayed'] === true, 'duplicate command_id must return replayed=true');

    $rec = OqlosUribusLogs::getRecord($tmp, $env['log_event_id']);
    $joined = implode("\n", $rec['logs']);
    assertTrue(!str_contains($joined, 'SuperSecret123'), 'Wi-Fi password must be redacted');
    assertTrue(!str_contains($joined, 'abcdef123456'), 'Bearer token must be redacted');
    assertTrue(!str_contains($joined, 'aa913f27'), 'URL token must be redacted');
    assertTrue(str_contains($joined, '[REDACTED]'), 'redaction marker expected');

    $list = OqlosUribusLogs::listEnvelopes($tmp);
    assertTrue(count($list) === 1 && $list[0]['log_event_id'] === $env['log_event_id'], 'listEnvelopes returns 1 item');

    echo "ALL_URIBUS_LOG_TESTS_PASSED\n";
} finally {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}
