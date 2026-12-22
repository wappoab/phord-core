<?php

namespace Phord\Queue;

use Phord\Channel;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Enqueue side of the queue: pushes an opaque job payload to the BEAM over the
 * existing back-channel (`queue.push`). Framework-agnostic — the Laravel queue
 * driver wraps this, mirroring how the cache driver wraps Phord\Cache.
 */
class Client
{
    /**
     * How a runtime that predates queue.push_batch answers it: runtimes up to
     * 0.8.5 route every unknown `queue.*` method to "invalid params" (-32602);
     * a runtime without that catch-all would say "method not found" (-32601).
     * A current runtime gives -32602 only for a malformed job, and pushBatch()
     * rejects those before sending, so here -32602 means "unknown method".
     */
    private const UNSUPPORTED = [-32601, -32602];

    /**
     * Set once the runtime answered queue.push_batch with "method not found",
     * so later batches go job by job without asking again.
     */
    private bool $batchUnsupported = false;

    public function __construct(private Channel $channel) {}

    /**
     * Enqueue an opaque payload. Returns the job id assigned by the BEAM.
     *
     * `$delay` is seconds until the job becomes runnable; `$maxAttempts` (Laravel
     * `$tries`) caps reserves before `failed`. `$retry` carries the rest of the
     * retry config read off the Laravel payload — keys: `backoff` (the `$backoff`
     * comma-spec string), `max_exceptions` (int), `retry_until` (unix ts int).
     * `$filters` is the optional scalar metadata map a job projects via
     * phordFilters() (stored/indexed alongside — never inside — the opaque
     * payload; see docs/design-records/job-filters.md). `$jobClass` is the job's class name,
     * read PHP-side from the payload envelope, stored as a queryable column so
     * findability can group/facet on it without the BEAM parsing the payload
     * (docs/design-records/job-findability-query.md §0). All are honored by the durable Postgres
     * adapter and ignored by the Memory adapter. nulls/empties are omitted so the
     * BEAM applies its defaults. The core stays framework-agnostic — it forwards
     * values it does not interpret.
     */
    public function push(string $payload, string $queue = 'default', int $delay = 0, ?int $maxAttempts = null, array $retry = [], ?array $filters = null, ?string $jobClass = null): string
    {
        $result = $this->channel->request(
            'queue.push',
            self::pushParams($payload, $queue, $delay, $maxAttempts, $retry, $filters, $jobClass)
        );

        return $result['job_id'] ?? '';
    }

    /**
     * Enqueue several jobs in ONE back-channel call (`queue.push_batch`, issue
     * #74): one round trip and, on the durable adapter, one multi-row INSERT.
     * Each element of `$jobs` is a job's params as built by pushParams().
     * Returns the job ids in the order of `$jobs`.
     *
     * All or nothing per call: when the call throws, the BEAM stored none of
     * its jobs (one statement). An empty list makes no call.
     *
     * Version skew: phord/laravel and the runtime image ship separately. A
     * runtime older than queue.push_batch answers "invalid params" (-32602,
     * its `queue.*` catch-all) or "method not found" (-32601); then this
     * client falls back to one queue.push per job — for
     * this call and every later one (remembered, not re-probed; one stderr
     * line says so). The fallback is not atomic: a failure stops at the
     * failing job, the ones before it are stored (the pre-#74 behaviour) and
     * PartialPushException::storedIds() names them. A job without a string
     * `payload` is rejected (InvalidArgumentException) before any call.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<string>
     */
    public function pushBatch(array $jobs): array
    {
        if ($jobs === []) {
            return [];
        }

        // A malformed job never reaches the runtime, so a -32602 reply below
        // can only mean "this runtime has no queue.push_batch".
        foreach ($jobs as $i => $job) {
            if (! is_array($job) || ! is_string($job['payload'] ?? null)) {
                throw new InvalidArgumentException("Phord queue.push_batch: job #{$i} has no string payload");
            }
        }

        if ($this->batchUnsupported) {
            return $this->pushEach($jobs);
        }

        try {
            $result = $this->channel->request('queue.push_batch', ['jobs' => array_values($jobs)]);
        } catch (RuntimeException $e) {
            if (! in_array($e->getCode(), self::UNSUPPORTED, true)) {
                throw $e;
            }

            $this->batchUnsupported = true;
            self::warn(sprintf(
                'Phord queue: the runtime does not support queue.push_batch (%d: %s); '
                . 'pushing job by job from now on in this process — batched pushes are off. '
                . 'Upgrade the runtime image to match phord/laravel.',
                $e->getCode(),
                $e->getMessage()
            ));

            return $this->pushEach($jobs);
        }

        $ids = $result['job_ids'] ?? null;

        if (! is_array($ids) || count($ids) !== count($jobs)) {
            throw new RuntimeException(sprintf(
                'Phord queue.push_batch: expected %d job ids, got %s',
                count($jobs),
                is_array($ids) ? count($ids) : 'none'
            ));
        }

        return array_map('strval', array_values($ids));
    }

    /**
     * One queue.push per job (runtime without queue.push_batch). Not atomic:
     * a failure throws PartialPushException carrying the ids of the jobs
     * stored before it.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<string>
     */
    private function pushEach(array $jobs): array
    {
        $ids = [];
        foreach ($jobs as $params) {
            try {
                $result = $this->channel->request('queue.push', $params);
                $id = $result['job_id'] ?? null;

                if (! is_scalar($id) || (string) $id === '') {
                    throw new RuntimeException('Phord queue.push: reply carries no job_id');
                }
            } catch (Throwable $e) {
                throw new PartialPushException($ids, $e);
            }

            $ids[] = (string) $id;
        }

        return $ids;
    }

    /** One line for the operator: stderr in a CLI worker, the PHP error log under FPM. */
    private static function warn(string $line): void
    {
        if (defined('STDERR')) {
            fwrite(STDERR, $line . "\n");
        } else {
            error_log($line);
        }
    }

    /**
     * The `queue.push` params for one job (also one element of a
     * `queue.push_batch`). See push() for the arguments; nulls/empties are
     * omitted so the BEAM applies its defaults.
     *
     * @return array<string, mixed>
     */
    public static function pushParams(string $payload, string $queue = 'default', int $delay = 0, ?int $maxAttempts = null, array $retry = [], ?array $filters = null, ?string $jobClass = null): array
    {
        $params = [
            'queue' => $queue,
            'payload' => $payload,
            'delay' => $delay,
        ];

        if ($maxAttempts !== null) {
            $params['max_attempts'] = $maxAttempts;
        }

        foreach (['backoff', 'max_exceptions', 'retry_until'] as $key) {
            if (($retry[$key] ?? null) !== null) {
                $params[$key] = $retry[$key];
            }
        }

        if (! empty($filters)) {
            $params['filters'] = $filters;
        }

        if ($jobClass !== null) {
            $params['job_class'] = $jobClass;
        }

        return $params;
    }

    /**
     * Number of ready (runnable) jobs in a queue, from the BEAM store. Backs
     * Laravel's PhordQueue::size() so the queue reports a real depth.
     */
    public function size(string $queue = 'default'): int
    {
        $result = $this->channel->request('queue.depth', ['queue' => $queue]);

        return (int) ($result['depth'] ?? 0);
    }
}
