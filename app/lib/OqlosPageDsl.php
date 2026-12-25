<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Validated NL -> DSL page & B2B offer engine for oqlos.com (dsllm.oqlos-page/2).
 */
final class OqlosPageDsl
{
    public const SCHEMA = 'dsllm.oqlos-page/2';
    public const LEGACY_SCHEMA = 'dsllm.oqlos-page/1';
    public const CATALOG_SCHEMA = 'oqlos.catalog/v1';
    public const THEMES = ['dark', 'light', 'compact'];
    public const SECTION_IDS = ['ecosystem', 'offer', 'hardware', 'quickstart', 'architecture'];

    public static function defaultPackages(): array
    {
        return [
            [
                'id' => 'oqlos-lab-start',
                'name' => 'OqlOS Lab Start',
                'summary' => 'Środowisko uruchomieniowe OqlOS, scenariusze OQL oraz API dla pojedynczego stanowiska.',
                'price' => '3 900 PLN',
                'unit' => '/ wdrożenie netto',
                'featured' => false,
                'enabled' => true,
                'quoteOnly' => false,
                'features' => [
                    'Runtime Python + FastAPI (oqlos-server, oqlctl)',
                    'Kanoniczny magazyn scenariuszy oql-scenario',
                    '12 mies. aktualizacji i wsparcia e-mail',
                ],
                'ctaLabel' => 'Zamów przez user.oqlos.com',
                'ctaHref' => 'https://user.oqlos.com/?plan=oqlos-lab-start',
            ],
            [
                'id' => 'oqlos-hardware-rig',
                'name' => 'OqlOS Hardware Rig',
                'summary' => 'Skonfigurowane stanowisko testowe Raspberry Pi + sterowniki HAL (Modbus, ADC, napędy).',
                'price' => '7 900 PLN',
                'unit' => '/ komplet netto',
                'featured' => true,
                'enabled' => true,
                'quoteOnly' => false,
                'features' => [
                    'Zestaw Raspberry Pi + adaptery ADC/Modbus/RTC',
                    'Gotowe sterowniki (DFR1184, MCP2221, Tic T249, DRI0050)',
                    '2 h zdalnego uruchomienia i testów odbiorczych',
                ],
                'ctaLabel' => 'Zamów przez user.oqlos.com',
                'ctaHref' => 'https://user.oqlos.com/?plan=oqlos-hardware-rig',
            ],
            [
                'id' => 'oqlos-dsllm-studio',
                'name' => 'DSLLM Studio & Plesk',
                'summary' => 'Kompletny silnik NL → DSL, SVGDoc Studio i bezpieczny serwer PHP/Sorust na Plesk.',
                'price' => '12 900 PLN',
                'unit' => '/ licencja netto',
                'featured' => false,
                'enabled' => true,
                'quoteOnly' => false,
                'features' => [
                    'Walidowany generator NL → DSL + wersjonowanie SHA-256',
                    'Podpisywane pakiety SVGDoc + instalator plesk-installer',
                    'Integracja z PersonAuth OIDC i routerem OQLLM',
                ],
                'ctaLabel' => 'Zamów przez user.oqlos.com',
                'ctaHref' => 'https://user.oqlos.com/?plan=oqlos-dsllm-studio',
            ],
            [
                'id' => 'oqlos-enterprise-gxp',
                'name' => 'Enterprise / ISO 17025 & GxP',
                'summary' => 'Wielostanowiskowe laboratoria, pluginy doql (GxP, ISO 17025, Fleet) i indywidualne SLA.',
                'price' => 'Indywidualnie',
                'unit' => '/ per laboratorium',
                'featured' => false,
                'enabled' => true,
                'quoteOnly' => true,
                'features' => [
                    'Audytowalne ślady WORM i weryfikacja 4-eyes',
                    'Dedykowane integracje sprzętu i scenariusze testql',
                    'Umowa B2B, DPA oraz indywidualne SLA',
                ],
                'ctaLabel' => 'Poproś o wycenę',
                'ctaHref' => 'https://user.oqlos.com/?plan=oqlos-enterprise-gxp',
            ],
        ];
    }

    /**
     * Pure, sorted allowlist of legal document names exported by oqlos.com.
     *
     * Returns the canonical identifiers of the legal documents exported
     * under site/legal/ (dpa.html, privacy.html, sla.html, terms.html),
     * sorted ascending as strings. A fresh plain list is returned on every
     * call; no profile or disk state is read or mutated.
     */
    public static function legalDocumentNames(): array
    {
        return ['dpa', 'privacy', 'sla', 'terms'];
    }

    /**
     * Pure, side-effect-free strict membership check of a legal
     * document identifier against the canonical allowlist.
     *
     * Returns true exactly when $doc strictly equals one of the names
     * yielded by legalDocumentNames(); no trimming or case folding is
     * applied, so 'Privacy', ' privacy', 'privacy.html' and '' all
     * yield false. No state is read or mutated.
     */
    public static function isKnownLegalDocument(string $doc): bool
    {
        return in_array($doc, self::legalDocumentNames(), true);
    }

    /**
     * Pure, side-effect-free strict membership check of a section id
     * against the declared SECTION_IDS constant.
     */
    public static function isKnownSectionId(string $sectionId): bool
    {
        return in_array($sectionId, self::SECTION_IDS, true);
    }

    /**
     * Pure, read-only lookup of a B2B package by id within a page DSL profile.
     *
     * Returns the first package whose id matches $id exactly, or null when
     * the id is blank or unknown, when the profile carries no packages, or
     * when the packages member is not a list. The profile is never mutated
     * and defined-but-disabled packages are still returned.
     */
    public static function findPackage(array $profile, string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $packages = $profile['packages'] ?? null;
        if (!is_array($packages)) {
            return null;
        }
        foreach ($packages as $package) {
            if (is_array($package) && isset($package['id']) && is_scalar($package['id']) && (string)$package['id'] === $id) {
                return $package;
            }
        }
        return null;
    }

    /**
     * Pure, side-effect-free existence check for a B2B package id within
     * a page DSL profile.
     *
     * Delegates to findPackage() and returns true exactly when a defined
     * package with the given id exists; blank and unknown ids as well as
     * profiles without a usable packages member yield false. Disabled
     * but defined packages still count as present and the profile is
     * never mutated.
     */
    public static function hasPackage(array $profile, string $id): bool
    {
        return self::findPackage($profile, $id) !== null;
    }

