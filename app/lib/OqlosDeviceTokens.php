<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Explicit, least-privilege device tokens issued via PersonAuth bearer enrollment.
 *
 * Stores ONLY SHA-256 digests in device-tokens.json (0600) and appends immutable
 * permission changes (enroll/revoke) to device-tokens-audit.jsonl (0600).
 * Every device_id is bound to exactly one owner_email; wildcard scopes are forbidden.
 */
final class OqlosDeviceTokens
{
    public const FILE = 'device-tokens.json';
    public const AUDIT_FILE = 'device-tokens-audit.jsonl';
    public const ALLOWED_SCOPES = ['uribus.logs.write', 'uribus.logs.read', 'configs.read'];
    private const TOKEN_RE = '/^oqd_[A-Za-z0-9_-]{43}$/';
    private const PA_TOKEN_RE = '/^pa_at_[A-Za-z0-9_-]{16,128}$/';
    private const DEVICE_RE = '/^[A-Za-z0-9][A-Za-z0-9._-]{1,63}$/';

    public static function isDeviceToken(string $authHeader): bool
    {
        return str_starts_with($authHeader, 'Bearer oqd_');
    }

    public static function isPersonauthBearer(string $authHeader): bool
    {
        return str_starts_with($authHeader, 'Bearer pa_at_');
    }

    /** @return array{ok:bool,status:int,error?:string,info?:array} */
    public static function verifyPersonauthBearer(string $authHeader, array $authCfg = []): array
    {
        $token = trim(substr($authHeader, strlen('Bearer ')));
        if (preg_match(self::PA_TOKEN_RE, $token) !== 1) {
            return ['ok' => false, 'status' => 401, 'error' => 'Nieprawidłowy format tokenu PersonAuth.'];
        }
        $issuer = rtrim((string)($authCfg['issuer'] ?? OqlosAuth::DEFAULT_ISSUER), '/');
        if (!str_starts_with($issuer, 'https://')) {
            return ['ok' => false, 'status' => 500, 'error' => 'Nieprawidłowy adres wystawcy PersonAuth.'];
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nAuthorization: Bearer {$token}\r\nUser-Agent: oqlos-device-enroll\r\n",
            'timeout' => 8,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $raw = @file_get_contents($issuer . '/oauth/userinfo', false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
                break;
            }
        }
        if ($raw === false || $status !== 200) {
            return ['ok' => false, 'status' => 401, 'error' => 'Token PersonAuth został odrzucony.'];
        }
        $info = json_decode((string)$raw, true);
        if (!is_array($info) || empty($info['sub']) || empty($info['email']) || empty($info['client_id'])) {
            return ['ok' => false, 'status' => 401, 'error' => 'Odpowiedź userinfo PersonAuth jest niekompletna.'];
        }
        return ['ok' => true, 'status' => 200, 'info' => $info];
    }

