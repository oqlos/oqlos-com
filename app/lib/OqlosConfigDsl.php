<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

use RuntimeException;

/**
 * Multi-namespace DSL configuration store & data-driven HTML view renderer for oqlos.com / api.oqlos.com.
 *
 * Stores arbitrary operational configurations (e.g. oqllm/routing, hostguard/linux-host,
 * twinerd/workspaces, tellmesh/shares) in canonical DSL + structured JSON with SHA-256
 * digests, atomic versioning, optimistic locking (409), rollback, and secret-free validation.
 */
final class OqlosConfigDsl
{
    public const SCHEMA = 'dsllm.oqlos-config/1';
    private const SLUG_RE = '/^[a-z0-9][a-z0-9._-]{0,63}$/';
    private const MAX_DSL_BYTES = 131072; // 128 KiB
    private const SECRET_VALUE_RE = '/(-----BEGIN [A-Z ]+PRIVATE KEY-----|sk-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,}|AIza[0-9A-Za-z_-]{20,})/';
    private const SECRET_PREFIX_RE = '/(sk-or-v1-|sk-live-|sk-ant-|ghp_|gho_|ghs_|github_pat_|glpat-|Bearer\s+[A-Za-z0-9._~+\/=-]{8,})/i';

    public static function validateSlug(string $value, string $field): string
    {
        $slug = strtolower(trim($value));
        if (!self::isValidNamespace($slug)) {
            throw new RuntimeException("Nieprawidłowy identyfikator {$field}.", 422);
        }
        return $slug;
    }

    /**
     * Pure, non-throwing namespace slug syntax check; validateSlug() delegates here:
     * non-empty after trim+lowercase, slug-safe characters, max 64 chars, no '..'.
     * Performs no I/O, mutates no state, and never throws.
     */
    public static function isValidNamespace(string $namespace): bool
    {
        $slug = strtolower(trim($namespace));
        if ($slug === '') {
            return false;
        }
        return preg_match(self::SLUG_RE, $slug) === 1 && !str_contains($slug, '..');
    }

    /**
     * Pure, non-throwing config key syntax check; keys share the exact slug rules
     * of isValidNamespace() (non-empty after trim+lowercase, slug-safe characters,
     * max 64 chars, no '..'). Performs no I/O, mutates no state, and never throws.
     */
    public static function isValidKey(string $key): bool
    {
        return self::isValidNamespace($key);
    }

    /**
     * Pure detector for credential/token prefixes in arbitrary text.
     *
     * Recognizes vendor key prefixes (sk-or-v1-, sk-live-, sk-ant-, ghp_, gho_, ghs_,
     * github_pat_, glpat-), embedded Bearer tokens, and full secret values covered by
     * SECRET_VALUE_RE. Performs no I/O and mutates no state; safe to call repeatedly.
     */
    public static function hasSecretPattern(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        if (preg_match(self::SECRET_VALUE_RE, $text) === 1) {
            return true;
        }
        return preg_match(self::SECRET_PREFIX_RE, $text) === 1;
    }

    /**
     * Parse canonical OqlOS DSL text (or JSON) into a structured associative array.
     *
     * Supported DSL syntax:
     *   # comment
     *   [section]
     *   key = value
     *   dotted.key = value
     * Values may be booleans (true/false), numbers, JSON arrays/objects, or quoted/bare strings.
     *
     * A dotted key belongs to the active section: inside [srv] the line db.host = h
     * nests as srv.db.host, so the three-level documents written by formatDslText()
     * re-read unchanged and a rollback (which parses the stored DSL again) reproduces
     * the saved data instead of flattening nested values to the top level. Before the
     * first section a dotted key still lands on the top level (top.key = value).
     *
     * Compatibility with versions saved before this rule: GET serves the structured
     * data stored with the version, not a re-parse, so those versions return exactly
     * the same data as before. Old documents without dotted keys inside a section
     * parse exactly as before; only a rollback of an old three-level version changes,
     * restoring the nested values instead of the flattened top-level keys.
     *
     * JSON input additionally validates every object key with assertValidDataKeys():
     * a key the canonical DSL cannot write back (empty or containing a space, dot,
     * '=' or ']') is rejected with 422 naming the key, so every accepted document
     * can be formatted and parsed again by a later rollback.
     */
    public static function parseDslText(string $dsl): array
    {
        if (strlen($dsl) > self::MAX_DSL_BYTES) {
            throw new RuntimeException('Dokument DSL przekracza limit 128 KiB.', 422);
        }
        $trimmed = trim($dsl);
        if ($trimmed === '') {
            throw new RuntimeException('Dokument DSL nie może być pusty.', 422);
        }
        if ($trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new RuntimeException('Nieprawidłowy JSON konfiguracji DSL.', 422);
            }
            self::assertNoRawSecrets($decoded);
            self::assertValidDataKeys($decoded);
            return $decoded;
        }

