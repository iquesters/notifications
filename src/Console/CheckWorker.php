<?php

namespace Iquesters\Notifications\Console;

use Iquesters\Notifications\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Jobs\WorkerHeartbeat;
use Iquesters\Notifications\Support\Alerts;

/**
 * Is the queue worker running? Sends it a small job; one still waiting after the setting
 * worker_late_minutes (15) raises an alert (Support\Alerts). Runs every 5 minutes through Laravel's scheduler.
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

        if (Deploying::on()) {
            // The worker waits on purpose while a new version goes live; its time starts again afterwards.
            if (Cache::has(WorkerHeartbeat::WAITING)) {
                Cache::forever(WorkerHeartbeat::WAITING, now()->getTimestamp());
            }
            $this->info('A new version is going live: the worker waits.');

            return self::SUCCESS;
        }

        $sent = Cache::get(WorkerHeartbeat::WAITING);
        if ($sent === null) {
            Cache::forever(WorkerHeartbeat::WAITING, now()->getTimestamp());
            WorkerHeartbeat::dispatch();
            $this->info('Heartbeat sent.');

            return self::SUCCESS;
        }

        $minutes = intdiv(now()->getTimestamp() - (int) $sent, 60);
        if ($minutes >= (int) ConfProvider::from(Module::NOTIFICATIONS)->worker_late_minutes) {
            Alerts::raise('worker.stopped', 'The job worker has stopped', [
                'Waiting for' => "{$minutes} minutes", 'What it means' => 'Emails, WhatsApp messages and sign-in codes may not be going out.',
            ], AlertPriority::P0);
            // The heartbeat itself may be gone (a cleared queue): another one, now and then.
            if (Cache::add(WorkerHeartbeat::WAITING.'.again', true, now()->addHour())) {
                WorkerHeartbeat::dispatch();
            }
        }
        $this->info("The heartbeat has waited {$minutes} minute(s).");

        return self::SUCCESS;
    }
}
