<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Who changed a message or a setting (foundation's activity log): what changed, never a value or an address. */
class ActivityTest extends TestCase
{
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationsSeeder::class);
        $this->organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($this->organisation, 'admin'));
        Templates::ensureFor($this->organisation->id);
        Activity::query()->delete();
    }

    /** @return array<int, array{0: string, 1: array<string, string>}> action, details (without the device) */
    private function entries(): array
    {
        return Activity::query()->orderBy('id')->get()
            ->map(fn (Activity $a) => [$a->action, array_diff_key($a->metaValues(), array_flip(ActivityLog::DEVICE_KEYS))])->all();
    }

    private function assertNowhere(string ...$words): void
    {
        $rows = json_encode([DB::table('activities')->get(), DB::table('activity_metas')->get()]);
        foreach ($words as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $rows);
        }
    }

    public function test_a_messages_wording_its_switch_and_its_default(): void
    {
        $template = NotificationTemplate::query()->where('organisation_id', $this->organisation->id)->where('type', 'payment.rejected')->sole();
        $save = fn (array $values) => $this->putJson('/notifications/templates/'.$template->uid, $values + ['active' => true, 'subject' => $template->subject, 'body' => $template->body])->assertOk();

        $save([]); // nothing changed
        $this->assertSame([], $this->entries());
        $save(['subject' => 'Write to office@ttv.test']);
        $save(['subject' => 'Write to office@ttv.test', 'active' => false]);
        $this->postJson('/notifications/templates/'.$template->uid.'/reset')->assertOk();
        $this->postJson('/notifications/templates/'.$template->uid.'/reset')->assertOk(); // already the default

        $which = ['message' => 'payment.rejected', 'channel' => 'email'];
        $this->assertEquals([
            ['notifications.template_changed', $which + ['changed' => 'subject']],
            ['notifications.template_switched', $which + ['old.active' => 'Yes', 'new.active' => 'No']],
            ['notifications.template_reset', $which],
        ], $this->entries());
        $entry = Activity::query()->first();
        $this->assertSame([$this->organisation->id, $template->uid, auth()->id()], [(int) $entry->organisation_id, $entry->record_uid, (int) $entry->user_id]);
        $this->assertNowhere('office', 'ttv.test');
    }

    public function test_the_email_settings_only_by_name(): void
    {
        Log::spy();
        $url = '/notifications/settings/'.$this->organisation->uid;
        $own = ['send_via' => 'own', 'from_name' => 'Rahul Sen', 'reply_to' => 'rahul@ttv.test', 'from_address' => 'office@ttv.test', 'smtp_host' => 'smtp.ttv.test',
            'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_username' => 'office@ttv.test'];

        $this->putJson($url, ['send_via' => 'app'])->assertOk(); // as it was
        $this->assertSame([], $this->entries());
        $this->putJson($url, $own + ['smtp_password' => 's3cret'])->assertOk();
        $this->putJson($url, $own)->assertOk(); // nothing changed, the password kept
        $this->putJson($url, $own + ['smtp_password' => 'n3wone'])->assertOk();

        $this->assertSame([
            ['notifications.email_settings_changed', ['settings' => 'from_name, reply_to, send_via, from_address, smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password']],
            ['notifications.email_settings_changed', ['settings' => 'smtp_password']],
        ], $this->entries());
        $this->assertNowhere('s3cret', 'n3wone', 'rahul', 'ttv.test', '587');
        Log::shouldHaveReceived('info')->withArgs(fn ($line, $context = []) => str_contains($line, 'Email settings changed')
            && ! str_contains(json_encode($context), 's3cret') && ! str_contains(json_encode($context), 'ttv.test'))->twice();
    }

    public function test_the_switches_of_an_organisation_are_one_entry_for_a_save(): void
    {
        $url = '/notifications/settings/'.$this->organisation->uid.'/channels';
        $field = OrganisationChannels::fieldId('payment.rejected');

        $this->putJson($url, ['send_by' => ['email'], $field => ['email']])->assertOk(); // as it was
        $this->assertSame([], $this->entries());
        $this->putJson($url, ['send_by' => ['email', 'whatsapp'], $field => []])->assertOk();

        $this->assertSame([['notifications.channels_changed', ['count' => '2', 'settings' => 'payment.rejected by email, whatsapp']]], $this->entries());
        $this->assertSame($this->organisation->id, (int) Activity::query()->value('organisation_id'));
    }

    public function test_a_message_sent_again_without_who_it_went_to(): void
    {
        Notifications::send('payment.rejected', $this->organisation->id, ['email' => 'rahul@example.test', 'name' => 'Rahul Sen'], ['name' => 'Rahul Sen', 'reference' => 'ORD-0001', 'reason' => 'x', 'pay_url' => 'https://example.test']);
        $log = NotificationLog::query()->sole();
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertUnprocessable(); // it was sent
        $this->assertSame([], $this->entries());

        $log->update(['status' => NotificationLog::STATUS_FAILED]);
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertOk();

        $this->assertEquals([['notifications.message_resent', ['message' => 'payment.rejected', 'channel' => 'email']]], $this->entries());
        $this->assertSame([$log->uid, 'Sent a message again'], [Activity::query()->value('record_uid'), ActivityLog::text('notifications.message_resent')]);
        $this->assertNowhere('rahul', 'example.test');
    }
}
