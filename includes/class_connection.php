<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped at the admin output boundary.

/** Smooth Bundle's shared /integrate flow; credentials never appear in Settings. */
class Connection {
    public static function start(): string {
        $state = bin2hex( random_bytes( 24 ) );
        $key = 'smooth_cwv_auth_' . get_current_user_id();
        $previous = get_transient( $key );
        if ( is_string( $previous ) ) { delete_transient( 'smooth_cwv_state_' . $previous ); }
        set_transient( $key, $state, 15 * MINUTE_IN_SECONDS );
        set_transient( 'smooth_cwv_state_' . $state, get_current_user_id(), 15 * MINUTE_IN_SECONDS );
        return add_query_arg( [
            'api_key_name' => rawurlencode( self::label() ), 'project_type' => 'cwv_pipeline',
            'callback' => rawurlencode( add_query_arg( [ 'action' => 'smooth_cwv_callback', 'state' => $state ], admin_url( 'admin-post.php' ) ) ),
        ], 'https://smoothbundle.com/integrate' );
    }

    public static function finish( string $state, string $token, string $project ): void {
        if ( ! preg_match( '/^[a-f0-9]{48}$/D', $state ) || (int) get_transient( 'smooth_cwv_state_' . $state ) !== get_current_user_id() || ! get_current_user_id() ) {
            throw new \RuntimeException( __( 'The connection session expired or belongs to another user. Start connection again.', 'smooth-cwv-reports' ) );
        }
        // Consume once, including rejected callbacks. Never fall back to an unrelated session.
        delete_transient( 'smooth_cwv_state_' . $state );
        delete_transient( 'smooth_cwv_auth_' . get_current_user_id() );
        Smooth_Client::activate( $token, $project );
    }

    public static function label(): string {
        return 'Smooth CWV Reports - ' . wp_parse_url( home_url(), PHP_URL_HOST );
    }

    public static function guest_start(): void {
        $result = Smooth_Client::request( 'POST', '/auth/cli', [ 'guest' => true, 'label' => self::label(), 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) ] );
        if ( empty( $result['key_id'] ) || ! is_string( $result['key_id'] ) ) {
            throw new \RuntimeException( __( 'Smooth Bundle did not start the guest connection. Try connecting with your account.', 'smooth-cwv-reports' ) );
        }
        set_transient( 'smooth_cwv_guest_' . get_current_user_id(), $result['key_id'], 10 * MINUTE_IN_SECONDS );
    }

    public static function guest_poll(): bool {
        $key = get_transient( 'smooth_cwv_guest_' . get_current_user_id() );
        if ( ! is_string( $key ) || ! $key ) { throw new \RuntimeException( __( 'Guest connection expired. Start again.', 'smooth-cwv-reports' ) ); }
        $result = Smooth_Client::request( 'POST', '/auth/cli/poll', [ 'keyId' => $key ] );
        if ( 'pending' === ( $result['status'] ?? '' ) ) { return false; }
        delete_transient( 'smooth_cwv_guest_' . get_current_user_id() );
        $token = $result['api_key'] ?? '';
        if ( ! is_string( $token ) || ! $token ) { throw new \RuntimeException( __( 'Guest authorization failed. Connect with your Smooth Bundle account.', 'smooth-cwv-reports' ) ); }
        $project = Smooth_Client::request( 'POST', '/projects', [ 'name' => self::label(), 'type' => 'cwv_pipeline', 'isPublic' => false, 'blockBots' => false, 'blockHeadless' => false, 'failIfExist' => false ], $token );
        $project = $project['project'] ?? $project;
        Smooth_Client::activate( $token, (string) ( $project['id'] ?? $project['_id'] ?? $project['project_id'] ?? $project['projectId'] ?? '' ), 'guest' );
        return true;
    }
}
