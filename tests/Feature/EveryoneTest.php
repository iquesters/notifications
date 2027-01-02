<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Jobs\SendToEveryoneJob;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\NotificationForms;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\Fixtures\PigeonChannel;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Messages to everyone: closed until there is a queue (use_queue), then one line and one job for each person and channel, once. */
class EveryoneTest extends TestCase
{
    private const MESSAGE = 'shop.closed';

    private Organisation $organisation;

    /** @var array<int, array<string, mixed>> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = $this->makeOrganisation();
        $this->people = [$this->person('asha'), $this->person('ravi')];
        Messages::declare(self::MESSAGE, [
            'on' => 'shop.closed',
            'everyone' => true,
            'to' => function () {
                yield from $this->people;
            },
            'values' => fn ($organisation, array $data, array $person) => ['name' => $person['name'], 'shop' => $organisation->name],
            'organisation' => fn ($organisation) => $organisation,
            'label' => 'The shop is closed',
            'email' => ['subject' => '{{shop}} is closed', 'body' => 'Dear {{name}}'],
            'short' => ['text' => '{{shop}} is closed'],
        ]);
    }

    private function person(string $name, array $more = []): array
    {
        return $more + ['email' => "{$name}@example.test", 'name' => ucfirst($name)];
    }

    private function openQueue(bool $open = true): void
    {
        ConfProvider::from(Module::NOTIFICATIONS)->update(['use_queue' => $open]);
    }

    private function fire(): void
    {
        Hook::fire('shop.closed', $this->organisation);
    }

    /** @return string[] who got an email, in order */
    private function reached(): array
    {
        return array_map(fn ($email) => $email->getTo()[0]->getAddress(), $this->sentEmails());
    }

    public function test_closed_nothing_is_saved_or_sent(): void
    {
        Queue::fake();
        $this->fire();
        // One made while the queue was open does nothing either.
        (new SendToEveryoneJob(self::MESSAGE, $this->organisation, []))->handle();

        Queue::assertNothingPushed();
        $this->assertSame([0, []], [NotificationLog::query()->count(), $this->sentEmails()]);
    }

    public function test_a_change_that_is_rolled_back_queues_nothing(): void
    {
        $this->openQueue();
        Queue::fake();
        try {
            DB::transaction(function () {
                $this->fire();
                throw new \RuntimeException('The change was not saved');
            });
        } catch (\RuntimeException) {
        }
        Queue::assertNothingPushed();

        DB::transaction(fn () => $this->fire());
        Queue::assertPushed(SendToEveryoneJob::class, fn (SendToEveryoneJob $job) => $job->afterCommit === true);
    }

    public function test_closed_its_switches_are_greyed_out_and_stay_as_they_are(): void
    {
        $this->seed(NotificationsSeeder::class);
        $this->actingAs($this->memberOf($this->organisation, 'admin'));
        $field = OrganisationChannels::fieldId(self::MESSAGE);
        $options = collect(NotificationForms::channels()['fields'])->firstWhere('id', $field)['options'];
        $this->assertSame([['Coming soon', true]], collect($options)->map(fn ($o) => [$o['hint'], $o['disabled']])->unique()->all());
        $this->assertSame([], OrganisationChannels::values($this->organisation->id)[$field]);

        // Saving either page changes neither switch.
        $this->putJson('/notifications/settings/'.$this->organisation->uid.'/channels', ['send_by' => ['email'], $field => ['whatsapp']])->assertOk();
        $row = NotificationTemplate::query()->where('organisation_id', $this->organisation->id)->where('type', self::MESSAGE)->sole();
        $this->putJson("/notifications/templates/{$row->uid}", ['active' => false, 'subject' => 'Closed', 'body' => 'x'])->assertOk()
            ->assertJsonPath('data.status_label', 'Coming soon')->assertJsonPath('data.switchable', '0')->assertJsonPath('data.waits', 'soon');
        $this->assertSame([true, 'Closed'], [$row->fresh()->active, $row->fresh()->subject]);

        // On the Templates page too: greyed out in place of the tick.
        [$tick, $waits] = NotificationForms::template()['fields'];
        $this->assertSame([['switchable', '1'], ['switchable', '0']], [array_values($tick['showWhen']), array_values($waits['showWhen'])]);
        $this->assertSame([['value' => 'soon', 'label' => 'Coming soon', 'disabled' => true]], $waits['options']);
        $this->assertSame('Off: the email of this message isn\'t sent (it shows as skipped in Sent messages).', $tick['helperText']);

        // Open: on as declared, and switched like any other.
        $this->openQueue();
        $this->getJson("/notifications/templates/data/{$row->uid}")->assertOk()->assertJsonPath('response_schema.data.switchable', '1')->assertJsonPath('response_schema.data.waits', null);
        $this->assertSame(['email'], OrganisationChannels::values($this->organisation->id)[$field]);
        $this->assertSame(['value' => 'email', 'label' => 'Email'], collect(NotificationForms::channels()['fields'])->firstWhere('id', $field)['options'][0]);
        $this->putJson('/notifications/settings/'.$this->organisation->uid.'/channels', ['send_by' => ['email'], $field => []])->assertOk();
        $this->fire();
        $this->assertSame(0, NotificationLog::query()->count(), 'switched off: not a line for every person');
    }

