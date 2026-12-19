<?php

namespace Iquesters\Notifications;

use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Notifications\Support\AccountData;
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
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Notifications\\Http\\Controllers', '2026_12_09_000002_notifications_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): Sent messages kept without the address, or moved.
        AccountData::register();
    }
}
