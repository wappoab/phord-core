<?php

namespace Phord\Worker;

/**
 * Builds the CGI-style `$_SERVER` array for a worker-mode request from the JSON
 * request header Elixir's `Phord.Backend.Worker` sends ({method, uri, headers,
 * server}). Framework-agnostic: the Laravel adapter passes the result to
 * `Request::create()`.
 *
 *   * every request header becomes `HTTP_<NAME>` (plus `CONTENT_TYPE` /
 *     `CONTENT_LENGTH`, which CGI exposes without the prefix);
 *   * the `server` map carries the connection facts headers can't:
 *     `REMOTE_ADDR` / `REMOTE_PORT` (the TCP peer of Phord's listener),
 *     `SERVER_PORT`, and `HTTPS` for a TLS listener — the same keys the FPM
 *     backend sends as FastCGI params. Without them Symfony defaults
 *     `REMOTE_ADDR` to 127.0.0.1 and `$request->ip()` is always loopback.
 *
 * Only those four keys are taken from `server`, so the header can't smuggle in
 * other `$_SERVER` entries.
 */
final class ServerParams
{
    /** Keys accepted from the header's `server` map. */
    public const CONNECTION_KEYS = ['REMOTE_ADDR', 'REMOTE_PORT', 'SERVER_PORT', 'HTTPS'];

    /**
     * @param  array<string, mixed>  $data  the decoded request header
     * @return array<string, string>
     */
    public static function fromHeader(array $data): array
    {
        $server = [];

        foreach ($data['headers'] ?? [] as $name => $value) {
            $value = is_array($value) ? implode(', ', $value) : (string) $value;
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;

            $lower = strtolower($name);
            if ($lower === 'content-type') {
                $server['CONTENT_TYPE'] = $value;
            } elseif ($lower === 'content-length') {
                $server['CONTENT_LENGTH'] = $value;
            }
        }

        $connection = $data['server'] ?? [];
        if (is_array($connection)) {
            foreach (self::CONNECTION_KEYS as $key) {
                if (isset($connection[$key]) && is_scalar($connection[$key]) && $connection[$key] !== '') {
                    $server[$key] = (string) $connection[$key];
                }
            }
        }

        return $server;
    }
}
