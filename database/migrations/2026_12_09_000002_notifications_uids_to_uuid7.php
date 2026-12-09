<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\UidUpgrade;

/**
 * Template, channel and message log uids, and the uid of what each message was about, become UUIDv7 (foundation Support\Uid):
 * each old ULID becomes its UUID by the fixed rule, and is kept in `legacy_uid`.
 * Nothing is deleted, and it can run again.
 */
return new class extends Migration
{
    private const TABLES = ['notification_templates', 'notification_channels', 'notification_logs'];

    public function up(): void
    {
        UidUpgrade::tables(self::TABLES);

        // What each message was about (an order, a registration…): its uid.
        UidUpgrade::references('notification_logs', 'ref_id');
    }

    public function down(): void
    {
        UidUpgrade::restore(self::TABLES);
    }
};
