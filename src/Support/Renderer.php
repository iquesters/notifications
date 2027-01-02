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
            $value = (string) ($values[$name] ?? '');
            // A plain one keeps its outer spaces: a wording can rely on them.
            $html = str_replace($token, $formatted ? self::formatted(trim($value)) : nl2br(e(trim($value, "\r\n")), false), $html);
        }

        return $html;
    }

    /** A text somebody wrote, as HTML: escaped, with *bold*, _italic_ (as in a WhatsApp chat), its links and its line breaks. */
    public static function formatted(string $text): string
    {
        // Links first, out of the way: an underscore in one isn't a mark.
        $links = [];
        $text = str_replace(["\x02", "\x03"], '', $text);
        $text = preg_replace_callback('~https?://[^\s<>"\'.,!?;:)*_][^\s<>"\']*~i', function ($m) use (&$links, $text) {
            [$found, $at] = $m[0];
            $link = self::link($found, (string) strrchr("\n".substr($text, 0, $at), "\n"));
            $links[] = $link;

            return "\x02".(count($links) - 1)."\x03".substr($found, strlen($link));
        }, $text, flags: PREG_OFFSET_CAPTURE);
        $html = e($text);
        foreach (['\*' => 'strong', '_' => 'em'] as $mark => $tag) {
            $html = preg_replace("/(?<![\\p{L}\\p{N}{$mark}]){$mark}(?=\\S)([^{$mark}\\n]+)(?<=\\S){$mark}(?![\\p{L}\\p{N}{$mark}])/u", "<{$tag}>$1</{$tag}>", $html) ?? $html;
        }
        $html = preg_replace_callback('/\x02(\d+)\x03/', fn ($m) => '<a href="'.e($links[(int) $m[1]]).'">'.e($links[(int) $m[1]]).'</a>', $html);

        return nl2br($html, false);
    }

    /** A link found in a text, without what belongs to the sentence around it: its full stop, its bracket, the mark that ends its *bold*. */
    private static function link(string $found, string $before): string
    {
        while (preg_match('/[.,!?;:)*_]$/', $found)) {
            $last = substr($found, -1);
            $own = match ($last) {
                ')' => substr_count($found, '(') >= substr_count($found, ')'),
                // One opened earlier in the line ends here.
                '*', '_' => substr_count($before, $last) % 2 === 0,
                default => false,
            };
            if ($own) {
                break;
            }
            $found = substr($found, 0, -1);
        }

        return $found;
    }
}
