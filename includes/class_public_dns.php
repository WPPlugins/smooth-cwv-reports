<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;

/** Browser Playground is private; elsewhere a public DNS address is only a prerequisite. */
class Public_DNS {
    public static function is_browser_playground(): bool {
        // An external frontend can be public even when WordPress runs in the browser.
        if ( strtolower( (string) wp_parse_url( Settings::website_url(), PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) { return false; }
        // These helpers belong to Playground's web-only MU plugin, not its shared
        // PHP-WASM/CLI runtime. This also covers instances hosted on custom domains.
        // https://github.com/WordPress/wordpress-playground/blob/trunk/packages/playground/remote/src/lib/playground-mu-plugin/0-playground.php
        return function_exists( 'playground_add_target_blank_to_external_links' )
            || function_exists( 'playground_report_url_to_parent' );
    }

    public static function check(): ?bool {
        if ( self::is_browser_playground() ) { return false; }
        // Never accept a hostname supplied by an AJAX caller or use the local resolver.
        $host = strtolower( rtrim( (string) wp_parse_url( Settings::website_url(), PHP_URL_HOST ), '.' ) );
        $host = trim( $host, '[]' );
        if ( filter_var( $host, FILTER_VALIDATE_IP ) ) { return self::public_ip( $host ); }
        if ( preg_match( '/[^\x00-\x7f]/', $host ) ) {
            $host = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 ) : false;
        }
        if ( ! $host || ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) { return null; }

        $uncertain = false;
        foreach ( [ 'A' => 1, 'AAAA' => 28 ] as $type => $number ) {
            $result = self::query( $host, $type, $number );
            if ( true === $result ) { return true; }
            if ( null === $result ) { $uncertain = true; }
        }
        return $uncertain ? null : false;
    }

    private static function query( string $host, string $type, int $number ): ?bool {
        $response = wp_remote_get( add_query_arg( [ 'name' => $host, 'type' => $type ], 'https://cloudflare-dns.com/dns-query' ), [
            'timeout' => 3, 'redirection' => 0, 'limit_response_size' => 65536,
            // Do not send WordPress's default User-Agent, which contains the full site URL.
            'user-agent' => 'Smooth-CWV-Reports/' . SMOOTH_CWV_VERSION,
            'headers' => [ 'Accept' => 'application/dns-json' ],
        ] );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) { return null; }
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || ! isset( $data['Status'] ) || ! empty( $data['TC'] ) ) { return null; }
        if ( 3 === $data['Status'] ) { return false; }
        if ( 0 !== $data['Status'] || ( isset( $data['Answer'] ) && ! is_array( $data['Answer'] ) ) ) { return null; }
        foreach ( $data['Answer'] ?? [] as $answer ) {
            if ( ! is_array( $answer ) ) { return null; }
            // Cloudflare recursively resolves CNAMEs; inspect the resulting address records.
            if ( ( $answer['type'] ?? null ) !== $number ) { continue; }
            $ip = $answer['data'] ?? null;
            $flag = 1 === $number ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
            if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP, $flag ) ) { return null; }
            if ( self::public_ip( $ip ) ) { return true; }
        }
        // NOERROR without an address (NODATA) is not evidence of a public website.
        return false;
    }

    private static function public_ip( string $ip ): bool {
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) { return false; }
        // PHP 8.1's filters do not exclude all special-use ranges (e.g. shared or multicast).
        $excluded = [
            '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24',
            '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
            '2001::/32', '2001:2::/48', '2001:10::/28', '2001:20::/28', '2001:db8::/32', '2002::/16', '3fff::/20',
        ];
        if ( str_contains( $ip, ':' ) && ! self::in_range( $ip, '2000::/3' ) ) { return false; }
        foreach ( $excluded as $range ) {
            if ( self::in_range( $ip, $range ) ) { return false; }
        }
        return true;
    }

    private static function in_range( string $ip, string $range ): bool {
        [ $network, $bits ] = explode( '/', $range );
        $address = inet_pton( $ip );
        $prefix = inet_pton( $network );
        if ( strlen( $address ) !== strlen( $prefix ) ) { return false; }
        $bytes = intdiv( (int) $bits, 8 );
        $remainder = (int) $bits % 8;
        if ( substr( $address, 0, $bytes ) !== substr( $prefix, 0, $bytes ) ) { return false; }
        return ! $remainder || ( ord( $address[ $bytes ] ) & ( 255 << ( 8 - $remainder ) ) ) === ( ord( $prefix[ $bytes ] ) & ( 255 << ( 8 - $remainder ) ) );
    }
}
