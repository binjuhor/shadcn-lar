<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HtmlSanitizer\{HtmlSanitizer, HtmlSanitizerConfig};

/**
 * Rich-text HTML (e.g. from the Tiptap editor) that is rendered with
 * dangerouslySetInnerHTML. Sanitized when written, so the database stays clean,
 * and when read, so rows saved before this cast existed are safe to render too.
 */
class SanitizedHtml implements CastsAttributes
{
    private static ?HtmlSanitizer $sanitizer = null;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::sanitize($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::sanitize($value);
    }

    public static function sanitize(mixed $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        return self::sanitizer()->sanitize((string) $html);
    }

    private static function sanitizer(): HtmlSanitizer
    {
        return self::$sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig)
                // Formatting, headings, lists, tables, links, images, code blocks...
                // without scripts, event handlers, iframes or inline styles.
                ->allowSafeElements()
                ->allowRelativeLinks()
                ->allowRelativeMedias()
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
                // The editor can embed pasted images as data: URIs.
                ->allowMediaSchemes(['http', 'https', 'data'])
                // Used by the editor for code highlighting and image alignment.
                ->allowAttribute('class', '*')
                ->allowAttribute('target', 'a')
                // Long articles must not be truncated (the default limit is 20,000 characters).
                ->withMaxInputLength(-1)
        );
    }
}
