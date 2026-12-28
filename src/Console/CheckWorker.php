<?php

namespace Iquesters\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\WorkerHeartbeat;
use Iquesters\Notifications\Support\Alerts;
use Iquesters\Notifications\Support\HookMessages;

/**
 * Is the queue worker running? Sends it a small job; one still waiting after the setting
 * worker_late_minutes (15) raises an alert (Support\Alerts). Runs every 5 minutes through Laravel's scheduler.
 * With use_queue on it also checks the queue of messages to everyone: a worker may listen to only one.
 */
class CheckWorker extends Command
{
    protected $signature = 'notifications:check-worker';

    protected $description = 'Alert when the queue worker has stopped';

    public function handle(): int
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        if (! Alerts::isOn() || in_array($driver, [null, 'null', 'sync', 'deferred', 'background'], true)) {
            $this->info('Nothing to check: no alerts set up, or no worker is needed.');

            return self::SUCCESS;
        }

        // Only where a module has such a message.
        $everyone = ConfProvider::from(Module::NOTIFICATIONS)->use_queue && array_filter(Messages::all(), fn (array $message) => $message['everyone']);
        if (! $everyone) {
            Cache::forget(WorkerHeartbeat::WAITING_EVERYONE);
        }
        if (Deploying::on()) {
            // The worker waits on purpose while a new version goes live; its time starts again afterwards.
            foreach ([WorkerHeartbeat::WAITING, WorkerHeartbeat::WAITING_EVERYONE] as $waiting) {
                if (Cache::has($waiting)) {
                    Cache::forever($waiting, now()->getTimestamp());
                }
            }
            $this->info('A new version is going live: the worker waits.');

            return self::SUCCESS;
        }

        $this->check(WorkerHeartbeat::WAITING);
        if ($everyone) {
            $this->check(WorkerHeartbeat::WAITING_EVERYONE, HookMessages::everyoneQueue());
        }

        return self::SUCCESS;
    }

    /** One queue; none given: the app's own. */
    private function check(string $waiting, ?string $queue = null): void
    {
        $sent = Cache::get($waiting);
        if ($sent === null) {
            Cache::forever($waiting, now()->getTimestamp());
            WorkerHeartbeat::dispatch($waiting)->onQueue($queue);
            $this->info('Heartbeat sent.');

            return;
        }

        $minutes = intdiv(now()->getTimestamp() - (int) $sent, 60);
        if ($minutes >= (int) ConfProvider::from(Module::NOTIFICATIONS)->worker_late_minutes) {
            // Each queue has an alert of its own, so one doesn't hold back the other's.
            Alerts::raise($queue ? 'worker.stopped.everyone' : 'worker.stopped', 'The job worker has stopped', array_filter(['Queue' => $queue]) + [
                'Waiting for' => "{$minutes} minutes",
                'What it means' => $queue ? 'Messages to everyone may not be going out.' : 'Emails, WhatsApp messages and sign-in codes may not be going out.',
            ], AlertPriority::P0);
            // The heartbeat itself may be gone (a cleared queue): another one, now and then.
            if (Cache::add($waiting.'.again', true, now()->addHour())) {
                WorkerHeartbeat::dispatch($waiting)->onQueue($queue);
            }
        }
        $this->info("The heartbeat has waited {$minutes} minute(s).");
    }
}
