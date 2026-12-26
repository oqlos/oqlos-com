<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-app/lib')
    ? dirname(__DIR__) . '/oqlos-dsl-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/OqlosPageDsl.php';
require_once $libDir . '/OqlosConfigDsl.php';
require_once $libDir . '/OqlosAuth.php';
require_once $libDir . '/OqlosDeviceTokens.php';
require_once $libDir . '/OqlosRenderer.php';
require_once $libDir . '/OqlosHttp.php';

use Oqlos\Site\OqlosAuth;
use Oqlos\Site\OqlosConfigDsl;
use Oqlos\Site\OqlosDeviceTokens;
use Oqlos\Site\OqlosPageDsl;
use Oqlos\Site\OqlosRenderer;
use Oqlos\Site\OqlosHttp;

$storeFile = getenv('OQLOS_STORE_FILE') ?: '/var/www/vhosts/oqlos.com/oqlos-dsl-private/versions.json';
$privateDir = getenv('OQLOS_PRIVATE_DIR') ?: dirname($storeFile);
$configStoreDir = getenv('OQLOS_CONFIG_STORE_DIR') ?: (dirname($storeFile) . '/configs');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($op === 'healthz' && $method === 'GET') {
        $current = OqlosPageDsl::current($storeFile);
        $sendJson(200, [
            'ok' => true,
            'service' => 'oqlos-admin',
            'schema' => OqlosPageDsl::SCHEMA,
            'revision' => $current['revision'],
            'uptime_check' => true,
        ]);
    }
    // Public OpenAPI 3.1.0 document (healthz, session, config, save/apply, ...) served before the admin auth guard, so anonymous callers can introspect the API without weakening the 401/403 gates.
    if ($op === 'openapi' && $method === 'GET') {
        $sendJson(200, [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'OqlOS Admin Studio API',
                'version' => OqlosPageDsl::SCHEMA,
                'description' => 'Admin Studio NL->DSL operations for oqlos.com. Config reads and save mutations require a PersonAuth admin session (401) plus CSRF token for writes (403).',
            ],
            'servers' => [
                ['url' => 'https://admin.oqlos.com', 'description' => 'Production Admin Studio vhost'],
            ],
            'paths' => [
                '/api.php?op=healthz' => [
                    'get' => [
                        'summary' => 'Public liveness probe for the Admin Studio API.',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'Service healthy; includes service id, DSL schema id, active revision and uptime_check flag.'],
                        ],
                    ],
                ],
                '/api.php?op=session' => [
                    'get' => [
                        'summary' => 'Public session probe; reports authenticated flag, actor email and CSRF token.',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'Session state; authenticated=false for anonymous callers.'],
                        ],
                    ],
                ],
                '/api.php?op=config' => [
                    'get' => [
                        'summary' => 'Return current (or historical) validated page DSL profile. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'parameters' => [
                            [
                                'name' => 'revision',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9999999],
                                'description' => 'Optional historical revision to load; defaults to the newest revision.',
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Validated dsllm.oqlos-page profile JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=apply' => [
                    'post' => [
                        'summary' => 'Save (apply) a validated draft as a new revision. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['revision', 'draft'],
                                        'properties' => [
                                            'revision' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Base revision for optimistic locking; a stale base yields 409.'],
                                            'draft' => ['type' => 'object', 'description' => 'dsllm.oqlos-page draft to validate and persist.'],
                                            'note' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Change note stored in revision history.'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Saved profile with the new revision number.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '409' => ['description' => 'Revision conflict: stale base revision.'],
                            '422' => ['description' => 'Draft or revision failed validation.'],
                        ],
                    ],
                ],
                '/api.php?op=revisions' => [
                    'get' => [
                        'summary' => 'List stored DSL revision summaries ordered newest first. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => [
                                'description' => 'Stored revision metadata list.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            'type' => 'object',
                                            'required' => ['items'],
                                            'properties' => [
                                                'items' => [
                                                    'type' => 'array',
                                                    'items' => ['type' => 'object'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=devices' => [
                    'get' => [
                        'summary' => 'List enrolled devices, explicit scopes (1 device = 1 account) and permission audit trail. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Devices table and audit log entries without raw tokens.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=devices/revoke' => [
                    'post' => [
                        'summary' => 'Revoke all active tokens for a device with an explicit audit reason. Requires admin session and CSRF.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Device tokens revoked and recorded in audit log.'],
                            '400' => ['description' => 'Invalid device_id or reason length (3-240 chars).'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '404' => ['description' => 'No active tokens found for this device.'],
                        ],
                    ],
                ],
                '/api.php?op=devices/config-access' => [
                    'post' => [
                        'summary' => 'Replace the configuration namespaces a device with configs.read may read. Requires admin session and CSRF.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Assignment saved and recorded in audit log; an empty list removes the access.'],
                            '400' => ['description' => 'Invalid device_id, namespaces or reason.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '404' => ['description' => 'No active device with configs.read.'],
                        ],
                    ],
                ],
                '/api.php?op=devices/share' => [
                    'post' => [
                        'summary' => 'Grant explicit read-only cross-device or cross-account data share. Requires admin session and CSRF.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Share created and recorded in audit log.'],
                            '400' => ['description' => 'Invalid devices, scopes, TTL or reason.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '404' => ['description' => 'Source or target device not found.'],
                        ],
                    ],
                ],
                '/api.php?op=devices/share/revoke' => [
                    'post' => [
                        'summary' => 'Revoke an active explicit device share with an audit reason. Requires admin session and CSRF.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Share revoked and recorded in audit log.'],
                            '400' => ['description' => 'Invalid share_id or reason.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '404' => ['description' => 'Active share not found.'],
                        ],
                    ],
                ],
                '/api.php?op=openapi' => [
                    'get' => [
                        'summary' => 'This OpenAPI 3.1.0 document; public and served before the admin guard.',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'OpenAPI 3.1.0 document describing every api.php operation.'],
                        ],
                    ],
                ],
                '/api.php?op=auth/login' => [
                    'get' => [
                        'summary' => 'Start the PersonAuth OIDC (PKCE S256) login flow for the Admin Studio.',
                        'security' => [],
                        'responses' => [
                            '302' => ['description' => 'Redirect to the PersonAuth authorization endpoint.'],
                        ],
                    ],
                ],
                '/api.php?op=auth/callback' => [
                    'get' => [
                        'summary' => 'PersonAuth OIDC callback; validates the code exchange and establishes the admin session.',
                        'security' => [],
                        'responses' => [
                            '302' => ['description' => 'Redirect to the studio root after a successful login.'],
                            '400' => ['description' => 'Invalid or expired OIDC callback parameters.'],
                        ],
                    ],
                ],
                '/api.php?op=auth/logout' => [
                    'post' => [
                        'summary' => 'Destroy the admin session. Requires the session CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Session destroyed.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                        ],
                    ],
                ],
                '/api.php?op=history' => [
                    'get' => [
                        'summary' => 'List stored page DSL revision history summaries. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Revision history items.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=configs' => [
                    'get' => [
                        'summary' => 'List stored configuration namespaces and keys with the config DSL schema id. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Configuration registry items.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=config/get' => [
                    'get' => [
                        'summary' => 'Return one stored configuration value, optionally at a historical version. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'parameters' => [
                            [
                                'name' => 'namespace',
                                'in' => 'query',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                                'description' => 'Configuration namespace to read.',
                            ],
                            [
                                'name' => 'key',
                                'in' => 'query',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                                'description' => 'Configuration key to read.',
                            ],
                            [
                                'name' => 'version',
                                'in' => 'query',
                                'required' => false,
                                'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9999999],
                                'description' => 'Optional historical version to load; defaults to the newest version.',
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Validated configuration value JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=config/history' => [
                    'get' => [
                        'summary' => 'List version history for one configuration namespace/key. Requires admin session.',
                        'security' => [['personAuthSession' => []]],
                        'parameters' => [
                            [
                                'name' => 'namespace',
                                'in' => 'query',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                            ],
                            [
                                'name' => 'key',
                                'in' => 'query',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Configuration version metadata items.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                        ],
                    ],
                ],
                '/api.php?op=propose' => [
                    'post' => [
                        'summary' => 'Convert a natural-language command into a DSL draft proposal. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Proposal derived from the current active profile.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '422' => ['description' => 'Text command missing or longer than 2000 characters.'],
                        ],
                    ],
                ],
                '/api.php?op=preview' => [
                    'post' => [
                        'summary' => 'Validate a draft and render preview HTML without saving. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Rendered preview HTML for the validated draft.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '422' => ['description' => 'Draft missing or failed validation.'],
                        ],
                    ],
                ],
                '/api.php?op=rollback' => [
                    'post' => [
                        'summary' => 'Restore a historical page DSL revision as a new revision. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Profile restored as a new saved revision.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '422' => ['description' => 'Unknown target revision or rollback rejected.'],
                        ],
                    ],
                ],
                '/api.php?op=config/save' => [
                    'post' => [
                        'summary' => 'Save a configuration namespace/key draft as a new version. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Saved configuration with the new version number.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '409' => ['description' => 'Version conflict: stale expected_version or if_match.'],
                            '422' => ['description' => 'Configuration draft failed validation.'],
                        ],
                    ],
                ],
                '/api.php?op=config/render' => [
                    'post' => [
                        'summary' => 'Render a configuration draft HTML preview without saving. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Rendered HTML preview of the configuration record.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '422' => ['description' => 'Invalid namespace, key or DSL text.'],
                        ],
                    ],
                ],
                '/api.php?op=config/rollback' => [
                    'post' => [
                        'summary' => 'Restore a historical configuration version as a new version. Requires admin session and CSRF token.',
                        'security' => [['personAuthSession' => []]],
                        'responses' => [
                            '200' => ['description' => 'Configuration restored as a new version.'],
                            '400' => ['description' => 'Request body is not valid JSON.'],
                            '401' => ['description' => 'Not authenticated: PersonAuth login required.'],
                            '403' => ['description' => 'CSRF token missing or invalid.'],
                            '422' => ['description' => 'Missing or invalid target_version.'],
                            '404' => ['description' => 'Target configuration version not found.'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'personAuthSession' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => 'oqlos_admin_sid',
                        'description' => 'Session cookie issued after PersonAuth OIDC (PKCE S256) login.',
                    ],
                ],
            ],
        ]);
    }
    if ($op === 'auth/login' && $method === 'GET') {
        OqlosAuth::beginLogin();
    }
    if ($op === 'auth/callback' && $method === 'GET') {
        OqlosAuth::handleCallback($_GET);
        header('Location: /', true, 302);
        exit;
    }
    if ($op === 'session' && $method === 'GET') {
        $actor = OqlosAuth::actor();
        $sendJson(200, [
            'authenticated' => $actor !== null,
            'email' => $actor['email'] ?? null,
            'csrf' => OqlosAuth::csrfToken(),
        ]);
    }
    if ($op === 'auth/logout' && $method === 'POST') {
        OqlosAuth::requireCsrf();
        OqlosAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    $actor = OqlosAuth::requireAdmin();

    if ($op === 'config' && $method === 'GET') {
        $revParam = $_GET['revision'] ?? null;
        $rev = (is_string($revParam) && preg_match('/^[1-9]\d{0,6}$/', $revParam) === 1) ? (int)$revParam : null;
        $sendJson(200, OqlosPageDsl::current($storeFile, $rev));
    }
    if ($op === 'history' && $method === 'GET') {
        $sendJson(200, ['items' => OqlosPageDsl::history($storeFile)]);
    }
    if ($op === 'revisions' && $method === 'GET') {
        $sendJson(200, ['items' => OqlosPageDsl::listRevisions($storeFile)]);
    }
    if ($op === 'configs' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'schema' => OqlosConfigDsl::SCHEMA, 'items' => OqlosConfigDsl::listConfigs($configStoreDir)]);
    }
    if ($op === 'config/get' && $method === 'GET') {
        $ns = (string)($_GET['namespace'] ?? '');
        $key = (string)($_GET['key'] ?? '');
        $verParam = $_GET['version'] ?? null;
        $ver = (is_string($verParam) && preg_match('/^[1-9]\d{0,6}$/', $verParam) === 1) ? (int)$verParam : null;
        $sendJson(200, ['ok' => true] + OqlosConfigDsl::getConfig($configStoreDir, $ns, $key, $ver));
    }
    if ($op === 'config/history' && $method === 'GET') {
        $ns = (string)($_GET['namespace'] ?? '');
        $key = (string)($_GET['key'] ?? '');
        $sendJson(200, ['ok' => true, 'items' => OqlosConfigDsl::history($configStoreDir, $ns, $key)]);
    }
    if ($op === 'devices' && $method === 'GET') {
        $sendJson(200, ['ok' => true] + OqlosDeviceTokens::listTable($privateDir, time()));
    }

    if ($method !== 'POST') {
        $sendJson(405, ['ok' => false, 'error' => 'Metoda niedozwolona.']);
    }
    OqlosAuth::requireCsrf();
    $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
    }

    if ($op === 'propose') {
        $text = (string)($body['text'] ?? '');
        if (trim($text) === '' || mb_strlen($text, 'UTF-8') > 2000) {
            $sendJson(422, ['ok' => false, 'error' => 'Podaj polecenie tekstowe (1–2000 znaków).']);
        }
        $current = OqlosPageDsl::current($storeFile);
        $res = OqlosPageDsl::propose($text, $current);
        $sendJson(200, ['ok' => true] + $res);
    }

    if ($op === 'preview') {
        $draft = $body['draft'] ?? null;
        if (!is_array($draft)) {
            $sendJson(422, ['ok' => false, 'error' => 'Brak obiektu draft.']);
        }
        $validated = OqlosPageDsl::validate($draft);
        $sendJson(200, ['ok' => true, 'html' => OqlosRenderer::render($validated)]);
    }

    if ($op === 'apply') {
        $rev = (int)($body['revision'] ?? 0);
        $draft = $body['draft'] ?? null;
        $note = trim((string)($body['note'] ?? 'Zmiana przez Admin Studio NL->DSL'));
        if (!is_array($draft) || $rev < 1) {
            $sendJson(422, ['ok' => false, 'error' => 'Nieprawidłowy draft lub numer rewizji.']);
        }
        $saved = OqlosPageDsl::saveVersion($storeFile, $draft, 'admin:' . $actor['email'], $note, $rev);
        $sendJson(200, ['ok' => true, 'profile' => $saved]);
    }

    if ($op === 'rollback') {
        $rev = (int)($body['revision'] ?? 0);
        $target = (int)($body['target'] ?? 0);
        $saved = OqlosPageDsl::rollback($storeFile, $target, 'admin:' . $actor['email']);
        $sendJson(200, ['ok' => true, 'profile' => $saved]);
    }

    if ($op === 'config/save') {
        $ns = (string)($body['namespace'] ?? '');
        $key = (string)($body['key'] ?? '');
        $dslText = isset($body['dsl']) && is_string($body['dsl']) ? $body['dsl'] : null;
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
        $note = trim((string)($body['note'] ?? 'Zmiana konfiguracji DSL przez Admin Studio'));
        $expectedVer = isset($body['expected_version']) && is_int($body['expected_version']) ? $body['expected_version'] : null;
        $ifMatch = isset($body['if_match']) && is_string($body['if_match']) ? $body['if_match'] : null;
        $saved = OqlosConfigDsl::saveConfig($configStoreDir, $ns, $key, $dslText, $data, 'admin:' . $actor['email'], $note, $expectedVer, $ifMatch);
        $sendJson(200, ['ok' => true, 'config' => $saved]);
    }

    if ($op === 'config/render') {
        $ns = OqlosConfigDsl::validateSlug((string)($body['namespace'] ?? 'preview'), 'namespace');
        $key = OqlosConfigDsl::validateSlug((string)($body['key'] ?? 'draft'), 'key');
        $dslText = isset($body['dsl']) && is_string($body['dsl']) ? $body['dsl'] : null;
        $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : null;
        $liveData = isset($body['live_data']) && is_array($body['live_data']) ? $body['live_data'] : [];
        $parsed = $dslText !== null ? OqlosConfigDsl::parseDslText($dslText) : ($data ?? []);
        $canonical = OqlosConfigDsl::formatDslText($parsed);
        $rec = [
            'namespace' => $ns,
            'key' => $key,
            'version' => (int)($body['version'] ?? 0),
            'sha256' => hash('sha256', $canonical),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'actor' => 'admin:' . $actor['email'],
            'dsl_text' => $canonical,
            'data' => $parsed,
        ];
        $sendJson(200, ['ok' => true, 'html' => OqlosConfigDsl::renderHtmlView($rec, $liveData)]);
    }

    if ($op === 'config/rollback') {
        $ns = (string)($body['namespace'] ?? '');
        $key = (string)($body['key'] ?? '');
        $target = (int)($body['target_version'] ?? $body['target'] ?? 0);
        if ($target < 1) {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagany numer target_version >= 1.']);
        }
        $saved = OqlosConfigDsl::rollbackConfig($configStoreDir, $ns, $key, $target, 'admin:' . $actor['email']);
        $sendJson(200, ['ok' => true, 'config' => $saved]);
    }

    if ($op === 'devices/revoke') {
        $deviceId = (string)($body['device_id'] ?? '');
        $reason = (string)($body['reason'] ?? '');
        $res = OqlosDeviceTokens::revoke($privateDir, $deviceId, 'admin:' . $actor['email'], $reason, time());
        $sendJson($res['status'], $res['payload']);
    }

    if ($op === 'devices/config-access') {
        if (!is_array($body['namespaces'] ?? null)) {
            $sendJson(400, ['ok' => false, 'error' => 'Podaj listę namespaces (pusta odbiera dostęp).']);
        }
        $res = OqlosDeviceTokens::setConfigAccess($privateDir, (string)($body['device_id'] ?? ''), $body['namespaces'],
            'admin:' . $actor['email'], (string)($body['reason'] ?? ''), time());
        $sendJson($res['status'], $res['payload']);
    }

    if ($op === 'devices/share') {
        $sourceId = (string)($body['source_device_id'] ?? '');
        $targetId = (string)($body['target_device_id'] ?? '');
        $scopes = is_array($body['scopes'] ?? null) ? $body['scopes'] : [];
        $reason = (string)($body['reason'] ?? '');
        $days = isset($body['days']) ? (int)$body['days'] : 30;
        $res = OqlosDeviceTokens::grantShare($privateDir, $sourceId, $targetId, $scopes, 'admin:' . $actor['email'], $reason, $days, time());
        $sendJson($res['status'], $res['payload']);
    }

    if ($op === 'devices/share/revoke') {
        $shareId = (string)($body['share_id'] ?? '');
        $reason = (string)($body['reason'] ?? '');
        $res = OqlosDeviceTokens::revokeShare($privateDir, $shareId, 'admin:' . $actor['email'], $reason, time());
        $sendJson($res['status'], $res['payload']);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API.']);
} catch (\Throwable $e) {
    $status = OqlosHttp::statusOf($e);
    if ($status >= 500) {
        $sendJson($status, ['ok' => false, 'error' => 'Wewnętrzny błąd serwera. Podaj ten identyfikator w zgłoszeniu.', 'error_id' => OqlosHttp::logError($e, 'admin.oqlos.com')]);
    }
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
