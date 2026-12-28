<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\NotificationForms;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\Fixtures\PigeonChannel;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** The channels: a new one is one class and one line, and each follows only its own switch. */
class ChannelsTest extends TestCase
{
    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = $this->makeOrganisation();
        Messages::declare('shop.order.cancelled', [
            'on' => 'shop.order.cancelled',
            'to' => fn () => ['email' => 'rahul@example.test', 'roof' => 'Park Street 7', 'name' => 'Rahul Sen'],
            'values' => fn () => ['name' => 'Rahul Sen'],
            'label' => 'Order cancelled',
            'email' => ['subject' => 'Cancelled', 'body' => 'Dear {{name}}'],
            'short' => ['text' => 'Cancelled, {{name}}'],
        ]);
    }

    private function fire(): void
    {
        Hook::fire('shop.order.cancelled', (object) ['organisation_id' => $this->organisation->id]);
    }

    private function save(array $sendBy, array $message): void
    {
        OrganisationChannels::save($this->organisation->id, ['send_by' => $sendBy, OrganisationChannels::fieldId('shop.order.cancelled') => $message], null);
    }

    /** @return array<int, array<int, string|null>> channel, status, error */
    private function logs(): array
    {
        return NotificationLog::query()->orderBy('id')->get()->map(fn (NotificationLog $log) => [$log->channel, $log->status, $log->error])->all();
    }

    public function test_the_settings_page_reads_as_before(): void
    {
        $option = fn (string $field) => collect(NotificationForms::channels()['fields'])->firstWhere('id', $field)['options'];
        $mobile = ['value' => 'mobile', 'label' => 'Mobile', 'hint' => 'Coming soon', 'disabled' => true];

        $this->assertSame([
            ['value' => 'email', 'label' => 'Email', 'hint' => 'Free'],
            ['value' => 'whatsapp', 'label' => 'WhatsApp', 'hint' => 'Free for now, charged later. Starts once set up on the platform'],
            $mobile,
        ], $option('send_by'));
        $this->assertSame([
            ['value' => 'email', 'label' => 'Email'],
            ['value' => 'whatsapp', 'label' => 'WhatsApp', 'hint' => 'Email only', 'disabled' => true],
            $mobile,
        ], $option(OrganisationChannels::fieldId('payment.rejected')));
        app(NotificationTypes::class)->register('payment.receipt', ['required' => true, 'defaults' => ['email' => ['subject' => 'x', 'body' => 'x']]]);
        $this->assertSame(['value' => 'email', 'label' => 'Email', 'hint' => 'Always sent', 'disabled' => true], $option(OrganisationChannels::fieldId('payment.receipt'))[0]);

        // Registered the old way: recommended for WhatsApp only.
        app(NotificationTypes::class)->register('payment.verified', ['defaults' => ['email' => ['subject' => 'x', 'body' => 'x']], 'whatsapp' => ['text' => 'x', 'recommended' => true]]);
        $this->assertSame([
            ['value' => 'email', 'label' => 'Email'],
            ['value' => 'whatsapp', 'label' => 'WhatsApp', 'badge' => 'Recommended'],
            $mobile,
        ], $option(OrganisationChannels::fieldId('payment.verified')));
        $this->assertSame('Which channels each message goes by. We mark the ones we recommend.', collect(NotificationForms::channels()['fields'])->firstWhere('id', 'module_payment')['description']);

        ConfProvider::from(Module::NOTIFICATIONS)->update(['whatsapp_enabled' => true, 'whatsapp_phone_number_id' => '1', 'whatsapp_access_token' => 'x']);
        $this->assertSame('Free for now, charged later', $option('send_by')[1]['hint']);
    }

    public function test_a_channel_added_by_another_module_works_with_no_other_change(): void
    {
        Channels::add($pigeon = new PigeonChannel);
        $this->seed(NotificationsSeeder::class);
        $this->actingAs($this->memberOf($this->organisation, 'admin'));
        $url = '/notifications/settings/'.$this->organisation->uid.'/channels';
        $field = OrganisationChannels::fieldId('shop.order.cancelled');

        // On the page, off to start.
        $fields = collect(NotificationForms::channels()['fields'])->keyBy('id');
        $this->assertContains(['value' => 'pigeon', 'label' => 'Pigeon'], $fields['send_by']['options']);
        $this->assertContains(['value' => 'pigeon', 'label' => 'Pigeon'], $fields[$field]['options']);
        $this->fire();
        $this->assertSame([['email', 'sent', null]], $this->logs());

        // Switched on there: it goes out, and is listed under its name.
        $this->putJson($url, ['send_by' => ['email', 'pigeon'], $field => ['email', 'pigeon']])->assertOk()->assertJsonPath("data.{$field}", ['email', 'pigeon']);
        $this->fire();
        $this->assertSame([['Park Street 7', 'Cancelled, Rahul Sen']], $pigeon->flown);
        $this->assertSame(['pigeon', 'sent', null], $this->logs()[2]);
        $this->assertNotNull(NotificationLog::query()->latest('id')->first()->sent_at);
        $rows = collect($this->getJson('/notifications/logs/data')->assertOk()->json('response_schema.data'));
        $this->assertSame(['Pigeon', 'Email', 'Email'], $rows->pluck('channel')->all());
        // Its row is only the switch: not a wording on the Templates page.
        $templates = collect($this->getJson('/notifications/templates/data?length=100')->assertOk()->json('response_schema.data'));
        $this->assertSame(['Email'], $templates->pluck('channel')->unique()->values()->all());

        // Not set up on the platform: not sent, nor listed.
        $pigeon->ready = false;
        $this->fire();
        $this->assertCount(4, $this->logs());
        $this->assertCount(1, $pigeon->flown);
    }

    public function test_the_row_of_a_switch_is_no_template(): void
    {
        $this->seed(NotificationsSeeder::class);
        Channels::add(new PigeonChannel);
        $this->save(['email', 'pigeon'], ['email', 'pigeon']);
        $uid = DB::table('notification_templates')->where('channel', 'pigeon')->value('uid');
        $this->actingAs($this->memberOf($this->organisation, 'admin'));

        $this->getJson("/notifications/templates/data/{$uid}")->assertNotFound();
        $this->putJson("/notifications/templates/{$uid}", ['active' => true, 'subject' => 'x', 'body' => 'x'])->assertNotFound();
    }

    public function test_each_channel_follows_only_its_own_switch(): void
    {
        Channels::add(new PigeonChannel);
        $this->save(['email', 'pigeon'], ['pigeon']);
        $this->fire();
        $this->assertSame([['email', 'skipped', 'This message is switched off.'], ['pigeon', 'sent', null]], $this->logs());

        NotificationLog::query()->delete();
        $this->save(['pigeon'], ['email', 'pigeon']);
        $this->fire();
        $this->assertSame([['email', 'skipped', 'Emails are switched off for this organisation.'], ['pigeon', 'sent', null]], $this->logs());

        NotificationLog::query()->delete();
        $this->save(['email'], ['email', 'pigeon']);
        $this->fire();
        $this->save(['email', 'pigeon'], ['email']);
        $this->fire();
        $this->assertSame([['email', 'sent', null], ['email', 'sent', null]], $this->logs());
    }

    public function test_a_message_may_start_on_by_another_channel(): void
    {
        Channels::add($pigeon = new PigeonChannel);
        Messages::declare('shop.order.cancelled', ['default' => ['pigeon']] + Arr::except(Messages::get('shop.order.cancelled'), 'key'));
        // The channel itself is off until the organisation switches it on.
        $this->fire();
        $this->assertSame([], $pigeon->flown);

        DB::table('notification_channels')->insert(['uid' => 'p', 'organisation_id' => $this->organisation->id, 'channel' => 'pigeon', 'active' => true]);
        Templates::ensureFor($this->organisation->id);
        $this->fire();
        $this->assertCount(1, $pigeon->flown);
        $this->assertSame([], $this->sentEmails());
        $this->assertSame(['pigeon'], OrganisationChannels::values($this->organisation->id)[OrganisationChannels::fieldId('shop.order.cancelled')]);
    }
}
