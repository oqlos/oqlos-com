<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-app/lib')
    ? dirname(__DIR__) . '/oqlos-dsl-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/OqlosAuth.php';

use Oqlos\Site\OqlosAuth;

try {
    OqlosAuth::handleCallback($_GET);
    header('Cache-Control: no-store');
    header('Location: /', true, 302);
    exit;
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 403;
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $msg = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo "<!doctype html><html lang='pl'><meta charset='utf-8'><title>Błąd logowania</title>"
        . "<body style='font-family:system-ui;background:#090d16;color:#f8fafc;padding:48px;max-width:640px;margin:0 auto'>"
        . "<h1>Logowanie nie powiodło się</h1><p style='color:#fca5a5'>{$msg}</p>"
        . "<p><a href='/' style='color:#38bdf8'>&larr; Wróć do admin.oqlos.com</a></p></body></html>";
}
