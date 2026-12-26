<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-app/lib')
    ? dirname(__DIR__) . '/oqlos-dsl-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/OqlosPageDsl.php';
require_once $libDir . '/OqlosRenderer.php';
require_once $libDir . '/OqlosHttp.php';

use Oqlos\Site\OqlosHttp;
use Oqlos\Site\OqlosPageDsl;
use Oqlos\Site\OqlosRenderer;

if (!function_exists('oqlos_etag_for')) {
    /**
     * Deterministic strong ETag for a fixed response body (quoted SHA-256 prefix).
     * Pure function of the body bytes only: no time, session or mutable state involved.
     */
    function oqlos_etag_for(string $body): string
    {
        return '"' . substr(hash('sha256', $body), 0, 24) . '"';
    }
}

if (!function_exists('oqlos_etag_matches')) {
    /**
     * Pure If-None-Match evaluation: the exact ETag, its weak W/ form, any
     * comma-separated list containing it and the * wildcard all revalidate.
     */
    function oqlos_etag_matches(string $ifNoneMatch, string $etag): bool
    {
        $ifNoneMatch = trim($ifNoneMatch);
        if ($ifNoneMatch === '') {
            return false;
        }
        if ($ifNoneMatch === '*') {
            return true;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('oqlos_serve_with_etag')) {
    /**
     * Serve a fixed body with its deterministic SHA-256 ETag, honoring HTTP_IF_NONE_MATCH
     * with 304 Not Modified; the 304 path emits no body and touches no mutable state.
     */
    function oqlos_serve_with_etag(string $body, string $contentType): void
    {
        $etag = oqlos_etag_for($body);
        header('Content-Type: ' . $contentType);
        header('Cache-Control: public, max-age=60, must-revalidate');
        header('ETag: ' . $etag);
        if (oqlos_etag_matches(trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')), $etag)) {
            http_response_code(304);
            exit;
        }
        echo $body;
        exit;
    }
}

$storeFile = getenv('OQLOS_STORE_FILE') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-private')
    ? dirname(__DIR__) . '/oqlos-dsl-private/versions.json'
    : null);
$liveOffersCacheFile = getenv('OQLOS_LIVE_OFFERS_CACHE') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-private')
    ? dirname(__DIR__) . '/oqlos-dsl-private/live-offers-cache.json'
    : null);

if (PHP_SAPI === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($reqPath === '/robots.txt' || $reqPath === '/sitemap.xml' || $reqPath === '/llms.txt' || $reqPath === '/.well-known/security.txt') {
        return false;
    }
    if (preg_match('#^/legal/(privacy|terms|sla|dpa)\.html$#', $reqPath, $m)) {
        $legalFile = dirname(__DIR__, 2) . '/site/legal/' . $m[1] . '.html';
        if (is_file($legalFile)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile($legalFile);
            exit;
        }
    }
}

try {
    $op = (string)($_GET['op'] ?? '');
    if ($op === 'healthz') {
        $current = OqlosPageDsl::current($storeFile);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => true,
            'service' => 'oqlos-com',
            'schema' => OqlosPageDsl::SCHEMA,
            'revision' => $current['revision'],
            'packages_count' => OqlosPageDsl::countEnabledPackages($current),
            'uptime_check' => true,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($op === 'config') {
        $revParam = $_GET['revision'] ?? null;
        $rev = OqlosPageDsl::validateRevisionParam(is_string($revParam) ? $revParam : null);
        $json = json_encode(
            OqlosPageDsl::current($storeFile, $rev),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode config JSON.', 500);
        }
        oqlos_serve_with_etag($json, 'application/json; charset=utf-8');
    }
    if ($op === 'languages') {
        $langFile = dirname(__DIR__, 2) . '/ssot/language-registry.json';
        if (!is_file($langFile)) {
            $langFile = dirname(__DIR__) . '/oqlos-dsl-app/ssot/language-registry.json';
        }
        $raw = is_file($langFile) ? (string)file_get_contents($langFile) : '';
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('Language registry unavailable.', 503);
        }
        $json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode languages JSON.', 500);
        }
        $etag = '"' . substr(hash('sha256', $json), 0, 24) . '"';
        $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60, must-revalidate');
        header('ETag: ' . $etag);
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
            http_response_code(304);
            exit;
        }
        echo $json;
        exit;
    }
    if ($op === 'packages') {
        $profile = OqlosPageDsl::overlayLiveOffersCached(OqlosPageDsl::current($storeFile), $liveOffersCacheFile);
        $packages = OqlosPageDsl::enabledPackages($profile);
        $json = json_encode(
            ['schema' => OqlosPageDsl::SCHEMA, 'packages' => $packages],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode packages JSON.', 500);
        }
        $etag = '"' . substr(hash('sha256', $json), 0, 24) . '"';
        $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60, must-revalidate');
        header('ETag: ' . $etag);
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
            http_response_code(304);
            exit;
        }
        echo $json;
        exit;
    }
    if ($op === 'catalog') {
        $catalog = OqlosPageDsl::exportCatalogJson(OqlosPageDsl::overlayLiveOffersCached(OqlosPageDsl::current($storeFile), $liveOffersCacheFile));
        $json = json_encode(
            $catalog,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode catalog JSON.', 500);
        }
        $etag = '"' . substr(hash('sha256', $json), 0, 24) . '"';
        $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60, must-revalidate');
        header('ETag: ' . $etag);
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
            http_response_code(304);
            exit;
        }
        echo $json;
        exit;
    }
    if ($op === 'sitemap') {
        $xml = OqlosPageDsl::exportSitemapXml(OqlosPageDsl::current($storeFile));
        oqlos_serve_with_etag($xml, 'application/xml; charset=utf-8');
    }
    if ($op === 'openapi') {
        $openapiDocument = OqlosPageDsl::openapiDocument(OqlosPageDsl::current($storeFile));
        if (!isset($openapiDocument['paths']['/.well-known/security.txt'])) {
            $openapiDocument['paths']['/.well-known/security.txt'] = [
                'get' => [
                    'summary' => 'security.txt (RFC 9116)',
                    'description' => 'Vulnerability disclosure contact for oqlos.com; also exposed via ?op=security.',
                    'responses' => [
                        '200' => [
                            'description' => 'RFC 9116 security.txt document.',
                            'content' => ['text/plain' => ['schema' => ['type' => 'string']]],
                        ],
                    ],
                ],
            ];
        }
        if (!isset($openapiDocument['paths']['/?op=sitemap'])) {
            $openapiDocument['paths']['/?op=sitemap'] = [
                'get' => [
                    'summary' => 'URL sitemap (application/xml)',
                    'description' => 'Sitemap XML generated from the active page DSL profile via ?op=sitemap; also shipped statically as /sitemap.xml.',
                    'responses' => [
                        '200' => [
                            'description' => 'Sitemap XML document.',
                            'content' => ['application/xml' => ['schema' => ['type' => 'string']]],
                        ],
                        '304' => [
                            'description' => 'Not Modified (If-None-Match matched the SHA-256 ETag).',
                        ],
                    ],
                ],
            ];
        }
        $json = json_encode(
            $openapiDocument,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode OpenAPI JSON.', 500);
        }
        oqlos_serve_with_etag($json, 'application/json; charset=utf-8');
    }
    if ($op === 'summary') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=60');
        echo OqlosRenderer::renderTextSummary(OqlosPageDsl::overlayLiveOffersCached(OqlosPageDsl::current($storeFile), $liveOffersCacheFile));
        exit;
    }
    if ($op === 'llms') {
        $llmsFile = __DIR__ . '/llms.txt';
        if (!is_file($llmsFile)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "llms.txt not found\n";
            exit;
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-cache');
        readfile($llmsFile);
        exit;
    }
    if ($op === 'security') {
        $secFile = __DIR__ . '/.well-known/security.txt';
        if (!is_file($secFile)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "security.txt not found\n";
            exit;
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-cache');
        readfile($secFile);
        exit;
    }
    if ($op === 'legal') {
        $doc = (string)($_GET['doc'] ?? '');
        $format = (string)($_GET['format'] ?? 'html');
        if (!OqlosPageDsl::isKnownLegalDocument($doc)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo "Unknown legal document.\n";
            exit;
        }
        if (preg_match('/^(html|json)$/', $format) !== 1) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo "Unsupported legal format.\n";
            exit;
        }
        $pleskLegalFile = __DIR__ . '/legal/' . $doc . '.html';
        $legalFile = is_file($pleskLegalFile) ? $pleskLegalFile : (dirname(__DIR__, 2) . '/site/legal/' . $doc . '.html');
        if (!is_file($legalFile)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo "Legal document not found.\n";
            exit;
        }
        if ($format === 'json') {
            $raw = (string)file_get_contents($legalFile);
            $json = json_encode([
                'doc' => $doc,
                'path' => '/legal/' . $doc . '.html',
                'bytes' => strlen($raw),
                'sha256' => hash('sha256', $raw),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                throw new \RuntimeException('Failed to encode legal metadata JSON.', 500);
            }
            $etag = '"' . substr(hash('sha256', $json), 0, 24) . '"';
            $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: public, max-age=60, must-revalidate');
            header('ETag: ' . $etag);
            if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
                http_response_code(304);
                exit;
            }
            echo $json;
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: public, max-age=60, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        readfile($legalFile);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://api.prototypowanie.pl; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self' https://api.prototypowanie.pl; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header('Link: </?op=openapi>; rel="service-desc"');
    header('Link: </llms.txt>; rel="alternate"; type="text/plain"', false);
    echo OqlosRenderer::render(OqlosPageDsl::overlayLiveOffersCached(OqlosPageDsl::current($storeFile), $liveOffersCacheFile));
} catch (\Throwable $e) {
    $status = OqlosHttp::statusOf($e);
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    if ($status >= 500) {
        header_remove('ETag');
        header('Cache-Control: no-store');
        echo 'Przepraszamy, strona jest chwilowo niedostępna. Identyfikator błędu: ' . OqlosHttp::logError($e, 'oqlos.com') . "\n";
        exit;
    }
    echo 'OqlOS page error: ' . $e->getMessage();
}
