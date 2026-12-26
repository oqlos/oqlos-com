<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

/**
 * REST API front controller for api.oqlos.com — multi-namespace DSL Config Store & HTML View Renderer.
 *
 * Endpoints:
 *   GET  /healthz       (HEAD is served exactly like GET, with an empty body)
 *   GET  /openapi.json  (HEAD is served exactly like GET, with an empty body)
 *   GET  /v1/configs
 *   GET  /v1/configs/{namespace}/{key}
 *   GET  /v1/configs/{namespace}/{key}/view
 *   GET  /v1/configs/{namespace}/{key}/history
 *   PUT  /v1/configs/{namespace}/{key}    (If-None-Match: * = create-only, 412 when it already exists)
 *   POST /v1/configs/{namespace}/{key}    (alias of PUT with the same If-None-Match: * semantics)
 *   POST /v1/configs/{namespace}/{key}/rollback
 *   POST /v1/uribus/logs
 *   GET  /v1/uribus/logs
 *   GET  /v1/uribus/logs/{log_event_id}
 *   GET  /v1/data/{namespace}
 *   GET  /v1/data/{namespace}/{key}
 *   GET  /v1/data/{namespace}/{key}/history
 *   PUT  /v1/data/{namespace}/{key}
 *   GET  /v1/devices
 *   POST /v1/devices/enroll-personauth
 *   POST /v1/devices/{device_id}/revoke
 */

$libDir = getenv('OQLOS_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-app/lib')
    ? dirname(__DIR__) . '/oqlos-dsl-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/OqlosConfigDsl.php';
require_once $libDir . '/OqlosUribusLogs.php';
require_once $libDir . '/OqlosReadTokens.php';
require_once $libDir . '/OqlosDeviceTokens.php';
require_once $libDir . '/OqlosDataStore.php';
require_once $libDir . '/OqlosAuth.php';
require_once $libDir . '/OqlosHttp.php';

use Oqlos\Site\OqlosAuth;
use Oqlos\Site\OqlosConfigDsl;
use Oqlos\Site\OqlosDataStore;
use Oqlos\Site\OqlosDeviceTokens;
use Oqlos\Site\OqlosHttp;
use Oqlos\Site\OqlosReadTokens;
use Oqlos\Site\OqlosUribusLogs;

$privateDir = getenv('OQLOS_PRIVATE_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-private')
    ? dirname(__DIR__) . '/oqlos-dsl-private'
    : sys_get_temp_dir() . '/oqlos-dsl-private');
$configStoreDir = getenv('OQLOS_CONFIG_STORE_DIR') ?: ($privateDir . '/configs');
$uribusLogDir = getenv('OQLOS_URIBUS_LOG_DIR') ?: ($privateDir . '/uribus-logs');
$uribusEnv = OqlosUribusLogs::loadPrivateEnv($privateDir);

$sendJson = static function (int $status, array $payload, array $extraHeaders = []): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($status === 401 && !isset($extraHeaders['WWW-Authenticate'])) {
        $sent = preg_match('/^Bearer\s+\S/', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '')) === 1;
        $extraHeaders['WWW-Authenticate'] = $sent ? 'Bearer error="invalid_token"' : 'Bearer';
    }
    foreach ($extraHeaders as $hName => $hVal) {
        header($hName . ': ' . $hVal);
    }
    // HEAD responses keep the exact GET status and headers but must never carry a body.
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        echo json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    exit;
};

