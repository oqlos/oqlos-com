<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php';
require_once dirname(__DIR__) . '/app/lib/OqlosAuth.php';
require_once dirname(__DIR__) . '/app/lib/OqlosDeviceTokens.php';
require_once __DIR__ . '/local_server.php';

use Oqlos\Site\OqlosConfigDsl;
use Oqlos\Site\OqlosAuth;
use Oqlos\Site\OqlosDeviceTokens;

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
    // 0. Pure namespace slug check: OqlosConfigDsl::isValidNamespace() applies the
    //     exact validateSlug() rules (non-empty after trim+lowercase, slug-safe
    //     characters only, max 64 chars, no '..'), and never throws: an invalid
    //     value returns false where validateSlug() answers 422, so a caller can
    //     probe a namespace without try/catch.
    foreach ([
        'oqllm',
        'Host-Guard',
        'hostguard.linux-host',
        'twinerd_workspaces-1',
        'a',
        str_repeat('a', 64),
        '  Tellmesh  ',
    ] as $validNs) {
        assertTrue(OqlosConfigDsl::isValidNamespace($validNs), "isValidNamespace accepts '{$validNs}'");
        assertTrue(
            OqlosConfigDsl::validateSlug($validNs, 'namespace') === strtolower(trim($validNs)),
            "validateSlug normalizes the same value ('{$validNs}') that isValidNamespace accepts"
        );
    }
    foreach ([
        'empty value' => '',
        'spaces only' => '   ',
        'more than 64 characters' => str_repeat('a', 65),
        'double dot' => 'a..b',
        'leading dash' => '-oqllm',
        'leading dot' => '.oqllm',
        'slash' => 'hostguard/linux-host',
        'space inside' => 'oqllm routing',
        'colon' => 'oq:llm',
    ] as $nsWhy => $invalidNs) {
        assertTrue(!OqlosConfigDsl::isValidNamespace($invalidNs), "isValidNamespace rejects {$nsWhy}");
        $nsSlugRejected = false;
        try {
            OqlosConfigDsl::validateSlug($invalidNs, 'namespace');
        } catch (RuntimeException $e) {
            $nsSlugRejected = ($e->getCode() === 422);
        }
        assertTrue($nsSlugRejected, "validateSlug rejects {$nsWhy} with 422 like isValidNamespace");
    }
    assertTrue(
        OqlosConfigDsl::isValidNamespace('oqllm') && OqlosConfigDsl::isValidNamespace('oqllm'),
        'repeated isValidNamespace calls give the same answer (no state mutation)'
    );

    // 0b. Pure config key check: OqlosConfigDsl::isValidKey() delegates to
    //     isValidNamespace(), so a key follows the exact same rules (non-empty
    //     after trim+lowercase, slug-safe characters only, max 64 chars, no '..')
    //     and the probe never throws; repeated calls answer the same because the
    //     check is pure and mutates no state.
    foreach ([
        'routing',
        'Max-Params',
        'db.pool_max',
        'a',
        str_repeat('k', 64),
        '  pool.max  ',
    ] as $validKey) {
        assertTrue(OqlosConfigDsl::isValidKey($validKey), "isValidKey accepts '{$validKey}'");
        assertTrue(
            OqlosConfigDsl::isValidKey($validKey) === OqlosConfigDsl::isValidNamespace($validKey),
            "isValidKey answers exactly like isValidNamespace for the same value ('{$validKey}')"
        );
    }
    foreach ([
        'empty value' => '',
        'spaces only' => '   ',
        'more than 64 characters' => str_repeat('k', 65),
        'double dot' => 'db..host',
        'leading dash' => '-key',
        'leading dot' => '.key',
        'slash' => 'srv/db',
        'space inside' => 'bad key',
        'colon' => 'a:b',
    ] as $keyWhy => $invalidKey) {
        assertTrue(!OqlosConfigDsl::isValidKey($invalidKey), "isValidKey rejects {$keyWhy}");
        assertTrue(
            OqlosConfigDsl::isValidKey($invalidKey) === OqlosConfigDsl::isValidNamespace($invalidKey),
            "isValidKey answers exactly like isValidNamespace for the same invalid value ({$keyWhy})"
        );
    }
    assertTrue(
        OqlosConfigDsl::isValidKey('db.host') && OqlosConfigDsl::isValidKey('db.host'),
        'repeated isValidKey calls give the same answer (no state mutation)'
    );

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

    // 1b. Dotted keys inside a section belong to that section: [srv] + db.host nests
    //      as srv.db.host, so a three-level configuration is identical after save
    //      (formatDslText), read (parseDslText) and version rollback (which parses
    //      the stored canonical DSL again). Before the fix the dotted key jumped to
    //      the top level, so a rollback replaced srv.db.host with a flat db.host.
    $deepData = ['srv' => ['name' => 'n', 'db' => ['host' => 'h', 'pool' => ['max' => 5]]]];
    $deepDsl = OqlosConfigDsl::formatDslText($deepData);
    $deepRead = OqlosConfigDsl::parseDslText($deepDsl);
    assertTrue($deepRead == $deepData, 'three-level config identical after save and read');
    $deepRollback = OqlosConfigDsl::parseDslText(OqlosConfigDsl::formatDslText($deepRead));
    assertTrue($deepRollback == $deepData, 'three-level config identical after version rollback');
    assertTrue(
        is_string($deepRollback['srv']['name'])
            && is_string($deepRollback['srv']['db']['host'])
            && is_int($deepRollback['srv']['db']['pool']['max']),
        'text values stay strings and numbers stay ints through the DSL round-trip'
    );
    $deepStoreDir = $tmpDir . '/configs-deep';
    mkdir($deepStoreDir, 0700, true);
    OqlosConfigDsl::saveConfig($deepStoreDir, 'deepns', 'deepkey', null, $deepData, 'tester', 'three-level seed');
    $deepStored = OqlosConfigDsl::listConfigs($deepStoreDir);
    assertTrue(
        count($deepStored) === 1 && $deepStored[0]['namespace'] === 'deepns' && $deepStored[0]['key'] === 'deepkey',
        'three-level config persists in the store'
    );

    // Two sections using the same dotted key keep their different values.
    $twoSections = OqlosConfigDsl::parseDslText("[a]\ndb.host = one\n\n[b]\ndb.host = two\n");
    assertTrue(
        ($twoSections['a']['db']['host'] ?? '') === 'one' && ($twoSections['b']['db']['host'] ?? '') === 'two',
        'two sections with the same db.host keep different values'
    );

    // A dotted key before the first section still lands on the top level.
    $beforeSection = OqlosConfigDsl::parseDslText("top.key = t\n\n[sec]\ndb.host = h\n");
    assertTrue(
        ($beforeSection['top']['key'] ?? '') === 't'
            && ($beforeSection['sec']['db']['host'] ?? '') === 'h'
            && !isset($beforeSection['db']),
        'dotted key before the first section stays on the top level'
    );

    // Old files: GET serves the structured data stored with the version, which this
    // parser change does not touch, so a version saved before the change returns the
    // same data as before. Documents without dotted keys inside a section parse
    // exactly as before, and a rollback of an old three-level version now reproduces
    // its saved data instead of flattening the nested keys to the top level.
    assertTrue(OqlosConfigDsl::parseDslText($canonical) == $parsed, 'version saved before the change parses as before');
    $oldThreeLevel = OqlosConfigDsl::parseDslText("[srv]\nname = n\ndb.host = h\ndb.pool.max = 5\n");
    assertTrue($oldThreeLevel == $deepData, 'rollback of an old three-level version reproduces the saved data');
    // 1c. A key with a space (or another character the canonical DSL cannot write)
    //      must be rejected with 422 naming the key at save time. Before the fix such
    //      JSON was stored, but the canonical DSL of that version ("bad key = v") no
    //      longer parsed, so the version could never be rolled back.
    $badKeyStore = $tmpDir . '/configs-badkey';
    mkdir($badKeyStore, 0700, true);
    foreach ([
        ['top level', ['bad key' => 'v']],
        ['in a section', ['srv' => ['bad key' => 'v']]],
        ['third level', ['srv' => ['db' => ['bad key' => 'v']]]],
    ] as [$badWhere, $badKeyData]) {
        $formatRejected = false;
        $formatMsg = '';
        try {
            OqlosConfigDsl::formatDslText($badKeyData);
        } catch (RuntimeException $e) {
            $formatRejected = ($e->getCode() === 422);
            $formatMsg = $e->getMessage();
        }
        assertTrue($formatRejected, 'key with space rejected with 422 ' . $badWhere);
        assertTrue(str_contains($formatMsg, 'bad key'), '422 message names the key ' . $badWhere);
        $jsonRejected = false;
        $jsonMsg = '';
        try {
            OqlosConfigDsl::parseDslText((string)json_encode($badKeyData));
        } catch (RuntimeException $e) {
            $jsonRejected = ($e->getCode() === 422);
            $jsonMsg = $e->getMessage();
        }
        assertTrue($jsonRejected, 'JSON with a space key rejected with 422 ' . $badWhere);
        assertTrue(str_contains($jsonMsg, 'bad key'), 'JSON 422 message names the key ' . $badWhere);
        $badSaveRejected = false;
        try {
            OqlosConfigDsl::saveConfig($badKeyStore, 'badns', 'badkey', null, $badKeyData, 'tester', 'space key');
        } catch (RuntimeException $e) {
            $badSaveRejected = ($e->getCode() === 422 && str_contains($e->getMessage(), 'bad key'));
        }
        assertTrue($badSaveRejected, 'saveConfig rejects a space key with 422 naming the key ' . $badWhere);
    }
    // An empty key and keys with '.', '=' or ']' cannot be written back unchanged
    // either, so saving them returns 422 as well.
    foreach ([
        ['empty key', ['' => 'v']],
        ['dotted key', ['srv' => ['db.host' => 'v']]],
        ['equals key', ['a=b' => 'v']],
        ['bracket key', ['a]b' => 'v']],
    ] as [$badWhat, $oddKeyData]) {
        $oddRejected = false;
        try {
            OqlosConfigDsl::saveConfig($badKeyStore, 'oddns', 'oddkey', null, $oddKeyData, 'tester', $badWhat);
        } catch (RuntimeException $e) {
            $oddRejected = ($e->getCode() === 422);
        }
        assertTrue($oddRejected, 'save with an unrepresentable key (' . $badWhat . ') returns 422');
    }
    assertTrue(
        OqlosConfigDsl::countConfigs($badKeyStore) === 0
            && !OqlosConfigDsl::hasConfig($badKeyStore, 'badns', 'badkey')
            && (glob(rtrim($badKeyStore, '/') . '/*.json') ?: []) === [],
        'rejected saves create no store file and no version'
    );
    // Ordinary keys made of letters, digits, '_' and '-' keep working exactly as before.
    $okKeyData = ['Key_1-a' => ['sub-Key_2' => 'v'], 'plain' => 7];
    $okKeyRead = OqlosConfigDsl::parseDslText(OqlosConfigDsl::formatDslText($okKeyData));
    assertTrue($okKeyRead == $okKeyData, 'ordinary keys round-trip through canonical DSL as before');
    OqlosConfigDsl::saveConfig($badKeyStore, 'okns', 'okkey', null, $okKeyData, 'tester', 'ordinary keys still save');
    assertTrue(OqlosConfigDsl::hasConfig($badKeyStore, 'okns', 'okkey'), 'ordinary keys still persist after rejected saves');
    // 1d. The secret control inspects values only, so a token pasted as a key name
    //      (ghp_ + 36 letters passes the key syntax check) was saved. Every path must
    //      answer 422 and the message — the error text surfaced to the API caller —
    //      must not repeat the key, also when the key is invalid for another reason
    //      at the same time (a space, more than 64 characters). The HTTP harness
    //      sections below skip where no local server can start; this part always runs.
    $ghpKey = 'ghp_' . str_repeat('a', 36);
    assertTrue(OqlosConfigDsl::hasSecretPattern($ghpKey), 'ghp_ + 36 letters is a secret pattern');
    $secretKeyStore = $tmpDir . '/configs-secretkey';
    mkdir($secretKeyStore, 0700, true);
    foreach ([
        ['top level', [$ghpKey => 'v'], $ghpKey . " = v\n"],
        ['nested', ['srv' => [$ghpKey => 'v']], "[srv]\n{$ghpKey} = v\n"],
    ] as [$secretWhere, $secretKeyData, $secretKeyDsl]) {
        foreach ([['JSON', (string)json_encode($secretKeyData)], ['DSL', $secretKeyDsl]] as [$secretFormat, $secretDocument]) {
            $asKeyRejected = false;
            $asKeyMsg = '';
            try {
                OqlosConfigDsl::parseDslText($secretDocument);
            } catch (RuntimeException $e) {
                $asKeyRejected = ($e->getCode() === 422);
                $asKeyMsg = $e->getMessage();
            }
            assertTrue($asKeyRejected, "secret-like key rejected with 422 ({$secretFormat}, {$secretWhere})");
            assertTrue(!str_contains($asKeyMsg, $ghpKey), "422 message does not repeat the secret key ({$secretFormat}, {$secretWhere})");
        }
        $asKeySaveRejected = false;
        $asKeySaveMsg = '';
        try {
            OqlosConfigDsl::saveConfig($secretKeyStore, 'secns', 'seckey', null, $secretKeyData, 'tester', 'secret as key');
        } catch (RuntimeException $e) {
            $asKeySaveRejected = ($e->getCode() === 422);
            $asKeySaveMsg = $e->getMessage();
        }
        assertTrue($asKeySaveRejected, "saving a secret-like key rejected with 422 ({$secretWhere})");
        assertTrue(!str_contains($asKeySaveMsg, $ghpKey), "save 422 message does not repeat the secret key ({$secretWhere})");
    }
    // A [section] header is a top-level key too: [ghp_...] is rejected the same way.
    $asSectionRejected = false;
    $asSectionMsg = '';
    try {
        OqlosConfigDsl::parseDslText("[{$ghpKey}]\nname = v\n");
    } catch (RuntimeException $e) {
        $asSectionRejected = ($e->getCode() === 422);
        $asSectionMsg = $e->getMessage();
    }
    assertTrue($asSectionRejected, 'secret-like [section] rejected with 422');
    assertTrue(!str_contains($asSectionMsg, $ghpKey), 'section 422 message does not repeat the secret key');
    // The key is also invalid for another reason (a space, more than 64 characters):
    // still 422 on every path, and the message still never repeats the key.
    foreach ([
        ['with a space', $ghpKey . ' bad'],
        ['too long', 'ghp_' . str_repeat('b', 61)],
    ] as [$alsoBadWhy, $alsoBadKey]) {
        $alsoBadData = [$alsoBadKey => 'v'];
        foreach ([
            ['JSON', static fn () => OqlosConfigDsl::parseDslText((string)json_encode($alsoBadData))],
            ['DSL', static fn () => OqlosConfigDsl::parseDslText($alsoBadKey . " = v\n")],
            ['format', static fn () => OqlosConfigDsl::formatDslText($alsoBadData)],
            ['save', static fn () => OqlosConfigDsl::saveConfig($secretKeyStore, 'secns', 'seckey', null, $alsoBadData, 'tester', $alsoBadWhy)],
        ] as [$alsoBadPath, $alsoBadAttempt]) {
            $twiceBadRejected = false;
            $twiceBadMsg = '';
            try {
                $alsoBadAttempt();
            } catch (RuntimeException $e) {
                $twiceBadRejected = ($e->getCode() === 422);
                $twiceBadMsg = $e->getMessage();
            }
            assertTrue($twiceBadRejected, "secret-like key ({$alsoBadWhy}) rejected with 422 ({$alsoBadPath})");
            assertTrue(
                !str_contains($twiceBadMsg, $alsoBadKey) && !str_contains($twiceBadMsg, 'ghp_'),
                "422 message does not repeat the secret key ({$alsoBadWhy}, {$alsoBadPath})"
            );
        }
    }
    assertTrue(
        (glob(rtrim($secretKeyStore, '/') . '/*.json') ?: []) === [],
        'rejected secret-like keys leave no store file behind'
    );
    // Ordinary token-like key names keep working exactly as before.
    $tokenishData = ['token_ttl' => 3600, 'secret_name' => 'GH_TOKEN', 'api_key_env' => 'OQLOS_API_KEY'];
    assertTrue(
        OqlosConfigDsl::parseDslText(OqlosConfigDsl::formatDslText($tokenishData)) == $tokenishData,
        'token_ttl, secret_name and api_key_env round-trip through canonical DSL as before'
    );
    OqlosConfigDsl::saveConfig($secretKeyStore, 'tokenish', 'names', null, $tokenishData, 'tester', 'token-like key names');
    assertTrue(OqlosConfigDsl::hasConfig($secretKeyStore, 'tokenish', 'names'), 'token_ttl, secret_name and api_key_env still save as before');
    // 2. Reject raw secrets
    $secretRejected = false;
    try {
        OqlosConfigDsl::parseDslText("api_key = sk-or-v1-1234567890abcdef123456\n");
    } catch (RuntimeException $e) {
        $secretRejected = ($e->getCode() === 422);
    }
    assertTrue($secretRejected, 'raw secret must be rejected with 422');

    foreach ([
        "token = \"glpat-abc12345\"\n",
        "auth = \"Bearer eyJhbGciOiJIUzI1NiJ9\"\n",
    ] as $prefixSecretDsl) {
        $prefixRejected = false;
        try {
            OqlosConfigDsl::parseDslText($prefixSecretDsl);
        } catch (RuntimeException $e) {
            $prefixRejected = ($e->getCode() === 422);
        }
        assertTrue($prefixRejected, 'secret prefix rejected with 422 via hasSecretPattern');
    }

    // 2b. Pure secret-prefix detector: OqlosConfigDsl::hasSecretPattern() (no state mutation)
    foreach ([
        'sk-or-v1-abc123',
        'api_key = "sk-live-short"',
        'ghp_shorttoken',
        'glpat-abc123',
        'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9',
    ] as $secretLike) {
        assertTrue(OqlosConfigDsl::hasSecretPattern($secretLike), 'hasSecretPattern detects a secret prefix');
        assertTrue(OqlosConfigDsl::hasSecretPattern($secretLike), 'hasSecretPattern is pure: a second call returns the same result');
    }
    foreach ([
        '',
        'minis',
        'qwen3.5:9b',
        'max_params = 4b',
    ] as $notSecret) {
        assertTrue(!OqlosConfigDsl::hasSecretPattern($notSecret), 'hasSecretPattern ignores ordinary configuration text');
    }

    foreach ([
        "token = \"glpat-abc12345\"\n",
        "auth = \"Bearer eyJhbGciOiJIUzI1NiJ9\"\n",
    ] as $prefixSecretDsl) {
        $prefixRejected = false;
        try {
            OqlosConfigDsl::parseDslText($prefixSecretDsl);
        } catch (RuntimeException $e) {
            $prefixRejected = ($e->getCode() === 422);
        }
        assertTrue($prefixRejected, 'secret prefix rejected with 422 via hasSecretPattern');
    }

    // 2b. Pure secret-prefix detector: OqlosConfigDsl::hasSecretPattern() (no state mutation)
    foreach ([
        'sk-or-v1-abc123',
        'api_key = "sk-live-short"',
        'ghp_shorttoken',
        'glpat-abc123',
        'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9',
        'sk-0123456789abcdef0123',
    ] as $secretSample) {
        assertTrue(OqlosConfigDsl::hasSecretPattern($secretSample), 'hasSecretPattern detects: ' . $secretSample);
    }
    foreach (['', 'default_host = minis', '[thresholds] swap_pct = 85', 'model = "qwen3.5:9b"'] as $cleanSample) {
        assertTrue(!OqlosConfigDsl::hasSecretPattern($cleanSample), 'hasSecretPattern clean sample: ' . $cleanSample);
    }
    $probeText = 'api_key = sk-live-zz';
    assertTrue(
        OqlosConfigDsl::hasSecretPattern($probeText)
            && OqlosConfigDsl::hasSecretPattern($probeText)
            && $probeText === 'api_key = sk-live-zz',
        'hasSecretPattern is pure and deterministic (repeated calls, input unchanged)'
    );

    // 2c. Pure namespace validator: OqlosConfigDsl::isValidNamespace() mirrors validateSlug rules
    foreach (['oqllm', 'hostguard', 'twinerd', 'tellmesh', 'a', 'n.s-1_x', 'oqlos-com', str_repeat('a', 64)] as $validNs) {
        assertTrue(OqlosConfigDsl::isValidNamespace($validNs), 'isValidNamespace accepts: ' . $validNs);
    }
    foreach (['', '  ', '-lead', '.dot', 'bad ns', 'sla/sh', 'ns..x', 'UPPER..NS', str_repeat('a', 65)] as $invalidNs) {
        assertTrue(!OqlosConfigDsl::isValidNamespace($invalidNs), 'isValidNamespace rejects: ' . $invalidNs);
    }
    foreach (['oqllm', ' HostGuard ', 'bad ns'] as $probeNs) {
        $isValid = OqlosConfigDsl::isValidNamespace($probeNs);
        $validateSlugThrown = false;
        try {
            OqlosConfigDsl::validateSlug($probeNs, 'namespace');
        } catch (RuntimeException $e) {
            $validateSlugThrown = ($e->getCode() === 422);
        }
        assertTrue($isValid !== $validateSlugThrown, 'isValidNamespace mirrors validateSlug() for: ' . $probeNs);
    }
    $nsProbe = 'oqllm';
    assertTrue(
        OqlosConfigDsl::isValidNamespace($nsProbe)
            && OqlosConfigDsl::isValidNamespace($nsProbe)
            && $nsProbe === 'oqllm',
        'isValidNamespace is pure and deterministic (repeated calls, input unchanged)'
    );

    // 2d. validateSlug() delegates validation to isValidNamespace() preserving exact 422 RuntimeException semantics
    foreach (['oqllm', ' HostGuard ', 'n.s-1_x', 'OQLOS-Com'] as $okSlug) {
        assertTrue(OqlosConfigDsl::validateSlug($okSlug, 'namespace') === strtolower(trim($okSlug)), 'validateSlug returns normalized slug for: ' . $okSlug);
    }
    foreach (['', '  ', '-lead', '.dot', 'bad ns', 'sla/sh', 'ns..x', str_repeat('a', 65)] as $badSlug) {
        $slugThrown = false;
        $slugCode = 0;
        $slugMsg = '';
        try {
            OqlosConfigDsl::validateSlug($badSlug, 'key');
        } catch (RuntimeException $e) {
            $slugThrown = true;
            $slugCode = $e->getCode();
            $slugMsg = $e->getMessage();
        }
        assertTrue($slugThrown && $slugCode === 422, 'validateSlug rejects via isValidNamespace with 422 for: ' . $badSlug);
        assertTrue($slugMsg === 'Nieprawidłowy identyfikator key.', 'validateSlug preserves 422 message for: ' . $badSlug);
    }

    // 2e. Pure key validator: OqlosConfigDsl::isValidKey() delegates to isValidNamespace() without side effects
    foreach (['routing', 'linux-host', 'workspaces', 'shares', 'a', 'k.s-1_x', str_repeat('k', 64)] as $validKey) {
        assertTrue(OqlosConfigDsl::isValidKey($validKey), 'isValidKey accepts: ' . $validKey);
    }
    foreach (['', '  ', '-lead', '.dot', 'bad key', 'sla/sh', 'ns..x', str_repeat('k', 65)] as $invalidKey) {
        assertTrue(!OqlosConfigDsl::isValidKey($invalidKey), 'isValidKey rejects: ' . $invalidKey);
    }
    foreach (['oqllm', ' HostGuard ', 'bad key'] as $probeKey) {
        assertTrue(
            OqlosConfigDsl::isValidKey($probeKey) === OqlosConfigDsl::isValidNamespace($probeKey),
            'isValidKey mirrors isValidNamespace for: ' . $probeKey
        );
    }
    $keyProbe = 'routing';
    assertTrue(
        OqlosConfigDsl::isValidKey($keyProbe)
            && OqlosConfigDsl::isValidKey($keyProbe)
            && $keyProbe === 'routing',
        'isValidKey is pure and deterministic (repeated calls, input unchanged)'
    );

    // 2e-ter. HEAD is served exactly like GET: the same status and the same headers, never a body.
    //      The public addresses answer 200 without a token, the token-protected listing keeps
    //      answering 401 to HEAD without credentials, and Allow on the public addresses
    //      advertises both GET and HEAD. Like the harness in 2e-bis below, this section skips
    //      (instead of failing) where no local HTTP server can be started.
    if (!function_exists('proc_open')) {
        fwrite(STDERR, "SKIP: HTTP HEAD tests (proc_open unavailable)\n");
    } else {
        $headPrivate = $tmpDir . '/private-head';
        $headStoreDir = $tmpDir . '/configs-head';
        mkdir($headPrivate, 0700, true);
        mkdir($headStoreDir, 0700, true);
        $headEnv = [
            'OQLOS_PRIVATE_DIR' => $headPrivate,
            'OQLOS_CONFIG_STORE_DIR' => $headStoreDir,
            'OQLOS_URIBUS_LOG_DIR' => $tmpDir . '/uribus-head',
            'OQLOS_API_TOKEN' => 'head-api-' . bin2hex(random_bytes(12)),
            'OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib',
        ];
        $headSpec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $tmpDir . '/head-server.out', 'a'],
            2 => ['file', $tmpDir . '/head-server.err', 'a'],
        ];
        $headPipes = [];
        $headProc = null;
        $headPort = 0;
        for ($headAttempt = 1; $headAttempt <= 3; $headAttempt++) {
            $headPort = localPort('HEAD over HTTP');
            if ($headPort === null) {
                break;
            }
            $headCmd = sprintf(
                'exec %s -S 127.0.0.1:%d %s',
                escapeshellarg(PHP_BINARY),
                $headPort,
                escapeshellarg(dirname(__DIR__) . '/app/api/index.php')
            );
            $headProc = proc_open($headCmd, $headSpec, $headPipes, dirname(__DIR__), $headEnv);
            stopServerAtExit($headProc);
            if (!is_resource($headProc)) {
                $headProc = null;
                continue;
            }
            $headUp = false;
            $headDeadline = microtime(true) + 5.0;
            while (microtime(true) < $headDeadline) {
                $headConn = @fsockopen('127.0.0.1', $headPort, $headErrno, $headErrstr, 0.25);
                if ($headConn !== false) {
                    fclose($headConn);
                    $headUp = true;
                    break;
                }
                usleep(50000);
            }
            if ($headUp) {
                break;
            }
            proc_terminate($headProc);
            proc_close($headProc);
            $headProc = null;
        }
        if ($headProc === null) {
            fwrite(STDERR, "SKIP: HTTP HEAD tests (local server did not start)\n");
        } else {
            $headRequest = static function (string $url, string $httpMethod): array {
                $ctx = stream_context_create(['http' => [
                    'method' => $httpMethod,
                    'timeout' => 5,
                    'ignore_errors' => true,
                ]]);
                unset($http_response_header);
                $respBody = (string)@file_get_contents($url, false, $ctx);
                $respHeaders = isset($http_response_header) ? $http_response_header : [];
                $respStatus = isset($respHeaders[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$respHeaders[0], $statusMatch) === 1
                    ? (int)$statusMatch[1] : 0;
                $respMap = [];
                foreach ($respHeaders as $respLine) {
                    if (strpos($respLine, ':') !== false) {
                        [$hName, $hVal] = explode(':', $respLine, 2);
                        $respMap[strtolower(trim($hName))] = trim($hVal);
                    }
                }
                return [$respStatus, $respBody, $respMap];
            };
            try {
                foreach (['/healthz', '/openapi.json', '/?op=openapi'] as $headTarget) {
                    [$getStat, $getBody, $getMap] = $headRequest('http://127.0.0.1:' . $headPort . $headTarget, 'GET');
                    assertTrue($getStat === 200 && $getBody !== '', 'GET baseline is 200 with a body for ' . $headTarget);
                    [$headStat, $headBody, $headMap] = $headRequest('http://127.0.0.1:' . $headPort . $headTarget, 'HEAD');
                    assertTrue($headStat === 200, 'HEAD ' . $headTarget . ' answers 200 exactly like GET');
                    assertTrue($headBody === '', 'HEAD ' . $headTarget . ' carries no body');
                    assertTrue(
                        ($headMap['content-type'] ?? '') !== '' && ($headMap['content-type'] ?? '') === ($getMap['content-type'] ?? ''),
                        'HEAD ' . $headTarget . ' keeps the GET Content-Type'
                    );
                    assertTrue(
                        ($headMap['cache-control'] ?? '') !== '' && ($headMap['cache-control'] ?? '') === ($getMap['cache-control'] ?? ''),
                        'HEAD ' . $headTarget . ' keeps the GET Cache-Control'
                    );
                }
                [$cfgStat, $cfgBody] = $headRequest('http://127.0.0.1:' . $headPort . '/v1/configs', 'HEAD');
                assertTrue($cfgStat === 401, 'HEAD /v1/configs without a token still answers 401');
                assertTrue($cfgBody === '', 'HEAD /v1/configs carries no body');
                foreach (['/healthz', '/openapi.json', '/?op=openapi'] as $allowTarget) {
                    [$allowStat, , $allowMap] = $headRequest('http://127.0.0.1:' . $headPort . $allowTarget, 'POST');
                    assertTrue($allowStat === 405, 'POST ' . $allowTarget . ' still answers 405');
                    assertTrue(
                        preg_match('/\bGET\b/', $allowMap['allow'] ?? '') === 1
                            && preg_match('/\bHEAD\b/', $allowMap['allow'] ?? '') === 1,
                        'Allow for ' . $allowTarget . ' contains GET and HEAD'
                    );
                }
            } finally {
                proc_terminate($headProc);
                proc_close($headProc);
            }
        }
    }

    // 2e-bis. GET /v1/configs listing parameters: namespace, limit (1-100) and cursor.
    //      Seven configurations in two namespaces drive both the pure helpers
    //      (parseListParams/paginateConfigs) and the real HTTP front controller; without
    //      parameters the response body stays exactly what it was before the change.
    $pgStoreDir = $tmpDir . '/configs-pager';
    mkdir($pgStoreDir, 0700, true);
    $pgExpectedOrder = [];
    foreach (['pager-a' => ['k1', 'k2', 'k3', 'k4'], 'pager-b' => ['k5', 'k6', 'k7']] as $pgNs => $pgKeys) {
        foreach ($pgKeys as $pgKey) {
            OqlosConfigDsl::saveConfig($pgStoreDir, (string)$pgNs, (string)$pgKey, null, ['v' => 1], 'tester', 'seed pager');
            $pgExpectedOrder[] = $pgNs . '/' . $pgKey;
        }
    }
    $pgAll = OqlosConfigDsl::listConfigs($pgStoreDir);
    assertTrue(count($pgAll) === 7, 'pager seed stores seven configs in two namespaces');

    // No parameters: exactly the old listing shape, with no cursor key.
    $pgPlain = OqlosConfigDsl::paginateConfigs($pgAll, OqlosConfigDsl::parseListParams([]));
    assertTrue($pgPlain === ['items' => $pgAll], 'listing without parameters keeps the unchanged plain items list');

    // limit=2 cursor walk: every config exactly once, stable order, last page cursor-less.
    $pgWalk = [];
    $pgCursor = null;
    $pgPages = 0;
    $pgLastHadCursor = null;
    do {
        $pgQuery = ['limit' => '2'];
        if ($pgCursor !== null) {
            $pgQuery['cursor'] = $pgCursor;
        }
        $pgPage = OqlosConfigDsl::paginateConfigs($pgAll, OqlosConfigDsl::parseListParams($pgQuery));
        assertTrue(count($pgPage['items']) >= 1 && count($pgPage['items']) <= 2, 'pure page respects limit=2 and is never empty mid-walk');
        foreach ($pgPage['items'] as $pgItem) {
            $pgWalk[] = $pgItem['namespace'] . '/' . $pgItem['key'];
        }
        $pgPages++;
        $pgLastHadCursor = array_key_exists('cursor', $pgPage);
        $pgCursor = $pgPage['cursor'] ?? null;
        assertTrue($pgPages <= 10, 'pure cursor walk terminates');
    } while ($pgCursor !== null);
    assertTrue($pgWalk === $pgExpectedOrder, 'pure cursor walk returns every config exactly once in stable order');
    assertTrue($pgPages === 4 && $pgLastHadCursor === false, 'pure walk: four pages for seven configs and the last page has no cursor');

    // namespace filter: only its own namespace, and no cursor when there is no limit.
    $pgNsPage = OqlosConfigDsl::paginateConfigs($pgAll, OqlosConfigDsl::parseListParams(['namespace' => 'pager-b']));
    $pgNsIds = [];
    foreach ($pgNsPage['items'] as $pgItem) {
        $pgNsIds[] = $pgItem['namespace'] . '/' . $pgItem['key'];
    }
    assertTrue(
        $pgNsIds === ['pager-b/k5', 'pager-b/k6', 'pager-b/k7'] && !array_key_exists('cursor', $pgNsPage),
        'namespace filter returns only its own namespace'
    );
    $pgGhost = OqlosConfigDsl::paginateConfigs($pgAll, OqlosConfigDsl::parseListParams(['namespace' => 'ghost-ns', 'limit' => '2']));
    assertTrue($pgGhost === ['items' => []], 'valid but unknown namespace yields an empty page without cursor');

    // Malformed parameters are refused with 422, never silently ignored.
    foreach ([
        ['limit' => '0'],
        ['limit' => '101'],
        ['limit' => 'abc'],
        ['limit' => ''],
        ['namespace' => 'BAD NS'],
        ['cursor' => '!!broken!!'],
        ['cursor' => 'garbage'],
        ['cursor' => rtrim(strtr(base64_encode('{"nope":1}'), '+/', '-_'), '=')],
        ['cursor' => rtrim(strtr((string)base64_encode((string)json_encode(['after' => 'no-slash'])), '+/', '-_'), '=')],
    ] as $pgBadQuery) {
        $pgThrown422 = false;
        try {
            OqlosConfigDsl::parseListParams($pgBadQuery);
        } catch (RuntimeException $e) {
            $pgThrown422 = ($e->getCode() === 422);
        }
        assertTrue($pgThrown422, 'invalid listing parameter gives 422: ' . json_encode($pgBadQuery));
    }

    // Device-token scoping composes with the listing parameters exactly like the front
    // controller wires it: only assigned namespaces stay visible, then namespace, limit
    // and cursor apply to that reduced list.
    $pgAllowed = ['pager-a'];
    $pgVisible = array_values(array_filter(
        $pgAll,
        static fn (array $pgItem): bool => in_array($pgItem['namespace'], $pgAllowed, true)
    ));
    $pgDevIds = [];
    $pgDevCursor = null;
    do {
        $pgDevQuery = ['limit' => '2'];
        if ($pgDevCursor !== null) {
            $pgDevQuery['cursor'] = $pgDevCursor;
        }
        $pgDevPage = OqlosConfigDsl::paginateConfigs($pgVisible, OqlosConfigDsl::parseListParams($pgDevQuery));
        foreach ($pgDevPage['items'] as $pgItem) {
            assertTrue($pgItem['namespace'] === 'pager-a', 'device-scoped page never leaves the assigned namespace');
            $pgDevIds[] = $pgItem['namespace'] . '/' . $pgItem['key'];
        }
        $pgDevCursor = $pgDevPage['cursor'] ?? null;
    } while ($pgDevCursor !== null);
    assertTrue($pgDevIds === ['pager-a/k1', 'pager-a/k2', 'pager-a/k3', 'pager-a/k4'], 'device-scoped cursor walk covers the assigned namespace exactly once');
    $pgDevOutside = OqlosConfigDsl::paginateConfigs($pgVisible, OqlosConfigDsl::parseListParams(['namespace' => 'pager-b', 'limit' => '2']));
    assertTrue($pgDevOutside === ['items' => []], 'device-scoped namespace filter cannot reach an unassigned namespace');

    // The same contract over HTTP against the real front controller.
    $pgHttpPrivate = $tmpDir . '/private-pager';
    mkdir($pgHttpPrivate, 0700, true);
    $pgApiToken = 'pg-api-' . bin2hex(random_bytes(12));
    $pgFetch = static function (string $url, array $reqHeaders = []): array {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => implode("\r\n", $reqHeaders),
        ]]);
        unset($http_response_header);
        $respBody = (string)@file_get_contents($url, false, $ctx);
        $respHeaders = isset($http_response_header) ? $http_response_header : [];
        $respStatus = isset($respHeaders[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$respHeaders[0], $statusMatch) === 1
            ? (int)$statusMatch[1] : 0;
        return [$respStatus, $respBody];
    };
    if (!function_exists('proc_open')) {
        fwrite(STDERR, "SKIP: HTTP listing-parameter tests (proc_open unavailable)\n");
    } else {
        $pgHttpEnv = [
            'OQLOS_PRIVATE_DIR' => $pgHttpPrivate,
            'OQLOS_CONFIG_STORE_DIR' => $pgStoreDir,
            'OQLOS_URIBUS_LOG_DIR' => $tmpDir . '/uribus-pager',
            'OQLOS_API_TOKEN' => $pgApiToken,
            'OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib',
        ];
        $pgSpec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $tmpDir . '/pg-server.out', 'a'],
            2 => ['file', $tmpDir . '/pg-server.err', 'a'],
        ];
        $pgPipes = [];
        $pgServerProc = null;
        $pgServerPort = 0;
        for ($pgAttempt = 1; $pgAttempt <= 5; $pgAttempt++) {
            $pgServerPort = localPort('listing parameters over HTTP');
            if ($pgServerPort === null) {
                break;
            }
            $pgCmd = sprintf(
                'exec %s -S 127.0.0.1:%d %s',
                escapeshellarg(PHP_BINARY),
                $pgServerPort,
                escapeshellarg(dirname(__DIR__) . '/app/api/index.php')
            );
            $pgServerProc = proc_open($pgCmd, $pgSpec, $pgPipes, dirname(__DIR__), $pgHttpEnv);
            stopServerAtExit($pgServerProc);
            if (!is_resource($pgServerProc)) {
                $pgServerProc = null;
                continue;
            }
            $pgUp = false;
            $pgDeadline = microtime(true) + 8.0;
            while (microtime(true) < $pgDeadline) {
                [$pgProbeStatus] = $pgFetch('http://127.0.0.1:' . $pgServerPort . '/healthz');
                if ($pgProbeStatus === 200) {
                    $pgUp = true;
                    break;
                }
                if (!proc_get_status($pgServerProc)['running']) {
                    break;
                }
                usleep(100000);
            }
            if ($pgUp) {
                break;
            }
            proc_terminate($pgServerProc);
            proc_close($pgServerProc);
            $pgServerProc = null;
        }
        if ($pgServerProc === null) {
            fwrite(STDERR, "SKIP: HTTP listing-parameter tests (local server did not start)\n");
        } else {
            try {
                $pgAuth = ['Authorization: Bearer ' . $pgApiToken];
                $pgBase = 'http://127.0.0.1:' . $pgServerPort;

                // Without parameters the response body is identical to the pre-change one.
                [$pgPlainStatus, $pgPlainBody] = $pgFetch($pgBase . '/v1/configs', $pgAuth);
                $pgPlainJson = json_decode($pgPlainBody, true);
                assertTrue($pgPlainStatus === 200, 'HTTP GET /v1/configs without parameters is 200');
                assertTrue(
                    $pgPlainJson === ['ok' => true, 'schema' => OqlosConfigDsl::SCHEMA, 'items' => $pgAll],
                    'HTTP GET /v1/configs without parameters returns the unchanged response body'
                );

                // namespace returns only its own namespace.
                [$pgNsStatus, $pgNsBody] = $pgFetch($pgBase . '/v1/configs?namespace=pager-a', $pgAuth);
                $pgNsJson = json_decode($pgNsBody, true);
                $pgNsItems = is_array($pgNsJson['items'] ?? null) ? $pgNsJson['items'] : [];
                $pgNsHttpIds = [];
                foreach ($pgNsItems as $pgItem) {
                    $pgNsHttpIds[] = $pgItem['namespace'] . '/' . $pgItem['key'];
                }
                assertTrue(
                    $pgNsStatus === 200 && $pgNsHttpIds === ['pager-a/k1', 'pager-a/k2', 'pager-a/k3', 'pager-a/k4'],
                    'HTTP namespace parameter returns only its own namespace'
                );

                // limit=2 cursor walk over HTTP: every config exactly once, stable order.
                $pgHttpWalk = [];
                $pgHttpCursor = null;
                $pgHttpPages = 0;
                $pgHttpLastHadCursor = null;
                do {
                    $pgPageUrl = $pgBase . '/v1/configs?limit=2'
                        . ($pgHttpCursor !== null ? '&cursor=' . rawurlencode($pgHttpCursor) : '');
                    [$pgWalkStatus, $pgWalkBody] = $pgFetch($pgPageUrl, $pgAuth);
                    $pgWalkJson = json_decode($pgWalkBody, true);
                    assertTrue(
                        $pgWalkStatus === 200 && is_array($pgWalkJson) && is_array($pgWalkJson['items'] ?? null),
                        'HTTP cursor page responds 200 with an items list'
                    );
                    assertTrue(count($pgWalkJson['items']) >= 1 && count($pgWalkJson['items']) <= 2, 'HTTP cursor page respects limit=2');
                    foreach ($pgWalkJson['items'] as $pgItem) {
                        $pgHttpWalk[] = $pgItem['namespace'] . '/' . $pgItem['key'];
                    }
                    $pgHttpPages++;
                    $pgHttpLastHadCursor = array_key_exists('cursor', $pgWalkJson);
                    $pgHttpCursor = $pgWalkJson['cursor'] ?? null;
                    assertTrue($pgHttpPages <= 10, 'HTTP cursor walk terminates');
                } while ($pgHttpCursor !== null);
                assertTrue($pgHttpWalk === $pgExpectedOrder, 'HTTP cursor walk returns every config exactly once in stable order');
                assertTrue($pgHttpPages === 4 && $pgHttpLastHadCursor === false, 'HTTP walk: the last page has no cursor');

                // Invalid parameters answer 422 instead of silently widening the listing.
                foreach ([
                    'limit=0',
                    'limit=101',
                    'limit=abc',
                    'cursor=' . rawurlencode('!!broken!!'),
                    'cursor=garbage',
                    'namespace=' . rawurlencode('BAD NS'),
                ] as $pgBadQueryString) {
                    [$pgBadStatus] = $pgFetch($pgBase . '/v1/configs?' . $pgBadQueryString, $pgAuth);
                    assertTrue($pgBadStatus === 422, "HTTP invalid listing parameter gives 422: {$pgBadQueryString}");
                }

                // A device token sees only its assigned namespaces, also with namespace,
                // limit and cursor.
                $pgEnroll = OqlosDeviceTokens::enrollFromIdentity(
                    $pgHttpPrivate,
                    ['sub' => 'pager-sub', 'email' => 'pager-device@example.pl', 'client_id' => 'cotutorial-cli'],
                    ['device_id' => 'pg-dev-1', 'scopes' => ['configs.read'], 'days' => 10, 'reason' => 'listing test'],
                    [],
                    time()
                );
                assertTrue($pgEnroll['ok'] === true, 'the test device is enrolled');
                $pgDevToken = (string)$pgEnroll['payload']['device_token'];
                assertTrue($pgFetch($pgBase . '/v1/configs?limit=2', ['Authorization: Bearer ' . $pgDevToken])[0] === 403, 'a device without a namespace gets 403');
                $pgAccess = OqlosDeviceTokens::setConfigAccess($pgHttpPrivate, 'pg-dev-1', ['pager-a'], 'admin:tester', 'listing test', time());
                assertTrue($pgAccess['ok'] === true, 'the administrator assigns one namespace');
                $pgDevAuth = ['Authorization: Bearer ' . $pgDevToken];
                $pgDevHttpIds = [];
                $pgDevHttpCursor = null;
                $pgDevHttpPages = 0;
                do {
                    $pgDevUrl = $pgBase . '/v1/configs?limit=2'
                        . ($pgDevHttpCursor !== null ? '&cursor=' . rawurlencode($pgDevHttpCursor) : '');
                    [$pgDevStatus, $pgDevBody] = $pgFetch($pgDevUrl, $pgDevAuth);
                    $pgDevJson = json_decode($pgDevBody, true);
                    assertTrue(
                        $pgDevStatus === 200 && is_array($pgDevJson) && is_array($pgDevJson['items'] ?? null),
                        'device token page responds 200 with an items list'
                    );
                    foreach ($pgDevJson['items'] as $pgItem) {
                        assertTrue($pgItem['namespace'] === 'pager-a', 'device token page never leaves the assigned namespace');
                        $pgDevHttpIds[] = $pgItem['namespace'] . '/' . $pgItem['key'];
                    }
                    $pgDevHttpPages++;
                    assertTrue($pgDevHttpPages <= 10, 'device token cursor walk terminates');
                    $pgDevHttpCursor = $pgDevJson['cursor'] ?? null;
                } while ($pgDevHttpCursor !== null);
                assertTrue(
                    $pgDevHttpIds === ['pager-a/k1', 'pager-a/k2', 'pager-a/k3', 'pager-a/k4'],
                    'device token cursor walk covers exactly the assigned namespace'
                );
                [$pgDevNsStatus, $pgDevNsBody] = $pgFetch($pgBase . '/v1/configs?namespace=pager-a&limit=2', $pgDevAuth);
                $pgDevNsJson = json_decode($pgDevNsBody, true);
                assertTrue(
                    $pgDevNsStatus === 200
                        && count(is_array($pgDevNsJson['items'] ?? null) ? $pgDevNsJson['items'] : []) === 2
                        && ($pgDevNsJson['items'][0]['namespace'] ?? '') === 'pager-a'
                        && isset($pgDevNsJson['cursor']),
                    'device token honors namespace and limit inside the assignment'
                );
                [$pgDevOutStatus, $pgDevOutBody] = $pgFetch($pgBase . '/v1/configs?namespace=pager-b&limit=2', $pgDevAuth);
                $pgDevOutJson = json_decode($pgDevOutBody, true);
                assertTrue(
                    $pgDevOutStatus === 200
                        && ($pgDevOutJson['items'] ?? null) === []
                        && !array_key_exists('cursor', (array)$pgDevOutJson),
                    'device token cannot list an unassigned namespace even when asking explicitly'
                );
            } finally {
                proc_terminate($pgServerProc);
                proc_close($pgServerProc);
            }
        }
    }

    // 2f. Lazy admin sessions: the server-side session must be started only for clients
    //      that present the admin session cookie oqlos_admin_sid, so anonymous API
    //      requests never create a session file nor receive a Set-Cookie header.
    assertTrue(OqlosAuth::hasSessionCookie([]) === false, 'hasSessionCookie([]) is false');
    assertTrue(OqlosAuth::hasSessionCookie(['other' => 'x']) === false, 'hasSessionCookie ignores unrelated cookies');
    assertTrue(OqlosAuth::hasSessionCookie(['oqlos_admin_sid' => '']) === false, 'hasSessionCookie rejects an empty sid');
    assertTrue(OqlosAuth::hasSessionCookie(['oqlos_admin_sid' => 'abc123']) === true, 'hasSessionCookie accepts the admin sid cookie');
    $cookieProbe = ['oqlos_admin_sid' => 'abc123'];
    assertTrue(
        OqlosAuth::hasSessionCookie($cookieProbe)
            && OqlosAuth::hasSessionCookie($cookieProbe)
            && $cookieProbe === ['oqlos_admin_sid' => 'abc123'],
        'hasSessionCookie is pure and deterministic (repeated calls, input unchanged)'
    );
    assertTrue(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/api/index.php'), 'OqlosAuth::hasSessionCookie() ? OqlosAuth::actor() : null'),
        'api/index.php resolves the PersonAuth session only when its cookie was sent'
    );
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $cliSessDir = $tmpDir . '/auth-sessions-cli';
    mkdir($cliSessDir, 0700, true);
    $prevCookies = $_COOKIE;
    $prevSavePath = session_save_path();
    $prevSaveHandler = (string)ini_get('session.save_handler');
    try {
        ini_set('session.save_handler', 'files');
        session_save_path($cliSessDir);
        $_COOKIE = [];
        $anonActor = OqlosAuth::actor();
        assertTrue($anonActor === null, 'actor() without cookie and token is null');
        assertTrue(session_status() !== PHP_SESSION_ACTIVE, 'actor() must not start a session when the client sent no cookie');
        assertTrue((glob($cliSessDir . '/sess_*') ?: []) === [], 'actor() without cookie creates no session file');
        $seedSid = bin2hex(random_bytes(16));
        session_id($seedSid);
        session_start();
        $_SESSION['admin'] = ['sub' => 'test-sub', 'email' => 'info@prototypowanie.pl', 'exp' => time() + 3600];
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        session_write_close();
        $_COOKIE = ['oqlos_admin_sid' => $seedSid];
        session_id($seedSid);
        $adminActor = OqlosAuth::actor();
        assertTrue(
            is_array($adminActor) && ($adminActor['email'] ?? '') === 'info@prototypowanie.pl',
            'actor() restores the admin from a presented session cookie'
        );
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $unknownSid = str_repeat('f', 32);
        $_COOKIE = ['oqlos_admin_sid' => $unknownSid];
        session_id($unknownSid);
        $unknownActor = OqlosAuth::actor();
        assertTrue($unknownActor === null, 'actor() is null for an unknown session cookie');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // The admin panel keeps its PersonAuth login flow: csrfToken() still opens a
        // brand-new session for a browser that sent no cookie at all.
        $_COOKIE = [];
        $adminCsrf = OqlosAuth::csrfToken();
        assertTrue(OqlosAuth::isValidCsrfFormat($adminCsrf), 'admin panel csrfToken() still issues a token without any cookie');
        assertTrue(session_status() === PHP_SESSION_ACTIVE, 'admin panel login session still starts as before');
        session_write_close();
    } finally {
        $_COOKIE = $prevCookies;
        if (is_string($prevSavePath)) {
            session_save_path($prevSavePath);
        }
        ini_set('session.save_handler', $prevSaveHandler);
        foreach (glob($cliSessDir . '/*') ?: [] as $cliLeftover) {
            @unlink($cliLeftover);
        }
        @rmdir($cliSessDir);
    }
    // 2g. HTTP-level laziness against the real API front controller: anonymous calls
    //      return 401 without Set-Cookie and without creating a session file, an
    //      invalid Bearer token behaves the same, a valid admin cookie returns 200
    //      and an unknown session cookie returns 401.
    $httpSessDir = $tmpDir . '/auth-sessions-http';
    $httpPrivateDir = $tmpDir . '/private-http';
    $httpConfigDir = $tmpDir . '/configs-http';
    $httpServerProc = null;
    $httpServerPort = 0;
    $fetchHttp = static function (string $url, array $reqHeaders = []): array {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => implode("\r\n", $reqHeaders),
        ]]);
        unset($http_response_header);
        $respBody = (string)@file_get_contents($url, false, $ctx);
        $respHeaders = isset($http_response_header) ? $http_response_header : [];
        $respStatus = isset($respHeaders[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$respHeaders[0], $statusMatch) === 1
            ? (int)$statusMatch[1] : 0;
        $respSetCookie = false;
        foreach ($respHeaders as $respHeader) {
            if (stripos((string)$respHeader, 'Set-Cookie:') === 0) {
                $respSetCookie = true;
            }
        }
        return [$respStatus, $respSetCookie, $respBody];
    };
    if (!function_exists('proc_open')) {
        fwrite(STDERR, "SKIP: HTTP admin-session laziness tests (proc_open unavailable)\n");
    } else {
        mkdir($httpSessDir, 0700, true);
        mkdir($httpPrivateDir, 0700, true);
        mkdir($httpConfigDir, 0700, true);
        $httpEnv = [
            'OQLOS_PRIVATE_DIR' => $httpPrivateDir,
            'OQLOS_CONFIG_STORE_DIR' => $httpConfigDir,
            'OQLOS_URIBUS_LOG_DIR' => $tmpDir . '/uribus-http',
            'OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib',
        ];
        $httpSpec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $tmpDir . '/http-server.out', 'a'],
            2 => ['file', $tmpDir . '/http-server.err', 'a'],
        ];
        $httpPipes = [];
        for ($httpAttempt = 1; $httpAttempt <= 5; $httpAttempt++) {
            $httpServerPort = localPort('admin sessions over HTTP');
            if ($httpServerPort === null) {
                break;
            }
            $httpCmd = sprintf(
                'exec %s -d session.save_handler=files -d session.save_path=%s -d session.serialize_handler=php -S 127.0.0.1:%d %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($httpSessDir),
                $httpServerPort,
                escapeshellarg(dirname(__DIR__) . '/app/api/index.php')
            );
            $httpServerProc = proc_open($httpCmd, $httpSpec, $httpPipes, dirname(__DIR__), $httpEnv);
            stopServerAtExit($httpServerProc);
            if (!is_resource($httpServerProc)) {
                $httpServerProc = null;
                continue;
            }
            $httpUp = false;
            $httpDeadline = microtime(true) + 8.0;
            while (microtime(true) < $httpDeadline) {
                [$probeStatus] = $fetchHttp('http://127.0.0.1:' . $httpServerPort . '/healthz');
                if ($probeStatus === 200) {
                    $httpUp = true;
                    break;
                }
                if (!proc_get_status($httpServerProc)['running']) {
                    break;
                }
                usleep(100000);
            }
            if ($httpUp) {
                break;
            }
            proc_terminate($httpServerProc);
            proc_close($httpServerProc);
            $httpServerProc = null;
        }
        if ($httpServerProc === null) {
            fwrite(STDERR, "SKIP: HTTP admin-session laziness tests (local server did not start)\n");
        } else {
            $httpBase = 'http://127.0.0.1:' . $httpServerPort;
            [$anonStatus, $anonSetCookie] = $fetchHttp($httpBase . '/v1/configs');
            $anonSessFiles = glob($httpSessDir . '/sess_*') ?: [];
            [$badStatus, $badSetCookie] = $fetchHttp($httpBase . '/v1/configs', ['Authorization: Bearer definitely-invalid-token']);
            $badSessFiles = glob($httpSessDir . '/sess_*') ?: [];
            $httpSid = bin2hex(random_bytes(16));
            $httpAdmin = ['sub' => 'http-sub', 'email' => 'info@prototypowanie.pl', 'exp' => time() + 3600];
            file_put_contents($httpSessDir . '/sess_' . $httpSid, 'admin|' . serialize($httpAdmin));
            [$okStatus, , $okBody] = $fetchHttp($httpBase . '/v1/configs', ['Cookie: oqlos_admin_sid=' . $httpSid]);
            [$unkStatus] = $fetchHttp($httpBase . '/v1/configs', ['Cookie: oqlos_admin_sid=' . str_repeat('e', 32)]);
            proc_terminate($httpServerProc);
            proc_close($httpServerProc);
            $httpServerProc = null;
            assertTrue($anonStatus === 401, 'HTTP anonymous GET /v1/configs returns 401');
            assertTrue(!$anonSetCookie, 'HTTP anonymous GET /v1/configs sends no Set-Cookie');
            assertTrue($anonSessFiles === [], 'HTTP anonymous request creates no session file');
            assertTrue($badStatus === 401, 'HTTP GET /v1/configs with an invalid Bearer token returns 401');
            assertTrue(!$badSetCookie, 'HTTP GET /v1/configs with an invalid Bearer token sends no Set-Cookie');
            assertTrue($badSessFiles === [], 'HTTP invalid-token request creates no session file');
            assertTrue($okStatus === 200, 'HTTP GET /v1/configs with a valid admin cookie returns 200');
            assertTrue(str_contains($okBody, '"ok":true'), 'HTTP admin cookie request returns the config list payload');
            assertTrue($unkStatus === 401, 'HTTP GET /v1/configs with an unknown session cookie returns 401');
            foreach (glob($httpSessDir . '/*') ?: [] as $httpLeftover) {
                @unlink($httpLeftover);
            }
            @rmdir($httpSessDir);
            @rmdir($httpPrivateDir);
            @rmdir($httpConfigDir);
            @unlink($tmpDir . '/http-server.out');
            @unlink($tmpDir . '/http-server.err');
        }
    }

    // 3. Atomic versioning, optimistic locking (409), history, rollback
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, 'oqllm', 'routing') === false, 'hasConfig returns false before save');
    assertTrue(OqlosConfigDsl::countConfigs($tmpDir) === 0, 'countConfigs returns 0 on empty store');
    $v1 = OqlosConfigDsl::saveConfig($tmpDir, 'oqllm', 'routing', $dsl, null, 'admin:test@local', 'Initial');
    assertTrue($v1['version'] === 1, 'v1 version=1');
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, 'oqllm', 'routing') === true, 'hasConfig returns true after save');
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, ' OQLLM ', 'ROUTING') === true, 'hasConfig normalizes case and whitespace');
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, 'oqllm', 'missing') === false, 'hasConfig returns false for missing key');
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, '../bad', 'routing') === false, 'hasConfig returns false for invalid namespace');
    assertTrue(OqlosConfigDsl::hasConfig($tmpDir, '', 'routing') === false, 'hasConfig returns false for empty namespace');
    assertTrue(OqlosConfigDsl::countConfigs($tmpDir) === 1, 'countConfigs returns 1 after saving one config');
    assertTrue(OqlosConfigDsl::countConfigs($tmpDir . '/nonexistent') === 0, 'countConfigs returns 0 for nonexistent store dir');
    assertTrue(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/api/index.php'), 'OqlosConfigDsl::countConfigs($configStoreDir)'),
        'api/index.php /healthz delegates configs_count to OqlosConfigDsl::countConfigs'
    );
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

    // 3a. Read-only listNamespaces(): sorted unique namespaces derived from listConfigs()
    assertTrue(OqlosConfigDsl::listNamespaces($tmpDir) === ['oqllm'], 'listNamespaces returns sole saved namespace');
    assertTrue(OqlosConfigDsl::listNamespaces($tmpDir . '/nonexistent') === [], 'listNamespaces returns [] for nonexistent store dir');
    OqlosConfigDsl::saveConfig($tmpDir, 'HostGuard', 'linux-host', "[thresholds]\nswap_pct = 85\n", null, 'admin:test@local', 'Seed listNamespaces');
    OqlosConfigDsl::saveConfig($tmpDir, 'oqllm', 'thresholds', "limit = 5\n", null, 'admin:test@local', 'Seed listNamespaces');
    $nsStoreFiles = glob(rtrim($tmpDir, '/') . '/*.json') ?: [];
    sort($nsStoreFiles);
    $nsSnapshot = static function (array $files): array {
        $snap = [];
        foreach ($files as $nsFile) {
            $snap[$nsFile] = hash_file('sha256', $nsFile) . '|' . filemtime($nsFile);
        }
        return $snap;
    };
    $nsSnapshotBefore = $nsSnapshot($nsStoreFiles);
    $nsList = OqlosConfigDsl::listNamespaces($tmpDir);
    assertTrue($nsList === ['hostguard', 'oqllm'], 'listNamespaces returns sorted unique namespaces');
    assertTrue(OqlosConfigDsl::listNamespaces($tmpDir) === $nsList, 'listNamespaces is deterministic across repeated calls');
    assertTrue($nsSnapshot($nsStoreFiles) === $nsSnapshotBefore, 'listNamespaces does not mutate store files');

    // 3b. Pure quoted sha256 ETag computed from record hash or canonical payload
    $etagV1 = OqlosConfigDsl::computeEtag($v1);
    assertTrue($etagV1 === '"sha256:' . $v1['sha256'] . '"', 'computeEtag quotes stored record sha256');
    assertTrue(OqlosConfigDsl::computeEtag(['sha256' => 'sha256:' . $v1['sha256']]) === $etagV1, 'computeEtag strips sha256: prefix');
    assertTrue(OqlosConfigDsl::computeEtag(['data' => $v1['data']]) === $etagV1, 'computeEtag from structured data matches record digest');
    assertTrue(OqlosConfigDsl::computeEtag(['dsl_text' => $v1['dsl_text']]) === $etagV1, 'computeEtag from canonical dsl_text matches record digest');
    assertTrue(OqlosConfigDsl::computeEtag($v2) === '"sha256:' . hash('sha256', OqlosConfigDsl::formatDslText($v2['data'])) . '"', 'computeEtag consistent with canonical payload digest');

    // 3c. Private on-disk permissions: files 0600, store directory 0700, no temp leftovers
    $permStore = $tmpDir . '/perm-store';
    $permConfigFile = static function (string $storeDir): string {
        $jsonFiles = glob(rtrim($storeDir, '/') . '/*.json') ?: [];
        assertTrue(count($jsonFiles) === 1, 'exactly one JSON config file expected in permission store');
        return (string)$jsonFiles[0];
    };
    $permLeftovers = static function (string $storeDir): array {
        return array_values(array_filter(
            scandir($storeDir) ?: [],
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..' && $entry !== '.lock' && !str_ends_with($entry, '.json')
        ));
    };
    $permPrevUmask = umask(000);
    try {
        OqlosConfigDsl::saveConfig($permStore, 'hostguard', 'linux-host', "[thresholds]\nswap_pct = 85\n", null, 'admin:test@local', 'Perm v1');
        clearstatcache();
        assertTrue((fileperms($permStore) & 0777) === 0700, 'store directory is 0700 under umask 000');
        $permFile = $permConfigFile($permStore);
        assertTrue((fileperms($permFile) & 0777) === 0600, 'config file is 0600 after first save under umask 000');
        assertTrue($permLeftovers($permStore) === [], 'no temporary file remains after first save');

        OqlosConfigDsl::saveConfig($permStore, 'hostguard', 'linux-host', "[thresholds]\nswap_pct = 90\n", null, 'admin:test@local', 'Perm v2');
        clearstatcache();
        assertTrue((fileperms($permFile) & 0777) === 0600, 'config file stays 0600 after second save');

        OqlosConfigDsl::rollbackConfig($permStore, 'hostguard', 'linux-host', 1, 'admin:test@local');
        clearstatcache();
        assertTrue((fileperms($permFile) & 0777) === 0600, 'config file stays 0600 after rollback');

        chmod($permFile, 0644);
        clearstatcache(true, $permFile);
        assertTrue((fileperms($permFile) & 0777) === 0644, 'precondition: existing config file loosened to 0644');
        OqlosConfigDsl::saveConfig($permStore, 'hostguard', 'linux-host', "[thresholds]\nswap_pct = 95\n", null, 'admin:test@local', 'Perm tighten');
        clearstatcache(true, $permFile);
        assertTrue((fileperms($permFile) & 0777) === 0600, 'existing 0644 config file becomes 0600 after next save');
        assertTrue($permLeftovers($permStore) === [], 'no temporary file remains after final save');
    } finally {
        umask($permPrevUmask);
        foreach (scandir($permStore) ?: [] as $permEntry) {
            if ($permEntry !== '.' && $permEntry !== '..') {
                @unlink($permStore . '/' . $permEntry);
            }
        }
        @rmdir($permStore);
    }

    // 4. XSS-safe HTML view rendering with live data
    $html = OqlosConfigDsl::renderHtmlView(
        $v3,
        ['gpu' => ['vram_pct' => 59.5, 'note' => '<script>alert(1)</script>']]
    );
    assertTrue(str_contains($html, 'OqlOS DSL · oqllm/routing'), 'HTML title rendered');
    assertTrue(str_contains($html, '59.5'), 'live data rendered');
    assertTrue(!str_contains($html, '<script>alert(1)</script>'), 'XSS payload escaped in HTML view');

    // 4b. Create-only saves (If-None-Match: *): the first save stores version 1, every
    //     repeated one raises 412 without appending a version; plain saves stay unchanged.
    $coStore = $tmpDir . '/create-only-store';
    $coCreated = OqlosConfigDsl::saveConfig($coStore, 'twinerd', 'workspaces', "mode = shared\n", null, 'admin:test@local', 'Create-only v1', null, null, true);
    assertTrue($coCreated['version'] === 1, 'create-only first save stores version 1');
    $coRepeatCode = 0;
    try {
        OqlosConfigDsl::saveConfig($coStore, 'twinerd', 'workspaces', "mode = solo\n", null, 'admin:test@local', 'Create-only repeat', null, null, true);
    } catch (RuntimeException $e) {
        $coRepeatCode = $e->getCode();
    }
    assertTrue($coRepeatCode === 412, 'create-only repeated save raises 412');
    assertTrue(count(OqlosConfigDsl::history($coStore, 'twinerd', 'workspaces')) === 1, 'create-only 412 does not append a version');
    $coDataCreated = OqlosConfigDsl::saveConfig($coStore, 'tellmesh', 'shares', null, ['mode' => 'shared'], 'admin:test@local', 'Create-only data v1', null, null, true);
    assertTrue($coDataCreated['version'] === 1, 'create-only first save from data stores version 1');
    $coDataCode = 0;
    try {
        OqlosConfigDsl::saveConfig($coStore, 'tellmesh', 'shares', null, ['mode' => 'solo'], 'admin:test@local', 'Create-only data repeat', null, null, true);
    } catch (RuntimeException $e) {
        $coDataCode = $e->getCode();
    }
    assertTrue($coDataCode === 412, 'create-only repeated save from data raises 412');
    assertTrue(count(OqlosConfigDsl::history($coStore, 'tellmesh', 'shares')) === 1, 'create-only 412 does not append a version (data)');
    assertTrue(OqlosConfigDsl::ifNoneMatchStarRequested() === false, 'ifNoneMatchStarRequested is false without the request header');
    $_SERVER['HTTP_IF_NONE_MATCH'] = '*';
    assertTrue(OqlosConfigDsl::ifNoneMatchStarRequested() === true, 'ifNoneMatchStarRequested detects the If-None-Match: * request header');
    $coAmbientCode = 0;
    try {
        OqlosConfigDsl::saveConfig($coStore, 'twinerd', 'workspaces', "mode = ambient\n", null, 'admin:test@local', 'Create-only ambient repeat');
    } catch (RuntimeException $e) {
        $coAmbientCode = $e->getCode();
    }
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    assertTrue($coAmbientCode === 412, 'If-None-Match: * request header alone makes saveConfig create-only');
    assertTrue(count(OqlosConfigDsl::history($coStore, 'twinerd', 'workspaces')) === 1, 'header-driven create-only 412 does not append a version');
    $coPlain = OqlosConfigDsl::saveConfig($coStore, 'twinerd', 'workspaces', "mode = updated\n", null, 'admin:test@local', 'Plain update');
    assertTrue($coPlain['version'] === 2, 'save without If-None-Match: * keeps appending versions');

    // 4c. Five parallel create-only saves from separate PHP CLI processes: the store flock
    //     serializes them, so exactly one stores version 1 and the other four raise 412.
    if (!function_exists('proc_open')) {
        echo "SKIP: proc_open unavailable — parallel create-only race skipped\n";
    } else {
        $coRaceStore = $tmpDir . '/create-only-race-store';
        $coRaceScript = $tmpDir . '/create-only-race.php';
        $coRaceCode = <<<'RACE'
<?php
require $argv[1];
$store = $argv[2];
$startAt = (float)$argv[3];
while (microtime(true) < $startAt) {
    usleep(200);
}
try {
    $saved = Oqlos\Site\OqlosConfigDsl::saveConfig($store, 'oqllm', 'race', "node = a\n", null, 'admin:test@local', 'Parallel create-only', null, null, true);
    echo 'OK:' . $saved['version'];
} catch (RuntimeException $e) {
    echo 'ERR:' . $e->getCode();
}
RACE;
        file_put_contents($coRaceScript, $coRaceCode);
        $coRaceStartAt = microtime(true) + 2.0;
        $coRaceProcs = [];
        $coRacePipesList = [];
        $coRaceSpawned = 0;
        for ($coRaceI = 0; $coRaceI < 5; $coRaceI++) {
            $coRacePipes = [];
            $coRaceProc = proc_open(
                [PHP_BINARY, $coRaceScript, dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php', $coRaceStore, (string)$coRaceStartAt],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $tmpDir . '/create-only-race.err', 'a']],
                $coRacePipes
            );
            if (!is_resource($coRaceProc)) {
                break;
            }
            $coRaceSpawned++;
            $coRaceProcs[] = $coRaceProc;
            $coRacePipesList[] = $coRacePipes[1];
        }
        if ($coRaceSpawned < 5) {
            foreach ($coRacePipesList as $coRacePipe) {
                fclose($coRacePipe);
            }
            foreach ($coRaceProcs as $coRaceProc) {
                proc_terminate($coRaceProc);
                proc_close($coRaceProc);
            }
            echo "SKIP: could not spawn five PHP workers — parallel create-only race skipped\n";
        } else {
            $coRaceResults = [];
            foreach ($coRacePipesList as $coRacePipe) {
                $coRaceResults[] = (string)stream_get_contents($coRacePipe);
                fclose($coRacePipe);
            }
            foreach ($coRaceProcs as $coRaceProc) {
                proc_close($coRaceProc);
            }
            $coRaceOk = count(array_keys($coRaceResults, 'OK:1', true));
            $coRacePre = count(array_keys($coRaceResults, 'ERR:412', true));
            assertTrue($coRaceOk === 1 && $coRacePre === 4, 'exactly one of five parallel create-only saves wins (' . json_encode($coRaceResults) . ')');
            assertTrue(count(OqlosConfigDsl::history($coRaceStore, 'oqllm', 'race')) === 1, 'parallel create-only race stored a single version');
        }
    }

    // 4d. If-None-Match: * end-to-end over HTTP against app/api/index.php: PUT and POST
    //     with DSL and JSON payloads, five parallel writers, and unchanged plain/If-Match saves.
    $coHttpStore = $tmpDir . '/create-only-http-store';
    $coProbeSock = @stream_socket_server('tcp://127.0.0.1:0', $coProbeErrNo, $coProbeErrStr);
    if ($coProbeSock === false) {
        echo "SKIP: loopback sockets unavailable — HTTP If-None-Match: * tests skipped\n";
    } else {
        $coProbeName = (string)stream_socket_get_name($coProbeSock, false);
        fclose($coProbeSock);
        $coPort = (int)substr($coProbeName, strrpos($coProbeName, ':') + 1);
        assertTrue($coPort > 0, 'temporary socket reported a free port');
        $coBaseEnv = getenv();
        $coServerEnv = array_merge(is_array($coBaseEnv) ? $coBaseEnv : [], [
            'OQLOS_API_TOKEN' => 'create-only-test-token',
            'OQLOS_CONFIG_STORE_DIR' => $coHttpStore,
            'OQLOS_PRIVATE_DIR' => $tmpDir . '/create-only-private',
            'PHP_CLI_SERVER_WORKERS' => '8',
        ]);
        $coServerPipes = [];
        $coServer = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $coPort, '-t', dirname(__DIR__) . '/app/api', dirname(__DIR__) . '/app/api/index.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $tmpDir . '/create-only-server.log', 'a'], 2 => ['file', $tmpDir . '/create-only-server.log', 'a']],
            $coServerPipes,
            dirname(__DIR__),
            $coServerEnv
        );
        if (!is_resource($coServer)) {
            echo "SKIP: could not start the PHP test server — HTTP If-None-Match: * tests skipped\n";
        } else {
            $coReady = false;
            $coReadyDeadline = microtime(true) + 10.0;
            while (microtime(true) < $coReadyDeadline) {
                $coProbeConn = @stream_socket_client('tcp://127.0.0.1:' . $coPort, $coEn, $coEs, 1.0);
                if ($coProbeConn !== false) {
                    fwrite($coProbeConn, "GET /healthz HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");
                    $coProbeResp = (string)stream_get_contents($coProbeConn);
                    fclose($coProbeConn);
                    if (str_contains($coProbeResp, ' 200 ')) {
                        $coReady = true;
                        break;
                    }
                }
                usleep(100000);
            }
            if (!$coReady) {
                proc_terminate($coServer);
                proc_close($coServer);
                echo "SKIP: PHP test server did not answer — HTTP If-None-Match: * tests skipped\n";
            } else {
                $coHttp = static function (string $coMethod, string $coPath, array $coHeaders = [], ?string $coBody = null) use ($coPort): array {
                    $coReq = $coMethod . ' ' . $coPath . " HTTP/1.0\r\nHost: 127.0.0.1\r\nAuthorization: Bearer create-only-test-token\r\nConnection: close\r\n";
                    foreach ($coHeaders as $coHdrName => $coHdrVal) {
                        $coReq .= $coHdrName . ': ' . $coHdrVal . "\r\n";
                    }
                    if ($coBody !== null) {
                        $coReq .= "Content-Type: application/json\r\n";
                        $coReq .= 'Content-Length: ' . strlen($coBody) . "\r\n";
                    }
                    $coReq .= "\r\n";
                    if ($coBody !== null) {
                        $coReq .= $coBody;
                    }
                    $coSock = @stream_socket_client('tcp://127.0.0.1:' . $coPort, $coErrNo, $coErrStr, 5.0);
                    assertTrue($coSock !== false, 'HTTP client socket opened for ' . $coMethod . ' ' . $coPath);
                    stream_set_timeout($coSock, 10);
                    fwrite($coSock, $coReq);
                    $coResp = (string)stream_get_contents($coSock);
                    fclose($coSock);
                    $coParts = explode("\r\n\r\n", $coResp, 2);
                    $coHead = $coParts[0] ?? '';
                    $coRespHeaders = [];
                    foreach (preg_split('/\r?\n/', $coHead) ?: [] as $coHeadLine) {
                        $coColon = strpos($coHeadLine, ':');
                        if ($coColon !== false) {
                            $coRespHeaders[strtolower(trim(substr($coHeadLine, 0, $coColon)))] = trim(substr($coHeadLine, $coColon + 1));
                        }
                    }
                    return [
                        'status' => preg_match('#^HTTP/\S+\s+(\d{3})#', $coHead, $coStatusMatch) === 1 ? (int)$coStatusMatch[1] : 0,
                        'headers' => $coRespHeaders,
                        'body' => $coParts[1] ?? '',
                    ];
                };
                $coHistory = static function (string $coNs, string $coKey) use ($coHttp): array {
                    $coHist = $coHttp('GET', '/v1/configs/' . $coNs . '/' . $coKey . '/history');
                    $coHistBody = json_decode($coHist['body'], true);
                    assertTrue($coHist['status'] === 200 && is_array($coHistBody) && isset($coHistBody['items']), 'history readable for ' . $coNs . '/' . $coKey . ' (got ' . $coHist['status'] . ': ' . $coHist['body'] . ')');
                    return $coHistBody['items'];
                };
                $coDslBody = json_encode(['dsl' => "mode = shared\n", 'note' => 'Create-only HTTP v1']);
                $coJsonBody = json_encode(['data' => ['mode' => 'shared'], 'note' => 'Create-only HTTP v1']);
                // PUT + If-None-Match: * + DSL payload: first write 200 with version 1, repeat 412.
                $coPutDsl = $coHttp('PUT', '/v1/configs/twinerd/co-put-dsl', ['If-None-Match' => '*'], $coDslBody);
                assertTrue($coPutDsl['status'] === 200, 'PUT If-None-Match: * for a new config returns 200 (got ' . $coPutDsl['status'] . ': ' . $coPutDsl['body'] . ')');
                $coPutDslHist = $coHistory('twinerd', 'co-put-dsl');
                assertTrue(count($coPutDslHist) === 1 && ($coPutDslHist[0]['version'] ?? 0) === 1, 'first create-only PUT stores exactly version 1');
                $coPutDslRepeat = $coHttp('PUT', '/v1/configs/twinerd/co-put-dsl', ['If-None-Match' => '*'], $coDslBody);
                assertTrue($coPutDslRepeat['status'] === 412, 'repeated PUT with If-None-Match: * returns 412 (got ' . $coPutDslRepeat['status'] . ')');
                assertTrue(count($coHistory('twinerd', 'co-put-dsl')) === 1, 'repeated create-only PUT does not append a version');
                // PUT + If-None-Match: * + JSON data payload.
                $coPutJson = $coHttp('PUT', '/v1/configs/twinerd/co-put-json', ['If-None-Match' => '*'], $coJsonBody);
                assertTrue($coPutJson['status'] === 200, 'PUT If-None-Match: * with JSON data returns 200 (got ' . $coPutJson['status'] . ': ' . $coPutJson['body'] . ')');
                assertTrue($coHttp('PUT', '/v1/configs/twinerd/co-put-json', ['If-None-Match' => '*'], $coJsonBody)['status'] === 412, 'repeated PUT with JSON data returns 412');
                assertTrue(count($coHistory('twinerd', 'co-put-json')) === 1, 'repeated create-only PUT with JSON data does not append a version');
                // POST is an alias of PUT and behaves the same for DSL and JSON payloads.
                $coPostDsl = $coHttp('POST', '/v1/configs/twinerd/co-post-dsl', ['If-None-Match' => '*'], $coDslBody);
                assertTrue($coPostDsl['status'] === 200, 'POST If-None-Match: * for a new config returns 200 (got ' . $coPostDsl['status'] . ': ' . $coPostDsl['body'] . ')');
                assertTrue($coHttp('POST', '/v1/configs/twinerd/co-post-dsl', ['If-None-Match' => '*'], $coDslBody)['status'] === 412, 'repeated POST with If-None-Match: * returns 412');
                assertTrue(count($coHistory('twinerd', 'co-post-dsl')) === 1, 'repeated create-only POST does not append a version');
                $coPostJson = $coHttp('POST', '/v1/configs/twinerd/co-post-json', ['If-None-Match' => '*'], $coJsonBody);
                assertTrue($coPostJson['status'] === 200, 'POST If-None-Match: * with JSON data returns 200 (got ' . $coPostJson['status'] . ': ' . $coPostJson['body'] . ')');
                assertTrue($coHttp('POST', '/v1/configs/twinerd/co-post-json', ['If-None-Match' => '*'], $coJsonBody)['status'] === 412, 'repeated POST with JSON data returns 412');
                assertTrue(count($coHistory('twinerd', 'co-post-json')) === 1, 'repeated create-only POST with JSON data does not append a version');
                // Without the header PUT keeps appending versions; a correct If-Match keeps working.
                $coPlainBody = json_encode(['dsl' => "mode = plain\n", 'note' => 'Plain v2']);
                $coPlainPut = $coHttp('PUT', '/v1/configs/twinerd/co-put-dsl', [], $coPlainBody);
                assertTrue($coPlainPut['status'] === 200, 'PUT without If-None-Match keeps working (got ' . $coPlainPut['status'] . ': ' . $coPlainPut['body'] . ')');
                assertTrue(count($coHistory('twinerd', 'co-put-dsl')) === 2, 'PUT without If-None-Match appends version 2');
                $coGet = $coHttp('GET', '/v1/configs/twinerd/co-put-dsl');
                assertTrue($coGet['status'] === 200 && isset($coGet['headers']['etag']), 'GET returns the current ETag');
                $coMatchBody = json_encode(['dsl' => "mode = matched\n", 'note' => 'Matched v3']);
                $coMatchPut = $coHttp('PUT', '/v1/configs/twinerd/co-put-dsl', ['If-Match' => $coGet['headers']['etag']], $coMatchBody);
                assertTrue($coMatchPut['status'] === 200, 'PUT with the correct If-Match keeps working (got ' . $coMatchPut['status'] . ': ' . $coMatchPut['body'] . ')');
                assertTrue(count($coHistory('twinerd', 'co-put-dsl')) === 3, 'PUT with the correct If-Match appends version 3');
                // Five parallel create-only PUTs: exactly one 200, the other four 412, one version stored.
                $coRaceBody = json_encode(['dsl' => "mode = race\n", 'note' => 'Parallel create-only HTTP']);
                $coRaceReq = "PUT /v1/configs/twinerd/co-race HTTP/1.0\r\nHost: 127.0.0.1\r\nAuthorization: Bearer create-only-test-token\r\nIf-None-Match: *\r\nContent-Type: application/json\r\nContent-Length: " . strlen($coRaceBody) . "\r\nConnection: close\r\n\r\n" . $coRaceBody;
                $coRaceSocks = [];
                for ($coRaceI = 0; $coRaceI < 5; $coRaceI++) {
                    $coRaceSock = @stream_socket_client('tcp://127.0.0.1:' . $coPort, $coErrNo, $coErrStr, 5.0);
                    assertTrue($coRaceSock !== false, 'parallel HTTP writer ' . $coRaceI . ' connected');
                    stream_set_timeout($coRaceSock, 15);
                    $coRaceSocks[] = $coRaceSock;
                }
                foreach ($coRaceSocks as $coRaceSock) {
                    fwrite($coRaceSock, $coRaceReq);
                }
                $coRaceStatuses = [];
                foreach ($coRaceSocks as $coRaceSock) {
                    $coRaceResp = (string)stream_get_contents($coRaceSock);
                    fclose($coRaceSock);
                    $coRaceStatuses[] = preg_match('#^HTTP/\S+\s+(\d{3})#', $coRaceResp, $coRaceSm) === 1 ? (int)$coRaceSm[1] : 0;
                }
                $coRace200 = count(array_keys($coRaceStatuses, 200, true));
                $coRace412 = count(array_keys($coRaceStatuses, 412, true));
                assertTrue($coRace200 === 1 && $coRace412 === 4, 'exactly one of five parallel If-None-Match: * PUTs returns 200 (' . json_encode($coRaceStatuses) . ')');
                assertTrue(count($coHistory('twinerd', 'co-race')) === 1, 'parallel HTTP create-only race stored a single version');
                proc_terminate($coServer);
                proc_close($coServer);
            }
        }
    }
    // 5. Live HTTP test against app/api/index.php (api.oqlos.com front controller)
    $httpStore = $tmpDir . '/http-store';
    $token = 'test-oqlos-token-12345';
    $env = array_merge($_ENV, [
        'OQLOS_CONFIG_STORE_DIR' => $httpStore,
        'OQLOS_API_TOKEN' => $token,
    ]);
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock !== false) {
        $addr = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr((string)$addr, strrpos((string)$addr, ':') + 1);

        $cmd = ['php', '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/app/api/index.php'];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
        assertTrue(is_resource($proc), 'php -S started');
        $procClosed = false;
        register_shutdown_function(static function () use (&$proc, &$procClosed): void {
            if (!$procClosed && is_resource($proc)) {
                @proc_terminate($proc);
                @proc_close($proc);
            }
        });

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
            $hdrs = $http_response_header ?? [];
            $statusLine = $hdrs[0] ?? 'HTTP/1.1 000';
            preg_match('/\s(\d{3})\s/', $statusLine, $m);
            return [(int)($m[1] ?? 0), $raw, $hdrs];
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

            // Request bodies over 256 KB (262145 bytes) must fail fast with 413 naming the limit
            // instead of being silently truncated into a misleading invalid-JSON error.
            $bigBody = static function (int $size, bool $json): string {
                if ($json) {
                    $head = '{"pad":"';
                    $tail = '"}';
                    return $head . str_repeat('x', $size - strlen($head) - strlen($tail)) . $tail;
                }
                return str_repeat('x', $size);
            };
            $bearerHeaders = ['Authorization: Bearer ' . $token];
            [$listStBefore, $listBefore] = $req('GET', '/v1/configs', null, $bearerHeaders);
            [$histStBefore, $histBefore] = $req('GET', '/v1/configs/reqbodylimit/probe/history', null, $bearerHeaders);
            foreach ([
                ['PUT', '/v1/configs/reqbodylimit/probe', 'application/json', true],
                ['PUT', '/v1/configs/reqbodylimit/probe', 'text/plain', false],
                ['POST', '/v1/configs/reqbodylimit/probe/rollback', 'application/json', true],
                ['POST', '/v1/configs/reqbodylimit/probe/rollback', 'text/plain', false],
            ] as [$bigMethod, $bigPath, $bigCtype, $bigIsJson]) {
                [$bigSt, $bigResp] = $req(
                    $bigMethod,
                    $bigPath,
                    $bigBody(262145, $bigIsJson),
                    array_merge($bearerHeaders, ['Content-Type: ' . $bigCtype])
                );
                assertTrue($bigSt === 413, $bigMethod . ' ' . $bigCtype . ' body of 262145 bytes must return 413, got ' . $bigSt);
                assertTrue(str_contains($bigResp, '256'), '413 error message must state the 256 KB limit');
            }
            [$listStAfter, $listAfter] = $req('GET', '/v1/configs', null, $bearerHeaders);
            [$histStAfter, $histAfter] = $req('GET', '/v1/configs/reqbodylimit/probe/history', null, $bearerHeaders);
            assertTrue($listStAfter === $listStBefore && $listAfter === $listBefore, 'config list is unchanged after 413 responses');
            assertTrue($histStAfter === $histStBefore && $histAfter === $histBefore, 'history is unchanged after 413 responses');
            // A body of exactly 262144 bytes (equal to the limit) must still be processed normally, not rejected with 413.
            foreach ([
                ['PUT', '/v1/configs/reqbodylimit/probe', 'application/json', true],
                ['PUT', '/v1/configs/reqbodylimit/probe', 'text/plain', false],
                ['POST', '/v1/configs/reqbodylimit/probe/rollback', 'application/json', true],
            ] as [$eqMethod, $eqPath, $eqCtype, $eqIsJson]) {
                [$eqSt] = $req($eqMethod, $eqPath, $bigBody(262144, $eqIsJson), array_merge($bearerHeaders, ['Content-Type: ' . $eqCtype]));
                assertTrue($eqSt !== 413, $eqMethod . ' ' . $eqCtype . ' body of exactly 262144 bytes must not return 413, got ' . $eqSt);
            }

            // 401 responses must include WWW-Authenticate: Bearer (no token value, invalid_token for bad token)
            $headerValue = static function (array $hdrs, string $name): string {
                foreach ($hdrs as $h) {
                    if (stripos($h, $name . ':') === 0) {
                        return trim(substr($h, strlen($name) + 1));
                    }
                }
                return '';
            };

            [$st401, $body401, $hdrs401] = $req('GET', '/v1/configs');
            assertTrue($st401 === 401, 'GET /v1/configs without auth returns 401');
            $wa401 = $headerValue($hdrs401, 'WWW-Authenticate');
            assertTrue($wa401 === 'Bearer', '401 without token carries WWW-Authenticate: Bearer, got: ' . $wa401);
            assertTrue(!str_contains($wa401, $token), 'WWW-Authenticate never echoes a token value');

            [$stBad, $bodyBad, $hdrsBad] = $req('GET', '/v1/configs', null, ['Authorization: Bearer wrong-token-value']);
            assertTrue($stBad === 401, 'GET /v1/configs with invalid token returns 401');
            $waBad = $headerValue($hdrsBad, 'WWW-Authenticate');
            assertTrue($waBad === 'Bearer error="invalid_token"', '401 with invalid token carries error="invalid_token", got: ' . $waBad);
            assertTrue(!str_contains($waBad, 'wrong-token-value'), 'WWW-Authenticate does not echo the rejected token');

            // The same for every kind of token: configuration read, device, data.
            $a43 = str_repeat('A', 43);
            foreach ([
                ['GET', '/v1/configs/faktury/default', 'oqr_' . $a43],
                ['GET', '/v1/configs', 'oqd_' . $a43],
                ['GET', '/v1/uribus/logs', 'oqd_' . $a43],
                ['GET', '/v1/uribus/logs/x', 'oqd_' . $a43],
                ['POST', '/v1/uribus/logs', 'oqd_' . $a43],
                ['GET', '/v1/data/faktury', 'oqd_' . $a43],
                ['GET', '/v1/data/faktury', ''],
            ] as [$m, $uri, $bad]) {
                [$stKind, $bodyKind, $hdrsKind] = $req($m, $uri, $m === 'POST' ? '{}' : null, $bad === '' ? [] : ['Authorization: Bearer ' . $bad]);
                $want = $bad === '' ? 'Bearer' : 'Bearer error="invalid_token"';
                $got = $headerValue($hdrsKind, 'WWW-Authenticate');
                assertTrue($stKind === 401 && $got === $want, "{$m} {$uri} with " . substr($bad, 0, 4) . " token: expected 401 {$want}, got {$stKind} {$got}");
                assertTrue($bad === '' || !str_contains($bodyKind . implode('', $hdrsKind), $bad), "{$m} {$uri} never echoes the token");
            }

            foreach (['/openapi.json', '/?op=openapi'] as $oaUri) {
                [$stOa, $oaBody] = $req('GET', $oaUri);
                $oaDoc = json_decode($oaBody, true);
                assertTrue(
                    $stOa === 200
                    && is_array($oaDoc)
                    && ($oaDoc['openapi'] ?? '') === '3.1.0'
                    && isset(
                        $oaDoc['paths']['/healthz'],
                        $oaDoc['paths']['/openapi.json'],
                        $oaDoc['paths']['/v1/configs'],
                        $oaDoc['paths']['/v1/configs/{namespace}/{key}'],
                        $oaDoc['paths']['/v1/configs/{namespace}/{key}/view'],
                        $oaDoc['paths']['/v1/configs/{namespace}/{key}/history'],
                        $oaDoc['paths']['/v1/configs/{namespace}/{key}/rollback']
                    ),
                    "GET {$oaUri} returns public OpenAPI 3.1.0 spec"
                );
            }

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

            // Fresh If-Match built by pure computeEtag -> 200
            [$st, $body] = $req('PUT', '/v1/configs/hostguard/linux-host', "[thresholds]\nswap_pct = 80\n", array_merge($auth, ['If-Match: ' . OqlosConfigDsl::computeEtag($saved)]));
            assertTrue($st === 200, 'If-Match with computeEtag ETag returns 200');
            $saved2 = json_decode($body, true);
            assertTrue(is_array($saved2) && OqlosConfigDsl::computeEtag($saved2) === '"sha256:' . ($saved2['sha256'] ?? '') . '"', 'computeEtag matches API-returned digest');

            // Conditional GET ETag -> 200 + matching ETag -> 304 on If-None-Match
            [$st, $getBody, $getHdrs] = $req('GET', '/v1/configs/hostguard/linux-host', null, ['Authorization: Bearer ' . $token]);
            $getHdrStr = strtolower(implode("\n", $getHdrs));
            $expectedEtag = OqlosConfigDsl::computeEtag($saved2);
            assertTrue($st === 200 && str_contains($getHdrStr, 'etag: ' . strtolower($expectedEtag)), 'GET config returns ETag matching computeEtag');
            [$st304, $body304] = $req('GET', '/v1/configs/hostguard/linux-host', null, ['Authorization: Bearer ' . $token, 'If-None-Match: ' . $expectedEtag]);
            assertTrue($st304 === 304 && $body304 === '', 'GET config honors If-None-Match 304');

            // HTML view endpoint + security headers
            [$st, $viewHtml, $viewHdrs] = $req('GET', '/v1/configs/hostguard/linux-host/view?data=' . rawurlencode('{"swap_pct":52.3}'), null, ['Authorization: Bearer ' . $token]);
            $viewHdrStr = strtolower(implode("\n", $viewHdrs));
            assertTrue($st === 200 && str_contains($viewHtml, 'hostguard/linux-host') && str_contains($viewHtml, '52.3'), 'GET /view renders HTML with live data');
            assertTrue(
                str_contains($viewHdrStr, 'x-robots-tag: noindex, nofollow')
                && str_contains($viewHdrStr, 'x-content-type-options: nosniff')
                && str_contains($viewHdrStr, 'x-frame-options: deny'),
                'GET /view emits noindex/nosniff/DENY security headers'
            );
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            $procClosed = true;
        }
    } else {
        // Seccomp sandbox fallback when loopback sockets are blocked: invoke front controller via PHP CLI.
        $sessDir = $tmpDir . '/sess';
        mkdir($sessDir, 0700, true);
        $apiScript = dirname(__DIR__) . '/app/api/index.php';
        $invokeCli = static function (string $method, string $requestUri, array $extraServer = []) use ($apiScript, $sessDir, $httpStore, $token): array {
            $runner = <<<'PHP'
$_SERVER['REQUEST_METHOD'] = getenv('TEST_METHOD') ?: 'GET';
$uri = (string)(getenv('TEST_URI') ?: '/');
$_SERVER['REQUEST_URI'] = $uri;
$q = parse_url($uri, PHP_URL_QUERY);
parse_str(is_string($q) ? $q : '', $_GET);
$_REQUEST = $_GET;
$extraRaw = getenv('TEST_EXTRA_SERVER');
if (is_string($extraRaw) && $extraRaw !== '') {
    $extraDecoded = json_decode($extraRaw, true);
    if (is_array($extraDecoded)) {
        foreach ($extraDecoded as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $_SERVER[$k] = (string)$v;
            }
        }
    }
}
register_shutdown_function(static function (): void {
    fwrite(STDERR, "\n__HTTP_CODE__=" . (int)(http_response_code() ?: 200) . "\n");
});
require (string)getenv('TEST_SCRIPT');
PHP;
            $proc = proc_open(
                ['php', '-d', 'session.save_path=' . $sessDir, '-r', $runner],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname($apiScript),
                array_merge(getenv(), [
                    'OQLOS_CONFIG_STORE_DIR' => $httpStore,
                    'OQLOS_API_TOKEN' => $token,
                    'TEST_SCRIPT' => $apiScript,
                    'TEST_METHOD' => $method,
                    'TEST_URI' => $requestUri,
                    'TEST_EXTRA_SERVER' => json_encode($extraServer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                ])
            );
            assertTrue(is_resource($proc), 'started php cli subprocess for api/index.php');
            fclose($pipes[0]);
            $stdout = (string)stream_get_contents($pipes[1]);
            $stderr = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $status = 200;
            if (preg_match('/__HTTP_CODE__=(\d+)/', $stderr, $m)) {
                $status = (int)$m[1];
            }
            return [$status, $stdout];
        };

        [$st, $body] = $invokeCli('GET', '/healthz');
        assertTrue($st === 200 && str_contains($body, 'api.oqlos.com'), 'CLI GET /healthz ok');

        foreach (['/openapi.json', '/?op=openapi'] as $oaCliUri) {
            [$stOaCli, $oaCliBody] = $invokeCli('GET', $oaCliUri);
            $oaCliDoc = json_decode($oaCliBody, true);
            assertTrue(
                $stOaCli === 200
                && is_array($oaCliDoc)
                && ($oaCliDoc['openapi'] ?? '') === '3.1.0'
                && isset(
                    $oaCliDoc['paths']['/healthz'],
                    $oaCliDoc['paths']['/openapi.json'],
                    $oaCliDoc['paths']['/v1/configs'],
                    $oaCliDoc['paths']['/v1/configs/{namespace}/{key}'],
                    $oaCliDoc['paths']['/v1/configs/{namespace}/{key}/view'],
                    $oaCliDoc['paths']['/v1/configs/{namespace}/{key}/history'],
                    $oaCliDoc['paths']['/v1/configs/{namespace}/{key}/rollback']
                ),
                "CLI GET {$oaCliUri} returns public OpenAPI 3.1.0 spec"
            );
        }

        [$st] = $invokeCli('GET', '/v1/configs');
        assertTrue($st === 401, 'CLI GET /v1/configs requires auth');

        $seeded = OqlosConfigDsl::saveConfig(
            $httpStore,
            'hostguard',
            'linux-host',
            "[thresholds]\nswap_pct = 85\ncommit_pct = 90\n",
            null,
            'api-token',
            'CLI seed'
        );
        assertTrue(($seeded['version'] ?? 0) === 1, 'CLI seeded version 1');

        $staleRejected = false;
        try {
            OqlosConfigDsl::saveConfig(
                $httpStore,
                'hostguard',
                'linux-host',
                "[thresholds]\nswap_pct = 80\n",
                null,
                'api-token',
                'Stale',
                null,
                '"sha256:deadbeef"'
            );
        } catch (RuntimeException $e) {
            $staleRejected = ($e->getCode() === 409);
        }
        assertTrue($staleRejected, 'CLI stale If-Match raises 409');
        assertTrue(OqlosConfigDsl::computeEtag($seeded) === '"sha256:' . ($seeded['sha256'] ?? '') . '"', 'CLI computeEtag matches seeded record digest');
        assertTrue(OqlosConfigDsl::computeEtag(['data' => $seeded['data']]) === OqlosConfigDsl::computeEtag($seeded), 'CLI computeEtag from canonical data equals record ETag');

        $authServer = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        [$st, $listBody] = $invokeCli('GET', '/v1/configs', $authServer);
        assertTrue($st === 200 && str_contains($listBody, 'hostguard'), 'CLI GET /v1/configs ok');

        [$st, $itemBody] = $invokeCli('GET', '/v1/configs/hostguard/linux-host', $authServer);
        assertTrue($st === 200 && str_contains($itemBody, '"version":1'), 'CLI GET /v1/configs/hostguard/linux-host ok');

        [$st304, $body304] = $invokeCli('GET', '/v1/configs/hostguard/linux-host', $authServer + ['HTTP_IF_NONE_MATCH' => OqlosConfigDsl::computeEtag($seeded)]);
        assertTrue($st304 === 304 && $body304 === '', 'CLI GET config honors HTTP_IF_NONE_MATCH 304');

        [$st, $viewHtml] = $invokeCli(
            'GET',
            '/v1/configs/hostguard/linux-host/view?data=' . rawurlencode('{"swap_pct":52.3}'),
            $authServer
        );
        assertTrue(
            $st === 200 && str_contains($viewHtml, 'hostguard/linux-host') && str_contains($viewHtml, '52.3'),
            'CLI GET /view renders HTML with live data'
        );

        [$st, $histBody] = $invokeCli('GET', '/v1/configs/hostguard/linux-host/history', $authServer);
        assertTrue($st === 200 && str_contains($histBody, '"version":1'), 'CLI GET /history ok');
    }

    // A damaged configuration stops the save and keeps its file; the others stay available
    $safe = $tmpDir . '/safety';
    OqlosConfigDsl::saveConfig($safe, 'ok', 'k', null, ['x' => 1], 'test:a');
    OqlosConfigDsl::saveConfig($safe, 'bad', 'k', null, ['x' => 1], 'test:a');
    foreach (['{broken', '', '[]', '{"versions":[]}', '{"versions":[{"version":"1"}]}'] as $damaged) {
        file_put_contents($safe . '/bad--k.json', $damaged);
        foreach ([
            'save' => static fn() => OqlosConfigDsl::saveConfig($safe, 'bad', 'k', null, ['x' => 2], 'test:a'),
            'rollback' => static fn() => OqlosConfigDsl::rollbackConfig($safe, 'bad', 'k', 1, 'test:a'),
            'read' => static fn() => OqlosConfigDsl::getConfig($safe, 'bad', 'k'),
            'history' => static fn() => OqlosConfigDsl::history($safe, 'bad', 'k'),
        ] as $name => $call) {
            $code = 0;
            try { $call(); } catch (RuntimeException $e) { $code = $e->getCode(); }
            assertTrue($code === 500, "{$name} must stop on a damaged configuration: {$damaged}");
        }
        assertTrue(file_get_contents($safe . '/bad--k.json') === $damaged, 'A damaged configuration must stay unchanged');
        assertTrue(!OqlosConfigDsl::hasConfig($safe, 'bad', 'k'), 'hasConfig does not throw');
        assertTrue(array_column(OqlosConfigDsl::listConfigs($safe), 'namespace') === ['ok'], 'The other configuration stays listed');
    }

    // Saves made at the same time all get their own version
    $worker = 'require $argv[1]; while (microtime(true) < (float)$argv[3]) usleep(200);'
        . 'for ($i = 0; $i < 25; $i++) Oqlos\Site\OqlosConfigDsl::saveConfig($argv[2], "n", "k", null, ["p" => (int)$argv[4], "i" => $i], "test:a");';
    $start = (string)(microtime(true) + 1);
    $procs = [];
    foreach ([1, 2, 3] as $p) {
        $procs[] = proc_open([PHP_BINARY, '-r', $worker, '--', dirname(__DIR__) . '/app/lib/OqlosConfigDsl.php', $tmpDir . '/race', $start, (string)$p], [], $pp);
    }
    foreach ($procs as $p) assertTrue(proc_close($p) === 0, 'A parallel writer failed');
    assertTrue(array_column(OqlosConfigDsl::history($tmpDir . '/race', 'n', 'k'), 'version') === range(75, 1), 'All 75 parallel saves must be kept');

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
