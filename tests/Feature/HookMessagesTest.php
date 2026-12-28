<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\NotificationForms;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Messages declared with foundation's Messages: sent when their hook fires, shown on the screens by themselves. */
class HookMessagesTest extends TestCase
{
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = $this->makeOrganisation();
    }

    private function declare(string $key, array $more = []): void
    {
        Messages::declare($key, $more + [
            'on' => 'shop.order.cancelled',
            'to' => fn ($order) => ['email' => 'rahul@example.test', 'name' => 'Rahul Sen', 'user_id' => 7],
            'values' => fn ($order, array $data, array $person) => ['name' => $person['name'], 'reason' => $data['reason'] ?? 'none'],
            'label' => 'Order cancelled',
            'email' => ['subject' => 'Cancelled for {{name}}', 'body' => 'Why: {{reason}}'],
        ]);
    }

    private function fire(array $data = [], ?Organisation $of = null): void
    {
        Hook::fire('shop.order.cancelled', (object) ['organisation_id' => ($of ?? $this->organisation)->id], $data);
    }

    /** @return string[] the subjects sent, in order */
    private function sent(): array
    {
        return array_map(fn ($email) => $email->getSubject(), $this->sentEmails());
    }

    public function test_one_person(): void
    {
        $this->declare('shop.order.cancelled_by_us', ['ref' => fn () => $this->organisation]);
        $this->fire(['reason' => 'Sold out']);

        $this->assertSame(['Cancelled for Rahul Sen'], $this->sent());
        $this->assertStringContainsString('Why: Sold out', $this->sentEmails()[0]->getHtmlBody());
        $log = NotificationLog::query()->sole();
        $this->assertSame(['shop.order.cancelled_by_us', $this->organisation->id, 'rahul@example.test', 7, $this->organisation->uid, 'sent'],
            [$log->type, $log->organisation_id, $log->recipient, $log->user_id, $log->ref_id, $log->status]);
    }

    public function test_a_list_of_a_few_people_or_nobody(): void
    {
        $this->declare('shop.order.cancelled_for_admins', ['to' => fn () => [['email' => 'asha@example.test', 'name' => 'Asha Roy'], ['email' => 'ravi@example.test', 'name' => 'Ravi Das']]]);
        $this->declare('shop.order.cancelled_for_nobody', ['to' => fn () => null]);
        $this->fire();

        $this->assertSame(['Cancelled for Asha Roy', 'Cancelled for Ravi Das'], $this->sent());
    }

    public function test_only_when_it_applies_and_for_the_organisation_it_names(): void
    {
        $other = $this->makeOrganisation('Other school');
        $this->declare('shop.order.cancelled_by_us', ['when' => fn ($order, array $data) => $data['by'] === 'us', 'organisation' => fn () => $other]);

        $this->fire(['by' => 'them']);
        $this->assertSame(0, NotificationLog::query()->count());
        $this->fire(['by' => 'us']);
        $this->assertSame($other->id, NotificationLog::query()->sole()->organisation_id);
    }

    public function test_one_that_fails_does_not_stop_the_others(): void
    {
        $this->declare('shop.order.broken', ['to' => fn () => throw new \RuntimeException('No such person')]);
        $this->declare('shop.order.cancelled_by_us');
        $this->fire();

        $this->assertSame(['Cancelled for Rahul Sen'], $this->sent());
    }

    public function test_an_error_for_one_person_does_not_stop_the_next(): void
    {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
            $lines[] = $line->message;
        });
        $this->declare('shop.order.cancelled_for_admins', [
            'to' => fn () => [['email' => 'asha@example.test', 'name' => 'Asha Roy'], ['email' => 'ravi@example.test', 'name' => 'Ravi Das']],
            'values' => fn ($order, array $data, array $person) => $person['name'] === 'Asha Roy' ? throw new \RuntimeException('Nothing known of asha@example.test') : ['name' => $person['name']],
        ]);
        $this->fire();

        $this->assertSame(['Cancelled for Ravi Das'], $this->sent());
        $this->assertNotEmpty(preg_grep('/cancelled_for_admins not made for one person: RuntimeException in HookMessagesTest\.php/', $lines));
        $this->assertSame([], preg_grep('/asha@/', $lines));
    }

    public function test_one_without_to_is_sent_by_its_module(): void
    {
        $this->declare('shop.order.cancelled_by_us', ['to' => null]);
        $this->fire();
        $this->assertSame([], $this->sent());

        Notifications::send('shop.order.cancelled_by_us', $this->organisation, ['email' => 'rahul@example.test'], ['name' => 'Rahul Sen']);
        $this->assertSame(['Cancelled for Rahul Sen'], $this->sent());
    }

    /** On or off as declared: for an organisation that never opened its page, one that did, and a new one. */
    public function test_a_new_message_starts_as_declared_for_old_and_new_organisations(): void
    {
        $old = $this->makeOrganisation('Old school');
        Templates::ensureFor($old->id);
        $this->declare('shop.order.on', ['default' => ['email'], 'email' => ['subject' => 'On', 'body' => 'x']]);
        $this->declare('shop.order.off', ['default' => [], 'email' => ['subject' => 'Off', 'body' => 'x']]);

        $this->fire([], $old);
        $this->assertSame(['On'], $this->sent());
        Templates::ensureFor($old->id); // it opened its page: it has rows of its own now
        $this->fire([], $old);
        $new = $this->makeOrganisation('New school');
        Templates::ensureFor($new->id);
        $this->fire([], $new);
        $this->assertSame(['On', 'On', 'On'], $this->sent());
        $this->assertSame([[], ['email']], [$this->switches($new, 'shop.order.off'), $this->switches($new, 'shop.order.on')]);

        // Switched on by one organisation: only there.
        OrganisationChannels::save($new->id, ['send_by' => ['email'], OrganisationChannels::fieldId('shop.order.off') => ['email']], null);
        $this->fire([], $new);
        $this->fire([], $old);
        $this->assertSame(['On', 'On', 'On', 'Off', 'On'], $this->sent());
    }

    /** @return string[] the channels on for a message, as the settings page shows them */
    private function switches(Organisation $organisation, string $type): array
    {
        return OrganisationChannels::values($organisation->id)[OrganisationChannels::fieldId($type)];
    }

    public function test_the_screens_show_it_by_themselves(): void
    {
        $this->seed(NotificationsSeeder::class);
        $this->declare('shop.order.cancelled_by_us', ['short' => ['text' => 'Cancelled: {{reason}}'], 'recommended' => ['email', 'whatsapp'], 'default' => []]);
        $this->actingAs($this->memberOf($this->organisation, 'admin'));

        $row = collect($this->getJson('/notifications/templates/data?length=100')->assertOk()->json('response_schema.data'))->firstWhere('type', 'shop.order.cancelled_by_us');
        $this->assertSame(['Order cancelled', 'Shop', 'Email', 'Off', '1'], [$row['label'], $row['module'], $row['channel'], $row['status_label'], $row['switchable']]);
        $field = collect(NotificationForms::channels()['fields'])->firstWhere('id', OrganisationChannels::fieldId('shop.order.cancelled_by_us'));
        $this->assertSame([
            ['value' => 'email', 'label' => 'Email', 'badge' => 'Recommended'],
            ['value' => 'whatsapp', 'label' => 'WhatsApp', 'badge' => 'Recommended'],
            ['value' => 'mobile', 'label' => 'Mobile', 'hint' => 'Coming soon', 'disabled' => true],
        ], $field['options']);
        // Declared both ways while a module moves over: the new one counts.
        app(NotificationTypes::class)->register('shop.order.cancelled_by_us', ['label' => 'The old way']);
        $this->assertSame('Order cancelled', app(NotificationTypes::class)->all()['shop.order.cancelled_by_us']['label']);
    }
}
