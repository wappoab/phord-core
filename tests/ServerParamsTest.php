<?php

namespace Phord\Tests;

use Phord\Worker\ServerParams;
use PHPUnit\Framework\TestCase;

/**
 * The worker request header -> `$_SERVER` mapping (issues #32/#45: the TCP peer
 * must reach PHP as REMOTE_ADDR instead of Symfony's 127.0.0.1 default).
 */
class ServerParamsTest extends TestCase
{
    public function test_connection_facts_become_cgi_server_vars(): void
    {
        $server = ServerParams::fromHeader([
            'headers' => ['host' => 'example.com'],
            'server' => [
                'REMOTE_ADDR' => '2001:db8::1',
                'REMOTE_PORT' => '51234',
                'SERVER_PORT' => '443',
                'HTTPS' => 'on',
            ],
        ]);

        $this->assertSame('2001:db8::1', $server['REMOTE_ADDR']);
        $this->assertSame('51234', $server['REMOTE_PORT']);
        $this->assertSame('443', $server['SERVER_PORT']);
        $this->assertSame('on', $server['HTTPS']);
        $this->assertSame('example.com', $server['HTTP_HOST']);
    }

    public function test_headers_map_to_http_vars_and_cgi_content_vars(): void
    {
        $server = ServerParams::fromHeader([
            'headers' => [
                'content-type' => 'application/json',
                'content-length' => '2',
                'x-forwarded-for' => ['203.0.113.5', '198.51.100.1'],
            ],
        ]);

        $this->assertSame('application/json', $server['CONTENT_TYPE']);
        $this->assertSame('application/json', $server['HTTP_CONTENT_TYPE']);
        $this->assertSame('2', $server['CONTENT_LENGTH']);
        $this->assertSame('203.0.113.5, 198.51.100.1', $server['HTTP_X_FORWARDED_FOR']);
    }

    public function test_missing_server_map_leaves_connection_vars_unset(): void
    {
        // An older BEAM side (no `server` key) or an empty map: let the
        // framework apply its own defaults rather than inventing values.
        foreach ([[], ['server' => []], ['server' => ['REMOTE_ADDR' => '']]] as $data) {
            $server = ServerParams::fromHeader($data);
            $this->assertArrayNotHasKey('REMOTE_ADDR', $server);
            $this->assertArrayNotHasKey('HTTPS', $server);
        }
    }

    public function test_only_connection_keys_are_taken_from_the_server_map(): void
    {
        $server = ServerParams::fromHeader([
            'server' => ['REMOTE_ADDR' => '198.51.100.7', 'SCRIPT_FILENAME' => '/etc/passwd'],
        ]);

        $this->assertSame(['REMOTE_ADDR' => '198.51.100.7'], $server);
    }
}
