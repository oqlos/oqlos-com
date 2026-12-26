<?php
// SPDX-License-Identifier: Apache-2.0
// Tests for explicit, least-privilege PersonAuth device enrollment in api.oqlos.com.
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosAuth.php';
require __DIR__ . '/local_server.php';
require_once dirname(__DIR__) . '/app/lib/OqlosDeviceTokens.php';
require_once dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php';
require_once dirname(__DIR__) . '/app/lib/OqlosUribusLogs.php';

use Oqlos\Site\OqlosConfigDsl;
use Oqlos\Site\OqlosDeviceTokens;
use Oqlos\Site\OqlosUribusLogs;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/oqlos-device-tokens-test-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$now = 1797960000;

try {
    // 1. Reject unallowlisted client_id
    $r = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_1', 'email' => 'alice@heyasa.com', 'client_id' => 'unknown-app',
    ], ['device_id' => 'sad00006d-5f30', 'scopes' => ['uribus.logs.write'], 'reason' => 'logi z plytki'], [], $now);
    assertTrue(!$r['ok'] && $r['status'] === 403, 'Expected 403 for unknown client_id');

    // 2. Reject wildcard and empty scopes
    foreach ([[], ['*'], ['all'], ['configs.*'], ['admin.write']] as $bad) {
        $r = OqlosDeviceTokens::enrollFromIdentity($tmp, [
            'sub' => 'pa_1', 'email' => 'alice@heyasa.com', 'client_id' => 'cotutorial-cli',
        ], ['device_id' => 'sad00006d-5f30', 'scopes' => $bad, 'reason' => 'test'], [], $now);
        assertTrue(!$r['ok'] && $r['status'] === 400, 'Expected 400 for bad scopes: ' . json_encode($bad));
    }

    // 3. Reject missing reason and >90d TTL
    $r = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_1', 'email' => 'alice@heyasa.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'sad00006d-5f30', 'scopes' => ['uribus.logs.write'], 'reason' => 'no'], [], $now);
    assertTrue(!$r['ok'] && $r['status'] === 400, 'Expected 400 for short reason');

    $r = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_1', 'email' => 'alice@heyasa.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'sad00006d-5f30', 'scopes' => ['uribus.logs.write'], 'reason' => 'test reason', 'days' => 120], [], $now);
    assertTrue(!$r['ok'] && $r['status'] === 400, 'Expected 400 for TTL > 90 days');

    // 4. Valid explicit enrollment binds device_id to one owner_email
    $ok = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_1', 'email' => 'agent@subactor.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'sad00006d-5f30', 'scopes' => ['uribus.logs.write'], 'days' => 30, 'reason' => 'Logi diagnostyczne ESP32'], [], $now);
    assertTrue($ok['ok'] && $ok['status'] === 200, 'Expected valid enrollment');
    $tok = $ok['payload']['device_token'];
    assertTrue(str_starts_with($tok, 'oqd_') && strlen($tok) === 47, 'Unexpected oqd_ format');

    // 5. Reject binding same device_id to another account (1 device = 1 account)
    $conflict = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_2', 'email' => 'other@heyasa.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'sad00006d-5f30', 'scopes' => ['configs.read'], 'reason' => 'Przejęcie'], [], $now);
    assertTrue(!$conflict['ok'] && $conflict['status'] === 409, 'Expected 409 owner conflict');

    // 6. Grant check enforces expiry and never leaks raw token in stored file
    $g = OqlosDeviceTokens::grant($tmp, 'Bearer ' . $tok, $now + 10);
    assertTrue($g !== null && $g['device_id'] === 'sad00006d-5f30' && $g['scopes'] === ['uribus.logs.write'], 'Grant mismatch');
    assertTrue(OqlosDeviceTokens::grant($tmp, 'Bearer ' . $tok, $now + 31 * 86400) === null, 'Expired token should be rejected');
    assertTrue(!str_contains((string)file_get_contents($tmp . '/' . OqlosDeviceTokens::FILE), $tok), 'Raw token must not be stored');

    // 6b. The paged log list keeps the device permissions: with the same filter the API builds
    // for a device token, a device reads only the entries canAccessDevice allows, also with a
    // cursor that the walk handed to another device, and every allowed entry comes exactly once.
    $reg6 = $tmp . '/perm-registry';
    $logs6 = $tmp . '/perm-logs';
    mkdir($reg6, 0700, true);
    mkdir($logs6, 0700, true);
    foreach (['dev-a' => 'lista-a@heyasa.com', 'dev-b' => 'lista-b@heyasa.com'] as $dev6 => $email6) {
        $r6 = OqlosDeviceTokens::enrollFromIdentity($reg6, ['sub' => 'pa_' . $email6, 'email' => $email6, 'client_id' => 'cotutorial-cli'],
            ['device_id' => $dev6, 'scopes' => ['uribus.logs.read'], 'days' => 7, 'reason' => 'test listy logów po stronach'], [], $now);
        assertTrue($r6['ok'] && $r6['status'] === 200, "Enrollment with uribus.logs.read must succeed for {$dev6}");
    }
    $ingest6 = static function (string $dev, string $cmd) use ($logs6): string {
        $env = OqlosUribusLogs::ingest($logs6, ['command_id' => md5($cmd), 'logs' => ['log ' . $cmd]], 'device:' . $dev);
        return (string)$env['log_event_id'];
    };
    $own6 = ['dev-a' => [], 'dev-b' => []];
    foreach (['one', 'two', 'three'] as $n6) {
        $own6['dev-a'][$ingest6('dev-a', 'a-' . $n6)] = true;
        $own6['dev-b'][$ingest6('dev-b', 'b-' . $n6)] = true;
    }
    $reader6 = static function (string $reader) use ($reg6, $now): callable {
        // The same filter the GET /v1/uribus/logs handler builds for a device token.
        return static function (array $env) use ($reg6, $now, $reader): bool {
            $ingestAuth = (string)($env['result']['ingest_auth'] ?? '');
            if (!str_starts_with($ingestAuth, 'device:')) {
                return false;
            }
            return OqlosDeviceTokens::canAccessDevice($reg6, $reader, substr($ingestAuth, 7), 'uribus.logs.read', $now);
        };
    };
    foreach (['dev-a', 'dev-b'] as $dev6) {
        $seen6 = [];
        $cur6 = '';
        $pages6 = 0;
        do {
            $next6 = null;
            $page6 = OqlosUribusLogs::listPage($logs6, 2, '', '', $cur6, $reader6($dev6), $next6);
            $pages6++;
            assertTrue($pages6 <= 3, "The walk of {$dev6} must end");
            foreach ($page6 as $env6) {
                assertTrue(!isset($seen6[$env6['log_event_id']]), "The walk of {$dev6} must return every entry once");
                $seen6[$env6['log_event_id']] = true;
            }
            $cur6 = (string)$next6;
        } while ($cur6 !== '');
        assertTrue($seen6 == $own6[$dev6], "{$dev6} reads exactly its own three entries and nothing of the other device");
    }
    $next6 = null;
    OqlosUribusLogs::listPage($logs6, 2, '', '', '', $reader6('dev-b'), $next6);
    assertTrue(is_string($next6) && $next6 !== '', 'The walk of dev-b hands out a cursor');
    $after6 = null;
    foreach (OqlosUribusLogs::listPage($logs6, 100, '', '', $next6, $reader6('dev-a'), $after6) as $env6) {
        assertTrue(isset($own6['dev-a'][$env6['log_event_id']]), 'dev-a must never receive an entry of dev-b, also with the cursor of dev-b');
    }
    foreach ([$reg6, $logs6] as $dir6) {
        foreach (array_diff(scandir($dir6), ['.', '..']) as $left6) {
            @unlink($dir6 . '/' . $left6);
        }
        @rmdir($dir6);
    }

    // 7. Table & revoke with explicit reason write immutable audit rows
    $rev = OqlosDeviceTokens::revoke($tmp, 'sad00006d-5f30', 'admin:tom@sapletta.com', 'Rotacja po tescie', $now + 20);
    assertTrue($rev['ok'] && $rev['payload']['revoked_count'] === 1, 'Expected 1 revoked');
    assertTrue(OqlosDeviceTokens::grant($tmp, 'Bearer ' . $tok, $now + 30) === null, 'Revoked token must fail');
    $table = OqlosDeviceTokens::listTable($tmp, $now + 30);
    assertTrue($table['devices'][0]['status'] === 'revoked', 'Expected revoked status in table');
    assertTrue(array_column($table['audit'], 'action') === ['device.revoke', 'device.enroll_personauth'], 'Unexpected audit sequence');

    // 7b. A damaged registry stops every change and stays as it was
    $registry = $tmp . '/' . OqlosDeviceTokens::FILE;
    $intact = (string)file_get_contents($registry);
    foreach (['{broken', '', '[]', '{"tokens":5}', '{"tokens":[],"shares":"x"}'] as $damaged) {
        file_put_contents($registry, $damaged);
        foreach ([
            'enroll' => static fn() => OqlosDeviceTokens::enrollFromIdentity($tmp, ['sub' => 'pa_1', 'email' => 'a@example.com', 'client_id' => 'cotutorial-cli'], ['device_id' => 'dev-x', 'scopes' => ['uribus.logs.write'], 'reason' => 'test'], [], $now),
            'revoke' => static fn() => OqlosDeviceTokens::revoke($tmp, 'sad00006d-5f30', 'admin:a', 'powód', $now),
            'share' => static fn() => OqlosDeviceTokens::grantShare($tmp, 'dev-x', 'dev-y', ['uribus.logs.read'], 'admin:a', 'powód', 7, $now),
            'config access' => static fn() => OqlosDeviceTokens::setConfigAccess($tmp, 'dev-x', ['alfa'], 'admin:a', 'powód', $now),
            'grant' => static fn() => OqlosDeviceTokens::grant($tmp, 'Bearer ' . $tok, $now),
        ] as $name => $change) {
            $code = 0;
            try { $change(); } catch (\RuntimeException $e) { $code = $e->getCode(); }
            assertTrue($code === 500, "{$name} must stop on a damaged registry: {$damaged}");
        }
        assertTrue(file_get_contents($registry) === $damaged, 'A damaged registry must stay unchanged');
    }
    file_put_contents($registry, '{"tokens":[]}');
    assertTrue(OqlosDeviceTokens::listTable($tmp, $now)['devices'] === [], 'A registry without the newer fields still opens');
    file_put_contents($registry, $intact);

    // 7c. One account cannot grow the registry without end: at most 5 active tokens
    // per device and 50 per account; expired and revoked tokens never count.
    $lim = sys_get_temp_dir() . '/oqlos-device-limits-test-' . bin2hex(random_bytes(6));
    mkdir($lim, 0700, true);
    $limRegistry = $lim . '/' . OqlosDeviceTokens::FILE;
    $mintDevice = static function (string $deviceId, string $email, int $days = 30, int $at = 0) use ($lim, $now): array {
        return OqlosDeviceTokens::enrollFromIdentity($lim, ['sub' => 'pa_' . $email, 'email' => $email, 'client_id' => 'cotutorial-cli'],
            ['device_id' => $deviceId, 'scopes' => ['uribus.logs.write'], 'days' => $days, 'reason' => 'test limitu tokenów'], [], $at > 0 ? $at : $now);
    };
    for ($i = 1; $i <= 5; $i++) {
        $r = $mintDevice('dev1', 'limiter@heyasa.com');
        assertTrue($r['ok'] && $r['status'] === 200, "dev1 must get active token {$i}/5");
    }
    $shaBefore = hash_file('sha256', $limRegistry);
    $r = $mintDevice('dev1', 'limiter@heyasa.com');
    assertTrue(!$r['ok'] && $r['status'] === 409, 'The sixth active dev1 token must give 409');
    assertTrue(str_contains((string)($r['payload']['error'] ?? ''), 'urządzenia'), 'The 409 must name the device token limit');
    assertTrue(hash_file('sha256', $limRegistry) === $shaBefore, 'A refused sixth token must leave the registry unchanged');
    $rev = OqlosDeviceTokens::revoke($lim, 'dev1', 'admin:a', 'test limitu', $now + 10);
    assertTrue($rev['ok'] && $rev['payload']['revoked_count'] === 5, 'Revoking dev1 must retire all five tokens');
    $r = $mintDevice('dev1', 'limiter@heyasa.com', 30, $now + 20);
    assertTrue($r['ok'] && $r['status'] === 200, 'After revocation a new dev1 token must be issued again');
    for ($i = 1; $i <= 5; $i++) {
        $r = $mintDevice('dev2', 'limiter@heyasa.com', 1, $now);
        assertTrue($r['ok'] && $r['status'] === 200, "dev2 must get active token {$i}/5");
    }
    $r = $mintDevice('dev2', 'limiter@heyasa.com', 1, $now);
    assertTrue(!$r['ok'] && $r['status'] === 409, 'dev2 must hit the same 5-token device limit');
    $r = $mintDevice('dev2', 'limiter@heyasa.com', 1, $now + 2 * 86400);
    assertTrue($r['ok'] && $r['status'] === 200, 'After all five tokens expire a new dev2 token must be issued again');
    for ($devNo = 1; $devNo <= 10; $devNo++) {
        for ($i = 1; $i <= 5; $i++) {
            $r = $mintDevice('bulk-dev-' . $devNo, 'bulk@heyasa.com');
            assertTrue($r['ok'] && $r['status'] === 200, "bulk account must get token {$i}/5 on device {$devNo}/10");
        }
    }
    $r = $mintDevice('bulk-dev-11', 'bulk@heyasa.com');
    assertTrue(!$r['ok'] && $r['status'] === 409, 'The 51st active token of one account must give 409');
    assertTrue(str_contains((string)($r['payload']['error'] ?? ''), 'konta'), 'The 409 must name the account token limit');
    $r = $mintDevice('other-dev', 'other@heyasa.com');
    assertTrue($r['ok'] && $r['status'] === 200, 'Another account must still get its token');
    foreach ([OqlosDeviceTokens::FILE, OqlosDeviceTokens::AUDIT_FILE, '.device-tokens.lock'] as $leftover) {
        @unlink($lim . '/' . $leftover);
    }
    @rmdir($lim);

    // 7d. openapi.json must describe exactly the addresses app/api/index.php handles, in both directions:
    // a handled address missing from the description and a described address nothing handles are both errors.
    $apiSrc = (string)file_get_contents(dirname(__DIR__) . '/app/api/index.php');
    assertTrue($apiSrc !== '', 'app/api/index.php must be readable for the openapi.json comparison');

    // A '#^...$#' route is expanded into every address shape it accepts: '([^/]+)' is one '{}'
    // segment, '(?:...)?' is dropped or kept and '(a|b)' splits into alternatives. Unknown syntax
    // stops the test, so a new routing construct can never silently escape the comparison.
    $expandRoute = static function (string $expr) use (&$expandRoute): array {
        $shapes = [''];
        $i = 0;
        $len = strlen($expr);
        while ($i < $len) {
            $ch = $expr[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $literal = $expr[$i + 1];
                $shapes = array_map(static fn(string $s): string => $s . $literal, $shapes);
                $i += 2;
                continue;
            }
            if ($ch === '(') {
                $depth = 0;
                $close = $i;
                for (; $close < $len; $close++) {
                    if ($expr[$close] === '(') {
                        $depth++;
                    } elseif ($expr[$close] === ')') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    }
                }
                assertTrue($close < $len && $expr[$close] === ')', "Unbalanced route group: {$expr}");
                $inner = substr($expr, $i + 1, $close - $i - 1);
                $next = $close + 1;
                $optional = $next < $len && $expr[$next] === '?';
                if ($optional) {
                    $next++;
                }
                if (str_starts_with($inner, '?:')) {
                    $inner = substr($inner, 2);
                }
                if ($inner === '[^/]+') {
                    $variants = ['{}'];
                } elseif (preg_match('#^[a-z0-9_|]+$#', $inner) === 1) {
                    $variants = explode('|', $inner);
                } elseif (preg_match('#^[a-z0-9_./-]+$#', $inner) === 1) {
                    $variants = [$inner];
                } else {
                    $variants = $expandRoute($inner);
                }
                if ($optional) {
                    $variants[] = '';
                }
                $expanded = [];
                foreach ($shapes as $prefix) {
                    foreach ($variants as $variant) {
                        $expanded[] = $prefix . $variant;
                    }
                }
                $shapes = array_values(array_unique($expanded));
                $i = $next;
                continue;
            }
            assertTrue(!in_array($ch, ['?', '*', '+', '[', ']', '|', ')'], true), "Route syntax the openapi.json comparison cannot expand: {$expr}");
            $shapes = array_map(static fn(string $s): string => $s . $ch, $shapes);
            $i++;
        }
        return $shapes;
    };

    // Handled side: every literal $path === '/...' route plus every anchored preg_match('#^/...$#') route.
    // The bare '/' root only answers the ?op= aliases of described endpoints, so it is no address of its own.
    $handledSet = [];
    preg_match_all('#\$path === \'(/\S+?)\'#', $apiSrc, $literalRoutes);
    foreach ($literalRoutes[1] as $literalPath) {
        $handledSet[$literalPath] = true;
    }
    preg_match_all('~preg_match\(\'#\^(/\S+?)\$#\'~', $apiSrc, $patternRoutes);
    foreach ($patternRoutes[1] as $patternRoute) {
        foreach ($expandRoute($patternRoute) as $shape) {
            $handledSet[$shape] = true;
        }
    }
    assertTrue(count($handledSet) >= 10, 'Too few handled addresses collected from app/api/index.php');

    // Described side: every key of the openapi 'paths' block, normalized with '{}' for each {parameter}.
    $pathsStart = strpos($apiSrc, "'paths' => [");
    $pathsEnd = $pathsStart === false ? false : strpos($apiSrc, "'components' => [", (int)$pathsStart);
    assertTrue($pathsStart !== false && $pathsEnd !== false, 'openapi.json must keep its paths and components blocks');
    $describedSet = [];
    $describedOps = [];
    $currentPath = '';
    foreach (explode("\n", (string)substr($apiSrc, (int)$pathsStart, (int)$pathsEnd - (int)$pathsStart)) as $specLine) {
        if (preg_match('#\'(/\S+?)\'\s*=>\s*\[#', $specLine, $pathMatch) === 1) {
            $currentPath = $pathMatch[1];
            $describedSet[(string)preg_replace('#\{[^}]*\}#', '{}', $currentPath)] = true;
        }
        if (preg_match('#\'(get|post|put|patch|delete)\'\s*=>\s*\[(.*)$#', $specLine, $methodMatch) === 1) {
            $describedOps[strtoupper($methodMatch[1]) . ' ' . $currentPath] = str_contains($methodMatch[2], '\'security\' =>');
        }
    }
    assertTrue(count($describedSet) > 0, 'No described addresses collected from openapi.json');

    $diffAddresses = static function (array $described, array $handled): array {
        return [
            'missing' => array_values(array_diff($handled, $described)),
            'extra' => array_values(array_diff($described, $handled)),
        ];
    };
    $addressDiff = $diffAddresses(array_keys($describedSet), array_keys($handledSet));
    assertTrue($addressDiff['missing'] === [], 'openapi.json does not describe handled addresses: ' . json_encode($addressDiff['missing']));
    assertTrue($addressDiff['extra'] === [], 'openapi.json describes addresses nothing handles: ' . json_encode($addressDiff['extra']));

    // The three device addresses must be described with their method and a required access.
    foreach (['GET /v1/devices', 'POST /v1/devices/enroll-personauth', 'POST /v1/devices/{device_id}/revoke'] as $deviceOp) {
        assertTrue(($describedOps[$deviceOp] ?? false) === true, "openapi.json must describe {$deviceOp} with its method and a security requirement");
    }

    // Proof on copies of the description: a removed address and a ghost address must both be reported.
    $removedCopy = $describedSet;
    unset($removedCopy['/v1/devices']);
    $copyDiff = $diffAddresses(array_keys($removedCopy), array_keys($handledSet));
    assertTrue($copyDiff['missing'] === ['/v1/devices'], 'Removing one address from the description copy must report exactly it as missing');
    $ghostCopy = $describedSet;
    $ghostCopy['/v1/ghost-address'] = true;
    $copyDiff = $diffAddresses(array_keys($ghostCopy), array_keys($handledSet));
    assertTrue($copyDiff['extra'] === ['/v1/ghost-address'], 'An address nothing handles must be reported as extra');

    // 8. HTTP front-controller fails closed on unauthenticated /v1/devices and /v1/devices/enroll-personauth
    $root = dirname(__DIR__);
    $port = localPort('devices over HTTP');
    if ($port !== null) {
        $env = ['OQLOS_PRIVATE_DIR' => $tmp, 'OQLOS_API_TOKEN' => 'full-api-secret', 'OQLOS_URIBUS_READ_TOKEN' => 'log-read-value', 'PATH' => (string)getenv('PATH')];
        $proc = proc_open(['php', '-S', "127.0.0.1:{$port}", $root . '/app/api/index.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
        $req = static function (string $method, string $path, string $bearer = '', string $body = '') use ($port): array {
            $hdr = "Content-Type: application/json\r\n" . ($bearer !== '' ? "Authorization: Bearer {$bearer}\r\n" : '');
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $hdr, 'content' => $body, 'ignore_errors' => true, 'timeout' => 5]]);
            $raw = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
            preg_match('/\s(\d{3})\s/', ($http_response_header ?? ['HTTP/1.1 000 '])[0], $m);
            return [(int)($m[1] ?? 0), $raw];
        };
        try {
            for ($i = 0; $i < 60 && $req('GET', '/healthz')[0] !== 200; $i++) usleep(50000);
            assertTrue($req('GET', '/v1/devices')[0] === 401, 'Expected 401 on unauth GET /v1/devices');
            assertTrue($req('POST', '/v1/devices/enroll-personauth', 'not-pa-tok', '{}')[0] === 401, 'Expected 401 on bad bearer');
            [$st, $body] = $req('GET', '/v1/devices', 'full-api-secret');
            $parsed = json_decode($body, true);
            assertTrue($st === 200 && ($parsed['devices'][0]['device_id'] ?? '') === 'sad00006d-5f30', 'Expected 200 GET /v1/devices with api-token');
            assertTrue(!str_contains($body, $tok), 'Raw token must not appear in /v1/devices');

            // 8a. The log-reading token neither lists nor revokes devices
            assertTrue($req('GET', '/v1/devices', 'log-read-value')[0] === 403, 'The log token must not list devices');
            OqlosDeviceTokens::enrollFromIdentity($tmp, ['sub' => 'pa_c', 'email' => 'c@example.com', 'client_id' => 'cotutorial-cli'],
                ['device_id' => 'cfg-dev', 'scopes' => ['uribus.logs.read'], 'reason' => 'inne uprawnienie'], [], time());
            assertTrue($req('POST', '/v1/devices/cfg-dev/revoke', 'log-read-value', '{"reason":"test"}')[0] === 403, 'The log token must not revoke');
            assertTrue($req('GET', '/v1/uribus/logs', 'log-read-value')[0] === 200, 'The log token still reads logs');

            // 8a2. configs.read opens only the namespaces an administrator assigned
            foreach ([['alfa', 'main'], ['alfa--x', 'main'], ['beta', 'main']] as [$ns, $key]) {
                OqlosConfigDsl::saveConfig($tmp . '/configs', $ns, $key, null, ['name' => $ns], 'test:setup');
            }
            assertTrue(!OqlosDeviceTokens::setConfigAccess($tmp, 'cfg-dev', ['alfa'], 'admin:a', 'bez uprawnienia')['ok'], 'configs.read is required');
            $cfgTok = (string)OqlosDeviceTokens::enrollFromIdentity($tmp, ['sub' => 'pa_c', 'email' => 'c@example.com', 'client_id' => 'cotutorial-cli'],
                ['device_id' => 'cfg-dev', 'scopes' => ['configs.read'], 'reason' => 'odczyt'], [], time())['payload']['device_token'];
            $paths = ['/v1/configs', '/v1/configs/alfa/main', '/v1/configs/alfa/main/view', '/v1/configs/alfa/main/history'];
            foreach ($paths as $p) assertTrue($req('GET', $p, $cfgTok)[0] === 403, "No assignment must refuse {$p}");
            foreach ([['*'], ['all'], ['Alfa'], [''], ['a/b'], [1]] as $bad) {
                assertTrue(OqlosDeviceTokens::setConfigAccess($tmp, 'cfg-dev', $bad, 'admin:a', 'zły zakres')['status'] === 400, 'Bad namespaces: ' . json_encode($bad));
            }
            assertTrue(OqlosDeviceTokens::setConfigAccess($tmp, 'cfg-dev', ['alfa'], 'admin:a', 'odczyt alfa')['ok'], 'Assignment failed');
            foreach ($paths as $p) assertTrue($req('GET', $p, $cfgTok)[0] === 200, "Assigned namespace must open {$p}");
            assertTrue(array_column(json_decode($req('GET', '/v1/configs', $cfgTok)[1], true)['items'], 'namespace') === ['alfa'], 'The list shows only assigned namespaces');
            foreach (['/v1/configs/beta/main', '/v1/configs/beta/main/history', '/v1/configs/beta/main/view', '/v1/configs/alfa--x/main', '/v1/configs/alfa/x--main',
                      '/v1/configs/alfa/missing', '/v1/configs/%62eta/main', '/v1/configs/BETA/main'] as $p) {
                assertTrue($req('GET', $p, $cfgTok)[0] === 403, "Must refuse {$p}");
            }
            assertTrue($req('PUT', '/v1/configs/alfa/main', $cfgTok, '{"dsl":"a = 1"}')[0] === 403, 'A device never writes a configuration');
            assertTrue(count(json_decode($req('GET', '/v1/configs', 'full-api-secret')[1], true)['items']) === 3, 'The API token still lists everything');
            // Other registry changes keep the assignment; revoking the device removes it, also after enrolling again
            OqlosDeviceTokens::enrollFromIdentity($tmp, ['sub' => 'pa_d', 'email' => 'd@example.com', 'client_id' => 'cotutorial-cli'],
                ['device_id' => 'dev-d', 'scopes' => ['configs.read'], 'reason' => 'inne urządzenie'], [], time());
            assertTrue(OqlosDeviceTokens::configNamespaces($tmp, 'cfg-dev') === ['alfa'], 'Assignment must survive another enrollment');
            assertTrue(OqlosDeviceTokens::revoke($tmp, 'cfg-dev', 'admin:a', 'koniec')['ok'], 'Revoke failed');
            $again = (string)OqlosDeviceTokens::enrollFromIdentity($tmp, ['sub' => 'pa_c', 'email' => 'c@example.com', 'client_id' => 'cotutorial-cli'],
                ['device_id' => 'cfg-dev', 'scopes' => ['configs.read'], 'reason' => 'ponownie'], [], time())['payload']['device_token'];
            assertTrue($req('GET', '/v1/configs/alfa/main', $again)[0] === 403, 'A device enrolled again starts without configurations');
            assertTrue(in_array('device.config_access', array_column(OqlosDeviceTokens::listTable($tmp)['audit'], 'action'), true), 'Missing audit entry');

            // 8b. Runtime enforcement of per-device log isolation & explicit cross-account share on /v1/uribus/logs
            $liveNow = time();
            $devA = OqlosDeviceTokens::enrollFromIdentity($tmp, [
                'sub' => 'pa_a', 'email' => 'owner-a@heyasa.com', 'client_id' => 'cotutorial-cli',
            ], ['device_id' => 'dev-a', 'scopes' => ['uribus.logs.write', 'uribus.logs.read'], 'days' => 10, 'reason' => 'Live HTTP A'], [], $liveNow);
            $devB = OqlosDeviceTokens::enrollFromIdentity($tmp, [
                'sub' => 'pa_b', 'email' => 'agent-b@subactor.com', 'client_id' => 'cotutorial-cli',
            ], ['device_id' => 'dev-b', 'scopes' => ['uribus.logs.write'], 'days' => 10, 'reason' => 'Live HTTP B'], [], $liveNow);
            $tokA = (string)$devA['payload']['device_token'];
            $tokB = (string)$devB['payload']['device_token'];
            [$upSt, $upRaw] = $req('POST', '/v1/uribus/logs', $tokA, json_encode(['logs' => ['secret-from-a']]));
            $logIdA = (string)(json_decode($upRaw, true)['log_event_id'] ?? '');
            assertTrue($upSt === 200 && $logIdA !== '', 'Upload from dev-a failed');
            assertTrue((string)(json_decode($upRaw, true)['actor'] ?? '') === 'device:dev-a', 'An omitted actor is saved as the device from the token');
            // Token a with actor=device:dev-b is refused with 422 and writes no new file
            $logFiles = count(glob($tmp . '/uribus-logs/uribus-log-*.json') ?: []);
            assertTrue($req('POST', '/v1/uribus/logs', $tokA, json_encode(['actor' => 'device:dev-b', 'logs' => ['spoof-from-a']]))[0] === 422, 'Token a with actor=device:dev-b must give 422');
            assertTrue(count(glob($tmp . '/uribus-logs/uribus-log-*.json') ?: []) === $logFiles, 'A refused upload writes no new file');
            // ingest_auth stays device:dev-a, so dev-b without read or share MUST be denied!
            assertTrue($req('GET', '/v1/uribus/logs', $tokB)[0] === 403, 'dev-b without read or share must get 403');
            assertTrue($req('GET', '/v1/uribus/logs?device_id=dev-a', $tokB)[0] === 403, 'dev-b asking for dev-a must get 403');
            assertTrue($req('GET', '/v1/uribus/logs/' . $logIdA, $tokB)[0] === 403, 'dev-b reading dev-a record must get 403');
            assertTrue($req('GET', '/v1/uribus/logs/' . $logIdA, $tokA)[0] === 200, 'dev-a must read own record');
            // Grant explicit cross-account share dev-a -> dev-b
            $liveSh = OqlosDeviceTokens::grantShare($tmp, 'dev-a', 'dev-b', ['uribus.logs.read'], 'admin:tom@sapletta.com', 'HTTP share test', 7, $liveNow);
            assertTrue($liveSh['ok'], 'Live share grant failed');
            [$listSt, $listRaw] = $req('GET', '/v1/uribus/logs', $tokB);
            $listItems = json_decode($listRaw, true)['items'] ?? [];
            assertTrue($listSt === 200 && count($listItems) === 1 && $listItems[0]['log_event_id'] === $logIdA, 'dev-b must see shared dev-a log');
            assertTrue($req('GET', '/v1/uribus/logs/' . $logIdA, $tokB)[0] === 200, 'dev-b must read shared dev-a record');
            // Revoke share -> immediate 403
            assertTrue(OqlosDeviceTokens::revokeShare($tmp, (string)$liveSh['payload']['share_id'], 'admin:tom@sapletta.com', 'Done HTTP share', $liveNow + 1)['ok'], 'Live share revoke failed');
            assertTrue($req('GET', '/v1/uribus/logs/' . $logIdA, $tokB)[0] === 403, 'Revoked share must return 403 immediately');
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    // 9. Explicit cross-device / cross-account read-only sharing + effective access + persistence
    $srcOk = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_src', 'email' => 'tom@sapletta.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'rig-main-01', 'scopes' => ['uribus.logs.read', 'configs.read'], 'days' => 30, 'reason' => 'Urządzenie właściciela'], [], $now + 40);
    $dstOk = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_dst', 'email' => 'agent@subactor.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'esp32-agent-02', 'scopes' => ['uribus.logs.write'], 'days' => 30, 'reason' => 'Urządzenie agenta'], [], $now + 41);
    assertTrue($srcOk['ok'] && $dstOk['ok'], 'Expected both devices enrolled');

    // Reject self-share, wildcard/write share, unknown device
    assertTrue(!OqlosDeviceTokens::grantShare($tmp, 'rig-main-01', 'rig-main-01', ['uribus.logs.read'], 'admin:tom@sapletta.com', 'self test', 7, $now + 42)['ok'], 'Expected self-share rejected');
    assertTrue(!OqlosDeviceTokens::grantShare($tmp, 'rig-main-01', 'esp32-agent-02', ['*'], 'admin:tom@sapletta.com', 'wild test', 7, $now + 42)['ok'], 'Expected wildcard share rejected');
    assertTrue(!OqlosDeviceTokens::grantShare($tmp, 'rig-main-01', 'esp32-agent-02', ['uribus.logs.write'], 'admin:tom@sapletta.com', 'write test', 7, $now + 42)['ok'], 'Expected write share rejected');
    assertTrue(!OqlosDeviceTokens::grantShare($tmp, 'missing-01', 'esp32-agent-02', ['uribus.logs.read'], 'admin:tom@sapletta.com', 'missing test', 7, $now + 42)['ok'], 'Expected unknown device rejected');

    assertTrue(!OqlosDeviceTokens::canAccessDevice($tmp, 'esp32-agent-02', 'rig-main-01', 'uribus.logs.read', $now + 42), 'No implicit cross-account access');
    $sh = OqlosDeviceTokens::grantShare($tmp, 'rig-main-01', 'esp32-agent-02', ['uribus.logs.read'], 'admin:tom@sapletta.com', 'Podglad logow diagnostycznych', 14, $now + 45);
    assertTrue($sh['ok'] && $sh['payload']['cross_account'] === true, 'Expected cross-account share created');
    $shareId = (string)$sh['payload']['share_id'];
    assertTrue(OqlosDeviceTokens::canAccessDevice($tmp, 'esp32-agent-02', 'rig-main-01', 'uribus.logs.read', $now + 50), 'Expected explicit read share active');
    assertTrue(!OqlosDeviceTokens::canAccessDevice($tmp, 'esp32-agent-02', 'rig-main-01', 'configs.read', $now + 50), 'Unshared scope must stay denied');

    // Enrolling another device preserves shares
    $thirdOk = OqlosDeviceTokens::enrollFromIdentity($tmp, [
        'sub' => 'pa_src', 'email' => 'tom@sapletta.com', 'client_id' => 'cotutorial-cli',
    ], ['device_id' => 'laptop-03', 'scopes' => ['configs.read'], 'days' => 14, 'reason' => 'Laptop test'], [], $now + 52);
    assertTrue($thirdOk['ok'], 'Third device enroll failed');
    $tblShare = OqlosDeviceTokens::listTable($tmp, $now + 55);
    $activeShares = array_values(array_filter($tblShare['shares'], static fn($s) => $s['status'] === 'active'));
    assertTrue(count($activeShares) === 1 && $activeShares[0]['share_id'] === $shareId, 'Share must survive enroll');
    $agentRow = array_values(array_filter($tblShare['devices'], static fn($r) => $r['device_id'] === 'esp32-agent-02'))[0];
    assertTrue(count($agentRow['effective_access']) === 2 && $agentRow['effective_access'][1]['cross_account'] === true, 'Expected effective_access with cross-account share');

    $shRev = OqlosDeviceTokens::revokeShare($tmp, $shareId, 'admin:tom@sapletta.com', 'Koniec diagnostyki', $now + 60);
    assertTrue($shRev['ok'], 'Share revoke failed');
    assertTrue(!OqlosDeviceTokens::canAccessDevice($tmp, 'esp32-agent-02', 'rig-main-01', 'uribus.logs.read', $now + 65), 'Revoked share must fail');
    $auditActions = array_column(OqlosDeviceTokens::listTable($tmp, $now + 65)['audit'], 'action');
    assertTrue(in_array('device.share_grant', $auditActions, true) && in_array('device.share_revoke', $auditActions, true), 'Missing share audit events');

    // 10. Admin API exposes OpenAPI docs and fails closed on unauthenticated device operations
    $adminPort = localPort('admin devices over HTTP');
    if ($adminPort !== null) {
        $adminEnv = ['OQLOS_PRIVATE_DIR' => $tmp, 'OQLOS_STORE_FILE' => $tmp . '/versions.json', 'PATH' => (string)getenv('PATH')];
        $adminProc = proc_open(['php', '-S', "127.0.0.1:{$adminPort}", $root . '/app/admin/api.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $adminPipes, $root, $adminEnv);
        $adminReq = static function (string $method, string $path, string $body = '') use ($adminPort): array {
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => "Content-Type: application/json\r\n", 'content' => $body, 'ignore_errors' => true, 'timeout' => 5]]);
            $raw = (string)@file_get_contents("http://127.0.0.1:{$adminPort}{$path}", false, $ctx);
            preg_match('/\s(\d{3})\s/', ($http_response_header ?? ['HTTP/1.1 000 '])[0], $m);
            return [(int)($m[1] ?? 0), $raw];
        };
        try {
            for ($i = 0; $i < 60 && $adminReq('GET', '/api.php?op=healthz')[0] !== 200; $i++) usleep(50000);
            [$oaSt, $oaRaw] = $adminReq('GET', '/api.php?op=openapi');
            $oa = json_decode($oaRaw, true);
            assertTrue($oaSt === 200 && isset($oa['paths']['/api.php?op=devices'], $oa['paths']['/api.php?op=devices/revoke'], $oa['paths']['/api.php?op=devices/share'], $oa['paths']['/api.php?op=devices/share/revoke']), 'Admin OpenAPI missing device paths');
            assertTrue($adminReq('GET', '/api.php?op=devices')[0] === 401, 'Expected 401 on unauth admin devices');
            assertTrue($adminReq('POST', '/api.php?op=devices/revoke', '{}')[0] === 401, 'Expected 401 on unauth admin devices/revoke');
            assertTrue(isset($oa['paths']['/api.php?op=devices/config-access']), 'Admin OpenAPI missing config access');
            assertTrue($adminReq('POST', '/api.php?op=devices/config-access', '{}')[0] === 401, 'Expected 401 on unauth config access');
            assertTrue($adminReq('POST', '/api.php?op=devices/share', '{}')[0] === 401, 'Expected 401 on unauth admin devices/share');
            assertTrue($adminReq('POST', '/api.php?op=devices/share/revoke', '{}')[0] === 401, 'Expected 401 on unauth admin devices/share/revoke');
        } finally {
            proc_terminate($adminProc);
            proc_close($adminProc);
        }
    }

    echo "OQLOS_DEVICE_TOKENS_OK\n";
} finally {
    foreach (glob($tmp . '/.*') ?: [] as $f) if (is_file($f)) @unlink($f);
    foreach (glob($tmp . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    foreach (['configs', 'uribus-logs'] as $d) {
        array_map('unlink', glob($tmp . '/' . $d . '/{*,.lock}', GLOB_BRACE) ?: []);
        @rmdir($tmp . '/' . $d);
    }
    @rmdir($tmp);
}
