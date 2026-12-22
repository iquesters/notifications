<?php

namespace Iquesters\Notifications\Console;

use Illuminate\Console\Command;
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Support\Alerts;

/**
 * Sends an alert from a script, e.g. a backup that failed, or to try the setting:
 *
 *     php artisan notifications:alert "The nightly backup failed" --detail="mysqldump stopped"
 */
class RaiseAlert extends Command
{
    protected $signature = 'notifications:alert
        {title : What happened}
        {--detail= : One more line}
        {--priority=P1 : P0 (now), P1 (today) or P2 (soon)}';

    protected $description = 'Send an alert to the people who look after the app';

    public function handle(): int
    {
        $title = (string) $this->argument('title');
        $priority = AlertPriority::named((string) $this->option('priority'));
        if (! $priority) {
            $this->error('The priority is P0, P1 or P2.');

            return self::INVALID;
        }
        $sent = Alerts::raise('command:'.$title, $title, array_filter(['Details' => $this->option('detail')]), $priority);
        $sent ? $this->info('Alert sent.') : $this->warn('Not sent: no alert emails set, the same alert went out a while ago, or sending failed (see the log).');

        return $sent ? self::SUCCESS : self::FAILURE;
    }
}