    public function test_open_everyone_gets_it_through_a_queue_of_its_own(): void
    {
        $this->openQueue();
        Queue::fake();
        $this->people = array_map(fn (int $i) => $this->person("person{$i}"), range(1, 230));
        $this->fire();
        $this->assertSame(0, NotificationLog::query()->count(), 'the page only leaves one job');
        Queue::assertPushedOn('default-everyone', SendToEveryoneJob::class);

        Queue::pushed(SendToEveryoneJob::class)->sole()->handle();
        Queue::assertPushed(SendNotification::class, 230);
        Queue::assertPushedOn('default-everyone', SendNotification::class);
        $this->assertSame([230, 230], [NotificationLog::query()->where('status', 'queued')->count(), NotificationLog::query()->distinct()->count('once_key')]);

        Queue::pushed(SendNotification::class)->first()->handle();
        $log = NotificationLog::query()->orderBy('id')->first();
        $this->assertSame(['sent', 'TTV Alumni is closed', 'person1@example.test', $this->organisation->id, $this->organisation->uid],
            [$log->status, $log->subject, $log->recipient, $log->organisation_id, $log->ref_id]);
    }

    public function test_a_person_can_get_it_by_some_channels_only(): void
    {
        $this->openQueue();
        Queue::fake();
        $this->people = [$this->person('asha', ['channels' => ['email']]), $this->person('ravi', ['channels' => ['whatsapp']]), $this->person('mira')];
        (new SendToEveryoneJob(self::MESSAGE, $this->organisation, []))->handle();

        // WhatsApp isn't set up here: nobody gets it by email instead.
        $this->assertSame(['asha@example.test', 'mira@example.test'], NotificationLog::query()->orderBy('id')->pluck('recipient')->all());
        Queue::assertPushed(SendNotification::class, 2);

        // One given wrongly doesn't stop those after it.
        $this->people = [$this->person('mina', ['channels' => 'email']), $this->person('tara')];
        try {
            (new SendToEveryoneJob(self::MESSAGE, $this->organisation, []))->handle();
            $this->fail('The queue must hear of it.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1 not made', $e->getMessage());
        }
        $this->assertSame('tara@example.test', NotificationLog::query()->latest('id')->value('recipient'));
    }

    public function test_run_twice_or_booked_twice_each_address_gets_it_once(): void
    {
        $this->openQueue();
        $this->people[] = $this->person('asha', ['email' => ' Asha@Example.test ', 'name' => 'Asha again']);
        $job = new SendToEveryoneJob(self::MESSAGE, $this->organisation, []);

        // Cut off after the first person, then tried again.
        $everyone = $this->people;
        $this->people = [$everyone[0]];
        $job->handle();
        $this->people = $everyone;
        $job->handle();
        unserialize(serialize($job))->handle();
        $this->assertSame(['asha@example.test', 'ravi@example.test'], $this->reached());
        $this->assertSame(2, NotificationLog::query()->count());

        // Something else that happens later is a message of its own.
        $this->fire();
        $this->assertCount(4, $this->reached());
    }

