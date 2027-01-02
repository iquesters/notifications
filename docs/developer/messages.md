# Messages for developers

A module says which messages it can send. This module keeps their wording, sends them and logs them.

There are two ways. New messages use the first one; the second still works.

| | How | When it goes out |
|---|---|---|
| **By a hook** | `Messages::declare()` and `Hook::fire()`, both in foundation | By itself, when the module says what happened |
| **Sent by the module** | `NotificationTypes::register()` and `Notifications::send()` | Where the module calls it |

## 1. A message that goes out by a hook

Say what happened, in one line:

```php
Hook::fire('event.registration.cancelled', $registration, ['by' => 'organiser']);
```

Declare its message in your service provider's `boot()`. You needn't ask whether this module is installed; without it nothing is sent.

```php
Messages::declare('event.registration.cancelled_by_organiser', [
    'on' => 'event.registration.cancelled',
    'when' => fn ($r, array $data) => $data['by'] === 'organiser',
    'to' => fn ($r, array $data) => ['email' => $r->email, 'phone' => $r->phone, 'name' => $r->name, 'user_id' => $r->user_id],
    'values' => fn ($r, array $data, array $person) => ['name' => $person['name'], 'event' => $r->event->title],
    'module' => 'event',
    'label' => 'Registration cancelled (by the organiser)',
    'variables' => ['name' => 'Name', 'event' => 'Event'],
    'sample' => ['name' => 'Rahul Sen', 'event' => 'Annual Meet'],
    'email' => ['subject' => 'Your registration for {{event}} is cancelled', 'body' => "Dear {{name}},\n\n…"],
    'short' => ['text' => 'Your registration for {{event}} is cancelled.', 'link' => '{{event_url}}'],
]);
```

| Key | What it does |
|---|---|
| `on` | The hook, or a list of them |
| `when` | Left out: always |
| `to` | One person, a list of a few, or nothing. Left out: your module sends it with `Notifications::send()` |
| `values` | What the wording is filled with, for this person |
| `organisation` | Whose message it is. Left out: the subject's `organisation_id` |
| `ref` | The record it is about. Left out: the subject |
| `email` | The first `subject` and `body` |
| `short` | One line (`text`) and a `link`, for WhatsApp and every other channel. Without a text it goes by email only |
| `default` | The channels it goes by until an organisation changes them. Left out: `['email']`; `[]`: off |
| `recommended` | The channels marked *Recommended*, e.g. `['email', 'whatsapp']`. It switches nothing on |
| `everyone` | It goes to hundreds of people, see below |

`label`, `description`, `module`, `variables`, `sample`, `required`, `platform` and `secret` are the same as in section 2. An unknown key throws.

A message that fails is an error in the log. It stops neither the page, nor the other messages, nor the same message to other people.

**Only by some channels.** A person can have `'channels' => ['whatsapp']`: they get the message by these only, e.g. when an organiser chooses how it goes. Without it: by every channel that is switched on.

**What a person would get**, e.g. beside the box where a message is written: `Support\Preview::of($type, $organisationId, $values, $name)` gives the email (`subject`, `html`) and the WhatsApp message (`text`, and `html` with its bold and italic). Nothing is sent or saved.

**Who it is from, on WhatsApp.** `'short' => ['from' => '{{organisation}} about {{event}}', 'text' => '{{message}}', …]` puts more than the organisation's name into the template's first line; the text then starts on a new line. WhatsApp takes no line breaks inside a text: its lines become one paragraph.

**To everyone.** With `'everyone' => true`, `to` gives the people one after another (a generator, e.g. over `lazyById(100)`).

