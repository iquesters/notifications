# Notifications

Emails and WhatsApp messages go out by themselves, for example when someone registers or pays. In the **Notifications** menu you decide what they say, how they go out, and see what was sent.

You see only the organisations you manage. If you manage more than one, choose one at the top of the page.

## Notification settings

**How your messages go out**

- **Email** and **WhatsApp** at the top switch the whole channel on or off for your organisation.
- Below, each message has its own switches. *Recommended* marks the ones we suggest. *Email only* can't go by WhatsApp.
- To start, every message goes by email and none by WhatsApp. WhatsApp works once the site's super-admin has set it up. It is free for now and will be charged later.
- Each switch stands alone: a message whose email is off can still go by WhatsApp.
- Messages marked **Coming soon** go to everyone at once, such as everyone who registered. They aren't sent yet.
- **Mobile** is coming soon.

**Email settings**

- **Sender name** and **Replies go to**: the name people see, and where their answers arrive.
- **Send emails through**: the app's email account works at once. With *Our own email account*, emails come from your address; ask your email provider for the server, port, username and password. For Gmail, use an app password. The password is never shown again; leave it empty to keep it.
- **Send a test email** sends one to you, so you can check it.

## Templates

Every message with its wording. Open one to:

1. **Change the wording.** Words such as `{{name}}` are filled in for each person; the preview lists the ones you can use. `**bold**`, lists (`- item`) and links (`[Pay now]({{pay_url}})`) work.
2. **Preview** it with example values, or **send yourself a test**.
3. **Use the default wording again**, if you changed it.

Untick **Send this message** to stop its email. Its WhatsApp switch is in *Notification settings*.

## Sent messages

| Status | What it means |
|---|---|
| **Sending** | On its way |
| **Sent** | It left. If the person can't find it, ask them to look in Spam |
| **Failed** | It was tried a few times and didn't go. The note says why |
| **Skipped** | Not sent on purpose: no address, or the message is switched off. The note says why |

Open a failed message and press **Send again** once the reason is fixed. A message with a one-time code can't be sent again; the person asks for a new code.

There is no **Send again** while sending, the channel or that message is switched off, or when the person deleted their account. The details say why.

When someone deletes their account, their messages stay in the list without their name and address.

Messages are deleted from the list after 180 days, unless the site's super-admin chose another number.

## For super-admins

- With no organisation chosen, **Templates** shows the wording every organisation starts with. Your change reaches every organisation that has no wording of its own.
- **Modules > Settings > notifications**: switch all sending off (for a test copy of the site), set up WhatsApp, say who gets **alerts**, and after how many days sent messages are deleted (`message_keep_days`; 0: never).

**Alerts** are emails to you when something breaks. Put the addresses in `alert_emails`, with commas between them. The subject says how soon to look:

- **P0**: now. People can't use the app.
- **P1**: today. Someone has to do something, e.g. a backup failed.
- **P2**: soon. One page or job failed.

The same problem is sent once an hour (`alert_repeat_minutes`). An alert has no personal details; the rest is in the app's log.