    public function test_cut_off_before_a_saved_line_was_queued_it_is_queued_later_and_sent_once(): void
    {
        $this->openQueue();
        // Asha booked twice, the second time a hundred people later.
        $this->people = [$this->person('asha'), ...array_map(fn (int $i) => $this->person("person{$i}"), range(1, 100)), $this->person('asha')];
        $job = new SendToEveryoneJob(self::MESSAGE, $this->organisation, []);
        Queue::fake();
        $job->handle();
        $before = Queue::pushed(SendNotification::class);
        // Two were tried already; for all this job can see, the others were never queued.
        NotificationLog::query()->where('recipient', 'person1@example.test')->update(['attempts' => 1]);
        NotificationLog::query()->where('recipient', 'person2@example.test')->update(['status' => NotificationLog::STATUS_FAILED, 'attempts' => 3]);
        Queue::fake();
        $job->handle();
        $after = Queue::pushed(SendNotification::class);
        $this->assertSame([101, 99, 99], [$before->count(), $after->count(), $after->pluck('logId')->unique()->count()]);
        $this->assertSame(101, NotificationLog::query()->count());

        // They were queued after all: the second job of a line sends nothing, also while the first is still at it.
        $asha = NotificationLog::query()->where('recipient', 'asha@example.test')->sole();
        $jobs = $before->concat($after)->where('logId', $asha->id);
        $this->assertCount(2, $jobs);
        $jobs->each->handle();
        $this->assertSame(['asha@example.test'], $this->reached());
        $busy = NotificationLog::query()->where('recipient', 'person1@example.test')->sole();
        $before->firstWhere('logId', $busy->id)->handle();
        $this->assertSame([['asha@example.test'], 1], [$this->reached(), $busy->fresh()->attempts]);
        // Nothing left to queue for Asha.
        Queue::fake();
        $job->handle();
        Queue::assertNotPushed(SendNotification::class, fn (SendNotification $one) => $one->logId === $asha->id);
    }

    public function test_an_error_for_one_person_does_not_stop_the_others_and_only_they_are_tried_again(): void
    {
        $this->openQueue();
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
            $lines[] = $line->message;
        });
        $good = $this->people;
        $this->people = [$good[0], ['email' => 'mina@example.test'], $good[1]]; // no name: her values can't be made
        $job = new SendToEveryoneJob(self::MESSAGE, $this->organisation, []);
        try {
            $job->handle();
            $this->fail('The queue must hear of it, to try again.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Message shop.closed: 1 not made, see the errors before this one.', $e->getMessage());
        }
        $this->assertSame(['asha@example.test', 'ravi@example.test'], $this->reached());
        $this->assertSame(2, NotificationLog::query()->count());
        $this->assertNotEmpty(preg_grep('/shop\.closed not made for one person: ErrorException in EveryoneTest\.php/', $lines));
        $this->assertSame([], preg_grep('/mina@/', $lines));

        $this->people[1]['name'] = 'Mina';
        $job->handle();
        $this->assertSame(['asha@example.test', 'ravi@example.test', 'mina@example.test'], $this->reached());
    }

    public function test_by_every_channel_that_is_on_and_skipped_without_an_address(): void
    {
        $this->openQueue();
        Channels::add($pigeon = new PigeonChannel);
        Templates::ensureFor($this->organisation->id);
        OrganisationChannels::save($this->organisation->id, ['send_by' => ['email', 'pigeon'], OrganisationChannels::fieldId(self::MESSAGE) => ['email', 'pigeon']], null);
        $this->people = [$this->person('asha', ['roof' => 'Park Street 7']), $this->person('ravi', ['email' => '', 'user_id' => 7]), $this->person('mina', ['email' => null, 'user_id' => 8])];
        $this->fire();

        $this->assertSame(['asha@example.test'], $this->reached());
        $this->assertSame([['Park Street 7', 'TTV Alumni is closed']], $pigeon->flown);
        $this->assertSame([7, 8], NotificationLog::query()->where('channel', 'email')->where('error', 'No email address.')->orderBy('id')->pluck('user_id')->all());
    }

    /** The one message to a person and the ones to everyone don't touch: only these have a key. */
    public function test_other_messages_have_no_key(): void
    {
        NotificationLog::create(['type' => 'payment.rejected', 'channel' => 'email', 'recipient' => 'a@example.test']);
        NotificationLog::create(['type' => 'payment.rejected', 'channel' => 'email', 'recipient' => 'a@example.test']);

        $this->assertSame(2, NotificationLog::query()->whereNull('once_key')->count());
    }
}
