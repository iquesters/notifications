<?php

namespace Iquesters\Notifications\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Alerts\Alert;
use Iquesters\Notifications\Alerts\AlertChannel;
use Iquesters\Notifications\Alerts\AlertPriority;
use Iquesters\Notifications\Enums\Module;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * Tells the people who look after the app when something breaks, through every channel that is
 * set up and wants its priority (Alerts\AlertChannel). Email is the one there is: the setting
 * alert_emails, a super admin's; empty: no emails.
 *
 *     Alerts::raise('community.paid-membership', 'A paid membership was not created', ['Order' => 'ORD-0001']);
 *
 * Errors of the app raise one by themselves (the service provider), and so does a stopped
 * queue worker (notifications:check-worker). The same problem ($key) is sent once every
 * alert_repeat_minutes. Sent at once, never through the queue: the worker may be what stopped.
 * It never throws.
 *
 * Give no personal details: an order's number, not its buyer. When the whole site or its
 * database is down nothing here can run: an outside uptime check has to tell that.
 */
class Alerts
{
    use Loggable;

    private static bool $sending = false;

    /** @var array<string, AlertChannel> name => channel, in the order they are asked */
    private static array $channels = [];

    public static function channel(AlertChannel $channel): void
    {
        self::$channels[$channel->name()] = $channel;
    }

    /** @return array<string, AlertChannel> those set up, that want alerts of this priority */
    private static function channelsFor(AlertPriority $priority): array
    {
        return array_filter(self::$channels, fn (AlertChannel $channel) => $priority->reaches($channel->from()) && $channel->isReady());
    }

    /** Whether anyone would be told of the worst. */
    public static function isOn(): bool
    {
        return self::channelsFor(AlertPriority::P0) !== [];
    }

    /** @return array<int, string> who gets the alerts */
    public static function recipients(): array
    {
        return self::addresses((string) ConfProvider::from(Module::NOTIFICATIONS)->alert_emails);
    }

    /** @return array<int, string> "a@x.in, b@x.in" (or one on each line) as a list */
    public static function addresses(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', $text) ?: []))));
    }

    /** The setting's rule: every address must be a real one. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            foreach (self::addresses((string) $value) as $address) {
                if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                    $fail("\"{$address}\" is not an email address. Separate addresses with commas.");
                }
            }
        };
    }

    /**
     * @param  string  $key  the problem: the same one isn't sent again for a while
     * @param  array<string, scalar|null>  $details  label => value
     * @return bool whether it went out, by at least one channel
     */
    public static function raise(string $key, string $title, array $details = [], AlertPriority $priority = AlertPriority::P1): bool
    {
        if (self::$sending) {
            return false;
        }
        self::$sending = true;
        $kept = 'notifications.alert.'.sha1($key);
        $claimed = false;
        try {
            $channels = self::channelsFor($priority);
            if ($channels === []) {
                return false;
            }
            $minutes = max(1, (int) ConfProvider::from(Module::NOTIFICATIONS)->alert_repeat_minutes);
            if (! $claimed = Cache::add($kept, true, now()->addMinutes($minutes))) {
                return false;
            }
            $alert = new Alert($key, $title, $details, $priority, $minutes);
            $sent = [];
            foreach ($channels as $name => $channel) {
                try {
                    $channel->send($alert);
                    $sent[] = $name;
                } catch (Throwable $e) {
                    static::logError('Alert was not sent', ['alert' => $key, 'channel' => $name, 'error' => $e->getMessage()]);
                }
            }
            if ($sent === []) {
                // Nobody was told: the next time it happens may try again.
                Cache::forget($kept);

                return false;
            }
            static::logInfo('Alert sent', ['alert' => $key, 'priority' => $priority->name, 'channels' => $sent]);

            return true;
        } catch (Throwable $e) {
            // Not sent: the next time it happens may try again.
            if ($claimed) {
                rescue(fn () => Cache::forget($kept), report: false);
            }
            static::logError('Alert was not sent', ['alert' => $key, 'error' => $e->getMessage()]);

            return false;
        } finally {
            self::$sending = false;
        }
    }

    /**
     * An error the app reported (not a 404, a form's message or a refused page). Its own words
     * stay in the log: they can hold what a person typed. On a page it goes after the
     * page has answered.
     */
    public static function error(Throwable $e): void
    {
        $where = str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $e->getFile()).':'.$e->getLine();
        $page = app()->runningInConsole() ? 'a background job or command' : request()->method().' '.self::page();
        $send = fn () => self::raise('error:'.$e::class.':'.$where, 'An error happened: '.class_basename($e), [
            'Where' => $page, 'Error' => $e::class, 'Code' => $where,
        ], AlertPriority::P2);

        app()->runningInConsole() || $e instanceof FatalError ? $send() : app()->terminating($send);
    }

    /** The page as its route names it (/reset/{token}): the real address can hold a secret or someone's id. */
    private static function page(): string
    {
        $route = request()->route();

        return is_object($route) ? '/'.ltrim($route->uri(), '/') : '(before a page was chosen)';
    }
}
