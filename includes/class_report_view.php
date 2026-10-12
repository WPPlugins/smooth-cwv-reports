<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;

class Report_View {
    public static function link( int $id ): string { return add_query_arg( 'report', $id, Admin::url() ); }
    public static function history_link( string $target ): string { return add_query_arg( 'history', $target, Admin::url() ); }

    private static function page_number(): int {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination only reads reports; the admin page checks manage_options.
        return isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
    }

    public static function label( string $target, string $fallback ): string {
        try { return Targets::resolve( $target )['label']; }
        catch ( \RuntimeException $error ) { return $fallback; }
    }

    public static function metric( $value, string $key ): string {
        if ( ! is_numeric( $value ) ) { return '—'; }
        if ( in_array( $key, [ 'lcp', 'fcp', 'ttfb' ], true ) ) { return number_format_i18n( $value / 1000, 2 ) . ' s'; }
        if ( 'tbt' === $key ) { return number_format_i18n( $value ) . ' ms'; }
        return number_format_i18n( $value, 'cls' === $key ? 3 : 0 );
    }

    private static function scores( array $summary ): void {
        foreach ( [ 'performance', 'accessibility', 'best_practices', 'seo', 'lcp', 'cls' ] as $key ) {
            echo '<td class="smooth-cwv-number">';
            foreach ( [ 'mobile' => __( 'Mobile', 'smooth-cwv-reports' ), 'desktop' => __( 'Desktop', 'smooth-cwv-reports' ) ] as $device => $label ) {
                $value = $summary[ $device ][ $key ] ?? null;
                $class = is_numeric( $value ) && in_array( $key, [ 'performance', 'accessibility', 'best_practices', 'seo' ], true ) ? ( $value >= 90 ? 'good' : ( $value >= 50 ? 'average' : 'poor' ) ) : '';
                echo '<span class="smooth-cwv-value ' . esc_attr( $class ) . '"><span class="screen-reader-text">' . esc_html( $label ) . ': </span>' . esc_html( self::metric( $value, $key ) ) . '</span>';
            }
            echo '</td>';
        }
    }

    private static function table_start( string $first ): void {
        echo '<div class="smooth-cwv-table-scroll" role="region" tabindex="0" aria-label="' . esc_attr__( 'Test results', 'smooth-cwv-reports' ) . '"><table class="widefat striped"><thead><tr>';
        foreach ( [ $first, __( 'Performance', 'smooth-cwv-reports' ), __( 'Accessibility', 'smooth-cwv-reports' ), __( 'Best practices', 'smooth-cwv-reports' ), 'SEO', 'LCP', 'CLS', __( 'Latest test', 'smooth-cwv-reports' ), __( 'Reports', 'smooth-cwv-reports' ) ] as $label ) { echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
        echo '</tr></thead><tbody>';
    }

    public static function groups(): void {
        $page = self::page_number();
        $groups = Data::grouped( $page );
        self::table_start( __( 'Page', 'smooth-cwv-reports' ) );
        if ( ! $groups ) { echo '<tr><td colspan="9"><p>' . esc_html__( 'No reports yet. Select a page above and run your first test.', 'smooth-cwv-reports' ) . '</p></td></tr>'; }
        foreach ( $groups as $group ) {
            $latest = $group['latest']; $completed = $group['completed'];
            echo '<tr data-report-id="' . esc_attr( $latest['id'] ) . '" data-status="' . esc_attr( $latest['status'] ) . '"><td><strong><a href="' . esc_url( self::history_link( $group['target'] ) ) . '">' . esc_html( self::label( $group['target'], $latest['url'] ) ) . '</a></strong><p class="smooth-cwv-url description">' . esc_html( $latest['url'] ) . '</p>';
            echo '</td>';
            self::scores( $completed ? ( json_decode( $completed['summary'], true ) ?: [] ) : [] );
            echo '<td>'; self::status( $latest ); echo '</td><td><div class="smooth-cwv-actions">';
            if ( $completed ) { self::view_actions( $completed ); }
            echo '<a class="button" href="' . esc_url( self::history_link( $group['target'] ) ) . '">' . esc_html( sprintf(
                /* translators: %d: Number of reports for the page. */
                __( 'History (%d)', 'smooth-cwv-reports' ), $group['total'] ) ) . '</a></div></td></tr>';
        }
        echo '</tbody></table></div>';
        self::pagination( Data::group_count(), Admin::url(), $page );
    }

    private static function status( array $row ): void {
        echo '<strong>' . esc_html( Admin::state( $row['status'] ) ) . '</strong><p class="description">' . esc_html( get_date_from_gmt( $row['created_at'], 'Y-m-d H:i' ) ) . '</p>';
        if ( $row['error'] ) { echo '<p class="smooth-cwv-error">' . esc_html( $row['error'] ) . '</p>'; }
        if ( 'failed' === $row['status'] ) { Admin::action( 'retry', __( 'Retry test', 'smooth-cwv-reports' ), (int) $row['id'] ); }
    }

    private static function view_actions( array $row ): void {
        $id = (int) $row['id'];
        echo '<a class="button" href="' . esc_url( self::link( $id ) ) . '">' . esc_html__( 'View report', 'smooth-cwv-reports' ) . '</a>';
        self::pdf_link( $id );
    }

    private static function pdf_link( int $id ): void {
        $connected = Settings::credentials()['connected'];
        $pdf_help = __( 'Sync with Smooth Bundle to enable PDF reports', 'smooth-cwv-reports' );
        foreach ( [ 'mobile' => __( 'Mobile PDF', 'smooth-cwv-reports' ), 'desktop' => __( 'Desktop PDF', 'smooth-cwv-reports' ) ] as $device => $label ) {
            if ( ! $connected ) {
                // The wrapper keeps the explanation available on hover and keyboard focus.
                echo '<span tabindex="0" role="group" title="' . esc_attr( $pdf_help ) . '" aria-label="' . esc_attr( $label . ': ' . $pdf_help ) . '"><button type="button" class="button" disabled>' . esc_html( $label ) . '</button></span>';
                continue;
            }
            echo '<a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( Admin::download_url( $id, 'pdf', $device ) ) . '">' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(new tab)', 'smooth-cwv-reports' ) . '</span></a>';
        }
    }

    private static function pagination( int $count, string $url, int $page ): void {
        if ( $count > 20 ) { echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( [ 'base' => add_query_arg( 'paged', '%#%', $url ), 'format' => '', 'current' => $page, 'total' => (int) ceil( $count / 20 ) ] ) ) . '</div></div>'; }
    }

