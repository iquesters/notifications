# iquesters/notifications

Messages for the iquesters modules: each module **declares** its messages (e.g. *Payment not accepted*), and this module sends them, with wording each organisation can change. Email now; WhatsApp, in-app and more later.

## What it does

- **Message types** declared by the installed modules (payment, event, community…), each with its placeholders and default wording.
- **Templates**: the platform's default wording, which an organisation can replace with its own (and go back to the default). Placeholders such as `{{name}}`, light formatting (**bold**, lists, links); no code runs in a template.
- **Email settings** per organisation: the sender name people see and the reply-to address. Mail goes out through the app's mail server (`MAIL_*` in `.env`).
- **Sending** after the change that caused it is saved: right after the page has answered (default, no queue worker needed), or through a queue with retries (`use_queue`). A **log** of every message (sent, failed, skipped, with the reason).

Screens (sidebar **Notifications**, super-admins and org-admins): **Templates** (edit, preview with sample values, send yourself a test, use the default again), **Email settings**, **Sent messages**.

## Install

```bash
composer require iquesters/notifications
php artisan migrate
php artisan notifications:seed
```

No queue worker is needed (messages are sent right after the page answers); with `use_queue` on, run one (`php artisan queue:work --queue=default,default-everyone`). Set `MAIL_MAILER`, `MAIL_HOST`… and `MAIL_FROM_ADDRESS` in `.env`.

## Declaring and sending messages (for module authors)

In the module's service provider `boot()`, only when this module is installed:

```php
if (class_exists(\Iquesters\Notifications\Support\NotificationTypes::class)) {
    app(\Iquesters\Notifications\Support\NotificationTypes::class)->register('payment.rejected', [
        'label' => 'Payment not accepted',
        'description' => 'The payer can send the details again.',
        'module' => 'payment',
        'variables' => ['name' => 'Payer name', 'reason' => 'Why'],
        'sample' => ['name' => 'Rahul Sen', 'reason' => 'Not in the bank statement yet'],
        'defaults' => ['email' => ['subject' => '…', 'body' => "Dear {{name}},\n\n…"]],
    ]);
}
```

When it happens:

```php
\Iquesters\Notifications\Notifications::send('payment.rejected', $organisationId,
    ['email' => $email, 'name' => $name, 'user_id' => $userId],
    ['name' => $name, 'reason' => $reason],
    ref: $payment);
```

`send()` never throws; a missing address or a switched-off message is logged as skipped.

## Settings (DB conf, `iquesters/notifications`)

