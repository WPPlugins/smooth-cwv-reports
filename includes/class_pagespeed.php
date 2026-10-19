<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the admin output boundary.

/** Google runs Lighthouse remotely; WordPress only requests and stores the results. */
class PageSpeed {
    public const KEY = 'smooth_cwv_pagespeed_key';
    private const API = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';

    public static function key(): string { return (string) get_option( self::KEY, '' ); }

    public static function require_key(): void {
        if ( '' === self::key() ) { throw new \RuntimeException( __( 'Add your PageSpeed Insights API key in Settings before running a test.', 'smooth-cwv-reports' ) ); }
    }

    public static function run( string $url, string $device ): array {
        self::require_key();
        $base = Settings::website_url();
        $url = Settings::validate_url( $url, $base );
        if ( ! in_array( $device, [ 'mobile', 'desktop' ], true ) ) { throw new \RuntimeException( 'Invalid report device.' ); }
        $endpoint = add_query_arg( [ 'url' => $url, 'strategy' => $device ], self::API );
        foreach ( [ 'performance', 'accessibility', 'best-practices', 'seo' ] as $category ) { $endpoint .= '&category=' . $category; }
        $response = wp_remote_get( $endpoint, [
            'timeout' => 120, 'redirection' => 0, 'limit_response_size' => 24 * 1024 * 1024,
            'headers' => [ 'X-Goog-Api-Key' => self::key(), 'Accept' => 'application/json' ],
        ] );
        if ( is_wp_error( $response ) ) { throw new \RuntimeException( __( 'PageSpeed Insights could not be reached or timed out. Retry the test.', 'smooth-cwv-reports' ) ); }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $data = is_array( $data ) ? $data : [];
        if ( 200 !== $code ) { throw new \RuntimeException( self::error_message( $code, $data ) ); }
        $lhr = $data['lighthouseResult'] ?? null;
        if ( ! is_array( $lhr ) || ! empty( $lhr['runtimeError'] ) || empty( $lhr['categories'] ) || ! is_array( $lhr['audits'] ?? null ) || ( $lhr['configSettings']['formFactor'] ?? '' ) !== $device ) {
            throw new \RuntimeException( __( 'PageSpeed Insights did not complete the audit. The selected page must be accessible to Google over the public internet.', 'smooth-cwv-reports' ) );
        }
        foreach ( [ 'requestedUrl', 'finalUrl' ] as $field ) {
            if ( ! is_string( $lhr[ $field ] ?? null ) || '' === $lhr[ $field ] ) { throw new \RuntimeException( __( 'PageSpeed Insights returned an incomplete page URL.', 'smooth-cwv-reports' ) ); }
        }
        if ( Settings::validate_url( $lhr['requestedUrl'], $base ) !== $url ) { throw new \RuntimeException( __( 'PageSpeed Insights returned a result for a different page.', 'smooth-cwv-reports' ) ); }
        self::validate_final_url( $lhr['finalUrl'], $base );
        return $lhr;
    }

