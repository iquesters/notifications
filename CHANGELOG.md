# Changelog

All notable changes to `iquesters/notifications` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added (2 Jan): for a message someone writes themselves
- **A person can get a message by some channels only** (`'channels' => ['whatsapp']` beside their address), e.g. when an organiser chooses how it goes.
- **`Support\Preview::of()`**: a message as one person would get it, by email and by WhatsApp. Nothing is sent or saved.
- **A value keeps its line breaks** in an email; before, a text of several lines became one.
- **A text somebody wrote can have \*bold\*, \_italic\_ and links**, as in a WhatsApp chat: `{{name|formatted}}` in the email's wording (`Renderer::formatted()`). Everything else in it is still escaped.
- **A message can say who it is from on WhatsApp** (`from` in `short`), e.g. the organisation and the event, so the text itself starts on a new line.

### Fixed (2 Jan)
- **The WhatsApp template to make in Meta ends with *Thank you.***: Meta refuses one that ends with a value, as the one before did.
- **The WhatsApp preview shows the words of the template Meta approved**, with the app's name (`APP_NAME`) in its last line; the one before was refused (few words for its values, then not taken as Utility). Sending is the same: Meta adds the words.
- **A link with two underscores stays whole in a WhatsApp message**; they were taken out.

### Added (28 Dec): messages by hooks, channels as plug-ins, messages to everyone
- **A message declared with foundation's `Messages` is sent by itself when its hook fires** (`Support\HookMessages`), to one person or a list of a few. The screens show it like any other. `NotificationTypes::register()` and `Notifications::send()` work as before.
- **A message can start switched off**, or on for chosen channels (`default`), for old and new organisations.
- **Recommended can mark Email too** (`recommended`), not only WhatsApp.
- **Channels are plug-ins** (`Channels\Channel`, `Channels::add()`): email, WhatsApp and Mobile (still coming). A new one, e.g. SMS, is one class and one line; the settings page, *Sent messages* and every message with a `short` text follow by themselves.
- **Messages to everyone** (`everyone`, `Jobs\SendToEveryoneJob`), closed until `use_queue` is on: nothing is saved or sent, and their switches are greyed out with *Coming soon*. Then the people are read 100 at a time, on a queue of its own (`default-everyone`; the worker has to listen to it), and each address gets it once, also when the job runs twice or is cut off (new column `notification_logs.once_key`). The worker check watches that queue too.
- Needs foundation 2.9.

### Changed (28 Dec): each channel follows only its own switch
- **WhatsApp's switches are rows of `notification_templates`**, where the email's are, instead of a list in the channel's settings. The migration copies what goes out by WhatsApp today; the emails aren't touched. No new table.
- **A message whose email is switched off can still go by WhatsApp**; before, it went neither way.
- *Sent messages* shows *WhatsApp* instead of *Whatsapp*.
- A WhatsApp message without a link of its own links to the attendees' site (`public_site_url`), where there is one.
- `WhatsApp::available()`, `recommended()` and `sends()`, and `OrganisationChannels::emailOn()`, `whatsAppOn()` and `whatsAppTypes()` are gone: `Channels::carries()`, `OrganisationChannels::sends()`, `channelOn()` and `messageOn()` answer for every channel.

### Changed (23 Dec): the organisation chosen in the header
- **Notification settings has no list of organisations any more:** it follows the one chosen at the top of the page, and asks to choose one when none is. The older address (`/notifications/settings/{uid}`) chooses that organisation and opens the page.
- **With *All organisations*, the log and the wording list show every organisation you manage**, not only the first; each wording says whose it is.
- Needs organisation 2.8.

### Fixed (22 Dec): updating the database
- **The conversion of message variables can run again after it stopped halfway** (`php artisan migrate`), and so can undoing it: nothing is lost and nothing is there twice.

### Added (22 Dec): a new version cuts nothing off
- The worker finishes the message it is sending before a new version replaces it, so it shouldn't go out twice; its waiting while the database changes is no alert.

### Added (22 Dec): when the worker counts as stopped is a setting
- **`worker_late_minutes`** (*Modules > Settings > notifications*; 15 by default, 5 to 1440), instead of a fixed 15 minutes.

### Added (22 Dec): old sent messages are deleted
- **Setting `message_keep_days`** (*Modules > Settings > notifications*; 180 by default, 0: never): `notifications:prune` deletes older messages and their values every day at 03:50 (`--dry-run` only counts). The days count from when it was sent, else made. One still waiting to be sent stays. The log line has only how many. `WhatsApp::sentCount()` counts only the messages still there.

