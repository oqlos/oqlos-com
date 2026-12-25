<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Site;

/** Small HTTP rules shared by the site, the API and the admin panel. */
final class OqlosHttp
{
    /** True when If-None-Match names this ETag: alone, on any position of a list, with W/, or as *. */
    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            if (in_array(trim($candidate), [$etag, 'W/' . $etag], true)) {
                return true;
            }
        }
        return false;
    }

    /** The methods described in OpenAPI paths for one address, e.g. "GET, HEAD, PUT", or "" for an unknown address. */
    public static function allowedMethods(array $paths, string $path): string
    {
        $found = [];
        foreach ($paths as $template => $operations) {
            if (preg_match('#^' . preg_replace('#\{[^}]+\}#', '[^/]+', $template) . '$#D', $path) === 1) {
                $found += array_change_key_case($operations, CASE_UPPER);
            }
        }
        if (isset($found['GET'])) {
            $found['HEAD'] = true; // answered like GET, without the content
        }
        return implode(', ', array_values(array_intersect(['GET', 'HEAD', 'POST', 'PUT', 'DELETE'], array_keys($found))));
    }

    /** The HTTP status of an exception; an error without an HTTP code is a 500. */
    public static function statusOf(\Throwable $e): int
    {
        $code = $e->getCode();
        return is_int($code) && $code >= 400 && $code < 600 ? $code : 500;
    }

    /**
     * Writes the details of a server error to the server log and returns the identifier shown to the client.
     * The call stack is left out, because it can hold the start of a token.
     */
    public static function logError(\Throwable $e, string $service): string
    {
        $id = 'err_' . bin2hex(random_bytes(8));
        for ($text = '', $x = $e; $x !== null; $x = $x->getPrevious()) {
            $text .= ' | ' . $x::class . ': ' . $x->getMessage() . ' in ' . $x->getFile() . ':' . $x->getLine();
        }
        error_log("[{$service}] {$id}" . str_replace(["\r", "\n"], ' ', $text));
        return $id;
    }
}
