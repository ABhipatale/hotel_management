<?php

namespace App\Services\Reviews;

/**
 * Accepts only addresses of Google's own review / Maps pages, so the "Open Google Reviews" button can never be pointed at another site.
 * google.com/url?q=... (Google's own redirector) is refused as well: only the paths below are allowed.
 */
class GoogleReviewUrl
{
    private const RULES = [
        'g.page' => '#^/.+#',
        'maps.app.goo.gl' => '#^/.+#',
        'search.google.com' => '#^/local/writereview/?$#',
        'maps.google.com' => '#^/#',
    ];

    public static function isValid(?string $url): bool
    {
        $url = (string) $url;
        if ($url === '' || strlen($url) > 500 || preg_match('/[\s\\\\<>"\x00-\x1f]/', $url)) {
            return false;
        }
        $p = parse_url($url);
        if (! $p || strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) {
            return false;
        }
        $host = strtolower($p['host'] ?? '');
        $path = $p['path'] ?? '/';
        if (isset(self::RULES[$host])) {
            return (bool) preg_match(self::RULES[$host], $path);
        }

        // google.com / google.co.in: the Maps place page or the search page that opens the review box
        return in_array($host, ['google.com', 'www.google.com', 'google.co.in', 'www.google.co.in'], true)
            && (bool) preg_match('#^/(maps(/.*)?|search)$#', $path);
    }
}
