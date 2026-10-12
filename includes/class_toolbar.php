<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;

class Toolbar {
    public function __construct() {
        add_action( 'admin_bar_menu', [ $this, 'menu' ], 90 );
        add_action( 'wp_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'wp_ajax_smooth_cwv_run', [ $this, 'run' ] );
    }

    public static function target(): string {
        if ( is_admin() || ! current_user_can( 'manage_options' ) ) { return ''; }
        $target = is_front_page() ? 'home' : ( is_singular() || ( is_home() && get_queried_object_id() ) ? 'post:' . get_queried_object_id() : '' );
        try { return Targets::resolve( $target )['id']; }
        catch ( \RuntimeException $error ) { return ''; }
    }

    public function menu( \WP_Admin_Bar $bar ): void {
        $target = self::target();
        if ( ! $target ) { return; }
        $history = Report_View::history_link( $target );
        $bar->add_node( [ 'id' => 'smooth-cwv', 'title' => 'Smooth CWV', 'href' => $history ] );
        $latest = Data::latest_completed( $target );
        if ( $latest ) {
            $scores = json_decode( $latest['summary'], true ) ?: [];
            $bar->add_node( [ 'id' => 'smooth-cwv-latest', 'parent' => 'smooth-cwv', 'title' => esc_html( sprintf(
                /* translators: 1: Mobile performance score, 2: Desktop performance score. A dash represents an unavailable score. */
                __( 'Latest report: %1$s / %2$s', 'smooth-cwv-reports' ), $scores['mobile']['performance'] ?? '—', $scores['desktop']['performance'] ?? '—' ) ), 'href' => Report_View::link( (int) $latest['id'] ) ] );
        } else {
            $bar->add_node( [ 'id' => 'smooth-cwv-empty', 'parent' => 'smooth-cwv', 'title' => esc_html__( 'No completed tests yet', 'smooth-cwv-reports' ), 'href' => $history ] );
        }
        $bar->add_node( [ 'id' => 'smooth-cwv-history', 'parent' => 'smooth-cwv', 'title' => esc_html__( 'History', 'smooth-cwv-reports' ), 'href' => $history ] );
        foreach ( array_slice( Data::history( $target ), 0, 5 ) as $row ) {
            $bar->add_node( [ 'id' => 'smooth-cwv-report-' . $row['id'], 'parent' => 'smooth-cwv-history', 'title' => esc_html( get_date_from_gmt( $row['created_at'], 'Y-m-d H:i' ) . ' · ' . Admin::state( $row['status'] ) ), 'href' => 'completed' === $row['status'] ? Report_View::link( (int) $row['id'] ) : $history ] );
        }
        $bar->add_node( [ 'id' => 'smooth-cwv-run', 'parent' => 'smooth-cwv', 'title' => esc_html__( 'Run test', 'smooth-cwv-reports' ), 'href' => $history ] );
    }

    public function assets(): void {
        $target = self::target();
        if ( ! $target || ! is_admin_bar_showing() ) { return; }
        wp_enqueue_script( 'smooth-cwv-toolbar', plugins_url( 'assets/js/toolbar.js', SMOOTH_CWV_FILE ), [], SMOOTH_CWV_VERSION, true );
        wp_localize_script( 'smooth-cwv-toolbar', 'smoothCWVToolbar', [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'smooth_cwv_run' ), 'target' => $target, 'waiting' => __( 'Queuing test…', 'smooth-cwv-reports' ), 'queued' => __( 'Test queued — view history', 'smooth-cwv-reports' ), 'error' => __( 'Could not queue the test. Open History and try again.', 'smooth-cwv-reports' ) ] );
    }

    public function run(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [], 403 ); }
        check_ajax_referer( 'smooth_cwv_run', 'nonce' );
        $target = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
        try { wp_send_json_success( [ 'id' => Runner::queue( $target ) ] ); }
        catch ( \Throwable $error ) { wp_send_json_error( [ 'message' => $error->getMessage() ], 400 ); }
    }
}
