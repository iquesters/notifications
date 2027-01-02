<?php

namespace Iquesters\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Notifications\Channels\Channel;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\HookMessages;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\SendingRules;

/**
 * One message to everyone, e.g. "the event is cancelled": reads the people a hundred at a time,
 * makes a line in Sent messages for each person and channel, and one SendNotification for each.
 *
 * Each has a key the database takes only once, made of this job, the channel and the address: run
 * twice (cut off, tried again) it sends once, and someone who booked twice gets it once. A person
 * it goes wrong for doesn't stop the others; it is tried again for them.
 */
class SendToEveryoneJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const AT_A_TIME = 100;

    public int $tries = 3;

    /** Seconds before it is tried again, and the longest it may take. */
    public int $backoff = 60;

    public int $timeout = 600;

    /** Its own id: the same each time it runs. */
    public string $id;

    /** @param string $message the key it is declared with (Messages) */
    public function __construct(public string $message, public mixed $subject, public array $data)
    {
        $this->id = Uid::make();
    }

    public function handle(): void
    {
        $message = Messages::get($this->message);
        $type = app(NotificationTypes::class)->get($this->message);
        if (! $message || SendingRules::waitsForQueue($type)) {
            return;
        }
        $organisationId = HookMessages::organisation($message, $this->subject, $this->data);
        $ref = HookMessages::ref($message, $this->subject, $this->data);
        // One switched off isn't listed for every person.
        $channels = array_filter(Channels::all(), fn (Channel $channel) => Channels::carries($channel, $type)
            && SendingRules::off($this->message, $channel->key(), $organisationId) === null);

        // One after another, whatever keys the module's list has.
        $people = LazyCollection::make(function () use ($message) {
            foreach ($message['to']($this->subject, $this->data) ?? [] as $person) {
                yield $person;
            }
        });
        $seen = [];
        $missed = 0;
        $each = function (callable $do) use (&$missed): void {
            try {
                $do();
            } catch (\Throwable $e) {
                $missed++;
                HookMessages::missed($this->message, $e);
            }
        };
        foreach ($people->chunk(self::AT_A_TIME) as $some) {
            WorkerHeartbeat::seen($this->queue);
            $lines = [];
            foreach ($some as $person) {
                foreach ($channels as $channel) {
                    $each(function () use ($channel, $person, &$lines, &$seen) {
                        if (! Channels::wants($person, $channel)) {
                            return;
                        }
                        $key = $this->onceKey($channel, $person);
                        if (! isset($seen[$key])) {
                            $seen[$key] = true;
                            $lines[$key] = [$channel, $person];
                        }
                    });
                }
            }
            $made = NotificationLog::query()->whereIn('once_key', array_keys($lines))->get(['id', 'once_key', 'status', 'attempts'])->keyBy('once_key');
            foreach ($lines as $key => [$channel, $person]) {
                $each(function () use ($message, $organisationId, $ref, $channel, $person, $key, $made) {
                    try {
                        // The line and its values together, or neither.
                        $log = $made[$key] ?? DB::transaction(fn () => Notifications::log($this->message, $channel, $organisationId, $person, HookMessages::values($message, $this->subject, $this->data, $person), $ref, $key));
                    } catch (UniqueConstraintViolationException) {
                        return; // made a moment ago by the same job running twice
                    }
                    // One made earlier and never tried: cut off before it was queued. If it was queued
                    // after all, only the first of its two jobs sends it (untriedOnly).
                    if ($log->status === NotificationLog::STATUS_QUEUED && ! $log->attempts) {
                        SendNotification::dispatch($log->id, untriedOnly: true)->onQueue(HookMessages::everyoneQueue());
                    }
                });
            }
        }
        if ($missed) {
            // The queue tries it again: only those it went wrong for are left.
            throw new \RuntimeException("Message {$this->message}: {$missed} not made, see the errors before this one.");
        }
    }

    private function onceKey(Channel $channel, array $person): string
    {
        // Without an address: by who it is, so each is listed as skipped.
        $address = $channel->address($person) ?? 'none:'.($person['user_id'] ?? $person['name'] ?? '');

        return hash('sha256', "{$this->id}|{$channel->key()}|{$address}");
    }
}