    /** @return list<string> */
    public static function allowedClientIds(array $authCfg = []): array
    {
        $configured = $authCfg['device_enroll_client_ids'] ?? null;
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map('strval', $configured))));
        }
        return ['cotutorial-cli', 'oqlos-cli', 'admin-oqlos-com'];
    }

    /**
     * Validate inputs and mint one scoped oqd_ token bound to one owner_email.
     *
     * @return array{ok:bool,status:int,payload:array}
     */
    public static function enrollFromIdentity(string $privateDir, array $info, array $body, array $authCfg = [], int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $clientId = trim((string)($info['client_id'] ?? ''));
        $email = strtolower(trim((string)($info['email'] ?? '')));
        $sub = trim((string)($info['sub'] ?? ''));
        if ($clientId === '' || !in_array($clientId, self::allowedClientIds($authCfg), true)) {
            return ['ok' => false, 'status' => 403, 'payload' => ['ok' => false, 'error' => 'Klient PersonAuth nie jest uprawniony do rejestracji urządzeń w OQLOS.']];
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $sub === '') {
            return ['ok' => false, 'status' => 401, 'payload' => ['ok' => false, 'error' => 'Brak poprawnego konta PersonAuth.']];
        }
        $deviceId = trim((string)($body['device_id'] ?? ''));
        if (preg_match(self::DEVICE_RE, $deviceId) !== 1) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj poprawny device_id.']];
        }
        $rawScopes = $body['scopes'] ?? null;
        if (!is_array($rawScopes) || $rawScopes === []) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj jawną listę scopes (bez * i all).']];
        }
        $scopes = [];
        foreach ($rawScopes as $sc) {
            if (!is_string($sc)) {
                return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Każdy scope musi być tekstem.']];
            }
            $s = strtolower(trim($sc));
            if ($s === '*' || str_contains($s, '*') || in_array($s, ['all', 'any'], true)) {
                return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Uprawnienia ogólne (*, all, any) są zabronione.']];
            }
            if (!in_array($s, self::ALLOWED_SCOPES, true)) {
                return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Dozwolone scopes: ' . implode(', ', self::ALLOWED_SCOPES)]];
            }
            $scopes[] = $s;
        }
        $scopes = array_values(array_unique($scopes));
        $reason = trim((string)(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)($body['reason'] ?? '')) ?? ''));
        if (mb_strlen($reason, 'UTF-8') < 3 || mb_strlen($reason, 'UTF-8') > 240) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj jawny powód rejestracji urządzenia (3–240 znaków).']];
        }
        $days = isset($body['days']) ? (int)$body['days'] : 30;
        if ($days < 1 || $days > 90) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Ważność tokenu musi mieścić się w przedziale 1–90 dni.']];
        }

        if (!is_dir($privateDir)) {
            @mkdir($privateDir, 0700, true);
        }
        $lock = @fopen(rtrim($privateDir, '/') . '/.device-tokens.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return ['ok' => false, 'status' => 500, 'payload' => ['ok' => false, 'error' => 'Nie udało się zablokować rejestru urządzeń.']];
        }
        try {
            $data = self::loadFile($privateDir);
            $tokens = is_array($data['tokens'] ?? null) ? $data['tokens'] : [];
            foreach ($tokens as $existing) {
                if (is_array($existing) && ($existing['device_id'] ?? '') === $deviceId) {
                    $boundOwner = strtolower((string)($existing['owner_email'] ?? ''));
                    if ($boundOwner !== '' && $boundOwner !== $email) {
                        return ['ok' => false, 'status' => 409, 'payload' => ['ok' => false, 'error' => 'To urządzenie jest już przypisane do innego konta.']];
                    }
                }
            }
            $plain = 'oqd_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $prefix = substr($plain, 0, 12);
            $expiresAt = $now + $days * 86400;
            $tokens[] = [
                'sha256' => hash('sha256', $plain),
                'prefix' => $prefix,
                'device_id' => $deviceId,
                'owner_email' => $email,
                'owner_sub' => $sub,
                'client_id' => $clientId,
                'scopes' => $scopes,
                'reason' => $reason,
                'created_at' => $now,
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'revoked_by' => null,
                'revoke_reason' => null,
            ];
            self::saveFile($privateDir, ['tokens' => $tokens]);
            self::appendAudit($privateDir, [
                'at' => $now,
                'at_iso' => gmdate('c', $now),
                'actor' => $email,
                'action' => 'device.enroll_personauth',
                'device_id' => $deviceId,
                'owner_email' => $email,
                'client_id' => $clientId,
                'prefix' => $prefix,
                'scopes' => $scopes,
                'expires_at_iso' => gmdate('c', $expiresAt),
                'reason' => $reason,
            ]);
            return ['ok' => true, 'status' => 200, 'payload' => [
                'ok' => true,
                'device_token' => $plain,
                'prefix' => $prefix,
                'device_id' => $deviceId,
                'owner_email' => $email,
                'client_id' => $clientId,
                'scopes' => $scopes,
                'expires_at' => $expiresAt,
                'expires_at_iso' => gmdate('c', $expiresAt),
                'notice' => 'Token jest pokazywany tylko raz.',
            ]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{device_id:string,owner_email:string,scopes:list<string>,prefix:string}|null */
    public static function grant(string $privateDir, string $authHeader, int $now = 0): ?array
    {
        $now = $now > 0 ? $now : time();
        $token = trim(substr($authHeader, strlen('Bearer ')));
        if (preg_match(self::TOKEN_RE, $token) !== 1) {
            return null;
        }
        $digest = hash('sha256', $token);
        $data = self::loadFile($privateDir);
        foreach (is_array($data['tokens'] ?? null) ? $data['tokens'] : [] as $row) {
            if (!is_array($row) || !is_string($row['sha256'] ?? null) || !hash_equals($row['sha256'], $digest)) {
                continue;
            }
            if (($row['revoked_at'] ?? null) !== null || !is_int($row['expires_at'] ?? null) || $row['expires_at'] <= $now) {
                return null;
            }
            return [
                'device_id' => (string)$row['device_id'],
                'owner_email' => (string)$row['owner_email'],
                'scopes' => array_values(array_map('strval', (array)($row['scopes'] ?? []))),
                'prefix' => (string)($row['prefix'] ?? ''),
            ];
        }
        return null;
    }

    /** @return array{devices:list<array>,audit:list<array>} */
    public static function listTable(string $privateDir, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $data = self::loadFile($privateDir);
        $devices = [];
        foreach (array_reverse(is_array($data['tokens'] ?? null) ? $data['tokens'] : []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = ($row['revoked_at'] ?? null) !== null
                ? 'revoked'
                : (((int)($row['expires_at'] ?? 0) <= $now) ? 'expired' : 'active');
            $devices[] = [
                'prefix' => (string)($row['prefix'] ?? ''),
                'device_id' => (string)($row['device_id'] ?? ''),
                'owner_email' => (string)($row['owner_email'] ?? ''),
                'client_id' => (string)($row['client_id'] ?? ''),
                'scopes' => array_values(array_map('strval', (array)($row['scopes'] ?? []))),
                'status' => $status,
                'reason' => (string)($row['reason'] ?? ''),
                'created_at_iso' => !empty($row['created_at']) ? gmdate('c', (int)$row['created_at']) : null,
                'expires_at_iso' => !empty($row['expires_at']) ? gmdate('c', (int)$row['expires_at']) : null,
                'revoked_at_iso' => !empty($row['revoked_at']) ? gmdate('c', (int)$row['revoked_at']) : null,
                'revoked_by' => $row['revoked_by'] ?? null,
                'revoke_reason' => $row['revoke_reason'] ?? null,
            ];
        }
        $audit = [];
        $auditFile = rtrim($privateDir, '/') . '/' . self::AUDIT_FILE;
        if (is_file($auditFile)) {
            $lines = @file($auditFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach (array_reverse(array_slice($lines, -200)) as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $audit[] = $decoded;
                }
            }
        }
        return ['devices' => $devices, 'audit' => $audit];
    }

    /** @return array{ok:bool,status:int,payload:array} */
    public static function revoke(string $privateDir, string $deviceId, string $actor, string $reasonRaw, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        if (preg_match(self::DEVICE_RE, $deviceId) !== 1) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Nieprawidłowy device_id.']];
        }
        $reason = trim((string)(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reasonRaw) ?? ''));
        if (mb_strlen($reason, 'UTF-8') < 3 || mb_strlen($reason, 'UTF-8') > 240) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj jawny powód cofnięcia (3–240 znaków).']];
        }
        $lock = @fopen(rtrim($privateDir, '/') . '/.device-tokens.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return ['ok' => false, 'status' => 500, 'payload' => ['ok' => false, 'error' => 'Nie udało się zablokować rejestru urządzeń.']];
        }
        try {
            $data = self::loadFile($privateDir);
            $tokens = is_array($data['tokens'] ?? null) ? $data['tokens'] : [];
            $revokedCount = 0;
            foreach ($tokens as &$row) {
                if (is_array($row) && ($row['device_id'] ?? '') === $deviceId && ($row['revoked_at'] ?? null) === null) {
                    $row['revoked_at'] = $now;
                    $row['revoked_by'] = $actor;
                    $row['revoke_reason'] = $reason;
                    $revokedCount++;
                    self::appendAudit($privateDir, [
                        'at' => $now,
                        'at_iso' => gmdate('c', $now),
                        'actor' => $actor,
                        'action' => 'device.revoke',
                        'device_id' => $deviceId,
                        'owner_email' => (string)($row['owner_email'] ?? ''),
                        'client_id' => (string)($row['client_id'] ?? ''),
                        'prefix' => (string)($row['prefix'] ?? ''),
                        'scopes' => array_values(array_map('strval', (array)($row['scopes'] ?? []))),
                        'reason' => $reason,
                    ]);
                }
            }
            unset($row);
            if ($revokedCount === 0) {
                return ['ok' => false, 'status' => 404, 'payload' => ['ok' => false, 'error' => 'Brak aktywnych tokenów dla tego urządzenia.']];
            }
            self::saveFile($privateDir, ['tokens' => $tokens]);
            return ['ok' => true, 'status' => 200, 'payload' => ['ok' => true, 'device_id' => $deviceId, 'revoked_count' => $revokedCount]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function loadFile(string $privateDir): array
    {
        $file = rtrim($privateDir, '/') . '/' . self::FILE;
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        return is_array($data) ? $data : ['tokens' => []];
    }

    private static function saveFile(string $privateDir, array $payload): void
    {
        $file = rtrim($privateDir, '/') . '/' . self::FILE;
        $tmp = tempnam($privateDir, '.devtok-');
        if ($tmp === false) {
            throw new \RuntimeException('Nie udało się utworzyć pliku tymczasowego.');
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Nie udało się zapisać rejestru tokenów urządzeń.');
        }
        @chmod($file, 0600);
    }

    private static function appendAudit(string $privateDir, array $entry): void
    {
        $file = rtrim($privateDir, '/') . '/' . self::AUDIT_FILE;
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
    }
}
