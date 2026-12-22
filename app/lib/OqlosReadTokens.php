<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Tokens that can read one configuration in api.oqlos.com and nothing else.
 *
 * The private folder keeps only their SHA-256 digests, in read-tokens.json:
 *   {"tokens": [{"sha256": "...", "namespace": "faktury", "key": "default", "label": "...", "expires_at": 1798000000}]}
 * deploy/config_read_token.py issues and revokes them.
 */
final class OqlosReadTokens
{
    public const FILE = 'read-tokens.json';
    private const TOKEN_RE = '/^oqr_[A-Za-z0-9_-]{43}$/';

    /** Whether the header carries a token of this kind. Such a request never falls back to another way of signing in. */
    public static function isReadToken(string $authHeader): bool
    {
        return str_starts_with($authHeader, 'Bearer oqr_');
    }

    /**
     * The configuration this token may read, or null for an unknown, expired or damaged one.
     *
     * @return array{namespace: string, key: string}|null
     */
    public static function grant(string $privateDir, string $authHeader, int $now): ?array
    {
        $token = trim(substr($authHeader, strlen('Bearer ')));
        if (preg_match(self::TOKEN_RE, $token) !== 1) {
            return null;
        }
        $file = rtrim($privateDir, '/') . '/' . self::FILE;
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $digest = hash('sha256', $token);
        foreach (is_array($data) && is_array($data['tokens'] ?? null) ? $data['tokens'] : [] as $row) {
            if (is_array($row) && is_string($row['sha256'] ?? null) && hash_equals($row['sha256'], $digest)) {
                $valid = is_int($row['expires_at'] ?? null) && $row['expires_at'] > $now
                    && is_string($row['namespace'] ?? null) && is_string($row['key'] ?? null);
                return $valid ? ['namespace' => $row['namespace'], 'key' => $row['key']] : null;
            }
        }
        return null;
    }
}