### Changed (22 Dec): "Send again" follows the switches
- **Refused, with the reason, while sending, the channel (WhatsApp on the platform, the organisation's channel) or the message is switched off**, and for a message whose address went with a deleted account. The list and the details show no button then.
- **Asked again just before every send** (`Support\SendingRules`, one place for these rules): a message switched off while it waited is skipped, not sent. One tried before stays *Failed*, so it can be sent again later.

### Fixed (22 Dec): error alerts
- **An error alert names the page as its route does (`/reset/{token}`)**, not its real address: that could hold a secret link.

### Added (22 Dec): docs and more tests
- **Docs**: using notifications (`docs/user/notifications.md`), messages and alerts for developers (`docs/developer`).
- **Tests** for who may see and change what across organisations, sending that is off, rolled back or fails, wrong input, and the alert command.

### Fixed (22 Dec)
- **An email with a very long subject was sent up to three times and shown as *Failed***: its subject didn't fit the log (255 letters), and that error counted as a failed send. The log now keeps the first 255.
- **A wrong address or form no longer gives an error page**: `?search[]=x` on the lists is ignored, and a wrong value for a message's switches is refused (422).

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_notifications_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0.

### Added (22 Dec): who changed what (activity log)
- **Changes by an admin are in the activity log** (foundation `ActivityLog`), with the organisation, and one info line in the log: a message's wording changed, a message switched on or off, put back to its default; an organisation's email settings and its switches per message (one entry for a save, with the names of what changed); a failed message sent again. Never a value of a setting, a message's text or who it went to. A save that changes nothing makes no entry.

### Added (22 Dec): alert emails
- **Ready for more ways to send alerts** (`Alerts\AlertChannel`): every alert has a priority (**P0**, now: the queue worker stopped; **P1**, today: a paid membership or a backup failed; **P2**, soon: a page or job failed), shown in the subject, and each channel says from which priority on it wants them. Email gets all and is the only one today; Discord, WhatsApp or another is one class and one line (`Alerts::channel()`). A channel that fails is logged and the others still send. `notifications:alert` has `--priority`.
- **An email when something breaks** (`Support\Alerts`), to the addresses in the new setting `alert_emails` (*Modules > Settings > notifications*, super admins; empty: nobody). An error in the app or in a job, and a queue worker that stopped (`notifications:check-worker`, every 5 minutes), raise one by themselves; a module raises its own with `Alerts::raise()`, a script with `php artisan notifications:alert`. The same problem is emailed once every `alert_repeat_minutes` (60). Sent at once, not through the queue. The email says where it happened, not the error's own words, which can hold personal details.

### Added (22 Dec)
- **Its tables are registered as entities** (NotificationsSeeder): whose record it is, which fields are personal (masked in the activity log, in a person's export), what each belongs to. The generic entity API may only read them, and only platform admins; nothing changes for the module's own pages. Run `notifications:seed`.

### Changed (22 Dec): no JSON in sent messages (team rule)
- **A message's variables are metas** (migration `2026_12_22_000001_notification_variables_to_metas`): `notification_logs.variables` → `notification_log_metas`, one row a variable (each kind of message has other variables). `$log->variables` reads and writes them as before; values come back as text. Deleting an account removes those rows. Every message is converted; `down()` puts the JSON back (checked on a copy of a database: same values).

### Fixed (review, 21 Dec)
- **Deleting an account leaves nothing personal in Sent messages** (`Support\AccountData`): the subject as sent (filled in with their name, or the WhatsApp text) and the error (a mail server's answer often names the address) are cleared too. The message's type, time and status stay.
- **A message switched off on the Templates page doesn't go by WhatsApp either**: it is logged as skipped (*This message is switched off.*), as its email is.
- **Needs user-interface 2.11** (`composer.json`): this module writes the new 36-character uids into its form schemas, and an older one's columns hold 26.

### Fixed (review of #5, 19 Dec)
- **Rolling back the uid move puts back `notification_logs.ref_id`** (what each message was about): its old ULID, found in the table of that kind of record (`ref_type`: an order, a registration…), whichever module owns it. A reference that isn't a uid (an id) stays as it is.
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added
- **Setting `logo_shows_name`** (18 Dec): where the app's logo is its name (a wordmark), the app's own emails (e.g. a sign-in code) show the logo alone, not the name twice. Off by default (the logo and the name, as before); an organisation's emails always show its name. A super admin sets it in the notifications settings.
- **WhatsApp, the second channel** (18 Dec): one platform number (Meta Cloud API) and one approved Utility template for every message (`Hi {{1}}, an update from {{2}}: {{3}} Details: {{4}}`), so it is set up once. A type declares its line and link (`'whatsapp' => ['text' => …, 'link' => …, 'recommended' => true]`), the sender passes `phone`. Logged like emails (channel `whatsapp`; skipped without a number; failed when WhatsApp refuses it, with its reason), and counted per organisation for charging later (`WhatsApp::sentCount()`). New settings `whatsapp_enabled` (off), `whatsapp_phone_number_id`, `whatsapp_access_token` (encrypted), `whatsapp_template`, `whatsapp_language`, `whatsapp_graph_version`. See the README.
- **Each organisation's Notification settings** (18 Dec; was *Email settings*): a switch per channel (Email; WhatsApp, free for now and charged later; Mobile notifications, coming soon), then every message, grouped by module, with Email / WhatsApp / Mobile switches (`OrganisationChannels`, form `notification-channels`: one row per message with its switches lined up, using the opt-in user-interface keys `layout: "row"`, `switches` and an option's `badge`; Events first, then Payments and Membership, each in the order its module declared them, `NotificationTypes::declared()`). *Recommended* on the WhatsApp of the messages their modules recommend. To start: email on for all (as before), WhatsApp off for all. Emails switched off as a whole are skipped (*Emails are switched off for this organisation.*). Run `notifications:seed` for the menu's new name.
- Deleting or merging accounts (foundation `AccountLifecycle`, `Support\AccountData`): a deleted account's Sent messages stay without its address, name or values; merging moves them.

### Changed
- **Template, channel and message log uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place. What each logged message was about (`notification_logs.ref_id`) is converted with them.

### Fixed
- **Every column header sorts**, by what the column shows (a status by its status, an amount by the amount, a date by the date), not only a few; **Shift-click sorts by several columns** (`?sort=status_label,-created_at`). Logs and Message templates ignored the header click before.

## [1.1.0] – 2026-12-01

### Changed
- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): The email log's sent time, the settings page's last test. Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [1.0.0] – 2026-11-27

### Added (when sending fails)
- **Tried again without a queue or cron**: a failed email is tried again in the same send, 5 then 15 seconds later, up to `tries` (3) in all. This runs after the page has answered, so nobody waits; a short mail-server hiccup no longer loses the email. Still failing: *Failed*, with the reason.
- **Send again** in *Sent messages*: open a message for its details (to whom, subject, status, tries, why it failed) and, when it failed, *Send again* (form `notification-log-resend`, `POST /notifications/logs/{uid}/resend`, one try, says why when it still fails). A message holding a one-time code (type option `secret`) can't be sent again: the code isn't kept; the person asks for a new one.
- `notifications:seed` gives an existing *Sent messages* table its record sections.

### Added (an organisation's own email account)
- **The footer's last line** credits the platform: *Platform developed by Iquesters Solutions LLP*, linked to iquesters.com (settings `footer_credit_text` / `footer_credit_url`; empty text hides it).
- **Send emails through: the app's email account (default) or our own**, on *Email settings*: the From address, outgoing server (SMTP host, port, security TLS / SSL / none), username and password. Fields show only for *our own*; the password is stored encrypted, never shown again, and kept when left empty. Every email of the organisation (and *Send me a test* in Templates) then goes out from its address through its account (`OrganisationMailer`); a failing account shows as *Failed* with the server's message.
- **Send a test email** on *Email settings* (form `notification-email-test`): through the saved settings to the admin, with the last result shown.

### Added (phase 1: email)
- **App messages and organisation messages**: the email's header shows who it is from. An organisation's message has its **logo and name** (no logo: the app's); an app message (type option `platform`, e.g. a sign-in code) has the **app's logo and name**, its wording edited only by super-admins and not copied to organisations. The footer: *Sent by {organisation} via {app}*.
- **`Notifications::sendNow()`**: sends one email at once and waits (e.g. a sign-in code), throwing when it can't be sent. Type options **`required`** (can't be switched off) and **`secret`** (values such as the code are never kept in the log; shown as ••••).
- **Message types registry** (`NotificationTypes`): modules declare their messages with placeholders, sample values and default wording.
- **Templates** (`notification_templates`): the platform's default wording (kept in step with the modules' defaults until a super-admin changes it) and each organisation's own; switch a message off per organisation. Placeholders `{{name}}`, Markdown formatting, values always escaped; no Blade.
- **Sending** (`Notifications::send()`): logged per channel and sent after the caller's transaction commits, **right after the page has answered** (default: no queue worker needed; a failure is logged as failed) or through a queue with retries (setting `use_queue`); skipped (with the reason) without an address, when switched off, or when sending is turned off; never throws.
- **Email** in one layout (the organisation's logo and name, a footer), from the organisation's sender name with its reply-to address (`notification_channels`, settings encrypted).
- **Log** (`notification_logs`): sending, sent, failed or skipped, the error, attempts; with a queue, retries with back-off.
- **Screens** (super-admins and org-admins, form schemas and generic tables): **Templates** (wording, preview with sample values, send yourself a test, use the default again), **Email settings**, **Sent messages**.
- Settings (DB conf): `send_enabled`, `use_queue` (default off), `queue`, `tries`.
- `notifications:seed`: the module, permission `manage-notifications` (role `admin`), menu, form schemas, the platform's templates.
- Migration `2026_11_30_000009_create_notifications_tables`.
