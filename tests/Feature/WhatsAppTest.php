<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Enums\Module as Foundation;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Database\Seeders\NotificationsSeeder;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\NotificationForms;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationChannels;
use Iquesters\Notifications\Support\Preview;
use Iquesters\Notifications\Support\Renderer;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Notifications\Support\WhatsApp;
use Iquesters\Notifications\Tests\TestCase;

/**
 * WhatsApp, the second channel, and each organisation's Notifications page: set up on the
 * platform (one number, one template), a message goes by WhatsApp too only where the
 * organisation switched it on (all off to start, some Recommended); counted per organisation.
 */
class WhatsAppTest extends TestCase
{
    /** WhatsApp's answer: takes the message, or refuses it with this reason. */
    private ?string $refusal = null;

    protected function setUp(): void
    {
        parent::setUp();
        app(NotificationTypes::class)->register('event.registration.confirmed', [
            'label' => 'Registration confirmed',
            'module' => 'event',
            'variables' => ['name' => 'Name', 'organisation' => 'Organisation', 'event' => 'Event', 'event_url' => 'Event page'],
            'defaults' => ['email' => ['subject' => 'You\'re registered for {{event}}', 'body' => 'Dear {{name}}, see you at {{event}}.']],
            'whatsapp' => ['text' => "You're registered for **{{event}}**.\nSee you there!", 'link' => '{{event_url}}', 'recommended' => true],
        ]);
        Http::fake(['graph.facebook.com/*' => fn () => $this->refusal === null
            ? Http::response(['messages' => [['id' => 'wamid.1']]])
            : Http::response(['error' => ['message' => $this->refusal]], 404)]);
    }

    /** The platform's number and template. */
    private function setUpWhatsApp(): void
    {
        ConfProvider::from(Module::NOTIFICATIONS)->update(['whatsapp_enabled' => true, 'whatsapp_phone_number_id' => '1234567890', 'whatsapp_access_token' => 'test-token']);
    }

    /** The organisation's switches: WhatsApp on, for these messages (email for all). */
    private function switchOn(int $organisationId, array $types = ['event.registration.confirmed'], array $sendBy = ['email', 'whatsapp']): void
    {
        $input = ['send_by' => $sendBy];
        foreach (array_keys(OrganisationChannels::types()) as $type) {
            $input[OrganisationChannels::fieldId($type)] = in_array($type, $types, true) ? ['email', 'whatsapp'] : ['email'];
        }
        OrganisationChannels::save($organisationId, $input, null);
    }

