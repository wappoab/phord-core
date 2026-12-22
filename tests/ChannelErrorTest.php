<?php

namespace Phord\Tests;

use Phord\Channel;
use Phord\Frame;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A JSON-RPC error reply surfaces as a RuntimeException carrying the error's
 * message and, as the exception code, its JSON-RPC code — e.g. -32001 when the
 * BEAM could not get a queue database connection in time (issue #41).
 */
class ChannelErrorTest extends TestCase
{
    public function test_error_reply_throws_with_the_jsonrpc_code(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('needs pcntl to run a stand-in BEAM end');
        }

        $path = sys_get_temp_dir() . '/phord-channel-error-' . getmypid() . '.sock';
        @unlink($path);
        $server = stream_socket_server('unix://' . $path, $errno, $errstr);
        $this->assertNotFalse($server, $errstr);

        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: answer one request with a "database busy" error, then exit.
            $conn = stream_socket_accept($server, 5);
            $req = json_decode(Frame::read($conn), true);
            Frame::write($conn, json_encode([
                'id' => $req['id'],
                'error' => ['code' => -32001, 'message' => 'queue.push failed: database busy'],
            ]));
            fclose($conn);
            exit(0);
        }

        try {
            $channel = new Channel($path, null, false);
            $channel->request('queue.push', ['payload' => 'x']);
            $this->fail('expected a RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame(-32001, $e->getCode());
            $this->assertStringContainsString('database busy', $e->getMessage());
        } finally {
            pcntl_waitpid($pid, $status);
            fclose($server);
            @unlink($path);
        }
    }
}
