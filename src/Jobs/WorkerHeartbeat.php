<?php

namespace Iquesters\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Iquesters\Notifications\Support\HookMessages;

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

    /**
     * A job of this queue is being done. A message to everyone can put hundreds before the
     * heartbeat, so each of them answers it too: a queue that is only long is no alert.
     */
    public static function seen(?string $queue): void
    {
        if ($queue !== null && $queue === HookMessages::everyoneQueue()) {
            Cache::forget(self::WAITING_EVERYONE);
        }
    }
}
