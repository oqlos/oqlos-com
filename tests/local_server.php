<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

/**
 * A free local port for `php -S`, or null where connections are forbidden (Koru's sandbox).
 * What was not checked is printed. In CI a missing network is an error, never a pass.
 */
function localPort(string $part): ?int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($sock === false) {
        if ((string)getenv('CI') !== '') {
            throw new RuntimeException("No local connections in CI, cannot check: {$part} ({$error})");
        }
        // Not echo: printed text counts as sent headers, and a later session_start() in the same test would fail.
        fwrite(STDERR, "NOT CHECKED here, no local connections: {$part}\n");
        return null;
    }
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    return $port;
}

/**
 * Stops a server started with proc_open also when a check ends the test early.
 * Start it with "exec" or as an array: otherwise only its shell is stopped and the server stays.
 */
function stopServerAtExit(mixed $proc): void
{
    register_shutdown_function(static function () use ($proc): void {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    });
}
