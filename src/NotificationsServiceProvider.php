<?php

namespace Iquesters\Notifications;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Notifications\Alerts\EmailAlerts;
use Iquesters\Notifications\Channels\EmailChannel;
use Iquesters\Notifications\Channels\MobileChannel;
use Iquesters\Notifications\Channels\WhatsAppChannel;
use Iquesters\Notifications\Console\CheckWorker;
use Iquesters\Notifications\Console\PruneMessages;
use Iquesters\Notifications\Console\RaiseAlert;
use Iquesters\Notifications\Support\AccountData;
use Iquesters\Notifications\Support\Alerts;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\HookMessages;
use Iquesters\Notifications\Support\NotificationTypes;

class NotificationsServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command, middleware and the conf
    // are auto-detected by BaseServiceProvider.

    public function register(): void
    {
        parent::register();

        // One registry: other modules declare their message types in their boot().
        $this->app->singleton(NotificationTypes::class);
        $this->app->singleton(Channels::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Notifications\\Http\\Controllers', '2026_12_09_000002_notifications_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): Sent messages kept without the address, or moved.
        AccountData::register();

        // How messages go out (Support\Channels); another way is one more line like these.
        Channels::add(new EmailChannel);
        Channels::add(new WhatsAppChannel);
        Channels::add(new MobileChannel);

        // The messages the modules declared for what happens (foundation Support\Hook, Support\Messages).
        Hook::listen('*', HookMessages::heard(...));

        // How alerts go out (Support\Alerts); another way is one more line like this.
        Alerts::channel(new EmailAlerts);

        // Its actions in the activity log, in words (foundation ActivityLog).
        ActivityLog::actions('notifications', [
            'template_changed' => 'Changed the wording of a message',
            'template_switched' => 'Switched a message on or off',
            'template_reset' => 'Put a message back to its default wording',
            'email_settings_changed' => 'Changed the email settings of an organisation',
            'channels_changed' => 'Changed which messages an organisation sends, and how',
            'message_resent' => 'Sent a message again',
        ]);

        $this->registerAlerts();

        // Sent messages older than message_keep_days go.
        if ($this->app->runningInConsole()) {
            $this->commands([PruneMessages::class]);
        }
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('notifications:prune')->dailyAt('03:50')->withoutOverlapping()->onOneServer());
    }

    /** Emails to the people in alert_emails: the app's errors, and a stopped queue worker. */
    private function registerAlerts(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (\Throwable $e) {
                    Alerts::error($e);
                });
            }
        });
        if ($this->app->runningInConsole()) {
            $this->commands([CheckWorker::class, RaiseAlert::class]);
        }
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('notifications:check-worker')->everyFiveMinutes()->withoutOverlapping()->onOneServer());
    }
}
