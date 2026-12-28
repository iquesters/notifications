<?php

namespace Iquesters\Notifications\Support;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Enums\Module;
use Iquesters\Notifications\Jobs\SendToEveryoneJob;
use Iquesters\Notifications\Notifications;

/**
 * Sends the messages declared with foundation's Support\Messages when their hook fires: it hears
 * every hook (the service provider), so a module only says what happened (Hook::fire()).
 */
final class HookMessages
{
    use Loggable;

    /** @param array<string, mixed> $data what the module says about it */
    public static function heard(mixed $subject, array $data, string $hook): void
    {
        foreach (Messages::on($hook) as $key => $message) {
            try {
                self::send($message, $subject, $data);
            } catch (\Throwable $e) {
                self::logError("Message {$key} not sent: ".$e->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $message see Messages */
    private static function send(array $message, mixed $subject, array $data): void
    {
        // Without "to" the module sends it itself.
        if (! $message['to'] || ($message['when'] && ! $message['when']($subject, $data))) {
            return;
        }
        if ($message['everyone']) {
            if (! SendingRules::waitsForQueue($message)) {
                SendToEveryoneJob::dispatch($message['key'], $subject, $data)->onQueue(self::everyoneQueue())->afterCommit();
            }

            return;
        }
        $to = $message['to']($subject, $data) ?: [];
        foreach (array_is_list($to) ? $to : [$to] as $person) {
            try {
                Notifications::send($message['key'], self::organisation($message, $subject, $data), $person, self::values($message, $subject, $data, $person), self::ref($message, $subject, $data));
            } catch (\Throwable $e) {
                self::missed($message['key'], $e);
            }
        }
    }

    /** It went wrong for one person: the others still get it. Only what and where; an error's own words can hold an address. */
    public static function missed(string $key, \Throwable $e): void
    {
        self::logError("Message {$key} not made for one person: ".$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
    }

    /** The queue of the messages to everyone: hundreds of them must not hold up the others. */
    public static function everyoneQueue(): string
    {
        return ConfProvider::from(Module::NOTIFICATIONS)->queue.'-everyone';
    }

    /** Whose message it is: as declared, else the subject's organisation. */
    public static function organisation(array $message, mixed $subject, array $data): ?int
    {
        $organisation = $message['organisation'] ? value($message['organisation'], $subject, $data) : data_get($subject, 'organisation_id');

        return $organisation === null ? null : (int) ($organisation instanceof Model ? $organisation->getKey() : $organisation);
    }

    /** The record it is about: as declared, else the subject. */
    public static function ref(array $message, mixed $subject, array $data): ?Model
    {
        $ref = $message['ref'] ? value($message['ref'], $subject, $data) : $subject;

        return $ref instanceof Model ? $ref : null;
    }

    /** @return array<string, mixed> what its wording is filled with, for this person */
    public static function values(array $message, mixed $subject, array $data, array $person): array
    {
        return $message['values'] ? $message['values']($subject, $data, $person) : [];
    }
}
