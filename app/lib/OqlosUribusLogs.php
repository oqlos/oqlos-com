<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/**
 * Bounded, redacting, idempotent store for device URI Bus log envelopes (`uritime.uribus/v1`).
 *
 * Designed for direct HTTPS uploads from field devices (e.g. Elecrow ESP32-S3) when no local
 * host PC is available. Enforces strict bounds, secret redaction, atomic writes, and retention.
 */
final class OqlosUribusLogs
{
    public const SCHEMA = 'uritime.uribus/v1';
    public const MAX_REQUEST_BYTES = 65536;
    public const MAX_LINES = 200;
    public const MAX_LINE_BYTES = 512;
    /** The values ?status= may ask about: the same set the ingest accepts for a log envelope. */
    public const STATUSES = ['succeeded', 'failed', 'blocked', 'canceled'];
    // The two bounds of the store stand together: the whole store and one device (actor).
    public const MAX_STORED_FILES = 200;
    public const MAX_STORED_FILES_PER_ACTOR = 100;

    private const PASSWORD_KEY = '(?:wifi_pass|password|passwd|passphrase|pass|pwd|psk|hasło|haslo)';
    private const SECRET_KEY = '(?:' . self::PASSWORD_KEY . '|token|secret|(?:api|private|access)[_-]?key)';
    private const REDACTIONS = [
        '/(Bearer\s+|Authorization["\']?\s*[=:]\s*["\']?Basic\s+)[A-Za-z0-9._~+\/=-]{6,}/iu' => '$1[REDACTED]',
        '/sk-(?:or-v1-|live-|ant-)?[A-Za-z0-9_-]{8,}/iu' => '[REDACTED]',
        '/(?:gh[oprsu]_|github_pat_|glpat-|xox[abprs]-|oq[dr]_|pa_at_)[A-Za-z0-9_-]{10,}/u' => '[REDACTED]',
        '/eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}(?:\.[A-Za-z0-9_-]*)?/u' => '[REDACTED]',
        '/(\?t=)[A-Za-z0-9]{4,}/iu' => '$1[REDACTED]',
        '#(://[^\s/:@]*:)[^\s/@]+@#u' => '$1[REDACTED]@',
        '/(;P:)(?:\\\\.|[^;\\\\])*+(;|$)/iu' => '$1[REDACTED]$2',
        // Quoted value, also in JSON: up to its closing quote, or to the end when the line was cut.
        '/(' . self::SECRET_KEY . '["\']?\s*[=:]\s*)"(?:[^"\\\\]|\\\\.)*+(?:"|\\\\?$)/iu' => '$1"[REDACTED]"',
        '/(' . self::SECRET_KEY . '["\']?\s*[=:]\s*)\'(?:[^\'\\\\]|\\\\.)*+(?:\'|\\\\?$)/iu' => "$1'[REDACTED]'",
        // JSON inside a JSON string: \"password\":\"value\"
        '/(' . self::SECRET_KEY . '\\\\+"\s*:\s*\\\\+").*?(\\\\+"|$)/iu' => '$1[REDACTED]$2',
        // A password without quotes may contain spaces: it ends before the next "name=" or a separator.
        '/(' . self::PASSWORD_KEY . '["\']?\s*[=:]\s*)(?!["\']?\[REDACTED\])[^\s,;&}]++(?:\s++(?![\w.-]+\s*[=:])[^\s,;&}]++)*/iu' => '$1[REDACTED]',
        '/(' . self::SECRET_KEY . '["\']?\s*[=:]\s*)(?!["\']?\[REDACTED\])[^\s,;&}]+/iu' => '$1[REDACTED]',
    ];