- Closed until `use_queue` is on: nothing is saved or sent, and its switches are greyed out with *Coming soon*.
- Then one job (`Jobs\SendToEveryoneJob`) reads the people 100 at a time and makes one line in the log and one small job for each person and channel. A channel that is switched off gets no lines.
- They go on a queue of their own, the setting `queue` with `-everyone` behind it (`default-everyone`). **The worker has to listen to it too:** `php artisan queue:work --queue=default,default-everyone`. **With more than one worker, set the queue connection's `retry_after` (`DB_QUEUE_RETRY_AFTER`) above 600:** the job may take 600 seconds, and with Laravel's 90 a second worker would start it again meanwhile.
- `notification_logs.once_key` is unique: a job that runs twice sends once, and two registrations with one address get one message.

## 2. A message your module sends

In your service provider's `boot()`, only when this module is installed:

```php
if (class_exists(\Iquesters\Notifications\Support\NotificationTypes::class)) {
    app(\Iquesters\Notifications\Support\NotificationTypes::class)->register('payment.rejected', [
        'label' => 'Payment not accepted',
        'description' => 'The payer can send the details again.',
        'module' => 'payment',
        'variables' => ['name' => 'Payer name', 'reason' => 'Why'],
        'sample' => ['name' => 'Rahul Sen', 'reason' => 'Not in the bank statement yet'],
        'defaults' => ['email' => ['subject' => 'About your payment', 'body' => "Dear {{name}},\n\n{{reason}}"]],
        'whatsapp' => ['text' => 'Your payment was not accepted: {{reason}}', 'link' => '{{pay_url}}', 'recommended' => true],
    ]);
}
```

The key must look like `payment.rejected` (small letters and a dot), or `register()` throws.

| Key | What it does |
|---|---|
| `label`, `description` | How admins see the message |
| `module` | Which group it is listed in; left out: the first part of the key |
| `variables` | Placeholder => what it means; listed on the preview |
| `sample` | Example values for the preview and the test email |
| `defaults.email` | The first `subject` and `body` |
| `whatsapp` | Its one line (`text`) and `link`, for WhatsApp and every other channel. Without a text it goes by email only. `recommended` shows a badge at WhatsApp |
| `required` | It can't be switched off, e.g. a sign-in code |
| `platform` | The app's own message: only super-admins change its wording, and organisations don't see it |
| `secret` | Names of values that are never kept; the log shows `••••` |

After adding a message, run `php artisan notifications:seed`. The platform's wording is also brought up to date when an admin opens *Templates* or *Notification settings*.

Send it:

```php
Notifications::send('payment.rejected', $organisationId,
    ['email' => $email, 'phone' => $phone, 'name' => $name, 'user_id' => $userId],
    ['name' => $name, 'reason' => $reason],
    ref: $payment);
```

- It **never throws**. A message that isn't declared is a warning in the log, and any other problem an error; your code goes on.
- It is sent only **after your database transaction is saved**. Rolled back: nothing is sent, and there is no line in *Sent messages*.
- Always pass `user_id` when the person has an account. Deleting an account finds its messages by it.
- `ref` is what the message is about. Its type and uid are kept with the message.

**One-time codes: `Notifications::sendNow()`.** It sends one email at once, waits for it, and throws a `RuntimeException` when it can't be sent, so you can tell the person. It is tried once. It goes out even when `send_enabled` is off or the message is switched off. Never use `send()` for a message with `secret` values: it fills the email from the log, where they are only `••••`.

## Which wording is used

`Support\Templates::effective()` picks, in this order:

1. the organisation's own wording, if it changed it;
2. the platform's wording (a super-admin may change it);
3. the default in the module's code.

An organisation that switched the message off counts even when it kept the default wording. The platform's row follows the module's default until a super-admin changes it.

For a message that starts off (`'default' => []`) the organisation's own switch decides; the platform's row is only what a new organisation starts with.

Placeholders look like `{{name}}`. One without a value is left out. Values are shown as plain text: HTML in them is escaped, and their line breaks stay. `{{name|formatted}}`, for a text somebody wrote, also shows `*bold*`, `_italic_` and its links. The body takes light formatting (**bold**, lists, links); HTML typed in it is removed, and no code runs.

## How a message goes out

