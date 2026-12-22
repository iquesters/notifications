<?php

namespace Iquesters\Notifications\Alerts;

use Iquesters\Notifications\Jobs\SendNotification;

/** One problem, as every channel sends it. */
final class Alert
{
    /** @param array<string, scalar|null> $details label => value, nothing personal */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly array $details = [],
        public readonly AlertPriority $priority = AlertPriority::P1,
        public readonly int $repeatMinutes = 60,
    ) {}

    public function subject(): string
    {
        return '['.SendNotification::appName().'] '.$this->priority->name.': '.$this->title;
    }

    public function text(): string
    {
        $lines = [$this->title, ''];
        $about = $this->details + ['Priority' => $this->priority->name, 'Time' => now()->utc()->format('j M Y, H:i').' UTC', 'Site' => (string) config('app.url')];
        foreach ($about as $label => $value) {
            $lines[] = "{$label}: {$value}";
        }

        return implode("\n", [...$lines, '', 'More is in the app\'s log at that time.', "The same problem is not sent again for {$this->repeatMinutes} minutes."]);
    }
}
