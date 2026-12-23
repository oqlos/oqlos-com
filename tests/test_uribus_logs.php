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

    // Another sender with the same command_id gets its own entry; a repeat still returns the first one
    $send = static fn(string $dev, string $id, array $logs): array => OqlosUribusLogs::ingest($tmp, ['actor' => 'device:' . $dev, 'command_id' => $id, 'logs' => $logs], 'device:' . $dev);
    $shared = str_repeat('b2', 16);
    $a = $send('a', $shared, ['from a']);
    $b = $send('b', $shared, ['from b']);
    assertTrue($a['log_event_id'] !== $b['log_event_id'] && $b['replayed'] === false && $b['result']['ingest_auth'] === 'device:b', 'b must get its own entry');
    assertTrue(OqlosUribusLogs::getRecord($tmp, $b['log_event_id'])['logs'] === ['from b'], 'The log of b must be stored');
    foreach (['a' => $a, 'b' => $b] as $dev => $first) {
        $again = $send($dev, $shared, ['repeat']);
        assertTrue($again['replayed'] === true && $again['log_event_id'] === $first['log_event_id'], "A repeat from {$dev} returns its first entry");
    }
    $similar = $send('a', substr($shared, 0, 16) . str_repeat('c3', 8), ['other command']);
    assertTrue($similar['replayed'] === false, 'A command with the same beginning is not a repeat');

    // Long lines with Polish characters and broken UTF-8 are stored
    foreach (['x' . str_repeat('ż', 300), "bad \xC5 byte", str_repeat('😀', 200)] as $i => $line) {
        $env = OqlosUribusLogs::ingest($tmp, ['actor' => 'device:a', 'subject' => 'x' . str_repeat('ż', 150), 'meta' => ['reason' => 'x' . str_repeat('ż', 80)], 'logs' => [$line, 'second']], 'device:a');
        $logs = OqlosUribusLogs::getRecord($tmp, $env['log_event_id'])['logs'];
        assertTrue(count($logs) === 2 && $logs[1] === 'second' && $logs[0] !== '' && strlen($logs[0]) <= 512 && mb_check_encoding($logs[0], 'UTF-8'), "Line {$i} must be stored");
        assertTrue($env['result']['bytes'] > 0 && json_encode($env) !== false, 'The answer must be valid JSON');
    }

    // Secrets in many forms
    foreach ([
        '{"password":"Kot7 i pies","rssi":-60}', '{"wifi":{"psk" : "Kot7\\"x Kot7"}}', 'psk=Kot7abc', 'api_key: Kot7abc', "token='Kot7 abc'", 'wifi_password=Kot7 i Kot7 rssi=-60',
        'OQLOS_API_TOKEN=Kot7abc', 'hasło: Kot7abc', '{"msg":"{\\"password\\":\\"Kot7 abc\\"}"}', 'password="Kot7 uciete', '{"token":12Kot7}', 'https://user:Kot7@example.com/x', 'pwd=ab"Kot7',
        'WIFI:T:WPA;S:x;P:a\\;Kot7;;', 'ghp_Kot7abcdefghijklmnop', 'github_pat_Kot7abcdefghijk', 'oqd_Kot7abcdefghijklmnop', 'Authorization: Basic Kot7abcdef', 'x eyJhbGciOiJI.Kot7abcdefgh.sig',
    ] as $line) {
        [$safe, $changed] = OqlosUribusLogs::redactLine($line);
        assertTrue($changed && !str_contains($safe, 'Kot7'), "Must be masked: {$safe}");
        assertTrue(OqlosUribusLogs::redactLine($safe)[0] === $safe, "Masking twice changes nothing: {$safe}");
    }
    assertTrue(OqlosUribusLogs::redactLine('{"password":"Kot7","rssi":-60}')[0] === '{"password":"[REDACTED]","rssi":-60}', 'The rest of JSON stays readable');
    assertTrue(str_contains(OqlosUribusLogs::redactLine('wifi_password=Kot7 i pies rssi=-60')[0], 'rssi=-60'), 'The next value stays');
    foreach (['{"event":"boot","fw":"0.4.2","rst":"POWERON"}', 'heap_free=7700000 psram=8386279', 'Temperatura płytki: 41,5 °C', 'wifi connected ip=10.0.0.7 rssi=-61', 'GET http://10.0.0.7:8080/status 200',
              'token_count=5 tokens: 12', 'keyboard ready; key=enter', 'auth token expired, retrying in 5 s', 'time 12:30:01 ch:2', 'basic settings loaded'] as $line) {
        assertTrue(OqlosUribusLogs::redactLine($line) === [$line, false], "Ordinary line must not change: {$line}");
    }

    // Entries stored before these rules are masked when read
    $old = $tmp . '/uribus-log-' . str_repeat('d', 16) . '.json';
    file_put_contents($old, json_encode(['envelope' => $a, 'logs' => ['psk=Kot7abc']]));
    assertTrue(OqlosUribusLogs::getRecord($tmp, 'uribus-log-' . str_repeat('d', 16))['logs'] === ['psk=[REDACTED]'], 'An old entry is masked when read');

    echo "ALL_URIBUS_LOG_TESTS_PASSED\n";
} finally {
    foreach (glob($tmp . '/{*,.lock}', GLOB_BRACE) ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
}
