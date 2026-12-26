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
        assertTrue(OqlosUribusLogs::redactLine($line) === [$line, false, false], "Ordinary line must not change: {$line}");
    }

    // Entries stored before these rules are masked when read
    $old = $tmp . '/uribus-log-' . str_repeat('d', 16) . '.json';
    file_put_contents($old, json_encode(['envelope' => $a, 'logs' => ['psk=Kot7abc']]));
    assertTrue(OqlosUribusLogs::getRecord($tmp, 'uribus-log-' . str_repeat('d', 16))['logs'] === ['psk=[REDACTED]'], 'An old entry is masked when read');

    // dropped_lines and truncated_lines are always in the answer; the existing fields keep their values
    $ingestN = static fn(string $dev, array $logs): array => OqlosUribusLogs::ingest($tmp, ['actor' => 'device:' . $dev, 'logs' => $logs], 'device:' . $dev);
    $linesN = static fn(int $n): array => array_map(static fn(int $i): string => 'line ' . $i, range(1, $n));

    $c200 = $ingestN('cnt200', $linesN(200));
    assertTrue($c200['result']['accepted_lines'] === 200 && $c200['result']['dropped_lines'] === 0, '200 lines: dropped_lines=0');
    $c201 = $ingestN('cnt201', $linesN(201));
    assertTrue($c201['result']['accepted_lines'] === 200 && $c201['result']['dropped_lines'] === 1, '201 lines: accepted_lines=200 and dropped_lines=1');
    $c250 = $ingestN('cnt250', $linesN(250));
    assertTrue($c250['result']['accepted_lines'] === 200 && $c250['result']['dropped_lines'] === 50, '250 lines: accepted_lines=200 and dropped_lines=50');
    $rec250 = OqlosUribusLogs::getRecord($tmp, $c250['log_event_id']);
    $encoded250 = json_encode($rec250['logs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    assertTrue(count($rec250['logs']) === 200 && $rec250['logs'][0] === 'line 1' && $rec250['logs'][199] === 'line 200', 'Exactly the first 200 lines are stored');
    assertTrue($c250['result']['stored_sha256'] === hash('sha256', $encoded250) && $c250['result']['bytes'] === strlen($encoded250), 'stored_sha256 and bytes keep their meaning');

    $t512 = $ingestN('t512', [str_repeat('a', 512), 'short']);
    assertTrue($t512['result']['truncated_lines'] === 0, 'A 512-byte line: truncated_lines=0');
    $t513 = $ingestN('t513', [str_repeat('b', 513)]);
    assertTrue($t513['result']['truncated_lines'] === 1, 'A 513-byte line: truncated_lines grows by 1');
    $tpl = $ingestN('tpl', [str_repeat('ż', 300)]);
    assertTrue($tpl['result']['truncated_lines'] === 1, 'A Polish line above the limit: truncated_lines grows by 1');
    $tmix = $ingestN('tmix', [str_repeat('a', 512), str_repeat('b', 513), str_repeat('ż', 300), 'short']);
    assertTrue($tmix['result']['truncated_lines'] === 2 && $tmix['result']['accepted_lines'] === 4, 'Only the lines above the limit count');
    $plStored = OqlosUribusLogs::getRecord($tmp, $tpl['log_event_id'])['logs'][0];
    assertTrue(strlen($plStored) === 512 && $plStored === str_repeat('ż', 256), 'A cut Polish line keeps whole characters');

    foreach ([$env, $env2, $c200, $c201, $c250, $t512, $t513, $tpl] as $r) {
        assertTrue(array_key_exists('dropped_lines', $r['result']) && array_key_exists('truncated_lines', $r['result']), 'dropped_lines and truncated_lines are always present');
        foreach (['accepted_lines', 'redacted_lines', 'stored_sha256', 'bytes', 'received_at', 'ingest_auth', 'meta'] as $k) {
            assertTrue(array_key_exists($k, $r['result']), "The existing field result.{$k} stays");
        }
    }

    // With a device token the actor comes from the token, never from the payload
    $bOmit = OqlosUribusLogs::ingest($tmp, ['logs' => ['actor omitted']], 'device:b');
    assertTrue($bOmit['ok'] === true && $bOmit['actor'] === 'device:b', 'An omitted actor is saved as the device from the token');
    $bEmpty = OqlosUribusLogs::ingest($tmp, ['actor' => '', 'logs' => ['actor empty']], 'device:b');
    assertTrue($bEmpty['ok'] === true && $bEmpty['actor'] === 'device:b', 'An empty actor is saved as the device from the token');
    $bOwn = OqlosUribusLogs::ingest($tmp, ['actor' => 'device:b', 'logs' => ['actor own']], 'device:b');
    assertTrue($bOwn['ok'] === true && $bOwn['actor'] === 'device:b', 'An actor equal to the token device is accepted');
    $filesBefore = count(glob($tmp . '/uribus-log-*.json') ?: []);
    $spoofCode = 0;
    try {
        OqlosUribusLogs::ingest($tmp, ['actor' => 'device:a', 'logs' => ['spoof']], 'device:b');
    } catch (\InvalidArgumentException $e) {
        $spoofCode = $e->getCode();
    }
    assertTrue($spoofCode === 422, 'Token b with actor=device:a must give 422');
    assertTrue(count(glob($tmp . '/uribus-log-*.json') ?: []) === $filesBefore, 'A refused upload writes no new file');
    $sharedTok = OqlosUribusLogs::ingest($tmp, ['actor' => 'device:a', 'logs' => ['shared token keeps actor']], 'uribus-ingest-token');
    assertTrue($sharedTok['ok'] === true && $sharedTok['actor'] === 'device:a', 'The shared ingest token still saves the payload actor');

    // A failed write answers 507, leaves no new file (also no empty or temporary one) and never the path
    $diskCode = static function (string $dir, array $logs): array {
        try {
            OqlosUribusLogs::ingest($dir, ['actor' => 'device:disk', 'logs' => $logs], 'device:disk');
            return [0, ''];
        } catch (\RuntimeException $e) {
            return [$e->getCode(), $e->getMessage()];
        }
    };

    $ro = $tmp . '/ro';
    mkdir($ro, 0700);
    chmod($ro, 0500);
    if (is_writable($ro)) {
        echo "SKIP: test działa jako root – pomijam przypadek katalogu bez prawa zapisu.\n";
    } else {
        [$roCode, $roMsg] = $diskCode($ro, ['zażółć gęślą jaźń']);
        assertTrue($roCode === 507, 'A directory without write permission: 507');
        assertTrue(!str_contains($roMsg, $ro) && !str_contains($roMsg, $tmp), 'The answer does not contain the path');
        assertTrue(array_values(array_diff(scandir($ro), ['.', '..'])) === [], 'No new files in the read-only directory, also empty and temporary ones');
    }
    chmod($ro, 0700);

    $notDir = $tmp . '/notdir';
    file_put_contents($notDir, 'x');
    [$notDirCode, $notDirMsg] = $diskCode($notDir, ['x']);
    assertTrue($notDirCode === 507, 'A file instead of the log directory: 507');
    assertTrue(!str_contains($notDirMsg, $notDir) && !str_contains($notDirMsg, $tmp), 'The answer does not contain the path');
    assertTrue(file_get_contents($notDir) === 'x', 'The blocking file stays untouched');

    // A correct write answers as before; Polish characters survive and the file reads as JSON
    $okDir = $tmp . '/ok';
    $plLine = 'Temperatura płytki: 41,5 °C zażółć gęślą jaźń';
    $ok = OqlosUribusLogs::ingest($okDir, ['actor' => 'device:disk', 'logs' => [$plLine, 'second']], 'device:disk');
    assertTrue($ok['ok'] === true && $ok['replayed'] === false && $ok['result']['accepted_lines'] === 2 && $ok['result']['dropped_lines'] === 0, 'A correct write answers as before');
    $okFile = json_decode((string)file_get_contents($okDir . '/' . $ok['log_event_id'] . '.json'), true);
    assertTrue(is_array($okFile) && ($okFile['logs'] ?? null) === [$plLine, 'second'] && ($okFile['envelope']['log_event_id'] ?? '') === $ok['log_event_id'], 'The stored file reads as JSON and keeps the Polish characters');
    assertTrue(count(glob($okDir . '/*.tmp') ?: []) === 0, 'No temporary file stays after a correct write');

    // The bound of one device and the bound of the whole store are constants in one place.
    $perLimit = OqlosUribusLogs::MAX_STORED_FILES_PER_ACTOR;
    $totLimit = OqlosUribusLogs::MAX_STORED_FILES;
    assertTrue($perLimit >= 1 && $totLimit > $perLimit, 'MAX_STORED_FILES_PER_ACTOR and MAX_STORED_FILES are constants in one place and the device one is the smaller');
    $readStore = static function (string $dir): array {
        $byActor = [];
        foreach (glob($dir . '/uribus-log-*.json') ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            $env = isset($data['envelope']) && is_array($data['envelope']) ? $data['envelope'] : $data;
            $byActor[(string)($env['actor'] ?? '')][] = (string)($env['command_id'] ?? '');
        }
        return $byActor;
    };
    $sameSet = static function (array $a, array $b): bool {
        sort($a);
        sort($b);
        return $a === $b;
    };

    // One entry of device a and one entry written before the change, then 100 and 50 more entries of device b
    $perDir = $tmp . '/perdevice';
    mkdir($perDir, 0700);
    $past = time() - 100000;
    $age = 0;
    $aEnv = OqlosUribusLogs::ingest($perDir, ['actor' => 'device:a', 'logs' => ['log of a']], 'device:a');
    touch($perDir . '/' . $aEnv['log_event_id'] . '.json', $past + ++$age);
    $oldCmd = md5('perdevice-old');
    $oldId = 'uribus-log-' . substr($oldCmd, 0, 16);
    file_put_contents($perDir . '/' . $oldId . '.json', json_encode(['envelope' => [
        'schema' => 'uritime.uribus/v1', 'ok' => true, 'actor' => 'device:stary', 'command_id' => $oldCmd,
        'log_event_id' => $oldId, 'replayed' => false, 'status' => 'succeeded', 'subject' => 'urt.oqlos.device.logs',
        'tenant' => 'default', 'uri' => 'proc://uribus/logs/ingest', 'result' => ['ingest_auth' => 'device:stary'],
    ], 'logs' => ['stary wpis']]));
    touch($perDir . '/' . $oldId . '.json', $past + ++$age);
    // Every file gets its own age, so "the oldest goes first" is checked exactly and not by the clock.
    $flood = static function (string $dir, string $dev, int $from, int $to) use ($past, &$age): array {
        $cmds = [];
        for ($i = $from; $i <= $to; $i++) {
            $cmd = md5('flood-' . $dev . '-' . $i);
            $env = OqlosUribusLogs::ingest($dir, ['actor' => 'device:' . $dev, 'command_id' => $cmd, 'logs' => [$dev . ' ' . $i]], 'device:' . $dev);
            assertTrue($env['replayed'] === false && $env['log_event_id'] === 'uribus-log-' . substr($cmd, 0, 16), "Entry {$i} of device {$dev} is stored under its own identifier");
            touch($dir . '/' . $env['log_event_id'] . '.json', $past + ++$age);
            $cmds[$i] = $cmd;
        }
        return $cmds;
    };
    $extra = 50;
    $bCmds = $flood($perDir, 'b', 1, $perLimit) + $flood($perDir, 'b', $perLimit + 1, $perLimit + $extra);
    $store = $readStore($perDir);
    $bCount = count($store['device:b'] ?? []);
    assertTrue($bCount <= $perLimit, 'Device b keeps at most MAX_STORED_FILES_PER_ACTOR entries');
    assertTrue($bCount === $perLimit, 'After ' . ($perLimit + $extra) . ' entries device b keeps exactly its limit');
    assertTrue(($store['device:a'] ?? []) === [$aEnv['command_id']], 'After ' . ($perLimit + $extra) . ' entries of device b the entry of device a is still there');
    assertTrue(($store['device:stary'] ?? []) === [$oldCmd], 'The entry written before the change stays');
    $listed = array_column(OqlosUribusLogs::listEnvelopes($perDir, $totLimit), 'actor');
    assertTrue(in_array('device:a', $listed, true) && count($listed) === $perLimit + 2, 'The list reaches every kept entry, also the oldest one of device a');
    for ($i = 1; $i <= $perLimit + $extra; $i++) {
        $present = in_array($bCmds[$i], $store['device:b'] ?? [], true);
        assertTrue($i > $extra ? $present : !$present, 'The oldest entries of device b disappear first (nr ' . $i . ')');
    }
    assertTrue(OqlosUribusLogs::getRecord($perDir, $aEnv['log_event_id'])['logs'] === ['log of a'], 'The log of device a still opens');
    assertTrue(OqlosUribusLogs::getRecord($perDir, $oldId)['logs'] === ['stary wpis'], 'An entry written before the change still opens');

    // Above the total bound the oldest entry of the device with the most entries goes first
    $totDir = $tmp . '/total';
    mkdir($totDir, 0700);
    $past2 = time() - 90000;
    $writeDirect = static function (string $dir, string $dev, int $count, int $mtimeBase): array {
        $cmds = [];
        for ($i = 1; $i <= $count; $i++) {
            $cmd = md5('total-' . $dev . '-' . $i);
            $id = 'uribus-log-' . substr($cmd, 0, 16);
            file_put_contents($dir . '/' . $id . '.json', json_encode(['envelope' => [
                'schema' => 'uritime.uribus/v1', 'ok' => true, 'actor' => 'device:' . $dev, 'command_id' => $cmd,
                'log_event_id' => $id, 'replayed' => false, 'status' => 'succeeded', 'subject' => 'urt.oqlos.device.logs',
                'tenant' => 'default', 'uri' => 'proc://uribus/logs/ingest', 'result' => ['ingest_auth' => 'device:' . $dev],
            ], 'logs' => [$dev . ' ' . $i]]));
            touch($dir . '/' . $id . '.json', $mtimeBase + $i);
            $cmds[$i] = $cmd;
        }
        return $cmds;
    };
    $xCmds = $writeDirect($totDir, 'x', $perLimit, $past2);
    $yCount = max(1, $perLimit - 5);
    $yCmds = $writeDirect($totDir, 'y', $yCount, $past2 + 1000);
    $zCount = $totLimit - $perLimit - $yCount + 1;
    assertTrue($zCount >= 2 && $zCount <= $perLimit, 'The scenario of the total bound fits both constants');
    $zCmds = [];
    $zEnv = null;
    for ($i = 1; $i <= $zCount; $i++) {
        $cmd = md5('total-z-' . $i);
        $zEnv = OqlosUribusLogs::ingest($totDir, ['actor' => 'device:z', 'command_id' => $cmd, 'logs' => ['z ' . $i]], 'device:z');
        assertTrue($zEnv['replayed'] === false, "Entry {$i} of device z is stored");
        $zCmds[$i] = $cmd;
    }
    $store2 = $readStore($totDir);
    assertTrue(array_sum(array_map('count', $store2)) === $totLimit, 'Above the total bound the store goes back to MAX_STORED_FILES');
    assertTrue(count($store2['device:x'] ?? []) === $perLimit - 1, 'The device with the most entries gives up one entry');
    assertTrue(!in_array($xCmds[1], $store2['device:x'] ?? [], true), 'The oldest entry of the fullest device disappears');
    assertTrue(in_array($xCmds[2], $store2['device:x'] ?? [], true), 'The next entry of the fullest device stays');
    assertTrue($sameSet($store2['device:y'] ?? [], array_values($yCmds)), 'Device y keeps all its entries');
    assertTrue($sameSet($store2['device:z'] ?? [], array_values($zCmds)), 'Device z keeps all its entries');
    assertTrue(OqlosUribusLogs::getRecord($totDir, $zEnv['log_event_id'])['logs'] === ['z ' . $zCount], 'The entry written over the total bound opens');
    $zEnv2 = OqlosUribusLogs::ingest($totDir, ['actor' => 'device:z', 'command_id' => md5('total-z-again'), 'logs' => ['z again']], 'device:z');
    $store3 = $readStore($totDir);
    assertTrue(array_sum(array_map('count', $store3)) === $totLimit, 'After the next overflow the store stays at MAX_STORED_FILES');
    assertTrue(!in_array($xCmds[2], $store3['device:x'] ?? [], true) && in_array($xCmds[3], $store3['device:x'] ?? [], true), 'The next overflow takes the next oldest entry of the fullest device');
    assertTrue(OqlosUribusLogs::getRecord($totDir, $zEnv2['log_event_id'])['logs'] === ['z again'], 'The newest entry opens after pruning');

    echo "ALL_URIBUS_LOG_TESTS_PASSED\n";
} finally {
    $rm = static function (string $dir) use (&$rm): void {
        foreach (glob($dir . '/{*,.lock}', GLOB_BRACE) ?: [] as $f) {
            if (is_dir($f)) {
                $rm($f);
            } else {
                @unlink($f);
            }
        }
        @rmdir($dir);
    };
    $rm($tmp);
}
