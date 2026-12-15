<?php

if (! function_exists('format_bdt')) {
    function format_bdt(float|int|string $amount): string
    {
        return '৳ ' . number_format((float) $amount, 0, '.', ',');
    }
}

if (! function_exists('site_setting')) {
    function site_setting(string $key, mixed $default = null): mixed
    {
        return \App\Models\SiteSetting::get($key, $default);
    }
}

if (! function_exists('format_card_denomination')) {
    function format_card_denomination(float|int|string $amount, string $currency = 'USD'): string
    {
        return number_format((float) $amount, 2) . ' ' . $currency;
    }
}

if (! function_exists('generate_order_number')) {
    /**
     * A fresh order number in the long-standing BD<year>-<six digits> shape.
     *
     * `orders.order_number` is unique, and six digits is only a million slots
     * that reset each January -- by the birthday paradox a shop doing a
     * thousand orders a year had roughly a two-in-five chance of a collision,
     * and a collision here is not a duplicate number but an exception thrown
     * mid-checkout at whichever customer drew it. So the number is checked
     * before it is handed back.
     *
     * The format is unchanged, so every number already printed on an invoice
     * or quoted in an e-mail still reads and still looks up the same way.
     */
    function generate_order_number(): string
    {
        $prefix = 'BD' . date('Y') . '-';

        foreach (range(1, 10) as $ignored) {
            $number = $prefix . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            if (! \App\Models\Order::where('order_number', $number)->exists()) {
                return $number;
            }
        }

        // Ten draws missed, so the six-digit space is crowded. Widen it rather
        // than lose the sale; the prefix still sorts and reads as before.
        return $prefix . strtoupper(bin2hex(random_bytes(4)));
    }
}

if (! function_exists('safe_html')) {
    /**
     * Admin-authored HTML, run through the allowlist in App\Support\SafeHtml
     * before it is echoed raw.
     *
     * Every `{!! !!}` on the site that prints stored markup goes through this.
     * Blade's escaping is the rule; this is what makes the handful of
     * exceptions to it safe.
     */
    function safe_html(?string $html, string $profile = \App\Support\SafeHtml::STOREFRONT): string
    {
        return \App\Support\SafeHtml::clean($html, $profile);
    }
}

if (! function_exists('json_ld')) {
    /**
     * A structured-data block, encoded so it cannot end the script element it
     * sits in.
     *
     * JSON_UNESCAPED_SLASHES on its own leaves "</script>" intact inside a
     * string, and these blocks carry customer-written text -- a review body,
     * a reviewer's name. A review reading `</script><script>...` would close
     * the JSON-LD block and open a real one. JSON_HEX_TAG escapes < and > to
     * < and >, which crawlers parse to exactly the same characters
     * and a browser's HTML parser cannot read as a tag at all.
     *
     * The slashes and the Unicode stay unescaped, so URLs and Bengali still
     * read as they always have in view-source.
     */
    function json_ld(mixed $data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }
}
