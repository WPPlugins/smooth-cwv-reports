<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;

/** Core list-table navigation, row actions and responsive column handling. */
class Pages_Table extends \WP_List_Table {
    public function __construct() {
        parent::__construct( [ 'singular' => 'smooth-cwv-page', 'plural' => 'smooth-cwv-pages', 'ajax' => false ] );
    }

    public function get_columns() {
        return [
            'cb' => '<input type="checkbox">',
            'page' => __( 'Page', 'smooth-cwv-reports' ),
            'performance' => __( 'Performance', 'smooth-cwv-reports' ),
            'accessibility' => __( 'Accessibility', 'smooth-cwv-reports' ),
            'best_practices' => __( 'Best practices', 'smooth-cwv-reports' ),
            'seo' => 'SEO', 'lcp' => 'LCP', 'cls' => 'CLS',
            'latest_test' => __( 'Latest test', 'smooth-cwv-reports' ),
            'reports' => __( 'Reports', 'smooth-cwv-reports' ),
        ];
    }

    public function prepare_items() {
        $this->_column_headers = [ $this->get_columns(), [], [], 'page' ];
        $this->set_pagination_args( [ 'total_items' => Data::group_count(), 'per_page' => 20 ] );
        $this->items = Data::grouped( $this->get_pagenum() );
    }

    public function no_items() {
        esc_html_e( 'No reports yet. Select a page above and run your first test.', 'smooth-cwv-reports' );
    }

    protected function get_bulk_actions() {
        return [ 'run_tests' => __( 'Run tests', 'smooth-cwv-reports' ), 'delete' => __( 'Delete', 'smooth-cwv-reports' ) ];
    }

    protected function column_cb( $item ) {
        return '<input type="checkbox" name="page_ids[]" value="' . esc_attr( $item['latest']['id'] ) . '" aria-label="' . esc_attr( sprintf(
            /* translators: %s: Page title or URL. */
            __( 'Select %s', 'smooth-cwv-reports' ), Report_View::label( $item['target'], $item['latest']['url'] ) ) ) . '">';
    }

    public function single_row( $item ) {
        echo '<tr data-report-id="' . esc_attr( $item['latest']['id'] ) . '" data-status="' . esc_attr( $item['latest']['status'] ) . '">';
        $this->single_row_columns( $item );
        echo '</tr>';
    }

    protected function column_page( $item ) {
        $label = Report_View::label( $item['target'], $item['latest']['url'] );
        echo '<strong><a class="row-title" href="' . esc_url( Report_View::history_link( $item['target'] ) ) . '">' . esc_html( $label ) . '</a></strong><p class="smooth-cwv-url description">' . esc_html( $item['latest']['url'] ) . '</p>';
    }

    protected function column_default( $item, $column_name ) {
        if ( in_array( $column_name, [ 'performance', 'accessibility', 'best_practices', 'seo', 'lcp', 'cls' ], true ) ) {
            Report_View::score( json_decode( $item['completed']['summary'] ?? '{}', true ) ?: [], $column_name );
        } elseif ( 'latest_test' === $column_name ) {
            Report_View::status( $item['latest'] );
        } elseif ( 'reports' === $column_name ) {
            echo '<div class="smooth-cwv-actions">';
            if ( $item['completed'] ) { Report_View::view_actions( $item['completed'] ); }
            echo '<a class="button" href="' . esc_url( Report_View::history_link( $item['target'] ) ) . '">' . esc_html( sprintf(
                /* translators: %d: Number of reports for the page. */
                __( 'History (%d)', 'smooth-cwv-reports' ), $item['total'] ) ) . '</a></div>';
        }
    }

}
