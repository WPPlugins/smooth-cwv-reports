<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;

/** Account-level usage uses the same /status contract as the other Smooth plugins. */
class Account {
    private static function key( array $credentials ): string {
        return 'smooth_cwv_account_' . substr( hash( 'sha256', $credentials['api_key'] . ':' . $credentials['project_id'] ), 0, 32 );
    }

    public static function cache( array $data, array $credentials ): void {
        // Cache only usage metadata, never report contents or the full account response.
        $usage = is_array( $data['usage'] ?? null ) ? $data['usage'] : [];
        $storage = is_array( $data['storage'] ?? null ) ? $data['storage'] : [];
        $limits = is_array( $data['limits'] ?? null ) ? $data['limits'] : [];
        set_transient( self::key( $credentials ), [
            'plan' => $data['user']['plan'] ?? $data['plan'] ?? null,
            'requests' => $usage['requests'] ?? null, 'max_requests' => $usage['maxRequests'] ?? $limits['maxRequests'] ?? null,
            'bandwidth' => $usage['bandwidth'] ?? null, 'max_bandwidth' => $usage['maxBandwidth'] ?? $limits['bandwidth'] ?? null,
            'storage' => $storage['used'] ?? null, 'max_storage' => $storage['max'] ?? $limits['storage'] ?? null,
        ], 300 );
    }

    public static function status(): array {
        $credentials = Settings::credentials();
        if ( ! $credentials['connected'] ) { return []; }
        $cached = get_transient( self::key( $credentials ) );
        if ( is_array( $cached ) ) { return $cached; }
        try {
            self::cache( Smooth_Client::request( 'GET', '/status', [], $credentials['api_key'] ), $credentials );
            return (array) get_transient( self::key( $credentials ) );
        } catch ( \RuntimeException $error ) {
            $failure = [ 'error' => __( 'Account usage is unavailable. Use Refresh to try again.', 'smooth-cwv-reports' ) ];
            set_transient( self::key( $credentials ), $failure, 60 );
            return $failure;
        }
    }

    public static function clear(): void { delete_transient( self::key( Settings::credentials() ) ); }

    public static function plan( $value ): string {
        if ( ! is_scalar( $value ) || '' === (string) $value ) { return '—'; }
        $plans = [ '-1' => 'Guest', '0' => 'Free', '1' => 'Starter', '2' => 'Pro', '3' => 'Enterprise', 'guest' => 'Guest', 'free' => 'Free', 'starter' => 'Starter', 'pro' => 'Pro', 'enterprise' => 'Enterprise' ];
        return $plans[ strtolower( (string) $value ) ] ?? (string) $value;
    }

    public static function metric( $used, $max, bool $bytes = false ): string {
        if ( ! is_numeric( $used ) && ! is_numeric( $max ) ) { return '—'; }
        return self::amount( $used, $bytes ) . ' / ' . self::amount( $max, $bytes );
    }

    private static function amount( $value, bool $bytes ): string {
        if ( ! is_numeric( $value ) || $value < 0 ) { return '—'; }
        $units = $bytes ? [ 'B', 'KB', 'MB', 'GB', 'TB', 'PB' ] : [ '', 'k', 'M', 'B' ];
        $base = $bytes ? 1024 : 1000;
        $index = $value > 0 ? min( count( $units ) - 1, (int) floor( log( $value, $base ) ) ) : 0;
        $index = max( 0, $index );
        $number = $value / pow( $base, $index );
        $decimals = $bytes ? ( $index ? 2 : 0 ) : ( $index ? 1 : 0 );
        $label = number_format( $number, $decimals, '.', '' );
        if ( $decimals ) { $label = rtrim( rtrim( $label, '0' ), '.' ); }
        return $label . $units[ $index ];
    }
}
