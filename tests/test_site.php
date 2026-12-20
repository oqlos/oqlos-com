<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/OqlosPageDsl.php';
require_once dirname(__DIR__) . '/app/lib/OqlosRenderer.php';

use Oqlos\Site\OqlosPageDsl;
use Oqlos\Site\OqlosRenderer;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = sys_get_temp_dir() . '/oqlos-com-test-' . bin2hex(random_bytes(4));
if (!mkdir($tmpDir, 0700, true)) {
    fwrite(STDERR, "FAIL: cannot create temp dir\n");
    exit(1);
}

try {
    // 1. Default profile validation
    $profile = OqlosPageDsl::defaultProfile();
    $validated = OqlosPageDsl::validate($profile);
    assertTrue($validated['schema'] === 'dsllm.oqlos-page/1', 'schema matches dsllm.oqlos-page/1');
    assertTrue($validated['revision'] === 1, 'initial revision is 1');

    // 2. Deterministic NL -> DSL propose
    $proposed = OqlosPageDsl::propose("motyw jasny\nukryj hardware\ntytuł: Nowy nagłówek OqlOS", $validated);
    assertTrue($proposed['profile']['theme'] === 'light', 'theme switched to light');
    $hwSec = array_values(array_filter($proposed['profile']['sections'], static fn(array $s): bool => $s['id'] === 'hardware'));
    assertTrue(count($hwSec) === 1 && $hwSec[0]['visible'] === false, 'hardware section hidden');
    assertTrue($proposed['profile']['hero']['title'] === 'Nowy nagłówek OqlOS', 'hero title updated');

    // 3. Versioning, SHA-256 verification, conflict check, tamper detection, rollback
    $storeFile = $tmpDir . '/versions.json';
    $rev2 = OqlosPageDsl::saveVersion($storeFile, $proposed['profile'], 'tester', 'Switch to light', 1);
    assertTrue($rev2['revision'] === 2, 'saved revision is 2');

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
        $tamperCaught = ($e->getCode() === 409);
    }
    assertTrue($tamperCaught, 'tampered SHA-256 store rejected with 409');

    // 4. HTML renderer & XSS escaping
    $xssDraft = $validated;
    $xssDraft['hero']['title'] = '<script>alert(1)</script>OqlOS';
    $html = OqlosRenderer::render($xssDraft);
    assertTrue(!str_contains($html, '<script>alert(1)</script>'), 'XSS payload escaped');
    assertTrue(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escaped script tag present');
    assertTrue(str_contains($html, 'oqlos/oqlos') && str_contains($html, 'oqlos/dsllm') && str_contains($html, 'oqlos/oql-scenario'), 'ecosystem projects rendered');
    assertTrue(str_contains($html, '/legal/privacy.html') && str_contains($html, '/legal/terms.html'), 'legal links rendered');
    assertTrue(str_contains($html, '<link rel="canonical" href="https://oqlos.com/">'), 'canonical link rendered');
    assertTrue(str_contains($html, 'property="og:title"'), 'OpenGraph title rendered');

    // 5. OpenAPI schema
    $openapi = OqlosPageDsl::openapi($validated);
    assertTrue($openapi['openapi'] === '3.1.0', 'OpenAPI version 3.1.0');
    assertTrue(isset($openapi['paths']['/?op=healthz']), 'healthz path in OpenAPI');

    // 6. Legal pages and SEO files exist
    foreach (['privacy', 'terms', 'sla', 'dpa'] as $doc) {
        $path = dirname(__DIR__) . "/site/legal/{$doc}.html";
        assertTrue(is_file($path) && filesize($path) > 100, "legal page {$doc}.html present");
    }
    assertTrue(is_file(dirname(__DIR__) . '/app/public/robots.txt'), 'robots.txt present');
    assertTrue(is_file(dirname(__DIR__) . '/app/public/sitemap.xml'), 'sitemap.xml present');

    // 7. HTTP smoke check against PHP built-in server
    $port = 18991;
    $publicDir = dirname(__DIR__) . '/app/public';
    $router = $publicDir . '/index.php';
    $cmd = sprintf('php -S 127.0.0.1:%d -t %s %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($publicDir), escapeshellarg($router));
    $pid = (int)trim((string)shell_exec($cmd));
    assertTrue($pid > 0, 'built-in PHP server started');

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $health = @file_get_contents("http://127.0.0.1:{$port}/?op=healthz");
            if (is_string($health) && str_contains($health, '"ok":true')) {
                $ready = true;
                break;
            }
        }
        assertTrue($ready, 'healthz endpoint responded ok:true');

        $home = @file_get_contents("http://127.0.0.1:{$port}/");
        assertTrue(is_string($home) && str_contains($home, '<!-- oqlos-dsl schema=dsllm.oqlos-page/1'), 'home HTML renders oqlos-dsl marker');

        $cfgRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=config");
        $cfg = is_string($cfgRaw) ? json_decode($cfgRaw, true) : null;
        assertTrue(is_array($cfg) && ($cfg['schema'] ?? '') === 'dsllm.oqlos-page/1', 'op=config returns valid DSL JSON');

        $oaRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=openapi");
        $oa = is_string($oaRaw) ? json_decode($oaRaw, true) : null;
        assertTrue(is_array($oa) && ($oa['openapi'] ?? '') === '3.1.0', 'op=openapi returns valid OpenAPI 3.1.0');

        $privacy = @file_get_contents("http://127.0.0.1:{$port}/legal/privacy.html");
        assertTrue(is_string($privacy) && str_contains($privacy, 'Polityka prywatności'), 'legal/privacy.html served cleanly');

        $robots = @file_get_contents("http://127.0.0.1:{$port}/robots.txt");
        assertTrue(is_string($robots) && str_contains($robots, 'Sitemap: https://oqlos.com/sitemap.xml'), 'robots.txt served cleanly');

        $sitemap = @file_get_contents("http://127.0.0.1:{$port}/sitemap.xml");
        assertTrue(is_string($sitemap) && str_contains($sitemap, '<loc>https://oqlos.com/</loc>'), 'sitemap.xml served cleanly');
    } finally {
        if ($pid > 0) {
            shell_exec("kill {$pid} 2>/dev/null || true");
        }
    }

    echo "PASS oqlos-com DSL, renderer, legal pages, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);
}
