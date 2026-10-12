<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Settings {
	public const KEY = 'smooth_cwv_settings';

	public static function all(): array {
		$settings = array_merge( [
			'url' => home_url( '/' ), 'frequency' => 'manual',
			'connection' => 'manual', 'project_id' => '', 'api_key' => '',
			'connected' => false, 'run_on_update' => true,
            'excluded_types' => [], 'project_name' => '', 'user_email' => '', 'connection_mode' => 'account',
		], (array) get_option( self::KEY, [] ) );
		if ( ! isset( $settings['target'] ) ) { $settings['target'] = Targets::from_url( $settings['url'] ); }
		return $settings;
	}

	public static function credentials(): array {
		$s = self::all();
		if ( 'cdn' === $s['connection'] && class_exists( '\SmoothCDN\CDNConnector\Settings' ) ) {
			$cdn = new \SmoothCDN\CDNConnector\Settings();
			return [ 'api_key' => $cdn->get_access_token(), 'project_id' => $cdn->get( 'project_id', '' ), 'connected' => $cdn->is_connected() ];
		}
		return [ 'api_key' => $s['api_key'], 'project_id' => $s['project_id'], 'connected' => in_array( $s['connection'], [ 'manual', 'account' ], true ) && $s['connected'] ];
	}

	public static function validate_url( string $url ): string {
		$url = esc_url_raw( trim( $url ), [ 'http', 'https' ] );
		$parts = wp_parse_url( $url );
		$home = wp_parse_url( home_url( '/' ) );
		// This is a site auditing plugin, not an arbitrary server-side URL fetcher.
		if ( strlen( $url ) > 4096 || ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' )
			|| ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 ) ) !== ( $home['port'] ?? ( 'https' === $home['scheme'] ? 443 : 80 ) )
			|| ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) ) {
			throw new \RuntimeException( __( 'Enter an HTTP(S) URL on this WordPress site, using the same port as the site URL.', 'smooth-cwv-reports' ) );
		}
		$path = rawurldecode( $parts['path'] ?? '/' );
        $root = untrailingslashit( rawurldecode( $home['path'] ?? '' ) );
        if ( $parts['scheme'] !== $home['scheme'] || preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path ) || ( $root && $path !== $root && ! str_starts_with( $path, $root . '/' ) ) ) {
            throw new \RuntimeException( __( 'The selected page must belong to this WordPress installation.', 'smooth-cwv-reports' ) );
        }
        return preg_replace( '/#.*$/', '', $url );
	}
}
