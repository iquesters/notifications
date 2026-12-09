<?php

namespace Iquesters\Notifications\Tests\Feature;

use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Tests\TestCase;

/** Sent messages' part in deleting an account and merging two (foundation AccountLifecycle). */
class AccountDataTest extends TestCase
{
    private function log(int $userId): NotificationLog
    {
        return NotificationLog::create([
            'type' => 'event.registered', 'channel' => 'email', 'recipient' => 'asha@example.test', 'recipient_name' => 'Asha Roy',
            'user_id' => $userId, 'variables' => ['name' => 'Asha Roy'], 'subject' => 'You are registered', 'status' => 'sent', 'attempts' => 1, 'sent_at' => now(),
        ]);
    }

    public function test_deleting_keeps_what_was_sent_without_the_address(): void
    {
        $asha = $this->makeUser();
        $log = $this->log($asha->id);

        AccountLifecycle::erase($asha->id);

        $log = $log->fresh();
        $this->assertSame('—', $log->recipient);
        $this->assertNull($log->recipient_name);
        $this->assertNull($log->variables);
        $this->assertSame('You are registered', $log->subject);
    }

    public function test_merging_moves_the_messages(): void
    {
        $old = $this->makeUser();
        $keep = $this->makeUser();
        $log = $this->log($old->id);

        AccountLifecycle::move($old->id, $keep->id);

        $this->assertSame($keep->id, (int) $log->fresh()->user_id);
    }
}
