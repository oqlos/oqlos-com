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
    public const SHARE_SCOPES = ['uribus.logs.read', 'configs.read'];
    private const TOKEN_RE = '/^oqd_[A-Za-z0-9_-]{43}$/';
    private const PA_TOKEN_RE = '/^pa_at_[A-Za-z0-9_-]{16,128}$/';
    private const DEVICE_RE = '/^[A-Za-z0-9][A-Za-z0-9._-]{1,63}$/';
    private const SHARE_RE = '/^shr_[a-f0-9]{12}$/';
    private const NAMESPACE_RE = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';
    private const MAX_CONFIG_NAMESPACES = 20;
    public const MAX_ACTIVE_TOKENS_PER_DEVICE = 5;
    public const MAX_ACTIVE_TOKENS_PER_ACCOUNT = 50;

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
            // Hard caps: at most 5 active tokens per device and 50 per account; expired and revoked never count.
            $activeForDevice = 0;
            $activeForAccount = 0;
            foreach ($tokens as $existing) {
                if (!is_array($existing) || ($existing['revoked_at'] ?? null) !== null || (int)($existing['expires_at'] ?? 0) <= $now) {
                    continue;
                }
                if (($existing['device_id'] ?? '') === $deviceId) {
                    $activeForDevice++;
                }
                if (strtolower((string)($existing['owner_email'] ?? '')) === $email) {
                    $activeForAccount++;
                }
            }
            if ($activeForDevice >= self::MAX_ACTIVE_TOKENS_PER_DEVICE) {
                return ['ok' => false, 'status' => 409, 'payload' => ['ok' => false, 'error' => 'Limit aktywnych tokenów urządzenia osiągnięty (maks. ' . self::MAX_ACTIVE_TOKENS_PER_DEVICE . '). Cofnij istniejący token albo poczekaj, aż wygaśnie.']];
            }
            if ($activeForAccount >= self::MAX_ACTIVE_TOKENS_PER_ACCOUNT) {
                return ['ok' => false, 'status' => 409, 'payload' => ['ok' => false, 'error' => 'Limit aktywnych tokenów konta osiągnięty (maks. ' . self::MAX_ACTIVE_TOKENS_PER_ACCOUNT . '). Cofnij istniejący token albo poczekaj, aż wygaśnie.']];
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
            $shares = is_array($data['shares'] ?? null) ? $data['shares'] : [];
            self::saveFile($privateDir, ['tokens' => $tokens, 'shares' => $shares] + $data);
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

    /** @return array{devices:list<array>,shares:list<array>,audit:list<array>} */
    public static function listTable(string $privateDir, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $data = self::loadFile($privateDir);
        $rawShares = is_array($data['shares'] ?? null) ? $data['shares'] : [];
        $activeSharesByTarget = [];
        $shares = [];
        foreach (array_reverse($rawShares) as $sh) {
            if (!is_array($sh)) {
                continue;
            }
            $sStatus = ($sh['revoked_at'] ?? null) !== null
                ? 'revoked'
                : (((int)($sh['expires_at'] ?? 0) <= $now) ? 'expired' : 'active');
            $entry = [
                'share_id' => (string)($sh['share_id'] ?? ''),
                'source_device_id' => (string)($sh['source_device_id'] ?? ''),
                'source_owner_email' => (string)($sh['source_owner_email'] ?? ''),
                'target_device_id' => (string)($sh['target_device_id'] ?? ''),
                'target_owner_email' => (string)($sh['target_owner_email'] ?? ''),
                'cross_account' => strtolower((string)($sh['source_owner_email'] ?? '')) !== strtolower((string)($sh['target_owner_email'] ?? '')),
                'scopes' => array_values(array_map('strval', (array)($sh['scopes'] ?? []))),
                'status' => $sStatus,
                'granted_by' => (string)($sh['granted_by'] ?? ''),
                'reason' => (string)($sh['reason'] ?? ''),
                'created_at_iso' => !empty($sh['created_at']) ? gmdate('c', (int)$sh['created_at']) : null,
                'expires_at_iso' => !empty($sh['expires_at']) ? gmdate('c', (int)$sh['expires_at']) : null,
                'revoked_at_iso' => !empty($sh['revoked_at']) ? gmdate('c', (int)$sh['revoked_at']) : null,
                'revoked_by' => $sh['revoked_by'] ?? null,
                'revoke_reason' => $sh['revoke_reason'] ?? null,
            ];
            $shares[] = $entry;
            if ($sStatus === 'active') {
                $activeSharesByTarget[$entry['target_device_id']][] = [
                    'source' => 'share',
                    'share_id' => $entry['share_id'],
                    'device_id' => $entry['source_device_id'],
                    'owner_email' => $entry['source_owner_email'],
                    'cross_account' => $entry['cross_account'],
                    'scopes' => $entry['scopes'],
                ];
            }
        }
        $devices = [];
        foreach (array_reverse(is_array($data['tokens'] ?? null) ? $data['tokens'] : []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $devId = (string)($row['device_id'] ?? '');
            $ownerEmail = (string)($row['owner_email'] ?? '');
            $scopes = array_values(array_map('strval', (array)($row['scopes'] ?? [])));
            $status = ($row['revoked_at'] ?? null) !== null
                ? 'revoked'
                : (((int)($row['expires_at'] ?? 0) <= $now) ? 'expired' : 'active');
            $effective = [];
            if ($status === 'active') {
                $effective[] = [
                    'source' => 'self',
                    'device_id' => $devId,
                    'owner_email' => $ownerEmail,
                    'cross_account' => false,
                    'scopes' => $scopes,
                ];
                foreach ($activeSharesByTarget[$devId] ?? [] as $sharedAccess) {
                    $effective[] = $sharedAccess;
                }
            }
            $devices[] = [
                'prefix' => (string)($row['prefix'] ?? ''),
                'device_id' => $devId,
                'owner_email' => $ownerEmail,
                'client_id' => (string)($row['client_id'] ?? ''),
                'scopes' => $scopes,
                'status' => $status,
                'reason' => (string)($row['reason'] ?? ''),
                'effective_access' => $effective,
                'config_namespaces' => $status === 'active' ? self::namespacesOf($data, $devId) : [],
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
        return ['devices' => $devices, 'shares' => $shares, 'audit' => $audit];
    }

    /**
     * Grant explicit read-only access from source_device_id's data to target_device_id.
     * Both devices must exist; same-account and cross-account shares are recorded explicitly.
     *
     * @return array{ok:bool,status:int,payload:array}
     */
    public static function grantShare(
        string $privateDir,
        string $sourceDeviceId,
        string $targetDeviceId,
        array $rawScopes,
        string $actor,
        string $reasonRaw,
        int $days = 30,
        int $now = 0
    ): array {
        $now = $now > 0 ? $now : time();
        $sourceId = trim($sourceDeviceId);
        $targetId = trim($targetDeviceId);
        if (preg_match(self::DEVICE_RE, $sourceId) !== 1 || preg_match(self::DEVICE_RE, $targetId) !== 1) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj poprawne source_device_id i target_device_id.']];
        }
        if ($sourceId === $targetId) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Nie można współdzielić urządzenia samego ze sobą.']];
        }
        if ($rawScopes === []) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj jawną listę scopes do współdzielenia (bez * i all).']];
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
            if (!in_array($s, self::SHARE_SCOPES, true)) {
                return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Dozwolone współdzielone scopes: ' . implode(', ', self::SHARE_SCOPES)]];
            }
            $scopes[] = $s;
        }
        $scopes = array_values(array_unique($scopes));
        $reason = trim((string)(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reasonRaw) ?? ''));
        if (mb_strlen($reason, 'UTF-8') < 3 || mb_strlen($reason, 'UTF-8') > 240) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Podaj jawny powód współdzielenia (3–240 znaków).']];
        }
        if ($days < 1 || $days > 90) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Ważność współdzielenia musi mieścić się w przedziale 1–90 dni.']];
        }
        $lock = @fopen(rtrim($privateDir, '/') . '/.device-tokens.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return ['ok' => false, 'status' => 500, 'payload' => ['ok' => false, 'error' => 'Nie udało się zablokować rejestru urządzeń.']];
        }
        try {
            $data = self::loadFile($privateDir);
            $tokens = is_array($data['tokens'] ?? null) ? $data['tokens'] : [];
            $shares = is_array($data['shares'] ?? null) ? $data['shares'] : [];
            $sourceOwner = null;
            $targetOwner = null;
            foreach ($tokens as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (($row['device_id'] ?? '') === $sourceId) {
                    $sourceOwner = (string)($row['owner_email'] ?? '');
                }
                if (($row['device_id'] ?? '') === $targetId) {
                    $targetOwner = (string)($row['owner_email'] ?? '');
                }
            }
            if ($sourceOwner === null || $targetOwner === null) {
                return ['ok' => false, 'status' => 404, 'payload' => ['ok' => false, 'error' => 'Nie znaleziono urządzenia źródłowego lub docelowego.']];
            }
            $shareId = 'shr_' . bin2hex(random_bytes(6));
            $expiresAt = $now + $days * 86400;
            $crossAccount = strtolower($sourceOwner) !== strtolower($targetOwner);
            $shares[] = [
                'share_id' => $shareId,
                'source_device_id' => $sourceId,
                'source_owner_email' => $sourceOwner,
                'target_device_id' => $targetId,
                'target_owner_email' => $targetOwner,
                'scopes' => $scopes,
                'granted_by' => $actor,
                'reason' => $reason,
                'created_at' => $now,
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'revoked_by' => null,
                'revoke_reason' => null,
            ];
            self::saveFile($privateDir, ['tokens' => $tokens, 'shares' => $shares] + $data);
            self::appendAudit($privateDir, [
                'at' => $now,
                'at_iso' => gmdate('c', $now),
                'actor' => $actor,
                'action' => 'device.share_grant',
                'share_id' => $shareId,
                'device_id' => $targetId,
                'source_device_id' => $sourceId,
                'owner_email' => $targetOwner,
                'source_owner_email' => $sourceOwner,
                'cross_account' => $crossAccount,
                'scopes' => $scopes,
                'expires_at_iso' => gmdate('c', $expiresAt),
                'reason' => $reason,
            ]);
            return ['ok' => true, 'status' => 200, 'payload' => [
                'ok' => true,
                'share_id' => $shareId,
                'source_device_id' => $sourceId,
                'source_owner_email' => $sourceOwner,
                'target_device_id' => $targetId,
                'target_owner_email' => $targetOwner,
                'cross_account' => $crossAccount,
                'scopes' => $scopes,
                'expires_at_iso' => gmdate('c', $expiresAt),
            ]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{ok:bool,status:int,payload:array} */
    public static function revokeShare(string $privateDir, string $shareId, string $actor, string $reasonRaw, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $sid = trim($shareId);
        if (preg_match(self::SHARE_RE, $sid) !== 1) {
            return ['ok' => false, 'status' => 400, 'payload' => ['ok' => false, 'error' => 'Nieprawidłowy share_id.']];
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
            $shares = is_array($data['shares'] ?? null) ? $data['shares'] : [];
            $found = false;
            foreach ($shares as &$sh) {
                if (is_array($sh) && ($sh['share_id'] ?? '') === $sid && ($sh['revoked_at'] ?? null) === null) {
                    $sh['revoked_at'] = $now;
                    $sh['revoked_by'] = $actor;
                    $sh['revoke_reason'] = $reason;
                    $found = true;
                    self::appendAudit($privateDir, [
                        'at' => $now,
                        'at_iso' => gmdate('c', $now),
                        'actor' => $actor,
                        'action' => 'device.share_revoke',
                        'share_id' => $sid,
                        'device_id' => (string)($sh['target_device_id'] ?? ''),
                        'source_device_id' => (string)($sh['source_device_id'] ?? ''),
                        'owner_email' => (string)($sh['target_owner_email'] ?? ''),
                        'source_owner_email' => (string)($sh['source_owner_email'] ?? ''),
                        'scopes' => array_values(array_map('strval', (array)($sh['scopes'] ?? []))),
                        'reason' => $reason,
                    ]);
                    break;
                }
            }
            unset($sh);
            if (!$found) {
                return ['ok' => false, 'status' => 404, 'payload' => ['ok' => false, 'error' => 'Brak aktywnego współdzielenia o tym identyfikatorze.']];
            }
            self::saveFile($privateDir, ['tokens' => $tokens, 'shares' => $shares] + $data);
            return ['ok' => true, 'status' => 200, 'payload' => ['ok' => true, 'share_id' => $sid]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Check whether actorDeviceId currently has active access to dataDeviceId under scope. */
    public static function canAccessDevice(string $privateDir, string $actorDeviceId, string $dataDeviceId, string $scope, int $now = 0): bool
    {
        $now = $now > 0 ? $now : time();
        $data = self::loadFile($privateDir);
        $actorActive = false;
        foreach (is_array($data['tokens'] ?? null) ? $data['tokens'] : [] as $row) {
            if (!is_array($row) || ($row['device_id'] ?? '') !== $actorDeviceId) {
                continue;
            }
            if (($row['revoked_at'] ?? null) !== null || !is_int($row['expires_at'] ?? null) || $row['expires_at'] <= $now) {
                continue;
            }
            $actorActive = true;
            if ($actorDeviceId === $dataDeviceId && in_array($scope, (array)($row['scopes'] ?? []), true)) {
                return true;
            }
        }
        if (!$actorActive || $actorDeviceId === $dataDeviceId) {
            return false;
        }
        foreach (is_array($data['shares'] ?? null) ? $data['shares'] : [] as $sh) {
            if (!is_array($sh)) {
                continue;
            }
            if (($sh['revoked_at'] ?? null) !== null || !is_int($sh['expires_at'] ?? null) || $sh['expires_at'] <= $now) {
                continue;
            }
            if (($sh['target_device_id'] ?? '') === $actorDeviceId
                && ($sh['source_device_id'] ?? '') === $dataDeviceId
                && in_array($scope, (array)($sh['scopes'] ?? []), true)) {
                return true;
            }
        }
        return false;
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
            $shares = is_array($data['shares'] ?? null) ? $data['shares'] : [];
            unset($data['config_access'][$deviceId]); // a device enrolled again starts without configurations
            self::saveFile($privateDir, ['tokens' => $tokens, 'shares' => $shares] + $data);
            return ['ok' => true, 'status' => 200, 'payload' => ['ok' => true, 'device_id' => $deviceId, 'revoked_count' => $revokedCount]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Configuration namespaces an administrator assigned to this device. The configs.read scope alone opens none,
     * because any PersonAuth account can enroll a device with it.
     *
     * @return list<string>
     */
    public static function configNamespaces(string $privateDir, string $deviceId): array
    {
        return self::namespacesOf(self::loadFile($privateDir), $deviceId);
    }

    /**
     * Replace the configuration namespaces assigned to an active device; an empty list removes the access.
     *
     * @return array{ok:bool,status:int,payload:array}
     */
    public static function setConfigAccess(string $privateDir, string $deviceId, array $rawNamespaces, string $actor, string $reasonRaw, int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $fail = static fn(int $status, string $error): array => ['ok' => false, 'status' => $status, 'payload' => ['ok' => false, 'error' => $error]];
        if (preg_match(self::DEVICE_RE, $deviceId) !== 1) {
            return $fail(400, 'Nieprawidłowy device_id.');
        }
        $namespaces = [];
        foreach ($rawNamespaces as $ns) {
            if (!is_string($ns) || preg_match(self::NAMESPACE_RE, $ns) !== 1 || str_contains($ns, '..')) {
                return $fail(400, 'Podaj dokładne nazwy przestrzeni konfiguracji, bez * i all.');
            }
            if (in_array($ns, ['all', 'any'], true)) {
                return $fail(400, 'Uprawnienia ogólne (*, all, any) są zabronione.');
            }
            $namespaces[] = $ns;
        }
        $namespaces = array_values(array_unique($namespaces));
        if (count($namespaces) > self::MAX_CONFIG_NAMESPACES) {
            return $fail(400, 'Urządzenie może mieć najwyżej ' . self::MAX_CONFIG_NAMESPACES . ' przestrzeni.');
        }
        $reason = trim((string)(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reasonRaw) ?? ''));
        if (mb_strlen($reason, 'UTF-8') < 3 || mb_strlen($reason, 'UTF-8') > 240) {
            return $fail(400, 'Podaj jawny powód zmiany (3–240 znaków).');
        }
        $lock = @fopen(rtrim($privateDir, '/') . '/.device-tokens.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return $fail(500, 'Nie udało się zablokować rejestru urządzeń.');
        }
        try {
            $data = self::loadFile($privateDir);
            $owner = null;
            foreach ($data['tokens'] as $row) {
                if (is_array($row) && ($row['device_id'] ?? '') === $deviceId && ($row['revoked_at'] ?? null) === null
                    && (int)($row['expires_at'] ?? 0) > $now && in_array('configs.read', (array)($row['scopes'] ?? []), true)) {
                    $owner = (string)($row['owner_email'] ?? '');
                }
            }
            if ($owner === null) {
                return $fail(404, 'Brak aktywnego urządzenia z uprawnieniem configs.read.');
            }
            unset($data['config_access'][$deviceId]);
            if ($namespaces !== []) {
                $data['config_access'][$deviceId] = $namespaces;
            }
            self::saveFile($privateDir, $data);
            self::appendAudit($privateDir, [
                'at' => $now,
                'at_iso' => gmdate('c', $now),
                'actor' => $actor,
                'action' => 'device.config_access',
                'device_id' => $deviceId,
                'owner_email' => $owner,
                'scopes' => array_map(static fn(string $ns): string => 'configs.read:' . $ns, $namespaces),
                'reason' => $reason,
            ]);
            return ['ok' => true, 'status' => 200, 'payload' => ['ok' => true, 'device_id' => $deviceId, 'config_namespaces' => $namespaces]];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return list<string> */
    private static function namespacesOf(array $data, string $deviceId): array
    {
        $list = $data['config_access'][$deviceId] ?? null;
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private static function loadFile(string $privateDir): array
    {
        $file = rtrim($privateDir, '/') . '/' . self::FILE;
        if (!is_file($file)) {
            return ['tokens' => [], 'shares' => [], 'config_access' => []];
        }
        $data = json_decode((string)@file_get_contents($file), true);
        if (is_array($data)) {
            $data += ['shares' => [], 'config_access' => []]; // absent in files written before these fields existed
        }
        if (!is_array($data) || !is_array($data['tokens'] ?? null) || !is_array($data['shares']) || !is_array($data['config_access'])) {
            // Never treated as an empty registry: the next change would erase every device and share.
            throw new \RuntimeException('Rejestr urządzeń jest uszkodzony. Niczego nie zmieniono.', 500);
        }
        return $data;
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
