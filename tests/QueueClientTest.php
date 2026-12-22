<?php

namespace Phord\Tests;

use Phord\Channel;
use Phord\Queue\Client;
use Phord\Queue\PartialPushException;
use PHPUnit\Framework\TestCase;

/**
 * The enqueue Client threads the projected filter-map to the BEAM as an explicit
 * `queue.push` param — alongside the opaque payload, never inside it
 * (docs/design-records/job-filters.md). The core stays framework-agnostic: it forwards a map it
 * does not interpret.
 */
class QueueClientTest extends TestCase
{
    public function test_push_threads_filters_as_an_explicit_param(): void
    {
        $channel = $this->recordingChannel();
        $client = new Client($channel);

        $client->push('opaque-payload', 'emails', 0, 3, ['backoff' => '5'], ['customer_id' => '4711', 'region' => 'eu']);

        $this->assertSame('queue.push', $channel->lastMethod);
        $this->assertSame(['customer_id' => '4711', 'region' => 'eu'], $channel->lastParams['filters']);
        // Payload is still its own param — filters live ALONGSIDE it, not inside.
        $this->assertSame('opaque-payload', $channel->lastParams['payload']);
    }

    public function test_push_omits_filters_when_none(): void
    {
        $channel = $this->recordingChannel();
        $client = new Client($channel);

        $client->push('opaque-payload', 'default');
        $this->assertArrayNotHasKey('filters', $channel->lastParams);

        // An empty map is treated as "no filters" too (omitted).
        $client->push('opaque-payload', 'default', 0, null, [], []);
        $this->assertArrayNotHasKey('filters', $channel->lastParams);
    }

    public function test_push_threads_job_class_when_present_and_omits_when_null(): void
    {
        $channel = $this->recordingChannel();
        $client = new Client($channel);

        $client->push('opaque-payload', 'default', 0, null, [], null, 'App\\Jobs\\ProcessInvoice');
        $this->assertSame('App\\Jobs\\ProcessInvoice', $channel->lastParams['job_class']);

        $client->push('opaque-payload', 'default');
        $this->assertArrayNotHasKey('job_class', $channel->lastParams);
    }

    public function test_push_batch_sends_every_job_in_one_call_and_returns_ids_in_order(): void
    {
        $channel = $this->recordingChannel(['job_ids' => ['7', '8']]);
        $client = new Client($channel);

        $ids = $client->pushBatch([
            Client::pushParams('p1', 'emails', 0, 3, ['backoff' => '5'], ['k' => 'v'], 'App\\Jobs\\A'),
            Client::pushParams('p2', 'default', 30),
        ]);

        $this->assertSame(['7', '8'], $ids);
        $this->assertSame('queue.push_batch', $channel->lastMethod);
        $this->assertCount(2, $channel->lastParams['jobs']);
        $this->assertSame(
            ['queue' => 'emails', 'payload' => 'p1', 'delay' => 0, 'max_attempts' => 3, 'backoff' => '5', 'filters' => ['k' => 'v'], 'job_class' => 'App\\Jobs\\A'],
            $channel->lastParams['jobs'][0]
        );
        $this->assertSame(['queue' => 'default', 'payload' => 'p2', 'delay' => 30], $channel->lastParams['jobs'][1]);
    }

    public function test_push_batch_of_nothing_makes_no_call(): void
    {
        $channel = $this->recordingChannel();

        $this->assertSame([], (new Client($channel))->pushBatch([]));
        $this->assertNull($channel->lastMethod);
    }

    public function test_push_batch_rejects_a_reply_with_the_wrong_number_of_ids(): void
    {
        $client = new Client($this->recordingChannel(['job_ids' => ['1']]));

        $this->expectException(\RuntimeException::class);
        $client->pushBatch([Client::pushParams('a'), Client::pushParams('b')]);
    }

    public function test_push_batch_falls_back_to_one_push_per_job_on_an_older_runtime_and_remembers_it(): void
    {
        $channel = new class extends Channel {
            public array $methods = [];

            private int $n = 0;

            public function __construct() {}

            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                $this->methods[] = $method;
                if ($method === 'queue.push_batch') {
                    throw new \RuntimeException('Phord channel error: Method not found: queue.push_batch', -32601);
                }

                return ['job_id' => (string) ++$this->n];
            }
        };
        $client = new Client($channel);

