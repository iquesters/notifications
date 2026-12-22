<?php

namespace Iquesters\Notifications\Alerts;

/** How soon someone must look at an alert, P0 first. A channel says from which one on it wants them. */
enum AlertPriority: int
{
    /** Now: people can't use the app. The queue worker has stopped, so no sign-in codes. */
    case P0 = 0;

    /** Today: someone has to do something. A paid membership missing, a backup that failed. */
    case P1 = 1;

    /** Soon: one page or job failed. */
    case P2 = 2;

    public static function named(string $name): ?self
    {
        foreach (self::cases() as $case) {
            if (strcasecmp($case->name, trim($name)) === 0) {
                return $case;
            }
        }

        return null;
    }

    /** Whether a channel that wants alerts from $lowest on gets this one. */
    public function reaches(self $lowest): bool
    {
        return $this->value <= $lowest->value;
    }
}
