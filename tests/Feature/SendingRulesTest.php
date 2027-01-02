<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\Renderer;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\TestCase;

/** When a message goes out, when it doesn't, and what the log says when sending fails. */
class SendingRulesTest extends TestCase
{
    private function send(?int $organisationId, array $values = []): void
    {
        Notifications::send('payment.rejected', $organisationId, ['email' => 'rahul@example.test', 'name' => 'Rahul Sen'], $values + [
            'name' => 'Rahul Sen', 'reference' => 'ORD-0001', 'reason' => 'Not in the statement', 'pay_url' => 'https://example.test/pay/1',
        ]);
    }

    private function breakTheMailServer(): void
    {
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'no-such-transport']]);
    }

    private function signInCode(array $more = []): void
    {
        app(NotificationTypes::class)->register('auth.sign_in_code', $more + [
            'label' => 'Sign-in code', 'platform' => true, 'required' => true, 'secret' => ['code'],
            'defaults' => ['email' => ['subject' => 'Your code', 'body' => 'Your code: {{code}}']],
        ]);
    }

    public function test_nothing_goes_out_when_the_change_that_caused_it_is_rolled_back(): void
    {
        $organisation = $this->makeOrganisation();
        try {
            DB::transaction(function () use ($organisation) {
                $this->send($organisation->id);
                throw new \RuntimeException('The payment was not saved');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([0, []], [NotificationLog::query()->count(), $this->sentEmails()]);

        DB::transaction(function () use ($organisation) {
            $this->send($organisation->id);
            $this->assertSame([], $this->sentEmails(), 'only once it is saved');
        });
        $this->assertCount(1, $this->sentEmails());
    }

    public function test_sending_turned_off_skips_all_but_a_required_message(): void
    {
        $this->signInCode();
        ConfProvider::from(Module::NOTIFICATIONS)->update(['send_enabled' => false]);

        $this->send($this->makeOrganisation()->id);
        $log = NotificationLog::query()->sole();
        $this->assertSame(['skipped', 'Sending is turned off.', 0], [$log->status, $log->error, $log->attempts]);
        $this->assertSame([], $this->sentEmails());

        Notifications::sendNow('auth.sign_in_code', null, ['email' => 'rahul@example.test'], ['code' => '482913']);
        $this->assertCount(1, $this->sentEmails());
    }

    public function test_a_message_nobody_declared_breaks_nothing(): void
    {
        Notifications::send('payment.no_such_message', $this->makeOrganisation()->id, ['email' => 'rahul@example.test']);

        $this->assertSame([0, []], [NotificationLog::query()->count(), $this->sentEmails()]);
    }

    /** A long name fills the subject past what the log's column holds. */
    public function test_a_very_long_subject_is_sent_once_and_logged_as_sent(): void
    {
        $this->send($this->makeOrganisation()->id, ['reference' => str_repeat('Annual Meet ', 25)]);

        $this->assertCount(1, $this->sentEmails());
        $log = NotificationLog::query()->sole();
        $this->assertSame([NotificationLog::STATUS_SENT, 1, 255], [$log->status, $log->attempts, mb_strlen($log->subject)]);
    }

    public function test_through_a_queue_the_worker_tries_again_and_the_last_failure_is_kept(): void
    {
        $organisation = $this->makeOrganisation();
        $log = NotificationLog::create(['organisation_id' => $organisation->id, 'type' => 'payment.rejected', 'channel' => 'email', 'recipient' => 'rahul@example.test', 'variables' => ['name' => 'Rahul Sen']]);
        $this->breakTheMailServer();

        $job = (new SendNotification($log->id))->withFakeQueueInteractions();
        $error = null;
        try {
            $job->handle();
        } catch (\Throwable $error) {
        }
        $this->assertNotNull($error, 'handed back to the worker, which tries again later');
        $this->assertSame([NotificationLog::STATUS_QUEUED, 1], [$log->fresh()->status, $log->fresh()->attempts]);

        $job->failed($error);
        $this->assertSame([NotificationLog::STATUS_FAILED, $error->getMessage()], [$log->fresh()->status, $log->fresh()->error]);
    }

    public function test_a_code_that_cannot_be_sent_tells_the_caller_and_is_not_kept(): void
    {
        $this->signInCode();
        $this->breakTheMailServer();
        try {
            Notifications::sendNow('auth.sign_in_code', null, ['email' => 'rahul@example.test'], ['code' => '482913']);
            $this->fail('The caller has to know.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be sent', $e->getMessage());
        }
        $log = NotificationLog::query()->sole();
        $this->assertSame([NotificationLog::STATUS_FAILED, 1, '••••'], [$log->status, $log->attempts, $log->variables['code']]);
        $this->assertStringNotContainsString('482913', json_encode([DB::table('notification_logs')->get(), DB::table('notification_log_metas')->get()]));
    }

    public function test_the_platforms_wording_follows_the_module_until_a_super_admin_changes_it(): void
    {
        $subject = fn () => NotificationTemplate::query()->whereNull('organisation_id')->where('type', 'auth.sign_in_code')->sole()->subject;
        $this->signInCode();
        Templates::syncDefaults();
        $this->signInCode(['defaults' => ['email' => ['subject' => 'Your new code', 'body' => '{{code}}']]]);
        Templates::syncDefaults();
        $this->assertSame('Your new code', $subject());

        NotificationTemplate::query()->where('type', 'auth.sign_in_code')->update(['subject' => 'Ours', 'customised' => true]);
        Templates::syncDefaults();
        $this->assertSame('Ours', $subject());
    }

    public function test_wording_cannot_carry_html_or_a_script_link(): void
    {
        $html = Renderer::html("<script>alert(1)</script>\n\nHello {{name}} {{unknown}}\n\n[Open](javascript:alert(1))", ['name' => '**Rahul** <i>Sen</i>']);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        // A value is never formatting either, and a placeholder without a value is left out.
        $this->assertStringContainsString('**Rahul** &lt;i&gt;Sen&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('unknown', $html);
        // Its line breaks stay; that is all.
        $this->assertStringContainsString("<p>Bring your pass.<br>\n&lt;b&gt;Lunch&lt;/b&gt; is at 1 PM.</p>", Renderer::html('{{message}}', ['message' => "Bring your pass.\n<b>Lunch</b> is at 1 PM.\n"]));
        // So do a value's outer spaces.
        $this->assertStringContainsString('Now updated. Your donation', Renderer::html('{{changed}}Your donation', ['changed' => 'Now updated. ']));
    }

    /** Opening the page makes an organisation's copies: the system did, not the admin who opened it. */
    public function test_templates_made_by_themselves_say_the_system_made_them(): void
    {
        $this->seed(NotificationsSeeder::class);
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'))->getJson('/notifications/templates/data')->assertOk();

        $template = NotificationTemplate::query()->where('organisation_id', $organisation->id)->firstOrFail();
        $this->assertSame([Author::SYSTEM, Author::SYSTEM], [$template->created_by, $template->updated_by]);
    }
}
