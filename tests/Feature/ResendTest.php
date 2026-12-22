<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** "Send again" and the switches: refused while sending, the channel or the message is off, or the address is gone. */
class ResendTest extends TestCase
{
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        app(NotificationTypes::class)->register('event.registration.confirmed', [
            'label' => 'Registration confirmed',
            'defaults' => ['email' => ['subject' => 'See you there', 'body' => 'Dear {{name}}']],
            'whatsapp' => ['text' => 'See you there', 'link' => 'https://example.test/e/1'],
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->seed(NotificationsSeeder::class);
        $this->organisation = $this->makeOrganisation();
        Templates::ensureFor($this->organisation->id);
        $this->actingAs($this->memberOf($this->organisation, 'admin'));
    }

    private function log(array $values = []): NotificationLog
    {
        return NotificationLog::create($values + ['organisation_id' => $this->organisation->id, 'type' => 'event.registration.confirmed', 'channel' => 'email',
            'recipient' => 'rahul@example.test', 'recipient_name' => 'Rahul Sen', 'variables' => ['name' => 'Rahul Sen'], 'status' => NotificationLog::STATUS_FAILED, 'error' => 'Refused', 'attempts' => 3]);
    }

    private function conf(array $values): void
    {
        ConfProvider::from(Module::NOTIFICATIONS)->update($values);
    }

    /** The organisation's page: the channels on, and those of this message. */
    private function switches(array $sendBy, array $message): void
    {
        OrganisationChannels::save($this->organisation->id, ['send_by' => $sendBy, OrganisationChannels::fieldId('event.registration.confirmed') => $message], auth()->id());
    }

    /** Refused at the click with this reason, no button in the list, and the message as it was. */
    private function assertRefused(NotificationLog $log, string $reason): void
    {
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertUnprocessable()->assertJsonPath('message', fn ($text) => str_contains($text, $reason));
        $row = collect($this->getJson('/notifications/logs/data')->assertOk()->json('response_schema.data'))->firstWhere('uid', $log->uid);
        $this->assertSame('0', $row['can_resend']);
        $this->get('/notifications/logs/'.$log->uid.'/summary')->assertOk()->assertSee($reason);
        $this->assertSame([$log->status, $log->error, $log->attempts], [$log->fresh()->status, $log->fresh()->error, $log->fresh()->attempts]);
        $this->assertSame([], $this->sentEmails());
        Http::assertNothingSent();
    }

    public function test_an_email_is_refused_while_a_switch_is_off(): void
    {
        $log = $this->log();
        $this->conf(['send_enabled' => false]);
        $this->assertRefused($log, 'Sending is turned off.');
        $this->conf(['send_enabled' => true]);

        $this->switches([], ['email']);
        $this->assertRefused($log, 'Emails are switched off for this organisation.');
        $this->switches(['email'], []);
        $this->assertRefused($log, 'This message is switched off.');

        $this->switches(['email'], ['email']);
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertOk();
        $this->assertCount(1, $this->sentEmails());
    }

    public function test_a_whatsapp_message_is_refused_while_a_switch_is_off(): void
    {
        $log = $this->log(['channel' => 'whatsapp', 'recipient' => '919800000001']);
        $this->switches(['email', 'whatsapp'], ['email', 'whatsapp']);
        $this->assertRefused($log, 'not set up on the platform');

        $this->conf(['whatsapp_enabled' => true, 'whatsapp_phone_number_id' => '1234567890', 'whatsapp_access_token' => 'test-token']);
        $this->switches(['email'], ['email', 'whatsapp']);
        $this->assertRefused($log, 'WhatsApp is switched off for this organisation.');
        $this->switches(['email', 'whatsapp'], ['email']);
        $this->assertRefused($log, 'WhatsApp is switched off for this message.');
        $this->switches(['email', 'whatsapp'], ['whatsapp']);
        $this->assertRefused($log, 'This message is switched off.');

        // Emails off as a whole don't stop WhatsApp.
        $this->switches(['whatsapp'], ['email', 'whatsapp']);
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_a_deleted_accounts_message_is_refused(): void
    {
        $person = $this->makeUser();
        $log = $this->log(['user_id' => $person->id]);
        AccountLifecycle::erase($person->id);

        $this->assertRefused($log->fresh(), 'account was deleted');
    }

    public function test_the_job_asks_again_before_it_sends(): void
    {
        $new = $this->log(['status' => NotificationLog::STATUS_QUEUED, 'error' => null, 'attempts' => 0]);
        $again = $this->log(['status' => NotificationLog::STATUS_QUEUED, 'error' => null]);
        $this->conf(['send_enabled' => false]);
        foreach ([$new, $again] as $log) {
            (new SendNotification($log->id))->handle();
        }
        // One sent again stays failed, so it can be sent once sending is on; a new one is skipped as any other.
        $this->assertSame(['skipped', 'Sending is turned off.', 0], [$new->fresh()->status, $new->fresh()->error, $new->fresh()->attempts]);
        $this->assertSame(['failed', 'Sending is turned off.', 3], [$again->fresh()->status, $again->fresh()->error, $again->fresh()->attempts]);
        $this->conf(['send_enabled' => true]);

        // The account deleted while the message waited.
        $person = $this->makeUser();
        $waiting = $this->log(['status' => NotificationLog::STATUS_QUEUED, 'error' => null, 'attempts' => 0, 'user_id' => $person->id]);
        AccountLifecycle::erase($person->id);
        (new SendNotification($waiting->id))->handle();
        $this->assertSame('skipped', $waiting->fresh()->status);
        $this->assertSame([], $this->sentEmails());
    }

    public function test_switched_off_between_two_tries_it_is_not_tried_again(): void
    {
        Mail::extend('flaky', function () {
            $this->conf(['send_enabled' => false]);
            throw new \RuntimeException('The mail server hung up');
        });
        config(['mail.default' => 'flaky', 'mail.mailers.flaky' => ['transport' => 'flaky']]);
        $log = $this->log(['status' => NotificationLog::STATUS_QUEUED, 'error' => null, 'attempts' => 0]);

        (new SendNotification($log->id))->handle();

        $this->assertSame(['failed', 'The mail server hung up', 1], [$log->fresh()->status, $log->fresh()->error, $log->fresh()->attempts]);
    }

    public function test_a_long_list_of_failed_messages_asks_the_switches_once(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/notifications/logs/data?length=100')->assertOk();

            return count(DB::getQueryLog());
        };
        $this->log();
        $queries(); // warms the caches
        $one = $queries();
        foreach (range(1, 20) as $i) {
            $this->log();
        }
        $this->assertSame($one, $queries());
    }
}