    private function book(?int $organisationId, array $recipient = []): void
    {
        Notifications::send('event.registration.confirmed', $organisationId, $recipient + ['email' => 'rahul@example.test', 'name' => 'Rahul Sen', 'phone' => '+91 98000 00001'], [
            'name' => 'Rahul Sen', 'organisation' => 'TTV Alumni', 'event' => 'Annual Meet', 'event_url' => 'https://example.test/e/1',
        ]);
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> channel, status, recipient */
    private function logs(): array
    {
        return NotificationLog::query()->orderBy('id')->get()->map(fn ($l) => [$l->channel, $l->status, $l->recipient])->all();
    }

    public function test_a_preview_shows_what_a_person_gets_and_sends_nothing(): void
    {
        config(['app.name' => 'Our App']);
        $organisation = $this->makeOrganisation();
        $preview = Preview::of('event.registration.confirmed', $organisation->id, ['name' => 'Rahul Sen', 'organisation' => 'TTV Alumni', 'event' => 'Annual Meet', 'event_url' => 'https://example.test/e/1']);

        $this->assertSame("Hi Rahul Sen, you have an update on your event registration from TTV Alumni.\n\nYou're registered for Annual Meet. See you there!\n\nYour registration details are on this page: https://example.test/e/1\n\nYou get this service message because you registered through *Our App*.", $preview['whatsapp']['text']);
        $this->assertStringContainsString('Annual Meet', $preview['email']['html']);
        $this->assertNotSame('', $preview['email']['subject']);
        $this->assertSame([], $this->logs());
        Http::assertNothingSent();
    }

    public function test_a_text_somebody_wrote_keeps_its_bold_italic_and_links(): void
    {
        $link = '<a href="https://example.test/a_b_c?x=1&amp;y=__2">https://example.test/a_b_c?x=1&amp;y=__2</a>';
        foreach ([
            "*Be ready* for _tomorrow_!\nThe app: https://example.test/a_b_c?x=1&y=__2." => "<strong>Be ready</strong> for <em>tomorrow</em>!<br>\nThe app: {$link}.",
            '*_Both_*, _*both*_' => '<strong><em>Both</em></strong>, <em><strong>both</strong></em>',
            '2 * 3 * 4, snake_case_name, * no *, **' => '2 * 3 * 4, snake_case_name, * no *, **',
            '*<script>x</script>* https://example.test/"onclick="x javascript:x' => '<strong>&lt;script&gt;x&lt;/script&gt;</strong> <a href="https://example.test/">https://example.test/</a>&quot;onclick=&quot;x javascript:x',
            '(see https://example.test/Mercury_(planet)).' => '(see <a href="https://example.test/Mercury_(planet)">https://example.test/Mercury_(planet)</a>).',
            "_Get it: https://example.test/app_\nhttps://example.test/alumni_" => '<em>Get it: <a href="https://example.test/app">https://example.test/app</a></em><br>'."\n".'<a href="https://example.test/alumni_">https://example.test/alumni_</a>',
        ] as $written => $html) {
            $this->assertSame($html, Renderer::formatted($written));
        }
        // Only where the wording says so, and never in a subject.
        $this->assertStringContainsString('<strong>a</strong> *a*', Renderer::html('{{x|formatted}} {{x}}', ['x' => '*a*']));
        $this->assertSame('*a*', Renderer::text('{{x|formatted}}', ['x' => '*a*']));
    }

    public function test_a_message_can_say_who_it_is_from_and_its_links_stay_whole(): void
    {
        app(NotificationTypes::class)->register('shop.note', ['label' => 'Note', 'short' => ['from' => '{{organisation}} about {{event}}', 'text' => '**News:** {{message}}', 'link' => '{{event_url}}']]);
        $values = ['name' => 'Rahul Sen', 'organisation' => 'TTV Alumni', 'event' => 'Annual Meet', 'message' => "*Be ready!*\nhttps://example.test/a__b", 'event_url' => 'https://example.test/e__1'];

        $this->assertSame(['Rahul Sen', 'TTV Alumni about Annual Meet', 'News: *Be ready!* https://example.test/a__b', 'https://example.test/e__1'], WhatsApp::parameters('shop.note', $values));
        // **Bold** of an email isn't bold here: no marks, also in a value.
        $this->assertSame('News: Pay until 6 PM', WhatsApp::parameters('shop.note', ['message' => 'Pay until **6 PM**'] + $values)[2]);
        $this->assertStringContainsString('<strong>Be ready!</strong>', Preview::of('shop.note', null, $values)['whatsapp']['html']);
    }

    public function test_off_by_default_email_only(): void
    {
        // Not set up on the platform, though the organisation switched it on.
        $organisation = $this->makeOrganisation();
        $this->switchOn($organisation->id);
        $this->book($organisation->id);
        // Set up, but an organisation that hasn't switched it on.
        $this->setUpWhatsApp();
        $this->book($this->makeOrganisation('Other school')->id);

        $this->assertSame([['email', 'sent', 'rahul@example.test'], ['email', 'sent', 'rahul@example.test']], $this->logs());
        Http::assertNothingSent();
    }

    public function test_set_up_a_listed_message_goes_by_whatsapp_too_with_the_one_template(): void
    {
        $this->setUpWhatsApp();
        $organisation = $this->makeOrganisation();
        $this->switchOn($organisation->id);
        $this->book($organisation->id);

        $this->assertSame([['email', 'sent', 'rahul@example.test'], ['whatsapp', 'sent', '919800000001']], $this->logs());
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v23.0/1234567890/messages'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['to'] === '919800000001'
            && $request['template']['name'] === 'notification_update'
            && $request['template']['language']['code'] === 'en'
            // One line each: name, organisation, the text (no ** marks), the link.
            && array_column($request['template']['components'][0]['parameters'], 'text') === ['Rahul Sen', 'TTV Alumni', "You're registered for Annual Meet. See you there!", 'https://example.test/e/1']);
        $whatsapp = NotificationLog::query()->where('channel', 'whatsapp')->sole();
        $this->assertSame("You're registered for Annual Meet. See you there!", $whatsapp->subject);
        // Counted for the organisation (to charge for it later).
        $this->assertSame(1, WhatsApp::sentCount($organisation->id, now()->startOfMonth(), now()->endOfMonth()));
    }

    public function test_only_the_messages_switched_on_and_skipped_without_a_number(): void
    {
        // WhatsApp on for another message only, then switched off as a whole: email only.
        $this->setUpWhatsApp();
        $organisation = $this->makeOrganisation();
        $this->switchOn($organisation->id, ['payment.rejected']);
        $this->book($organisation->id);
        $this->switchOn($organisation->id, ['event.registration.confirmed'], ['email']);
        $this->book($organisation->id);
        $this->assertSame([['email', 'sent', 'rahul@example.test'], ['email', 'sent', 'rahul@example.test']], $this->logs());

        // Switched on, no number: logged as skipped, nothing sent.
        NotificationLog::query()->delete();
        $this->switchOn($organisation->id);
        $this->book($organisation->id, ['phone' => '']);
        $this->assertSame(['skipped', 'No WhatsApp number.'], NotificationLog::query()->where('channel', 'whatsapp')->get(['status', 'error'])->map(fn ($l) => [$l->status, $l->error])->sole());
        Http::assertNothingSent();
        $this->assertSame(0, WhatsApp::sentCount($organisation->id, now()->startOfMonth(), now()->endOfMonth()));
    }

