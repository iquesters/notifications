<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        // What each message was about: its old ULID again, found in the table of that kind of
        // record (ref_type: an order, a registration…), whichever module owns it.
        if (Schema::hasTable('notification_logs')) {
            foreach (DB::table('notification_logs')->whereNotNull('ref_type')->distinct()->pluck('ref_type') as $type) {
                $class = Relation::getMorphedModel($type) ?? $type;
                if (is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)) {
                    UidUpgrade::restoreReferences('notification_logs', 'ref_id', [(new $class)->getTable()], ['ref_type' => $type]);
                }
            }
        }

        UidUpgrade::restore(self::TABLES);
    }
};