    /**
     * Canonical, side-effect-free export of a page DSL profile as
     * oqlos.catalog/v1 metadata.
     *
     * Returns an array shaped as:
     *  - schema: the constant 'oqlos.catalog/v1';
     *  - revision: the profile revision as int (0 when absent);
     *  - profile_schema: schema of the source profile;
     *  - domain: the constant 'oqlos.com';
     *  - currency: the constant 'PLN';
     *  - packages: the enabled B2B packages in original order; disabled
     *    packages and non-array entries are skipped.
     *
     * The profile is never mutated and the export is deterministic.
     */
    public static function exportCatalogJson(array $profile): array
    {
        $enabledPackages = [];
        $packages = $profile['packages'] ?? null;
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (is_array($package) && (bool)($package['enabled'] ?? true)) {
                    $enabledPackages[] = $package;
                }
            }
        }
        return [
            'schema' => self::CATALOG_SCHEMA,
            'revision' => (int)($profile['revision'] ?? 0),
            'profile_schema' => (string)($profile['schema'] ?? self::SCHEMA),
            'domain' => 'oqlos.com',
            'currency' => 'PLN',
            'packages' => $enabledPackages,
        ];
    }

    /**
     * Pure, read-only listing of the enabled B2B packages of a page DSL profile.
     *
     * Returns a re-indexed (0-based) list of every well-formed package
     * (array with a scalar id) whose "enabled" flag is truthy; the flag
     * defaults to true when absent. Disabled, non-array and otherwise
     * malformed entries are skipped, and a profile whose "packages" member
     * is missing or not a list yields an empty list. The profile is never
     * mutated and returned payloads are identical to their stored entries.
     */
    public static function enabledPackages(array $profile): array
    {
        $packages = $profile['packages'] ?? null;
        if (!is_array($packages)) {
            return [];
        }
        $enabled = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !isset($package['id']) || !is_scalar($package['id'])) {
                continue;
            }
            if (!(bool)($package['enabled'] ?? true)) {
                continue;
            }
            $enabled[] = $package;
        }
        return $enabled;
    }

    /**
     * Pure, read-only count of the enabled B2B packages of a page DSL profile.
     *
     * Delegates to enabledPackages() and returns the integer number of
     * well-formed packages whose "enabled" flag is truthy. Disabled,
     * malformed and missing entries contribute nothing, so a profile
     * without a usable packages member yields 0. The profile is never
     * mutated.
     */
    public static function countEnabledPackages(array $profile): int
    {
        return count(self::enabledPackages($profile));
    }

    /**
     * Pure, read-only count of all well-formed B2B packages (enabled or
     * disabled) in a page DSL profile without mutating $profile.
     *
     * A package counts as well-formed when it is an array with a scalar "id".
     * Missing or non-array "packages" members and malformed entries yield 0.
     */
    public static function countAllPackages(array $profile): int
    {
        $packages = $profile['packages'] ?? null;
        if (!is_array($packages)) {
            return 0;
        }
        $count = 0;
        foreach ($packages as $package) {
            if (is_array($package) && isset($package['id']) && is_scalar($package['id'])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Pure, read-only listing of the string ids of the enabled B2B packages
     * of a page DSL profile.
     *
     * Delegates to enabledPackages() and projects every enabled package
     * onto its scalar id cast to string, preserving the catalog (profile)
     * order. Disabled and malformed entries contribute no id, so a profile
     * without a usable packages member yields an empty list. The profile
     * is never mutated.
     */
    public static function enabledPackageIds(array $profile): array
    {
        $ids = [];
        foreach (self::enabledPackages($profile) as $package) {
            $ids[] = (string)$package['id'];
        }
        return $ids;
    }

    /**
     * Pure, side-effect-free strict membership check of a package id
     * against the enabled B2B packages of a page DSL profile.
     *
     * Delegates to enabledPackageIds() and returns true exactly when $id
     * strictly equals one of the string ids yielded there; blank, unknown
     * and case-variant ids as well as defined-but-disabled packages yield
     * false. No trimming or case folding is applied and the profile is
     * never mutated.
     */
    public static function isKnownPackageId(array $profile, string $id): bool
    {
        return in_array($id, self::enabledPackageIds($profile), true);
    }

    /**
     * Path of the exclusive lock file guarding the versioned page DSL
     * state in $stateDir. Every writer (save and rollback) serializes on
     * this single lock file.
     */
    public static function stateLockPath(string $stateDir): string
    {
        return rtrim($stateDir, '/\\') . '/versions.lock';
    }

    /**
     * Path of the version journal that stores every saved page DSL
     * revision together with its SHA-256 sum.
     */
    public static function versionsPath(string $stateDir): string
    {
        return rtrim($stateDir, '/\\') . '/versions.json';
    }

    /**
     * Executes $operation while holding the exclusive state lock of
     * $stateDir (flock LOCK_EX on versions.lock).
     *
     * The whole read -> check -> write cycle of a save or a rollback
     * runs inside this one critical section, so concurrent writers
     * serialize instead of overwriting each other's revisions. The lock
     * is always released in finally - also after errors and exceptions -
     * so a failed save never blocks the next one.
     *
     * The version journal stores the e-mail address of the acting
     * administrator, so every writer keeps the state files private: the
     * lock file is chmod'd to 0600 right after it is opened, the whole
     * operation runs under umask 0177 so the temporary file and every
     * newly created state file end up 0600 even under umask 000, and
     * versions.json is chmod'd to 0600 again after the operation so an
     * existing journal with wider permissions (e.g. 0644) is re-hardened
     * by the next save or rollback. The ambient umask is restored in
     * finally.
     */
    public static function withStateLock(string $stateDir, callable $operation)
    {
        if (!is_dir($stateDir) && !@mkdir($stateDir, 0700, true) && !is_dir($stateDir)) {
            throw new \RuntimeException('cannot create state dir: ' . $stateDir);
        }
        $lockPath = self::stateLockPath($stateDir);
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open state lock: ' . $lockPath);
        }
        @chmod($lockPath, 0600);
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException('cannot acquire state lock: ' . $lockPath);
        }
        $previousUmask = umask(0177);
        try {
            $result = $operation();
            $versionsPath = self::versionsPath($stateDir);
            if (is_file($versionsPath)) {
                @chmod($versionsPath, 0600);
            }
            return $result;
        } finally {
            umask($previousUmask);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Reads and integrity-checks the version journal. MUST only be
     * called while holding the state lock. A missing journal yields an
     * empty one; a corrupt journal (invalid JSON, a malformed row or a
     * stored profile whose SHA-256 no longer matches) throws
     * RuntimeException so the failing save reports an error and never
     * rewrites the corrupted file.
     */
    private static function loadVersionsLocked(string $stateDir): array
    {
        $path = self::versionsPath($stateDir);
        if (!is_file($path)) {
            return ['schema' => self::SCHEMA, 'revisions' => []];
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data) || !isset($data['revisions']) || !is_array($data['revisions'])) {
            throw new \RuntimeException('corrupt version journal: ' . $path);
        }
        foreach ($data['revisions'] as $row) {
            if (!is_array($row) || !isset($row['revision'], $row['profile'], $row['sha256'])
                || !is_scalar($row['revision']) || !is_string($row['profile']) || !is_string($row['sha256'])) {
                throw new \RuntimeException('corrupt version journal row: ' . $path);
            }
            if (!hash_equals(hash('sha256', $row['profile']), $row['sha256'])) {
                throw new \RuntimeException('version journal checksum mismatch: ' . $path);
            }
        }
        return $data;
    }

    /**
     * Atomically persists the version journal (tmp file + rename). MUST
     * only be called while holding the state lock.
     */
    private static function storeVersionsLocked(string $stateDir, array $versions): void
    {
        $path = self::versionsPath($stateDir);
        $tmp = $path . '.tmp.' . getmypid();
        $json = json_encode($versions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($tmp, $json . "\n") === false) {
            throw new \RuntimeException('cannot write version journal: ' . $tmp);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot replace version journal: ' . $path);
        }
    }

    /**
     * Highest revision number stored in a loaded journal; 0 when the
     * journal is still empty.
     */
    private static function currentRevisionLocked(array $versions): int
    {
        $count = count($versions['revisions']);
        return $count === 0 ? 0 : (int)$versions['revisions'][$count - 1]['revision'];
    }

    /**
     * Saves one profile revision under a single exclusive state lock.
     *
     * The complete read -> optimistic check -> append -> write cycle runs
     * inside one flock section, so concurrent saves can no longer
     * overwrite each other. Returns ['status' => 200, 'revision' => N]
     * on success, ['status' => 409, 'revision' => C] when
     * $expectedRevision is stale (C is the actual current revision and
     * no new revision is created) and ['status' => 500, 'error' => ...]
     * when the journal on disk is corrupt; a corrupt journal is never
     * repaired or rewritten, so its SHA-256 stays identical.
     */
    public static function saveRevision(string $stateDir, string $profileJson, int $expectedRevision): array
    {
        try {
            return self::withStateLock($stateDir, static function () use ($stateDir, $profileJson, $expectedRevision): array {
                if (!is_array(json_decode($profileJson, true))) {
                    return ['status' => 422, 'error' => 'profile is not a JSON object'];
                }
                $versions = self::loadVersionsLocked($stateDir);
                $current = self::currentRevisionLocked($versions);
                if ($expectedRevision !== $current) {
                    return ['status' => 409, 'revision' => $current];
                }
                $next = $current + 1;
                $versions['revisions'][] = [
                    'revision' => $next,
                    'profile' => $profileJson,
                    'sha256' => hash('sha256', $profileJson),
                ];
                self::storeVersionsLocked($stateDir, $versions);
                return ['status' => 200, 'revision' => $next];
            });
        } catch (\RuntimeException $e) {
            return ['status' => 500, 'error' => $e->getMessage()];
        }
    }

    /**
     * Rolls the journal back to $targetRevision under the same exclusive
     * state lock as saveRevision(): the read -> check -> truncate ->
     * write cycle is one critical section, a stale $expectedRevision
     * yields 409 without touching the journal and a corrupt journal
     * yields 500 while staying byte-identical on disk.
     */
    public static function rollbackRevision(string $stateDir, int $targetRevision, int $expectedRevision): array
    {
        try {
            return self::withStateLock($stateDir, static function () use ($stateDir, $targetRevision, $expectedRevision): array {
                $versions = self::loadVersionsLocked($stateDir);
                $current = self::currentRevisionLocked($versions);
                if ($expectedRevision !== $current) {
                    return ['status' => 409, 'revision' => $current];
                }
                if ($targetRevision < 0 || $targetRevision > $current) {
                    return ['status' => 422, 'error' => 'target revision out of range'];
                }
                $kept = [];
                foreach ($versions['revisions'] as $row) {
                    if ((int)$row['revision'] <= $targetRevision) {
                        $kept[] = $row;
                    }
                }
                $versions['revisions'] = $kept;
                self::storeVersionsLocked($stateDir, $versions);
                return ['status' => 200, 'revision' => $targetRevision];
            });
        } catch (\RuntimeException $e) {
            return ['status' => 500, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pure, side-effect-free parser for revision query parameters.
     *
     * Accepts only the canonical decimal form of a positive revision in
     * the range 1..9999999 (no sign, no leading zero, no surrounding
     * whitespace) and returns it as int. null, empty, zero, negative,
     * leading-zero, out-of-range and every other non-numeric or
     * non-canonical input yields null; no state is read or mutated.
     */
    public static function validateRevisionParam(?string $raw): ?int
    {
        if ($raw === null || preg_match('/^[1-9][0-9]{0,6}$/D', $raw) !== 1) {
            return null;
        }
        return (int)$raw;
    }

    /**
     * Pure, read-only lookup of a revision history row by revision number.
     *
     * Scans the history rows cleanly and returns the first well-formed row
     * (array with a scalar "revision" member) whose revision, cast to int,
     * matches $revision exactly; null is returned when $revision is
     * non-positive (<= 0), when the history carries no rows, or when no
     * row matches. Malformed rows are skipped, earlier duplicates win and
     * the history array is never mutated.
     */
    public static function findRevision(array $revisions, int $revision): ?array
    {
        if ($revision <= 0) {
            return null;
        }
        foreach ($revisions as $row) {
            if (is_array($row) && isset($row['revision']) && is_scalar($row['revision']) && (int)$row['revision'] === $revision) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Pure, side-effect-free check of a theme identifier.
     *
     * Returns true exactly when $theme is the literal string 'dark' or
     * 'light'. No trimming or case folding is applied, so 'Dark',
     * ' dark', 'compact' and '' all yield false. No state is read or
     * mutated.
     */
    public static function isValidTheme(string $theme): bool
    {
        return $theme === 'dark' || $theme === 'light';
    }

    /**
     * Pure, side-effect-free count of the supported site themes.
     *
     * Returns the integer number of theme identifiers declared in the
     * THEMES constant ('dark', 'light' and 'compact'), i.e. exactly
     * count(self::THEMES). No state is read or mutated and the result
     * is deterministic across repeated calls.
     */
    public static function countSupportedThemes(): int
    {
        return count(self::THEMES);
    }

    /**
     * Pure, side-effect-free normalizer for a site domain.
     *
     * Trims surrounding whitespace, lowercases the value, strips an
     * optional URL scheme (e.g. 'https://') plus any trailing dots and
     * slashes, then validates the remaining host as a DNS name: 1-63
     * character alphanumeric-or-hyphen labels that neither start nor end
     * with a hyphen and at most 253 characters in total. Returns the
     * canonical lowercase host (e.g. 'oqlos.com'), or '' when nothing
     * remains or the host is syntactically invalid (inner spaces, paths,
     * ports, underscores, leading hyphens, ...). No state is read or
     * mutated.
     */
    public static function normalizeDomain(string $domain): string
    {
        $value = strtolower(trim($domain));
        $value = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $value, 1);
        $value = rtrim($value, './');
        if ($value === '' || strlen($value) > 253) {
            return '';
        }
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $value) !== 1) {
            return '';
        }
        return $value;
    }

    /**
     * Deterministic, side-effect-free diff between two page DSL profiles.
     *
     * Returns an array with:
     *  - changedKeys: sorted list of changed top-level profile keys
     *    (the "revision" counter is excluded from comparison);
     *  - theme: ['from' => <theme>, 'to' => <theme>] when the theme changed,
     *    null otherwise;
     *  - packages: per-package changes sorted by package id with entries
     *    shaped as ['id' => ..., 'change' => 'added'|'removed'|'enabled'|'modified'];
     *    'enabled' entries carry 'from'/'to' booleans while the remaining
     *    ones carry the surviving 'enabled' flag.
     */
    public static function diffRevisions(array $prev, array $next): array
    {
        $keys = array_unique(array_merge(array_keys($prev), array_keys($next)));
        sort($keys, SORT_STRING);
        $changedKeys = [];
        foreach ($keys as $key) {
            if ($key === 'revision') {
                continue;
            }
            if (!array_key_exists($key, $prev) || !array_key_exists($key, $next)) {
                $changedKeys[] = $key;
                continue;
            }
            if (self::diffCanonicalize($prev[$key]) !== self::diffCanonicalize($next[$key])) {
                $changedKeys[] = $key;
            }
        }

        $theme = null;
        $prevTheme = $prev['theme'] ?? null;
        $nextTheme = $next['theme'] ?? null;
        if ($prevTheme !== $nextTheme) {
            $theme = ['from' => $prevTheme, 'to' => $nextTheme];
        }

        $prevPackages = self::diffPackagesById($prev);
        $nextPackages = self::diffPackagesById($next);
        $packageChanges = [];
        $ids = array_unique(array_merge(array_keys($prevPackages), array_keys($nextPackages)));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $before = $prevPackages[$id] ?? null;
            $after = $nextPackages[$id] ?? null;
            if ($before === null) {
                $packageChanges[] = ['id' => $id, 'change' => 'added', 'enabled' => (bool)($after['enabled'] ?? true)];
                continue;
            }
            if ($after === null) {
                $packageChanges[] = ['id' => $id, 'change' => 'removed', 'enabled' => (bool)($before['enabled'] ?? true)];
                continue;
            }
            $prevEnabled = (bool)($before['enabled'] ?? true);
            $nextEnabled = (bool)($after['enabled'] ?? true);
            if ($prevEnabled !== $nextEnabled) {
                $packageChanges[] = ['id' => $id, 'change' => 'enabled', 'from' => $prevEnabled, 'to' => $nextEnabled];
                continue;
            }
            if (self::diffCanonicalize($before) !== self::diffCanonicalize($after)) {
                $packageChanges[] = ['id' => $id, 'change' => 'modified', 'enabled' => $nextEnabled];
            }
        }

        return [
            'changedKeys' => $changedKeys,
            'theme' => $theme,
            'packages' => $packageChanges,
        ];
    }

    private static function diffPackagesById(array $profile): array
    {
        $map = [];
        $packages = $profile['packages'] ?? null;
        if (!is_array($packages)) {
            return $map;
        }
        foreach ($packages as $package) {
            if (is_array($package) && isset($package['id']) && is_scalar($package['id'])) {
                $map[(string)$package['id']] = $package;
            }
        }
        return $map;
    }

    private static function diffCanonicalize($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($value !== array_values($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::diffCanonicalize($v);
            }
        }
        return $value;
    }

    /**
     * Pure, side-effect-free SHA-256 digest of a page DSL profile.
     *
     * Canonicalizes the profile exactly like diffRevisions does
     * (associative arrays sorted by key, lists keep their order), encodes
     * it as compact JSON without escaped slashes or unicode and returns
     * the lowercase hex SHA-256 of that canonical payload. The profile is
     * never mutated and canonical-equal profiles always yield the same
     * digest regardless of key order.
     */
    public static function profileDigest(array $profile): string
    {
        $canonical = self::diffCanonicalize($profile);
        $json = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return hash('sha256', $json);
    }

    /**
     * Pure, read-only count of the revisions stored in a version store.
     *
     * Delegates to listRevisions() and returns the integer number of
     * stored revision rows. Missing, empty, unreadable or malformed
     * store paths yield 0 and no file is ever created, touched or
     * rewritten while counting.
     */
    public static function countRevisions(?string $storeFile): int
    {
        return count(self::listRevisions($storeFile));
    }

    /**
     * Pure, read-only listing of revision summaries from a version store.
     *
     * Returns one row per stored revision, ordered newest-first, each shaped
     * exactly as ['revision' => int, 'schema' => string, 'theme' => ?string,
     * 'updated_at' => ?string, 'actor' => ?string, 'note' => ?string].
     *
     * Never mutates disk state: null, empty, missing or malformed store
     * paths yield an empty list and no file is ever created, touched or
     * rewritten while listing.
     */
    public static function listRevisions(?string $storeFile): array
    {
        if ($storeFile === null || $storeFile === '' || !is_file($storeFile) || !is_readable($storeFile)) {
            return [];
        }
        $raw = json_decode((string)file_get_contents($storeFile), true);
        if (!is_array($raw) || !isset($raw['versions']) || !is_array($raw['versions'])) {
            return [];
        }
        $rows = [];
        foreach ($raw['versions'] as $version) {
            if (!is_array($version)) {
                continue;
            }
            $profile = isset($version['profile']) && is_array($version['profile']) ? $version['profile'] : [];
            $sources = [$version, $profile];
            foreach (['meta', 'metadata', 'info', 'audit'] as $container) {
                if (isset($version[$container]) && is_array($version[$container])) {
                    $sources[] = $version[$container];
                }
            }
            $rows[] = [
                'revision' => (int)($version['revision'] ?? $profile['revision'] ?? 0),
                'schema' => (string)($profile['schema'] ?? $version['schema'] ?? self::SCHEMA),
                'theme' => self::revisionMetaString($sources, 'theme'),
                'updated_at' => self::revisionMetaString($sources, 'updated_at'),
                'actor' => self::revisionMetaString($sources, 'actor'),
                'note' => self::revisionMetaString($sources, 'note'),
            ];
        }
        usort($rows, static fn(array $a, array $b): int => $b['revision'] <=> $a['revision']);
        return $rows;
    }

    /**
     * Candidate store keys probed for each revision summary field, kept in
     * one place so the listing tolerates naming drift between store writers
     * without ever inferring meaning from stored values.
     */
    private static function revisionMetaCandidates(string $field): array
    {
        static $candidates = [
            'theme' => ['theme'],
            'updated_at' => ['updated_at', 'updatedAt', 'saved_at', 'savedAt', 'timestamp', 'ts', 'created_at', 'createdAt', 'datetime', 'date', 'time', 'at', 'updated', 'saved', 'when'],
            'actor' => ['actor', 'author', 'by', 'user', 'savedBy', 'saved_by', 'changedBy', 'changed_by', 'createdBy', 'created_by', 'updatedBy', 'updated_by', 'editor', 'operator', 'who'],
            'note' => ['note', 'notes', 'message', 'msg', 'comment', 'comments', 'changeNote', 'change_note', 'change', 'reason', 'memo', 'annotation', 'label', 'description', 'details', 'action', 'operation'],
        ];
        return $candidates[$field] ?? [];
    }

    private static function revisionMetaString(array $sources, string $field): ?string
    {
        foreach ($sources as $source) {
            foreach (self::revisionMetaCandidates($field) as $key) {
                if (array_key_exists($key, $source) && is_scalar($source[$key]) && (string)$source[$key] !== '') {
                    return (string)$source[$key];
                }
            }
        }
        return null;
    }

    public static function openapiDocument(array $profile): array
    {
        $document = self::openapi($profile);
        $document['paths']['/?op=packages'] = [
            'get' => [
                'summary' => 'Enabled B2B packages',
                'description' => 'Returns only enabled B2B packages from the active oqlos.com page DSL profile.',
                'operationId' => 'getPackages',
                'responses' => [
                    '200' => [
                        'description' => 'Enabled B2B packages as JSON.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['schema', 'packages'],
                                    'properties' => [
                                        'schema' => ['type' => 'string'],
                                        'packages' => [
                                            'type' => 'array',
                                            'items' => ['type' => 'object'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '304' => ['description' => 'Not modified (ETag match).'],
                ],
            ],
        ];
        $document['paths']['/?op=languages'] = [
            'get' => [
                'summary' => 'Autogrammar language registry (oqlos.language-registry/v1)',
                'description' => 'Returns the OqlOS / autogrammar/* language registry SSOT JSON with SHA-256 ETag support.',
                'operationId' => 'getLanguages',
                'responses' => [
                    '200' => [
                        'description' => 'Autogrammar language registry as JSON.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['schema', 'registryId', 'languages'],
                                    'properties' => [
                                        'schema' => ['type' => 'string'],
                                        'registryId' => ['type' => 'string'],
                                        'languages' => [
                                            'type' => 'array',
                                            'items' => ['type' => 'object'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '304' => ['description' => 'Not modified (ETag match).'],
                ],
            ],
        ];
        $document['paths']['/?op=catalog'] = [
            'get' => [
                'summary' => 'B2B catalog export (oqlos.catalog/v1)',
                'description' => 'Returns the structured oqlos.catalog/v1 JSON payload (revision, profile_schema, domain, currency, and enabled B2B packages) with SHA-256 ETag support.',
                'operationId' => 'getCatalog',
                'responses' => [
                    '200' => [
                        'description' => 'Canonical oqlos.catalog/v1 B2B catalog as JSON.',
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['schema', 'revision', 'profile_schema', 'domain', 'currency', 'packages'],
                                    'properties' => [
                                        'schema' => ['type' => 'string'],
                                        'revision' => ['type' => 'integer'],
                                        'profile_schema' => ['type' => 'string'],
                                        'domain' => ['type' => 'string'],
                                        'currency' => ['type' => 'string'],
                                        'packages' => [
                                            'type' => 'array',
                                            'items' => ['type' => 'object'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '304' => ['description' => 'Not modified (ETag match).'],
                ],
            ],
        ];
        $document['paths']['/?op=sitemap'] = [
            'get' => [
                'summary' => 'Sitemap XML',
                'description' => 'Returns the deterministic sitemap.xml (homepage plus canonical legal documents) for the active oqlos.com page DSL profile.',
                'operationId' => 'getSitemap',
                'responses' => [
                    '200' => [
                        'description' => 'Sitemap as sitemaps.org 0.9 XML.',
                        'content' => [
                            'application/xml' => [
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    '304' => ['description' => 'Not modified (ETag match).'],
                ],
            ],
        ];
        $document['paths']['/?op=legal'] = [
            'get' => [
                'summary' => 'Legal documents',
                'description' => 'Returns an allowlisted legal document (privacy, terms, sla, dpa) as safe static HTML, or document metadata (path, byte size, SHA-256) when format=json. Unknown doc names return 404.',
                'operationId' => 'getLegal',
                'parameters' => [
                    [
                        'name' => 'doc',
                        'in' => 'query',
                        'required' => true,
                        'schema' => ['type' => 'string', 'enum' => ['privacy', 'terms', 'sla', 'dpa']],
                        'description' => 'Allowlisted legal document name.',
                    ],
                    [
                        'name' => 'format',
                        'in' => 'query',
                        'required' => false,
                        'schema' => ['type' => 'string', 'enum' => ['html', 'json']],
                        'description' => 'Response format: html (default) or json metadata.',
                    ],
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Legal document as text/html or document metadata as JSON.',
                        'content' => [
                            'text/html' => [
                                'schema' => ['type' => 'string'],
                            ],
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'required' => ['doc', 'path', 'bytes', 'sha256'],
                                    'properties' => [
                                        'doc' => ['type' => 'string'],
                                        'path' => ['type' => 'string'],
                                        'bytes' => ['type' => 'integer'],
                                        'sha256' => ['type' => 'string'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    '304' => ['description' => 'Not modified (ETag match, JSON format only).'],
                    '404' => ['description' => 'Unknown legal document name.'],
                ],
            ],
        ];
        $document['paths']['/?op=summary'] = [
            'get' => [
                'summary' => 'Plain-text site summary',
                'description' => 'Returns the deterministic plain-text summary (brand domain, tagline, enabled B2B packages with prices) of the active oqlos.com page DSL profile. Sent as text/plain; charset=utf-8 with Cache-Control: public, max-age=60.',
                'operationId' => 'getSummary',
                'responses' => [
                    '200' => [
                        'description' => 'Plain-text summary of the active page DSL profile.',
                        'content' => [
                            'text/plain' => [
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        return $document;
    }

    /**
     * Deterministic sitemap.xml payload for the public site: the homepage
     * plus the canonical legal documents, rooted at the profile brand domain.
     *
     * Output is byte-stable for identical profiles (no timestamps), uses the
     * sitemaps.org 0.9 namespace, and emits the homepage first followed by
     * the legal documents in sorted order.
     */
    public static function exportSitemapXml(array $profile): string
    {
        $domain = htmlspecialchars((string)($profile['brand']['domain'] ?? 'oqlos.com'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $documents = ['dpa.html', 'privacy.html', 'sla.html', 'terms.html'];
        sort($documents, SORT_STRING);
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
            '  <url>',
            '    <loc>https://' . $domain . '/</loc>',
            '  </url>',
        ];
        foreach ($documents as $document) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>https://' . $domain . '/legal/' . $document . '</loc>';
            $lines[] = '  </url>';
        }
        $lines[] = '</urlset>';
        return implode("\n", $lines) . "\n";
    }

    public static function defaultProfile(): array
    {
        return [
            'schema' => self::SCHEMA,
            'revision' => 1,
            'theme' => 'dark',
            'brand' => [
                'name' => 'OqlOS',
                'domain' => 'oqlos.com',
                'tagline' => 'OQL / DOQL / DSLLM — automatyzacja testów sprzętu, deklaratywne aplikacje i bezpieczne wdrożenia',
                'orgUrl' => 'https://github.com/oqlos',
            ],
            'nav' => [
                ['label' => 'Ekosystem', 'href' => '#ecosystem'],
                ['label' => 'Oferta', 'href' => '#offer'],
                ['label' => 'Hardware', 'href' => '#hardware'],
                ['label' => 'Szybki start', 'href' => '#quickstart'],
                ['label' => 'Panel klienta', 'href' => 'https://user.oqlos.com/'],
                ['label' => 'GitHub', 'href' => 'https://github.com/oqlos'],
            ],
            'hero' => [
                'eyebrow' => 'Operation Query Language · Hardware & DSL Runtime',
                'title' => 'Testowanie sprzętu, deklaratywne scenariusze OQL i bezpieczne wdrożenia DSLLM',
                'lead' => 'OqlOS łączy środowisko uruchomieniowe OQL dla laboratoriów i urządzeń Raspberry Pi z silnikiem specyfikacji NL → DSL (DSLLM) oraz kanonicznym magazynem scenariuszy.',
                'primaryCta' => [
                    'label' => 'Zamów wdrożenie (user.oqlos.com)',
                    'href' => 'https://user.oqlos.com/',
                ],
                'secondaryCta' => [
                    'label' => 'Repozytorium OqlOS',
                    'href' => 'https://github.com/oqlos/oqlos',
                ],
            ],
            'packages' => self::defaultPackages(),
            'sections' => [
                [
                    'id' => 'ecosystem',
                    'title' => 'Kluczowe moduły ekosystemu',
                    'visible' => true,
                    'items' => [
                        [
                            'name' => 'oqlos/oqlos',
                            'tag' => 'Python · FastAPI',
                            'summary' => 'Rdzeń uruchomieniowy Operation Query Language do automatycznych testów sprzętu, HAL i serwera API.',
                            'href' => 'https://github.com/oqlos/oqlos',
                        ],
                        [
                            'name' => 'oqlos/dsllm',
                            'tag' => 'Python · PHP · Rust',
                            'summary' => 'Ograniczone specyfikacje wdrożeniowe NL → DSL, SVGDoc Studio i instalator Plesk z weryfikacją manifestów SHA-256.',
                            'href' => 'https://github.com/oqlos/dsllm',
                        ],
                        [
                            'name' => 'oqlos/oql-scenario',
                            'tag' => 'Python · HTTP API',
                            'summary' => 'Kanoniczne repozytorium scenariuszy OQL oraz warstwa odczytowego API współdzielona przez stanowiska laboratoryjne.',
                            'href' => 'https://github.com/oqlos/oql-scenario',
                        ],
                        [
                            'name' => 'oqlos/connect-scenario',
                            'tag' => 'HTML · Integracje',
                            'summary' => 'Warstwa łączenia scenariuszy testowych z urządzeniami pomiarowymi i interfejsami wykonawczymi.',
                            'href' => 'https://github.com/oqlos/connect-scenario',
                        ],
                    ],
                ],
                [
                    'id' => 'offer',
                    'title' => 'Oferta wdrożeniowa B2B — OqlOS i DSLLM',
                    'visible' => true,
                    'items' => [],
                ],
                [
                    'id' => 'hardware',
                    'title' => 'Sterowniki sprzętu i moduły Raspberry Pi / USB',
                    'visible' => true,
                    'items' => [
                        [
                            'name' => 'usb-adc-dfr1184',
                            'tag' => 'UART ADC 0–10 V',
                            'summary' => 'Adapter DFRobot DFR1184 0–10 V UART ADC dla Raspberry Pi 3 i OqlOS.',
                            'href' => 'https://github.com/oqlos/usb-adc-dfr1184',
                        ],
                        [
                            'name' => 'usb-adc-mcp2221',
                            'tag' => 'USB GPIO / I2C / DAC',
                            'summary' => 'Typowany sterownik MCP2221A USB GPIO/ADC/DAC/I2C dla OqlOS.',
                            'href' => 'https://github.com/oqlos/usb-adc-mcp2221',
                        ],
                        [
                            'name' => 'piadc / pimodbus / pirtc / pilcd',
                            'tag' => 'Raspberry Pi HAL',
                            'summary' => 'Moduły ADS1115 ADC, Modbus RTU (Waveshare), RTC z WatchDogiem oraz obsługa wyświetlaczy LCD.',
                            'href' => 'https://github.com/oqlos/pilcd',
                        ],
                        [
                            'name' => 'rpi-motor-tic249 / rpi-motor-DRI0050',
                            'tag' => 'Napędy i krańcówki',
                            'summary' => 'Sterowanie silnikami krokowymi Pololu Tic T249 z procedurą homing oraz sterownikami PWM/MODBUS DRI0050.',
                            'href' => 'https://github.com/oqlos/rpi-motor-tic249',
                        ],
                    ],
                ],
                [
                    'id' => 'quickstart',
                    'title' => 'Szybki start i weryfikacja',
                    'visible' => true,
                    'items' => [
                        [
                            'name' => 'Uruchomienie OqlOS',
                            'tag' => 'CLI / Serwer',
                            'summary' => 'pip install -e ".[dev]" && oqlos-server --host 127.0.0.1 --port 8202 (narzędzia: oqlctl, oqlos-events).',
                            'href' => 'https://github.com/oqlos/oqlos',
                        ],
                        [
                            'name' => 'Weryfikacja DSLLM',
                            'tag' => 'PHP 8.4 + Python',
                            'summary' => 'PYTHONPATH=core python3 -c "import dsllm; print(dsllm.__all__)" oraz bash plesk/tests/check34.sh.',
                            'href' => 'https://github.com/oqlos/dsllm',
                        ],
                    ],
                ],
                [
                    'id' => 'architecture',
                    'title' => 'Przepływ architektury OQL → Hardware → DSLLM',
                    'visible' => true,
                    'items' => [
                        [
                            'name' => '1. Scenariusz OQL',
                            'tag' => 'oql-scenario',
                            'summary' => 'Deklaratywny opis kroków testowych i progów pomiarowych wersjonowany w kanonicznym magazynie.',
                            'href' => 'https://github.com/oqlos/oql-scenario',
                        ],
                        [
                            'name' => '2. Warstwa HAL i magistrale',
                            'tag' => 'Modbus / USB / GPIO',
                            'summary' => 'Wykonanie operacji na przetwornikach ADC, przekaźnikach, napędach krokowych i zegarach RTC.',
                            'href' => 'https://github.com/oqlos/oqlos',
                        ],
                        [
                            'name' => '3. Walidacja i publikacja DSLLM',
                            'tag' => 'dsllm.oqlos-page/2',
                            'summary' => 'Deterministyczne profile z sumami SHA-256, optymistycznym blokowaniem i bezpiecznym wdrożeniem na Plesk.',
                            'href' => 'https://github.com/oqlos/dsllm',
                        ],
                    ],
                ],
            ],
        ];
    }

    public static function validate(array $profile): array
    {
        $schema = $profile['schema'] ?? null;
        if (!in_array($schema, [self::SCHEMA, self::LEGACY_SCHEMA], true)) {
            throw new \InvalidArgumentException('Invalid schema; expected ' . self::SCHEMA, 422);
        }
        $rev = $profile['revision'] ?? null;
        if (!is_int($rev) || $rev < 1) {
            throw new \InvalidArgumentException('Revision must be a positive integer.', 422);
        }
        $theme = $profile['theme'] ?? null;
        if (!is_string($theme) || (!self::isValidTheme($theme) && !in_array($theme, self::THEMES, true))) {
            throw new \InvalidArgumentException('Unsupported theme.', 422);
        }

        $brand = $profile['brand'] ?? null;
        if (!is_array($brand)) {
            throw new \InvalidArgumentException('Missing brand object.', 422);
        }
        $cleanBrand = [
            'name' => self::cleanText($brand['name'] ?? null, 80, 'brand.name'),
            'domain' => self::cleanText($brand['domain'] ?? null, 120, 'brand.domain'),
            'tagline' => self::cleanText($brand['tagline'] ?? null, 240, 'brand.tagline'),
            'orgUrl' => self::cleanUrl($brand['orgUrl'] ?? null, 'brand.orgUrl'),
        ];

        $nav = $profile['nav'] ?? null;
        if (!is_array($nav) || count($nav) > 10) {
            throw new \InvalidArgumentException('Invalid nav list.', 422);
        }
        $cleanNav = [];
        foreach ($nav as $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException('Invalid nav item.', 422);
            }
            $cleanNav[] = [
                'label' => self::cleanText($item['label'] ?? null, 60, 'nav.label'),
                'href' => self::cleanUrl($item['href'] ?? null, 'nav.href', true),
            ];
        }

        $hero = $profile['hero'] ?? null;
        if (!is_array($hero) || !is_array($hero['primaryCta'] ?? null) || !is_array($hero['secondaryCta'] ?? null)) {
            throw new \InvalidArgumentException('Invalid hero section.', 422);
        }
        $cleanHero = [
            'eyebrow' => self::cleanText($hero['eyebrow'] ?? null, 120, 'hero.eyebrow'),
            'title' => self::cleanText($hero['title'] ?? null, 200, 'hero.title'),
            'lead' => self::cleanText($hero['lead'] ?? null, 500, 'hero.lead'),
            'primaryCta' => [
                'label' => self::cleanText($hero['primaryCta']['label'] ?? null, 80, 'hero.primaryCta.label'),
                'href' => self::cleanUrl($hero['primaryCta']['href'] ?? null, 'hero.primaryCta.href'),
            ],
            'secondaryCta' => [
                'label' => self::cleanText($hero['secondaryCta']['label'] ?? null, 80, 'hero.secondaryCta.label'),
                'href' => self::cleanUrl($hero['secondaryCta']['href'] ?? null, 'hero.secondaryCta.href'),
            ],
        ];

        $rawPackages = $profile['packages'] ?? ($schema === self::LEGACY_SCHEMA ? self::defaultPackages() : null);
        if (!is_array($rawPackages) || $rawPackages === [] || count($rawPackages) > 8) {
            throw new \InvalidArgumentException('Invalid packages list.', 422);
        }
        $seenPkgIds = [];
        $cleanPackages = [];
        foreach ($rawPackages as $pkg) {
            if (!is_array($pkg)) {
                throw new \InvalidArgumentException('Invalid package entry.', 422);
            }
            $pid = $pkg['id'] ?? null;
            if (!is_string($pid) || preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $pid) !== 1 || isset($seenPkgIds[$pid])) {
                throw new \InvalidArgumentException('Invalid or duplicate package id.', 422);
            }
            $seenPkgIds[$pid] = true;
            $features = $pkg['features'] ?? null;
            if (!is_array($features) || count($features) > 10) {
                throw new \InvalidArgumentException('Invalid package features.', 422);
            }
            $cleanFeatures = [];
            foreach ($features as $feat) {
                $cleanFeatures[] = self::cleanText($feat, 160, 'package.feature');
            }
            $cleanPackages[] = [
                'id' => $pid,
                'name' => self::cleanText($pkg['name'] ?? null, 90, 'package.name'),
                'summary' => self::cleanText($pkg['summary'] ?? null, 280, 'package.summary'),
                'price' => self::cleanText($pkg['price'] ?? null, 60, 'package.price'),
                'unit' => self::cleanText($pkg['unit'] ?? null, 60, 'package.unit'),
                'featured' => (bool)($pkg['featured'] ?? false),
                'enabled' => (bool)($pkg['enabled'] ?? true),
                'quoteOnly' => (bool)($pkg['quoteOnly'] ?? false),
                'features' => $cleanFeatures,
                'ctaLabel' => self::cleanText($pkg['ctaLabel'] ?? null, 80, 'package.ctaLabel'),
                'ctaHref' => self::cleanUrl($pkg['ctaHref'] ?? null, 'package.ctaHref'),
            ];
        }

        $sections = $profile['sections'] ?? null;
        if (!is_array($sections) || count($sections) > 12) {
            throw new \InvalidArgumentException('Invalid sections list.', 422);
        }
        $seenIds = [];
        $cleanSections = [];
        foreach ($sections as $sec) {
            if (!is_array($sec)) {
                throw new \InvalidArgumentException('Invalid section entry.', 422);
            }
            $id = $sec['id'] ?? null;
            if (!is_string($id) || !in_array($id, self::SECTION_IDS, true) || isset($seenIds[$id])) {
                throw new \InvalidArgumentException('Invalid or duplicate section id.', 422);
            }
            $seenIds[$id] = true;
            $items = $sec['items'] ?? null;
            if (!is_array($items) || count($items) > 16) {
                throw new \InvalidArgumentException('Invalid section items.', 422);
            }
            $cleanItems = [];
            foreach ($items as $it) {
                if (!is_array($it)) {
                    throw new \InvalidArgumentException('Invalid card item.', 422);
                }
                $cleanItems[] = [
                    'name' => self::cleanText($it['name'] ?? null, 100, 'item.name'),
                    'tag' => self::cleanText($it['tag'] ?? null, 60, 'item.tag'),
                    'summary' => self::cleanText($it['summary'] ?? null, 360, 'item.summary'),
                    'href' => self::cleanUrl($it['href'] ?? null, 'item.href'),
                ];
            }
            $cleanSections[] = [
                'id' => $id,
                'title' => self::cleanText($sec['title'] ?? null, 140, 'section.title'),
                'visible' => (bool)($sec['visible'] ?? true),
                'items' => $cleanItems,
            ];
        }
        if ($schema === self::LEGACY_SCHEMA && !isset($seenIds['offer'])) {
            $cleanSections[] = [
                'id' => 'offer',
                'title' => 'Oferta wdrożeniowa B2B — OqlOS i DSLLM',
                'visible' => true,
                'items' => [],
            ];
        }

        return [
            'schema' => self::SCHEMA,
            'revision' => $rev,
            'theme' => $theme,
            'brand' => $cleanBrand,
            'nav' => $cleanNav,
            'hero' => $cleanHero,
            'packages' => $cleanPackages,
            'sections' => $cleanSections,
        ];
    }

    public static function propose(string $command, array $current): array
    {
        $draft = self::validate($current);
        $changes = [];
        $lines = preg_split('/\r\n|\r|\n|;/', $command) ?: [];
        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            $lower = mb_strtolower($line, 'UTF-8');

            if (preg_match('/^(?:motyw|theme)\s+(dark|ciemny|light|jasny|compact|kompaktowy)$/u', $lower, $m)) {
                $map = [
                    'dark' => 'dark',
                    'ciemny' => 'dark',
                    'light' => 'light',
                    'jasny' => 'light',
                    'compact' => 'compact',
                    'kompaktowy' => 'compact',
                ];
                $draft['theme'] = $map[$m[1]];
                $changes[] = 'theme -> ' . $draft['theme'];
                continue;
            }

            if (preg_match('/^(ukryj|hide|pokaż|pokaz|show)\s+([a-z0-9_-]+)$/u', $lower, $m)) {
                $show = in_array($m[1], ['pokaż', 'pokaz', 'show'], true);
                $target = $m[2];
                $matched = false;
                foreach ($draft['sections'] as &$sec) {
                    if ($sec['id'] === $target) {
                        $sec['visible'] = $show;
                        $matched = true;
                        $changes[] = ($show ? 'show ' : 'hide ') . $target;
                    }
                }
                unset($sec);
                if (!$matched) {
                    throw new \InvalidArgumentException('Unknown section: ' . $target, 422);
                }
                continue;
            }

            if (preg_match('/^(?:zmień|zmien)\s+cenę\s+([a-z0-9-]+)\s+na\s+(.+)$/iu', $line, $m)
                || preg_match('/^cena\s+([a-z0-9-]+)\s*:\s*(.+)$/iu', $line, $m)) {
                $pkgId = strtolower(trim($m[1]));
                $newPrice = self::cleanText($m[2], 60, 'package.price');
                $matched = false;
                foreach ($draft['packages'] as &$pkg) {
                    if ($pkg['id'] === $pkgId) {
                        $pkg['price'] = $newPrice;
                        $matched = true;
                        $changes[] = "price({$pkgId}) -> {$newPrice}";
                    }
                }
                unset($pkg);
                if (!$matched) {
                    throw new \InvalidArgumentException('Unknown package: ' . $pkgId, 422);
                }
                continue;
            }

            if (preg_match('/^(?:wyróżnij|wyroznij|feature)\s+([a-z0-9-]+)$/iu', $line, $m)) {
                $pkgId = strtolower(trim($m[1]));
                $matched = false;
                foreach ($draft['packages'] as $pkg) {
                    if ($pkg['id'] === $pkgId) {
                        $matched = true;
                    }
                }
                if (!$matched) {
                    throw new \InvalidArgumentException('Unknown package: ' . $pkgId, 422);
                }
                foreach ($draft['packages'] as &$pkg) {
                    $pkg['featured'] = ($pkg['id'] === $pkgId);
                }
                unset($pkg);
                $changes[] = 'featured -> ' . $pkgId;
                continue;
            }

            if (preg_match('/^(?:tytuł|tytul|title)\s*:\s*(.+)$/iu', $line, $m)) {
                $draft['hero']['title'] = self::cleanText($m[1], 200, 'hero.title');
                $changes[] = 'hero.title updated';
                continue;
            }

            if (preg_match('/^(?:opis|lead)\s*:\s*(.+)$/iu', $line, $m)) {
                $draft['hero']['lead'] = self::cleanText($m[1], 500, 'hero.lead');
                $changes[] = 'hero.lead updated';
                continue;
            }

            throw new \InvalidArgumentException('Unrecognized NL->DSL command: ' . $line, 422);
        }

        return [
            'profile' => self::validate($draft),
            'changes' => $changes,
        ];
    }

    public static function current(?string $storeFile = null, ?int $revision = null): array
    {
        if ($storeFile === null || !is_file($storeFile)) {
            if ($revision !== null && $revision !== 1) {
                throw new \RuntimeException('Revision not found.', 404);
            }
            return self::defaultProfile();
        }
        $db = self::readStore($storeFile);
        $versions = $db['versions'] ?? [];
        if ($versions === []) {
            if ($revision !== null && $revision !== 1) {
                throw new \RuntimeException('Revision not found.', 404);
            }
            return self::defaultProfile();
        }
        $target = $revision ?? count($versions);
        $row = $versions[$target - 1] ?? null;
        if (!is_array($row) || !isset($row['sha'], $row['profile'])) {
            throw new \RuntimeException('Revision not found.', 404);
        }
        $computed = self::profileHash($row['profile']);
        if (!hash_equals((string)$row['sha'], $computed)) {
            throw new \RuntimeException('Corrupted profile SHA-256 integrity checksum.', 500);
        }
        return self::validate($row['profile']);
    }

    public static function history(?string $storeFile = null): array
    {
        if ($storeFile === null || !is_file($storeFile)) {
            return [[
                'revision' => 1,
                'at' => gmdate('c'),
                'by' => 'system',
                'note' => 'Default profile',
                'sha' => self::profileHash(self::defaultProfile()),
            ]];
        }
        $db = self::readStore($storeFile);
        $out = [];
        foreach (($db['versions'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'revision' => (int)($row['revision'] ?? 0),
                'at' => (string)($row['at'] ?? ''),
                'by' => (string)($row['by'] ?? ''),
                'note' => (string)($row['note'] ?? ''),
                'sha' => (string)($row['sha'] ?? ''),
            ];
        }
        return array_reverse($out);
    }

    public static function saveVersion(string $storeFile, array $draft, string $actor, string $note, ?int $expectedRevision = null): array
    {
        $db = is_file($storeFile) ? self::readStore($storeFile) : ['versions' => []];
        $versions = $db['versions'] ?? [];
        if ($versions === []) {
            $base = self::defaultProfile();
            $versions[] = self::versionEntry($base, 'system', 'Initial default profile');
        }
        $latest = $versions[count($versions) - 1];
        if (!hash_equals((string)$latest['sha'], self::profileHash($latest['profile']))) {
            throw new \RuntimeException('Corrupted profile SHA-256 integrity checksum.', 500);
        }
        $currentRev = (int)$latest['profile']['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $currentRev) {
            throw new \RuntimeException('Revision conflict; another session modified the profile.', 409);
        }

        $next = self::validate($draft);
        $next['revision'] = $currentRev + 1;
        $versions[] = self::versionEntry($next, $actor, $note);
        self::writeStoreAtomic($storeFile, ['versions' => $versions]);
        return $next;
    }

    public static function rollback(string $storeFile, int $targetRevision, string $actor): array
    {
        $db = self::readStore($storeFile);
        $versions = $db['versions'] ?? [];
        if ($versions === []) {
            throw new \RuntimeException('No versions available to roll back.', 404);
        }
        $latest = $versions[count($versions) - 1];
        $currentRev = (int)$latest['profile']['revision'];
        if ($targetRevision < 1 || $targetRevision >= $currentRev) {
            throw new \InvalidArgumentException('Invalid rollback target revision.', 422);
        }
        $targetProfile = self::current($storeFile, $targetRevision);
        return self::saveVersion(
            $storeFile,
            $targetProfile,
            $actor,
            'Rollback to revision ' . $targetRevision,
            $currentRev
        );
    }

    public static function openapi(array $profile): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $profile['brand']['name'] . ' Website API',
                'version' => (string)$profile['revision'],
                'description' => $profile['brand']['tagline'],
            ],
            'servers' => [
                ['url' => 'https://' . $profile['brand']['domain']],
            ],
            'paths' => [
                '/' => [
                    'get' => [
                        'summary' => 'Render public HTML page from active DSLLM profile',
                        'responses' => [
                            '200' => ['description' => 'Rendered HTML5 document'],
                        ],
                    ],
                ],
                '/?op=config' => [
                    'get' => [
                        'summary' => 'Return active validated DSLLM JSON profile',
                        'responses' => [
                            '200' => ['description' => 'Active dsllm.oqlos-page/2 JSON'],
                        ],
                    ],
                ],
                '/?op=openapi' => [
                    'get' => [
                        'summary' => 'Return OpenAPI 3.1.0 schema',
                        'responses' => [
                            '200' => ['description' => 'OpenAPI JSON'],
                        ],
                    ],
                ],
                '/?op=healthz' => [
                    'get' => [
                        'summary' => 'Health check endpoint',
                        'responses' => [
                            '200' => ['description' => 'Service health JSON'],
                        ],
                    ],
                ],
                '/llms.txt' => [
                    'get' => [
                        'summary' => 'LLM-readable discovery index for oqlos.com and commercial portals',
                        'responses' => [
                            '200' => ['description' => 'Plain-text UTF-8 discovery guide'],
                        ],
                    ],
                ],
                '/.well-known/security.txt' => [
                    'get' => [
                        'summary' => 'RFC 9116 security contact and vulnerability disclosure policy',
                        'responses' => [
                            '200' => ['description' => 'Plain-text RFC 9116 security.txt'],
                        ],
                    ],
                ],
            ],
            'x-oqlos-services' => [
                'llms_txt' => 'https://oqlos.com/llms.txt',
                'security_txt' => 'https://oqlos.com/.well-known/security.txt',
                'language_registry' => 'https://oqlos.com/?op=languages',
                'user_portal' => 'https://user.oqlos.com/',
                'user_healthz' => 'https://user.oqlos.com/api.php?op=healthz',
                'pay_channel' => 'https://pay.oqlos.com/',
                'pay_healthz' => 'https://pay.oqlos.com/api.php?op=healthz',
                'admin_studio' => 'https://admin.oqlos.com/',
                'config_api' => 'https://api.oqlos.com/',
                'config_api_healthz' => 'https://api.oqlos.com/healthz',
                'company_router_providers' => 'https://api.prototypowanie.pl/api.php?op=company/providers',
            ],
        ];
    }

    private static function cleanText(mixed $val, int $maxLen, string $field): string
    {
        if (!is_string($val)) {
            throw new \InvalidArgumentException($field . ' must be a string.', 422);
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $val) ?? '');
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > $maxLen) {
            throw new \InvalidArgumentException($field . ' length out of bounds.', 422);
        }
        return $trimmed;
    }

    private static function cleanUrl(mixed $val, string $field, bool $allowFragment = false): string
    {
        if (!is_string($val)) {
            throw new \InvalidArgumentException($field . ' must be a string.', 422);
        }
        $url = trim($val);
        if ($allowFragment && preg_match('/^#[a-z0-9_-]{1,60}$/', $url) === 1) {
            return $url;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        if (preg_match('~^https://[a-z0-9.-]+(?::\d{1,5})?(?:/[^\s<>"\']*)?$~i', $url) === 1) {
            return $url;
        }
        throw new \InvalidArgumentException($field . ' must be an https:// URL or safe local path.', 422);
    }

    private static function profileHash(array $profile): string
    {
        $encoded = json_encode($profile, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return hash('sha256', $encoded);
    }

    private static function versionEntry(array $profile, string $actor, string $note): array
    {
        return [
            'revision' => $profile['revision'],
            'at' => gmdate('c'),
            'by' => $actor,
            'note' => $note,
            'sha' => self::profileHash($profile),
            'profile' => $profile,
        ];
    }

    private static function readStore(string $storeFile): array
    {
        $raw = file_get_contents($storeFile);
        if ($raw === false) {
            throw new \RuntimeException('Unable to read version store.', 500);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid JSON in version store.', 500);
        }
        return $decoded;
    }

    private static function writeStoreAtomic(string $storeFile, array $data): void
    {
        $dir = dirname($storeFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create private store directory.', 500);
        }
        $tmp = $storeFile . '.tmp.' . bin2hex(random_bytes(6));
        $payload = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($tmp, $payload, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write temporary store file.', 500);
        }
        if (!rename($tmp, $storeFile)) {
            @unlink($tmp);
            throw new \RuntimeException('Failed to atomically replace store file.', 500);
        }
    }

    public static function formatCompactPln(int $netMinor, bool $quoteOnly = false): string
    {
        if ($quoteOnly) {
            return 'Indywidualnie';
        }
        if ($netMinor % 100 === 0) {
            return number_format((int)($netMinor / 100), 0, '.', ' ') . ' PLN';
        }
        return number_format($netMinor / 100, 2, ',', ' ') . ' PLN';
    }

    /**
     * Overlay live central pricing from api.prototypowanie.pl onto enabled OqlOS packages.
     * Falls back silently to the local DSL profile when offline or disabled.
     */
    public static function overlayLiveOffers(array $profile, ?string $apiBase = null): array
    {
        $base = rtrim($apiBase ?? (string)(getenv('PROTOTYPOWANIE_OFFERS_API_URL') ?: 'https://api.prototypowanie.pl'), '/');
        if ($base === '' || getenv('OQLOS_DISABLE_LIVE_OFFERS') === '1' || !extension_loaded('curl')) {
            return $profile;
        }
        $target = $base . '/api.php?op=offers/channel&channel=pay-oqlos-com';
        $parts = parse_url($target);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            return $profile;
        }
        $ch = curl_init($target);
        if ($ch === false) {
            return $profile;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code !== 200 || !is_string($resp)) {
            return $profile;
        }
        $decoded = json_decode($resp, true);
        $plans = is_array($decoded['channel']['plans'] ?? null) ? $decoded['channel']['plans'] : [];
        if ($plans === []) {
            return $profile;
        }
        $byId = [];
        foreach ($plans as $p) {
            if (is_array($p) && !empty($p['id']) && (!array_key_exists('active', $p) || !empty($p['active']))) {
                $byId[(string)$p['id']] = $p;
            }
        }
        if ($byId === [] || !is_array($profile['packages'] ?? null)) {
            return $profile;
        }
        foreach ($profile['packages'] as $i => $pkg) {
            if (!is_array($pkg)) {
                continue;
            }
            $pid = (string)($pkg['id'] ?? '');
            if ($pid !== '' && isset($byId[$pid])) {
                $live = $byId[$pid];
                $profile['packages'][$i]['price'] = self::formatCompactPln((int)($live['net_minor'] ?? 0), !empty($live['quote_only']));
                $profile['packages'][$i]['quoteOnly'] = !empty($live['quote_only']);
            }
        }
        return $profile;
    }
}