        $result = [];
        $section = null;
        $lines = preg_split('/\r?\n/', $dsl) ?: [];
        foreach ($lines as $idx => $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '//')) {
                continue;
            }
            if (preg_match('/^\[([a-zA-Z0-9._-]{1,64})\]$/', $line, $m) === 1) {
                // A [section] name is a top-level data key: a token pasted as a
                // section is rejected like a secret value, and the 422 message
                // names only the line, never the key itself.
                if (self::hasSecretPattern($m[1])) {
                    $lineNo = $idx + 1;
                    throw new RuntimeException("Nieprawidłowa sekcja DSL w linii {$lineNo}.", 422);
                }
                $section = $m[1];
                // [a.b] opens the nested section a.b, just as a dotted key would.
                $open = &$result;
                foreach (explode('.', $section) as $part) {
                    if (!isset($open[$part]) || !is_array($open[$part])) {
                        $open[$part] = [];
                    }
                    $open = &$open[$part];
                }
                unset($open);
                continue;
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                $lineNo = $idx + 1;
                throw new RuntimeException("Błąd składni DSL w linii {$lineNo}: oczekiwano 'klucz = wartość'.", 422);
            }
            $rawKey = trim(substr($line, 0, $eqPos));
            $rawVal = trim(substr($line, $eqPos + 1));
            // A key name that looks like a token is rejected like a secret value;
            // the message names the line only, so the secret is never echoed back.
            if ($rawKey === '' || preg_match('/^[a-zA-Z0-9._-]{1,96}$/', $rawKey) !== 1 || self::hasSecretPattern($rawKey)) {
                $lineNo = $idx + 1;
                throw new RuntimeException("Nieprawidłowy klucz DSL w linii {$lineNo}.", 422);
            }
            $val = self::parseScalarOrJson($rawVal);
            // A dotted key belongs to the active section: [srv] + db.host nests as
            // srv.db.host; only before the first section does it stay on the top level.
            $fullPath = $section !== null ? $section . '.' . $rawKey : $rawKey;
            self::setNested($result, explode('.', $fullPath), $val);
        }

        if ($result === []) {
            throw new RuntimeException('Dokument DSL nie zawiera żadnych ustawień.', 422);
        }
        self::assertNoRawSecrets($result);
        return $result;
    }

    /**
     * Format a structured config array into deterministic canonical DSL text.
     * Rejects with 422 any data key the DSL notation cannot write back (see
     * assertValidDataKeys()), so everything this method emits re-parses through
     * parseDslText() unchanged and every stored version can be rolled back.
     */
    public static function formatDslText(array $data): string
    {
        self::assertNoRawSecrets($data);
        self::assertValidDataKeys($data);
        $lines = ['# schema = ' . self::SCHEMA];
        $scalars = [];
        $sections = [];
        foreach ($data as $k => $v) {
            if (is_array($v) && !array_is_list($v)) {
                $sections[(string)$k] = $v;
            } else {
                $scalars[(string)$k] = $v;
            }
        }
        ksort($scalars);
        foreach ($scalars as $k => $v) {
            $lines[] = $k . ' = ' . self::formatValue($v);
        }
        ksort($sections);
        foreach ($sections as $sec => $entries) {
            $lines[] = '';
            $lines[] = '[' . $sec . ']';
            foreach (self::flattenSection($entries) as $k => $v) {
                $lines[] = $k . ' = ' . self::formatValue($v);
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Reject configuration data keys the canonical DSL cannot write back, so every
     * accepted configuration survives formatDslText() -> parseDslText() (rollback).
     *
     * Every associative-array key at any depth must match [a-zA-Z0-9_-]{1,64}: the
     * 64-char limit keeps the key valid both as a "key = value" line and as a
     * [section] header, and excluding the dot, '=', ']' and spaces keeps the line
     * unambiguous (a dot would re-parse as nested keys, changing the data). Called
     * from parseDslText() for JSON documents and from formatDslText() right before
     * saveConfig() stores a version, so a rejected save writes no file. List items
     * keep their integer indexes: a list is stored as a JSON value, never as keys.
     *
     * A key whose name looks like a token (hasSecretPattern()) is rejected before the
     * syntax check and the 422 never repeats it: the secret control used to inspect
     * values only, so a token pasted as a key name passed and was saved, and a key
     * also invalid for another reason was echoed back inside the syntax message.
     * Performs no I/O and mutates no state; throws 422 naming the offending key,
     * except a secret-like key, which never appears in any message.
     */
    private static function assertValidDataKeys(array $data, string $path = ''): void
    {
        foreach ($data as $k => $v) {
            $key = (string)$k;
            if (!is_int($k) && self::hasSecretPattern($key)) {
                throw new RuntimeException('Nieprawidłowy klucz konfiguracji: nazwa klucza zawiera wzorzec sekretu.', 422);
            }
            if (!is_int($k) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $key) !== 1) {
                $shown = $path === '' ? $key : $path . '.' . $key;
                throw new RuntimeException("Nieprawidłowy klucz konfiguracji: '{$shown}'.", 422);
            }
            if (is_array($v) && !array_is_list($v)) {
                self::assertValidDataKeys($v, $path === '' ? $key : $path . '.' . $key);
            }
        }
    }

    public static function listConfigs(string $storeDir): array
    {
        if (!is_dir($storeDir)) {
            return [];
        }
        $items = [];
        foreach (glob(rtrim($storeDir, '/') . '/*.json') ?: [] as $file) {
            try {
                $doc = self::readStoreFile($file);
            } catch (RuntimeException) {
                continue; // one damaged configuration does not hide the others
            }
            if ($doc === null) {
                continue;
            }
            $latest = end($doc['versions']);
            if (!is_array($latest)) {
                continue;
            }
            // Only the file that a read would open, so a configuration is never listed twice.
            if ($file !== self::storePath($storeDir, (string)($doc['namespace'] ?? ''), (string)($doc['key'] ?? ''))) {
                continue;
            }
            $items[] = [
                'namespace' => (string)$doc['namespace'],
                'key' => (string)$doc['key'],
                'schema' => self::SCHEMA,
                'version' => (int)$latest['version'],
                'sha256' => (string)$latest['sha256'],
                'updated_at' => (string)$latest['updated_at'],
                'actor' => (string)$latest['actor'],
                'note' => (string)$latest['note'],
            ];
        }
        usort($items, static fn(array $a, array $b): int => strcmp($a['namespace'] . '/' . $a['key'], $b['namespace'] . '/' . $b['key']));
        return $items;
    }

    /**
     * Read-only count of valid persisted configurations in $storeDir.
     */
    public static function countConfigs(string $storeDir): int
    {
        return count(self::listConfigs($storeDir));
    }

    /**
     * Read-only sorted list of unique namespaces persisted in $storeDir.
     *
     * Derived from listConfigs(); performs no writes and never mutates store
     * files. Returns an empty array for a missing or empty store directory.
     */
    public static function listNamespaces(string $storeDir): array
    {
        $unique = [];
        foreach (self::listConfigs($storeDir) as $item) {
            $unique[(string)$item['namespace']] = true;
        }
        $namespaces = array_keys($unique);
        sort($namespaces, SORT_STRING);
        return $namespaces;
    }

    /**
     * Read-only existence check for a valid persisted configuration without throwing 404 or mutating store files.
     */
    public static function hasConfig(string $storeDir, string $namespace, string $key): bool
    {
        $ns = strtolower(trim($namespace));
        $k = strtolower(trim($key));
        if (!self::isValidNamespace($ns) || !self::isValidNamespace($k)) {
            return false;
        }
        try {
            return self::readStoreFile(self::storePath($storeDir, $ns, $k)) !== null;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Validate and normalize the GET /v1/configs listing parameters.
     *
     * Reads only the namespace, limit and cursor keys of the raw query array and returns
     * the effective parameters: namespace (validated slug or null), limit (int 1..100 or
     * null for the whole filtered list) and after (the decoded "namespace/key" keyset
     * position or null). Any malformed value throws 422 so a typo is never silently
     * ignored. Pure: performs no I/O and mutates no state.
     */
    public static function parseListParams(array $query): array
    {
        $namespace = null;
        if (isset($query['namespace'])) {
            if (!is_string($query['namespace']) || !self::isValidNamespace($query['namespace'])) {
                throw new RuntimeException('Nieprawidłowy parametr namespace.', 422);
            }
            $namespace = strtolower(trim($query['namespace']));
        }
        $limit = null;
        if (isset($query['limit'])) {
            $rawLimit = is_string($query['limit']) ? trim($query['limit']) : '';
            if (preg_match('/^[1-9]\d{0,2}$/D', $rawLimit) !== 1 || (int)$rawLimit > 100) {
                throw new RuntimeException('Nieprawidłowy parametr limit (dozwolone 1-100).', 422);
            }
            $limit = (int)$rawLimit;
        }
        $after = null;
        if (isset($query['cursor'])) {
            $after = is_string($query['cursor']) ? self::decodeListCursor($query['cursor']) : null;
            if ($after === null) {
                throw new RuntimeException('Nieprawidłowy parametr cursor.', 422);
            }
        }
        return ['namespace' => $namespace, 'limit' => $limit, 'after' => $after];
    }

    /**
     * Filter and paginate a listConfigs() result with parsed listing parameters.
     *
     * $items must already be sorted by "namespace/key" ascending (listConfigs()
     * guarantees it), so the cursor is a stable keyset position: every page continues
     * strictly after the last emitted "namespace/key" and a full cursor walk returns
     * each configuration exactly once in a fixed order. Returns ['items' => page] plus
     * an opaque 'cursor' only while more items follow — the last page carries no
     * cursor key. Without parameters the result is exactly ['items' => $items], so
     * the response body stays identical to the pre-pagination listing.
     */
    public static function paginateConfigs(array $items, array $params): array
    {
        $namespace = $params['namespace'] ?? null;
        $limit = isset($params['limit']) ? max(1, (int)$params['limit']) : null;
        $after = $params['after'] ?? null;
        if ($namespace !== null) {
            $items = array_values(array_filter(
                $items,
                static fn (array $item): bool => (string)($item['namespace'] ?? '') === $namespace
            ));
        }
        if ($after !== null) {
            $items = array_values(array_filter(
                $items,
                static fn (array $item): bool => strcmp(
                    (string)($item['namespace'] ?? '') . '/' . (string)($item['key'] ?? ''),
                    (string)$after
                ) > 0
            ));
        }
        if ($limit === null) {
            return ['items' => array_values($items)];
        }
        $page = ['items' => array_values(array_slice($items, 0, $limit))];
        if (count($items) > $limit) {
            $last = $page['items'][$limit - 1];
            $page['cursor'] = self::encodeListCursor((string)$last['namespace'] . '/' . (string)$last['key']);
        }
        return $page;
    }

    /** Encode a "namespace/key" keyset position into the opaque base64url cursor token. */
    private static function encodeListCursor(string $after): string
    {
        return rtrim(strtr((string)base64_encode((string)json_encode(['after' => $after])), '+/', '-_'), '=');
    }

    /** Decode an opaque cursor back to its "namespace/key" position, or null when malformed. */
    private static function decodeListCursor(string $cursor): ?string
    {
        if ($cursor === '' || strlen($cursor) > 512 || preg_match('#^[A-Za-z0-9_-]+$#D', $cursor) !== 1) {
            return null;
        }
        $b64 = strtr($cursor, '-_', '+/');
        $remainder = strlen($b64) % 4;
        if ($remainder === 1) {
            return null;
        }
        $json = base64_decode($remainder === 0 ? $b64 : $b64 . str_repeat('=', 4 - $remainder), true);
        if (!is_string($json)) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['after']) || !is_string($data['after'])) {
            return null;
        }
        $slash = strpos($data['after'], '/');
        if ($slash === false) {
            return null;
        }
        if (!self::isValidNamespace(substr($data['after'], 0, $slash)) || !self::isValidKey(substr($data['after'], $slash + 1))) {
            return null;
        }
        return $data['after'];
    }

    public static function getConfig(string $storeDir, string $namespace, string $key, ?int $version = null): array
    {
        $ns = self::validateSlug($namespace, 'namespace');
        $k = self::validateSlug($key, 'key');
        $file = self::storePath($storeDir, $ns, $k);
        $doc = self::readStoreFile($file);
        if ($doc === null || empty($doc['versions'])) {
            throw new RuntimeException("Konfiguracja {$ns}/{$k} nie istnieje.", 404);
        }
        if ($version === null) {
            $entry = end($doc['versions']);
        } else {
            $entry = null;
            foreach ($doc['versions'] as $v) {
                if ((int)($v['version'] ?? 0) === $version) {
                    $entry = $v;
                    break;
                }
            }
            if ($entry === null) {
                throw new RuntimeException("Wersja {$version} konfiguracji {$ns}/{$k} nie istnieje.", 404);
            }
        }
        return [
            'schema' => self::SCHEMA,
            'namespace' => $ns,
            'key' => $k,
            'version' => (int)$entry['version'],
            'sha256' => (string)$entry['sha256'],
            'updated_at' => (string)$entry['updated_at'],
            'actor' => (string)$entry['actor'],
            'note' => (string)$entry['note'],
            'dsl_text' => (string)$entry['dsl_text'],
            'data' => $entry['data'],
        ];
    }

    public static function history(string $storeDir, string $namespace, string $key): array
    {
        $ns = self::validateSlug($namespace, 'namespace');
        $k = self::validateSlug($key, 'key');
        $doc = self::readStoreFile(self::storePath($storeDir, $ns, $k));
        if ($doc === null || empty($doc['versions'])) {
            throw new RuntimeException("Konfiguracja {$ns}/{$k} nie istnieje.", 404);
        }
        $out = [];
        foreach (array_reverse($doc['versions']) as $v) {
            $out[] = [
                'version' => (int)$v['version'],
                'sha256' => (string)$v['sha256'],
                'updated_at' => (string)$v['updated_at'],
                'actor' => (string)$v['actor'],
                'note' => (string)$v['note'],
            ];
        }
        return $out;
    }

    /**
     * Ambient If-None-Match: * detection for the current HTTP request.
     *
     * The api.oqlos.com front controller forwards PUT/POST bodies straight to saveConfig(),
     * so a request carrying If-None-Match: * is create-only even without the explicit
     * $ifNoneMatchAny flag. CLI/test callers never set the header, so their saves keep
     * appending versions as before. Pure, no I/O, never throws.
     */
    public static function ifNoneMatchStarRequested(): bool
    {
        $value = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        return $value === '*' || $value === '"*"';
    }

    public static function saveConfig(
        string $storeDir,
        string $namespace,
        string $key,
        ?string $dslText,
        ?array $data,
        string $actor,
        string $note = 'Aktualizacja konfiguracji DSL',
        ?int $expectedVersion = null,
        ?string $ifMatchSha256 = null,
        bool $ifNoneMatchAny = false
    ): array {
        $ns = self::validateSlug($namespace, 'namespace');
        $k = self::validateSlug($key, 'key');
        if ($dslText !== null && trim($dslText) !== '') {
            $parsed = self::parseDslText($dslText);
        } elseif ($data !== null) {
            if ($data === [] || array_is_list($data)) {
                throw new RuntimeException('Wymagany niepusty obiekt konfiguracji data.', 422);
            }
            self::assertNoRawSecrets($data);
            $parsed = $data;
        } else {
            throw new RuntimeException('Podaj pole dsl lub data.', 422);
        }

        $canonicalDsl = self::formatDslText($parsed);

        // Temporary and target files must end up 0600 and the store directory 0700,
        // so the umask is tightened to 0077 for the whole critical section: every
        // file created below (lock, temporary, JSON) stays private even under umask 000.
        $prevUmask = umask(0077);
        try {
            if (!is_dir($storeDir) && !mkdir($storeDir, 0700, true) && !is_dir($storeDir)) {
                throw new RuntimeException('Nie można utworzyć katalogu konfiguracji DSL.', 500);
            }
            self::ensurePrivatePermissions($storeDir, 0700);
            // Reading the current version, checking it and writing the next one belong together.
            $lock = @fopen(rtrim($storeDir, '/') . '/.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                throw new RuntimeException('Nie można zablokować magazynu konfiguracji DSL.', 503);
            }
            self::ensurePrivatePermissions(rtrim($storeDir, '/') . '/.lock', 0600);
            try {
                $file = self::storePath($storeDir, $ns, $k);
                // Create-only (If-None-Match: *): the existence check runs under the flock,
                // so parallel writers are serialized — exactly the first one stores version 1
                // and every later writer receives 412 without appending a version.
                if ($ifNoneMatchAny || self::ifNoneMatchStarRequested()) {
                    $existingDoc = self::readStoreFile($file);
                    if ($existingDoc !== null && !empty($existingDoc['versions'])) {
                        throw new RuntimeException("Konfiguracja {$ns}/{$k} już istnieje (If-None-Match: *).", 412);
                    }
                }
                $entry = self::appendVersion($file, $ns, $k, $canonicalDsl, $parsed, $actor, $note, $expectedVersion, $ifMatchSha256);
                self::ensurePrivatePermissions($file, 0600);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } finally {
            umask($prevUmask);
        }
        return [
            'schema' => self::SCHEMA,
            'namespace' => $ns,
            'key' => $k,
        ] + $entry;
    }

    /**
     * Best-effort on-disk permission hardening for the DSL configuration store:
     * temporary and target files are kept at 0600 and the store directory at 0700,
     * so no other account on the server can read configuration contents, even for
     * files created before this rule or under a permissive inherited umask.
     * Never throws; a failed chmod must not break the otherwise atomic, locked write.
     */
    private static function ensurePrivatePermissions(string $path, int $mode): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (@chmod($path, $mode)) {
            clearstatcache(true, $path);
        }
    }

    /** Runs under the store lock taken by saveConfig(). */
    private static function appendVersion(
        string $file,
        string $ns,
        string $k,
        string $canonicalDsl,
        array $parsed,
        string $actor,
        string $note,
        ?int $expectedVersion,
        ?string $ifMatchSha256
    ): array {
        $digest = hash('sha256', $canonicalDsl);
        $existing = self::readStoreFile($file);
        $versions = is_array($existing['versions'] ?? null) ? $existing['versions'] : [];
        $current = $versions !== [] ? end($versions) : null;
        $currentVersion = is_array($current) ? (int)$current['version'] : 0;
        $currentSha = is_array($current) ? (string)$current['sha256'] : '';

        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new RuntimeException(
                "Konflikt wersji (oczekiwano {$expectedVersion}, aktualna {$currentVersion}). Odśwież konfigurację.",
                409
            );
        }
        if ($ifMatchSha256 !== null && $ifMatchSha256 !== '') {
            $cleanMatch = trim(str_replace(['"', 'sha256:'], '', $ifMatchSha256));
            if ($currentSha === '' || !hash_equals($currentSha, $cleanMatch)) {
                throw new RuntimeException('Konflikt ETag/SHA-256 (If-Match nie pasuje do aktualnej wersji).', 409);
            }
        }

        $nextVersion = $currentVersion + 1;
        $entry = [
            'version' => $nextVersion,
            'sha256' => $digest,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'actor' => trim($actor) !== '' ? trim($actor) : 'system',
            'note' => trim($note) !== '' ? mb_substr(trim($note), 0, 240, 'UTF-8') : 'Aktualizacja konfiguracji DSL',
            'dsl_text' => $canonicalDsl,
            'data' => $parsed,
        ];
        $versions[] = $entry;
        if (count($versions) > 100) {
            $versions = array_slice($versions, -100);
        }
        $payload = [
            'schema' => self::SCHEMA,
            'namespace' => $ns,
            'key' => $k,
            'versions' => $versions,
        ];
        self::writeStoreFileAtomic($file, $payload);
        return $entry;
    }

    public static function rollbackConfig(
        string $storeDir,
        string $namespace,
        string $key,
        int $targetVersion,
        string $actor
    ): array {
        $target = self::getConfig($storeDir, $namespace, $key, $targetVersion);
        return self::saveConfig(
            $storeDir,
            $namespace,
            $key,
            null,
            $target['data'], // versions saved earlier may hold text without quotes in dsl_text
            $actor,
            "Rollback do wersji {$targetVersion}"
        );
    }

    /**
     * Pure, deterministic strong ETag for a config record: quoted "sha256:<hex>".
     *
     * Prefers the stored record digest when present and well-formed; otherwise
     * recomputes SHA-256 from the canonical DSL payload (structured data first,
     * then dsl_text), keeping results consistent with saveConfig() digests.
     */
    public static function computeEtag(array $record): string
    {
        $sha = strtolower(trim((string)($record['sha256'] ?? ''), " \t\""));
        $sha = str_starts_with($sha, 'sha256:') ? substr($sha, 7) : $sha;
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            if (is_array($record['data'] ?? null)) {
                $sha = hash('sha256', self::formatDslText($record['data']));
            } else {
                $sha = hash('sha256', (string)($record['dsl_text'] ?? ''));
            }
        }
        return '"sha256:' . $sha . '"';
    }

    /**
     * Render a clean, XSS-safe HTML5 configuration & live-data view directly from a DSL record.
     */
    public static function renderHtmlView(array $record, array $liveData = []): string
    {
        $e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ns = $e($record['namespace'] ?? '');
        $key = $e($record['key'] ?? '');
        $ver = (int)($record['version'] ?? 0);
        $sha = $e(substr((string)($record['sha256'] ?? ''), 0, 16));
        $updated = $e($record['updated_at'] ?? '');
        $actor = $e($record['actor'] ?? '');
        $dslText = $e($record['dsl_text'] ?? '');
        $data = is_array($record['data'] ?? null) ? $record['data'] : [];

        $cardsHtml = '';
        $topScalars = [];
        foreach ($data as $k => $v) {
            if (is_array($v) && !array_is_list($v)) {
                $rows = '';
                foreach (self::flattenSection($v) as $sk => $sv) {
                    $rows .= '<tr><th>' . $e($sk) . '</th><td><code>' . $e(self::formatValue($sv)) . '</code></td></tr>';
                }
                $cardsHtml .= '<section class="card"><h2>[' . $e($k) . ']</h2><table><tbody>' . $rows . '</tbody></table></section>';
            } else {
                $topScalars[(string)$k] = $v;
            }
        }
        if ($topScalars !== []) {
            $rows = '';
            foreach ($topScalars as $sk => $sv) {
                $rows .= '<tr><th>' . $e($sk) . '</th><td><code>' . $e(self::formatValue($sv)) . '</code></td></tr>';
            }
            $cardsHtml = '<section class="card"><h2>Ustawienia główne</h2><table><tbody>' . $rows . '</tbody></table></section>' . $cardsHtml;
        }

        $liveHtml = '';
        if ($liveData !== []) {
            $rows = '';
            foreach (self::flattenSection($liveData) as $lk => $lv) {
                $rows .= '<tr><th>' . $e($lk) . '</th><td><code>' . $e(self::formatValue($lv)) . '</code></td></tr>';
            }
            $liveHtml = '<section class="card live"><h2>Dane na żywo</h2><table><tbody>' . $rows . '</tbody></table></section>';
        }

        return '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>OqlOS DSL · ' . $ns . '/' . $key . '</title>'
            . '<style>'
            . 'body{margin:0;padding:20px;background:#0d1117;color:#e6edf3;font:14px/1.5 system-ui,sans-serif}'
            . 'header{display:flex;justify-content:space-between;flex-wrap:wrap;gap:10px;border-bottom:1px solid #30363d;padding-bottom:12px;margin-bottom:16px}'
            . 'h1{margin:0;font-size:20px}h2{margin:0 0 8px;font-size:15px;color:#58a6ff}'
            . '.meta{font-size:12px;color:#8b949e}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px}'
            . '.card{background:#161b22;border:1px solid #30363d;border-radius:10px;padding:14px}'
            . '.card.live{border-color:#238636}'
            . 'table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:5px 6px;border-bottom:1px solid #21262d;font-size:13px}'
            . 'th{color:#8b949e;width:45%}code{color:#79c0ff;word-break:break-word}'
            . 'pre{background:#010409;border:1px solid #30363d;border-radius:10px;padding:12px;overflow:auto;font-size:12px;margin-top:16px}'
            . '</style></head><body>'
            . '<header><div><h1>OqlOS DSL · ' . $ns . '/' . $key . '</h1>'
            . '<div class="meta">v' . $ver . ' · sha256:' . $sha . ' · ' . $updated . ' · ' . $actor . '</div></div></header>'
            . '<div class="grid">' . $cardsHtml . $liveHtml . '</div>'
            . '<section class="card" style="margin-top:14px"><h2>Kanoniczny DSL</h2><pre>' . $dslText . '</pre></section>'
            . '</body></html>';
    }

    /**
     * The file of one configuration: namespace--key.json when that name can be split in only one way.
     *
     * a--b/c and a/b--c would share a--b--c.json, so such pairs use namespace~key.json; "~" is not
     * allowed in a namespace or key. A pair that already owns a file with the earlier name keeps it.
     */
    private static function storePath(string $storeDir, string $ns, string $key): string
    {
        $dir = rtrim($storeDir, '/') . '/';
        $earlier = $dir . $ns . '--' . $key . '.json';
        if (preg_match_all('/-(?=-)/', $ns . '--' . $key) === 1) {
            return $earlier;
        }
        $file = $dir . $ns . '~' . $key . '.json';
        if (is_file($file) || !is_file($earlier)) {
            return $file;
        }
        $doc = self::readStoreFile($earlier); // a damaged file stops here: its owner is unknown
        return ($doc['namespace'] ?? null) === $ns && ($doc['key'] ?? null) === $key ? $earlier : $file;
    }

    private static function readStoreFile(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $decoded = json_decode((string)@file_get_contents($file), true);
        $versions = is_array($decoded) ? ($decoded['versions'] ?? null) : null;
        $latest = is_array($versions) && $versions !== [] ? end($versions) : null;
        if (!is_array($latest) || !is_int($latest['version'] ?? null) || !is_string($latest['sha256'] ?? null)) {
            // Never treated as a new configuration: the next save would erase its history.
            throw new RuntimeException('Zapisana konfiguracja jest uszkodzona. Niczego nie zmieniono.', 500);
        }
        return $decoded;
    }

    private static function writeStoreFileAtomic(string $file, array $payload): void
    {
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
        $encoded = json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || file_put_contents($tmp, $encoded . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Nie udało się zapisać pliku konfiguracji DSL.', 500);
        }
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Nie udało się atomowo podmienić pliku konfiguracji DSL.', 500);
        }
    }

    private static function parseScalarOrJson(string $raw): mixed
    {
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }
        if ($raw === 'null') {
            return null;
        }
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int)$raw;
        }
        if (preg_match('/^-?\d+\.\d+(e[+-]\d+)?$/', $raw) === 1) {
            return (float)$raw;
        }
        if (($raw !== '' && ($raw[0] === '"' || $raw[0] === '[' || $raw[0] === '{'))) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }
        return $raw;
    }

    private static function formatValue(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if ($val === null) {
            return 'null';
        }
        if (is_int($val)) {
            return (string)$val;
        }
        if (is_float($val)) {
            return is_finite($val) ? (string)json_encode($val, JSON_PRESERVE_ZERO_FRACTION) : (string)$val;
        }
        if (is_array($val)) {
            return (string)json_encode($val, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $s = (string)$val;
        if ($s === '' || preg_match('/[\s#="\'\[\]{}]/', $s) === 1 || self::parseScalarOrJson($s) !== $s) {
            return (string)json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $s;
    }

    private static function setNested(array &$target, array $parts, mixed $value): void
    {
        $cur = &$target;
        $last = count($parts) - 1;
        foreach ($parts as $i => $part) {
            if ($i === $last) {
                $cur[$part] = $value;
            } else {
                if (!isset($cur[$part]) || !is_array($cur[$part])) {
                    $cur[$part] = [];
                }
                $cur = &$cur[$part];
            }
        }
    }

    private static function flattenSection(array $arr, string $prefix = ''): array
    {
        $out = [];
        ksort($arr);
        foreach ($arr as $k => $v) {
            $full = $prefix === '' ? (string)$k : ($prefix . '.' . (string)$k);
            if (is_array($v) && !array_is_list($v)) {
                $out += self::flattenSection($v, $full);
            } else {
                $out[$full] = $v;
            }
        }
        return $out;
    }

    private static function assertNoRawSecrets(mixed $value): void
    {
        if (is_string($value)) {
            if (self::hasSecretPattern($value)) {
                throw new RuntimeException(
                    'Wykryto surowy sekret w konfiguracji DSL. Użyj referencji lockerless:// zamiast klucza/hasła.',
                    422
                );
            }
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                // Also the keys of maps kept inside a list, which assertValidDataKeys() does not visit.
                if (is_string($k) && self::hasSecretPattern($k)) {
                    throw new RuntimeException('Nieprawidłowy klucz konfiguracji: nazwa klucza zawiera wzorzec sekretu.', 422);
                }
                self::assertNoRawSecrets($v);
            }
        }
    }
}
