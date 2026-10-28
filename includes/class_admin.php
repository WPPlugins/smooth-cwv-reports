<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exceptions are data; messages are escaped with esc_html when rendered by Admin.

class Admin {
    private const SLUG = 'smooth-cwv-reports';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_post_smooth_cwv_action', [ $this, 'handle' ] );
        add_action( 'admin_post_smooth_cwv_callback', [ $this, 'callback' ] );
        add_action( 'wp_ajax_smooth_cwv_guest', [ $this, 'guest' ] );
        add_action( 'admin_post_smooth_cwv_download', [ $this, 'download' ] );
        add_action( 'wp_ajax_smooth_cwv_search', [ $this, 'search' ] );
        add_action( 'wp_ajax_smooth_cwv_status', [ $this, 'status' ] );
        add_action( 'wp_ajax_smooth_cwv_public_dns', [ $this, 'public_dns' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( SMOOTH_CWV_FILE ), [ $this, 'links' ] );
    }

    public function links( array $links ): array {
        array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'smooth-cwv-reports' ) . '</a>' );
        return $links;
    }

    public static function url( string $tab = 'reports' ): string {
        return admin_url( 'admin.php?page=' . self::SLUG . ( 'settings' === $tab ? '--settings' : '' ) );
    }

    public function menu(): void {
        $hook = add_menu_page( 'Smooth CWV Reports', 'Smooth CWV', 'manage_options', self::SLUG, [ $this, 'reports' ], 'dashicons-chart-line', 81 );
        add_action( 'load-' . $hook, [ $this, 'handle_bulk' ] );
        add_submenu_page( self::SLUG, __( 'Reports', 'smooth-cwv-reports' ), __( 'Reports', 'smooth-cwv-reports' ), 'manage_options', self::SLUG, [ $this, 'reports' ] );
        add_submenu_page( self::SLUG, __( 'Settings', 'smooth-cwv-reports' ), __( 'Settings', 'smooth-cwv-reports' ), 'manage_options', self::SLUG . '--settings', [ $this, 'settings' ] );
    }

    public function assets( string $hook ): void {
        if ( false === strpos( $hook, self::SLUG ) ) { return; }
        wp_enqueue_style( 'smooth-cwv', plugins_url( 'assets/css/admin.css', SMOOTH_CWV_FILE ), [], SMOOTH_CWV_VERSION . '.' . filemtime( dirname( SMOOTH_CWV_FILE ) . '/assets/css/admin.css' ) );
        wp_enqueue_script( 'smooth-cwv', plugins_url( 'assets/js/admin.js', SMOOTH_CWV_FILE ), [], SMOOTH_CWV_VERSION . '.' . filemtime( dirname( SMOOTH_CWV_FILE ) . '/assets/js/admin.js' ), true );
        wp_localize_script( 'smooth-cwv', 'smoothCWV', [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'smooth_cwv_status' ), 'searchNonce' => wp_create_nonce( 'smooth_cwv_search' ), 'authNonce' => wp_create_nonce( 'smooth_cwv_auth' ), 'authWaiting' => __( 'Connecting to Smooth Bundle…', 'smooth-cwv-reports' ), 'authError' => __( 'Connection failed. Please try again.', 'smooth-cwv-reports' ), 'selectPage' => __( 'Choose a page from the suggestions.', 'smooth-cwv-reports' ), 'searching' => __( 'Searching…', 'smooth-cwv-reports' ), 'noResults' => __( 'No published pages found.', 'smooth-cwv-reports' ), 'searchError' => __( 'Search failed. Type again to retry or refresh the page.', 'smooth-cwv-reports' ), 'pollError' => __( 'Live status updates stopped. Refresh this page to check the report; if your session expired, sign in again. The background audit may still be running.', 'smooth-cwv-reports' ) ] );
    }

    private static function authorize(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'You do not have permission to manage CWV reports.', 'smooth-cwv-reports' ), '', [ 'response' => 403 ] ); }
    }

    private static function post( string $key, string $ajax_action = '' ): string {
        if ( $ajax_action ) { check_ajax_referer( $ajax_action, 'nonce' ); }
        else { check_admin_referer( 'smooth_cwv_action' ); }
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }

    private function flash( string $message, bool $error = false ): void {
        set_transient( 'smooth_cwv_notice_' . get_current_user_id(), [ 'message' => $message, 'error' => $error ], 120 );
    }

    public function handle(): void {
        self::authorize();
        check_admin_referer( 'smooth_cwv_action' );
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) { wp_die( 'POST required', '', [ 'response' => 405 ] ); }
        $operation = self::post( 'operation' );
        $tab = in_array( $operation, [ 'save', 'disconnect', 'connect', 'refresh', 'clear_logs', 'remove_pagespeed_key' ], true ) ? 'settings' : 'reports';
        try {
            switch ( $operation ) {
                case 'connect':
                    $url = Connection::start();
                    add_filter( 'allowed_redirect_hosts', static function ( $hosts ) { $hosts[] = 'smoothbundle.com'; return $hosts; } );
                    wp_safe_redirect( $url );
                    exit;
                case 'refresh':
                    Account::clear();
                    $c = Settings::credentials();
                    Smooth_Client::activate( $c['api_key'], $c['project_id'], Settings::all()['connection_mode'] );
                    $this->flash( __( 'Connection refreshed.', 'smooth-cwv-reports' ) );
                    break;
                case 'run':
                    $id = Runner::queue( self::post( 'target' ) );
                    $this->flash( sprintf(
                        /* translators: %d: Report ID. */
                        __( 'Report #%d queued. The background worker will run mobile and desktop audits.', 'smooth-cwv-reports' ), $id ) );
                    break;
                case 'retry':
                    $row = Data::get( absint( self::post( 'report_id' ) ) );
                    if ( ! $row || 'failed' !== $row['status'] ) { throw new \RuntimeException( __( 'Only failed reports can be retried.', 'smooth-cwv-reports' ) ); }
                    Runner::queue( $row['target'] ?: Targets::from_url( $row['url'] ) );
                    $this->flash( __( 'A new report has been queued. The previous attempt stays in the history.', 'smooth-cwv-reports' ) );
                    break;
                case 'sync':
                    $id = absint( self::post( 'report_id' ) );
                    Runner::sync( $id );
                    $row = Data::get( $id );
                    if ( 'synced' !== $row['sync_status'] ) { throw new \RuntimeException( $row['sync_error'] ); }
                    $this->flash( __( 'JSON saved in Smooth Bundle. PDFs are being prepared.', 'smooth-cwv-reports' ) );
                    break;
                case 'clear_logs':
                    $this->clear_logs();
                    $this->flash( __( 'Report logs and local files cleared. Your settings and Smooth Bundle files have been kept.', 'smooth-cwv-reports' ) );
                    break;
                case 'remove_pagespeed_key':
                    delete_option( PageSpeed::KEY );
                    $this->flash( __( 'API key removed.', 'smooth-cwv-reports' ) );
                    break;
                case 'save':
                    $this->save();
                    $this->flash( __( 'Settings saved.', 'smooth-cwv-reports' ) );
                    break;
                case 'disconnect':
                    Account::clear();
                    $settings = Settings::all();
                    $settings['api_key'] = '';
                    $settings['project_id'] = '';
                    $settings['connected'] = false;
                    $settings['connection'] = 'manual';
                    unset( $settings['auto_sync'] );
                    update_option( Settings::KEY, $settings, false );
                    $this->flash( __( 'Disconnected. Cloud reports remain in Smooth Bundle. Reconnect the same account and project to view their details.', 'smooth-cwv-reports' ) );
                    break;
                default:
                    throw new \RuntimeException( __( 'Unknown action.', 'smooth-cwv-reports' ) );
            }
        } catch ( \Throwable $error ) { $this->flash( $error->getMessage(), true ); }
        wp_safe_redirect( self::url( $tab ) );
        exit;
    }

    public function handle_bulk(): void {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return; }
        try {
            $result = $this->bulk_pages();
            if ( $result['message'] ) { $this->flash( $result['message'], $result['error'] ); }
        } catch ( \Throwable $error ) { $this->flash( $error->getMessage(), true ); }
        // Stay on the selected page, or the last remaining page after deletion.
        $page = isset( $_POST['paged'] ) && is_string( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only redirect; mutations are authorized in bulk_pages().
        $page = min( $page, max( 1, (int) ceil( Data::group_count() / 20 ) ) );
        wp_safe_redirect( add_query_arg( 'paged', $page, self::url() ) );
        exit;
    }

    private function bulk_pages(): array {
        self::authorize();
        check_admin_referer( 'bulk-smooth-cwv-pages' );
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { throw new \RuntimeException( __( 'POST required.', 'smooth-cwv-reports' ) ); }
        $read = static fn( $key ) => isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
        $source = $read( 'bulk_source' );
        $operation = 'bottom' === $source ? $read( 'action2' ) : $read( 'action' );
        if ( '' === $source && in_array( $operation, [ '', '-1' ], true ) ) { $operation = $read( 'action2' ); }
        if ( in_array( $operation, [ '', '-1' ], true ) ) { return [ 'message' => '', 'error' => false ]; }
        if ( ! in_array( $operation, [ 'run_tests', 'delete' ], true ) ) { throw new \RuntimeException( __( 'Unknown action.', 'smooth-cwv-reports' ) ); }
        $ids = $_POST['page_ids'] ?? [];
        if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 20 ) { throw new \RuntimeException( __( 'Select between 1 and 20 pages.', 'smooth-cwv-reports' ) ); }
        foreach ( $ids as $id ) {
            if ( ! is_string( $id ) || ! ctype_digit( $id ) || ! (int) $id ) { throw new \RuntimeException( __( 'Invalid page selection. Refresh the list and try again.', 'smooth-cwv-reports' ) ); }
        }
        if ( 'delete' === $operation && '1' !== $read( 'confirm_delete_pages' ) ) { throw new \RuntimeException( __( 'Confirm deleting the selected pages’ report data before continuing.', 'smooth-cwv-reports' ) ); }
        $done = 0; $errors = []; $targets = [];
        foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
            $row = Data::get( $id );
            if ( ! $row ) { $errors[] = __( 'Some selected report data no longer exists. Refresh the list and try again.', 'smooth-cwv-reports' ); continue; }
            if ( isset( $targets[ $row['target'] ] ) ) { continue; }
            $targets[ $row['target'] ] = true;
            try {
                if ( 'delete' === $operation ) { Runner::delete_page( $id ); }
                else { Runner::queue( $row['target'] ); }
                ++$done;
            } catch ( \Throwable $error ) {
                $errors[] = Report_View::label( $row['target'], $row['url'] ) . ': ' . $error->getMessage();
            }
        }
        if ( ! $done && $errors ) { return [ 'message' => implode( ' ', array_unique( $errors ) ), 'error' => true ]; }
        if ( 'delete' === $operation ) {
            /* translators: %d: Number of pages whose report data was deleted. */
            $message = sprintf( _n( 'Report data deleted for %d page.', 'Report data deleted for %d pages.', $done, 'smooth-cwv-reports' ), $done );
        } else {
            /* translators: %d: Number of pages with queued tests. */
            $message = sprintf( _n( 'Tests queued for %d page.', 'Tests queued for %d pages.', $done, 'smooth-cwv-reports' ), $done );
        }
        return [ 'message' => $message . ( $errors ? ' ' . implode( ' ', array_unique( $errors ) ) : '' ), 'error' => (bool) $errors ];
    }

    private function clear_logs(): void {
        if ( '1' !== self::post( 'confirm_clear_logs' ) ) {
            throw new \RuntimeException( __( 'Confirm clearing the logs before continuing.', 'smooth-cwv-reports' ) );
        }
        Runner::clear_logs();
    }

    private function save(): void {
        check_admin_referer( 'smooth_cwv_action' );
        $old = Settings::all();
        $s = $old;
        $s['website_url'] = Settings::validate_website_url( self::post( 'website_url' ) );
        $page = Targets::resolve( self::post( 'target' ), $s['website_url'] );
        $s['target'] = $page['id'];
        $s['url'] = $page['url'];
        $s['frequency'] = in_array( self::post( 'frequency' ), [ 'manual', 'daily', 'weekly' ], true ) ? self::post( 'frequency' ) : 'manual';
        // Existing keys can only be changed through the separate remove action.
        $key = PageSpeed::key() ? '' : self::post( 'pagespeed_api_key' );
        if ( $key && ! preg_match( '/^[a-zA-Z0-9_-]{20,200}$/D', $key ) ) {
            throw new \RuntimeException( __( 'Enter a valid Google PageSpeed Insights API key.', 'smooth-cwv-reports' ) );
        }
        if ( $key ) { update_option( PageSpeed::KEY, $key, false ); }
        unset( $s['auto_sync'], $s['node_path'], $s['chrome_path'] );
        $s['run_on_update'] = '1' === self::post( 'run_on_update' );
        $excluded = isset( $_POST['excluded_types'] ) && is_array( $_POST['excluded_types'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['excluded_types'] ) ) : [];
        $s['excluded_types'] = array_values( array_intersect( array_keys( Targets::types() ), $excluded ) );
        update_option( Settings::KEY, $s, false );
        delete_option( 'smooth_cwv_schedule_error' );
        Runner::ensure_schedule();
    }

    public function download(): void {
        self::authorize();
        $id = isset( $_GET['report_id'] ) ? absint( $_GET['report_id'] ) : 0;
        check_admin_referer( 'smooth_cwv_download_' . $id );
        $format = isset( $_GET['format'] ) && is_string( $_GET['format'] ) ? sanitize_key( $_GET['format'] ) : '';
        // Old bookmarks default to mobile; every new link selects a device explicitly.
        $device = isset( $_GET['device'] ) ? ( is_string( $_GET['device'] ) ? sanitize_key( $_GET['device'] ) : '' ) : 'mobile';
        $row = Data::get( $id );
        if ( ! in_array( $format, [ 'json', 'pdf' ], true ) || ! in_array( $device, [ 'mobile', 'desktop' ], true ) || ! $row || 'completed' !== $row['status'] ) { wp_die( 'Report not found.', '', [ 'response' => 404 ] ); }
        $cloud = 'pdf' === $format;
        nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
        try {
            if ( $cloud ) {
                $url = Runner::cloud_pdf_url( $id, $device );
                // Generated by Smooth_Client for the fixed HTTPS CDN origin only.
                wp_redirect( $url, 302, 'Smooth CWV Reports' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Strictly validated fixed CDN URL, never request input.
                exit;
            } else {
                $row = Runner::report( $id );
                $body = $row['artifacts'][ $device ][ $format ];
            }
        } catch ( \Throwable $error ) {
            $message = '<p>' . esc_html( $error->getMessage() ) . '</p>';
            wp_die( $message, esc_html__( 'Report file', 'smooth-cwv-reports' ), [ 'response' => 503, 'back_link' => true ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- All dynamic fragments escaped above.
        }
        if ( ! is_string( $body ) || '' === $body ) { wp_die( 'Report file not found.', '', [ 'response' => 404 ] ); }
        nocache_headers();
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="smooth-cwv-' . $id . '-' . $device . '.json"' );
        header( 'Content-Length: ' . strlen( $body ) );
        // Generated file bytes, not HTML. Only administrators with a valid nonce can download.
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    public function status(): void {
        self::authorize();
        check_ajax_referer( 'smooth_cwv_status', 'nonce' );
        $ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_slice( array_map( 'absint', $_POST['ids'] ), 0, 20 ) : [];
        $statuses = [];
        foreach ( $ids as $id ) { $row = Data::get( $id ); if ( $row ) { $statuses[ $id ] = $row['status']; } }
        wp_send_json_success( $statuses );
    }

    public function public_dns(): void {
        self::authorize();
        check_ajax_referer( 'smooth_cwv_public_dns', 'nonce' );
        wp_send_json_success( [ 'public_dns' => Public_DNS::check(), 'playground' => Public_DNS::is_browser_playground() ] );
    }

    private function header( string $tab ): void {
        self::authorize();
        echo '<div class="wrap smooth-cwv-admin"><h1>' . esc_html( 'settings' === $tab ? __( 'Settings', 'smooth-cwv-reports' ) : 'Smooth CWV Reports' ) . '</h1>';
        $notice = get_transient( 'smooth_cwv_notice_' . get_current_user_id() );
        if ( is_array( $notice ) ) {
            delete_transient( 'smooth_cwv_notice_' . get_current_user_id() );
            echo '<div class="notice ' . ( $notice['error'] ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
        }
    }

    public static function form_start( string $operation ): void {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="smooth-cwv-form">';
        wp_nonce_field( 'smooth_cwv_action' );
        echo '<input type="hidden" name="action" value="smooth_cwv_action"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">';
    }

    public static function action( string $operation, string $label, int $id = 0 ): void {
        self::form_start( $operation );
        if ( $id ) { echo '<input type="hidden" name="report_id" value="' . esc_attr( $id ) . '">'; }
        echo '<button class="button" type="submit">' . esc_html( $label ) . '</button></form>';
    }

    public static function download_url( int $id, string $format, string $device ): string {
        return wp_nonce_url( add_query_arg( [ 'action' => 'smooth_cwv_download', 'report_id' => $id, 'format' => $format, 'device' => $device ], admin_url( 'admin-post.php' ) ), 'smooth_cwv_download_' . $id );
    }

    public static function state( string $state ): string {
        $labels = [ 'queued' => __( 'Queued', 'smooth-cwv-reports' ), 'running' => __( 'Running', 'smooth-cwv-reports' ), 'completed' => __( 'Completed', 'smooth-cwv-reports' ), 'failed' => __( 'Failed', 'smooth-cwv-reports' ), 'local' => __( 'Local only', 'smooth-cwv-reports' ), 'synced' => __( 'JSON synced', 'smooth-cwv-reports' ), 'syncing' => __( 'Syncing', 'smooth-cwv-reports' ) ];
        return $labels[ $state ] ?? $state;
    }

    public function reports(): void {
        $this->header( 'reports' );
        if ( isset( $_GET['report'] ) && is_string( $_GET['report'] ) ) { Report_View::detail( absint( $_GET['report'] ) ); } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorized read-only report selection; no state changes.
        elseif ( isset( $_GET['history'] ) && is_string( $_GET['history'] ) ) { Report_View::history( sanitize_text_field( wp_unslash( $_GET['history'] ) ) ); } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorized read-only history filter; no state changes.
        else { require __DIR__ . '/views/reports.php'; }
        echo '</div>';
    }

    public function settings(): void {
        $this->header( 'settings' );
        $smooth_cwv_settings = Settings::all();
        require __DIR__ . '/views/settings.php';
        echo '</div>';
    }

    public function callback(): void {
        self::authorize();
        nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
        $input = static function ( $key ) { return isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- One-use state validated by Connection::finish.
        try {
            Connection::finish( $input( 'state' ), $input( 'api_key' ), $input( 'project_id' ) );
            $this->flash( __( 'Connected to Smooth Bundle. Reports will be stored there automatically, with PDFs prepared after upload.', 'smooth-cwv-reports' ) );
        } catch ( \Throwable $error ) { $this->flash( $error->getMessage(), true ); }
        wp_safe_redirect( self::url( 'settings' ) );
        exit;
    }

    public function guest(): void {
        self::authorize();
        check_ajax_referer( 'smooth_cwv_auth', 'nonce' );
        try {
            if ( 'start' === self::post( 'step', 'smooth_cwv_auth' ) ) {
                if ( '1' !== self::post( 'privacy', 'smooth_cwv_auth' ) ) { throw new \RuntimeException( __( 'Accept the Terms of Service and acknowledge the Privacy Policy to continue as guest.', 'smooth-cwv-reports' ) ); }
                Connection::guest_start();
                wp_send_json_success( [ 'connected' => false ] );
            }
            wp_send_json_success( [ 'connected' => Connection::guest_poll() ] );
        } catch ( \Throwable $error ) { wp_send_json_error( [ 'message' => $error->getMessage() ], 400 ); }
    }

    public function search(): void {
        self::authorize();
        check_ajax_referer( 'smooth_cwv_search', 'nonce' );
        $term = self::post( 'term', 'smooth_cwv_search' );
        if ( strlen( $term ) > 4096 ) { wp_send_json_error( [], 400 ); }
        wp_send_json_success( Targets::search( $term ) );
    }

    private function picker( string $target ): void {
        try { $page = Targets::resolve( $target ); }
        catch ( \RuntimeException $error ) { $page = [ 'id' => '', 'label' => '', 'url' => '' ]; }
        ?>
        <div class="smooth-cwv-picker">
            <div class="smooth-cwv-input">
            <input id="cwv-url" type="text" value="<?php echo esc_attr( $page['label'] ); ?>" required autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="cwv-suggestions" aria-describedby="cwv-url-help cwv-selection">
            <input type="hidden" name="target" value="<?php echo esc_attr( $page['id'] ); ?>">
            <ul id="cwv-suggestions" class="smooth-cwv-suggestions" role="listbox" aria-label="<?php esc_attr_e( 'Pages on this site', 'smooth-cwv-reports' ); ?>" hidden></ul>
            </div>
            <p id="cwv-selection" class="description" role="status" aria-live="polite"><?php echo esc_html( $page['url'] ?: __( 'Choose a page from the suggestions.', 'smooth-cwv-reports' ) ); ?></p>
        </div>
        <?php
    }

    private function field( string $name, string $label, string $value, string $description, string $type = 'text' ): void {
        echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '" autocomplete="' . ( 'password' === $type ? 'new-password' : 'off' ) . '" aria-describedby="' . esc_attr( $name ) . '-help"><p class="description" id="' . esc_attr( $name ) . '-help">' . esc_html( $description ) . '</p></td></tr>';
    }
}
