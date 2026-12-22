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
    public const MAX_STORED_FILES = 100;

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

    public static function redactLine(string $line): array
    {
        $original = $line;
        $clean = str_replace(["\r", "\0"], '', $line);
        $clean = preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/=-]{6,}/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/(sk-(?:or-v1-|live-|ant-)?[A-Za-z0-9_-]{8,})/i', '[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/(\?t=)[A-Za-z0-9]{4,}/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/((?:wifi_pass|password|pass|token|secret)\s*[=:]\s*["\']?)([^"\'\s,;&}]{1,})/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/(;P:)([^;]*)(;)/i', '$1[REDACTED]$3', $clean) ?? $clean;
        if (strlen($clean) > self::MAX_LINE_BYTES) {
            $clean = substr($clean, 0, self::MAX_LINE_BYTES);
        }
        return [$clean, $clean !== $original];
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
            throw new \RuntimeException('Nie można utworzyć katalogu logów URI Bus.', 500);
        }
    }

    private static function pruneOld(string $storeDir): void
    {
        $files = glob(rtrim($storeDir, '/') . '/uribus-log-*.json') ?: [];
        if (count($files) <= self::MAX_STORED_FILES) {
            return;
        }
        usort($files, static fn (string $a, string $b): int => (filemtime($a) ?: 0) <=> (filemtime($b) ?: 0));
        $excess = count($files) - self::MAX_STORED_FILES;
        for ($i = 0; $i < $excess; $i++) {
            @unlink($files[$i]);
        }
    }

    public static function ingest(string $storeDir, array $payload, string $authActor): array
    {
        self::ensureDir($storeDir);
        $actor = self::validateActor((string)($payload['actor'] ?? 'device:unknown'));
        $node = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string)($payload['node'] ?? 'unknown')) ?? 'unknown', 0, 64);
        if ($node === '') {
            $node = 'unknown';
        }
        $uri = self::validateUri((string)($payload['uri'] ?? 'proc://uribus/logs/ingest'));
        $subject = substr(trim((string)($payload['subject'] ?? 'urt.oqlos.device.logs')), 0, 200);
        if ($subject === '') {
            $subject = 'urt.oqlos.device.logs';
        }
        $tenant = substr(preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($payload['tenant'] ?? 'default')) ?? 'default', 0, 64);
        if ($tenant === '') {
            $tenant = 'default';
        }
        $status = (string)($payload['status'] ?? 'succeeded');
        if (!in_array($status, ['succeeded', 'failed', 'blocked', 'canceled'], true)) {
            $status = 'succeeded';
        }

        $rawCmdId = strtolower(trim((string)($payload['command_id'] ?? '')));
        $commandId = (preg_match('/^[0-9a-f]{32}$/', $rawCmdId) === 1) ? $rawCmdId : bin2hex(random_bytes(16));
        $short = substr($commandId, 0, 16);
        $planEventId = 'uribus-plan-' . $short;
        $logEventId = 'uribus-log-' . $short;
        $target = rtrim($storeDir, '/') . '/' . $logEventId . '.json';

        if (is_file($target)) {
            $existingRaw = (string)file_get_contents($target);
            $existing = json_decode($existingRaw, true);
            if (is_array($existing)) {
                $env = isset($existing['envelope']) && is_array($existing['envelope']) ? $existing['envelope'] : $existing;
                $env['replayed'] = true;
                return $env;
            }
        }

        $rawLogs = $payload['logs'] ?? [];
        if (!is_array($rawLogs)) {
            throw new \InvalidArgumentException('Pole logs musi być tablicą ciągów.', 422);
        }
        $cleanLogs = [];
        $redactedCount = 0;
        foreach (array_slice(array_values($rawLogs), 0, self::MAX_LINES) as $entry) {
            if (is_array($entry)) {
                $text = (string)json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                $text = (string)$entry;
            }
            [$safe, $wasRedacted] = self::redactLine($text);
            if ($wasRedacted) {
                $redactedCount++;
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
                        $meta[$mk] = substr($safeVal, 0, 96);
                    }
                }
            }
        }

        $receivedAt = gmdate('c');
        $logsJson = (string)json_encode($cleanLogs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
                'redacted_lines' => $redactedCount,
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
        $encoded = (string)json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tmp = $target . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, $encoded, LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $target);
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
        foreach (array_slice($files, 0, max(1, min(100, $limit))) as $file) {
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
        return $decoded;
    }
}
