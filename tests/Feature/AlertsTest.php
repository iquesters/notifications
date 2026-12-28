<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Alerts\Alert;
use Iquesters\Notifications\Alerts\AlertChannel;
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Alerts\EmailAlerts;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Jobs\WorkerHeartbeat;
use Iquesters\Notifications\Support\Alerts;
use Iquesters\Notifications\Tests\TestCase;

/** Emails to the people who look after the app when something breaks (setting alert_emails). */
class AlertsTest extends TestCase
{
    private function alertsTo(string $emails): void
    {
        ConfProvider::from(Module::NOTIFICATIONS)->update(['alert_emails' => $emails]);
    }

    public function test_nobody_is_emailed_until_an_address_is_set(): void
    {
        $this->assertFalse(Alerts::raise('x', 'Something broke'));
        $this->assertCount(0, $this->sentEmails());
    }

    public function test_everyone_in_the_setting_is_emailed_once_an_hour_for_the_same_problem(): void
    {
        $this->alertsTo('asha@example.test, team@example.test');

        $this->assertTrue(Alerts::raise('x', 'Something broke', ['Order' => 'ORD-0001']));
        $this->assertFalse(Alerts::raise('x', 'Something broke'));
        $this->assertTrue(Alerts::raise('y', 'Another problem'));
        $emails = $this->sentEmails();
        $this->assertCount(2, $emails);
        $this->assertSame(['asha@example.test', 'team@example.test'], array_map(fn ($a) => $a->getAddress(), $emails[0]->getTo()));
        $this->assertStringContainsString('Something broke', $emails[0]->getSubject());
        $this->assertStringContainsString('Order: ORD-0001', $emails[0]->getTextBody());
        $this->assertStringContainsString('P1: Something broke', $emails[0]->getSubject());

        $this->travel(61)->minutes();
        $this->assertTrue(Alerts::raise('x', 'Something broke'));
    }

