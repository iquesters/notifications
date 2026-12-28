<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Testing\StopsMigrations;
use Iquesters\Notifications\Models\NotificationChannel;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** The WhatsApp switches move from the channel's list to rows of their own: what goes out by WhatsApp stays the same. */
class SwitchesMigrationTest extends TestCase
{
    use StopsMigrations;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = $this->makeOrganisation();
    }

    private function migration(string $name = '2026_12_28_000001_notification_switches_per_channel'): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }

    private function template(string $type, array $values, ?int $organisationId = null): NotificationTemplate
    {
        return NotificationTemplate::create($values + ['organisation_id' => $organisationId, 'type' => $type, 'channel' => 'email', 'subject' => 'x', 'body' => 'x']);
    }

    private function whatsApp(array $settings, ?Organisation $of = null): NotificationChannel
    {
        return NotificationChannel::create(['organisation_id' => ($of ?? $this->organisation)->id, 'channel' => 'whatsapp', 'active' => true, 'settings' => $settings]);
    }

    /** @return array<string, bool> message => on by WhatsApp */
    private function rows(): array
    {
        return NotificationTemplate::query()->where('organisation_id', $this->organisation->id)->where('channel', 'whatsapp')->orderBy('type')->pluck('active', 'type')->all();
    }

    /**
     * Every state a message can be in: in WhatsApp's list or not, its email on or off, by the
     * organisation or by a super-admin, with the organisation's own wording or the platform's.
     */
    public function test_what_goes_out_by_whatsapp_today_goes_out_after_it_and_nothing_else(): void
    {
        $types = [];
        $expected = [];
        foreach ([true, false] as $listed) {
            foreach ([true, false] as $own) {
                foreach ([true, false] as $customised) {
                    foreach ([true, false, null] as $platform) {
                        $type = 'shop.case_'.count($expected);
                        app(NotificationTypes::class)->register($type, ['defaults' => ['email' => ['subject' => 'x', 'body' => 'x']], 'whatsapp' => ['text' => 'x']]);
                        $this->template($type, ['active' => $own, 'customised' => $customised], $this->organisation->id);
                        if ($platform !== null) {
                            $this->template($type, ['active' => $platform]);
                        }
                        if ($listed) {
                            $types[] = $type;
                        }
                        // The version before: in the list, and the email's switch (Templates::effective()) not off.
                        $email = $own && ($customised || $platform !== false);
                        $expected[$type] = $listed && $email;
                    }
                }
            }
        }
        $this->whatsApp(['types' => $types]);
        $emails = DB::table('notification_templates')->orderBy('id')->get();
        $this->migration()->up();

        $this->assertEquals($expected, $this->rows());
        $this->assertSame($expected, array_map(fn (string $type) => OrganisationChannels::messageOn($type, Channels::get('whatsapp'), $this->organisation->id), array_combine(array_keys($expected), array_keys($expected))));
        $this->assertEquals($emails, DB::table('notification_templates')->where('channel', 'email')->orderBy('id')->get(), 'the emails as they were');
        $made = DB::table('notification_templates')->where('channel', 'whatsapp')->first();
        $this->assertSame(['', null, 0, 0], [$made->body, $made->subject, (int) $made->created_by, (int) $made->updated_by]);
    }

    public function test_an_organisation_without_the_list_and_another_ones_are_left_alone(): void
    {
        $other = $this->makeOrganisation('Other school');
        $this->template('payment.rejected', ['active' => true], $other->id);
        $this->whatsApp(['types' => ['payment.rejected']]);
        $this->whatsApp([], $other);
        $this->template('payment.rejected', ['active' => true], $this->makeOrganisation('No WhatsApp')->id);
        // Settings locked with another app's key (a copied database): nothing to read, nothing breaks.
        DB::table('notification_channels')->insert(['uid' => 'locked', 'organisation_id' => $this->makeOrganisation('Copied')->id, 'channel' => 'whatsapp', 'settings' => 'locked', 'active' => true]);

        $this->migration()->up();
        $this->assertSame([$this->organisation->id], NotificationTemplate::query()->where('channel', 'whatsapp')->pluck('organisation_id')->all());
    }

    public function test_it_can_stop_halfway_run_again_and_be_undone(): void
    {
        $this->template('shop.a', ['active' => true], $this->organisation->id);
        $this->template('shop.b', ['active' => true], $this->organisation->id);
        $channel = $this->whatsApp(['types' => ['shop.b', 'shop.a']]);

        $this->stopAndRunAgain($this->migration(), '/^insert into `notification_templates`/');
        $this->assertSame(['shop.a' => true, 'shop.b' => true], $this->rows());
        $this->migration()->up();
        $this->assertCount(2, $this->rows());

        // Not saved since: the list is as it was.
        $this->migration()->down();
        $this->assertSame([[], ['shop.b', 'shop.a']], [$this->rows(), $channel->fresh()->setting('types')]);
        $this->assertSame(2, NotificationTemplate::query()->count());
    }

    public function test_undone_after_the_organisation_saved_its_page_the_list_says_what_it_chose(): void
    {
        foreach (['shop.a', 'shop.b'] as $type) {
            app(NotificationTypes::class)->register($type, ['defaults' => ['email' => ['subject' => 'x', 'body' => 'x']], 'whatsapp' => ['text' => 'x']]);
        }
        $channel = $this->whatsApp(['types' => ['shop.a'], 'other' => 'kept']);
        $this->migration()->up();
        OrganisationChannels::save($this->organisation->id, ['send_by' => ['email', 'whatsapp'], OrganisationChannels::fieldId('shop.b') => ['email', 'whatsapp']], null);
        $this->assertSame(['other' => 'kept'], $channel->fresh()->settings);

        $this->stopAndRunAgain($this->migration(), '/^delete from `notification_templates`/', 'down');
        $this->assertSame([['shop.b'], 'kept'], [$channel->fresh()->setting('types'), $channel->fresh()->setting('other')]);
        $this->assertSame(['email'], NotificationTemplate::query()->distinct()->pluck('channel')->all());
        $this->migration()->up();
        $this->assertTrue(OrganisationChannels::messageOn('shop.b', Channels::get('whatsapp'), $this->organisation->id));
        $this->assertFalse(OrganisationChannels::messageOn('shop.a', Channels::get('whatsapp'), $this->organisation->id));
    }

    public function test_the_key_of_a_message_to_everyone_can_stop_halfway_and_be_undone(): void
    {
        $migration = $this->migration('2026_12_28_000002_notification_logs_once_key');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('notification_logs', 'once_key'));
        $this->stopAndRunAgain($migration, '/add unique/');
        $this->assertTrue(Schema::hasIndex('notification_logs', ['once_key'], 'unique'));
    }
}
