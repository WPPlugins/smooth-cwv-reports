<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Settings {
	public const KEY = 'smooth_cwv_settings';

	public static function all(): array {
		$settings = array_merge( [
			'url' => home_url( '/' ), 'website_url' => '', 'frequency' => 'manual',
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

	/** Read directly to avoid recursion while migrating legacy target settings. */
	public static function website_url(): string {
		$settings = (array) get_option( self::KEY, [] );
		return ! empty( $settings['website_url'] ) ? $settings['website_url'] : home_url( '/' );
	}

	public static function validate_website_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) { return ''; }
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 4096 || ! is_array( $parts ) || empty( $parts['host'] )
			|| ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', rawurldecode( $parts['path'] ?? '/' ) )
			|| preg_match( '/[\s\\\\]/', $url ) || esc_url_raw( $url, [ 'http', 'https' ] ) !== $url ) {
			throw new \RuntimeException( __( 'Enter a valid HTTP(S) Website URL without credentials, a query string or a fragment.', 'smooth-cwv-reports' ) );
		}
		return trailingslashit( $url );
	}

	/** Preserve the selected content path and query when using a separate public frontend. */
	public static function map_url( string $url, string $from, string $to ): string {
		$url = self::validate_url( $url, $from );
		$parts = wp_parse_url( $url );
		$root = untrailingslashit( (string) wp_parse_url( $from, PHP_URL_PATH ) );
		$path = $parts['path'] ?? '/';
		if ( $root && $path !== $root && ! str_starts_with( $path, $root . '/' ) ) {
			throw new \RuntimeException( __( 'The page path does not match the website URL.', 'smooth-cwv-reports' ) );
		}
		return self::validate_url( trailingslashit( $to ) . ltrim( substr( $path, strlen( $root ) ), '/' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ), $to );
	}

	public static function test_url( string $url, ?string $website_url = null ): string {
		$base = $website_url ?? self::website_url();
		$base = $base ?: home_url( '/' );
		try { return self::map_url( $url, home_url( '/' ), $base ); }
		catch ( \RuntimeException $error ) {
			// Headless permalink filters may already return the public frontend URL.
			return self::validate_url( $url, $base );
		}
	}

	public static function validate_url( string $url, ?string $base = null ): string {
		$url = esc_url_raw( trim( $url ), [ 'http', 'https' ] );
		$parts = wp_parse_url( $url );
		$home = wp_parse_url( $base ?? home_url( '/' ) );
		// This is a site auditing plugin, not an arbitrary server-side URL fetcher.
		if ( strlen( $url ) > 4096 || ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' )
			|| ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 ) ) !== ( $home['port'] ?? ( 'https' === $home['scheme'] ? 443 : 80 ) )
			|| ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) ) {
			throw new \RuntimeException( __( 'Enter an HTTP(S) URL on the configured website, using the same port as its URL.', 'smooth-cwv-reports' ) );
		}
		$path = rawurldecode( $parts['path'] ?? '/' );
        $root = untrailingslashit( rawurldecode( $home['path'] ?? '' ) );
        if ( $parts['scheme'] !== $home['scheme'] || preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path ) || ( $root && $path !== $root && ! str_starts_with( $path, $root . '/' ) ) ) {
            throw new \RuntimeException( __( 'The selected page must belong to the configured website.', 'smooth-cwv-reports' ) );
        }
        return preg_replace( '/#.*$/', '', $url );
	}
}