    public function test_an_email_switched_off_on_the_templates_page_does_not_stop_whatsapp(): void
    {
        $this->setUpWhatsApp();
        $organisation = $this->makeOrganisation();
        $this->switchOn($organisation->id);
        Templates::ensureFor($organisation->id);
        NotificationTemplate::query()->where('organisation_id', $organisation->id)->where('type', 'event.registration.confirmed')->where('channel', 'email')->update(['active' => false]);

        $this->book($organisation->id);

        $this->assertSame([['email', 'skipped', 'rahul@example.test'], ['whatsapp', 'sent', '919800000001']], $this->logs());
        $this->assertSame('This message is switched off.', NotificationLog::query()->where('channel', 'email')->sole()->error);
        Http::assertSentCount(1);
    }

    public function test_whatsapp_refusing_it_marks_it_failed_and_the_email_still_goes(): void
    {
        $this->refusal = 'Template name does not exist in the translation';
        $this->setUpWhatsApp();
        $organisation = $this->makeOrganisation();
        $this->switchOn($organisation->id);
        $this->book($organisation->id);

        $whatsapp = NotificationLog::query()->where('channel', 'whatsapp')->sole();
        $this->assertSame('failed', $whatsapp->status);
        $this->assertStringContainsString('Template name does not exist', (string) $whatsapp->error);
        $this->assertSame('sent', NotificationLog::query()->where('channel', 'email')->sole()->status);
    }

    public function test_a_message_without_a_link_links_to_the_attendees_site(): void
    {
        app(NotificationTypes::class)->register('shop.closed', ['whatsapp' => ['text' => 'The shop is closed']]);
        $link = fn () => WhatsApp::parameters('shop.closed', [])[3];
        $this->assertSame(url('/'), $link());

        ConfProvider::from(Foundation::FOUNDATION)->update(['public_site_url' => 'https://public.example.test']);
        $this->assertSame('https://public.example.test/', $link());
    }

    public function test_the_organisations_notifications_page_switches_channels_and_messages(): void
    {
        $this->seed(NotificationsSeeder::class);
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');

        // Every message with Email / WhatsApp / Mobile; WhatsApp only where it has a line, Recommended marked, Mobile to come.
        $this->actingAs($admin)->followingRedirects()->get('/notifications/settings/'.$organisation->uid)->assertOk()->assertSee('Notifications of TTV Alumni');
        $fields = collect(NotificationForms::channels()['fields'])->keyBy('id');
        $booked = collect($fields[OrganisationChannels::fieldId('event.registration.confirmed')]['options'])->keyBy('value');
        $rejected = collect($fields[OrganisationChannels::fieldId('payment.rejected')]['options'])->keyBy('value');
        $this->assertSame(['Recommended', true, 'Coming soon'], [$booked['whatsapp']['badge'], $booked['mobile']['disabled'], $booked['mobile']['hint']]);
        $this->assertSame([true, 'Email only'], [$rejected['whatsapp']['disabled'], $rejected['whatsapp']['hint']]);
        $this->assertSame([true, 'row', 12], [$fields['send_by']['switches'], $fields['send_by']['layout'], $fields['send_by']['size']]);
        // To start: email for everything, WhatsApp off.
        $this->assertSame(['send_by' => ['email'], OrganisationChannels::fieldId('event.registration.confirmed') => ['email']],
            array_intersect_key(OrganisationChannels::values($organisation->id), array_flip(['send_by', OrganisationChannels::fieldId('event.registration.confirmed')])));

        // Saved: WhatsApp on for bookings; the payment email off.
        $this->actingAs($admin)->putJson('/notifications/settings/'.$organisation->uid.'/channels', [
            'send_by' => ['email', 'whatsapp'],
            OrganisationChannels::fieldId('event.registration.confirmed') => ['email', 'whatsapp'],
            OrganisationChannels::fieldId('payment.rejected') => [],
        ])->assertOk()->assertJsonPath('data.send_by', ['email', 'whatsapp']);
        $this->assertSame(['send_by', OrganisationChannels::fieldId('event.registration.confirmed')],
            array_keys(array_filter(OrganisationChannels::values($organisation->id), fn (array $on) => in_array('whatsapp', $on, true))));
        $this->assertFalse((bool) NotificationTemplate::query()->where('organisation_id', $organisation->id)->where('type', 'payment.rejected')->value('active'));

        // Emails switched off as a whole: skipped, saying why.
        $this->actingAs($admin)->putJson('/notifications/settings/'.$organisation->uid.'/channels', [
            'send_by' => [], OrganisationChannels::fieldId('event.registration.confirmed') => ['email'],
        ])->assertOk();
        $this->book($organisation->id);
        $this->assertSame(['skipped', 'Emails are switched off for this organisation.'], [NotificationLog::query()->latest('id')->value('status'), NotificationLog::query()->latest('id')->value('error')]);

        // Another organisation's page: not theirs.
        $other = $this->makeOrganisation('Other school');
        $this->actingAs($admin)->putJson('/notifications/settings/'.$other->uid.'/channels', ['send_by' => ['email']])->assertNotFound();
    }
}
