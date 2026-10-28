<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Data {
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'smooth_cwv_reports';
    }

    public static function maybe_install(): void {
        if ( '8' !== get_option( 'smooth_cwv_schema' ) ) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url text NOT NULL,
            target varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'queued',
            created_at datetime NOT NULL,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            summary longtext DEFAULT NULL,
            device_files longtext DEFAULT NULL,
            error text DEFAULT NULL,
            sync_started_at datetime DEFAULT NULL,
            sync_status varchar(20) NOT NULL DEFAULT 'local',
            sync_data longtext DEFAULT NULL,
            sync_error text DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY target (target),
            KEY created_at (created_at)
        ) $charset;" );
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time schema and legacy-data inspection of the custom report table; caching is not applicable.
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( 'device_files' ) ) ) ) { foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id,url FROM %i WHERE target = ''", $table ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time schema and legacy-data inspection of the custom report table; caching is not applicable.
                    self::update( (int) $row['id'], [ 'target' => Targets::from_url( $row['url'] ) ?: 'legacy:' . hash( 'sha1', $row['url'] ) ] );
                }
                $settings = Settings::all();
                unset( $settings['node_path'], $settings['chrome_path'], $settings['auto_sync'] );
                update_option( Settings::KEY, $settings, false );
                update_option( 'smooth_cwv_schema', '8', false ); }
        }
    }

    public static function create( string $url, string $target = '' ): int {
        global $wpdb;
        if ( false === $wpdb->insert( self::table(), [ 'url' => $url, 'target' => $target, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the custom report table directly; all report reads intentionally bypass caches for cross-request job state.
            throw new \RuntimeException( __( 'Could not save the report job to the database.', 'smooth-cwv-reports' ) );
        }
        return (int) $wpdb->insert_id;
    }

    public static function update( int $id, array $values ): void {
        global $wpdb;
        if ( false === $wpdb->update( self::table(), $values, [ 'id' => $id ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the custom report table directly; all report reads intentionally bypass caches for cross-request job state.
            throw new \RuntimeException( __( 'Could not save the report metadata to the database.', 'smooth-cwv-reports' ) );
        }
    }

    /** Atomically claim a queued job so cleanup cannot race the worker's first write. */
    public static function start( int $id ): bool {
        global $wpdb;
        $claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'running', started_at = %s WHERE id = %d AND status = 'queued'", self::table(), gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic claim shared with cleanup; stale reads could resurrect deleted jobs.
        if ( false === $claimed ) { throw new \RuntimeException( __( 'Could not start the report job. Try again.', 'smooth-cwv-reports' ) ); }
        return 1 === $claimed;
    }

    public static function get( int $id, bool $files = false ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
        if ( ! $row || ! $files ) { return $row; }
        $manifest = json_decode( $row['device_files'] ?? '', true ) ?: [];
        $remote = json_decode( $row['sync_data'] ?? '', true ) ?: [];
        if ( $manifest || isset( $remote['mobile'], $remote['desktop'] ) ) {
            $report = [ 'schemaVersion' => 1, 'url' => $row['url'], 'createdAt' => $row['created_at'], 'summary' => json_decode( $row['summary'] ?: '{}', true ), 'lighthouse' => [] ];
            foreach ( [ 'mobile', 'desktop' ] as $device ) {
                $json = self::artifact_body( $manifest[ $device ]['json'] ?? '', $remote[ $device ]['json'] ?? [] );
                $row['artifacts'][ $device ] = [ 'json' => $json ];
                $report['lighthouse'][ $device ] = json_decode( $json, true );
            }
            $row['report_json'] = wp_json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        }
        return $row;
    }

    private static function artifact_body( string $local, array $remote ): string {
        if ( $local ) {
            try { return Storage::read( $local ); }
            catch ( \RuntimeException $error ) { if ( empty( $remote['asset_id'] ) ) { throw $error; } }
        }
        return Smooth_Client::read_file( $remote, Settings::credentials() );
    }

    /** Drop local payloads only after both remote JSON files were verified by the sync. */
    public static function release_local( int $id ): void {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT device_files,sync_data FROM %i WHERE id = %d", self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
        $remote = json_decode( $row['sync_data'] ?? '', true ) ?: [];
        $credentials = Settings::credentials();
        foreach ( [ 'mobile', 'desktop' ] as $device ) { foreach ( [ 'json' ] as $format ) {
            $file = $remote[ $device ][ $format ] ?? [];
            if ( ! $credentials['connected'] || empty( $file['asset_id'] ) || empty( $file['sha256'] ) || ( $file['project_id'] ?? '' ) !== $credentials['project_id'] ) { throw new \RuntimeException( 'Remote files are not confirmed. Local files have been kept.' ); }
        } }
        // Keep the manifest until deletion succeeds, so interrupted cleanup is retryable.
        foreach ( json_decode( $row['device_files'] ?? '', true ) ?: [] as $files ) { foreach ( $files as $name ) { Storage::remove( $name, true ); } }
        self::update( $id, [ 'device_files' => null ] );
    }

    /** Commit both device JSON payloads together. */
    public static function save_artifacts( int $id, array $report, array $values = [] ): void {
        $previous = self::get( $id );
        if ( ! $previous ) { throw new \RuntimeException( 'Report not found.' ); }
        $manifest = []; $written = [];
        try {
            foreach ( [ 'mobile', 'desktop' ] as $device ) {
                $json = self::encode_device( $report['lighthouse'][ $device ] ?? [], $device );
                $written[] = $manifest[ $device ]['json'] = Storage::write( $json, 'json' );
            }
            self::update( $id, array_merge( $values, [ 'device_files' => wp_json_encode( $manifest ) ] ) );
        } catch ( \Throwable $error ) {
            foreach ( $written as $name ) { Storage::remove( $name ); }
            throw $error;
        }
        foreach ( json_decode( $previous['device_files'] ?? '', true ) ?: [] as $files ) { foreach ( $files as $name ) { Storage::remove( $name ); } }
    }

    private static function encode_device( array $lhr, string $device ): string {
        if ( ! in_array( $device, [ 'mobile', 'desktop' ], true ) || empty( $lhr['categories'] ) || ! is_array( $lhr['audits'] ?? null ) || ( $lhr['configSettings']['formFactor'] ?? '' ) !== $device ) {
            throw new \RuntimeException( __( 'The device report is incomplete.', 'smooth-cwv-reports' ) );
        }
        $json = wp_json_encode( $lhr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $json ) { throw new \RuntimeException( 'Could not encode Lighthouse JSON.' ); }
        return $json;
    }

    /** Checkpoint each device so a resumed job can reuse its saved result. */
    public static function save_device( int $id, string $device, array $lhr ): void {
        $row = self::get( $id );
        if ( ! $row ) { throw new \RuntimeException( 'Report not found.' ); }
        $manifest = json_decode( $row['device_files'] ?? '', true ) ?: [];
        $old = $manifest[ $device ]['json'] ?? '';
        $name = Storage::write( self::encode_device( $lhr, $device ), 'json' );
        $manifest[ $device ] = [ 'json' => $name ];
        $summary = json_decode( $row['summary'] ?? '', true ) ?: [];
        $summary[ $device ] = PageSpeed::summary( $lhr );
        try { self::update( $id, [ 'device_files' => wp_json_encode( $manifest ), 'summary' => wp_json_encode( $summary ) ] ); }
        catch ( \Throwable $error ) { Storage::remove( $name ); throw $error; }
        Storage::remove( $old );
    }

    public static function clear_devices( int $id ): void {
        $row = self::get( $id );
        self::update( $id, [ 'device_files' => null, 'summary' => null ] );
        foreach ( json_decode( $row['device_files'] ?? '', true ) ?: [] as $files ) { foreach ( $files as $name ) { Storage::remove( $name ); } }
    }

    public static function next_local_report(): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'completed' AND device_files IS NOT NULL AND (sync_status IN ('local','synced') OR (sync_status = 'failed' AND sync_started_at < %s)) ORDER BY COALESCE(sync_started_at, created_at) ASC LIMIT 1", self::table(), gmdate( 'Y-m-d H:i:s', time() - 600 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    /** Delete a snapshot of history without resetting IDs or touching cloud assets. */
    public static function clear_logs( ?string $target = null ): void {
        global $wpdb;
        $all = null === $target ? 1 : 0;
        $busy = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%d = 1 OR target = %s) AND (status = 'running' OR sync_status = 'syncing')", self::table(), $all, $target ?? '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
        if ( (int) $busy ) {
            if ( ! $all ) { throw new \RuntimeException( __( 'A test or upload for this page is still running. Wait for it to finish, then delete its report data again.', 'smooth-cwv-reports' ) ); }
            throw new \RuntimeException( __( 'A report is running or syncing. Wait for it to finish, then clear the logs again.', 'smooth-cwv-reports' ) );
        }
        $last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE (%d = 1 OR target = %s)', self::table(), $all, $target ?? '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
        while ( true ) {
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id <= %d AND (%d = 1 OR target = %s) ORDER BY id LIMIT 100', self::table(), $last, $all, $target ?? '' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
            if ( $wpdb->last_error ) { throw new \RuntimeException( __( 'Could not read the report logs. Try again.', 'smooth-cwv-reports' ) ); }
            if ( ! $rows ) { break; }
            foreach ( $rows as $row ) {
                // A concurrent manual sync can claim only completed rows, never deleting rows.
                $claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'deleting' WHERE id = %d AND status <> 'running' AND sync_status <> 'syncing'", self::table(), $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
                // Read the manifest after the claim: a sync may have released local payloads meanwhile.
                $row = self::get( (int) $row['id'] );
                if ( false === $claimed || ( $row && 'deleting' !== $row['status'] ) ) {
                    throw new \RuntimeException( __( 'Report data changed while it was being deleted. Try deleting the remaining data again.', 'smooth-cwv-reports' ) );
                }
                // Another cleanup can finish the same row; deletion is idempotent.
                if ( ! $row ) { continue; }
                // Keep references until payload deletion succeeds, making failures retryable.
                foreach ( json_decode( $row['device_files'] ?? '', true ) ?: [] as $files ) { foreach ( $files as $name ) { Storage::remove( $name, true ); } }
                if ( false === $wpdb->delete( self::table(), [ 'id' => $row['id'] ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
                    throw new \RuntimeException( __( 'Could not clear all report logs. Try again.', 'smooth-cwv-reports' ) );
                }
            }
        }
    }

    public static function delete( int $id ): void {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT device_files FROM %i WHERE id = %d", self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
        if ( $row && $wpdb->delete( self::table(), [ 'id' => $id ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read/write the current custom-table state before removing payloads; stale cached references would risk data loss.
            foreach ( json_decode( $row['device_files'] ?? '', true ) ?: [] as $files ) { foreach ( $files as $name ) { Storage::remove( $name ); } }
        }
    }

    public static function recent( int $page = 1 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare( "SELECT id,url,status,created_at,summary,error,sync_status,sync_error FROM %i ORDER BY id DESC LIMIT 20 OFFSET %d", self::table(), ( max( 1, $page ) - 1 ) * 20 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function count(): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    /** One row per content identity; permalink changes retain the same history. */
    public static function grouped( int $page = 1 ): array {
        global $wpdb;
        $table = self::table();
        $groups = $wpdb->get_results( $wpdb->prepare( "SELECT target, MAX(id) latest, MAX(CASE WHEN status = 'completed' THEN id END) completed, COUNT(*) total FROM %i GROUP BY target ORDER BY latest DESC LIMIT 20 OFFSET %d", $table, ( max( 1, $page ) - 1 ) * 20 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
        foreach ( $groups as &$group ) {
            $group['latest'] = self::get( (int) $group['latest'] );
            $group['completed'] = $group['completed'] ? self::get( (int) $group['completed'] ) : null;
        }
        return $groups;
    }

    public static function group_count(): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT target) FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function history( string $target, int $page = 1 ): array {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare( "SELECT id,url,target,status,created_at,summary,error,sync_status,sync_error FROM %i WHERE target = %s ORDER BY id DESC LIMIT 20 OFFSET %d", self::table(), $target, ( max( 1, $page ) - 1 ) * 20 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function history_count( string $target ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE target = %s", self::table(), $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function latest_completed( string $target ): ?array {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM %i WHERE target = %s AND status = 'completed'", self::table(), $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
        return $id ? self::get( (int) $id ) : null;
    }

    public static function queued_for( string $target ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE target = %s AND status = 'queued' ORDER BY id DESC LIMIT 1", self::table(), $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function pending(): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('queued','running')", self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function next(): ?array {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT id,url,target FROM %i WHERE status = 'queued' ORDER BY id ASC LIMIT 1", self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom report-table read; return live worker/upload status to cron, AJAX polling and history instead of stale cached state.
    }

    public static function recover(): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', error = %s WHERE status = 'running' AND started_at < %s", self::table(), __( 'The worker stopped before completing this report. Check the server time limit and retry.', 'smooth-cwv-reports' ), gmdate( 'Y-m-d H:i:s', time() - 720 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the custom report table directly; all report reads intentionally bypass caches for cross-request job state.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET sync_status = 'failed', sync_error = %s WHERE sync_status = 'syncing' AND sync_started_at < %s", self::table(), __( 'Upload was interrupted. Retry the sync.', 'smooth-cwv-reports' ), gmdate( 'Y-m-d H:i:s', time() - 720 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the custom report table directly; all report reads intentionally bypass caches for cross-request job state.
    }
}
