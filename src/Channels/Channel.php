<?php

namespace Iquesters\Notifications\Channels;

use Iquesters\Notifications\Models\NotificationLog;

/**
 * A way messages go out: email, WhatsApp… To add one, e.g. SMS: a class with this interface that
 * reads its own settings, and one line in a service provider's boot():
 *
 *     Channels::add(new SmsChannel);
 *
 * The switches, the lists and the sending follow by themselves: nothing asks which channel it is.
 */
interface Channel
{
    /**
     * Each message has a subject and a body for it, which can be changed on the Templates page.
     * Only email for now: a message is declared with these words for email alone.
     */
    public const LONG = 'long';

    /** The message's one line and its link. */
    public const SHORT = 'short';

    /** Its name in the database, 16 letters at most, e.g. "whatsapp". */
    public function key(): string;

    /** Its name on the screens. */
    public function label(): string;

    /** SHORT for a new channel (LONG is only email's for now). LONG: on until an organisation switches it off. SHORT: off until it switches it on. */
    public function wording(): string;

    /** Whether it is set up on the platform. */
    public function ready(): bool;

    /** Whether organisations can use its switches, also before it is set up. False: greyed out. */
    public function switchable(): bool;

    /** The words beside its switch, e.g. "Free". */
    public function hint(): ?string;

    /**
     * Where this person gets it; null: nowhere.
     *
     * @param  array{email?: ?string, phone?: ?string, name?: ?string, user_id?: ?int}  $person
     */
    public function address(array $person): ?string;

    /** What Sent messages says about a person without an address. */
    public function noAddress(): string;

    /** @throws \Throwable when it could not be sent: it is tried again */
    public function deliver(NotificationLog $log): void;
}
