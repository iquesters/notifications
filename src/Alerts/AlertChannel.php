<?php

namespace Iquesters\Notifications\Alerts;

/**
 * A way alerts go out (email today). To add one, e.g. Discord: a class with this interface that
 * reads its own settings, and one line in a service provider's boot():
 *
 *     Alerts::channel(new DiscordAlerts);
 *
 * What raises an alert never changes. Channels are asked in the order they were added; one that
 * fails is logged and the others still send. Send at once, never through the queue: the worker
 * may be what stopped.
 */
interface AlertChannel
{
    /** Its name in the log, e.g. "email". One with the same name replaces it. */
    public function name(): string;

    /** Whether it is set up (an address, a webhook…). */
    public function isReady(): bool;

    /** The lowest priority it wants: P2 gets everything, P0 only the worst. */
    public function from(): AlertPriority;

    /** @throws \Throwable when it could not be sent */
    public function send(Alert $alert): void;
}
