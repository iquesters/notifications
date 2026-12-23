<?php

namespace Iquesters\Notifications\Tests\Feature;

use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Models\NotificationChannel;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Organisation\Support\OrganisationRoles;

/** Who may see and change what, across organisations, and what a wrong request does. */
class AccessTest extends TestCase
{
    private Organisation $mine;

    private Organisation $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(NotificationsSeeder::class);
        $this->mine = $this->makeOrganisation('Mine');
        $this->other = $this->makeOrganisation('Other');
        Templates::ensureFor($this->mine->id);
        Templates::ensureFor($this->other->id);
    }

    private function log(?Organisation $organisation, string $name): NotificationLog
    {
        return NotificationLog::create(['organisation_id' => $organisation?->id, 'type' => 'payment.rejected', 'channel' => 'email',
            'recipient' => strtolower($name).'@example.test', 'recipient_name' => $name, 'variables' => ['name' => $name], 'status' => NotificationLog::STATUS_FAILED, 'error' => 'Refused', 'attempts' => 3]);
    }

    /** @return array<int, string> the names in Sent messages */
    private function names(string $query = ''): array
    {
        return collect($this->getJson('/notifications/logs/data'.$query)->assertOk()->json('response_schema.data'))->pluck('name')->sort()->values()->all();
    }

    public function test_an_admin_sees_and_resends_only_their_organisations_messages(): void
    {
        $own = $this->log($this->mine, 'Asha');
        $notTheirs = [$this->log($this->other, 'Bimal'), $this->log(null, 'Chitra')];

        $this->actingAs($this->memberOf($this->mine, 'admin'));
        $this->assertSame(['Asha'], $this->names());
        $this->assertSame([], $this->names('?search=bimal'));
        $this->getJson('/notifications/logs/data/'.$own->uid)->assertOk();
        foreach ($notTheirs as $log) {
            $this->getJson('/notifications/logs/data/'.$log->uid)->assertNotFound();
            $this->get('/notifications/logs/'.$log->uid.'/summary')->assertNotFound();
            $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertNotFound();
            $this->assertSame(NotificationLog::STATUS_FAILED, $log->fresh()->status);
        }
        $this->assertSame([], $this->sentEmails());
    }

    public function test_a_super_admin_sees_every_message_or_the_chosen_organisations(): void
    {
        $this->log($this->mine, 'Asha');
        $this->log($this->other, 'Bimal');
        $this->log(null, 'Chitra');

        $this->actingAs($this->makeUser('super-admin'));
        $this->assertSame(['Asha', 'Bimal', 'Chitra'], $this->names());
        $this->withSession([OrganisationContext::SESSION_KEY => $this->other->uid]);
        $this->assertSame(['Bimal'], $this->names());
    }

    public function test_choosing_an_organisation_they_only_belong_to_shows_none_of_it(): void
    {
        $this->log($this->mine, 'Asha');
        $this->log($this->other, 'Bimal');
        $admin = $this->memberOf($this->mine, 'admin');
        OrganisationRoles::join($admin, $this->other, 'member');

        $this->actingAs($admin)->withSession([OrganisationContext::SESSION_KEY => $this->other->uid]);
        $this->assertNotContains('Bimal', $this->names());
        $this->get('/notifications/settings/'.$this->other->uid)->assertNotFound();
    }

    public function test_an_admin_cannot_open_or_change_the_platforms_or_anothers_wording(): void
    {
        $this->actingAs($this->memberOf($this->mine, 'admin'));
        foreach ([null, $this->other->id] as $organisationId) {
            $template = NotificationTemplate::query()->where('organisation_id', $organisationId)->where('type', 'payment.rejected')->sole();
            $url = '/notifications/templates/'.$template->uid;
            $this->getJson('/notifications/templates/data/'.$template->uid)->assertNotFound();
            $this->get($url.'/preview')->assertNotFound();
            $this->putJson($url, ['active' => false, 'subject' => 'x', 'body' => 'y'])->assertNotFound();
            $this->postJson($url.'/test')->assertNotFound();
            $this->postJson($url.'/reset')->assertNotFound();
            $this->assertEquals([$template->subject, true], [$template->fresh()->subject, $template->fresh()->active]);
        }
        $this->get('/notifications/settings/'.$this->other->uid)->assertNotFound();
        $this->postJson('/notifications/settings/'.$this->other->uid.'/test')->assertNotFound();
        $this->assertSame([], $this->sentEmails());
    }

    public function test_a_member_and_a_visitor_get_nothing(): void
    {
        $log = $this->log($this->mine, 'Asha');
        $pages = ['/notifications/logs/data', '/notifications/logs/data/'.$log->uid, '/notifications/templates/data', '/notifications/settings/'.$this->mine->uid];
        foreach ($pages as $page) {
            $this->getJson($page)->assertUnauthorized();
        }
        $this->actingAs($this->memberOf($this->mine));
        foreach ($pages as $page) {
            $this->getJson($page)->assertForbidden();
        }
        $this->postJson('/notifications/logs/'.$log->uid.'/resend')->assertForbidden();
    }

    public function test_wrong_settings_are_refused_and_change_nothing(): void
    {
        $this->actingAs($this->memberOf($this->mine, 'admin'));
        $url = '/notifications/settings/'.$this->mine->uid;
        $this->putJson($url, ['reply_to' => 'not-an-address'])->assertUnprocessable();
        $this->putJson($url, ['send_via' => 'own', 'from_address' => 'office@ttv.test', 'smtp_host' => 'smtp.ttv.test', 'smtp_port' => 99999, 'smtp_encryption' => 'tls', 'smtp_username' => 'x', 'smtp_password' => 'y'])
            ->assertUnprocessable()->assertJsonValidationErrors('smtp_port');
        $this->putJson($url.'/channels', ['send_by' => ['pigeon']])->assertUnprocessable();
        $this->putJson($url.'/channels', ['send_by' => ['email'], OrganisationChannels::fieldId('payment.rejected') => [['email']]])->assertUnprocessable();
        $this->assertSame(0, NotificationChannel::query()->count());

        $template = NotificationTemplate::query()->where('organisation_id', $this->mine->id)->firstOrFail();
        $this->putJson('/notifications/templates/'.$template->uid, ['active' => true, 'subject' => '', 'body' => str_repeat('x', 20001)])->assertUnprocessable()->assertJsonValidationErrors(['subject', 'body']);
        $this->assertFalse($template->fresh()->customised);
    }

    public function test_an_odd_address_still_shows_the_lists(): void
    {
        $this->log($this->mine, 'Asha');
        $this->actingAs($this->memberOf($this->mine, 'admin'));
        $this->assertSame(['Asha'], $this->names('?status=nothing&offset=-5&length=0&sort=password,-when'));
        $this->assertSame([], $this->names('?search=%25'), 'a % is searched for, not "anything"');
        $this->assertSame(['Asha'], $this->names('?status[]=sent&search[]=x&sort[]=when'));
        $this->getJson('/notifications/templates/data?search[]=x&sort[]=label')->assertOk();
    }

    public function test_the_page_follows_the_organisation_chosen_in_the_header(): void
    {
        [$a, $b] = [$this->makeOrganisation('First Club'), $this->makeOrganisation('Second Club')];
        $admin = $this->memberOf($a, 'admin');
        \Iquesters\Organisation\Support\OrganisationRoles::join($admin, $b, 'org-admin');
        $this->actingAs($admin);

        // None chosen: it asks, instead of opening the first one.
        $this->get('/notifications/settings')->assertOk()->assertSee('Choose an organisation first')->assertDontSee('Notifications of');
        // A link with the organisation in it chooses it; the page has no list of its own.
        $this->get('/notifications/settings/'.$b->uid)->assertRedirect('/notifications/settings');
        $this->assertSame($b->uid, session(\Iquesters\Organisation\Support\OrganisationContext::SESSION_KEY));
        $this->get('/notifications/settings')->assertOk()->assertSee('Notifications of Second Club')->assertDontSee('aria-label="Organisation"', false);
    }

    public function test_with_all_organisations_the_lists_show_every_one_managed(): void
    {
        $this->log($this->mine, 'Asha');
        $this->log($this->other, 'Bimal');
        $admin = $this->memberOf($this->mine, 'admin');
        OrganisationRoles::join($admin, $this->other, 'org-admin');

        $this->actingAs($admin);
        $this->assertEqualsCanonicalizing(['Asha', 'Bimal'], $this->names());
        $labels = implode('|', array_column($this->getJson('/notifications/templates/data?length=100')->assertOk()->json('response_schema.data'), 'label'));
        $this->assertStringContainsString('('.$this->mine->name.')', $labels);
        $this->assertStringContainsString('('.$this->other->name.')', $labels);

        $this->withSession([OrganisationContext::SESSION_KEY => $this->other->uid]);
        $this->assertSame(['Bimal'], $this->names());
    }
}