| Key | Default | |
|---|---|---|
| `send_enabled` | `true` | Off: nothing is sent (logged as skipped), e.g. on a test copy |
| `use_queue` | `false` | Send through a queue (needs a worker, `--queue=default,default-everyone`; retries). Off: sent right after the page answers |
| `queue` | `default` | The queue the messages go through (with `use_queue`). Messages to everyone go through the one with `-everyone` behind it; the worker listens to both |
| `tries` | `3` | Attempts before a message is marked failed: without a queue, tried again in the same send (5 s, then 15 s later); with `use_queue`, by the worker with back-off. A failed message can be sent again from *Sent messages*, unless it is switched off now |
| `logo_shows_name` | `false` | The app's logo already shows its name (a wordmark): the app's own emails, e.g. a sign-in code, show the logo alone instead of the logo and the name. An organisation's emails always show its name |
| `alert_emails` | empty | Who is emailed when something breaks (an error, a stopped queue worker…): addresses with commas between them. Empty: nobody |
| `alert_repeat_minutes` | `60` | The same problem is emailed again only after this many minutes (5 to 1440) |
| `worker_late_minutes` | `15` | The queue worker counts as stopped (an alert) once a small job has waited this many minutes (5 to 1440). It is checked every 5 minutes |
| `message_keep_days` | `180` | Sent messages are deleted after this many days (0 to 36500; 0: never), daily by `notifications:prune`. One still waiting to be sent stays |
| `whatsapp_enabled` | `false` | WhatsApp too, from one platform number, for the messages each organisation switches on. Off: email only |
| `whatsapp_phone_number_id` | empty | Meta WhatsApp Manager, API setup: *Phone number ID* |
| `whatsapp_access_token` | empty | A permanent token (a system user's) of the WhatsApp Business account; stored encrypted |
| `whatsapp_template` | `notification_update` | The one template every WhatsApp message uses (below) |
| `whatsapp_language` | `en` | The template's language code, as approved |
| `whatsapp_graph_version` | `v23.0` | Graph API version |

## WhatsApp (one number, one template)

Each WhatsApp message costs money, so each organisation chooses which messages go by WhatsApp too, on its **Notification settings** page (below); email goes as before. All of them use **one** approved template, so the platform sets it up once:

1. In Meta's WhatsApp Manager, create a template named as `whatsapp_template` (default `notification_update`), category **Utility**, language as `whatsapp_language`, with this body:

   ```
   Hi {{1}}, you have an update on your event registration from {{2}}.

   {{3}}

   Your registration details are on this page: {{4}}

   You get this service message because you registered through *Your app*.
   ```

   Write your app's name (`APP_NAME`) for *Your app*. Keep the words as they are: Meta refuses a template that ends with a value or has few words for its values, and took this one as Utility because it says what it is about. The preview of a message shows these words.

   Sample values for the review: `Rahul`, `Riverside Alumni`, `Your registration for Annual Meet on Sun, 3 Jan 2027, 8:30 AM is confirmed for 2 people.`, `https://example.com/events/123`.
2. When it is approved, fill in the settings above and turn `whatsapp_enabled` on.

`{{1}}` is the person's name, `{{2}}` the organisation, `{{3}}` the type's WhatsApp line, `{{4}}` its link. A module gives a type its line and link when it registers it (only those types can go by WhatsApp):

```php
'whatsapp' => ['text' => 'You\'re registered for {{event}} ({{date}}).', 'link' => '{{event_url}}', 'recommended' => true],
```

`recommended` marks it *Recommended* on the organisations' page.

## Each organisation's Notification settings

*Notification settings* (`/notifications/settings/{organisation}`, its admins and super-admins) starts with *How your messages go out*: a switch per channel (Email; WhatsApp, free for now and charged later; Mobile notifications, coming soon). Then every message of the installed modules, grouped by module (Events, Payments, Membership), each with its Email / WhatsApp / Mobile switches (form `notification-channels`, built from the registered types; it follows new types without a seed). WhatsApp only where the message has a WhatsApp line (else *Email only*), *Recommended* where its module says so; Mobile can't be switched on yet.

To start: email on for every message (as before), WhatsApp off for every message. A message's email switch is the same as *Send this message* on its template. Emails switched off as a whole: logged as skipped (*Emails are switched off for this organisation.*); a required message (e.g. a sign-in code) still goes. A message can also start switched off (its `default`). Kept in `notification_channels` (email: setting `off`; whatsapp: `active`) and, for each message and channel, `active` of `notification_templates`; no new tables.

Send to `['phone' => …]` in the recipient (a number without its country code gets the app's default one, with iquesters/user-management). No number: logged as skipped. Each channel follows only its own switch: a message whose email is off can still go by WhatsApp. Every WhatsApp message is logged (channel `whatsapp`) with its organisation, so it can be counted per organisation, e.g. to charge for it later: `Support\WhatsApp::sentCount($organisationId, $from, $to)`.

## Docs

- [Using notifications](docs/user/notifications.md)
- [Messages for developers](docs/developer/messages.md)
- [Alerts for developers](docs/developer/alerts.md)

See `NOTIFICATIONS-SPEC.md` in the platform repo for the plan (WhatsApp, per-organisation SMTP, in-app).
