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
        echo "NOT CHECKED here, no local connections: {$part}\n";
        return null;
    }
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    return $port;
}
