<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Tests\TestCase;

/** The move to UUIDv7 uids (2026_12_09_000002_notifications_uids_to_uuid7) can be undone. */
class UidUpgradeTest extends TestCase
{
    private const TEMPLATE = '01M987GVCTSJ0C3HXQ4JJ1P48R';

    private const LOG = '01M987GWGA1YDEETG2951PER5M';

    public function test_rolling_back_puts_back_the_old_uid_of_what_each_message_was_about(): void
    {
        // As the upgrade left them: a template and a message about it, both converted, the
        // old ULIDs kept in legacy_uid; and a message about a record with no uid (its id).
        DB::table('notification_templates')->insert([
            'uid' => Uid::fromLegacy(self::TEMPLATE), 'legacy_uid' => self::TEMPLATE,
            'type' => 'test', 'channel' => 'email', 'body' => 'Hello',
        ]);
        DB::table('notification_logs')->insert([
            ['uid' => Uid::fromLegacy(self::LOG), 'legacy_uid' => self::LOG, 'type' => 'test', 'channel' => 'email',
                'recipient' => 'a@example.test', 'ref_type' => NotificationTemplate::class, 'ref_id' => Uid::fromLegacy(self::TEMPLATE)],
            ['uid' => Uid::make(), 'legacy_uid' => null, 'type' => 'test', 'channel' => 'email',
                'recipient' => 'b@example.test', 'ref_type' => 'App\\Models\\Gone', 'ref_id' => '42'],
        ]);

        $migration = require __DIR__.'/../../database/migrations/2026_12_09_000002_notifications_uids_to_uuid7.php';
        $migration->down();

        $this->assertSame(self::TEMPLATE, DB::table('notification_templates')->value('uid'));
        $this->assertSame(
            [[self::LOG, self::TEMPLATE], [null, '42']],
            DB::table('notification_logs')->orderBy('id')->get()
                ->map(fn ($log) => [$log->legacy_uid ? $log->uid : null, $log->ref_id])->all()
        );
    }
}
