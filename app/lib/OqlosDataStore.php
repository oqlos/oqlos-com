<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Versioned private store of opaque files (SQLite, JSON, encrypted archives) for api.oqlos.com `/v1/data`.
 *
 * Each namespace/key is a folder with `index.json` and one file per kept version, named by its SHA-256.
 * The content is never parsed, rendered or logged. Only tokens from data-tokens.json open it, each limited to one
 * namespace; a general API token or an administrator session does not.
 */
final class OqlosDataStore
{
    public const SCHEMA = 'oqlos.data/v1';
    public const TOKEN_FILE = 'data-tokens.json';
    public const MAX_BYTES = 16 * 1024 * 1024;
    public const MAX_VERSIONS = 20;
    public const MAX_KEYS = 200;
    private const SLUG_RE = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';
    private const TOKEN_RE = '/^Bearer oqd_[A-Za-z0-9_-]{43}$/D';

    /** @return array{namespace: string, write: bool, label: string}|null */
    public static function grant(string $privateDir, string $authHeader, int $now): ?array
    {
        if (preg_match(self::TOKEN_RE, $authHeader) !== 1) {
            return null;
        }
        $digest = hash('sha256', substr($authHeader, strlen('Bearer ')));
        $data = json_decode((string)@file_get_contents($privateDir . '/' . self::TOKEN_FILE), true);
        foreach (is_array($data) && is_array($data['tokens'] ?? null) ? $data['tokens'] : [] as $row) {
            if (!is_array($row) || !is_string($row['sha256'] ?? null) || !hash_equals($row['sha256'], $digest)) {
                continue;
            }
            $valid = is_int($row['expires_at'] ?? null) && $row['expires_at'] > $now
                && is_string($row['namespace'] ?? null) && preg_match(self::SLUG_RE, $row['namespace']) === 1;
            return $valid ? ['namespace' => $row['namespace'], 'write' => ($row['write'] ?? false) === true,
                'label' => (string)($row['label'] ?? '')] : null;
        }
        return null;
    }

    /** @return list<array<string, mixed>> the current version of every key in the namespace */
    public static function listKeys(string $dir, string $ns): array
    {
        $items = [];
        foreach (glob(self::folder($dir, $ns) . '/*/index.json') ?: [] as $file) {
            $versions = self::versions(dirname($file));
            if ($versions !== []) {
                $items[] = ['key' => basename(dirname($file))] + $versions[count($versions) - 1];
            }
        }
        return $items;
    }

    /** @return list<array<string, mixed>> kept versions, oldest first */
    public static function history(string $dir, string $ns, string $key): array
    {
        return self::versions(self::folder($dir, $ns, $key)) ?: throw new \RuntimeException('Nie ma takich danych.', 404);
    }

    /** @return array{0: array<string, mixed>, 1: string} the version record and the path of its verified content */
    public static function read(string $dir, string $ns, string $key, ?int $version = null): array
    {
        $versions = self::history($dir, $ns, $key);
        foreach (array_reverse($versions) as $row) {
            if ($version === null || $row['version'] === $version) {
                $path = self::folder($dir, $ns, $key) . '/' . $row['sha256'];
                if (@hash_file('sha256', $path) !== $row['sha256']) {
                    throw new \RuntimeException('Zapisane dane są uszkodzone.', 500);
                }
                return [$row, $path];
            }
        }
        throw new \RuntimeException('Tej wersji już nie ma.', 404);
    }

    /**
     * Save a new version. $expected is the SHA-256 of the version the writer started from, or '' for a new key.
     *
     * @return array<string, mixed>
     */
    public static function save(string $dir, string $ns, string $key, string $content, string $sha256, string $expected, string $label, int $now): array
    {
        $size = strlen($content);
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new \RuntimeException('Plik musi mieć od 1 bajta do 16 MB.', 413);
        }
        if (!hash_equals(hash('sha256', $content), $sha256)) {
            throw new \RuntimeException('Suma SHA-256 nie zgadza się z przesłanymi danymi.', 422);
        }
        $folder = self::folder($dir, $ns, $key);
        $root = self::folder($dir, $ns);
        self::makeDir($root);
        $lock = fopen($root . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Nie można zablokować magazynu danych.', 503);
        }
        try {
            $versions = self::versions($folder);
            $last = $versions === [] ? null : $versions[count($versions) - 1];
            if ($last !== null && $last['sha256'] === $sha256) {
                return $last; // a repeated upload is not a new version
            }
            if (($last['sha256'] ?? '') !== $expected) {
                throw new \RuntimeException('Dane zmieniły się od ostatniego odczytu. Pobierz bieżącą wersję.', 412);
            }
            if ($last === null && count(glob($root . '/*', GLOB_ONLYDIR) ?: []) >= self::MAX_KEYS) {
                throw new \RuntimeException('Przestrzeń ma już 200 plików.', 507);
            }
            self::makeDir($folder);
            self::write($folder . '/' . $sha256, $content);
            $row = ['version' => ($last['version'] ?? 0) + 1, 'sha256' => $sha256, 'bytes' => $size,
                'saved_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'saved_by' => $label];
            $versions[] = $row;
            $kept = array_slice($versions, -self::MAX_VERSIONS);
            self::write($folder . '/index.json', (string)json_encode(['schema' => self::SCHEMA, 'versions' => $kept], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            foreach (array_diff(array_column($versions, 'sha256'), array_column($kept, 'sha256')) as $old) {
                @unlink($folder . '/' . $old);
            }
            return $row;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function folder(string $dir, string $ns, ?string $key = null): string
    {
        foreach ($key === null ? [$ns] : [$ns, $key] as $slug) {
            if (preg_match(self::SLUG_RE, $slug) !== 1) {
                throw new \RuntimeException('Nieprawidłowa nazwa przestrzeni lub pliku.', 422);
            }
        }
        return $dir . '/' . $ns . ($key === null ? '' : '/' . $key);
    }

    /** @return list<array<string, mixed>> */
    private static function versions(string $folder): array
    {
        $file = $folder . '/index.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['versions'] ?? null) || $data['versions'] === []) {
            throw new \RuntimeException('Indeks danych jest uszkodzony.', 500); // never treated as an empty key
        }
        return array_values($data['versions']);
    }

    private static function makeDir(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new \RuntimeException('Nie można utworzyć folderu danych.', 503);
        }
    }

    private static function write(string $path, string $content): void
    {
        $part = $path . '.part';
        if (@file_put_contents($part, $content) !== strlen($content) || !chmod($part, 0600) || !rename($part, $path)) {
            @unlink($part);
            throw new \RuntimeException('Nie można zapisać danych.', 507);
        }
    }
}
