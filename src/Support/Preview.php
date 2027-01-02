<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Notifications\Jobs\SendNotification;

/** A message as one person would get it, e.g. beside the box where somebody writes it. Nothing is sent or saved. */
final class Preview
{
    /**
     * @param  array<string, mixed>  $values  what its wording is filled with
     * @return array{email?: array{subject: string, html: string}, whatsapp?: array{text: string, html: string}} those it has the words for
     */
    public static function of(string $type, ?int $organisationId, array $values, ?string $name = null): array
    {
        $template = Templates::effective($type, 'email', $organisationId);
        $short = app(NotificationTypes::class)->get($type)['short']['text'] ?? '';
        $text = trim((string) $short) !== '' ? WhatsApp::filled(WhatsApp::parameters($type, $values, $name)) : null;

        return array_filter([
            'email' => $template ? ['subject' => SendNotification::subject($template, $values), 'html' => SendNotification::html($organisationId, $template, $values)] : null,
            // WhatsApp shows the same marks.
            'whatsapp' => $text !== null ? ['text' => $text, 'html' => Renderer::formatted($text)] : null,
        ]);
    }
}