    public function test_a_wrong_address_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->alertsTo('asha@example.test, not-an-address');
    }

    public function test_an_error_is_emailed_without_its_own_words(): void
    {
        $this->alertsTo('asha@example.test');

        report(new \RuntimeException('Duplicate entry rahul@example.test'));

        $email = $this->sentEmails()[0];
        $this->assertStringContainsString('P2: An error happened: RuntimeException', $email->getSubject());
        $this->assertStringContainsString('AlertsTest.php', $email->getTextBody());
        $this->assertStringNotContainsString('rahul@example.test', $email->getSubject().$email->getTextBody());
    }

    public function test_a_page_not_found_is_not_a_problem(): void
    {
        $this->alertsTo('asha@example.test');
        $this->get('/no-such-page')->assertNotFound();
        $this->assertCount(0, $this->sentEmails());
    }

    public function test_an_email_that_fails_never_breaks_the_page_and_is_tried_again(): void
    {
        $this->alertsTo('asha@example.test');
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'no-such-transport']]);
        $this->assertFalse(Alerts::raise('x', 'Something broke'));

        config(['mail.default' => 'array']);
        $this->assertTrue(Alerts::raise('x', 'Something broke'));
    }

    public function test_a_stopped_worker_is_told_and_a_running_one_is_not(): void
    {
        $this->alertsTo('asha@example.test');
        config(['queue.default' => 'database']);
        Queue::fake();

        $this->artisan('notifications:check-worker')->assertSuccessful();
        Queue::assertPushed(WorkerHeartbeat::class, 1);
        $this->travel(5)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(0, $this->sentEmails());

        $this->travel(11)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertStringContainsString('The job worker has stopped', $this->sentEmails()[0]->getSubject());

        // It runs again: the heartbeat is answered.
        (new WorkerHeartbeat)->handle();
        $this->assertNull(Cache::get(WorkerHeartbeat::WAITING));
        $this->travel(2)->hours();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(1, $this->sentEmails());
    }

    public function test_how_long_the_worker_may_be_late_is_a_setting(): void
    {
        $this->alertsTo('asha@example.test');
        ConfProvider::from(Module::NOTIFICATIONS)->update(['worker_late_minutes' => 30]);
        config(['queue.default' => 'database']);
        Queue::fake();

        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->travel(29)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(0, $this->sentEmails());

        $this->travel(2)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(1, $this->sentEmails());
    }

    public function test_the_queue_of_messages_to_everyone_is_checked_too(): void
    {
        $this->alertsTo('asha@example.test');
        ConfProvider::from(Module::NOTIFICATIONS)->update(['use_queue' => true]);
        config(['queue.default' => 'database']);
        Queue::fake();

        // No module has such a message: a worker without that queue is fine.
        $this->artisan('notifications:check-worker')->assertSuccessful();
        Queue::assertPushed(WorkerHeartbeat::class, 1);
        Cache::forget(WorkerHeartbeat::WAITING);
        Queue::fake();
        Messages::declare('shop.closed', ['on' => 'shop.closed', 'everyone' => true, 'to' => fn () => [], 'label' => 'The shop is closed', 'email' => ['subject' => 'Closed', 'body' => 'Closed']]);

        $this->artisan('notifications:check-worker')->assertSuccessful();
        Queue::assertPushedOn('default-everyone', WorkerHeartbeat::class, fn (WorkerHeartbeat $job) => $job->waiting === WorkerHeartbeat::WAITING_EVERYONE);
        Queue::assertPushed(WorkerHeartbeat::class, 2);

        // The worker listens to the app's own queue only.
        (new WorkerHeartbeat)->handle();
        $this->travel(16)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(1, $this->sentEmails());
        $this->assertStringContainsString('default-everyone', $this->sentEmails()[0]->toString());
        // The app's own queue stops as well: an alert of its own.
        $this->travel(16)->minutes();
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertCount(2, $this->sentEmails());

        // A long message to everyone is being sent: the heartbeat is behind it, but the worker runs.
        (new SendNotification(0))->onQueue('default')->handle();
        $this->assertNotNull(Cache::get(WorkerHeartbeat::WAITING_EVERYONE));
        (new SendNotification(0, untriedOnly: true))->onQueue('default-everyone')->handle();
        $this->assertNull(Cache::get(WorkerHeartbeat::WAITING_EVERYONE));

        // Switched off: nothing waits there any more.
        ConfProvider::from(Module::NOTIFICATIONS)->update(['use_queue' => false]);
        $this->artisan('notifications:check-worker')->assertSuccessful();
        $this->assertNull(Cache::get(WorkerHeartbeat::WAITING_EVERYONE));
    }

    public function test_another_channel_gets_only_the_priorities_it_wants_and_one_failing_never_stops_the_others(): void
    {
        $this->alertsTo('asha@example.test');
        $chat = new class implements AlertChannel
        {
            public array $got = [];

            public bool $broken = false;

            public function name(): string
            {
                return 'chat';
            }

            public function isReady(): bool
            {
                return true;
            }

            public function from(): AlertPriority
            {
                return AlertPriority::P0;
            }

            public function send(Alert $alert): void
            {
                if ($this->broken) {
                    throw new \RuntimeException('The chat is down');
                }
                $this->got[] = $alert->subject();
            }
        };
        Alerts::channel($chat);
        try {
            Alerts::raise('a', 'A page failed', priority: AlertPriority::P2);
            $this->assertSame([], $chat->got);
            Alerts::raise('b', 'All is down', priority: AlertPriority::P0);
            $this->assertCount(1, $chat->got);
            $this->assertStringContainsString('P0: All is down', $chat->got[0]);

            $chat->broken = true;
            $this->assertTrue(Alerts::raise('c', 'Down again', priority: AlertPriority::P0));
            $this->assertCount(3, $this->sentEmails());
            // The email failed too: nobody was told, so the next one tries again.
            $this->alertsTo('');
            $this->assertFalse(Alerts::raise('d', 'Still down', priority: AlertPriority::P0));
            $chat->broken = false;
            $this->assertTrue(Alerts::raise('d', 'Still down', priority: AlertPriority::P0));
        } finally {
            (new \ReflectionProperty(Alerts::class, 'channels'))->setValue(null, ['email' => new EmailAlerts]);
        }
    }

    public function test_a_script_can_raise_one(): void
    {
        $this->alertsTo('asha@example.test');
        $this->artisan('notifications:alert', ['title' => 'The nightly backup failed', '--detail' => 'mysqldump stopped'])->assertSuccessful();
        $this->assertStringContainsString('Details: mysqldump stopped', $this->sentEmails()[0]->getTextBody());
    }

    public function test_the_command_says_when_nothing_was_sent(): void
    {
        $this->artisan('notifications:alert', ['title' => 'The backup failed'])->assertFailed(); // nobody is set
        $this->alertsTo('asha@example.test');
        $this->artisan('notifications:alert', ['title' => 'The backup failed', '--priority' => 'P9'])->assertExitCode(2);
        $this->assertCount(0, $this->sentEmails());

        $this->artisan('notifications:alert', ['title' => 'The backup failed', '--priority' => 'p0'])->assertSuccessful();
        $this->assertStringContainsString('P0: The backup failed', $this->sentEmails()[0]->getSubject());
        $this->artisan('notifications:alert', ['title' => 'The backup failed'])->assertFailed(); // sent a moment ago
    }

    public function test_an_error_on_a_page_says_which_page_but_not_what_was_in_its_address(): void
    {
        $this->alertsTo('asha@example.test');
        Route::get('broken-page/{token}', fn () => throw new \RuntimeException('No'));

        // A page, not a command (tests run in the console).
        (fn () => $this->isRunningInConsole = false)->call($this->app);

        $this->get('/broken-page/s3cret-link?email=rahul@example.test')->assertStatus(500);

        $text = $this->sentEmails()[0]->getTextBody();
        $this->assertStringContainsString('Where: GET /broken-page/{token}', $text);
        $this->assertStringNotContainsString('s3cret-link', $text);
        $this->assertStringNotContainsString('rahul', $text);
    }

    public function test_the_same_problem_waits_as_long_as_the_setting_says(): void
    {
        $this->alertsTo('asha@example.test');
        ConfProvider::from(Module::NOTIFICATIONS)->update(['alert_repeat_minutes' => 10]);
        $this->assertTrue(Alerts::raise('x', 'Something broke'));
        $this->travel(9)->minutes();
        $this->assertFalse(Alerts::raise('x', 'Something broke'));
        $this->travel(2)->minutes();
        $this->assertTrue(Alerts::raise('x', 'Something broke'));
    }
}