    public static function loadPrivateEnv(string $privateDir): array
    {
        $path = rtrim($privateDir, '/') . '/uribus.env';
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $values = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#' || !str_contains($trimmed, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $trimmed, 2));
            if (strlen($v) >= 2 && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
                $v = substr($v, 1, -1);
            }
            if ($k !== '') {
                $values[$k] = $v;
            }
        }
        return $values;
    }

    /** @return array{0: string, 1: bool, 2: bool} the stored line, whether it changed, whether the MAX_LINE_BYTES cut shortened it */
    public static function redactLine(string $line): array
    {
        $original = $line;
        $clean = str_replace(["\r", "\0"], '', mb_scrub($line, 'UTF-8'));
        foreach (self::REDACTIONS as $pattern => $replacement) {
            $next = preg_replace($pattern, $replacement, $clean);
            if ($next === null) {
                return ['[REDACTED]', true, false]; // a line that could not be checked is not stored
            }
            $clean = $next;
        }
        $cut = self::cut($clean, self::MAX_LINE_BYTES);
        return [$cut, $cut !== $original, $cut !== $clean];
    }

    /** Shorten to a byte limit without splitting a UTF-8 character. */
    private static function cut(string $text, int $bytes): string
    {
        return mb_strcut(mb_scrub($text, 'UTF-8'), 0, $bytes, 'UTF-8');
    }

    /**
     * A log sent with a device token carries the actor of that token:
     * a missing or empty actor is completed, any other value is refused with 422.
     * Other credentials (shared ingest token, API token, PersonAuth) keep the payload actor.
     */
    public static function bindDeviceActor(array $payload, string $authActor): array
    {
        if (!str_starts_with($authActor, 'device:')) {
            return $payload;
        }
        $given = trim((string)($payload['actor'] ?? ''));
        if ($given === '') {
            $payload['actor'] = $authActor;
        } elseif ($given !== $authActor) {
            throw new \InvalidArgumentException('Pole actor musi być puste albo zgodne z tokenem urządzenia (' . $authActor . ').', 422);
        }
        return $payload;
    }

    public static function validateActor(string $actor): string
    {
        $a = trim($actor);
        if (preg_match('/^[a-z][a-z0-9-]*:[A-Za-z0-9_.:-]{1,80}$/', $a) !== 1) {
            throw new \InvalidArgumentException('Nieprawidłowy format actor (oczekiwany typ:id).', 422);
        }
        return $a;
    }

    public static function validateUri(string $uri): string
    {
        $u = trim($uri);
        if ($u === '') {
            return 'proc://uribus/logs/ingest';
        }
        if (preg_match('#^proc://uribus/[a-z][a-z0-9/_-]{0,80}$#', $u) !== 1) {
            throw new \InvalidArgumentException('Nieprawidłowy format URI Bus.', 422);
        }
        return $u;
    }

    public static function validateEventId(string $id): string
    {
        $trimmed = trim($id);
        if (preg_match('/^uribus-log-[0-9a-f]{16}$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException('Nieprawidłowy identyfikator log_event_id.', 400);
        }
        return $trimmed;
    }

    private static function ensureDir(string $storeDir): void
    {
        if (!is_dir($storeDir) && !@mkdir($storeDir, 0700, true) && !is_dir($storeDir)) {
            // Also a file in place of the directory; the message never carries the path.
            throw new \RuntimeException('Nie można utworzyć katalogu logów URI Bus.', 507);
        }
    }

    private static function pruneOld(string $storeDir): void
    {
        $files = glob(rtrim($storeDir, '/') . '/uribus-log-*.json') ?: [];
        // Up to the smaller bound neither the whole store nor one device can be over its limit.
        if (count($files) <= min(self::MAX_STORED_FILES, self::MAX_STORED_FILES_PER_ACTOR)) {
            return;
        }
        clearstatcache();
        $byActor = [];
        foreach ($files as $file) {
            $data = json_decode((string)@file_get_contents($file), true);
            $env = is_array($data) ? (isset($data['envelope']) && is_array($data['envelope']) ? $data['envelope'] : $data) : [];
            $actor = is_string($env['actor'] ?? null) ? $env['actor'] : '';
            $byActor[$actor][] = $file;
        }
        // The oldest entry goes first: by the write time and, at equal times, by the name,
        // so the choice stays stable when many files share one second.
        $oldestFirst = static function (string $a, string $b): int {
            return [(filemtime($a) ?: 0), basename($a)] <=> [(filemtime($b) ?: 0), basename($b)];
        };
        $total = 0;
        foreach ($byActor as $actor => $group) {
            usort($group, $oldestFirst);
            // A device keeps its newest entries, so one device never pushes out the log of another.
            $excess = count($group) - self::MAX_STORED_FILES_PER_ACTOR;
            for ($i = 0; $i < $excess; $i++) {
                @unlink($group[$i]);
            }
            if ($excess > 0) {
                $group = array_slice($group, $excess);
            }
            $byActor[$actor] = $group;
            $total += count($group);
        }
        // Above the total bound the oldest entry of the device with the most entries goes first.
        while ($total > self::MAX_STORED_FILES) {
            $fullest = null;
            foreach ($byActor as $actor => $group) {
                if ($group === []) {
                    continue;
                }
                if ($fullest === null) {
                    $fullest = $actor;
                    continue;
                }
                $best = $byActor[$fullest];
                if (count($group) > count($best)
                    || (count($group) === count($best) && $oldestFirst($group[0], $best[0]) < 0)) {
                    $fullest = $actor;
                }
            }
            if ($fullest === null) {
                break;
            }
            @unlink((string)array_shift($byActor[$fullest]));
            $total--;
        }
    }

    public static function ingest(string $storeDir, array $payload, string $authActor): array
    {
        // With a device token the actor is bound to the token before the store is touched,
        // so a spoofed actor is refused with 422 and writes no new file.
        $payload = self::bindDeviceActor($payload, $authActor);
        self::ensureDir($storeDir);
        // Finding a free identifier and writing under it belong together.
        $lock = @fopen(rtrim($storeDir, '/') . '/.lock', 'c');
        if ($lock === false) {
            // A read-only directory or a full disk is a storage error, not a busy store.
            throw new \RuntimeException('Nie można zapisać logu URI Bus (katalog nie jest zapisywalny).', 507);
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new \RuntimeException('Nie można zablokować magazynu logów URI Bus.', 503);
        }
        try {
            return self::store($storeDir, $payload, $authActor);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * One page of log envelopes, newest first, in the fixed order of (received_at, log_event_id),
     * so entries written in one second keep one order. since (ISO 8601) and status narrow the
     * set before paging. cursor is the opaque position after the last entry given out: an entry
     * stored between two pages is newer than the cursor, so it is neither repeated nor does it
     * move an older entry. The optional filter decides what the reader may see; it can only
     * remove entries, never add or reorder them, so a cursor obtained by another reader moves
     * the walk but shows nothing foreign. nextCursor is null after the last page; a wrong value
     * of since, status or cursor is refused with 422.
     */
    public static function listPage(
        string $storeDir,
        int $limit,
        string $since = '',
        string $status = '',
        string $cursor = '',
        ?callable $filter = null,
        ?string &$nextCursor = null
    ): array {
        $nextCursor = null;
        $limit = max(1, $limit);
        $sinceTs = null;
        if ($since !== '') {
            $looksLikeIso = preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $since) === 1;
            if (!$looksLikeIso || ($sinceTs = strtotime($since)) === false) {
                throw new \InvalidArgumentException('Nieprawidłowy parametr since (oczekiwana data i czas ISO 8601).', 422);
            }
        }
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Nieprawidłowy parametr status (oczekiwany jeden z: ' . implode(', ', self::STATUSES) . ').', 422);
        }
        $cursorTs = null;
        $cursorId = '';
        if ($cursor !== '') {
            if (preg_match('/^([0-9]{1,12})\.([0-9a-f]{16})$/D', $cursor, $cm) !== 1) {
                throw new \InvalidArgumentException('Nieprawidłowy parametr cursor.', 422);
            }
            $cursorTs = (int)$cm[1];
            $cursorId = 'uribus-log-' . $cm[2];
        }
        $entries = [];
        foreach (glob(rtrim($storeDir, '/') . '/uribus-log-*.json') ?: [] as $file) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            $env = isset($data['envelope']) && is_array($data['envelope']) ? $data['envelope'] : $data;
            $id = (string)($env['log_event_id'] ?? basename($file, '.json'));
            if (preg_match('/^uribus-log-[0-9a-f]{16}$/', $id) !== 1) {
                continue;
            }
            $raw = $env['result']['received_at'] ?? null;
            $ts = is_int($raw) ? $raw : (is_string($raw) && $raw !== '' ? strtotime($raw) : false);
            if ($ts === false) {
                $ts = @filemtime($file) ?: 0;
            }
            $entries[] = ['ts' => $ts, 'id' => $id, 'env' => $env];
        }
        // Newest first; entries from one second keep the fixed order of their identifiers.
        usort($entries, static function (array $a, array $b): int {
            return [$b['ts'], $b['id']] <=> [$a['ts'], $a['id']];
        });
        $items = [];
        $lastPosition = null;
        foreach ($entries as $entry) {
            if ($sinceTs !== null && $entry['ts'] < $sinceTs) {
                continue;
            }
            if ($status !== '' && (string)($entry['env']['status'] ?? '') !== $status) {
                continue;
            }
            if ($cursorTs !== null
                && ($entry['ts'] > $cursorTs || ($entry['ts'] === $cursorTs && strcmp($entry['id'], $cursorId) >= 0))) {
                continue;
            }
            if ($filter !== null && !$filter($entry['env'])) {
                continue;
            }
            if (count($items) >= $limit) {
                // One more readable entry exists: the next page starts after the last given out.
                $nextCursor = $lastPosition;
                break;
            }
            $items[] = $entry['env'];
            $lastPosition = $entry['ts'] . '.' . substr($entry['id'], 11);
        }
        return $items;
    }

    private static function store(string $storeDir, array $payload, string $authActor): array
    {
        $actor = self::validateActor((string)($payload['actor'] ?? 'device:unknown'));
        $node = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string)($payload['node'] ?? 'unknown')) ?? 'unknown', 0, 64);
        if ($node === '') {
            $node = 'unknown';
        }
        $uri = self::validateUri((string)($payload['uri'] ?? 'proc://uribus/logs/ingest'));
        $subject = self::cut(trim((string)($payload['subject'] ?? 'urt.oqlos.device.logs')), 200);
        if ($subject === '') {
            $subject = 'urt.oqlos.device.logs';
        }
        $tenant = substr(preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($payload['tenant'] ?? 'default')) ?? 'default', 0, 64);
        if ($tenant === '') {
            $tenant = 'default';
        }
        $status = (string)($payload['status'] ?? 'succeeded');
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'succeeded';
        }

        $rawCmdId = strtolower(trim((string)($payload['command_id'] ?? '')));
        $commandId = (preg_match('/^[0-9a-f]{32}$/', $rawCmdId) === 1) ? $rawCmdId : bin2hex(random_bytes(16));
        // The second identifier serves another sender, or another command with the same beginning.
        $free = null;
        foreach ([$commandId, hash('sha256', $authActor . "\n" . $actor . "\n" . $commandId)] as $source) {
            $short = substr($source, 0, 16);
            $target = rtrim($storeDir, '/') . '/uribus-log-' . $short . '.json';
            $existing = is_file($target) ? json_decode((string)file_get_contents($target), true) : null;
            if (!is_array($existing)) {
                $free ??= $short;
                continue;
            }
            $env = isset($existing['envelope']) && is_array($existing['envelope']) ? $existing['envelope'] : $existing;
            if (($env['command_id'] ?? '') === $commandId && ($env['actor'] ?? '') === $actor
                && ($env['result']['ingest_auth'] ?? '') === $authActor) {
                $env['replayed'] = true;
                // Entries stored before these counters existed report zeros.
                if (isset($env['result']) && is_array($env['result'])) {
                    $env['result'] += ['dropped_lines' => 0, 'truncated_lines' => 0];
                }
                return $env;
            }
        }
        if ($free === null) {
            throw new \RuntimeException('Identyfikator command_id jest już zajęty.', 409);
        }
        $planEventId = 'uribus-plan-' . $free;
        $logEventId = 'uribus-log-' . $free;
        $target = rtrim($storeDir, '/') . '/' . $logEventId . '.json';

        $rawLogs = $payload['logs'] ?? [];
        if (!is_array($rawLogs)) {
            throw new \InvalidArgumentException('Pole logs musi być tablicą ciągów.', 422);
        }
        $cleanLogs = [];
        $redactedCount = 0;
        $truncatedCount = 0;
        $droppedCount = max(0, count($rawLogs) - self::MAX_LINES);
        foreach (array_slice(array_values($rawLogs), 0, self::MAX_LINES) as $entry) {
            if (is_array($entry)) {
                $text = (string)json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                $text = (string)$entry;
            }
            [$safe, $wasRedacted, $wasTruncated] = self::redactLine($text);
            if ($wasRedacted) {
                $redactedCount++;
            }
            if ($wasTruncated) {
                $truncatedCount++;
            }
            $cleanLogs[] = $safe;
        }

        $meta = [];
        if (isset($payload['meta']) && is_array($payload['meta'])) {
            foreach (['fw', 'mac', 'sku', 'board', 'ip', 'rst', 'heap_free', 'psram_free', 'wifi_rssi', 'uptime_s', 'reason'] as $mk) {
                if (array_key_exists($mk, $payload['meta'])) {
                    $mv = $payload['meta'][$mk];
                    if (is_int($mv) || is_float($mv) || is_bool($mv)) {
                        $meta[$mk] = $mv;
                    } elseif (is_string($mv)) {
                        [$safeVal] = self::redactLine($mv);
                        $meta[$mk] = self::cut($safeVal, 96);
                    }
                }
            }
        }

        $receivedAt = gmdate('c');
        $logsJson = json_encode($cleanLogs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $sha256 = hash('sha256', $logsJson);
        $bytes = strlen($logsJson);

        $envelope = [
            'schema' => self::SCHEMA,
            'ok' => true,
            'actor' => $actor,
            'node' => $node,
            'command_id' => $commandId,
            'plan_event_id' => $planEventId,
            'log_event_id' => $logEventId,
            'replayed' => false,
            'status' => $status,
            'subject' => $subject,
            'tenant' => $tenant,
            'uri' => $uri,
            'result' => [
                'accepted_lines' => count($cleanLogs),
                'dropped_lines' => $droppedCount,
                'redacted_lines' => $redactedCount,
                'truncated_lines' => $truncatedCount,
                'stored_sha256' => $sha256,
                'bytes' => $bytes,
                'received_at' => $receivedAt,
                'ingest_auth' => $authActor,
                'meta' => $meta,
            ],
        ];

        $record = [
            'envelope' => $envelope,
            'logs' => $cleanLogs,
        ];
        // The encoding, the number of written bytes and the rename are checked:
        // a full disk answers 507 instead of success and leaves no empty or temporary file.
        $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new \RuntimeException('Nie można zakodować logu URI Bus.', 507);
        }
        $tmp = $target . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== strlen($encoded)) {
            @unlink($tmp);
            throw new \RuntimeException('Nie można zapisać logu URI Bus (brak miejsca na dysku?).', 507);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('Nie można zapisać logu URI Bus (brak miejsca na dysku?).', 507);
        }
        self::pruneOld($storeDir);
        return $envelope;
    }

    public static function listEnvelopes(string $storeDir, int $limit = 25): array
    {
        if (!is_dir($storeDir)) {
            return [];
        }
        $files = glob(rtrim($storeDir, '/') . '/uribus-log-*.json') ?: [];
        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
        $items = [];
        foreach (array_slice($files, 0, max(1, min(self::MAX_STORED_FILES, $limit))) as $file) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded) && isset($decoded['envelope']) && is_array($decoded['envelope'])) {
                $items[] = $decoded['envelope'];
            }
        }
        return $items;
    }

    public static function getRecord(string $storeDir, string $logEventId): array
    {
        $safeId = self::validateEventId($logEventId);
        $path = rtrim($storeDir, '/') . '/' . $safeId . '.json';
        if (!is_file($path)) {
            throw new \RuntimeException('Nie znaleziono wpisu logów URI Bus.', 404);
        }
        $decoded = json_decode((string)file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Uszkodzony wpis logów URI Bus.', 500);
        }
        // Entries stored before a rule was added are masked when read.
        foreach (is_array($decoded['logs'] ?? null) ? $decoded['logs'] : [] as $i => $line) {
            $decoded['logs'][$i] = self::redactLine((string)$line)[0];
        }
        return $decoded;
    }
}