$authenticateApi = static function (bool $allowIngestToken = false) use ($sendJson, $uribusEnv): string {
    $expectedToken = trim((string)(getenv('OQLOS_API_TOKEN') ?: ($uribusEnv['OQLOS_API_TOKEN'] ?? '')));
    $readToken = trim((string)(getenv('OQLOS_URIBUS_READ_TOKEN') ?: ($uribusEnv['OQLOS_URIBUS_READ_TOKEN'] ?? '')));
    $ingestToken = trim((string)(getenv('OQLOS_URIBUS_INGEST_TOKEN') ?: ($uribusEnv['OQLOS_URIBUS_INGEST_TOKEN'] ?? '')));
    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (str_starts_with($authHeader, 'Bearer ')) {
        $given = trim(substr($authHeader, 7));
        if ($given !== '') {
            if ($expectedToken !== '' && hash_equals($expectedToken, $given)) {
                return 'api-token';
            }
            if ($readToken !== '' && hash_equals($readToken, $given)) {
                return 'uribus-read-token';
            }
            if ($ingestToken !== '' && hash_equals($ingestToken, $given)) {
                if ($allowIngestToken) {
                    return 'uribus-ingest-token';
                }
                $sendJson(403, ['ok' => false, 'error' => 'Token zapisu URI Bus nie ma uprawnień do odczytu.']);
            }
        }
    }
    $actor = OqlosAuth::hasSessionCookie() ? OqlosAuth::actor() : null;
    if ($actor !== null && !empty($actor['email'])) {
        return 'admin:' . (string)$actor['email'];
    }
    $sendJson(401, ['ok' => false, 'error' => 'Wymagana autoryzacja (Bearer token lub sesja PersonAuth).']);
};

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $path = rtrim($path, '/') ?: '/';

    // HEAD is answered exactly like GET: the same status and the same headers, but no body
    // ($sendJson drops it below). Monitoring probes that use HEAD see the public addresses as
    // 200, while token-protected endpoints still answer HEAD without credentials with 401.
    if ($method === 'HEAD') {
        $method = 'GET';
    }

    // The public description is also the list of addresses and methods used for 404 and 405 below.
    $openapi = [
        'openapi' => '3.1.0',
        'info' => [
            'title' => 'api.oqlos.com — OqlOS DSL Config Store API',
            'version' => '1.0.0',
            'description' => 'Multi-namespace versioned DSL configuration store and HTML view renderer for OqlOS.',
        ],
        'servers' => [['url' => 'https://api.oqlos.com']],
        'paths' => [
            '/healthz' => ['get' => ['summary' => 'Public health probe and config count']],
            '/openapi.json' => ['get' => ['summary' => 'Public OpenAPI 3.1.0 specification']],
            '/v1/configs' => ['get' => ['summary' => 'List stored namespace/key configurations', 'security' => [['bearerAuth' => []]]]],
            '/v1/configs/{namespace}/{key}' => [
                'get' => ['summary' => 'Read current or historical DSL config with ETag', 'security' => [['bearerAuth' => []]]],
                'put' => ['summary' => 'Save versioned DSL config with If-Match optimistic lock or If-None-Match: * create-only', 'security' => [['bearerAuth' => []]]],
                'post' => ['summary' => 'Alias of PUT (If-Match optimistic lock or If-None-Match: * create-only)', 'security' => [['bearerAuth' => []]]],
            ],
            '/v1/configs/{namespace}/{key}/view' => ['get' => ['summary' => 'Render XSS-safe HTML view with live overlay data', 'security' => [['bearerAuth' => []]]]],
            '/v1/configs/{namespace}/{key}/history' => ['get' => ['summary' => 'List version history and SHA-256 digests', 'security' => [['bearerAuth' => []]]]],
            '/v1/configs/{namespace}/{key}/rollback' => ['post' => ['summary' => 'Roll back config to target_version', 'security' => [['bearerAuth' => []]]]],
            '/v1/data/{namespace}' => ['get' => ['summary' => 'List data files of one namespace (data token only)', 'security' => [['bearerAuth' => []]]]],
            '/v1/data/{namespace}/{key}' => [
                'get' => ['summary' => 'Download the current or ?version=N content with ETag', 'security' => [['bearerAuth' => []]]],
                'put' => ['summary' => 'Save a version up to 16 MB; needs X-Content-Sha256 and If-Match or If-None-Match: *', 'security' => [['bearerAuth' => []]]],
            ],
            '/v1/data/{namespace}/{key}/history' => ['get' => ['summary' => 'List kept versions and SHA-256 digests', 'security' => [['bearerAuth' => []]]]],
            '/v1/devices' => ['get' => ['summary' => 'List the device registry: tokens, shares and the audit trail (full API token or PersonAuth session; the URI Bus read token is refused)', 'security' => [['bearerAuth' => []]]]],
            '/v1/devices/enroll-personauth' => ['post' => ['summary' => 'Enroll a least-privilege device token bound to one PersonAuth identity (PersonAuth bearer required)', 'security' => [['bearerAuth' => []]]]],
            '/v1/devices/{device_id}/revoke' => ['post' => ['summary' => 'Revoke every token of one device with an explicit reason (full API token or PersonAuth session; the URI Bus read token is refused)', 'security' => [['bearerAuth' => []]]]],
            '/v1/uribus/logs' => [
                'post' => ['summary' => 'Ingest bounded redacted device URI Bus logs (uritime.uribus/v1)', 'security' => [['bearerAuth' => []]]],
                'get' => ['summary' => 'List device URI Bus log envelopes newest first, page by page: ?limit, ?since (ISO 8601), ?status and ?cursor answered with next_cursor; a device token reads only its allowed entries (read token or PersonAuth)', 'security' => [['bearerAuth' => []]]],
            ],
            '/v1/uribus/logs/{log_event_id}' => [
                'get' => ['summary' => 'Read a stored URI Bus log envelope and sanitized lines', 'security' => [['bearerAuth' => []]]],
            ],
        ],
        'components' => [
            'securitySchemes' => [
                'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
            ],
        ],
    ];

    // An unknown address is 404 for everyone. A wrong method is 405, but where access is needed only after it was checked.
    $allow = OqlosHttp::allowedMethods($openapi['paths'], $path === '/' ? '/healthz' : $path);
    if ($allow === '') {
        $sendJson(404, ['ok' => false, 'error' => 'Nieznany endpoint api.oqlos.com.']);
    }
    if ($method !== 'GET' && in_array($path, ['/', '/healthz', '/openapi.json'], true)) {
        $sendJson(405, ['ok' => false, 'error' => 'Metoda niedozwolona.'], ['Allow' => $allow]);
    }

    // Reject oversized request bodies up front so nothing is silently truncated into a
    // misleading invalid-JSON error. /v1/data endpoints allow up to 16 MB separately.
    $requestBodyLimit = 262144; // 256 KB
    if (!str_starts_with($path, '/v1/data/') && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $requestBodyLimit) {
        $sendJson(413, ['ok' => false, 'error' => 'Przekroczony limit rozmiaru treści żądania (256 KB).']);
    }

    if ($method === 'GET' && ($path === '/openapi.json' || ($path === '/' && ($_GET['op'] ?? '') === 'openapi'))) {
        $sendJson(200, $openapi);
    }

    if ($method === 'GET' && ($path === '/healthz' || $path === '/')) {
        $sendJson(200, [
            'ok' => true,
            'service' => 'api.oqlos.com',
            'schema' => OqlosConfigDsl::SCHEMA,
            'configs_count' => OqlosConfigDsl::countConfigs($configStoreDir),
        ]);
    }

    if ($method === 'POST' && $path === '/v1/devices/enroll-personauth') {
        $authCfg = OqlosAuth::config();
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $paCheck = OqlosDeviceTokens::verifyPersonauthBearer($authHeader, $authCfg);
        if (!$paCheck['ok']) {
            $sendJson($paCheck['status'], ['ok' => false, 'error' => $paCheck['error']]);
        }
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $res = OqlosDeviceTokens::enrollFromIdentity($privateDir, $paCheck['info'], $body, $authCfg, time());
        $sendJson($res['status'], $res['payload']);
    }

    if ($method === 'GET' && $path === '/v1/devices') {
        if ($authenticateApi(false) === 'uribus-read-token') {
            $sendJson(403, ['ok' => false, 'error' => 'Token odczytu logów URI Bus nie daje dostępu do rejestru urządzeń.']);
        }
        $table = OqlosDeviceTokens::listTable($privateDir, time());
        $sendJson(200, ['ok' => true] + $table);
    }

    if ($method === 'POST' && preg_match('#^/v1/devices/([^/]+)/revoke$#', $path, $dmv) === 1) {
        $actor = $authenticateApi(false);
        if ($actor === 'uribus-read-token') {
            $sendJson(403, ['ok' => false, 'error' => 'Token odczytu logów URI Bus nie daje dostępu do rejestru urządzeń.']);
        }
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $res = OqlosDeviceTokens::revoke($privateDir, rawurldecode($dmv[1]), $actor, (string)($body['reason'] ?? ''), time());
        $sendJson($res['status'], $res['payload']);
    }

    if ($method === 'POST' && $path === '/v1/uribus/logs') {
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (OqlosDeviceTokens::isDeviceToken($authHeader)) {
            $dg = OqlosDeviceTokens::grant($privateDir, $authHeader, time());
            if ($dg === null) {
                $sendJson(401, ['ok' => false, 'error' => 'Token urządzenia jest nieznany, cofnięty lub wygasł.']);
            }
            if (!in_array('uribus.logs.write', $dg['scopes'], true)) {
                $sendJson(403, ['ok' => false, 'error' => 'Token urządzenia nie ma uprawnienia uribus.logs.write.']);
            }
            $actor = 'device:' . $dg['device_id'];
        } else {
            $actor = $authenticateApi(true);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, OqlosUribusLogs::MAX_REQUEST_BYTES + 1);
        if (strlen($raw) > OqlosUribusLogs::MAX_REQUEST_BYTES) {
            $sendJson(413, ['ok' => false, 'error' => 'Przekroczony limit rozmiaru logów URI Bus (64 KB).']);
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON (uritime.uribus/v1).']);
        }
        $envelope = OqlosUribusLogs::ingest($uribusLogDir, $body, $actor);
        $sendJson(200, $envelope);
    }

    if ($method === 'GET' && $path === '/v1/uribus/logs') {
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $limit = max(1, min(100, isset($_GET['limit']) ? (int)$_GET['limit'] : 25));
        // since, status and cursor walk the list page by page; listPage answers a wrong value with 422.
        $since = trim((string)($_GET['since'] ?? ''));
        $status = trim((string)($_GET['status'] ?? ''));
        $cursor = trim((string)($_GET['cursor'] ?? ''));
        if (OqlosDeviceTokens::isDeviceToken($authHeader)) {
            $now = time();
            $dg = OqlosDeviceTokens::grant($privateDir, $authHeader, $now);
            if ($dg === null) {
                $sendJson(401, ['ok' => false, 'error' => 'Token urządzenia jest nieznany, cofnięty lub wygasł.']);
            }
            $wantedDevice = isset($_GET['device_id']) && is_string($_GET['device_id']) ? trim($_GET['device_id']) : '';
            if ($wantedDevice !== '') {
                if (!OqlosDeviceTokens::canAccessDevice($privateDir, $dg['device_id'], $wantedDevice, 'uribus.logs.read', $now)) {
                    $sendJson(403, ['ok' => false, 'error' => 'Brak uprawnień uribus.logs.read do wskazanego urządzenia.']);
                }
            } else {
                $hasOwnRead = in_array('uribus.logs.read', $dg['scopes'], true);
                $hasIncomingShare = false;
                $tbl = OqlosDeviceTokens::listTable($privateDir, $now);
                foreach ($tbl['shares'] as $sh) {
                    if ($sh['status'] === 'active'
                        && $sh['target_device_id'] === $dg['device_id']
                        && in_array('uribus.logs.read', $sh['scopes'], true)) {
                        $hasIncomingShare = true;
                        break;
                    }
                }
                if (!$hasOwnRead && !$hasIncomingShare) {
                    $sendJson(403, ['ok' => false, 'error' => 'Token urządzenia nie ma uprawnienia uribus.logs.read ani aktywnego współdzielenia.']);
                }
            }
            // The permission check sits inside the walk: the cursor of another reader moves the
            // position, but the filter still decides entry by entry what this token may see.
            $items = [];
            $nextCursor = null;
            try {
                $items = OqlosUribusLogs::listPage($uribusLogDir, $limit, $since, $status, $cursor,
                    static function (array $env) use ($privateDir, $dg, $wantedDevice, $now): bool {
                        $ingestAuth = (string)($env['result']['ingest_auth'] ?? '');
                        if (!str_starts_with($ingestAuth, 'device:')) {
                            return false;
                        }
                        $ownerDev = substr($ingestAuth, 7);
                        if ($wantedDevice !== '' && $ownerDev !== $wantedDevice) {
                            return false;
                        }
                        return OqlosDeviceTokens::canAccessDevice($privateDir, $dg['device_id'], $ownerDev, 'uribus.logs.read', $now);
                    }, $nextCursor);
            } catch (\InvalidArgumentException $e) {
                $sendJson(422, ['ok' => false, 'error' => $e->getMessage()]);
            }
            $sendJson(200, [
                'ok' => true,
                'schema' => OqlosUribusLogs::SCHEMA,
                'items' => $items,
                'next_cursor' => $nextCursor,
            ]);
        }
        $authenticateApi(false);
        $items = [];
        $nextCursor = null;
        try {
            $items = OqlosUribusLogs::listPage($uribusLogDir, $limit, $since, $status, $cursor, null, $nextCursor);
        } catch (\InvalidArgumentException $e) {
            $sendJson(422, ['ok' => false, 'error' => $e->getMessage()]);
        }
        $sendJson(200, [
            'ok' => true,
            'schema' => OqlosUribusLogs::SCHEMA,
            'items' => $items,
            'next_cursor' => $nextCursor,
        ]);
    }

    if ($method === 'GET' && preg_match('#^/v1/uribus/logs/([^/]+)$#', $path, $lm) === 1) {
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (OqlosDeviceTokens::isDeviceToken($authHeader)) {
            $now = time();
            $dg = OqlosDeviceTokens::grant($privateDir, $authHeader, $now);
            if ($dg === null) {
                $sendJson(401, ['ok' => false, 'error' => 'Token urządzenia jest nieznany, cofnięty lub wygasł.']);
            }
            $rec = OqlosUribusLogs::getRecord($uribusLogDir, rawurldecode($lm[1]));
            $ingestAuth = (string)($rec['envelope']['result']['ingest_auth'] ?? '');
            if (!str_starts_with($ingestAuth, 'device:')
                || !OqlosDeviceTokens::canAccessDevice($privateDir, $dg['device_id'], substr($ingestAuth, 7), 'uribus.logs.read', $now)) {
                $sendJson(403, ['ok' => false, 'error' => 'Brak uprawnień uribus.logs.read do tego wpisu logów.']);
            }
            $sendJson(200, ['ok' => true] + $rec);
        }
        $authenticateApi(false);
        $rec = OqlosUribusLogs::getRecord($uribusLogDir, rawurldecode($lm[1]));
        $sendJson(200, ['ok' => true] + $rec);
    }

    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('#^/v1/data/([^/]+)(?:/([^/]+)(/history)?)?$#', $path, $dm) === 1) {
        $grant = OqlosDataStore::grant($privateDir, $authHeader, time());
        if ($grant === null) {
            $sendJson(401, ['ok' => false, 'error' => 'Wymagany ważny token danych.']);
        }
        if ($dm[1] !== $grant['namespace'] || ($method !== 'GET' && !$grant['write'])) {
            $sendJson(403, ['ok' => false, 'error' => 'Token nie ma dostępu do tej operacji.']);
        }
        $dataDir = $privateDir . '/data';
        $key = $dm[2] ?? '';
        if ($method === 'GET' && $key === '') {
            $sendJson(200, ['ok' => true, 'schema' => OqlosDataStore::SCHEMA, 'items' => OqlosDataStore::listKeys($dataDir, $dm[1])]);
        }
        if ($method === 'GET' && isset($dm[3])) {
            $sendJson(200, ['ok' => true, 'schema' => OqlosDataStore::SCHEMA, 'items' => OqlosDataStore::history($dataDir, $dm[1], $key)]);
        }
        if ($method === 'GET') {
            $version = $_GET['version'] ?? null;
            if ($version !== null && (!is_string($version) || preg_match('/^[1-9]\d{0,8}$/D', $version) !== 1)) {
                $sendJson(422, ['ok' => false, 'error' => 'Nieprawidłowy numer wersji.']);
            }
            [$row, $file] = OqlosDataStore::read($dataDir, $dm[1], $key, $version === null ? null : (int)$version);
            header('Cache-Control: no-store');
            header('ETag: "' . $row['sha256'] . '"');
            header('X-Data-Version: ' . $row['version']);
            if (OqlosHttp::etagMatches((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), '"' . $row['sha256'] . '"')) {
                http_response_code(304);
                exit;
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . $row['bytes']);
            // A HEAD answer keeps the GET headers (also Content-Length) but never a body.
            if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
                readfile($file);
            }
            exit;
        }
        if ($method === 'PUT' && $key !== '' && !isset($dm[3])) {
            $create = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === '*';
            $known = preg_match('/^"([0-9a-f]{64})"$/D', trim((string)($_SERVER['HTTP_IF_MATCH'] ?? '')), $em) === 1;
            if ($create === $known) {
                $sendJson(428, ['ok' => false, 'error' => 'Podaj If-Match z odczytanej wersji albo If-None-Match: * dla nowego pliku.']);
            }
            $content = (string)file_get_contents('php://input', false, null, 0, OqlosDataStore::MAX_BYTES + 1);
            $row = OqlosDataStore::save($dataDir, $dm[1], $key, $content, (string)($_SERVER['HTTP_X_CONTENT_SHA256'] ?? ''),
                $known ? $em[1] : '', $grant['label'], time());
            $sendJson(200, ['ok' => true, 'schema' => OqlosDataStore::SCHEMA] + $row, ['ETag' => '"' . $row['sha256'] . '"']);
        }
        $sendJson(405, ['ok' => false, 'error' => 'Nieobsługiwana operacja na danych.'], ['Allow' => $allow]);
    }

    if (OqlosReadTokens::isReadToken($authHeader)) {
        // Reads its own configuration only: no list, history, view, other configuration or change.
        $grant = OqlosReadTokens::grant($privateDir, $authHeader, time());
        if ($grant === null) {
            $sendJson(401, ['ok' => false, 'error' => 'Token odczytu konfiguracji jest nieznany lub wygasł.']);
        }
        if ($method !== 'GET' || $path !== '/v1/configs/' . $grant['namespace'] . '/' . $grant['key']) {
            $sendJson(403, ['ok' => false, 'error' => 'Ten token pozwala tylko odczytać jedną konfigurację.']);
        }
        $actor = 'config-read-token';
    } elseif (OqlosDeviceTokens::isDeviceToken($authHeader)) {
        $dg = OqlosDeviceTokens::grant($privateDir, $authHeader, time());
        if ($dg === null) {
            $sendJson(401, ['ok' => false, 'error' => 'Token urządzenia jest nieznany, cofnięty lub wygasł.']);
        }
        if ($method !== 'GET' || !in_array('configs.read', $dg['scopes'], true)) {
            $sendJson(403, ['ok' => false, 'error' => 'Token urządzenia nie ma uprawnienia configs.read.']);
        }
        // The scope alone opens nothing: an administrator assigns namespaces to the device.
        $allowed = OqlosDeviceTokens::configNamespaces($privateDir, $dg['device_id']);
        $visible = array_values(array_filter(
            OqlosConfigDsl::listConfigs($configStoreDir),
            static fn(array $item): bool => in_array($item['namespace'], $allowed, true)
        ));
        if ($allowed !== [] && $path === '/v1/configs') {
            // Listing parameters (namespace, limit, cursor) narrow the device-visible subset only.
            $listParams = OqlosConfigDsl::parseListParams($_GET);
            $sendJson(200, ['ok' => true, 'schema' => OqlosConfigDsl::SCHEMA]
                + OqlosConfigDsl::paginateConfigs($visible, $listParams));
        }
        // The names come from the stored file, so a similar file name never opens another namespace.
        $granted = false;
        foreach ($visible as $item) {
            $base = '/v1/configs/' . $item['namespace'] . '/' . $item['key'];
            $granted = $granted || in_array($path, [$base, $base . '/view', $base . '/history'], true);
        }
        if (!$granted) {
            $sendJson(403, ['ok' => false, 'error' => 'Administrator nie przypisał temu urządzeniu tej konfiguracji.']);
        }
        $actor = 'device:' . $dg['device_id'];
    } else {
        $actor = $authenticateApi(false);
        if ($actor === 'uribus-read-token') {
            $sendJson(403, ['ok' => false, 'error' => 'Token odczytu logów URI Bus nie daje dostępu do konfiguracji.']);
        }
    }

    if ($method === 'GET' && $path === '/v1/configs') {
        $listParams = OqlosConfigDsl::parseListParams($_GET);
        $sendJson(200, ['ok' => true, 'schema' => OqlosConfigDsl::SCHEMA]
            + OqlosConfigDsl::paginateConfigs(OqlosConfigDsl::listConfigs($configStoreDir), $listParams));
    }

    if (preg_match('#^/v1/configs/([^/]+)/([^/]+)(?:/(view|history|rollback))?$#', $path, $m) === 1) {
        $ns = rawurldecode($m[1]);
        $key = rawurldecode($m[2]);
        $sub = $m[3] ?? '';

        if ($method === 'GET' && $sub === '') {
            $verParam = $_GET['version'] ?? null;
            $ver = (is_string($verParam) && preg_match('/^[1-9]\d{0,6}$/', $verParam) === 1) ? (int)$verParam : null;
            $rec = OqlosConfigDsl::getConfig($configStoreDir, $ns, $key, $ver);
            $etag = OqlosConfigDsl::computeEtag($rec);
            if (OqlosHttp::etagMatches((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $etag)) {
                http_response_code(304);
                header('Cache-Control: no-store');
                header('ETag: ' . $etag);
                exit;
            }
            $sendJson(200, ['ok' => true] + $rec, ['ETag' => $etag]);
        }

        if ($method === 'GET' && $sub === 'view') {
            $rec = OqlosConfigDsl::getConfig($configStoreDir, $ns, $key);
            $liveData = [];
            if (isset($_GET['data']) && is_string($_GET['data']) && strlen($_GET['data']) <= 16384) {
                $decoded = json_decode($_GET['data'], true);
                if (is_array($decoded)) {
                    $liveData = $decoded;
                }
            }
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
            echo OqlosConfigDsl::renderHtmlView($rec, $liveData);
            exit;
        }

        if ($method === 'GET' && $sub === 'history') {
            $sendJson(200, [
                'ok' => true,
                'namespace' => OqlosConfigDsl::validateSlug($ns, 'namespace'),
                'key' => OqlosConfigDsl::validateSlug($key, 'key'),
                'items' => OqlosConfigDsl::history($configStoreDir, $ns, $key),
            ]);
        }

        if (($method === 'PUT' || $method === 'POST') && $sub === '') {
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
            $ifMatch = (string)($_SERVER['HTTP_IF_MATCH'] ?? '');
            $dslText = null;
            $data = null;
            $note = 'Aktualizacja przez api.oqlos.com';
            $expectedVer = null;

            if (str_contains($contentType, 'application/json')) {
                $body = json_decode($raw, true);
                if (!is_array($body)) {
                    $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
                }
                $dslText = isset($body['dsl']) && is_string($body['dsl']) ? $body['dsl'] : null;
                $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
                if (isset($body['note']) && is_string($body['note'])) {
                    $note = $body['note'];
                }
                if (isset($body['expected_version']) && is_int($body['expected_version'])) {
                    $expectedVer = $body['expected_version'];
                }
            } else {
                $dslText = $raw;
            }

            $saved = OqlosConfigDsl::saveConfig(
                $configStoreDir,
                $ns,
                $key,
                $dslText,
                $data,
                $actor,
                $note,
                $expectedVer,
                $ifMatch !== '' ? $ifMatch : null
            );
            $sendJson(200, ['ok' => true] + $saved, ['ETag' => OqlosConfigDsl::computeEtag($saved)]);
        }

        if ($method === 'POST' && $sub === 'rollback') {
            $raw = (string)file_get_contents('php://input', false, null, 0, 16384);
            $body = json_decode($raw, true);
            $target = is_array($body) ? (int)($body['target_version'] ?? $body['version'] ?? 0) : 0;
            if ($target < 1) {
                $sendJson(422, ['ok' => false, 'error' => 'Wymagany numer target_version >= 1.']);
            }
            $saved = OqlosConfigDsl::rollbackConfig($configStoreDir, $ns, $key, $target, $actor);
            $sendJson(200, ['ok' => true] + $saved, ['ETag' => OqlosConfigDsl::computeEtag($saved)]);
        }
    }

    $sendJson(405, ['ok' => false, 'error' => 'Metoda niedozwolona.'], ['Allow' => $allow]);
} catch (\Throwable $e) {
    $status = OqlosHttp::statusOf($e);
    if ($status >= 500) {
        $sendJson($status, ['ok' => false, 'error' => 'Wewnętrzny błąd serwera. Podaj ten identyfikator w zgłoszeniu.', 'error_id' => OqlosHttp::logError($e, 'api.oqlos.com')]);
    }
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
