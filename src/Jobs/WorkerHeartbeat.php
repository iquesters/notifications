<?php

namespace Iquesters\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Does nothing but say the queue worker is running (see Console\CheckWorker). */
class WorkerHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Cache: when the heartbeat not answered yet was sent (none: the worker answered). */
    public const WAITING = 'notifications.worker.waiting';

    /** The same for the queue of messages to everyone. */
    public const WAITING_EVERYONE = 'notifications.worker.waiting-everyone';

    /** Which of the two it answers. */
    public string $waiting = self::WAITING;

    public function __construct(string $waiting = self::WAITING)
    {
        $this->waiting = $waiting;
    }

    public function handle(): void
    {
        Cache::forget($this->waiting);
    }
}
