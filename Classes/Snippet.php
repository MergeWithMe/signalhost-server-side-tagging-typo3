<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

/**
 * The loader, built HERE from two validated values.
 *
 * It is never printed from anything the API sends, so a compromised API cannot
 * become script on every connected site. Byte for byte the inner lines of
 * `loaderSnippet()` in the SignalHost app (its contract test compares them).
 * No brand string, no comment, no id: filter lists must find nothing to match.
 */
final class Snippet
{
    /**
     * The loader JavaScript, or null when either value does not validate.
     */
    public static function js(string $host, string $loaderPath): ?string
    {
        $host = Validate::host($host);
        $path = Validate::loaderPath($loaderPath);
        if ($host === null || $path === null) {
            return null;
        }

        return implode("\n", [
            '(function (w, d, s, l, p) {',
            '  w[l] = w[l] || [];',
            "  w[l].push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });",
            '  var f = d.getElementsByTagName(s)[0],',
            '    j = d.createElement(s),',
            "    dl = l != 'dataLayer' ? '?l=' + l : '';",
            '  j.async = true;',
            "  j.src = 'https://" . $host . "/' + p + '.js' + dl;",
            '  f.parentNode.insertBefore(j, f);',
            "})(window, document, 'script', 'dataLayer', '" . $path . "');",
        ]);
    }

    /**
     * The exact text between <script> and </script>: what a CSP hash covers.
     */
    public static function inline(string $host, string $loaderPath): ?string
    {
        $js = self::js($host, $loaderPath);
        return $js === null ? null : "\n" . $js . "\n";
    }

    /**
     * The whole script element, with the CSP nonce when the site sends a policy.
     *
     * The opt-out attributes are the ones "delay JavaScript" optimizers honour:
     * a delayed loader loses every visitor who does not touch the page.
     */
    public static function tag(string $host, string $loaderPath, ?string $nonce = null): ?string
    {
        $inline = self::inline($host, $loaderPath);
        if ($inline === null) {
            return null;
        }
        $nonceAttribute = $nonce !== null && preg_match('/^[A-Za-z0-9+\/=_-]{8,200}$/', $nonce) === 1
            ? ' nonce="' . $nonce . '"'
            : '';
        return '<script' . $nonceAttribute
            . ' data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" nowprocket>'
            . $inline . "</script>\n";
    }
}
