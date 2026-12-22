<?php

namespace Phord\Queue;

use RuntimeException;
use Throwable;

/**
 * A job-by-job push (Client::pushBatch() against a runtime without
 * queue.push_batch) failed part-way: the jobs before the failing one ARE
 * stored. storedIds() holds their ids, in order, so the caller can still
 * announce them. The code is the failure's (e.g. the channel's JSON-RPC
 * code), the previous exception the failure itself.
 */
class PartialPushException extends RuntimeException
{
    /** @param  list<string>  $storedIds */
    public function __construct(private array $storedIds, Throwable $previous)
    {
        parent::__construct($previous->getMessage(), (int) $previous->getCode(), $previous);
    }

    /** @return list<string> ids of the jobs stored before the failure, in order */
    public function storedIds(): array
    {
        return $this->storedIds;
    }
}
