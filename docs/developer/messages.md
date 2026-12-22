# Messages for developers

A module says which messages it can send. This module keeps their wording, sends them and logs them.

## 1. Declare a message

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
| `whatsapp` | Its one line (`text`) and `link`. Without a text it never goes by WhatsApp. `recommended` shows a badge |
| `required` | It can't be switched off, e.g. a sign-in code |
| `platform` | The app's own message: only super-admins change its wording, and organisations don't see it |
| `secret` | Names of values that are never kept; the log shows `••••` |

After adding a message, run `php artisan notifications:seed`. The platform's wording is also brought up to date when an admin opens *Templates* or *Notification settings*.

## 2. Send it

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

Placeholders look like `{{name}}`. One without a value is left out. Values are shown as plain text: HTML in them is escaped. The body takes light formatting (**bold**, lists, links); HTML typed in it is removed, and no code runs.

## How a message goes out

| | Without a queue (default) | With `use_queue` |
|---|---|---|
| When | Right after the page has answered | When the queue worker takes it |
| Fails | Tried again after 5 seconds, then after 15 | Tried again after 1, 5, then 15 minutes |
| Tries in all | `tries` (3) | `tries` (3) |
| Then | *Failed*, with the reason | *Failed*, with the reason |

**Email** goes through the app's mail account (`MAIL_*` in `.env`), or the organisation's own SMTP account when it set one up (`Support\OrganisationMailer`).

**WhatsApp** goes too when all of these are true (`WhatsApp::sends()`): it is set up on the platform, the message has a WhatsApp text, and the organisation switched on both WhatsApp and this message. Setting it up is in the [README](../../README.md#whatsapp-one-number-one-template). `WhatsApp::sentCount($organisationId, $from, $to)` counts what was sent.

Mobile notifications are shown as *Coming soon*; they are not built.

## The log: `notification_logs`

One row for each message, person and channel. Its values are rows of `notification_log_metas`; `$log->variables` reads them as a list (all as text).

| Status | Shown as | Meaning |
|---|---|---|
| `queued` | Sending | Waiting, or being tried again |
| `sent` | Sent | The mail server or WhatsApp took it. It doesn't mean it was read |
| `failed` | Failed | Every try failed; `error` says why |
| `skipped` | Skipped | Not sent on purpose; `error` says why |

Reasons for skipping: no address or number, no template, the message is switched off, emails are switched off for the organisation, or `send_enabled` is off. A `required` email is skipped only when it has no address or no template.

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