    public static function history( string $target ): void {
        $page = self::page_number(); $rows = Data::history( $target, $page );
        echo '<p><a href="' . esc_url( Admin::url() ) . '">' . esc_html__( 'All pages', 'smooth-cwv-reports' ) . '</a></p><div class="card smooth-cwv-card"><h2>' . esc_html( sprintf(
            /* translators: %s: Page title or URL. */
            __( 'History: %s', 'smooth-cwv-reports' ), self::label( $target, $rows[0]['url'] ?? $target ) ) ) . '</h2>';
        try {
            Targets::resolve( $target );
            Admin::form_start( 'run' );
            echo '<input type="hidden" name="target" value="' . esc_attr( $target ) . '"><button class="button button-primary">' . esc_html__( 'Run test', 'smooth-cwv-reports' ) . '</button></form>';
        } catch ( \RuntimeException $error ) { echo '<p>' . esc_html__( 'This page is no longer available for testing. Its earlier reports are kept below.', 'smooth-cwv-reports' ) . '</p>'; }
        echo '<p>' . esc_html__( 'Results are shown as mobile / desktop. Open any test to inspect its metrics and recommendations.', 'smooth-cwv-reports' ) . '</p>';
        self::table_start( __( 'Test', 'smooth-cwv-reports' ) );
        if ( ! $rows ) { echo '<tr><td colspan="9">' . esc_html__( 'No tests for this page yet.', 'smooth-cwv-reports' ) . '</td></tr>'; }
        foreach ( $rows as $row ) {
            echo '<tr data-report-id="' . esc_attr( $row['id'] ) . '" data-status="' . esc_attr( $row['status'] ) . '"><td><strong>#' . esc_html( $row['id'] ) . '</strong><p class="description smooth-cwv-url">' . esc_html( $row['url'] ) . '</p></td>';
            self::scores( json_decode( $row['summary'] ?: '{}', true ) ?: [] );
            echo '<td>'; self::status( $row ); echo '</td><td><div class="smooth-cwv-actions">';
            if ( 'completed' === $row['status'] ) { self::view_actions( $row ); }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
        self::pagination( Data::history_count( $target ), self::history_link( $target ), $page );
        echo '</div>';
    }

    public static function detail( int $id ): void {
        echo '<p><a href="' . esc_url( Admin::url() ) . '">' . esc_html__( 'All pages', 'smooth-cwv-reports' ) . '</a></p>';
        $row = Data::get( $id );
        if ( ! $row || 'completed' !== $row['status'] ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This report is not available yet. Check its status in the page history.', 'smooth-cwv-reports' ) . '</p></div>'; return; }
        try { $row = Data::get( $id, true ); }
        catch ( \Throwable $error ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html( $error->getMessage() ) . '</p></div>';
            if ( Settings::credentials()['connected'] ) { self::pdf_link( $id ); }
            return;
        }

        $summary = json_decode( $row['summary'] ?: '{}', true ) ?: [];
        $report = json_decode( $row['report_json'], true ) ?: [];
        echo '<div class="card smooth-cwv-card"><h2>' . esc_html( self::label( $row['target'], $row['url'] ) ) . ' — ' . esc_html( sprintf(
            /* translators: %d: Report ID. */
            __( 'Report #%d', 'smooth-cwv-reports' ), $id ) ) . '</h2><p class="smooth-cwv-url">' . esc_html( $row['url'] ) . '</p><p>' . esc_html( get_date_from_gmt( $row['created_at'], 'Y-m-d H:i:s' ) ) . '</p><div class="smooth-cwv-actions">';
        self::pdf_link( $id );
        echo '<a class="button" href="' . esc_url( self::history_link( $row['target'] ) ) . '">' . esc_html__( 'Page history', 'smooth-cwv-reports' ) . '</a></div></div>';
        echo '<div class="card smooth-cwv-card"><h2>' . esc_html__( 'Scores and loading metrics', 'smooth-cwv-reports' ) . '</h2><p>' . esc_html__( 'Scores: 90–100 good, 50–89 needs improvement, 0–49 poor. Lower loading times and layout shift are better.', 'smooth-cwv-reports' ) . '</p><table class="widefat striped smooth-cwv-metrics"><thead><tr><th scope="col">' . esc_html__( 'Metric', 'smooth-cwv-reports' ) . '</th><th scope="col">Mobile</th><th scope="col">Desktop</th></tr></thead><tbody>';
        foreach ( [ 'performance' => 'Performance / 100', 'accessibility' => 'Accessibility / 100', 'best_practices' => 'Best practices / 100', 'seo' => 'SEO / 100', 'lcp' => 'LCP — largest content appears', 'cls' => 'CLS — unexpected layout shift', 'fcp' => 'FCP — first content appears', 'ttfb' => 'TTFB — server response', 'tbt' => 'TBT — main thread blocking' ] as $key => $label ) {
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
            foreach ( [ 'mobile', 'desktop' ] as $device ) { echo '<td>' . esc_html( self::metric( $summary[ $device ][ $key ] ?? null, $key ) ) . '</td>'; }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        foreach ( [ 'mobile' => 'Mobile', 'desktop' => 'Desktop' ] as $device => $label ) {
            $lhr = $report['lighthouse'][ $device ] ?? [];
            echo '<div class="card smooth-cwv-card"><h2>' . esc_html( $label ) . ' — ' . esc_html__( 'What to improve', 'smooth-cwv-reports' ) . '</h2>';
            foreach ( (array) ( $lhr['runWarnings'] ?? [] ) as $warning ) { echo '<p class="smooth-cwv-error">' . esc_html( $warning ) . '</p>'; }
            $audits = array_filter( $lhr['audits'] ?? [], static fn( $audit ) => isset( $audit['score'] ) && is_numeric( $audit['score'] ) && $audit['score'] < 0.9 && ! in_array( $audit['scoreDisplayMode'] ?? '', [ 'notApplicable', 'informative', 'manual' ], true ) );
            uasort( $audits, static fn( $a, $b ) => ( $a['score'] <=> $b['score'] ) );
            if ( ! $audits ) { echo '<p>' . esc_html__( 'No flagged audits in this test.', 'smooth-cwv-reports' ) . '</p>'; }
            foreach ( $audits as $audit ) {
                echo '<details class="smooth-cwv-audit"><summary>' . esc_html( $audit['title'] ?? '' ) . ( ! empty( $audit['displayValue'] ) ? ' — ' . esc_html( $audit['displayValue'] ) : '' ) . '</summary><p>' . wp_kses_post( self::description( $audit['description'] ?? '' ) ) . '</p>';
                $details = $audit['details'] ?? [];
                if ( isset( $details['headings'], $details['items'] ) && is_array( $details['headings'] ) && $details['headings'] ) {
                    echo '<div class="smooth-cwv-table-scroll"><table class="widefat striped"><thead><tr>';
                    foreach ( $details['headings'] as $heading ) { echo '<th scope="col">' . esc_html( $heading['label'] ?? $heading['key'] ?? '' ) . '</th>'; }
                    echo '</tr></thead><tbody>';
                    foreach ( $details['items'] as $item ) {
                        echo '<tr>';
                        foreach ( $details['headings'] as $heading ) {
                            $value = $item[ $heading['key'] ?? '' ] ?? '';
                            if ( is_array( $value ) ) { $value = $value['snippet'] ?? $value['url'] ?? $value['selector'] ?? $value['value'] ?? ''; }
                            echo '<td class="smooth-cwv-url">' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                }
                echo '</details>';
            }
            echo '</div>';
        }
    }

    private static function description( string $text ): string {
        return preg_replace_callback( '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', static fn( $m ) => '<a target="_blank" rel="noopener noreferrer" href="' . esc_url( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) ) . '">' . $m[1] . '</a>', esc_html( $text ) );
    }

}
