<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * PersonAuth OIDC + PKCE S256 admin session adapter for admin.oqlos.com.
 */
final class OqlosAuth
{
    public const DEFAULT_ISSUER = 'https://personauth.com';
    public const DEFAULT_CLIENT_ID = 'admin-oqlos-com';
    public const DEFAULT_REDIRECT_URI = 'https://admin.oqlos.com/auth-callback.php';

    public static function config(): array
    {
        $file = getenv('OQLOS_AUTH_CONFIG') ?: '/var/www/vhosts/oqlos.com/oqlos-dsl-private/auth.config.php';
        $custom = is_file($file) ? (require $file) : [];
        if (!is_array($custom)) {
            $custom = [];
        }
        return [
            'issuer' => rtrim((string)($custom['issuer'] ?? self::DEFAULT_ISSUER), '/'),
            'client_id' => (string)($custom['client_id'] ?? self::DEFAULT_CLIENT_ID),
            'redirect_uri' => (string)($custom['redirect_uri'] ?? self::DEFAULT_REDIRECT_URI),
            'allowed_emails' => array_map(
                static fn(string $e): string => strtolower(trim($e)),
                (array)($custom['allowed_emails'] ?? ['info@prototypowanie.pl', 'tom@sapletta.com'])
            ),
        ];
    }

    /**
     * Pure case-insensitive allowlist check against cfg allowed_emails/admin_emails.
     */
    public static function isAllowedEmail(string $email, array $cfg): bool
    {
        $needle = strtolower(trim($email));
        if ($needle === '') {
            return false;
        }
        foreach (array_merge((array)($cfg['allowed_emails'] ?? []), (array)($cfg['admin_emails'] ?? [])) as $candidate) {
            if (is_string($candidate) && hash_equals($needle, strtolower(trim($candidate)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pure display masking: keeps the first local-part character and replaces
     * the rest of the local part with a fixed mask that never leaks its length,
     * e.g. tom@sapletta.com -> t***@sapletta.com. The original casing of the
     * kept first character and of the domain is preserved verbatim. Returns ''
     * for empty or invalid addresses.
     */
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '';
        }
        return $email[0] . '***' . substr($email, $at);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('oqlos_admin_sid');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['csrf'];
    }

    /**
     * Pure CSRF token format check: accepts exactly 32-128 hexadecimal
     * characters in either case and never touches the session.
     */
    public static function isValidCsrfFormat(string $token): bool
    {
        return preg_match('/^[0-9a-fA-F]{32,128}$/D', $token) === 1;
    }

    /**
     * Pure OIDC state token format check: accepts exactly 43 base64url
     * characters (RFC 4648 section 5, unpadded), the fixed shape produced by
     * b64url(random_bytes(32)) in beginLogin, and never touches the session.
     */
    public static function isValidStateToken(string $state): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) === 1;
    }

    /**
     * Pure RFC 7636 PKCE code verifier format check: accepts 43 to 128
     * unreserved characters [A-Za-z0-9._~-], the syntax required of the
     * b64url(random_bytes(48)) verifier generated in beginLogin, and never
     * touches the session.
     */
    public static function isValidPkceVerifier(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) === 1;
    }

    /**
     * Pure session expiry check against an injected Unix timestamp without reading the system clock.
     */
    public static function isSessionExpired(array $admin, int $now): bool
    {
        return ((int)($admin['exp'] ?? 0)) < $now;
    }

    /**
     * Pure check whether the client actually presented the admin session
     * cookie (oqlos_admin_sid). A server-side session is started only for
     * clients that send this cookie, so anonymous API requests never create
     * a session file nor receive a Set-Cookie response header.
     */
    public static function hasSessionCookie(?array $cookies = null): bool
    {
        $cookies = $cookies ?? $_COOKIE;
        $sid = $cookies['oqlos_admin_sid'] ?? null;
        return is_string($sid) && $sid !== '';
    }

