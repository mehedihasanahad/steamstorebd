<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The allowlist every piece of stored HTML passes through before it is echoed
 * raw.
 *
 * The storefront and the campaign bodies both render admin-authored markup
 * with {!! !!}, because a redemption guide written as a bulleted list has to
 * arrive as a bulleted list. That is a deliberate exception to Blade's
 * escaping, and an exception is only safe while something else is checking
 * the content. This is that something else.
 *
 * It is an allowlist, not a blocklist: a tag or an attribute that is not
 * named below is dropped, so there is no filter to slip past with a novel
 * encoding. `script`, `iframe`, `object`, every `on*` handler and every
 * `javascript:` URL fall out by never having been allowed in.
 *
 * Two profiles, because the two destinations genuinely differ. STOREFRONT
 * matches what the RichEditor toolbars can produce -- headings, emphasis,
 * lists, links -- and nothing else. EMAIL has to carry the table-and-inline-
 * style markup that mail clients require, so it allows tables, images and the
 * `style` attribute; it still allows no script of any kind.
 *
 * Sanitising happens on output rather than on save on purpose: content already
 * sitting in the database was written before this existed, and cleaning it on
 * the way in would have left every existing row untouched.
 */
final class SafeHtml
{
    public const STOREFRONT = 'storefront';

    public const EMAIL = 'email';

    /** @var array<string, HtmlSanitizer> */
    private static array $sanitizers = [];

    /**
     * Admin-authored markup, cleaned for the page or the message it is bound
     * for. A null or blank value comes back as an empty string so callers can
     * echo the result without a guard.
     */
    public static function clean(?string $html, string $profile = self::STOREFRONT): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        return trim(self::sanitizer($profile)->sanitize($html));
    }

    private static function sanitizer(string $profile): HtmlSanitizer
    {
        return self::$sanitizers[$profile] ??= new HtmlSanitizer(
            $profile === self::EMAIL ? self::emailConfig() : self::storefrontConfig(),
        );
    }

    /**
     * What the storefront RichEditor toolbars can actually emit, plus the
     * paragraph and line-break wrappers the editor adds by itself.
     */
    private static function storefrontConfig(): HtmlSanitizerConfig
    {
        // Symfony truncates at 20 KB by default and says nothing about it. A
        // long redemption guide or a pasted campaign template passes that
        // easily, and losing the back half of a page silently is a worse
        // failure than anything this class is here to prevent.
        $config = (new HtmlSanitizerConfig)
            ->withMaxInputLength(2_000_000)
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['https', 'data'])
            ->allowRelativeMedias();

        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'span', 'div', 'small', 'code', 'pre', 'hr'] as $element) {
            $config = $config->allowElement($element);
        }

        // rel is forced rather than allowed: an admin-authored link opened in
        // a new tab should not hand the destination a window.opener handle,
        // and leaving that to whoever wrote the link means it is set on some
        // and not others. Deliberately without `nofollow` -- these links are
        // editorial and several of them point back into our own catalogue.
        return $config
            ->allowElement('a', ['href', 'title', 'target'])
            // No current toolbar offers an image, so nothing on the site uses
            // this today. It is allowed anyway so that switching one on later
            // does not quietly swallow the pictures: an img with its handlers
            // stripped carries nothing executable.
            ->allowElement('img', ['src', 'alt', 'width', 'height', 'title', 'loading'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer');
    }

    /**
     * The same allowlist, widened to the markup an HTML e-mail is built from.
     *
     * `style` is allowed here and nowhere else. A mail client has no
     * stylesheet to lean on, so every rule is written onto the element -- that
     * is what EmailRichText spends its time doing. CSS cannot execute on its
     * own, and the elements that could host a payload are still absent.
     */
    private static function emailConfig(): HtmlSanitizerConfig
    {
        // Every element an inline style may sit on, named in one call on
        // purpose: allowAttribute() *removes* the attribute from every element
        // it is not given, so calling it once per element leaves the style on
        // whichever element happened to be last.
        $styleable = [
            'p', 'span', 'div', 'a', 'table', 'tr', 'td', 'th', 'img', 'ul', 'ol', 'li',
            'h1', 'h2', 'h3', 'h4', 'blockquote', 'strong', 'em', 'b', 'i', 'u', 's',
            'center', 'tbody', 'thead', 'tfoot', 'hr', 'small', 'code', 'pre', 'br',
        ];

        $config = self::storefrontConfig()
            ->allowElement('img', ['src', 'alt', 'width', 'height', 'title'])
            ->allowElement('table', ['width', 'align', 'border', 'cellpadding', 'cellspacing', 'role'])
            ->allowElement('thead')
            ->allowElement('tbody')
            ->allowElement('tfoot')
            ->allowElement('tr', ['align', 'valign'])
            ->allowElement('td', ['align', 'valign', 'width', 'height', 'colspan', 'rowspan'])
            ->allowElement('th', ['align', 'valign', 'width', 'height', 'colspan', 'rowspan'])
            ->allowElement('h1')
            ->allowElement('center');

        return $config
            ->allowAttribute('style', $styleable)
            ->allowAttribute('class', '*');
    }
}
