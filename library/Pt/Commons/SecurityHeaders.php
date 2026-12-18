<?php

/**
 * Security headers sent with every page the app serves.
 *
 * The web server may send the same headers. The app sends them too, so an
 * install without that server config is still covered. The Content Security
 * Policy is report-only: browsers log what it would block and block nothing.
 */
final class Pt_Commons_SecurityHeaders
{
    private const string CDN_HOSTS = 'https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://unpkg.com https://cdn.plyr.io';

    /** The home page video plays in a lightbox that frames the video site's player. */
    private const string VIDEO_HOSTS = 'https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com';

    /**
     * The headers for one request, as name => value.
     *
     * @param array<string, mixed> $server the request's $_SERVER
     * @return array<string, string>
     */
    public static function forRequest(array $server): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy-Report-Only' => self::contentSecurityPolicy(),
        ];
        // Browsers ignore HSTS sent over plain HTTP, so send it only over HTTPS.
        // It covers this host alone, because other hosts of the domain may still be HTTP.
        if (self::isHttps($server)) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        return $headers;
    }

    /** Send the headers, unless output has already started. */
    public static function send(): void
    {
        if (headers_sent()) {
            return;
        }
        foreach (self::forRequest($_SERVER) as $name => $value) {
            header("$name: $value");
        }
    }

    public static function contentSecurityPolicy(): string
    {
        $cdn = self::CDN_HOSTS;
        $video = self::VIDEO_HOSTS;
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' $cdn",
            "style-src 'self' 'unsafe-inline' $cdn",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data: $cdn",
            "connect-src 'self' $cdn",
            "frame-src 'self' blob: $video",
            "frame-ancestors 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }

    /** @param array<string, mixed> $server */
    private static function isHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';
        return is_string($https) && $https !== '' && strtolower($https) !== 'off';
    }
}