        $this->assertSame(['1', '2'], $client->pushBatch([Client::pushParams('a'), Client::pushParams('b')]));
        $this->assertSame(['3'], $client->pushBatch([Client::pushParams('c')]));

        // Asked once; every later batch goes straight to queue.push.
        $this->assertSame(['queue.push_batch', 'queue.push', 'queue.push', 'queue.push'], $channel->methods);
    }

    public function test_push_batch_falls_back_on_the_0_8_runtimes_invalid_params_reply(): void
    {
        $channel = new class extends Channel {
            public array $methods = [];

            public function __construct() {}

            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                $this->methods[] = $method;
                if ($method === 'queue.push_batch') {
                    // Runtimes up to 0.8.5: `dispatch("queue." <> _, _)` → -32602.
                    throw new \RuntimeException('Phord channel error: Invalid params', -32602);
                }

                return ['job_id' => '9'];
            }
        };

        $this->assertSame(['9'], (new Client($channel))->pushBatch([Client::pushParams('a')]));
        $this->assertSame(['queue.push_batch', 'queue.push'], $channel->methods);
    }

    public function test_push_batch_rejects_a_job_without_a_string_payload_before_any_call(): void
    {
        $channel = $this->recordingChannel();
        $client = new Client($channel);

        foreach ([[['queue' => 'default']], [['payload' => 42]], ['not-an-array']] as $jobs) {
            try {
                $client->pushBatch([Client::pushParams('ok'), ...$jobs]);
                $this->fail('no exception');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('job #1', $e->getMessage());
            }
        }

        $this->assertNull($channel->lastMethod);
    }

    public function test_the_job_by_job_fallback_reports_the_ids_stored_before_a_failure(): void
    {
        $channel = new class extends Channel {
            private int $n = 0;

            public function __construct() {}

            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                if ($method === 'queue.push_batch') {
                    throw new \RuntimeException('Invalid params', -32602);
                }
                if ($params['payload'] === 'boom') {
                    throw new \RuntimeException('Phord channel error: database busy', -32001);
                }

                return ['job_id' => (string) ++$this->n];
            }
        };

        try {
            (new Client($channel))->pushBatch([Client::pushParams('a'), Client::pushParams('b'), Client::pushParams('boom'), Client::pushParams('c')]);
            $this->fail('no exception');
        } catch (PartialPushException $e) {
            $this->assertSame(['1', '2'], $e->storedIds());
            $this->assertSame(-32001, $e->getCode());
            $this->assertStringContainsString('database busy', $e->getMessage());
        }
    }

    public function test_the_job_by_job_fallback_rejects_a_reply_without_a_job_id(): void
    {
        $channel = new class extends Channel {
            public function __construct() {}

            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                if ($method === 'queue.push_batch') {
                    throw new \RuntimeException('Invalid params', -32602);
                }

                return $params['payload'] === 'a' ? ['job_id' => '1'] : ['ok' => true];
            }
        };

        try {
            (new Client($channel))->pushBatch([Client::pushParams('a'), Client::pushParams('b')]);
            $this->fail('no exception');
        } catch (PartialPushException $e) {
            $this->assertSame(['1'], $e->storedIds());
            $this->assertStringContainsString('no job_id', $e->getMessage());
        }
    }

    public function test_push_batch_rethrows_other_errors(): void
    {
        $channel = new class extends Channel {
            public function __construct() {}

            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                throw new \RuntimeException('Phord channel error: database busy', -32001);
            }
        };

        $this->expectExceptionCode(-32001);
        (new Client($channel))->pushBatch([Client::pushParams('a')]);
    }

    private function recordingChannel(array $reply = ['job_id' => 'job-1']): Channel
    {
        return new class($reply) extends Channel {
            public ?string $lastMethod = null;

            public array $lastParams = [];

            public function __construct(private array $reply) {}

            // Skip the parent destructor — it touches uninitialized typed
            // properties on this socket-less double.
            public function __destruct() {}

            public function request(string $method, array $params = []): mixed
            {
                $this->lastMethod = $method;
                $this->lastParams = $params;

                return $this->reply;
            }
        };
    }
}
