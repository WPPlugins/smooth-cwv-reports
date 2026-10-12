<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the admin output boundary.

/** Private report payloads use non-autoloaded WordPress options. */
class Storage {
    private const OPTION_PREFIX = 'smooth_cwv_payload_';

    private static function option_key( string $name ): string {
        if ( ! preg_match( '/^db-[a-f0-9]{48}\.json$/D', $name ) ) { throw new \RuntimeException( 'Invalid report reference.' ); }
        return self::OPTION_PREFIX . $name;
    }

    /** Confirm persistence instead of trusting the value cached by the Options API. */
    private static function saved_value( string $key ) {
        wp_cache_delete( $key, 'options' );
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $missing ) && isset( $missing[ $key ] ) ) {
            unset( $missing[ $key ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
        return get_option( $key );
    }

    public static function write( string $contents, string $format ): string {
        if ( 'json' !== $format || '' === $contents ) { throw new \RuntimeException( 'Invalid report file.' ); }
        // Report manifests keep opaque references, never payloads.
        $name = 'db-' . bin2hex( random_bytes( 24 ) ) . '.json';
        $key = self::option_key( $name );
        if ( ! add_option( $key, $contents, '', false ) ) {
            throw new \RuntimeException( __( 'Could not save the report in the database.', 'smooth-cwv-reports' ) );
        }
        if ( self::saved_value( $key ) !== $contents ) {
            delete_option( $key );
            throw new \RuntimeException( __( 'Could not save the complete report in the database.', 'smooth-cwv-reports' ) );
        }
        return $name;
    }

    public static function read( string $name ): string {
        $key = self::option_key( $name );
        $stored = get_option( $key );
        if ( is_string( $stored ) && '' !== $stored ) {
            return $stored;
        }
        throw new \RuntimeException( __( 'The local report is missing. Restore it from your backup.', 'smooth-cwv-reports' ) );
    }

    public static function remove( string $name, bool $required = false ): void {
        if ( ! $name ) { return; }
        $key = self::option_key( $name );
        if ( ! delete_option( $key ) ) {
            // WordPress can cache a missing option even when DELETE failed.
            $remaining = self::saved_value( $key );
            if ( $required && false !== $remaining ) { throw new \RuntimeException( __( 'Local report data could not be removed. Please try again.', 'smooth-cwv-reports' ) ); }
        }
    }
}
