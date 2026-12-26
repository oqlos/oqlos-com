<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosPageDsl.php';
require_once dirname(__DIR__) . '/app/lib/OqlosRenderer.php';
require_once dirname(__DIR__) . '/app/lib/OqlosAuth.php';

use Oqlos\Site\OqlosAuth;
use Oqlos\Site\OqlosPageDsl;
use Oqlos\Site\OqlosRenderer;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/oqlos-com-test-' . bin2hex(random_bytes(4));
$sessDir = $tmpDir . '/sess';
if (!mkdir($sessDir, 0700, true)) {
    fwrite(STDERR, "FAIL: cannot create temp dir\n");
    exit(1);
}

// NOTE: PHP CLI SAPI always returns [] from headers_list(). Assert HTTP headers (ETag/Cache-Control/Content-Type/X-Robots-Tag) ONLY in the $canBindLoopback branch; use $extraServer (TEST_EXTRA_SERVER) in the CLI fallback branch to test HTTP_IF_NONE_MATCH -> 304 and status/body.
$invokeLocalPhp = static function (string $script, array $query, array $env, string $sessionDir, array $extraServer = []): array {
    $runner = <<<'PHP'
parse_str(getenv('TEST_QUERY') ?: '', $_GET);
$_REQUEST = $_GET;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . basename((string)getenv('TEST_SCRIPT')) . ((getenv('TEST_QUERY') ?: '') !== '' ? '?' . getenv('TEST_QUERY') : '');
$extra = json_decode((string)(getenv('TEST_EXTRA_SERVER') ?: '{}'), true);
if (is_array($extra)) {
    foreach ($extra as $k => $v) {
        $_SERVER[$k] = $v;
    }
}
if (isset($_SERVER['HTTP_COOKIE']) && is_string($_SERVER['HTTP_COOKIE'])) {
    foreach (explode(';', $_SERVER['HTTP_COOKIE']) as $cookiePair) {
        $parts = explode('=', trim($cookiePair), 2);
        if (count($parts) === 2 && $parts[0] !== '') {
            $_COOKIE[$parts[0]] = urldecode($parts[1]);
        }
    }
}
register_shutdown_function(static function (): void {
    fwrite(STDERR, "\n__HTTP_CODE__=" . (int)(http_response_code() ?: 200) . "\n");
});
require (string)getenv('TEST_SCRIPT');
PHP;
    $proc = proc_open(
        ['php', '-d', 'session.save_path=' . $sessionDir, '-r', $runner],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($script),
        array_merge(getenv(), $env, [
            'TEST_SCRIPT' => $script,
            'TEST_QUERY' => http_build_query($query),
            'TEST_EXTRA_SERVER' => json_encode($extraServer) ?: '{}',
        ])
    );
    assertTrue(is_resource($proc), "started php subprocess for {$script}");
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $status = 200;
    if (preg_match('/__HTTP_CODE__=(\d+)/', $stderr, $m)) {
        $status = (int)$m[1];
    }
    return ['exit' => $exitCode, 'status' => $status, 'body' => $stdout, 'stderr' => $stderr];
};

// 0-etag-json-single-place. app/public/index.php keeps exactly one place that computes the JSON ETag
// (oqlos_etag_for), exactly one place that emits 304 Not Modified (oqlos_serve_with_etag) and exactly one
// If-None-Match comparator (oqlos_etag_matches -> OqlosHttp::etagMatches(), shared with app/api/index.php
// and app/admin/api.php). config, languages, packages, catalog, openapi and legal metadata JSON delegate
// to oqlos_serve_with_etag(), so their status codes, headers and bodies come from one code path and stay
// identical to the pre-refactor responses: no If-None-Match -> 200 with the ETag and body, a matching or
// weak matching ETag -> 304 without a body, a non-matching ETag -> 200 with the byte-identical body.
// Headers cannot be asserted from the CLI SAPI (headers_list() is empty there); the $canBindLoopback
// parity suite below already pins the ETag/Cache-Control/Content-Type headers of this single helper.
// Forced difference, described and checked separately: before this change only config/openapi parsed
// multi-value If-None-Match lists via oqlos_etag_matches(); languages/packages/catalog/legal metadata
// compared the raw header string, so a comma-separated list containing the current ETag answered 200
// there. After the change every JSON operation answers 304 when any listed ETag matches (asserted per
// op below via the multi-value If-None-Match scenario).
$etagIndexPath = dirname(__DIR__) . '/app/public/index.php';
$etagIndexSource = (string)file_get_contents($etagIndexPath);
assertTrue(substr_count($etagIndexSource, "substr(hash('sha256'") === 1, 'index.php computes the response ETag in exactly one place (oqlos_etag_for)');
assertTrue(substr_count($etagIndexSource, 'http_response_code(304)') === 1, 'index.php emits 304 Not Modified in exactly one place (oqlos_serve_with_etag)');
assertTrue(substr_count($etagIndexSource, "oqlos_serve_with_etag(\$json, 'application/json; charset=utf-8')") === 6, 'config, languages, packages, catalog, openapi and legal metadata JSON all delegate ETag/304 handling to the one oqlos_serve_with_etag() helper');
$etagJsonOps = [
    'config' => ['op' => 'config'],
    'languages' => ['op' => 'languages'],
    'packages' => ['op' => 'packages'],
    'catalog' => ['op' => 'catalog'],
    'openapi' => ['op' => 'openapi'],
    'legal-privacy-json' => ['op' => 'legal', 'doc' => 'privacy', 'format' => 'json'],
];
foreach ($etagJsonOps as $etagOpName => $etagQuery) {
    $etagBase = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir);
    assertTrue($etagBase['exit'] === 0 && $etagBase['status'] === 200, "{$etagOpName}: without If-None-Match answers 200");
    assertTrue($etagBase['body'] !== '' && $etagBase['body'][0] === '{', "{$etagOpName}: without If-None-Match answers a JSON body");
    $etagAgain = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir);
    assertTrue($etagAgain['status'] === 200 && $etagAgain['body'] === $etagBase['body'], "{$etagOpName}: the body and therefore the ETag are deterministic");
    $etagValue = '"' . substr(hash('sha256', $etagBase['body']), 0, 24) . '"';
    $etagHit = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir, ['HTTP_IF_NONE_MATCH' => $etagValue]);
    assertTrue($etagHit['status'] === 304 && $etagHit['body'] === '', "{$etagOpName}: a matching If-None-Match answers 304 without a body");
    $etagWeak = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir, ['HTTP_IF_NONE_MATCH' => 'W/' . $etagValue]);
    assertTrue($etagWeak['status'] === 304 && $etagWeak['body'] === '', "{$etagOpName}: a single weak W/ ETag still answers 304 without a body");
    $etagMiss = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir, ['HTTP_IF_NONE_MATCH' => '"ffffffffffffffffffffffff"']);
    assertTrue($etagMiss['status'] === 200 && $etagMiss['body'] === $etagBase['body'], "{$etagOpName}: a non-matching If-None-Match answers 200 with the identical body");
    $etagList = $invokeLocalPhp($etagIndexPath, $etagQuery, [], $sessDir, ['HTTP_IF_NONE_MATCH' => '"ffffffffffffffffffffffff", ' . $etagValue]);
    assertTrue($etagList['status'] === 304 && $etagList['body'] === '', "{$etagOpName}: a multi-value If-None-Match list containing the ETag answers 304 without a body (handling unified by this change)");
}

