# Alerts for developers

An alert tells the people who look after the app that something broke. It is not a message to members: it has no template and no line in *Sent messages*.

## Settings

*Modules > Settings > notifications*, for super-admins:

| Setting | Default | |
|---|---|---|
| `alert_emails` | empty | Who gets alerts: addresses with commas between them. Empty: nobody gets an email |
| `alert_repeat_minutes` | `60` | The same problem is sent again only after this many minutes (5 to 1440) |

## Priorities

The subject says it: `[Shoz] P0: The job worker has stopped`.

| | When to look | Example |
|---|---|---|
| **P0** | Now: people can't use the app | The queue worker stopped |
| **P1** | Today: someone has to do something | A paid membership is missing, a backup failed |
| **P2** | Soon | One page or job failed |

`Alerts::raise()` and the command use P1 when you don't choose one.

## What raises an alert by itself

- **An error in the app or a job** (P2). Not a page that isn't found, or a form filled in wrong. The email says which page, which kind of error and where in the code. Never the error's own words: they can hold personal details. The full error is in the app's log.
- **The queue worker stopped** (P0). `notifications:check-worker` runs every 5 minutes. It gives the worker a tiny job, and raises the alert when the job has waited `worker_late_minutes` (a setting, 15). With `use_queue` on, and a module that has a message to everyone, it checks their queue as well, with an alert of its own; there every message sent counts as an answer, so a long queue raises none. It checks nothing when no alert channel is set up or the app's queue needs no worker. It needs Laravel's scheduler to run (`php artisan schedule:run` each minute).

When the whole site, the server or the database is down, nothing here can run. Use an uptime check outside the server for that.

## Raise one yourself

```php
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Support\Alerts;

Alerts::raise('community.paid-membership:'.$line->id, 'A paid membership was not created',
    ['Order' => $order->reference], AlertPriority::P1);
```

- The first value is the **key** of the problem. The same key is not sent again for `alert_repeat_minutes`.
- Give **no personal details**: the order's number, not its buyer.
- It never throws. It answers `true` when at least one channel sent it.
- It is sent at once, not through the queue: the worker may be what stopped.
- When no channel could send it, the next one with the same key tries again.

From a script, or to try the setting:

```bash
php artisan notifications:alert "The nightly backup failed" --detail="mysqldump stopped" --priority=P1
```

The command ends with an error code when the alert was not sent (nobody set, sent a while ago, or it failed) or the priority is wrong. In a script, don't let that stop the rest.

## Add a channel

Email is the only one today. Another, e.g. Discord, is one class and one line. What raises alerts doesn't change.

```php
final class DiscordAlerts implements AlertChannel
{
    public function name(): string { return 'discord'; }              // the same name replaces a channel
    public function isReady(): bool { return $this->webhook() !== ''; } // set up?
    public function from(): AlertPriority { return AlertPriority::P1; } // P1 and P0, not P2
    public function send(Alert $alert): void { /* $alert->subject(), $alert->text(); throw when it fails */ }
}

// A service provider's boot():
Alerts::channel(new DiscordAlerts);
```

`from()` is the lowest priority the channel wants: P2 gets everything, P0 only the worst. A channel that fails is written in the log, and the others still send.
