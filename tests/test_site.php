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

$tmpDir = sys_get_temp_dir() . '/oqlos-com-test-' . bin2hex(random_bytes(4));
if (!mkdir($tmpDir, 0700, true)) {
    fwrite(STDERR, "FAIL: cannot create temp dir\n");
    exit(1);
}

try {
    // 1. Default profile validation (v2 + B2B packages)
    $profile = OqlosPageDsl::defaultProfile();
    $validated = OqlosPageDsl::validate($profile);
    assertTrue($validated['schema'] === 'dsllm.oqlos-page/2', 'schema matches dsllm.oqlos-page/2');
    assertTrue($validated['revision'] === 1, 'initial revision is 1');
    assertTrue(count($validated['packages']) === 4, 'four B2B packages present');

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
        $tamperCaught = ($e->getCode() === 409);
    }
    assertTrue($tamperCaught, 'tampered SHA-256 store rejected with 409');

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

    // 5. OpenAPI schema & OqlosAuth config defaults
    $openapi = OqlosPageDsl::openapi($validated);
    assertTrue($openapi['openapi'] === '3.1.0', 'OpenAPI version 3.1.0');
    assertTrue(isset($openapi['paths']['/?op=healthz']), 'healthz path in OpenAPI');
    $authCfg = OqlosAuth::config();
    assertTrue($authCfg['client_id'] === 'admin-oqlos-com', 'admin-oqlos-com client_id configured');

    // 6. Legal pages and SEO files exist
    foreach (['privacy', 'terms', 'sla', 'dpa'] as $doc) {
        $path = dirname(__DIR__) . "/site/legal/{$doc}.html";
        assertTrue(is_file($path) && filesize($path) > 100, "legal page {$doc}.html present");
    }
    assertTrue(is_file(dirname(__DIR__) . '/app/public/robots.txt'), 'robots.txt present');
    assertTrue(is_file(dirname(__DIR__) . '/app/public/sitemap.xml'), 'sitemap.xml present');

    // 7. HTTP smoke check against PHP built-in server (public + admin)
    $port = 18991;
    $adminPort = 18992;
    $publicDir = dirname(__DIR__) . '/app/public';
    $adminDir = dirname(__DIR__) . '/app/admin';
    $router = $publicDir . '/index.php';
    $pid = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s %s >/dev/null 2>&1 & echo $!', $port, escapeshellarg($publicDir), escapeshellarg($router))));
    $adminPid = (int)trim((string)shell_exec(sprintf('OQLOS_LIB_DIR=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', escapeshellarg(dirname(__DIR__) . '/app/lib'), $adminPort, escapeshellarg($adminDir))));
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

        $adminHome = @file_get_contents("http://127.0.0.1:{$adminPort}/", false, stream_context_create(['http' => ['ignore_errors' => true]]));
        $adminHdrs = strtolower(implode("\n", $http_response_header ?? []));
        assertTrue(is_string($adminHome) && str_contains($adminHome, 'OqlOS Admin'), 'admin home renders');
        assertTrue(str_contains($adminHdrs, 'content-security-policy:'), 'admin home emits CSP header');
        assertTrue(str_contains($adminHdrs, 'x-frame-options: deny'), 'admin home emits X-Frame-Options: DENY');

        $cfgRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=config");
        $cfg = is_string($cfgRaw) ? json_decode($cfgRaw, true) : null;
        assertTrue(is_array($cfg) && ($cfg['schema'] ?? '') === 'dsllm.oqlos-page/2', 'op=config returns valid DSL JSON v2');

        $oaRaw = @file_get_contents("http://127.0.0.1:{$port}/?op=openapi");
        $oa = is_string($oaRaw) ? json_decode($oaRaw, true) : null;
        assertTrue(is_array($oa) && ($oa['openapi'] ?? '') === '3.1.0', 'op=openapi returns valid OpenAPI 3.1.0');

        $privacy = @file_get_contents("http://127.0.0.1:{$port}/legal/privacy.html");
        assertTrue(is_string($privacy) && str_contains($privacy, 'Polityka prywatności'), 'legal/privacy.html served cleanly');

        $robots = @file_get_contents("http://127.0.0.1:{$port}/robots.txt");
        assertTrue(is_string($robots) && str_contains($robots, 'Sitemap: https://oqlos.com/sitemap.xml'), 'robots.txt served cleanly');

        $sitemap = @file_get_contents("http://127.0.0.1:{$port}/sitemap.xml");
        assertTrue(is_string($sitemap) && str_contains($sitemap, '<loc>https://oqlos.com/</loc>'), 'sitemap.xml served cleanly');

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

    echo "PASS oqlos-com DSL v2, B2B offer, admin API, legal pages, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);
}
