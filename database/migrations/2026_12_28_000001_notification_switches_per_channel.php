<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Notifications\Models\NotificationChannel;

/**
 * Which messages an organisation sends by WhatsApp: from the list "types" in its channel's settings
 * to a row for each message in notification_templates, where the email's switch is. The body is
 * empty: the row is only the switch.
 *
 * Today's result is copied: on only where the message goes out by WhatsApp today, so in the list
 * and its email not switched off (that stopped WhatsApp too; from now on each follows its own
 * switch). The list stays until the organisation saves its page: the version still running while
 * this one is put live reads it. The emails' rows aren't touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        NotificationChannel::query()->where('channel', 'whatsapp')->whereNotNull('organisation_id')->each(function (NotificationChannel $channel) {
            $types = $this->types($channel);
            if ($types === null) {
                return;
            }
            $rows = DB::table('notification_templates')->where('organisation_id', $channel->organisation_id)->get(['type', 'channel', 'active', 'customised']);
            $own = $rows->where('channel', 'email')->keyBy('type');
            $platform = DB::table('notification_templates')->whereNull('organisation_id')->where('channel', 'email')->pluck('active', 'type');
            $done = $rows->where('channel', 'whatsapp')->pluck('type')->all();

            foreach (array_diff(array_unique([...$own->keys()->all(), ...$types]), $done) as $type) {
                $email = $own->get($type);
                // As Support\Templates::effective(): their own switch, and the platform's unless the wording is theirs.
                $emailOn = (! $email || $email->active) && (($email->customised ?? false) || ($platform[$type] ?? true));
                DB::table('notification_templates')->insert([
                    'uid' => Uid::make(),
                    'organisation_id' => $channel->organisation_id,
                    'type' => $type,
                    'channel' => 'whatsapp',
                    'body' => '',
                    'active' => $emailOn && in_array($type, $types, true),
                    'customised' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + Author::system());
            }
        });
    }

    public function down(): void
    {
        NotificationChannel::query()->where('channel', 'whatsapp')->whereNotNull('organisation_id')->each(function (NotificationChannel $channel) {
            DB::transaction(function () use ($channel) {
                $rows = DB::table('notification_templates')->where('organisation_id', $channel->organisation_id)->where('channel', 'whatsapp');
                // Saved since: the list is made again from the rows.
                if ($this->types($channel) === null && (clone $rows)->exists()) {
                    $channel->forceFill(['settings' => ['types' => (clone $rows)->where('active', true)->pluck('type')->all()] + (array) $channel->settings])->save();
                }
                $rows->delete();
            });
        });
        // The version before lists every row as a message with a wording.
        DB::table('notification_templates')->where('channel', '!=', 'email')->delete();
    }

    /** @return string[]|null null: no list (any more), or settings locked with another app's key */
    private function types(NotificationChannel $channel): ?array
    {
        try {
            $types = $channel->setting('types');
        } catch (DecryptException) {
            return null;
        }

        return $types === null ? null : array_map('strval', Arr::wrap($types));
    }
};
