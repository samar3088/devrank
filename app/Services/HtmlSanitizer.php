<?php

namespace App\Services;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitises user-authored rich text (forum topics & replies) before it is
 * stored, so the HTML we later render with dangerouslySetInnerHTML can never
 * carry scripts, event handlers, javascript: URLs, iframes, or styles.
 *
 * This is the single trust boundary for forum HTML — always run body content
 * through clean() on the way IN (never rely on the client editor).
 */
class HtmlSanitizer
{
    private HTMLPurifier $purifier;

    public function __construct()
    {
        $config = HTMLPurifier_Config::createDefault();

        // Whitelist: exactly the formatting the TipTap editor can produce.
        $config->set('HTML.Allowed', implode(',', [
            'p', 'br', 'strong', 'em', 's', 'u',
            'h2', 'h3',
            'ul', 'ol', 'li',
            'blockquote',
            'pre', 'code',
            'a[href|title|rel|target]',
            'img[src|alt|width]',
            'hr',
        ]));

        // Links: force safe schemes and add rel/target hardening.
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('HTML.TargetBlank', true);       // target="_blank" on links
        $config->set('HTML.Nofollow', true);          // rel="nofollow" on links
        $config->set('Attr.AllowedFrameTargets', ['_blank']);

        $config->set('AutoFormat.RemoveEmpty', true);
        $config->set('AutoFormat.AutoParagraph', false);

        // Compiled-definition cache (created on demand).
        $cacheDir = storage_path('app/htmlpurifier');
        if (! is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $config->set('Cache.SerializerPath', $cacheDir);

        $this->purifier = new HTMLPurifier($config);
    }

    public function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return $this->ownPicturesOnly($this->purifier->purify($html));
    }

    /** A picture on another site would tell that site who reads the post, so only uploaded ones stay. */
    private function ownPicturesOnly(string $html): string
    {
        $own = '#src="(' . preg_quote(rtrim((string) config('app.url'), '/'), '#') . ')?/storage/forum-images/[\w.-]+"#';

        return preg_replace_callback('/<img\b[^>]*>/', fn ($m) => preg_match($own, $m[0]) ? $m[0] : '', $html);
    }

    /** Characters a reader can see: no tags, and blanks (also &nbsp; and invisible ones) count once. */
    public function textLength(string $html): int
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen(trim(preg_replace('/[\p{Z}\p{C}]+/u', ' ', $text)));
    }
}