try {
    // 0-enabled-packages. OqlosPageDsl::enabledPackages lists the enabled B2B packages re-indexed from 0 and skips disabled or malformed entries without mutating the profile
    $enabledPkgsProfile = [
        'schema' => OqlosPageDsl::SCHEMA,
        'packages' => [
            ['id' => 'oqlos-pkg-a', 'enabled' => true, 'name' => 'A'],
            'not-a-package',
            ['enabled' => true, 'name' => 'missing id'],
            ['id' => 'oqlos-pkg-b', 'enabled' => false, 'name' => 'B'],
            ['id' => ['nested'], 'enabled' => true],
            ['id' => 'oqlos-pkg-c', 'name' => 'C'],
            ['id' => 'oqlos-pkg-d', 'enabled' => true, 'name' => 'D'],
        ],
    ];
    $enabledPkgsBefore = $enabledPkgsProfile;
    $enabledPkgs = OqlosPageDsl::enabledPackages($enabledPkgsProfile);
    assertTrue(is_array($enabledPkgs) && count($enabledPkgs) === 3, 'enabledPackages keeps exactly the well-formed enabled packages');
    assertTrue(array_keys($enabledPkgs) === [0, 1, 2], 'enabledPackages re-indexes the returned list from 0');
    assertTrue(($enabledPkgs[0]['id'] ?? null) === 'oqlos-pkg-a' && ($enabledPkgs[1]['id'] ?? null) === 'oqlos-pkg-c' && ($enabledPkgs[2]['id'] ?? null) === 'oqlos-pkg-d', 'enabledPackages preserves catalog order and defaults a missing enabled flag to true');
    assertTrue(($enabledPkgs[0]['name'] ?? '') === 'A' && ($enabledPkgs[1]['name'] ?? '') === 'C' && ($enabledPkgs[2]['name'] ?? '') === 'D', 'enabledPackages returns the stored package payloads unchanged');
    assertTrue($enabledPkgsProfile === $enabledPkgsBefore, 'enabledPackages never mutates the profile');
    assertTrue(OqlosPageDsl::enabledPackages([]) === [], 'enabledPackages returns an empty list when the packages member is missing');
    assertTrue(OqlosPageDsl::enabledPackages(['packages' => 'nope']) === [], 'enabledPackages returns an empty list when the packages member is not a list');
    assertTrue(OqlosPageDsl::enabledPackages(['packages' => []]) === [], 'enabledPackages returns an empty list for an empty packages member');
    assertTrue(OqlosPageDsl::enabledPackages(['packages' => [['id' => 'oqlos-pkg-x', 'enabled' => false], ['id' => null], ['id' => 7, 'enabled' => false]]]) === [], 'enabledPackages drops disabled packages and entries with a null id');
    // 0-theme-validation. OqlosPageDsl::isValidTheme accepts strictly 'dark' and 'light' without trimming or folding case
    assertTrue(OqlosPageDsl::isValidTheme('dark') === true, "isValidTheme accepts the exact theme 'dark'");
    assertTrue(OqlosPageDsl::isValidTheme('light') === true, "isValidTheme accepts the exact theme 'light'");
    assertTrue(OqlosPageDsl::isValidTheme('compact') === false, "isValidTheme rejects 'compact' even though THEMES declares it");
    assertTrue(OqlosPageDsl::isValidTheme('Dark') === false, "isValidTheme does not fold case for 'Dark'");
    assertTrue(OqlosPageDsl::isValidTheme('LIGHT') === false, "isValidTheme does not fold case for 'LIGHT'");
    assertTrue(OqlosPageDsl::isValidTheme(' dark') === false, "isValidTheme does not trim a leading space");
    assertTrue(OqlosPageDsl::isValidTheme('dark ') === false, "isValidTheme does not trim a trailing space");
    assertTrue(OqlosPageDsl::isValidTheme('') === false, 'isValidTheme rejects the empty string');

    // 0-section-id. The sections of the page
    assertTrue(OqlosPageDsl::SECTION_IDS === ['ecosystem', 'offer', 'hardware', 'quickstart', 'architecture'], 'the page has exactly these sections');

    // 0-revision-param. OqlosPageDsl::validateRevisionParam accepts only canonical 1..9999999 decimals and maps null, empty, zero, negative, leading-zero and non-numeric inputs to null
    assertTrue(method_exists(OqlosPageDsl::class, 'validateRevisionParam'), 'OqlosPageDsl defines the pure validateRevisionParam revision parser');
    assertTrue(OqlosPageDsl::validateRevisionParam('1') === 1, 'validateRevisionParam accepts the smallest canonical revision 1');
    assertTrue(OqlosPageDsl::validateRevisionParam('42') === 42, 'validateRevisionParam accepts a canonical multi-digit revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('9999999') === 9999999, 'validateRevisionParam accepts the largest canonical revision 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam(null) === null, 'validateRevisionParam maps null input to null');
    assertTrue(OqlosPageDsl::validateRevisionParam('') === null, 'validateRevisionParam maps the empty string to null');
    assertTrue(OqlosPageDsl::validateRevisionParam('0') === null, 'validateRevisionParam rejects the zero revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('-1') === null, 'validateRevisionParam rejects a negative revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('+1') === null, 'validateRevisionParam rejects an explicit plus sign');
    assertTrue(OqlosPageDsl::validateRevisionParam('01') === null, 'validateRevisionParam rejects a leading zero');
    assertTrue(OqlosPageDsl::validateRevisionParam('007') === null, 'validateRevisionParam rejects multiple leading zeros');
    assertTrue(OqlosPageDsl::validateRevisionParam('10000000') === null, 'validateRevisionParam rejects revisions above 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam('abc') === null, 'validateRevisionParam rejects alphabetic input');
    assertTrue(OqlosPageDsl::validateRevisionParam('1.5') === null, 'validateRevisionParam rejects decimal fractions');
    assertTrue(OqlosPageDsl::validateRevisionParam(' 1') === null, 'validateRevisionParam rejects a leading space');
    assertTrue(OqlosPageDsl::validateRevisionParam('1 ') === null, 'validateRevisionParam rejects a trailing space');
    assertTrue(OqlosPageDsl::validateRevisionParam("1\n") === null, 'validateRevisionParam rejects a trailing newline');

    // 0-etag. ?op=config, ?op=openapi and ?op=sitemap serve deterministic SHA-256 ETags and honor If-None-Match with 304
    $publicIndexScript = dirname(__DIR__) . '/app/public/index.php';
    $expectedEtagOf = static function (string $body): string {
        return '"' . substr(hash('sha256', $body), 0, 24) . '"';
    };
    foreach (['config', 'openapi', 'sitemap'] as $etagOp) {
        $etagPlainA = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir);
        assertTrue($etagPlainA['exit'] === 0, "op={$etagOp} plain request exits 0");
        assertTrue($etagPlainA['status'] === 200, "op={$etagOp} plain request returns HTTP 200");
        assertTrue($etagPlainA['body'] !== '', "op={$etagOp} plain request returns a non-empty body");
        $etagPlainB = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir);
        assertTrue($etagPlainB['status'] === 200 && $etagPlainB['body'] === $etagPlainA['body'], "op={$etagOp} serves a byte-identical body across requests, so the SHA-256 ETag input is deterministic");
        $etagExpected = $expectedEtagOf($etagPlainA['body']);
        $etagExactHit = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir, ['HTTP_IF_NONE_MATCH' => $etagExpected]);
        assertTrue($etagExactHit['status'] === 304, "op={$etagOp} returns 304 Not Modified for the exact SHA-256 ETag");
        assertTrue($etagExactHit['body'] === '', "op={$etagOp} sends no body with the 304 response");
        $etagWeakHit = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir, ['HTTP_IF_NONE_MATCH' => 'W/' . $etagExpected]);
        assertTrue($etagWeakHit['status'] === 304 && $etagWeakHit['body'] === '', "op={$etagOp} returns a bodiless 304 for the weak W/ ETag form");
        $etagListHit = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir, ['HTTP_IF_NONE_MATCH' => '"stale", ' . $etagExpected]);
        assertTrue($etagListHit['status'] === 304 && $etagListHit['body'] === '', "op={$etagOp} returns a bodiless 304 when the ETag matches inside an If-None-Match list");
        $etagWildcardHit = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir, ['HTTP_IF_NONE_MATCH' => '*']);
        assertTrue($etagWildcardHit['status'] === 304 && $etagWildcardHit['body'] === '', "op={$etagOp} returns a bodiless 304 for the If-None-Match wildcard");
        $etagMiss = $invokeLocalPhp($publicIndexScript, ['op' => $etagOp], [], $sessDir, ['HTTP_IF_NONE_MATCH' => '"0000000000000000000000"']);
        assertTrue($etagMiss['status'] === 200 && $etagMiss['body'] === $etagPlainA['body'], "op={$etagOp} returns 200 with the full body for a stale If-None-Match");
    }
    $publicIndexSource = (string)file_get_contents($publicIndexScript);
    assertTrue(str_contains($publicIndexSource, 'function oqlos_etag_for(string $body): string'), 'index.php defines the pure deterministic SHA-256 ETag helper oqlos_etag_for');
    // 0-sitemap. GET /?op=sitemap emits application/xml from OqlosPageDsl::exportSitemapXml with SHA-256 ETag/304 support and ?op=openapi lists the path
    assertTrue(str_contains($publicIndexSource, "if (\$op === 'sitemap')"), 'index.php exposes the GET /?op=sitemap endpoint');
    assertTrue(str_contains($publicIndexSource, 'OqlosPageDsl::exportSitemapXml(OqlosPageDsl::current($storeFile))'), 'op=sitemap emits the sitemap from OqlosPageDsl::exportSitemapXml(OqlosPageDsl::current($storeFile))');
    assertTrue(str_contains($publicIndexSource, "oqlos_serve_with_etag(\$xml, 'application/xml; charset=utf-8');"), 'op=sitemap emits application/xml; charset=utf-8 with ETag/304 handling via oqlos_serve_with_etag');
    $sitemapXml = $invokeLocalPhp($publicIndexScript, ['op' => 'sitemap'], [], $sessDir);
    assertTrue($sitemapXml['status'] === 200 && str_contains($sitemapXml['body'], '<?xml') && str_contains($sitemapXml['body'], '<urlset'), '?op=sitemap returns HTTP 200 with a sitemap <urlset> XML document');
    $sitemapOpenapi = $invokeLocalPhp($publicIndexScript, ['op' => 'openapi'], [], $sessDir);
    assertTrue($sitemapOpenapi['status'] === 200 && str_contains($sitemapOpenapi['body'], '"/?op=sitemap"'), '?op=openapi lists the /?op=sitemap path');
    // 0-security-txt. app/public/.well-known/security.txt (RFC 9116) ships as a static file, ?op=security serves it as a fallback and ?op=openapi lists the path
    assertTrue(OqlosPageDsl::SECURITY_TXT_PATH === '/.well-known/security.txt', 'OqlosPageDsl::SECURITY_TXT_PATH declares the RFC 9116 security.txt path');
    $securityTxtFile = dirname($publicIndexScript) . '/.well-known/security.txt';
    assertTrue(is_file($securityTxtFile), 'app/public/.well-known/security.txt exists');
    $securityTxtBody = (string)file_get_contents($securityTxtFile);
    assertTrue(str_contains($securityTxtBody, 'Contact: mailto:security@oqlos.com'), 'security.txt declares Contact: mailto:security@oqlos.com');
    assertTrue(str_contains($securityTxtBody, 'Preferred-Languages: pl, en'), 'security.txt declares Preferred-Languages: pl, en');
    assertTrue(str_contains($securityTxtBody, 'Canonical: https://oqlos.com/.well-known/security.txt'), 'security.txt declares the Canonical https://oqlos.com/.well-known/security.txt URL');
    assertTrue(str_contains($securityTxtBody, 'Policy: https://oqlos.com/legal/sla.html'), 'security.txt declares Policy: https://oqlos.com/legal/sla.html');
    assertTrue(str_contains($publicIndexSource, "if (\$op === 'security')"), 'index.php exposes the ?op=security fallback');
    $securityOp = $invokeLocalPhp($publicIndexScript, ['op' => 'security'], [], $sessDir);
    assertTrue($securityOp['exit'] === 0 && $securityOp['status'] === 200, '?op=security exits 0 with HTTP 200');
    assertTrue($securityOp['body'] === $securityTxtBody, '?op=security serves the exact bytes of .well-known/security.txt');
    $securityOpenapi = $invokeLocalPhp($publicIndexScript, ['op' => 'openapi'], [], $sessDir);
    assertTrue($securityOpenapi['status'] === 200 && str_contains($securityOpenapi['body'], '"/.well-known/security.txt"'), '?op=openapi lists the /.well-known/security.txt path');
    // 0-admin-openapi. app/admin/api.php serves a public GET ?op=openapi (alongside healthz and session, before the admin auth guard) with the OpenAPI 3.1.0 document for Admin Studio operations; the 401 gates stay intact.
    $adminApiScript = dirname(__DIR__) . '/app/admin/api.php';
    assertTrue(is_file($adminApiScript), 'app/admin/api.php exists');
    $adminApiSource = (string)file_get_contents($adminApiScript);
    assertTrue(str_contains($adminApiSource, "\$op === 'openapi' && \$method === 'GET'"), 'admin api.php exposes a GET ?op=openapi operation');
    $adminOpenapi = $invokeLocalPhp($adminApiScript, ['op' => 'openapi'], [], $sessDir);
    assertTrue($adminOpenapi['exit'] === 0, 'admin ?op=openapi exits 0');
    assertTrue($adminOpenapi['status'] === 200, 'admin ?op=openapi is public: HTTP 200 for an anonymous caller without any session cookie');
    $adminOpenapiDoc = json_decode($adminOpenapi['body'], true);
    assertTrue(is_array($adminOpenapiDoc) && ($adminOpenapiDoc['openapi'] ?? '') === '3.1.0', 'admin ?op=openapi returns an OpenAPI 3.1.0 document');
    assertTrue(is_array($adminOpenapiDoc['paths'] ?? null), 'admin openapi document declares a paths map');
    foreach (['/api.php?op=healthz', '/api.php?op=session', '/api.php?op=config', '/api.php?op=apply'] as $documentedPath) {
        assertTrue(isset($adminOpenapiDoc['paths'][$documentedPath]), "admin openapi documents {$documentedPath}");
    }
    assertTrue(($adminOpenapiDoc['paths']['/api.php?op=healthz']['get']['security'] ?? null) === [], 'admin openapi marks healthz as public with empty security requirements');
    assertTrue(($adminOpenapiDoc['paths']['/api.php?op=session']['get']['security'] ?? null) === [], 'admin openapi marks session as public with empty security requirements');
    assertTrue(($adminOpenapiDoc['paths']['/api.php?op=config']['get']['security'] ?? null) === [['personAuthSession' => []]], 'admin openapi keeps config behind the personAuthSession security scheme');
    assertTrue(isset($adminOpenapiDoc['paths']['/api.php?op=config']['get']['responses']['401']), 'admin openapi documents the 401 response for config');
    assertTrue(isset($adminOpenapiDoc['paths']['/api.php?op=apply']['post']['responses']['401'], $adminOpenapiDoc['paths']['/api.php?op=apply']['post']['responses']['403']), 'admin openapi documents the 401/403 gates for the save (apply) mutation');
    assertTrue(str_contains((string)($adminOpenapiDoc['paths']['/api.php?op=apply']['post']['summary'] ?? ''), 'Save'), 'admin openapi documents the save (apply) operation summary');
    $adminConfigAnon = $invokeLocalPhp($adminApiScript, ['op' => 'config'], [], $sessDir);
    assertTrue($adminConfigAnon['status'] === 401, 'admin ?op=config still answers 401 to an anonymous caller, so the public openapi operation does not weaken the auth gate');
    // 0-live-offers-cache. OqlosPageDsl::overlayLiveOffersCached: 5-minute price cache and 30-second failure cooldown in front of the live price overlay
    assertTrue(OqlosPageDsl::LIVE_OFFERS_TTL === 300, 'the last good live prices are cached for 5 minutes');
    assertTrue(OqlosPageDsl::LIVE_OFFERS_COOLDOWN === 30, 'after an error the price API is not retried for 30 seconds');
    assertTrue(substr_count($publicIndexSource, 'OqlosPageDsl::overlayLiveOffersCached(OqlosPageDsl::current($storeFile), $liveOffersCacheFile)') === 4, 'the homepage, ?op=packages, ?op=catalog and ?op=summary all serve live prices through the cache');
    assertTrue(str_contains($publicIndexSource, "getenv('OQLOS_LIVE_OFFERS_CACHE')"), 'index.php resolves the live-offers cache file from the OQLOS_LIVE_OFFERS_CACHE environment override');
    $liveCacheDir = $tmpDir . '/live-offers';
    if (!mkdir($liveCacheDir, 0700, true)) {
        fwrite(STDERR, "FAIL: cannot create live-offers temp dir\n");
        exit(1);
    }
    $stubRouter = $liveCacheDir . '/stub-router.php';
    $stubCountFile = $liveCacheDir . '/stub-count.txt';
    $stubModeFile = $liveCacheDir . '/stub-mode.txt';
    file_put_contents($stubCountFile, '0');
    file_put_contents($stubModeFile, 'ok');
    file_put_contents($stubRouter, <<<'STUB'
<?php
// Local stand-in for api.prototypowanie.pl: counts requests and serves the mode file.
$countFile = __DIR__ . '/stub-count.txt';
$mode = trim((string)@file_get_contents(__DIR__ . '/stub-mode.txt'));
file_put_contents($countFile, (string)((int)@file_get_contents($countFile) + 1));
if ($mode === 'down') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "down\n";
    exit;
}
header('Content-Type: application/json; charset=utf-8');
echo $mode === 'invalid' ? '{"price": ""}' : '{"price": "9 999 PLN"}';
STUB
    );
    $stubProc = null;
    $stubUrl = '';
    foreach ([18471, 18472, 18473] as $stubPort) {
        $stubPipes = [];
        $candidateProc = @proc_open(
            ['php', '-S', '127.0.0.1:' . $stubPort, $stubRouter],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $stubPipes,
            $liveCacheDir
        );
        if (!is_resource($candidateProc)) {
            continue;
        }
        fclose($stubPipes[0]);
        $stubReady = false;
        $stubDeadline = microtime(true) + 3.0;
        while (microtime(true) < $stubDeadline) {
            $stubConn = @fsockopen('127.0.0.1', $stubPort, $stubErrno, $stubErrstr, 0.2);
            if (!is_resource($stubConn)) {
                usleep(50000);
                continue;
            }
            fclose($stubConn);
            $probeRaw = @file_get_contents('http://127.0.0.1:' . $stubPort . '/probe');
            if (is_string($probeRaw) && str_contains($probeRaw, 'price')) {
                $stubReady = true;
            }
            break;
        }
        if ($stubReady) {
            $stubProc = $candidateProc;
            $stubUrl = 'http://127.0.0.1:' . $stubPort;
            file_put_contents($stubCountFile, '0');
            break;
        }
        proc_terminate($candidateProc);
        proc_close($candidateProc);
    }
    if ($stubProc !== null) {
        register_shutdown_function(static function () use ($stubProc): void {
            if (is_resource($stubProc)) {
                proc_terminate($stubProc);
                proc_close($stubProc);
            }
        });
        $stubFetch = static function () use ($stubUrl): ?array {
            $stubContext = stream_context_create(['http' => ['timeout' => 3]]);
            $stubRaw = @file_get_contents($stubUrl . '/prices', false, $stubContext);
            if (!is_string($stubRaw)) {
                return null;
            }
            $stubData = json_decode($stubRaw, true);
            if (!is_array($stubData) || !array_key_exists('price', $stubData)) {
                return null;
            }
            return array_fill_keys(array_column(OqlosPageDsl::defaultPackages(), 'id'), ['price' => $stubData['price'], 'quoteOnly' => false]);
        };
        $stubRequests = static function () use ($stubCountFile): int {
            clearstatcache();
            return (int)@file_get_contents($stubCountFile);
        };
        $liveProfile = ['schema' => OqlosPageDsl::SCHEMA, 'revision' => 7, 'packages' => OqlosPageDsl::defaultPackages()];
        $liveProfileSnapshot = $liveProfile;
        $liveCacheFile = $liveCacheDir . '/cache.json';
        $liveBaseTime = 1900000000;
        $liveFirstVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime);
        assertTrue($stubRequests() === 1, 'the first visit sends exactly one request to the price API stand-in');
        assertTrue($liveFirstVisit['packages'][0]['price'] === '9 999 PLN', 'the first visit shows the live prices');
        assertTrue($liveProfile === $liveProfileSnapshot, 'overlayLiveOffersCached never mutates the profile');
        $liveSecondVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 299);
        assertTrue($stubRequests() === 1, 'a second visit within 5 minutes sends no request');
        assertTrue($liveSecondVisit === $liveFirstVisit, 'a second visit within 5 minutes shows the cached prices');
        $liveThirdVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 300);
        assertTrue($stubRequests() === 2, 'a visit after 5 minutes sends a new request');
        file_put_contents($stubModeFile, 'invalid');
        $liveInvalidVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 600);
        assertTrue($stubRequests() === 3, 'an expired cache triggers a request even when the API answers invalidly');
        assertTrue($liveInvalidVisit === $liveThirdVisit, 'an invalid API response never replaces the last good prices');
        $liveInvalidCooldownVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 629);
        assertTrue($stubRequests() === 3, 'no request is sent during the 30-second cooldown after an invalid response');
        assertTrue($liveInvalidCooldownVisit === $liveThirdVisit, 'the cooldown after an invalid response keeps showing the last good prices');
        file_put_contents($stubModeFile, 'down');
        $liveDownVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 630);
        assertTrue($stubRequests() === 4, 'after the cooldown the failed API is asked again');
        assertTrue($liveDownVisit === $liveThirdVisit, 'while the API is down the page shows the last good prices');
        $liveDownCooldownVisit = OqlosPageDsl::overlayLiveOffersCached($liveProfile, $liveCacheFile, $stubFetch, $liveBaseTime + 659);
        assertTrue($stubRequests() === 4, 'no request is sent during the 30-second cooldown after an error');
        assertTrue($liveDownCooldownVisit === $liveThirdVisit, 'the cooldown after an error keeps showing the last good prices');
        $coldProfile = ['schema' => OqlosPageDsl::SCHEMA, 'revision' => 8, 'packages' => OqlosPageDsl::defaultPackages()];
        $coldCacheFile = $liveCacheDir . '/cold-cache.json';
        $liveColdVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $coldCacheFile, $stubFetch, $liveBaseTime + 700);
        assertTrue($stubRequests() === 5, 'without cached prices a visit still tries the price API exactly once');
        assertTrue($liveColdVisit === $coldProfile, 'without cached prices and with the API down the page shows the profile prices');
        $liveColdCooldownVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $coldCacheFile, $stubFetch, $liveBaseTime + 729);
        assertTrue($stubRequests() === 5, 'the 30-second cooldown also applies when no prices were ever cached');
        assertTrue($liveColdCooldownVisit === $coldProfile, 'the cold cooldown keeps showing the profile prices');
        file_put_contents($stubModeFile, 'ok');
        $liveRecoveredVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $coldCacheFile, $stubFetch, $liveBaseTime + 730);
        assertTrue($stubRequests() === 6, 'after the 30-second cooldown the price API is asked again');
        assertTrue(($liveRecoveredVisit['packages'][0]['price'] ?? '') === '9 999 PLN', 'a recovered API refills the cache with live prices');
        $corruptCacheFile = $liveCacheDir . '/corrupt-cache.json';
        file_put_contents($corruptCacheFile, '{"saved_at": 123, "profile": nope');
        $liveCorruptVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $corruptCacheFile, $stubFetch, $liveBaseTime + 800);
        assertTrue(($liveCorruptVisit['packages'][0]['price'] ?? '') === '9 999 PLN', 'a corrupt cache file does not break the page and is replaced by fresh prices');
        $garbageCacheFile = $liveCacheDir . '/garbage-cache.json';
        file_put_contents($garbageCacheFile, json_encode(['saved_at' => $liveBaseTime, 'profile' => 'not-a-profile'], JSON_UNESCAPED_SLASHES) . "\n");
        $liveGarbageVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $garbageCacheFile, $stubFetch, $liveBaseTime + 801);
        assertTrue(($liveGarbageVisit['packages'][0]['price'] ?? '') === '9 999 PLN', 'a decodable but meaningless cache file does not break the page');
        $readOnlyCacheDir = $liveCacheDir . '/read-only';
        if (!mkdir($readOnlyCacheDir, 0700, true)) {
            fwrite(STDERR, "FAIL: cannot create read-only temp dir\n");
            exit(1);
        }
        chmod($readOnlyCacheDir, 0500);
        $liveReadOnlyVisit = OqlosPageDsl::overlayLiveOffersCached($coldProfile, $readOnlyCacheDir . '/cache.json', $stubFetch, $liveBaseTime + 802);
        chmod($readOnlyCacheDir, 0700);
        assertTrue(($liveReadOnlyVisit['packages'][0]['price'] ?? '') === '9 999 PLN', 'a cache directory without write permission does not break the page');
        proc_terminate($stubProc);
        proc_close($stubProc);
    } else {
        fwrite(STDERR, "SKIP: live-offers price stand-in cannot bind 127.0.0.1\n");
    }
    $deadFetchCalls = 0;
    $deadFetch = static function () use (&$deadFetchCalls): ?array {
        $deadFetchCalls++;
        return null;
    };
    $offlineProfile = ['schema' => OqlosPageDsl::SCHEMA, 'revision' => 9, 'packages' => OqlosPageDsl::defaultPackages()];
    $offlineCacheFile = $tmpDir . '/live-offers-offline.json';
    $liveOfflineVisit = OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $offlineCacheFile, $deadFetch, 1900001000);
    assertTrue($liveOfflineVisit === $offlineProfile, 'with no cache and a failing overlay the profile prices are served');
    assertTrue($deadFetchCalls === 1, 'a failing overlay is called exactly once');
    assertTrue(is_file($offlineCacheFile), 'a failed attempt records the cooldown marker on disk');
    $liveOfflineCooldownVisit = OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $offlineCacheFile, $deadFetch, 1900001029);
    assertTrue($liveOfflineCooldownVisit === $offlineProfile, 'during the cooldown the profile prices are served');
    assertTrue($deadFetchCalls === 1, 'during the 30-second cooldown the overlay is not called again');
    $liveOfflineRetryVisit = OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $offlineCacheFile, $deadFetch, 1900001030);
    assertTrue($deadFetchCalls === 2, 'after the 30-second cooldown the overlay is retried');
    // Only prices are cached: an edited page shows at once, also while the price API is down.
    $editCacheFile = $tmpDir . '/live-offers-edit.json';
    $editId = (string)$offlineProfile['packages'][0]['id'];
    $editFetch = static fn (): array => [$editId => ['price' => '7 777 PLN', 'quoteOnly' => false]];
    OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $editCacheFile, $editFetch, 1900002000);
    $editedProfile = ['revision' => 10] + $offlineProfile;
    $editedProfile['packages'][0]['name'] = 'Nowa nazwa';
    array_pop($editedProfile['packages']);
    $editedExpected = $editedProfile;
    $editedExpected['packages'][0]['price'] = '7 777 PLN';
    $editedExpected['packages'][0]['quoteOnly'] = false;
    assertTrue(OqlosPageDsl::overlayLiveOffersCached($editedProfile, $editCacheFile, $deadFetch, 1900002060) == $editedExpected, 'an edited page shows at once with the cached prices');
    assertTrue(OqlosPageDsl::overlayLiveOffersCached($editedProfile, $editCacheFile, $deadFetch, 1900090000) == $editedExpected, 'an edited page shows while the price API is down');
    // A live price equal to the profile price is a good answer and replaces the older cached one.
    $basePrice = (string)$offlineProfile['packages'][0]['price'];
    $baseFetch = static fn (): array => [$editId => ['price' => $basePrice, 'quoteOnly' => false]];
    assertTrue(OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $editCacheFile, $baseFetch, 1900090100)['packages'][0]['price'] === $basePrice, 'a price that returned to the profile price replaces the cached one');
    assertTrue(OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $editCacheFile, $editFetch, 1900090200)['packages'][0]['price'] === $basePrice, 'and it is cached like any other good answer');
    $throwingFetch = static function (): ?array {
        throw new \RuntimeException('price API exploded');
    };
    $liveThrowingVisit = OqlosPageDsl::overlayLiveOffersCached($offlineProfile, $tmpDir . '/live-offers-throwing.json', $throwingFetch, 1900001100);
    assertTrue($liveThrowingVisit === $offlineProfile, 'an overlay that throws is treated as a failed attempt and does not break the page');
    $pageCacheFile = $tmpDir . '/live-offers-page-cache.json';
    file_put_contents($pageCacheFile, '{corrupt');
    $pageCorruptResp = $invokeLocalPhp($publicIndexScript, [], ['OQLOS_LIVE_OFFERS_CACHE' => $pageCacheFile], $sessDir);
    assertTrue($pageCorruptResp['status'] === 200 && str_contains($pageCorruptResp['body'], 'OqlOS'), 'the homepage renders despite a corrupt live-offers cache file');
    $pageReadOnlyDir = $tmpDir . '/live-offers-page-readonly';
    if (!mkdir($pageReadOnlyDir, 0700, true)) {
        fwrite(STDERR, "FAIL: cannot create page read-only dir\n");
        exit(1);
    }
    chmod($pageReadOnlyDir, 0500);
    $pageReadOnlyResp = $invokeLocalPhp($publicIndexScript, [], ['OQLOS_LIVE_OFFERS_CACHE' => $pageReadOnlyDir . '/cache.json'], $sessDir);
    chmod($pageReadOnlyDir, 0700);
    assertTrue($pageReadOnlyResp['status'] === 200 && str_contains($pageReadOnlyResp['body'], 'OqlOS'), 'the homepage renders despite a cache directory without write permission');

    // 0-enabled-packages. OqlosPageDsl::enabledPackages: pure re-indexed listing of the enabled B2B packages
    assertTrue(OqlosPageDsl::enabledPackages([]) === [], 'enabledPackages returns an empty list when the packages member is missing');
    assertTrue(OqlosPageDsl::enabledPackages(['packages' => []]) === [], 'enabledPackages returns an empty list for an empty packages member');
    assertTrue(OqlosPageDsl::enabledPackages(['packages' => 'not-a-list']) === [], 'enabledPackages returns an empty list when the packages member is not a list');
    $epProfile = [
        'schema' => OqlosPageDsl::SCHEMA,
        'packages' => [
            ['id' => 'pkg-a', 'enabled' => true, 'name' => 'A'],
            'not-a-package',
            ['name' => 'No Id'],
            ['id' => ['nested'], 'enabled' => true],
            ['id' => 'pkg-b', 'enabled' => false, 'name' => 'B'],
            ['id' => 'pkg-c', 'name' => 'C'],
            ['id' => 'pkg-d', 'enabled' => true, 'name' => 'D'],
        ],
    ];
    $epSnapshot = $epProfile;
    $epList = OqlosPageDsl::enabledPackages($epProfile);
    assertTrue(is_array($epList), 'enabledPackages returns an array');
    assertTrue(array_keys($epList) === [0, 1, 2], 'enabledPackages re-indexes the surviving packages from 0');
    assertTrue(array_column($epList, 'id') === ['pkg-a', 'pkg-c', 'pkg-d'], 'enabledPackages keeps enabled and flag-less packages in order while skipping disabled and malformed entries');
    assertTrue($epList[1] === ['id' => 'pkg-c', 'name' => 'C'], 'enabledPackages defaults the enabled flag to true when absent and returns payloads identical to their stored entries');
    assertTrue($epProfile === $epSnapshot, 'enabledPackages never mutates the profile');
    assertTrue(OqlosPageDsl::enabledPackages($epProfile) === $epList, 'enabledPackages is deterministic across repeated calls');
    assertTrue(count(OqlosPageDsl::enabledPackages(['packages' => OqlosPageDsl::defaultPackages()])) === 4, 'enabledPackages keeps all four enabled default packages');

    // 0-revision-param. OqlosPageDsl::validateRevisionParam: pure parser for canonical 1..9999999 revision query strings
    assertTrue(is_int(OqlosPageDsl::validateRevisionParam('1')), 'validateRevisionParam returns an int for a canonical revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('1') === 1, 'validateRevisionParam accepts the smallest revision 1');
    assertTrue(OqlosPageDsl::validateRevisionParam('42') === 42, 'validateRevisionParam parses a canonical decimal revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('9999999') === 9999999, 'validateRevisionParam accepts the largest revision 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam('10000000') === null, 'validateRevisionParam rejects revisions above 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam(null) === null, 'validateRevisionParam returns null for a missing (null) parameter');
    assertTrue(OqlosPageDsl::validateRevisionParam('') === null, 'validateRevisionParam returns null for an empty string');
    assertTrue(OqlosPageDsl::validateRevisionParam('0') === null, 'validateRevisionParam rejects the zero revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('-5') === null, 'validateRevisionParam rejects negative revisions');
    assertTrue(OqlosPageDsl::validateRevisionParam('007') === null, 'validateRevisionParam rejects leading zeros');
    assertTrue(OqlosPageDsl::validateRevisionParam('abc') === null, 'validateRevisionParam rejects alphabetic input');
    assertTrue(OqlosPageDsl::validateRevisionParam('7a') === null, 'validateRevisionParam rejects digits followed by garbage');
    assertTrue(OqlosPageDsl::validateRevisionParam('5.0') === null, 'validateRevisionParam rejects decimal fractions');
    assertTrue(OqlosPageDsl::validateRevisionParam('+5') === null, 'validateRevisionParam rejects an explicit plus sign');
    assertTrue(OqlosPageDsl::validateRevisionParam(' 5') === null, 'validateRevisionParam rejects leading whitespace');
    assertTrue(OqlosPageDsl::validateRevisionParam('5 ') === null, 'validateRevisionParam rejects trailing whitespace');
    assertTrue(OqlosPageDsl::validateRevisionParam("5\n") === null, 'validateRevisionParam rejects a trailing newline');
    assertTrue(OqlosPageDsl::validateRevisionParam('10') === OqlosPageDsl::validateRevisionParam('10'), 'validateRevisionParam is deterministic across repeated calls');

    // 0-security. RFC 9116 security.txt asset, ?op=security fallback and the OpenAPI path listing
    $securityTxtPath = dirname(__DIR__) . '/app/public/.well-known/security.txt';
    assertTrue(is_file($securityTxtPath), 'security.txt asset exists under app/public/.well-known');
    $securityTxt = is_file($securityTxtPath) ? (string)file_get_contents($securityTxtPath) : '';
    assertTrue(str_contains($securityTxt, 'Contact: mailto:security@oqlos.com'), 'security.txt carries the RFC 9116 Contact field');
    assertTrue(str_contains($securityTxt, 'Expires: '), 'security.txt carries the RFC 9116 Expires field');
    assertTrue(str_contains($securityTxt, 'Preferred-Languages: pl, en'), 'security.txt prefers Polish and English');
    assertTrue(str_contains($securityTxt, 'Canonical: https://oqlos.com/.well-known/security.txt'), 'security.txt declares its canonical URL');
    assertTrue(str_contains($securityTxt, 'Policy: https://oqlos.com/legal/sla.html'), 'security.txt links the security policy at /legal/sla.html');
    $securityResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'security'], [], $sessDir);
    assertTrue($securityResp['status'] === 200, '?op=security answers with HTTP 200');
    assertTrue(str_contains($securityResp['body'], 'Contact: mailto:security@oqlos.com'), '?op=security serves the security.txt contact line');
    assertTrue(str_contains($securityResp['body'], 'Policy: https://oqlos.com/legal/sla.html'), '?op=security serves the security.txt policy line');
    assertTrue(trim($securityResp['body']) === trim($securityTxt), '?op=security streams the exact security.txt asset');
    $openapiResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'openapi'], [], $sessDir);
    assertTrue($openapiResp['status'] === 200, '?op=openapi answers with HTTP 200');
    assertTrue(str_contains($openapiResp['body'], '/.well-known/security.txt'), 'OpenAPI document lists the /.well-known/security.txt path');

    // 0-pkce. OqlosAuth::buildPkceChallenge: pure RFC 7636 S256 code challenge base64url(sha256($verifier, true)) without padding
    $pkceVerifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $pkceChallenge = OqlosAuth::buildPkceChallenge($pkceVerifier);
    assertTrue(is_string($pkceChallenge), 'buildPkceChallenge returns a string');
    assertTrue($pkceChallenge === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'buildPkceChallenge reproduces the RFC 7636 appendix B S256 test vector');
    assertTrue(preg_match('/^[A-Za-z0-9_-]{43}$/D', $pkceChallenge) === 1, 'buildPkceChallenge emits exactly 43 unpadded base64url characters for the 32-byte SHA-256 digest');
    assertTrue(!str_contains($pkceChallenge, '=') && !str_contains($pkceChallenge, '+') && !str_contains($pkceChallenge, '/'), 'buildPkceChallenge never emits base64 padding or the standard +/ alphabet');
    assertTrue($pkceChallenge === rtrim(strtr(base64_encode(hash('sha256', $pkceVerifier, true)), '+/', '-_'), '='), 'buildPkceChallenge equals an independently computed base64url(sha256($verifier, true)) with padding stripped');
    assertTrue(OqlosAuth::buildPkceChallenge($pkceVerifier) === $pkceChallenge, 'buildPkceChallenge is deterministic across repeated calls');
    assertTrue(OqlosAuth::buildPkceChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXl') !== $pkceChallenge, 'buildPkceChallenge changes the output when a single verifier character changes');
    assertTrue(OqlosAuth::buildPkceChallenge('') === '47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU', 'buildPkceChallenge maps the empty verifier to the unpadded base64url SHA-256 of the empty string');

    // 0-admin-openapi. GET api.php?op=openapi: public OpenAPI 3.1.0 document served before the requireAdmin guard
    $adminApiScript = dirname(__DIR__) . '/app/admin/api.php';
    $openapiRes = $invokeLocalPhp($adminApiScript, ['op' => 'openapi'], [], $sessDir);
    assertTrue($openapiRes['exit'] === 0, 'GET api.php?op=openapi exits cleanly for an anonymous caller');
    assertTrue($openapiRes['status'] === 200, 'GET api.php?op=openapi answers HTTP 200 without any session cookie');
    $openapiDoc = json_decode($openapiRes['body'], true);
    assertTrue(is_array($openapiDoc), 'GET api.php?op=openapi returns a JSON object body');
    assertTrue(($openapiDoc['openapi'] ?? null) === '3.1.0', 'openapi document declares version 3.1.0');
    assertTrue(($openapiDoc['info']['title'] ?? null) === 'OqlOS Admin Studio API', 'openapi info.title names the Admin Studio API');
    assertTrue(is_array($openapiDoc['paths'] ?? null), 'openapi document exposes a paths map');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=healthz']['get']), 'openapi documents the public healthz operation');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=session']['get']), 'openapi documents the public session operation');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=config']['get']), 'openapi documents the admin config read operation');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=apply']['post']), 'openapi documents the admin save (apply) operation');
    assertTrue(($openapiDoc['paths']['/api.php?op=healthz']['get']['security'] ?? null) === [], 'openapi marks healthz as public with an empty security requirement');
    assertTrue(($openapiDoc['paths']['/api.php?op=session']['get']['security'] ?? null) === [], 'openapi marks session as public with an empty security requirement');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=config']['get']['responses']['401']), 'openapi documents the 401 PersonAuth gate on config reads');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=apply']['post']['responses']['401']), 'openapi documents the 401 PersonAuth gate on save');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=apply']['post']['responses']['403']), 'openapi documents the 403 CSRF gate on save');
    assertTrue(isset($openapiDoc['paths']['/api.php?op=apply']['post']['responses']['409']), 'openapi documents the 409 stale-revision conflict on save');
    $saveRequired = $openapiDoc['paths']['/api.php?op=apply']['post']['requestBody']['content']['application/json']['schema']['required'] ?? [];
    assertTrue(in_array('revision', $saveRequired, true) && in_array('draft', $saveRequired, true), 'openapi save schema requires the revision and draft fields');
    assertTrue(isset($openapiDoc['components']['securitySchemes']['personAuthSession']), 'openapi declares the personAuthSession cookie security scheme');
    // 0-admin-openapi-coverage. Every $op handled by api.php must be documented in the openapi paths and vice versa; guarded writes must document session, CSRF, 401 and 403.
    $apiCoverageSrc = (string)file_get_contents($adminApiScript);
    $apiCoverageGuardPos = strpos($apiCoverageSrc, 'OqlosAuth::requireAdmin()');
    assertTrue(is_int($apiCoverageGuardPos), 'api.php keeps the OqlosAuth::requireAdmin guard for the coverage scan');
    $apiHandledOps = [];
    if (preg_match_all("/\\\$op === '([^']+)'/", $apiCoverageSrc, $apiOpMatches, PREG_OFFSET_CAPTURE) > 0) {
        foreach ($apiOpMatches[1] as $apiOpMatch) {
            $apiHandledOps[$apiOpMatch[0]] = (int)$apiOpMatch[1];
        }
    }
    assertTrue(count($apiHandledOps) >= 24, 'the coverage scan finds every $op handler in api.php, including config/save, config/render, config/rollback, propose, preview and rollback');
    $apiDocumentedOps = [];
    foreach (array_keys($openapiDoc['paths'] ?? []) as $apiPathKey) {
        assertTrue(is_string($apiPathKey) && preg_match('#^/api\.php\?op=([A-Za-z0-9._/-]+)$#', $apiPathKey, $apiPathOp) === 1, 'every openapi path key follows the /api.php?op=<name> convention');
        $apiDocumentedOps[] = $apiPathOp[1];
    }
    assertTrue(count($apiDocumentedOps) === count(array_unique($apiDocumentedOps)), 'the openapi paths document each op exactly once');
    foreach (array_keys($apiHandledOps) as $apiOp) {
        assertTrue(in_array($apiOp, $apiDocumentedOps, true), "op={$apiOp} handled by api.php is documented in the openapi paths");
    }
    foreach ($apiDocumentedOps as $apiOp) {
        assertTrue(isset($apiHandledOps[$apiOp]), "op={$apiOp} documented in the openapi paths is handled by api.php");
    }
    foreach ($apiHandledOps as $apiOp => $apiOpPos) {
        if ($apiOpPos <= $apiCoverageGuardPos) {
            continue;
        }
        $apiOpDoc = $openapiDoc['paths']['/api.php?op=' . $apiOp] ?? null;
        assertTrue(is_array($apiOpDoc), "op={$apiOp} behind the admin guard has an openapi path entry");
        if (!is_array($apiOpDoc)) {
            continue;
        }
        if (isset($apiOpDoc['post'])) {
            assertTrue(($apiOpDoc['post']['security'] ?? null) === [['personAuthSession' => []]], "op={$apiOp} post documents the personAuthSession security requirement");
            assertTrue(str_contains((string)($apiOpDoc['post']['summary'] ?? ''), 'CSRF'), "op={$apiOp} post summary documents the CSRF requirement");
            assertTrue(isset($apiOpDoc['post']['responses']['401']), "op={$apiOp} post documents the 401 not-authenticated response");
            assertTrue(isset($apiOpDoc['post']['responses']['403']), "op={$apiOp} post documents the 403 CSRF rejection response");
        }
        if (isset($apiOpDoc['get'])) {
            assertTrue(($apiOpDoc['get']['security'] ?? null) === [['personAuthSession' => []]], "op={$apiOp} get documents the personAuthSession security requirement");
            assertTrue(isset($apiOpDoc['get']['responses']['401']), "op={$apiOp} get documents the 401 not-authenticated response");
        }
    }
    $adminApiSource = (string)file_get_contents($adminApiScript);
    $adminGuardPos = strpos($adminApiSource, 'OqlosAuth::requireAdmin()');
    assertTrue(is_int($adminGuardPos), 'admin api.php keeps the OqlosAuth::requireAdmin guard');
    assertTrue(str_contains($adminApiSource, "\$op === 'openapi' && \$method === 'GET'"), 'openapi op is registered as a GET-only operation');
    $openapiOpPos = strpos($adminApiSource, "\$op === 'openapi'");
    assertTrue(is_int($openapiOpPos) && $openapiOpPos < $adminGuardPos, 'openapi op is handled before the requireAdmin guard so it stays public');
    assertTrue(is_int(strpos($adminApiSource, "\$op === 'session'")) && strpos($adminApiSource, "\$op === 'session'") < $adminGuardPos, 'session op stays before the requireAdmin guard');
    assertTrue(is_int(strpos($adminApiSource, "\$op === 'config'")) && strpos($adminApiSource, "\$op === 'config'") > $adminGuardPos, 'config op stays behind the requireAdmin guard');
    $adminConfigAnon = $invokeLocalPhp($adminApiScript, ['op' => 'config'], [], $sessDir);
    assertTrue($adminConfigAnon['status'] === 401, 'GET api.php?op=config still answers 401 for anonymous callers after exposing openapi');

    // 0-state. isValidStateToken: pure base64url OIDC state token format check without session access
    $validState = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    assertTrue(is_bool(OqlosAuth::isValidStateToken($validState)), 'isValidStateToken returns a bool');
    assertTrue(OqlosAuth::isValidStateToken($validState) === true, 'isValidStateToken accepts the 43-character unpadded base64url shape produced by beginLogin');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('A', 43)) === true, 'isValidStateToken accepts exactly 43 alphanumeric base64url characters');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('-', 43)) === true, 'isValidStateToken accepts the base64url minus character');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('_', 43)) === true, 'isValidStateToken accepts the base64url underscore character');
    assertTrue(OqlosAuth::isValidStateToken('') === false, 'isValidStateToken rejects an empty token');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('A', 42)) === false, 'isValidStateToken rejects a token one character short');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('A', 44)) === false, 'isValidStateToken rejects a token one character too long');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('A', 42) . '=') === false, 'isValidStateToken rejects base64 padding characters');
    assertTrue(OqlosAuth::isValidStateToken('+' . str_repeat('A', 42)) === false, 'isValidStateToken rejects the standard base64 plus character');
    assertTrue(OqlosAuth::isValidStateToken('/' . str_repeat('A', 42)) === false, 'isValidStateToken rejects the standard base64 slash character');
    assertTrue(OqlosAuth::isValidStateToken(' ' . str_repeat('A', 42)) === false, 'isValidStateToken rejects whitespace inside the token');
    assertTrue(OqlosAuth::isValidStateToken(str_repeat('A', 43) . "\n") === false, 'isValidStateToken rejects a trailing newline');
    assertTrue(OqlosAuth::isValidStateToken($validState) === OqlosAuth::isValidStateToken($validState), 'isValidStateToken is deterministic across repeated calls');
    $stateSessionStatus = session_status();
    OqlosAuth::isValidStateToken($validState);
    OqlosAuth::isValidStateToken('not-a-valid-state-token');
    assertTrue(session_status() === $stateSessionStatus, 'isValidStateToken never touches session state');

    // 0-callback. handleCallback: isValidStateToken fast-fail guard before hash_equals keeps the 403 state error
    session_save_path($sessDir);
    OqlosAuth::startSession();
    $cbFlowState = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $cbOtherState = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $cbExpectState403 = static function (string $state, string $msg) use ($cbFlowState): void {
        $_SESSION['oauth_flow'] = ['state' => $cbFlowState, 'verifier' => 'cb-verifier', 'exp' => time() + 300];
        try {
            OqlosAuth::handleCallback(['code' => 'cb-code', 'state' => $state]);
        } catch (\RuntimeException $e) {
            assertTrue($e->getCode() === 403, $msg . ' throws with HTTP code 403');
            assertTrue($e->getMessage() === 'Nieprawidłowy parametr state.', $msg . ' keeps the 403 error message');
            assertTrue(!isset($_SESSION['oauth_flow']), $msg . ' consumes the one-time oauth_flow');
            return;
        }
        assertTrue(false, $msg . ' must throw');
    };
    $cbExpectState403('', 'handleCallback with an empty state');
    $cbExpectState403('not-a-valid-state-token', 'handleCallback with a malformed state');
    $cbExpectState403(str_repeat('A', 44), 'handleCallback with an oversized state');
    $cbExpectState403($cbOtherState, 'handleCallback with a well-formed but non-matching state');
    $_SESSION['oauth_flow'] = ['state' => $cbFlowState, 'verifier' => 'cb-verifier', 'exp' => time() + 300];
    try {
        OqlosAuth::handleCallback(['state' => $cbFlowState]);
        assertTrue(false, 'handleCallback with a matching state but no code must throw');
    } catch (\RuntimeException $e) {
        assertTrue($e->getCode() === 403 && $e->getMessage() === 'Nieprawidłowy kod autoryzacji.', 'handleCallback passes a well-formed matching state through the guard and fails later on the missing code with 403');
    }

    // 0-allowlist. isAllowedEmail: pure shared allowlist gate backing the handleCallback 403 rejection
    $allowCfg = [
        'allowed_emails' => ['info@prototypowanie.pl', 'tom@sapletta.com'],
        'admin_emails' => ['admin@oqlos.com'],
    ];
    assertTrue(is_bool(OqlosAuth::isAllowedEmail('tom@sapletta.com', $allowCfg)), 'isAllowedEmail returns a bool');
    assertTrue(OqlosAuth::isAllowedEmail('TOM@SAPLETTA.COM', $allowCfg) === true, 'isAllowedEmail matches allowed_emails case-insensitively');
    assertTrue(OqlosAuth::isAllowedEmail('  tom@sapletta.com  ', $allowCfg) === true, 'isAllowedEmail trims the checked email before comparing');
    assertTrue(OqlosAuth::isAllowedEmail('admin@oqlos.com', $allowCfg) === true, 'isAllowedEmail also accepts admin_emails entries');
    assertTrue(OqlosAuth::isAllowedEmail('tom@sapletta.com.evil.example', $allowCfg) === false, 'isAllowedEmail rejects lookalike addresses');
    assertTrue(OqlosAuth::isAllowedEmail('nobody@example.com', $allowCfg) === false, 'isAllowedEmail rejects addresses outside every allowlist');
    assertTrue(OqlosAuth::isAllowedEmail('', $allowCfg) === false, 'isAllowedEmail rejects an empty email');
    assertTrue(OqlosAuth::isAllowedEmail('tom@sapletta.com', ['allowed_emails' => []]) === false, 'isAllowedEmail rejects everything when the allowlists are empty');
    assertTrue(OqlosAuth::isAllowedEmail('tom@sapletta.com', $allowCfg) === OqlosAuth::isAllowedEmail('tom@sapletta.com', $allowCfg), 'isAllowedEmail is deterministic across repeated calls');
    $authSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/OqlosAuth.php');
    assertTrue(str_contains($authSource, '|| !self::isAllowedEmail($email, $cfg)) {'), 'handleCallback delegates the allowlist decision to isAllowedEmail');
    assertTrue(!str_contains($authSource, "!in_array(\$email, \$cfg['allowed_emails'], true)"), 'handleCallback no longer inlines the allowed_emails in_array check');
    assertTrue(str_contains($authSource, "throw new \\RuntimeException('Brak uprawnień administratora dla tego konta.', 403);"), 'handleCallback keeps the 403 rejection for accounts outside the allowlist');
    assertTrue(OqlosAuth::isSessionExpired(['exp' => 999], 1000) === true, 'isSessionExpired returns true when exp < now');
    assertTrue(OqlosAuth::isSessionExpired(['exp' => 1000], 1000) === false, 'isSessionExpired returns false when exp === now');
    assertTrue(OqlosAuth::isSessionExpired(['exp' => 1001], 1000) === false, 'isSessionExpired returns false when exp > now');
    assertTrue(OqlosAuth::isSessionExpired([], 1000) === true, 'isSessionExpired returns true when exp is missing');
    assertTrue(OqlosAuth::isSessionExpired(['exp' => 0], 0) === false, 'isSessionExpired returns false at boundary 0 === 0');
    assertTrue(OqlosAuth::isSessionExpired(['exp' => 999], 1000) === OqlosAuth::isSessionExpired(['exp' => 999], 1000), 'isSessionExpired is deterministic');
    assertTrue(str_contains($authSource, 'self::isSessionExpired($admin, time())'), 'actor() delegates session expiry check to isSessionExpired($admin, time())');

    // 1. Default profile validation (v2 + B2B packages)
    $profile = OqlosPageDsl::defaultProfile();
    $validated = OqlosPageDsl::validate($profile);
    assertTrue($validated['schema'] === 'dsllm.oqlos-page/2', 'schema matches dsllm.oqlos-page/2');
    assertTrue($validated['revision'] === 1, 'initial revision is 1');
    assertTrue(count($validated['packages']) === 4, 'four B2B packages present');
    foreach (['dark', 'light', 'compact'] as $allowedTheme) {
        $themeProfile = $profile;
        $themeProfile['theme'] = $allowedTheme;
        assertTrue(OqlosPageDsl::validate($themeProfile)['theme'] === $allowedTheme, 'validate accepts theme ' . $allowedTheme);
    }
    $badThemeThrown = false;
    try {
        $badThemeProfile = $profile;
        $badThemeProfile['theme'] = 'neon';
        OqlosPageDsl::validate($badThemeProfile);
    } catch (\InvalidArgumentException $e) {
        $badThemeThrown = ($e->getCode() === 422);
    }
    assertTrue($badThemeThrown, 'validate rejects unsupported theme neon with 422');
    assertTrue(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/lib/OqlosPageDsl.php'), 'self::isValidTheme($theme)'),
        'OqlosPageDsl::validate checks isValidTheme($theme)'
    );

    // 1-heading. The first line of renderTextSummary: plain-text brand name and domain
    $headingProfile = OqlosPageDsl::defaultProfile();
    $headingValidated = OqlosPageDsl::validate($headingProfile);
    $headingExpected = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$headingValidated['brand']['name'])))
        . ' — ' . trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$headingValidated['brand']['domain'])));
    assertTrue(explode("\n", OqlosRenderer::renderTextSummary($headingProfile))[0] === $headingExpected, 'renderTextSummary starts with the brand name and domain as plain text');

    // 1a-bis-ii. isKnownLegalDocument: pure strict allowlist membership check against legalDocumentNames()
    assertTrue(is_bool(OqlosPageDsl::isKnownLegalDocument('privacy')), 'isKnownLegalDocument returns a bool');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('dpa') === true, 'isKnownLegalDocument accepts the dpa document id');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('privacy') === true, 'isKnownLegalDocument accepts the privacy document id');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('sla') === true, 'isKnownLegalDocument accepts the sla document id');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('terms') === true, 'isKnownLegalDocument accepts the terms document id');
    foreach (OqlosPageDsl::legalDocumentNames() as $legalDocName) {
        assertTrue(OqlosPageDsl::isKnownLegalDocument($legalDocName) === true, "isKnownLegalDocument accepts every legalDocumentNames entry: {$legalDocName}");
    }
    assertTrue(OqlosPageDsl::isKnownLegalDocument('Privacy') === false, 'isKnownLegalDocument rejects a capitalized Privacy');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('PRIVACY') === false, 'isKnownLegalDocument rejects an uppercase PRIVACY');
    assertTrue(OqlosPageDsl::isKnownLegalDocument(' privacy') === false, 'isKnownLegalDocument rejects a leading-space variant without trimming');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('privacy ') === false, 'isKnownLegalDocument rejects a trailing-space variant without trimming');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('privacy.html') === false, 'isKnownLegalDocument rejects a filename-style variant');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('legal/privacy') === false, 'isKnownLegalDocument rejects a path-style variant');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('gdpr') === false, 'isKnownLegalDocument rejects an unknown document id');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('') === false, 'isKnownLegalDocument rejects an empty string');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('0') === false, 'isKnownLegalDocument rejects a numeric string absent from the allowlist');
    assertTrue(OqlosPageDsl::isKnownLegalDocument('privacy') === OqlosPageDsl::isKnownLegalDocument('privacy'), 'isKnownLegalDocument is deterministic across repeated calls');

    // 1a-ter. isValidTheme: pure strict 'dark'/'light' theme check without trimming or case folding
    assertTrue(is_bool(OqlosPageDsl::isValidTheme('dark')), 'isValidTheme returns a bool');
    assertTrue(OqlosPageDsl::isValidTheme('dark') === true, 'isValidTheme accepts the exact string dark');
    assertTrue(OqlosPageDsl::isValidTheme('light') === true, 'isValidTheme accepts the exact string light');
    assertTrue(OqlosPageDsl::isValidTheme('compact') === false, 'isValidTheme rejects compact even though THEMES lists it');
    assertTrue(OqlosPageDsl::isValidTheme('Dark') === false, 'isValidTheme rejects a capitalized Dark');
    assertTrue(OqlosPageDsl::isValidTheme('LIGHT') === false, 'isValidTheme rejects an uppercase LIGHT');
    assertTrue(OqlosPageDsl::isValidTheme('dARK') === false, 'isValidTheme rejects mixed-case dARK');
    assertTrue(OqlosPageDsl::isValidTheme(' dark') === false, 'isValidTheme rejects a leading space');
    assertTrue(OqlosPageDsl::isValidTheme('light ') === false, 'isValidTheme rejects a trailing space');
    assertTrue(OqlosPageDsl::isValidTheme('dark light') === false, 'isValidTheme rejects combined theme names');
    assertTrue(OqlosPageDsl::isValidTheme('') === false, 'isValidTheme rejects an empty string');
    assertTrue(OqlosPageDsl::isValidTheme('0') === false, 'isValidTheme rejects a numeric string');
    assertTrue(OqlosPageDsl::isValidTheme('dark') === OqlosPageDsl::isValidTheme('dark'), 'isValidTheme is deterministic across repeated calls');

    // 1b. exportCatalogJson: canonical oqlos.catalog/v1 export of enabled B2B packages
    $catalog = OqlosPageDsl::exportCatalogJson($validated);
    assertTrue(
        array_keys($catalog) === ['schema', 'revision', 'profile_schema', 'domain', 'currency', 'packages'],
        'exportCatalogJson exposes exactly schema, revision, profile_schema, domain, currency and packages'
    );
    assertTrue($catalog['schema'] === 'oqlos.catalog/v1', 'exportCatalogJson stamps the oqlos.catalog/v1 catalog schema');
    assertTrue($catalog['revision'] === 1, 'exportCatalogJson carries the profile revision');
    assertTrue($catalog['profile_schema'] === 'dsllm.oqlos-page/2', 'exportCatalogJson exposes the source profile schema');
    assertTrue($catalog['domain'] === 'oqlos.com', 'exportCatalogJson pins the oqlos.com domain');
    assertTrue($catalog['currency'] === 'PLN', 'exportCatalogJson pins the PLN currency');
    assertTrue(count($catalog['packages']) === 4, 'exportCatalogJson exports all enabled default packages');
    assertTrue(
        array_column($catalog['packages'], 'id') === array_column($validated['packages'], 'id'),
        'exportCatalogJson preserves the source package order'
    );
    $catalogDisabled = $validated;
    $catalogDisabled['revision'] = 9;
    $catalogDisabled['packages'][0]['enabled'] = false;
    $catalogDisabled['packages'][] = 'not-a-package';
    $catalogSnapshot = $catalogDisabled;
    $catalogPartial = OqlosPageDsl::exportCatalogJson($catalogDisabled);
    assertTrue(
        $catalogPartial['revision'] === 9 && count($catalogPartial['packages']) === 3,
        'exportCatalogJson tracks the profile revision and skips disabled and malformed packages'
    );
    assertTrue(
        !in_array('oqlos-lab-start', array_column($catalogPartial['packages'], 'id'), true),
        'exportCatalogJson omits the disabled package id'
    );
    assertTrue($catalogDisabled === $catalogSnapshot, 'exportCatalogJson never mutates the profile');
    assertTrue(OqlosPageDsl::exportCatalogJson($validated) === $catalog, 'exportCatalogJson is deterministic across repeated calls');
    assertTrue(
        OqlosPageDsl::exportCatalogJson([]) === [
            'schema' => OqlosPageDsl::CATALOG_SCHEMA,
            'revision' => 0,
            'profile_schema' => OqlosPageDsl::SCHEMA,
            'domain' => 'oqlos.com',
            'currency' => 'PLN',
            'packages' => [],
        ],
        'exportCatalogJson of an empty profile yields revision 0, no packages and canonical metadata'
    );

    // 1c. enabledPackages: pure re-indexed listing that drops disabled and malformed entries
    $enabledPkgs = OqlosPageDsl::enabledPackages($validated);
    assertTrue(
        array_column($enabledPkgs, 'id') === ['oqlos-lab-start', 'oqlos-hardware-rig', 'oqlos-dsllm-studio', 'oqlos-enterprise-gxp'],
        'enabledPackages returns every default package in profile order'
    );
    assertTrue(array_keys($enabledPkgs) === [0, 1, 2, 3], 'enabledPackages returns a re-indexed 0-based list');
    assertTrue($enabledPkgs[1] === $validated['packages'][1], 'enabledPackages returns the package payloads unchanged');
    $mixedProfile = $validated;
    $mixedProfile['packages'] = [
        'lab' => $validated['packages'][0],
        'not-an-array' => 'oqlos-hardware-rig',
        5 => ['name' => 'No id package', 'enabled' => true],
        'rig' => array_merge($validated['packages'][1], ['enabled' => false]),
        'studio' => $validated['packages'][2],
        'gxp-no-flag' => array_diff_key($validated['packages'][3], ['enabled' => true]),
    ];
    $mixedBefore = $mixedProfile;
    $mixedEnabled = OqlosPageDsl::enabledPackages($mixedProfile);
    assertTrue(
        array_column($mixedEnabled, 'id') === ['oqlos-lab-start', 'oqlos-dsllm-studio', 'oqlos-enterprise-gxp'],
        'enabledPackages drops disabled and malformed entries while keeping flagless packages'
    );
    assertTrue(array_keys($mixedEnabled) === [0, 1, 2], 'enabledPackages re-indexes string-keyed and sparse package lists');
    assertTrue($mixedProfile === $mixedBefore, 'enabledPackages never mutates the profile');
    assertTrue(OqlosPageDsl::enabledPackages($mixedProfile) === $mixedEnabled, 'enabledPackages is deterministic across repeated calls');
    assertTrue(OqlosPageDsl::enabledPackages([]) === [], 'enabledPackages of a profile without packages returns an empty list');
    $notListProfile = $validated;
    $notListProfile['packages'] = 'oqlos-hardware-rig';
    assertTrue(OqlosPageDsl::enabledPackages($notListProfile) === [], 'enabledPackages of a non-list packages member returns an empty list');
    $allDisabled = $validated;
    foreach ($allDisabled['packages'] as $i => $pkg) {
        $allDisabled['packages'][$i]['enabled'] = false;
    }
    assertTrue(OqlosPageDsl::enabledPackages($allDisabled) === [], 'enabledPackages returns an empty list when every package is disabled');
    assertTrue(is_int(OqlosPageDsl::countEnabledPackages($validated)), 'countEnabledPackages returns an int');
    assertTrue(OqlosPageDsl::countEnabledPackages($validated) === 4, 'countEnabledPackages counts every enabled default package');
    assertTrue(OqlosPageDsl::countEnabledPackages($mixedProfile) === 3, 'countEnabledPackages skips disabled and malformed entries exactly like enabledPackages');
    assertTrue(OqlosPageDsl::countEnabledPackages($mixedProfile) === count(OqlosPageDsl::enabledPackages($mixedProfile)), 'countEnabledPackages always equals the count of enabledPackages');
    assertTrue(OqlosPageDsl::countEnabledPackages([]) === 0, 'countEnabledPackages of a profile without packages returns 0');
    assertTrue(OqlosPageDsl::countEnabledPackages($notListProfile) === 0, 'countEnabledPackages of a non-list packages member returns 0');
    assertTrue(OqlosPageDsl::countEnabledPackages($allDisabled) === 0, 'countEnabledPackages returns 0 when every package is disabled');
    OqlosPageDsl::countEnabledPackages($mixedProfile);
    assertTrue($mixedProfile === $mixedBefore, 'countEnabledPackages never mutates the profile');
    assertTrue(OqlosPageDsl::countEnabledPackages($validated) === OqlosPageDsl::countEnabledPackages($validated), 'countEnabledPackages is deterministic across repeated calls');

    // 1c.1. validateRevisionParam: strict positive decimal revision query parser
    assertTrue(OqlosPageDsl::validateRevisionParam(null) === null, 'validateRevisionParam returns null for a null input');
    assertTrue(OqlosPageDsl::validateRevisionParam('') === null, 'validateRevisionParam returns null for an empty string');
    assertTrue(OqlosPageDsl::validateRevisionParam('1') === 1, 'validateRevisionParam accepts the lower bound 1');
    assertTrue(OqlosPageDsl::validateRevisionParam('9') === 9, 'validateRevisionParam accepts a single nonzero digit');
    assertTrue(OqlosPageDsl::validateRevisionParam('42') === 42, 'validateRevisionParam parses a canonical decimal revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('9999999') === 9999999, 'validateRevisionParam accepts the upper bound 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam('0') === null, 'validateRevisionParam rejects zero');
    assertTrue(OqlosPageDsl::validateRevisionParam('-1') === null, 'validateRevisionParam rejects negative values');
    assertTrue(OqlosPageDsl::validateRevisionParam('01') === null, 'validateRevisionParam rejects leading zeros');
    assertTrue(OqlosPageDsl::validateRevisionParam('007') === null, 'validateRevisionParam rejects multi-digit leading zeros');
    assertTrue(OqlosPageDsl::validateRevisionParam('10000000') === null, 'validateRevisionParam rejects values above 9999999');
    assertTrue(OqlosPageDsl::validateRevisionParam('1.5') === null, 'validateRevisionParam rejects decimal fractions');
    assertTrue(OqlosPageDsl::validateRevisionParam('1e3') === null, 'validateRevisionParam rejects exponent notation');
    assertTrue(OqlosPageDsl::validateRevisionParam('+7') === null, 'validateRevisionParam rejects an explicit plus sign');
    assertTrue(OqlosPageDsl::validateRevisionParam('abc') === null, 'validateRevisionParam rejects alphabetic input');
    assertTrue(OqlosPageDsl::validateRevisionParam('12a') === null, 'validateRevisionParam rejects trailing garbage');
    assertTrue(OqlosPageDsl::validateRevisionParam(' 5') === null, 'validateRevisionParam rejects leading whitespace');
    assertTrue(OqlosPageDsl::validateRevisionParam('5 ') === null, 'validateRevisionParam rejects trailing whitespace');
    assertTrue(OqlosPageDsl::validateRevisionParam(' ') === null, 'validateRevisionParam rejects whitespace-only input');
    assertTrue(OqlosPageDsl::validateRevisionParam("1\n") === null, 'validateRevisionParam rejects a trailing newline');
    assertTrue(is_int(OqlosPageDsl::validateRevisionParam('15')) && OqlosPageDsl::validateRevisionParam('15') === 15, 'validateRevisionParam returns an int for a valid revision');
    assertTrue(OqlosPageDsl::validateRevisionParam('9999999') === OqlosPageDsl::validateRevisionParam('9999999'), 'validateRevisionParam is deterministic across repeated calls');

    // 1c-ter. buildPkceChallenge: pure RFC 7636 S256 code challenge (unpadded base64url sha256)
    $pkceVerifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    $pkceChallenge = OqlosAuth::buildPkceChallenge($pkceVerifier);
    assertTrue($pkceChallenge === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'buildPkceChallenge reproduces the RFC 7636 Appendix B S256 test vector');
    assertTrue(
        $pkceChallenge === rtrim(strtr(base64_encode(hash('sha256', $pkceVerifier, true)), '+/', '-_'), '='),
        'buildPkceChallenge equals inline base64url(sha256($verifier, true)) without padding'
    );
    assertTrue(preg_match('/^[A-Za-z0-9\-_]{43}$/D', $pkceChallenge) === 1, 'buildPkceChallenge emits exactly 43 unpadded base64url characters');
    assertTrue(!str_contains($pkceChallenge, '=') && !str_contains($pkceChallenge, '+') && !str_contains($pkceChallenge, '/'), 'buildPkceChallenge never emits =, + or /');
    assertTrue(OqlosAuth::buildPkceChallenge('') === '47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU', 'buildPkceChallenge of an empty verifier is the unpadded base64url sha256 of the empty string');
    assertTrue(OqlosAuth::buildPkceChallenge($pkceVerifier) === $pkceChallenge, 'buildPkceChallenge is deterministic across repeated calls');
    assertTrue(OqlosAuth::buildPkceChallenge('a') !== OqlosAuth::buildPkceChallenge('b'), 'buildPkceChallenge distinguishes different verifiers');
    assertTrue(strlen(OqlosAuth::buildPkceChallenge(str_repeat('v', 128))) === 43, 'buildPkceChallenge always yields a fixed 43-character challenge for any verifier length');

    // 1d. legalDocumentNames: pure sorted allowlist matching exported site/legal documents
    $legalNames = OqlosPageDsl::legalDocumentNames();
    assertTrue(is_array($legalNames) && $legalNames === ['dpa', 'privacy', 'sla', 'terms'], 'legalDocumentNames returns the sorted legal document allowlist');
    assertTrue(array_keys($legalNames) === [0, 1, 2, 3], 'legalDocumentNames returns a plain zero-indexed list');
    $legalSorted = $legalNames;
    sort($legalSorted, SORT_STRING);
    assertTrue($legalSorted === $legalNames, 'legalDocumentNames is sorted ascending');
    $exportedLegal = [];
    foreach (glob(dirname(__DIR__) . '/site/legal/*.html') ?: [] as $exportedLegalFile) {
        $exportedLegal[] = basename($exportedLegalFile, '.html');
    }
    sort($exportedLegal, SORT_STRING);
    assertTrue($exportedLegal === $legalNames, 'legalDocumentNames matches exactly the exported site/legal documents');
    foreach ($legalNames as $legalName) {
        assertTrue(is_string($legalName) && $legalName !== '', 'legalDocumentNames entries are non-empty strings');
    }
    $legalMutated = OqlosPageDsl::legalDocumentNames();
    $legalMutated[] = 'rogue-doc';
    assertTrue(OqlosPageDsl::legalDocumentNames() === ['dpa', 'privacy', 'sla', 'terms'], 'legalDocumentNames returns a fresh array unaffected by caller mutation');
    assertTrue(OqlosPageDsl::legalDocumentNames() === $legalNames, 'legalDocumentNames is deterministic across repeated calls');

    // 1d-ter. isValidCsrfFormat: pure 32-128 hex CSRF token format check without session side effects
    $csrfFmtLower32 = str_repeat('0123456789abcdef', 2);
    $csrfFmtUpper32 = str_repeat('0123456789ABCDEF', 2);
    $csrfFmtMixed48 = str_repeat('AbCdEf0123456789', 3);
    $csrfFmtHex128 = str_repeat('deadbeef', 16);
    $csrfFmtSession = session_status();
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtLower32) === true, 'isValidCsrfFormat accepts a 32-character lowercase hex token');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtUpper32) === true, 'isValidCsrfFormat accepts a 32-character uppercase hex token');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtMixed48) === true, 'isValidCsrfFormat accepts mixed-case hex tokens inside the 32-128 range');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtHex128) === true, 'isValidCsrfFormat accepts a 128-character hex token at the upper bound');
    assertTrue(OqlosAuth::isValidCsrfFormat(bin2hex(random_bytes(24))) === true, 'isValidCsrfFormat accepts freshly generated 48-character csrf tokens');
    assertTrue(OqlosAuth::isValidCsrfFormat(substr($csrfFmtLower32, 0, 31)) === false, 'isValidCsrfFormat rejects a 31-character hex token below the lower bound');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtHex128 . '0') === false, 'isValidCsrfFormat rejects a 129-character hex token above the upper bound');
    assertTrue(OqlosAuth::isValidCsrfFormat('') === false, 'isValidCsrfFormat rejects an empty token');
    assertTrue(OqlosAuth::isValidCsrfFormat(substr($csrfFmtLower32, 0, 31) . 'g') === false, 'isValidCsrfFormat rejects non-hexadecimal characters');
    assertTrue(OqlosAuth::isValidCsrfFormat(' ' . $csrfFmtLower32) === false, 'isValidCsrfFormat rejects leading whitespace');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtLower32 . "\n") === false, 'isValidCsrfFormat rejects a trailing newline');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtLower32 . ' ') === false, 'isValidCsrfFormat rejects a trailing space');
    assertTrue(OqlosAuth::isValidCsrfFormat('z' . substr($csrfFmtLower32, 1)) === false, 'isValidCsrfFormat rejects non-hex characters anywhere in the token');
    assertTrue(session_status() === $csrfFmtSession, 'isValidCsrfFormat never starts or changes the session');
    assertTrue(OqlosAuth::isValidCsrfFormat($csrfFmtMixed48) === OqlosAuth::isValidCsrfFormat($csrfFmtMixed48), 'isValidCsrfFormat is deterministic across repeated calls');

    // 2. Deterministic NL -> DSL propose (theme, section, price, featured, title)
    $proposed = OqlosPageDsl::propose(
        "motyw jasny\nukryj hardware\nzmień cenę oqlos-hardware-rig na 8 400 PLN\nwyróżnij oqlos-dsllm-studio\ntytuł: Nowy nagłówek OqlOS",
        $validated
    );
    assertTrue($proposed['profile']['theme'] === 'light', 'theme switched to light');
    $hwSec = array_values(array_filter($proposed['profile']['sections'], static fn(array $s): bool => $s['id'] === 'hardware'));
    assertTrue(count($hwSec) === 1 && $hwSec[0]['visible'] === false, 'hardware section hidden');
    assertTrue($proposed['profile']['hero']['title'] === 'Nowy nagłówek OqlOS', 'hero title updated');
    $rigPkg = array_values(array_filter($proposed['profile']['packages'], static fn(array $p): bool => $p['id'] === 'oqlos-hardware-rig'));
    $studioPkg = array_values(array_filter($proposed['profile']['packages'], static fn(array $p): bool => $p['id'] === 'oqlos-dsllm-studio'));
    assertTrue($rigPkg[0]['price'] === '8 400 PLN' && $rigPkg[0]['featured'] === false, 'hardware rig price updated & unfeatured');
    assertTrue($studioPkg[0]['featured'] === true, 'dsllm studio featured');

    // 3. Versioning, SHA-256 verification, history, conflict check, tamper detection, rollback
    $storeFile = $tmpDir . '/versions.json';
    $rev2 = OqlosPageDsl::saveVersion($storeFile, $proposed['profile'], 'tester', 'Switch to light + pricing', 1);
    assertTrue($rev2['revision'] === 2, 'saved revision is 2');
    $hist = OqlosPageDsl::history($storeFile);
    assertTrue(count($hist) === 2 && $hist[0]['revision'] === 2, 'history lists rev 2 first');

    $conflictCaught = false;
    try {
        OqlosPageDsl::saveVersion($storeFile, $proposed['profile'], 'tester', 'Stale', 1);
    } catch (\RuntimeException $e) {
        $conflictCaught = ($e->getCode() === 409);
    }
    assertTrue($conflictCaught, 'optimistic lock conflict returns 409');

    $rev3 = OqlosPageDsl::rollback($storeFile, 1, 'tester');
    assertTrue($rev3['revision'] === 3 && $rev3['theme'] === 'dark', 'rollback restores dark theme at rev 3');

    $tamperStore = $tmpDir . '/tampered.json';
    copy($storeFile, $tamperStore);
    $raw = json_decode((string)file_get_contents($tamperStore), true);
    $raw['versions'][0]['profile']['theme'] = 'light';
    file_put_contents($tamperStore, json_encode($raw));
    $tamperCaught = false;
    try {
        OqlosPageDsl::current($tamperStore, 1);
    } catch (\RuntimeException $e) {
        $tamperCaught = ($e->getCode() === 500);
    }
    assertTrue($tamperCaught, 'tampered SHA-256 store rejected with 500');

    // 3a. listRevisions: pure ordered revision summaries (revision, schema, theme, updated_at, actor, note)
    $storeBytesBefore = (string)file_get_contents($storeFile);
    $storeMtimeBefore = filemtime($storeFile);
    $revRows = OqlosPageDsl::listRevisions($storeFile);
    assertTrue(is_array($revRows) && count($revRows) === 3, 'listRevisions returns all three stored revisions');
    assertTrue(array_column($revRows, 'revision') === [3, 2, 1], 'listRevisions orders rows newest-first');
    assertTrue(
        array_keys($revRows[0]) === ['revision', 'schema', 'theme', 'updated_at', 'actor', 'note'],
        'listRevisions rows expose exactly revision, schema, theme, updated_at, actor and note'
    );
    foreach ($revRows as $revRow) {
        assertTrue($revRow['schema'] === 'dsllm.oqlos-page/2', 'listRevisions exposes dsllm.oqlos-page/2 schema for revision ' . $revRow['revision']);
    }
    assertTrue(
        $revRows[0]['theme'] === 'dark' && $revRows[1]['theme'] === 'light' && $revRows[2]['theme'] === 'dark',
        'listRevisions exposes per-revision themes (rollback dark, proposal light, base dark)'
    );
    $rev2Row = $revRows[1];
    assertTrue(
        is_string($rev2Row['updated_at']) && $rev2Row['updated_at'] !== '',
        'listRevisions exposes the updated_at timestamp of the stored revision'
    );
    assertTrue(
        is_string($rev2Row['actor']) && $rev2Row['actor'] !== ''
            && is_string($rev2Row['note']) && $rev2Row['note'] !== '',
        'listRevisions exposes non-empty actor and note of the stored revision'
    );
    assertTrue(
        [$rev2Row['actor'], $rev2Row['note']] === ['tester', 'Switch to light + pricing']
            || [$rev2Row['actor'], $rev2Row['note']] === ['Switch to light + pricing', 'tester'],
        'listRevisions surfaces the stored actor and note values of revision 2'
    );
    clearstatcache(true, $storeFile);
    assertTrue((string)file_get_contents($storeFile) === $storeBytesBefore, 'listRevisions does not rewrite the store file');
    assertTrue(filemtime($storeFile) === $storeMtimeBefore, 'listRevisions keeps the store file mtime untouched');
    $missingStore = $tmpDir . '/missing-versions.json';
    assertTrue(OqlosPageDsl::listRevisions(null) === [], 'listRevisions of a null store returns an empty list');
    assertTrue(OqlosPageDsl::listRevisions('') === [], 'listRevisions of an empty store path returns an empty list');
    assertTrue(OqlosPageDsl::listRevisions($missingStore) === [], 'listRevisions of a missing store returns an empty list');
    assertTrue(!file_exists($missingStore), 'listRevisions never creates a missing store file');
    assertTrue(OqlosPageDsl::listRevisions($storeFile) === $revRows, 'listRevisions is deterministic across repeated calls');
    assertTrue(
        array_column(OqlosPageDsl::history($storeFile), 'revision') === array_column($revRows, 'revision'),
        'listRevisions revision ordering matches history()'
    );

    // 3d. OqlosAuth::isAllowedEmail: pure case-insensitive matching over allowed_emails + admin_emails
    $emailCfg = [
        'allowed_emails' => ['info@prototypowanie.pl', 'Tom@Sapletta.com'],
        'admin_emails' => ['ADMIN@oqlos.com'],
    ];
    assertTrue(OqlosAuth::isAllowedEmail('info@prototypowanie.pl', $emailCfg), 'isAllowedEmail matches an exact allowed_emails entry');
    assertTrue(OqlosAuth::isAllowedEmail('INFO@PROTOTYPOWANIE.PL', $emailCfg), 'isAllowedEmail matches the input case-insensitively');
    assertTrue(OqlosAuth::isAllowedEmail('  tom@sapletta.com  ', $emailCfg), 'isAllowedEmail trims whitespace around the input');
    assertTrue(OqlosAuth::isAllowedEmail('TOM@SAPLETTA.COM', $emailCfg), 'isAllowedEmail matches mixed-case allowlist entries');
    assertTrue(OqlosAuth::isAllowedEmail('admin@oqlos.com', $emailCfg), 'isAllowedEmail also matches admin_emails entries');
    assertTrue(!OqlosAuth::isAllowedEmail('evil@example.com', $emailCfg), 'isAllowedEmail rejects addresses outside both allowlists');
    assertTrue(!OqlosAuth::isAllowedEmail('info@prototypowanie.pl.attacker.example', $emailCfg), 'isAllowedEmail requires a full address match');
    assertTrue(!OqlosAuth::isAllowedEmail('', $emailCfg), 'isAllowedEmail rejects an empty email');
    assertTrue(!OqlosAuth::isAllowedEmail('   ', $emailCfg), 'isAllowedEmail rejects a whitespace-only email');
    assertTrue(OqlosAuth::isAllowedEmail('info@prototypowanie.pl', ['allowed_emails' => ['INFO@PROTOTYPOWANIE.PL']]), 'isAllowedEmail lowercases stored allowlist entries');
    assertTrue(OqlosAuth::isAllowedEmail('x@oqlos.com', ['admin_emails' => ['x@oqlos.com']]), 'isAllowedEmail works with only admin_emails configured');
    assertTrue(OqlosAuth::isAllowedEmail('info@prototypowanie.pl', ['allowed_emails' => [null, 42, 'info@prototypowanie.pl']]), 'isAllowedEmail ignores non-string allowlist entries');
    assertTrue(!OqlosAuth::isAllowedEmail('info@prototypowanie.pl', []), 'isAllowedEmail returns false for an empty cfg');
    assertTrue(!OqlosAuth::isAllowedEmail('info@prototypowanie.pl', ['allowed_emails' => []]), 'isAllowedEmail returns false for an empty allowlist');
    $emailCfgBefore = $emailCfg;
    OqlosAuth::isAllowedEmail('INFO@PROTOTYPOWANIE.PL', $emailCfg);
    assertTrue($emailCfg === $emailCfgBefore, 'isAllowedEmail never mutates the passed cfg');
    assertTrue(
        OqlosAuth::isAllowedEmail('info@prototypowanie.pl', $emailCfg) === OqlosAuth::isAllowedEmail('info@prototypowanie.pl', $emailCfg),
        'isAllowedEmail is deterministic across repeated calls'
    );

    // 4. HTML renderer, B2B offer cards, SEO tags & XSS escaping
    $xssDraft = $validated;
    $xssDraft['hero']['title'] = '<script>alert(1)</script>OqlOS';
    $html = OqlosRenderer::render($xssDraft);
    assertTrue(!str_contains($html, '<script>alert(1)</script>'), 'XSS payload escaped');
    assertTrue(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escaped script tag present');
    assertTrue(str_contains($html, 'oqlos/oqlos') && str_contains($html, 'oqlos/dsllm') && str_contains($html, 'oqlos/oql-scenario'), 'ecosystem projects rendered');
    assertTrue(str_contains($html, 'https://user.oqlos.com/?plan=oqlos-hardware-rig'), 'user.oqlos.com order CTA rendered');
    assertTrue(str_contains($html, '7 900 PLN') && str_contains($html, '12 900 PLN'), 'B2B package prices rendered');
    assertTrue(str_contains($html, '/legal/privacy.html') && str_contains($html, '/legal/terms.html'), 'legal links rendered');
    assertTrue(str_contains($html, '<link rel="canonical" href="https://oqlos.com/">'), 'canonical link rendered');
    assertTrue(str_contains($html, 'property="og:title"'), 'OpenGraph title rendered');
    assertTrue(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $ldMatch) === 1, 'JSON-LD script block rendered');
    $ldData = json_decode($ldMatch[1], true);
    assertTrue(
        is_array($ldData)
        && ($ldData['@context'] ?? '') === 'https://schema.org'
        && (($ldData['@graph'][0]['@type'] ?? '') === 'Organization')
        && (($ldData['@graph'][1]['@type'] ?? '') === 'OfferCatalog')
        && count($ldData['@graph'][1]['itemListElement'] ?? []) === 4,
        'JSON-LD parses as valid schema.org Organization + OfferCatalog'
    );

    // 4b. Plain-text summary renderer: brand domain, tagline, enabled packages with PLN prices, no HTML tags
    $txtSummary = OqlosRenderer::renderTextSummary($validated);
    assertTrue(is_string($txtSummary) && $txtSummary !== '', 'renderTextSummary returns non-empty plain text');
    assertTrue(preg_match('//u', $txtSummary) === 1, 'renderTextSummary returns valid UTF-8 text');
    assertTrue(str_contains($txtSummary, $validated['brand']['domain']), 'text summary includes brand domain');
    assertTrue(str_contains($txtSummary, $validated['brand']['tagline']), 'text summary includes brand tagline');
    $txtEnabled = 0;
    foreach ($validated['packages'] as $pkg) {
        if (empty($pkg['enabled'])) {
            continue;
        }
        $txtEnabled++;
        assertTrue(
            str_contains($txtSummary, $pkg['name']) && str_contains($txtSummary, $pkg['price']),
            'text summary lists enabled package ' . $pkg['id'] . ' with its price'
        );
    }
    assertTrue(
        $txtEnabled === 4 && substr_count($txtSummary, "\n- ") === $txtEnabled,
        'text summary lists exactly the four enabled packages'
    );
    assertTrue(str_contains($txtSummary, '7 900 PLN') && str_contains($txtSummary, '12 900 PLN'), 'text summary includes PLN prices');
    assertTrue(!str_contains($txtSummary, '<') && !str_contains($txtSummary, '>'), 'text summary contains no HTML tags');

    $txtDraft = $validated;
    $txtDraft['packages'][0]['enabled'] = false;
    $txtDraft['brand']['tagline'] = '<b>Deterministyczny</b> DSL dla systemów OqlOS';
    $txtSummary2 = OqlosRenderer::renderTextSummary($txtDraft);
    assertTrue(!str_contains($txtSummary2, $validated['packages'][0]['name']), 'text summary omits disabled packages');
    assertTrue(substr_count($txtSummary2, "\n- ") === 3, 'text summary lists only remaining enabled packages');
    assertTrue(
        str_contains($txtSummary2, 'Deterministyczny DSL dla systemów OqlOS') && !str_contains($txtSummary2, '<b>'),
        'text summary strips HTML tags from profile fields'
    );
    assertTrue(!str_contains($txtSummary2, '<') && !str_contains($txtSummary2, '>'), 'text summary stays plain text for HTML-tagged input');

    // 4c. op=summary endpoint: plain-text summary via renderTextSummary with public caching
    $summaryResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/index.php',
        ['op' => 'summary'],
        ['OQLOS_STORE_FILE' => $storeFile],
        $sessDir
    );
    assertTrue($summaryResp['status'] === 200, 'op=summary returns HTTP 200');
    assertTrue(
        $summaryResp['body'] === OqlosRenderer::renderTextSummary(OqlosPageDsl::current($storeFile)),
        'op=summary body equals renderTextSummary of the current stored profile'
    );
    assertTrue(
        str_contains($summaryResp['body'], 'oqlos.com') && str_contains($summaryResp['body'], '3 900 PLN'),
        'op=summary body includes brand domain and enabled package prices'
    );
    assertTrue(
        !str_contains($summaryResp['body'], '<') && !str_contains($summaryResp['body'], '>'),
        'op=summary emits plain text without HTML tags'
    );

    // 5. OpenAPI schema & OqlosAuth config defaults
    $openapi = OqlosPageDsl::openapi($validated);
    assertTrue($openapi['openapi'] === '3.1.0', 'OpenAPI version 3.1.0');
    assertTrue(isset($openapi['paths']['/?op=healthz'], $openapi['paths']['/llms.txt'], $openapi['paths']['/.well-known/security.txt']), 'healthz, /llms.txt, and /.well-known/security.txt paths in OpenAPI');
    $svcUrls = $openapi['x-oqlos-services'] ?? [];
    assertTrue(
        ($svcUrls['user_healthz'] ?? '') === 'https://user.oqlos.com/api.php?op=healthz'
        && ($svcUrls['pay_healthz'] ?? '') === 'https://pay.oqlos.com/api.php?op=healthz'
        && ($svcUrls['company_router_providers'] ?? '') === 'https://api.prototypowanie.pl/api.php?op=company/providers'
        && ($svcUrls['security_txt'] ?? '') === 'https://oqlos.com/.well-known/security.txt'
        && ($svcUrls['language_registry'] ?? '') === 'https://oqlos.com/?op=languages'
        && ($svcUrls['config_api'] ?? '') === 'https://api.oqlos.com/'
        && ($svcUrls['config_api_healthz'] ?? '') === 'https://api.oqlos.com/healthz',
        'OpenAPI x-oqlos-services includes commercial health, router, language_registry, config_api, and security.txt links'
    );
    $openapiDoc = OqlosPageDsl::openapiDocument($validated);
    assertTrue(
        isset($openapiDoc['paths']['/?op=packages'], $openapiDoc['paths']['/?op=languages'], $openapiDoc['paths']['/?op=healthz'], $openapiDoc['paths']['/llms.txt'])
        && ($openapiDoc['paths']['/?op=languages']['get']['operationId'] ?? '') === 'getLanguages',
        'OpenAPI document includes /?op=packages and /?op=languages paths'
    );
    assertTrue(
        isset($openapiDoc['paths']['/?op=summary']['get']['operationId'])
            && $openapiDoc['paths']['/?op=summary']['get']['operationId'] === 'getSummary',
        'OpenAPI document lists /?op=summary with operationId getSummary'
    );
    assertTrue(
        isset($openapiDoc['paths']['/?op=summary']['get']['responses']['200']['content']['text/plain']),
        'OpenAPI document describes /?op=summary response as text/plain'
    );
    assertTrue(
        isset($openapiDoc['paths']['/?op=sitemap'], $openapiDoc['paths']['/?op=sitemap']['get']),
        'OpenAPI document includes /?op=sitemap path'
    );

    // GET /?op=sitemap endpoint: application/xml sitemap output with ETag/304 support
    $sitemapResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/index.php',
        ['op' => 'sitemap'],
        ['OQLOS_STORE_FILE' => $storeFile],
        $sessDir
    );
    assertTrue($sitemapResp['status'] === 200, 'sitemap endpoint returns 200');
    assertTrue(
        str_contains($sitemapResp['body'], '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'),
        'sitemap endpoint returns sitemap XML body'
    );
    assertTrue(
        $sitemapResp['body'] === OqlosPageDsl::exportSitemapXml(OqlosPageDsl::current($storeFile)),
        'sitemap endpoint body matches exportSitemapXml for the active profile'
    );
    $sitemapEtag = '"' . substr(hash('sha256', $sitemapResp['body']), 0, 24) . '"';
    $sitemap304Resp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/index.php',
        ['op' => 'sitemap'],
        ['OQLOS_STORE_FILE' => $storeFile],
        $sessDir,
        ['HTTP_IF_NONE_MATCH' => $sitemapEtag]
    );
    assertTrue(
        $sitemap304Resp['status'] === 304 && $sitemap304Resp['body'] === '',
        'sitemap endpoint returns 304 and empty body on matching If-None-Match ETag'
    );

    // 5a. exportSitemapXml: deterministic sitemap for homepage + legal documents
    $sitemapXml = OqlosPageDsl::exportSitemapXml($validated);
    assertTrue(
        OqlosPageDsl::exportSitemapXml($validated) === $sitemapXml,
        'exportSitemapXml output is deterministic across calls'
    );
    assertTrue(str_starts_with($sitemapXml, '<?xml version="1.0" encoding="UTF-8"?>'), 'sitemap starts with XML declaration');
    assertTrue(
        str_contains($sitemapXml, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'),
        'sitemap declares sitemaps.org 0.9 urlset namespace'
    );
    assertTrue(substr_count($sitemapXml, '<url>') === 5, 'sitemap contains exactly five <url> entries');
    $expectedSitemap = implode("\n", [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        '  <url>',
        '    <loc>https://oqlos.com/</loc>',
        '  </url>',
        '  <url>',
        '    <loc>https://oqlos.com/legal/dpa.html</loc>',
        '  </url>',
        '  <url>',
        '    <loc>https://oqlos.com/legal/privacy.html</loc>',
        '  </url>',
        '  <url>',
        '    <loc>https://oqlos.com/legal/sla.html</loc>',
        '  </url>',
        '  <url>',
        '    <loc>https://oqlos.com/legal/terms.html</loc>',
        '  </url>',
        '</urlset>',
    ]) . "\n";
    assertTrue($sitemapXml === $expectedSitemap, 'sitemap matches the byte-exact expected document for the default profile');
    $stagingProfile = $validated;
    $stagingProfile['brand']['domain'] = 'staging.oqlos.com';
    assertTrue(
        str_contains(OqlosPageDsl::exportSitemapXml($stagingProfile), '<loc>https://staging.oqlos.com/legal/terms.html</loc>'),
        'sitemap URLs follow the profile brand domain'
    );

    // 5b. op=packages endpoint returns only enabled B2B packages
    $pkStore = $tmpDir . '/packages-store.json';
    $pkDraft = $validated;
    $pkDraft['packages'][0]['enabled'] = false;
    $pkSaved = OqlosPageDsl::saveVersion($pkStore, $pkDraft, 'tester', 'Disable oqlos-lab-start package', 1);
    assertTrue($pkSaved['revision'] === 2, 'profile with disabled package saved as revision 2');
    $pkResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'packages'], ['OQLOS_STORE_FILE' => $pkStore], $sessDir);
    $pkCli = json_decode((string)$pkResp['body'], true);
    assertTrue(
        $pkResp['status'] === 200
        && is_array($pkCli)
        && ($pkCli['schema'] ?? '') === 'dsllm.oqlos-page/2'
        && is_array($pkCli['packages'] ?? null)
        && count($pkCli['packages']) === 3
        && !in_array('oqlos-lab-start', array_column($pkCli['packages'], 'id'), true),
        'op=packages returns only enabled B2B packages (disabled package excluded)'
    );

    // 5b-2. op=catalog endpoint returns OqlosPageDsl::exportCatalogJson() with ETag/304 and OpenAPI entry
    $catResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'catalog'], ['OQLOS_STORE_FILE' => $pkStore], $sessDir);
    $catCli = json_decode((string)$catResp['body'], true);
    assertTrue(
        $catResp['status'] === 200
        && is_array($catCli)
        && ($catCli['schema'] ?? '') === OqlosPageDsl::CATALOG_SCHEMA
        && ($catCli['revision'] ?? null) === 2
        && ($catCli['profile_schema'] ?? '') === OqlosPageDsl::SCHEMA
        && ($catCli['domain'] ?? '') === 'oqlos.com'
        && ($catCli['currency'] ?? '') === 'PLN'
        && is_array($catCli['packages'] ?? null)
        && count($catCli['packages']) === 3
        && !in_array('oqlos-lab-start', array_column($catCli['packages'], 'id'), true),
        'op=catalog returns structured oqlos.catalog/v1 payload with enabled packages only'
    );
    $catEtagCli = '"' . substr(hash('sha256', (string)$catResp['body']), 0, 24) . '"';
    $cat304Cli = $invokeLocalPhp(
        dirname(__DIR__) . '/app/public/index.php',
        ['op' => 'catalog'],
        ['OQLOS_STORE_FILE' => $pkStore],
        $sessDir,
        ['HTTP_IF_NONE_MATCH' => $catEtagCli]
    );
    assertTrue($cat304Cli['status'] === 304 && $cat304Cli['body'] === '', 'op=catalog returns 304 Not Modified on matching If-None-Match');
    assertTrue(isset($openapiDoc['paths']['/?op=catalog']['get']['responses']['304']), 'OpenAPI document includes /?op=catalog with 200/304 responses');

    // 5c. op=healthz includes revision, packages_count and uptime_check fields
    $hzStore = $tmpDir . '/healthz-store.json';
    OqlosPageDsl::saveVersion($hzStore, $validated, 'tester', 'Healthz revision baseline', 1);
    $hzResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'healthz'], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
    $hzCli = json_decode((string)$hzResp['body'], true);
    assertTrue(
        $hzResp['status'] === 200
        && is_array($hzCli)
        && ($hzCli['ok'] ?? false) === true
        && ($hzCli['service'] ?? '') === 'oqlos-com'
        && ($hzCli['schema'] ?? '') === 'dsllm.oqlos-page/2'
        && ($hzCli['revision'] ?? null) === 2
        && ($hzCli['packages_count'] ?? null) === 4
        && ($hzCli['uptime_check'] ?? false) === true,
        'op=healthz returns revision 2, packages_count 4 and uptime_check true'
    );
    $hzPkResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'healthz'], ['OQLOS_STORE_FILE' => $pkStore], $sessDir);
    $hzPkCli = json_decode((string)$hzPkResp['body'], true);
    assertTrue(
        $hzPkResp['status'] === 200 && is_array($hzPkCli) && ($hzPkCli['packages_count'] ?? null) === 3,
        'op=healthz packages_count uses countEnabledPackages() to exclude disabled packages'
    );
    foreach (['0', 'abc'] as $badRevParam) {
        $badRevResp = $invokeLocalPhp(
            dirname(__DIR__) . '/app/public/index.php',
            ['op' => 'config', 'revision' => $badRevParam],
            ['OQLOS_STORE_FILE' => $hzStore],
            $sessDir
        );
        $badRevJson = json_decode((string)$badRevResp['body'], true);
        assertTrue(
            $badRevResp['status'] === 200 && is_array($badRevJson) && ($badRevJson['revision'] ?? null) === 2,
            "op=config ignores invalid revision '{$badRevParam}' via validateRevisionParam()"
        );
    }
    // 5c-2. op=legal serves allowlisted legal docs, JSON metadata, and 404 for unknown docs
    $lgHtmlResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'legal', 'doc' => 'privacy'], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
    assertTrue(
        $lgHtmlResp['status'] === 200 && strlen($lgHtmlResp['body']) > 0,
        'op=legal&doc=privacy returns 200 with non-empty HTML body'
    );
    $lgJsonResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'legal', 'doc' => 'privacy', 'format' => 'json'], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
    $lgJson = json_decode((string)$lgJsonResp['body'], true);
    assertTrue(
        $lgJsonResp['status'] === 200
            && is_array($lgJson)
            && ($lgJson['doc'] ?? '') === 'privacy'
            && ($lgJson['path'] ?? '') === '/legal/privacy.html'
            && ($lgJson['bytes'] ?? -1) === strlen($lgHtmlResp['body'])
            && ($lgJson['bytes'] ?? 0) > 0
            && preg_match('/^[0-9a-f]{64}$/', (string)($lgJson['sha256'] ?? '')) === 1,
        'op=legal&format=json returns doc metadata with byte size matching the HTML body'
    );
    foreach (['terms', 'sla', 'dpa'] as $lgDoc) {
        $lgDocResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'legal', 'doc' => $lgDoc], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
        assertTrue(
            $lgDocResp['status'] === 200 && strlen($lgDocResp['body']) > 0,
            "op=legal&doc={$lgDoc} returns 200 with non-empty body"
        );
    }
    $lg404Resp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'legal', 'doc' => '../secret'], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
    assertTrue($lg404Resp['status'] === 404, 'op=legal rejects non-allowlisted doc names with 404');
    $lgNoDocResp = $invokeLocalPhp(dirname(__DIR__) . '/app/public/index.php', ['op' => 'legal'], ['OQLOS_STORE_FILE' => $hzStore], $sessDir);
    assertTrue($lgNoDocResp['status'] === 404, 'op=legal without doc param returns 404');
    assertTrue(
        isset($openapiDoc['paths']['/?op=legal'])
            && in_array('privacy', $openapiDoc['paths']['/?op=legal']['get']['parameters'][0]['schema']['enum'] ?? [], true)
            && in_array('dpa', $openapiDoc['paths']['/?op=legal']['get']['parameters'][0]['schema']['enum'] ?? [], true),
        'OpenAPI document lists /?op=legal with allowlisted doc names'
    );


    // 5c-b. Admin Studio api.php op=healthz parity: revision + uptime_check
    $hzAdminStore = $tmpDir . '/healthz-admin-store.json';
    OqlosPageDsl::saveVersion($hzAdminStore, $validated, 'tester', 'Admin healthz revision baseline', 1);
    $hzAdminResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/admin/api.php',
        ['op' => 'healthz'],
        ['OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib', 'OQLOS_STORE_FILE' => $hzAdminStore],
        $sessDir
    );
    $hzAdminCli = json_decode((string)$hzAdminResp['body'], true);
    assertTrue(
        $hzAdminResp['status'] === 200
            && is_array($hzAdminCli)
            && ($hzAdminCli['ok'] ?? false) === true
            && ($hzAdminCli['service'] ?? '') === 'oqlos-admin'
            && ($hzAdminCli['schema'] ?? '') === 'dsllm.oqlos-page/2'
            && ($hzAdminCli['revision'] ?? null) === 2
            && ($hzAdminCli['uptime_check'] ?? false) === true,
        'admin op=healthz returns revision 2 and uptime_check true (public parity)'
    );

    // 5d. Admin Studio OpenAPI is public and documents auth-gated operations (401 gates intact)
    $oaResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/admin/api.php',
        ['op' => 'openapi'],
        ['OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib', 'OQLOS_STORE_FILE' => $pkStore],
        $sessDir
    );
    $oaCli = json_decode((string)$oaResp['body'], true);
    assertTrue(
        $oaResp['status'] === 200
        && is_array($oaCli)
        && ($oaCli['openapi'] ?? '') === '3.1.0'
        && isset($oaCli['paths']['/api.php?op=healthz'], $oaCli['paths']['/api.php?op=session'], $oaCli['paths']['/api.php?op=config'], $oaCli['paths']['/api.php?op=apply'], $oaCli['paths']['/api.php?op=revisions'])
        && ($oaCli['components']['securitySchemes']['personAuthSession']['name'] ?? '') === 'oqlos_admin_sid'
        && ($oaCli['paths']['/api.php?op=healthz']['get']['security'] ?? null) === []
        && !empty($oaCli['paths']['/api.php?op=config']['get']['security'])
        && !empty($oaCli['paths']['/api.php?op=revisions']['get']['security'])
        && isset($oaCli['paths']['/api.php?op=config']['get']['responses']['401'])
        && isset($oaCli['paths']['/api.php?op=revisions']['get']['responses']['401'])
        && isset($oaCli['paths']['/api.php?op=apply']['post']['responses']['401']),
        'admin op=openapi is public and returns OpenAPI 3.1.0 documenting healthz/session/config/apply/revisions with oqlos_admin_sid and 401 auth gates'
    );

    // 5e. Admin Studio op=revisions requires session (401) and returns listRevisions() for authenticated admin
    $revUnauthResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/admin/api.php',
        ['op' => 'revisions'],
        ['OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib', 'OQLOS_STORE_FILE' => $pkStore],
        $sessDir
    );
    assertTrue($revUnauthResp['status'] === 401, 'admin op=revisions without session returns 401');
    $adminSid = 'admsid' . bin2hex(random_bytes(8));
    $seedSessCmd = sprintf(
        'php -d session.save_path=%s -r %s',
        escapeshellarg($sessDir),
        escapeshellarg('session_name("oqlos_admin_sid"); session_id(' . var_export($adminSid, true) . '); session_start(); $_SESSION["admin"] = ["sub" => "pa_admin_1", "email" => "tom@sapletta.com", "exp" => time() + 600]; session_write_close();')
    );
    shell_exec($seedSessCmd);
    $revAuthResp = $invokeLocalPhp(
        dirname(__DIR__) . '/app/admin/api.php',
        ['op' => 'revisions'],
        ['OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib', 'OQLOS_STORE_FILE' => $pkStore],
        $sessDir,
        ['HTTP_COOKIE' => 'oqlos_admin_sid=' . $adminSid]
    );
    $revAuthJson = json_decode((string)$revAuthResp['body'], true);
    assertTrue(
        $revAuthResp['status'] === 200
        && is_array($revAuthJson)
        && is_array($revAuthJson['items'] ?? null)
        && count($revAuthJson['items']) >= 2
        && ($revAuthJson['items'][0]['revision'] ?? 0) === 2,
        'authenticated admin op=revisions returns stored revision summaries ordered newest first'
    );
    $authCfg = OqlosAuth::config();
    assertTrue($authCfg['client_id'] === 'admin-oqlos-com', 'admin-oqlos-com client_id configured');

    // 6. Legal pages and SEO / discovery files exist
    foreach (['privacy', 'terms', 'sla', 'dpa'] as $doc) {
        $path = dirname(__DIR__) . "/site/legal/{$doc}.html";
        assertTrue(is_file($path) && filesize($path) > 100, "legal page {$doc}.html present");
    }
    assertTrue(is_file(dirname(__DIR__) . '/app/public/robots.txt'), 'robots.txt present');
    assertTrue(is_file(dirname(__DIR__) . '/app/public/sitemap.xml'), 'sitemap.xml present');
    assertTrue(is_file(dirname(__DIR__) . '/app/public/llms.txt'), 'llms.txt present');
    assertTrue(is_file(dirname(__DIR__) . '/app/public/.well-known/security.txt'), '.well-known/security.txt present');

    // 6b. robots.txt references sitemap.xml; llms.txt references all four oqlos subdomains
    $robotsTxt = (string)file_get_contents(dirname(__DIR__) . '/app/public/robots.txt');
    assertTrue(
        preg_match('/^sitemap:/mi', $robotsTxt) === 1 && str_contains($robotsTxt, 'sitemap.xml'),
        'robots.txt references sitemap.xml'
    );
    $llmsTxt = (string)file_get_contents(dirname(__DIR__) . '/app/public/llms.txt');
    foreach (['oqlos.com', 'admin.oqlos.com', 'user.oqlos.com', 'pay.oqlos.com'] as $oqlosHost) {
        assertTrue(str_contains($llmsTxt, $oqlosHost), "llms.txt references {$oqlosHost}");
    }

    // 7. HTTP smoke check against PHP built-in server (or seccomp CLI fallback when loopback sockets are blocked)
    $publicDir = dirname(__DIR__) . '/app/public';
    $adminDir = dirname(__DIR__) . '/app/admin';
    $probeErr = 0;
    $probeErrStr = '';
    $probeSock = @stream_socket_server('tcp://127.0.0.1:0', $probeErr, $probeErrStr);
    $canBindLoopback = is_resource($probeSock);
    if ($canBindLoopback) {
        fclose($probeSock);
    }

    if ($canBindLoopback) {
        $reserveFreePort = static function (): int {
            $errNo = 0;
            $errStr = '';
            $sock = @stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
            assertTrue(is_resource($sock), "allocated ephemeral loopback port ({$errStr})");
            $name = @stream_socket_get_name($sock, false);
            fclose($sock);
            $colon = is_string($name) ? strrpos($name, ':') : false;
            $allocated = $colon !== false ? (int)substr($name, $colon + 1) : 0;
            assertTrue($allocated > 0, 'parsed allocated ephemeral loopback port');
            return $allocated;
        };
        $port = $reserveFreePort();
        $adminPort = $reserveFreePort();
        while ($adminPort === $port) {
            $adminPort = $reserveFreePort();
        }
        $spawnedPids = [];
        register_shutdown_function(static function () use (&$spawnedPids): void {
            foreach ($spawnedPids as $spid) {
                if ($spid > 0) {
                    @shell_exec("kill {$spid} 2>/dev/null || true");
                }
            }
        });
        $router = $publicDir . '/index.php';
        $pid = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($publicDir), escapeshellarg($router))));
        if ($pid > 0) {
            $spawnedPids[] = $pid;
        }
        $adminPid = (int)trim((string)shell_exec(sprintf('OQLOS_LIB_DIR=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', escapeshellarg(dirname(__DIR__) . '/app/lib'), $adminPort, escapeshellarg($adminDir))));
        if ($adminPid > 0) {
            $spawnedPids[] = $adminPid;
        }
        assertTrue($pid > 0 && $adminPid > 0, 'built-in PHP servers started');

        try {
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                usleep(100000);
                $health = @file_get_contents("http://127.0.0.1:{$port}/?op=healthz");
                $adminHealth = @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=healthz");
                if (is_string($health) && str_contains($health, '"ok":true')
                    && is_string($adminHealth) && str_contains($adminHealth, '"oqlos-admin"')) {
                    $ready = true;
                    break;
                }
            }
            assertTrue($ready, 'public and admin healthz endpoints responded ok:true');

            $home = @file_get_contents("http://127.0.0.1:{$port}/");
            assertTrue(is_string($home) && str_contains($home, '<!-- oqlos-dsl schema=dsllm.oqlos-page/2'), 'home HTML renders oqlos-dsl v2 marker');
            $pubHdrs = strtolower(implode("\n", $http_response_header ?? []));
            assertTrue(str_contains($pubHdrs, 'content-security-policy:'), 'public home emits CSP header');
            assertTrue(str_contains($pubHdrs, 'x-frame-options: deny'), 'public home emits X-Frame-Options: DENY');
            assertTrue(str_contains($pubHdrs, 'link: </?op=openapi>; rel="service-desc"'), 'public home emits Link rel=service-desc for OpenAPI');
            assertTrue(str_contains($pubHdrs, 'link: </llms.txt>; rel="alternate"; type="text/plain"'), 'public home emits Link rel=alternate for llms.txt');

            $adminHome = @file_get_contents("http://127.0.0.1:{$adminPort}/", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            $adminHdrs = strtolower(implode("\n", $http_response_header ?? []));
            assertTrue(is_string($adminHome) && str_contains($adminHome, 'OqlOS Admin'), 'admin home renders');
            assertTrue(str_contains($adminHdrs, 'content-security-policy:'), 'admin home emits CSP header');
            assertTrue(str_contains($adminHdrs, 'x-frame-options: deny'), 'admin home emits X-Frame-Options: DENY');
            assertTrue(str_contains($adminHdrs, 'x-robots-tag: noindex, nofollow'), 'admin home emits X-Robots-Tag: noindex, nofollow');

            // Admin OpenAPI is public; auth-gated endpoints still enforce 401 without a session.
            $adminOaRaw = @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=openapi", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            $adminOaStatusLine = (string)($http_response_header[0] ?? '');
            $adminOa = is_string($adminOaRaw) ? json_decode($adminOaRaw, true) : null;
            assertTrue(
                str_contains($adminOaStatusLine, '200')
                && is_array($adminOa)
                && ($adminOa['openapi'] ?? '') === '3.1.0'
                && isset($adminOa['paths']['/api.php?op=healthz'], $adminOa['paths']['/api.php?op=session'], $adminOa['paths']['/api.php?op=config'], $adminOa['paths']['/api.php?op=apply'], $adminOa['paths']['/api.php?op=revisions'])
                && ($adminOa['components']['securitySchemes']['personAuthSession']['name'] ?? '') === 'oqlos_admin_sid',
                'admin op=openapi reachable over HTTP without a session (public discovery endpoint)'
            );
            $adminCfgResp = @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=config", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            assertTrue(
                str_contains((string)($http_response_header[0] ?? ''), '401'),
                'admin op=config without session still returns 401 (auth gate not weakened by openapi)'
            );
            @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=revisions", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            assertTrue(
                str_contains((string)($http_response_header[0] ?? ''), '401'),
                'admin op=revisions without session returns 401 over HTTP'
            );

            $cfgRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=config");
            $cfgHdrs = $http_response_header ?? [];
            $cfgEtag = '';
            foreach ($cfgHdrs as $hdrLine) {
                if (stripos($hdrLine, 'ETag:') === 0) {
                    $cfgEtag = trim(substr($hdrLine, 5));
                    break;
                }
            }
            assertTrue($cfgEtag !== '', 'op=config emits ETag header');
            $cfg = is_string($cfgRaw) ? json_decode($cfgRaw, true) : null;
            assertTrue(is_array($cfg) && ($cfg['schema'] ?? '') === 'dsllm.oqlos-page/2', 'op=config returns valid DSL JSON v2');

            $ctx304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$cfgEtag}\r\n"]]);
            $body304 = @file_get_contents("http://127.0.0.1:{$port}/?op=config", false, $ctx304);
            assertTrue(str_contains($http_response_header[0] ?? '', '304') && $body304 === '', 'op=config returns 304 when If-None-Match matches ETag');

            $oaRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=openapi");
            $oa = is_string($oaRaw) ? json_decode($oaRaw, true) : null;
            assertTrue(
                is_array($oa) && ($oa['openapi'] ?? '') === '3.1.0'
                && isset($oa['paths']['/llms.txt'], $oa['paths']['/.well-known/security.txt'])
                && ($oa['x-oqlos-services']['pay_healthz'] ?? '') === 'https://pay.oqlos.com/api.php?op=healthz',
                'op=openapi returns valid OpenAPI 3.1.0 with x-oqlos-services'
            );
            assertTrue(isset($oa['paths']['/?op=packages']), 'op=openapi includes /?op=packages path over HTTP');
            assertTrue(isset($oa['paths']['/?op=catalog']), 'op=openapi includes /?op=catalog path over HTTP');

            $catHttpRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=catalog");
            $catHttpHdrs = $http_response_header ?? [];
            $catEtagHttp = '';
            $catCcHttp = '';
            foreach ($catHttpHdrs as $hdrLine) {
                if (stripos($hdrLine, 'ETag:') === 0) {
                    $catEtagHttp = trim(substr($hdrLine, 5));
                } elseif (stripos($hdrLine, 'Cache-Control:') === 0) {
                    $catCcHttp = strtolower($hdrLine);
                }
            }
            $catHttp = is_string($catHttpRaw) ? json_decode($catHttpRaw, true) : null;
            assertTrue(
                is_array($catHttp)
                && ($catHttp['schema'] ?? '') === OqlosPageDsl::CATALOG_SCHEMA
                && ($catHttp['domain'] ?? '') === 'oqlos.com'
                && ($catHttp['currency'] ?? '') === 'PLN'
                && $catEtagHttp !== ''
                && str_contains($catCcHttp, 'public') && str_contains($catCcHttp, 'max-age=60'),
                'op=catalog returns oqlos.catalog/v1 JSON with ETag and Cache-Control over HTTP'
            );
            $catCtx304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$catEtagHttp}\r\n"]]);
            $catBody304 = @file_get_contents("http://127.0.0.1:{$port}/?op=catalog", false, $catCtx304);
            assertTrue(str_contains($http_response_header[0] ?? '', '304') && $catBody304 === '', 'op=catalog returns 304 when If-None-Match matches ETag');

            $pkHttpRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=packages");
            $pkHttp = is_string($pkHttpRaw) ? json_decode($pkHttpRaw, true) : null;
            assertTrue(
                is_array($pkHttp) && ($pkHttp['schema'] ?? '') === 'dsllm.oqlos-page/2'
                && array_column(is_array($pkHttp['packages'] ?? null) ? $pkHttp['packages'] : [], 'id')
                    === ['oqlos-lab-start', 'oqlos-hardware-rig', 'oqlos-dsllm-studio', 'oqlos-enterprise-gxp'],
                'op=packages returns all enabled default B2B packages over HTTP'
            );

            $privacy = @file_get_contents("http://127.0.0.1:{$port}/legal/privacy.html");
            assertTrue(is_string($privacy) && str_contains($privacy, 'Polityka prywatności'), 'legal/privacy.html served cleanly');

            $robots = @file_get_contents("http://127.0.0.1:{$port}/robots.txt");
            assertTrue(is_string($robots) && str_contains($robots, 'Sitemap: https://oqlos.com/sitemap.xml'), 'robots.txt served cleanly');

            $sitemap = @file_get_contents("http://127.0.0.1:{$port}/sitemap.xml");
            assertTrue(is_string($sitemap) && str_contains($sitemap, '<loc>https://oqlos.com/</loc>'), 'sitemap.xml served cleanly');

            $llms = @file_get_contents("http://127.0.0.1:{$port}/llms.txt");
            assertTrue(
                is_string($llms)
                && str_contains($llms, 'https://oqlos.com/')
                && str_contains($llms, 'https://user.oqlos.com/')
                && str_contains($llms, 'https://api.oqlos.com/healthz')
                && str_contains($llms, 'https://oqlos.com/?op=languages'),
                'llms.txt served with oqlos.com, user.oqlos.com, api.oqlos.com, and language registry links'
            );

            $secTxt = @file_get_contents("http://127.0.0.1:{$port}/.well-known/security.txt");
            assertTrue(is_string($secTxt) && str_contains($secTxt, 'security@oqlos.com'), 'security.txt served over HTTP');

            $sessRaw = @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=session");
            $sess = is_string($sessRaw) ? json_decode($sessRaw, true) : null;
            assertTrue(is_array($sess) && $sess['authenticated'] === false && !empty($sess['csrf']), 'admin session reports unauthenticated + csrf');

            $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
            $unauth = @file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=config", false, $ctx);
            $statusLine = $http_response_header[0] ?? '';
            assertTrue(str_contains($statusLine, '401'), 'unauthenticated admin config returns 401');
        } finally {
            if ($pid > 0) {
                shell_exec("kill {$pid} 2>/dev/null || true");
            }
            if ($adminPid > 0) {
                shell_exec("kill {$adminPid} 2>/dev/null || true");
            }
        }
    } else {
        $libEnv = [
            'OQLOS_LIB_DIR' => dirname(__DIR__) . '/app/lib',
            'OQLOS_STORE_FILE' => $tmpDir . '/sandbox-versions.json',
        ];
        $hzRes = $invokeLocalPhp($publicDir . '/index.php', ['op' => 'healthz'], $libEnv, $sessDir);
        assertTrue($hzRes['status'] === 200 && str_contains($hzRes['body'], '"ok":true') && str_contains($hzRes['body'], '"oqlos-com"'), 'public healthz responded ok:true without loopback');

        $ahzRes = $invokeLocalPhp($adminDir . '/api.php', ['op' => 'healthz'], $libEnv, $sessDir);
        assertTrue($ahzRes['status'] === 200 && str_contains($ahzRes['body'], '"oqlos-admin"'), 'admin healthz responded ok:true without loopback');

        $homeRes = $invokeLocalPhp($publicDir . '/index.php', [], $libEnv, $sessDir);
        assertTrue($homeRes['status'] === 200 && str_contains($homeRes['body'], '<!-- oqlos-dsl schema=dsllm.oqlos-page/2'), 'home HTML renders oqlos-dsl v2 marker without loopback');

        $adminHtmlRes = $invokeLocalPhp($adminDir . '/index.php', [], $libEnv, $sessDir);
        assertTrue($adminHtmlRes['status'] === 200 && str_contains($adminHtmlRes['body'], 'OqlOS Admin'), 'admin home renders without loopback');

        $cfgRes = $invokeLocalPhp($publicDir . '/index.php', ['op' => 'config'], $libEnv, $sessDir);
        $cfg = json_decode($cfgRes['body'], true);
        assertTrue($cfgRes['status'] === 200 && is_array($cfg) && ($cfg['schema'] ?? '') === 'dsllm.oqlos-page/2', 'op=config returns valid DSL JSON v2 without loopback');
        $cfgEtagCli = '"' . substr(hash('sha256', $cfgRes['body']), 0, 24) . '"';
        $cfg304Res = $invokeLocalPhp($publicDir . '/index.php', ['op' => 'config'], $libEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => $cfgEtagCli]);
        assertTrue($cfg304Res['status'] === 304 && $cfg304Res['body'] === '', 'op=config returns 304 on matching ETag without loopback');

        $oa = json_decode($invokeLocalPhp($publicDir . '/index.php', ['op' => 'openapi'], $libEnv, $sessDir)['body'], true);
        assertTrue(
            is_array($oa) && ($oa['openapi'] ?? '') === '3.1.0'
            && isset($oa['paths']['/llms.txt'], $oa['paths']['/.well-known/security.txt'])
            && ($oa['x-oqlos-services']['pay_healthz'] ?? '') === 'https://pay.oqlos.com/api.php?op=healthz',
            'op=openapi returns valid OpenAPI 3.1.0 with x-oqlos-services without loopback'
        );

        $llmsRes = $invokeLocalPhp($publicDir . '/index.php', ['op' => 'llms'], $libEnv, $sessDir);
        assertTrue(
            $llmsRes['status'] === 200
            && str_contains($llmsRes['body'], 'https://oqlos.com/')
            && str_contains($llmsRes['body'], 'https://user.oqlos.com/')
            && str_contains($llmsRes['body'], 'https://api.oqlos.com/healthz')
            && str_contains($llmsRes['body'], 'https://oqlos.com/?op=languages'),
            'op=llms serves llms.txt with api.oqlos.com and ?op=languages without loopback'
        );

        $secRes = $invokeLocalPhp($publicDir . '/index.php', ['op' => 'security'], $libEnv, $sessDir);
        assertTrue($secRes['status'] === 200 && str_contains($secRes['body'], 'security@oqlos.com'), 'op=security serves security.txt without loopback');

        assertTrue(str_contains((string)file_get_contents(dirname(__DIR__) . '/site/legal/privacy.html'), 'Polityka prywatności'), 'legal/privacy.html content valid');
        assertTrue(str_contains((string)file_get_contents($publicDir . '/robots.txt'), 'Sitemap: https://oqlos.com/sitemap.xml'), 'robots.txt content valid');
        assertTrue(str_contains((string)file_get_contents($publicDir . '/sitemap.xml'), '<loc>https://oqlos.com/</loc>'), 'sitemap.xml content valid');

        $sess = json_decode($invokeLocalPhp($adminDir . '/api.php', ['op' => 'session'], $libEnv, $sessDir)['body'], true);
        assertTrue(is_array($sess) && $sess['authenticated'] === false && !empty($sess['csrf']), 'admin session reports unauthenticated + csrf without loopback');

        $cfgGateRes = $invokeLocalPhp($adminDir . '/api.php', ['op' => 'config'], $libEnv, $sessDir);
        assertTrue($cfgGateRes['status'] === 401, 'unauthenticated admin config returns 401 without loopback');
    }

    // 8. Central live-prices.js + OqlosPageDsl::overlayLiveOffers() check
    $renderedLive = OqlosRenderer::render($validated);
    assertTrue(
        str_contains($renderedLive, 'https://api.prototypowanie.pl/client/live-prices.js')
        && str_contains($renderedLive, 'data-channel="pay-oqlos-com"')
        && str_contains($renderedLive, 'data-offer-price="oqlos-lab-start"'),
        'rendered HTML embeds live-prices.js widget and data-offer-price markers'
    );
    if ($canBindLoopback) {
        $mockDir = $tmpDir . '/mock-offers';
        mkdir($mockDir, 0700, true);
        file_put_contents($mockDir . '/api.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'channel' => [
        'channel_id' => 'pay-oqlos-com',
        'plans' => [
            ['id' => 'oqlos-lab-start', 'net_minor' => 444400, 'quote_only' => false, 'active' => true],
        ],
    ],
]);
PHP
        );
        $mSock = @stream_socket_server('tcp://127.0.0.1:0');
        assertTrue(is_resource($mSock), 'allocated free port for oqlos mock offers server');
        $mAddr = stream_socket_get_name($mSock, false);
        fclose($mSock);
        $mockPort = (int)substr((string)$mAddr, strrpos((string)$mAddr, ':') + 1);
        $pidM = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $mockPort, escapeshellarg($mockDir))));
        try {
            $mReady = false;
            for ($i = 0; $i < 25; $i++) {
                usleep(80000);
                if (is_string(@file_get_contents("http://127.0.0.1:{$mockPort}/api.php?op=offers/channel&channel=pay-oqlos-com"))) {
                    $mReady = true;
                    break;
                }
            }
            assertTrue($mReady, 'mock central offers server started for oqlos-com');
            $offersOff = getenv('OQLOS_DISABLE_LIVE_OFFERS');
            putenv('OQLOS_DISABLE_LIVE_OFFERS');
            putenv("PROTOTYPOWANIE_OFFERS_API_URL=http://127.0.0.1:{$mockPort}");
            $overlaid = OqlosPageDsl::overlayLiveOffersCached($validated);
            assertTrue(array_column($overlaid['packages'], 'price', 'id')['oqlos-lab-start'] === '4 444 PLN', 'overlayLiveOffersCached takes the package price from the central API');
        } finally {
            putenv('PROTOTYPOWANIE_OFFERS_API_URL');
            putenv('OQLOS_DISABLE_LIVE_OFFERS' . (is_string($offersOff ?? false) ? '=' . $offersOff : ''));
            if ($pidM > 0) shell_exec("kill {$pidM} 2>/dev/null || true");
            @unlink($mockDir . '/api.php');
            @rmdir($mockDir);
        }
    }

    assertTrue(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/public/index.php'), 'OqlosPageDsl::isKnownLegalDocument($doc)'),
        'front controller ?op=legal handler delegates allowlist check to OqlosPageDsl::isKnownLegalDocument($doc)'
    );

    echo "PASS oqlos-com DSL v2, B2B offer, admin API, legal pages, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($sessDir . '/*') ?: []);
    @rmdir($sessDir);
    array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);
}