    /** Allow canonical redirects in Google's result without widening audit input validation. */
    private static function validate_final_url( string $url, string $base ): void {
        $site = wp_parse_url( $base );
        $final = wp_parse_url( $url );
        $host = strtolower( $site['host'] );
        $final_host = strtolower( $final['host'] ?? '' );
        // Only the exact www/non-www pair, never arbitrary subdomains or suffix matches.
        if ( ! filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP )
            && ( 'www.' . $host === $final_host || 'www.' . $final_host === $host ) ) {
            $host = $final_host;
        }
        $scheme = $site['scheme'];
        $port = $site['port'] ?? ( 'https' === $scheme ? 443 : 80 );
        if ( 'http' === $scheme && 80 === $port && 'https' === ( $final['scheme'] ?? '' ) && 443 === ( $final['port'] ?? 443 ) ) {
            $scheme = 'https';
            $port = 443;
        }
        try {
            Settings::validate_url( $url, $scheme . '://' . $host . ':' . $port . ( $site['path'] ?? '/' ) );
        } catch ( \RuntimeException $error ) {
            throw new \RuntimeException( __( 'The tested page redirected outside the configured website. Set Website URL to its final public address in Settings, then run the test again.', 'smooth-cwv-reports' ) );
        }
    }

    /** Preserve Google's diagnostic without exposing credentials in stored errors. */
    private static function error_message( int $code, array $data ): string {
        $error = is_array( $data['error'] ?? null ) ? $data['error'] : [];
        $reasons = [];
        foreach ( [ 'details', 'errors' ] as $field ) {
            foreach ( (array) ( $error[ $field ] ?? [] ) as $detail ) {
                $reason = is_array( $detail ) ? ( $detail['reason'] ?? '' ) : '';
                if ( is_string( $reason ) && preg_match( '/^[a-zA-Z][a-zA-Z0-9_.-]{0,79}$/D', $reason ) ) { $reasons[] = $reason; }
            }
        }
        $reasons = array_unique( $reasons );
        $has = static fn( array $values ): bool => (bool) array_intersect( $values, $reasons );
        if ( $has( [ 'lighthouseUserError' ] ) ) {
            $help = __( 'Google could not complete the Lighthouse audit. The page must be reachable from the public internet; local addresses such as wordpress.test cannot be tested.', 'smooth-cwv-reports' );
        } elseif ( $has( [ 'API_KEY_INVALID', 'keyInvalid', 'keyExpired', 'API_KEY_EXPIRED' ] ) ) {
            $help = __( 'Google rejected the API key. Remove it in Settings and save a valid PageSpeed Insights API key.', 'smooth-cwv-reports' );
        } elseif ( $has( [ 'SERVICE_DISABLED', 'accessNotConfigured' ] ) ) {
            $help = __( 'Enable the PageSpeed Insights API in the Google Cloud project that owns this key, then retry.', 'smooth-cwv-reports' );
        } elseif ( $has( [ 'API_KEY_HTTP_REFERRER_BLOCKED', 'ipRefererBlocked' ] ) ) {
            $help = __( 'The API key restrictions blocked this server request. Use a server key restricted to the hosting server IP address instead of website HTTP referrers.', 'smooth-cwv-reports' );
        } elseif ( $has( [ 'API_KEY_IP_ADDRESS_BLOCKED' ] ) ) {
            $help = __( 'The hosting server IP address is not allowed by this API key. Update its IP restrictions in Google Cloud.', 'smooth-cwv-reports' );
        } elseif ( $has( [ 'API_KEY_SERVICE_BLOCKED' ] ) ) {
            $help = __( 'This API key does not allow PageSpeed Insights. Add PageSpeed Insights API to its API restrictions in Google Cloud.', 'smooth-cwv-reports' );
        } elseif ( 429 === $code || $has( [ 'RATE_LIMIT_EXCEEDED', 'QUOTA_EXCEEDED', 'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded' ] ) ) {
            $help = __( 'The PageSpeed Insights quota has been reached. Check your Google Cloud quota and retry later.', 'smooth-cwv-reports' );
        } elseif ( $code >= 500 ) {
            $help = __( 'PageSpeed Insights is unavailable. Retry the test later.', 'smooth-cwv-reports' );
        } else {
            $help = __( 'PageSpeed Insights rejected the request. See the Google error below.', 'smooth-cwv-reports' );
        }
        $message = isset( $error['message'] ) && is_string( $error['message'] ) ? sanitize_text_field( $error['message'] ) : '';
        $diagnostic = implode( ', ', $reasons ) . ( $message ? ': ' . $message : '' );
        $key = self::key();
        if ( '' !== $key ) { $diagnostic = str_replace( [ $key, rawurlencode( $key ) ], '[REDACTED]', $diagnostic ); }
        $diagnostic = preg_replace( '/AIza[a-zA-Z0-9_-]+/', '[REDACTED]', $diagnostic );
        return $help . ' ' . sprintf(
            /* translators: %d: HTTP status returned by the Google PageSpeed Insights API. */
            __( '(HTTP %d)', 'smooth-cwv-reports' ), $code
        ) . ( $diagnostic ? ' ' . substr( ltrim( $diagnostic, ': ' ), 0, 1200 ) : '' );
    }

    public static function summary( array $lhr ): array {
        $summary = [];
        foreach ( [ 'performance', 'accessibility', 'best-practices', 'seo' ] as $category ) {
            $score = $lhr['categories'][ $category ]['score'] ?? null;
            $summary[ str_replace( '-', '_', $category ) ] = is_numeric( $score ) ? (int) round( $score * 100 ) : null;
        }
        foreach ( [ 'fcp' => 'first-contentful-paint', 'lcp' => 'largest-contentful-paint', 'cls' => 'cumulative-layout-shift', 'ttfb' => 'server-response-time', 'tbt' => 'total-blocking-time' ] as $metric => $audit ) {
            $value = $lhr['audits'][ $audit ]['numericValue'] ?? null;
            $summary[ $metric ] = is_numeric( $value ) && is_finite( (float) $value ) ? $value : null;
        }
        $summary['inp'] = null;
        return $summary;
    }
}
