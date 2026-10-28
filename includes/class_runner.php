<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Runner {
    public const WORK = 'smooth_cwv_worker';
    public const SCHEDULE = 'smooth_cwv_scheduled_report';
    private const LOCK = 'smooth_cwv_worker_lock';

    public function __construct() {
        add_filter( 'cron_schedules', [ self::class, 'intervals' ] );
        add_action( 'init', [ self::class, 'ensure_schedule' ] );
        add_action( self::WORK, [ self::class, 'work' ] );
        add_action( self::SCHEDULE, [ self::class, 'scheduled' ] );
        add_action( 'wp_after_insert_post', [ self::class, 'on_update' ], 20, 4 );
    }

    public static function intervals( array $schedules ): array {
        $schedules['smooth_cwv_minute'] = [ 'interval' => 60, 'display' => 'Smooth CWV (60s)' ];
        return $schedules;
    }

    public static function ensure_schedule(): void {
        if ( ! wp_next_scheduled( self::WORK ) ) { wp_schedule_event( time() + 60, 'smooth_cwv_minute', self::WORK ); }
        $frequency = Settings::all()['frequency'];
        $event = wp_get_scheduled_event( self::SCHEDULE );
        if ( $event && $event->schedule !== $frequency ) { wp_clear_scheduled_hook( self::SCHEDULE ); $event = false; }
        if ( in_array( $frequency, [ 'daily', 'weekly' ], true ) && ! $event ) { wp_schedule_event( time() + 60, $frequency, self::SCHEDULE ); }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook( self::WORK );
        wp_clear_scheduled_hook( self::SCHEDULE );
    }

    public static function clear_logs(): void {
        self::clean_reports();
    }

    public static function delete_page( int $report_id ): void {
        self::clean_reports( $report_id );
    }

    private static function clean_reports( ?int $report_id = null ): void {
        // Share the worker lock so no audit can write files while they are removed.
        $token = time();
        if ( ! add_option( self::LOCK, $token, '', false ) ) {
            throw new \RuntimeException( __( 'A test or cleanup is running. Wait for it to finish, then clear the logs again.', 'smooth-cwv-reports' ) );
        }
        try {
            if ( null === $report_id ) {
                Data::clear_logs();
                delete_option( 'smooth_cwv_schedule_error' );
            } else {
                $row = Data::get( $report_id );
                if ( ! $row ) { throw new \RuntimeException( __( 'Report data no longer exists. Refresh the list and try again.', 'smooth-cwv-reports' ) ); }
                Data::clear_logs( $row['target'] );
            }
        } finally {
            global $wpdb;
            $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, (string) $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete lock; options cache is invalidated immediately below.
            wp_cache_delete( self::LOCK, 'options' );
        }
    }

    public static function queue( string $target ): int {
        PageSpeed::require_key();
        $page = Targets::resolve( $target );
        $existing = Data::queued_for( $page['id'] );
        if ( $existing ) { return $existing; }
        if ( Data::pending() >= 20 ) { throw new \RuntimeException( __( 'The queue is full. Wait for current reports to finish.', 'smooth-cwv-reports' ) ); }
        $page = Targets::resolve( $target );
        $id = Data::create( $page['url'], $page['id'] );
        self::ensure_schedule();
        return $id;
    }

    public static function on_update( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $before ): void {
        $settings = Settings::all();
        if ( ! $settings['run_on_update'] || ! $update || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
            || in_array( $post->post_type, (array) $settings['excluded_types'], true ) ) { return; }
        try { $page = Targets::resolve( 'post:' . $post_id ); }
        catch ( \RuntimeException $error ) { return; }
        try { self::queue( $page['id'] ); }
        catch ( \Throwable $error ) { update_option( 'smooth_cwv_schedule_error', $error->getMessage(), false ); }
    }

    public static function scheduled(): void {
        try {
            if ( Data::pending() === 0 ) { self::queue( Settings::all()['target'] ); }
        } catch ( \Throwable $error ) {
            update_option( 'smooth_cwv_schedule_error', $error->getMessage(), false );
        }
    }

    public static function work(): void {
        global $wpdb;
        $lock = (int) get_option( self::LOCK, 0 );
        if ( $lock && $lock < time() - 720 ) {
            // Compare-and-delete prevents a stale worker from deleting a newer lock.
            $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name = %s AND option_value = %s", $wpdb->options, self::LOCK, (string) $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete lock; options cache is invalidated immediately below.
            wp_cache_delete( self::LOCK, 'options' );
        }
        $token = time();
        if ( ! add_option( self::LOCK, $token, '', false ) ) { return; }
        try {
            Data::recover();
            $job = Data::next();
            if ( ! $job ) {
                // Move one existing local report per idle tick after connection/upgrade.
                if ( Settings::credentials()['connected'] ) {
                    $local = Data::next_local_report();
                    if ( $local ) { self::sync( $local ); }
                }
                return;
            }
            $id = (int) $job['id'];
            Data::update( $id, [ 'status' => 'running', 'started_at' => gmdate( 'Y-m-d H:i:s' ) ] );
            try {
                $page = Targets::resolve( $job['target'] ?: Targets::from_url( $job['url'] ) );
                $row = Data::get( $id );
                // A changed permalink invalidates an unfinished device result.
                if ( $row['url'] !== $page['url'] ) { Data::clear_devices( $id ); }
                Data::update( $id, [ 'url' => $page['url'], 'target' => $page['id'] ] );
                $manifest = json_decode( Data::get( $id )['device_files'] ?? '', true ) ?: [];
                foreach ( [ 'mobile', 'desktop' ] as $device ) {
                    // Continue partially completed jobs without requesting a saved device again.
                    if ( ! empty( $manifest[ $device ]['json'] ) ) { continue; }
                    $current = Targets::resolve( $page['id'] );
                    if ( $current['url'] !== $page['url'] ) {
                        throw new \RuntimeException( __( 'The page URL changed during the test. Run a new test for its current URL.', 'smooth-cwv-reports' ) );
                    }
                    Data::save_device( $id, $device, PageSpeed::run( $current['url'], $device ) );
                }
                Data::update( $id, [ 'status' => 'completed', 'completed_at' => gmdate( 'Y-m-d H:i:s' ), 'error' => '' ] );
            } catch ( \Throwable $error ) {
                Data::update( $id, [ 'status' => 'failed', 'error' => $error->getMessage() ] );
                return;
            }
            // Upload failures never turn a completed local audit into a failed one.
            if ( Settings::credentials()['connected'] ) { self::sync( $id ); }
        } finally {
            $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name = %s AND option_value = %s", $wpdb->options, self::LOCK, (string) $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete lock; options cache is invalidated immediately below.
            wp_cache_delete( self::LOCK, 'options' );
        }
    }

    /** Load a completed report from its device payloads. */
    public static function report( int $id ): array {
        $row = Data::get( $id, true );
        if ( ! $row || 'completed' !== $row['status'] || empty( $row['artifacts'] ) ) { throw new \RuntimeException( __( 'The completed report is unavailable.', 'smooth-cwv-reports' ) ); }
        return $row;
    }

    public static function sync( int $id ): void {
        global $wpdb;
        $credentials = Settings::credentials();
        if ( ! $credentials['connected'] ) { throw new \RuntimeException( __( 'Connect to Smooth Bundle in Settings first.', 'smooth-cwv-reports' ) ); }
        $claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET sync_status = 'syncing', sync_started_at = %s WHERE id = %d AND status = 'completed' AND sync_status <> 'syncing'", Data::table(), gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic claim on the custom report table; cached state could allow duplicate uploads.
        if ( 1 !== $claimed ) { throw new \RuntimeException( __( 'This report is unavailable or is already syncing.', 'smooth-cwv-reports' ) ); }
        try {
            Smooth_Client::private_project( $credentials['api_key'], $credentials['project_id'] );
            $row = self::report( $id );
            $uploaded = json_decode( $row['sync_data'] ?: '{}', true ) ?: [];
            $folder = 'cwv-reports/' . substr( hash( 'sha256', home_url( '/' ) ), 0, 12 ) . '/' . $id;
            foreach ( [ 'mobile', 'desktop' ] as $device ) {
                $body = $row['artifacts'][ $device ]['json'];
                if ( ! is_string( $body ) || '' === $body ) { throw new \RuntimeException( 'Report JSON is missing.' ); }
                $checkpoint = $uploaded[ $device ]['json'] ?? [];
                if ( ! empty( $checkpoint['asset_id'] ) && ! empty( $checkpoint['cwv'] ) && ( $checkpoint['project_id'] ?? '' ) === $credentials['project_id'] && ( $checkpoint['sha256'] ?? '' ) === hash( 'sha256', $body ) ) { continue; }
                $uploaded[ $device ] = [ 'json' => Smooth_Client::upload( 'report-' . $id . '-' . $device . '.json', $body, 'application/json', $credentials, $folder ) ];
                Data::update( $id, [ 'sync_data' => wp_json_encode( $uploaded ) ] );
            }
            // PDFs are generated asynchronously by Smooth Bundle. Only JSON is verified here.
            foreach ( [ 'mobile', 'desktop' ] as $device ) { Smooth_Client::read_file( $uploaded[ $device ]['json'], $credentials ); }
            Data::release_local( $id );
            Data::update( $id, [ 'sync_status' => 'synced', 'sync_error' => '' ] );
        } catch ( \Throwable $error ) {
            Data::update( $id, [ 'sync_status' => 'failed', 'sync_error' => $error->getMessage() ] );
        }
    }

    public static function cloud_pdf_url( int $id, string $device ): string {
        if ( ! in_array( $device, [ 'mobile', 'desktop' ], true ) ) { throw new \RuntimeException( 'Invalid report device.' ); }
        $credentials = Settings::credentials();
        $row = Data::get( $id );
        $files = json_decode( $row['sync_data'] ?? '{}', true ) ?: [];
        if ( 'synced' !== ( $row['sync_status'] ?? '' ) || ( $files[ $device ]['json']['project_id'] ?? '' ) !== $credentials['project_id'] || empty( $files[ $device ]['json']['cwv'] ) ) {
            self::sync( $id );
            $row = Data::get( $id );
            if ( 'synced' !== ( $row['sync_status'] ?? '' ) ) { throw new \RuntimeException( $row['sync_error'] ?: __( 'The report is still syncing. Try again in a moment.', 'smooth-cwv-reports' ) ); }
            $files = json_decode( $row['sync_data'], true );
        }
        $file = $files[ $device ]['json'];
        $file['filename'] = preg_replace( '/\.json$/', '.pdf', $file['filename'] );
        return Smooth_Client::pdf_url( $file, $credentials );
    }
}
