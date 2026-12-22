<?php

namespace Iquesters\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;

/**
 * Deletes messages from Sent messages after message_keep_days (Modules > Settings >
 * notifications; 180 by default, 0: never), counted from when they were sent, else made. Their
 * values (notification_log_metas) go with them: the database's foreign key deletes those. One
 * still waiting to be sent stays. Runs daily by itself through Laravel's scheduler.
 *
 *     php artisan notifications:prune --dry-run
 */
class PruneMessages extends Command
{
    use Loggable;

    private const CHUNK = 500;

    protected $signature = 'notifications:prune {--dry-run : Count the messages without deleting them}';

    protected $description = 'Delete sent messages older than the setting message_keep_days says';

    public function handle(): int
    {
        $days = (int) ConfProvider::from(Module::NOTIFICATIONS)->message_keep_days;
        if ($days <= 0) {
            $this->info('Messages are kept (message_keep_days is 0).');

            return self::SUCCESS;
        }
        $before = now()->subDays($days);
        $old = fn (): Builder => NotificationLog::query()
            ->where('status', '!=', NotificationLog::STATUS_QUEUED)
            ->where('created_at', '<', $before)
            // An old one sent again counts from then.
            ->where(fn (Builder $q) => $q->whereNull('sent_at')->orWhere('sent_at', '<', $before));
        if ($this->option('dry-run')) {
            $this->info('Would delete '.$old()->count()." message(s) older than {$days} days.");

            return self::SUCCESS;
        }

        $deleted = 0;
        // Asked again in the delete itself: "Send again" may have just put one back in line.
        while (($ids = $old()->orderBy('id')->limit(self::CHUNK)->pluck('id'))->isNotEmpty()) {
            $deleted += $old()->whereIn('id', $ids)->delete();
        }
        if ($deleted) {
            static::logInfo('Deleted old sent messages', ['messages' => $deleted, 'days' => $days]);
        }
        $this->info("Deleted {$deleted} message(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
