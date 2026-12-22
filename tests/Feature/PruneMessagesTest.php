<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationLogMeta;
use Iquesters\Notifications\Tests\TestCase;

/** Old sent messages are deleted after message_keep_days (180; 0: kept), never one still waiting. */
class PruneMessagesTest extends TestCase
{
    private function log(string $name, string $status, int $madeDaysAgo, ?int $sentDaysAgo = null): NotificationLog
    {
        $log = NotificationLog::create(['type' => 'payment.rejected', 'channel' => 'email', 'recipient' => 'rahul@example.test', 'recipient_name' => $name,
            'variables' => ['name' => $name, 'reason' => 'x'], 'status' => $status, 'sent_at' => $sentDaysAgo === null ? null : now()->subDays($sentDaysAgo)]);
        DB::table('notification_logs')->where('id', $log->id)->update(['created_at' => now()->subDays($madeDaysAgo)]);

        return $log;
    }

    /** @return array<int, string> */
    private function left(): array
    {
        return NotificationLog::query()->orderBy('recipient_name')->pluck('recipient_name')->all();
    }

    public function test_messages_older_than_180_days_go_with_their_values(): void
    {
        Log::spy();
        $this->log('old sent', 'sent', 181, 181);
        $this->log('old failed', 'failed', 400);
        $this->log('old skipped', 'skipped', 181);
        $this->log('old waiting', 'queued', 400);
        $this->log('old, sent again lately', 'sent', 400, 5);
        $this->log('new', 'sent', 179, 179);

        $this->artisan('notifications:prune', ['--dry-run' => true])->expectsOutputToContain('Would delete 3 message(s)')->assertSuccessful();
        $this->assertCount(6, $this->left());

        $this->artisan('notifications:prune')->expectsOutputToContain('Deleted 3 message(s)')->assertSuccessful();
        $this->assertSame(['new', 'old waiting', 'old, sent again lately'], $this->left());
        $this->assertSame(6, NotificationLogMeta::query()->count(), 'two values for each message left');
        // How many, never who.
        Log::shouldHaveReceived('info')->withArgs(fn ($line, $context = []) => str_contains($line, 'Deleted old sent messages') && $context === ['messages' => 3, 'days' => 180])->once();
    }

    public function test_more_than_one_chunk(): void
    {
        $row = ['type' => 'payment.rejected', 'channel' => 'email', 'recipient' => 'x@example.test', 'status' => 'sent', 'created_at' => now()->subDays(200), 'sent_at' => now()->subDays(200)];
        DB::table('notification_logs')->insert(array_map(fn (int $i) => $row + ['uid' => sprintf('00000000-0000-7000-8000-%012d', $i)], range(1, 1001)));

        $this->artisan('notifications:prune')->assertSuccessful();
        $this->assertSame(0, NotificationLog::query()->count());
    }

    public function test_the_super_admins_number_of_days_and_zero_keeps_all(): void
    {
        $this->log('a month old', 'sent', 31, 31);
        ConfProvider::from(Module::NOTIFICATIONS)->update(['message_keep_days' => 0]);
        $this->artisan('notifications:prune')->expectsOutputToContain('Messages are kept')->assertSuccessful();
        $this->assertSame(['a month old'], $this->left());

        ConfProvider::from(Module::NOTIFICATIONS)->update(['message_keep_days' => 30]);
        $this->artisan('notifications:prune')->assertSuccessful();
        $this->assertSame([], $this->left());

        $this->expectException(ValidationException::class);
        ConfProvider::from(Module::NOTIFICATIONS)->update(['message_keep_days' => -1]);
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'notifications:prune'));
        $this->assertSame('50 3 * * *', $event?->expression);
    }
}
