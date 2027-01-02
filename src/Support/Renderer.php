<?php

namespace Iquesters\Notifications\Support;

use Illuminate\Support\Str;

/**
 * Fills a template: {{name}} placeholders with values (escaped in HTML), the
 * body's light formatting (Markdown: **bold**, lists, [links](…)) as HTML. No
 * Blade: a template can't run code. Unknown placeholders are left out. A value
 * keeps its line breaks; one that somebody wrote themselves, {{name|formatted}}, also its
 * *bold*, _italic_ and links (formatted()).
 */
class Renderer
{
    private const PLACEHOLDER = '/\{\{\s*([a-z0-9_.]+)\s*(\|\s*formatted\s*)?\}\}/i';

    public static function text(?string $template, array $values): string
    {
        return trim(preg_replace_callback(self::PLACEHOLDER, fn ($m) => (string) ($values[$m[1]] ?? ''), (string) $template));
    }

    public static function html(?string $template, array $values): string
    {
        $tokens = [];
        // Placeholders become tokens first, so a value is never read as formatting.
        $marked = preg_replace_callback(self::PLACEHOLDER, function ($m) use (&$tokens) {
            $token = 'NTFTOKEN'.count($tokens).'X';
            $tokens[$token] = [$m[1], isset($m[2])];

            return $token;
        }, (string) $template);
        $html = Str::markdown($marked, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        foreach ($tokens as $token => [$name, $formatted]) {
            $value = trim((string) ($values[$name] ?? ''));
            $html = str_replace($token, $formatted ? self::formatted($value) : nl2br(e($value), false), $html);
        }

        return $html;
    }

    /** A text somebody wrote, as HTML: escaped, with *bold*, _italic_ (as in a WhatsApp chat), its links and its line breaks. */
    public static function formatted(string $text): string
    {
        // Links first, out of the way: an underscore in one isn't a mark.
        $links = [];
        $text = preg_replace_callback('~https?://[^\s<>"\']*[^\s<>"\'.,!?;:)*_]~i', function ($m) use (&$links) {
            $links[] = $m[0];

            return "\x02".(count($links) - 1)."\x03";
        }, str_replace(["\x02", "\x03"], '', $text));
        $html = e($text);
        foreach (['\*' => 'strong', '_' => 'em'] as $mark => $tag) {
            $html = preg_replace("/(?<![\\p{L}\\p{N}{$mark}]){$mark}(?=\\S)([^{$mark}\\n]+)(?<=\\S){$mark}(?![\\p{L}\\p{N}{$mark}])/u", "<{$tag}>$1</{$tag}>", $html) ?? $html;
        }
        $html = preg_replace_callback('/\x02(\d+)\x03/', fn ($m) => '<a href="'.e($links[(int) $m[1]]).'">'.e($links[(int) $m[1]]).'</a>', $html);

        return nl2br($html, false);
    }
}