    public static function actor(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !self::hasSessionCookie()) {
            return null;
        }
        self::startSession();
        $admin = $_SESSION['admin'] ?? null;
        if (!is_array($admin) || empty($admin['sub']) || empty($admin['email'])) {
            return null;
        }
        if (self::isSessionExpired($admin, time())) {
            unset($_SESSION['admin']);
            return null;
        }
        return $admin;
    }

    public static function requireAdmin(): array
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new \RuntimeException('Wymagane logowanie administratora przez PersonAuth.', 401);
        }
        return $actor;
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        if (($_SERVER['HTTP_X_DSLLM'] ?? '') !== '1') {
            throw new \RuntimeException('Brak wymaganego nagłówka X-DSLLM: 1.', 403);
        }
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['csrf'] ?? '');
        if (!self::isValidCsrfFormat($sent) || !self::isValidCsrfFormat($expected) || !hash_equals($expected, $sent)) {
            throw new \RuntimeException('Nieprawidłowy token CSRF.', 403);
        }
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * Pure RFC 7636 S256 code challenge:
     * base64url(sha256($verifier, true)) without padding.
     */
    public static function buildPkceChallenge(string $verifier): string
    {
        return self::b64url(hash('sha256', $verifier, true));
    }

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {
            throw new \RuntimeException('Błąd konfiguracji klienta OIDC.', 503);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Nie można zainicjalizować cURL.', 503);
        }
        $body = '';
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 131072) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false || !in_array($code, [200, 204], true)) {
            throw new \RuntimeException('Dostawca PersonAuth zwrócił błąd HTTP ' . $code . '.', 502);
        }
        if ($url === $issuer . '/oauth/revoke') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Nieprawidłowa odpowiedź JSON z PersonAuth.', 502);
        }
        return $decoded;
    }

    public static function beginLogin(): never
    {
        self::startSession();
        $cfg = self::config();
        $meta = self::fetchJson($cfg['issuer'] . '/.well-known/openid-configuration', $cfg['issuer']);
        if (($meta['issuer'] ?? '') !== $cfg['issuer']) {
            throw new \RuntimeException('Niezgodny issuer PersonAuth.', 502);
        }
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $_SESSION['oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'exp' => time() + 300,
        ];
        $authUrl = $cfg['issuer'] . '/oauth/authorize?' . http_build_query([
            'client_id' => $cfg['client_id'],
            'redirect_uri' => $cfg['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::buildPkceChallenge($verifier),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }

    public static function handleCallback(array $query): void
    {
        self::startSession();
        $cfg = self::config();
        $flow = $_SESSION['oauth_flow'] ?? null;
        unset($_SESSION['oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {
            throw new \RuntimeException('Sesja logowania wygasła. Spróbuj ponownie.', 403);
        }
        $state = (string)($query['state'] ?? '');
        if (!self::isValidStateToken($state) || !hash_equals((string)$flow['state'], $state)) {
            throw new \RuntimeException('Nieprawidłowy parametr state.', 403);
        }
        if (!empty($query['error'])) {
            throw new \RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $cfg['issuer']);
        if ($code === '' || strlen($code) > 2048 || $iss !== $cfg['issuer']) {
            throw new \RuntimeException('Nieprawidłowy kod autoryzacji.', 403);
        }

        $tokenResp = self::fetchJson($cfg['issuer'] . '/oauth/token', $cfg['issuer'], [
            'grant_type' => 'authorization_code',
            'client_id' => $cfg['client_id'],
            'code' => $code,
            'redirect_uri' => $cfg['redirect_uri'],
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new \RuntimeException('Brak tokenu dostępu z PersonAuth.', 502);
        }
        try {
            $info = self::fetchJson($cfg['issuer'] . '/oauth/userinfo', $cfg['issuer'], null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $cfg['issuer']
                || ($info['client_id'] ?? '') !== $cfg['client_id']
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || !self::isAllowedEmail($email, $cfg)) {
                throw new \RuntimeException('Brak uprawnień administratora dla tego konta.', 403);
            }
            session_regenerate_id(true);
            $_SESSION['admin'] = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'exp' => time() + 3600,
            ];
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        } finally {
            try {
                self::fetchJson($cfg['issuer'] . '/oauth/revoke', $cfg['issuer'], [
                    'client_id' => $cfg['client_id'],
                    'token' => $accessToken,
                ]);
            } catch (\Throwable) {
                // Best-effort revocation.
            }
        }
    }

    /**
     * Pure post-login return-path gate for the Location header: keeps
     * safe same-origin relative paths that begin with a single '/'
     * verbatim and normalizes every unsafe input to '/': the empty
     * string, paths without a leading slash, '//' protocol-relative
     * URLs, scheme payloads such as https: or javascript:, backslashes
     * and control characters including CR/LF.
     */
    public static function sanitizeReturnPath(string $path): string
    {
        if ($path === ''
            || !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $path) === 1) {
            return '/';
        }
        return $path;
    }

    public static function logout(): void
    {
        self::startSession();
        unset($_SESSION['admin'], $_SESSION['oauth_flow']);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}