| | Without a queue (default) | With `use_queue` |
|---|---|---|
| When | Right after the page has answered | When the queue worker takes it |
| Fails | Tried again after 5 seconds, then after 15 | Tried again after 1, 5, then 15 minutes |
| Tries in all | `tries` (3) | `tries` (3) |
| Then | *Failed*, with the reason | *Failed*, with the reason |

**Email** goes through the app's mail account (`MAIL_*` in `.env`), or the organisation's own SMTP account when it set one up (`Support\OrganisationMailer`).

**WhatsApp** goes too when all of these are true (`OrganisationChannels::sends()`): it is set up on the platform, the message has a short text, and the organisation switched on both WhatsApp and this message. Setting it up is in the [README](../../README.md#whatsapp-one-number-one-template). `WhatsApp::sentCount($organisationId, $from, $to)` counts what was sent.

Mobile notifications are shown as *Coming soon*; they are not built.

### The switches

| Switch | Where it is kept |
|---|---|
| A channel as a whole | `notification_channels`: email in its setting `off`, the others in `active` |
| A message by a channel | `notification_templates.active`, one row for each organisation, message and channel |

A row for WhatsApp or another short channel is only the switch: its `body` is empty, and the Templates page doesn't list it. No row: the message's `default`. Each channel follows only its own switch, so a message whose email is off can still go by WhatsApp.

### Adding a channel, e.g. SMS

One class with the interface `Channels\Channel`, and one line in a service provider's `boot()`:

```php
Channels::add(new SmsChannel);
```

It may be in a module of its own. The settings page draws its switches, every message with a `short` text can go by it, and *Sent messages* shows its name. It is off until an organisation switches it on.

## The log: `notification_logs`

One row for each message, person and channel. Its values are rows of `notification_log_metas`; `$log->variables` reads them as a list (all as text).

| Status | Shown as | Meaning |
|---|---|---|
| `queued` | Sending | Waiting, or being tried again |
| `sent` | Sent | The mail server or WhatsApp took it. It doesn't mean it was read |
| `failed` | Failed | Every try failed; `error` says why |
| `skipped` | Skipped | Not sent on purpose; `error` says why |

Reasons for skipping: no address or number, no template, the message is switched off, emails are switched off for the organisation, or `send_enabled` is off. A message whose WhatsApp is off isn't listed for WhatsApp at all. A `required` email is skipped only when it has no address or no template.

The switches (`Support\SendingRules`) are asked when a message is made, and again just before it is sent: one switched off while it waited is *Skipped*, or stays *Failed* when it was tried before.

*Send again* (`Support\Resender`) is for a failed message: one try, at once. It is refused, with the reason, when:

- sending, its channel, or the message itself is switched off now (a `required` email doesn't look at the switches);
- the person's account was deleted, so the address is gone;
- it had secret values, or no module declares the message any more.

The list and the details then show no button.

**Old messages are deleted** after `message_keep_days` (180; 0: never) by `notifications:prune`, every day at 03:50 through Laravel's scheduler. The days count from when a message was sent, else from when it was made. Its values go with it. One still waiting to be sent is never deleted. `--dry-run` only counts.

So don't use `notification_logs` to know whether something was sent before: keep that on your own record. `WhatsApp::sentCount()` counts only what is still there.

## Who may see and change what

`Support\NotificationAccess`: a super-admin everything; an organisation's admin only their own organisations. Someone else's record answers 404, and a person who administers nothing gets 403. An organisation's admin never sees the platform's templates or messages (such as sign-in codes).

Changes are in the activity log: wording, switches, email settings and messages sent again. Never a value, a text or an address.

## Personal data

`Support\AccountData` joins in when an account is deleted or merged (foundation `AccountLifecycle`):

- **Deleted:** the person's messages stay, but without address, name, values, subject and error. Which message, when, and its status stay.
- **Merged:** the messages move to the account that is kept.

Both find messages by `user_id`. A message sent without one (someone who had no account) keeps its address.

The email account's password is stored encrypted and never sent back to the browser.
