<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
$smooth_cwv_settings = Settings::all();
?>
<?php if ( ! PageSpeed::key() ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'Add your PageSpeed Insights API key before running tests.', 'smooth-cwv-reports' ); ?> <a href="<?php echo esc_url( self::url( 'settings' ) ); ?>"><?php esc_html_e( 'Open Settings', 'smooth-cwv-reports' ); ?></a></p></div><?php endif; ?>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'Run a test', 'smooth-cwv-reports' ); ?></h2>
    <p><?php esc_html_e( 'Check a page on mobile and desktop. Compare the results with earlier tests to see what changed.', 'smooth-cwv-reports' ); ?></p>
    <?php self::form_start( 'run' ); ?>
    <label for="cwv-url"><strong><?php esc_html_e( 'Page URL', 'smooth-cwv-reports' ); ?></strong></label>
    <div class="smooth-cwv-run"><?php $this->picker( $smooth_cwv_settings['target'] ); ?><button class="button button-primary" type="submit"><?php esc_html_e( 'Run test', 'smooth-cwv-reports' ); ?></button></div>
    <p class="description" id="cwv-url-help"><?php esc_html_e( 'Search by title or local URL, then choose a page from this WordPress site.', 'smooth-cwv-reports' ); ?></p>
    </form>
</div>
<?php if ( ! Settings::credentials()['connected'] ) : ?><p><?php esc_html_e( 'Reports are saved locally.', 'smooth-cwv-reports' ); ?> <a href="<?php echo esc_url( self::url( 'settings' ) ); ?>"><?php esc_html_e( 'Connect with Smooth Bundle', 'smooth-cwv-reports' ); ?></a> <?php esc_html_e( 'to store reports there and enable PDFs.', 'smooth-cwv-reports' ); ?></p><?php endif; ?>
<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'WP-Cron is disabled. Configure a server cron to process background tests.', 'smooth-cwv-reports' ); ?></p></div><?php endif; ?>
<?php if ( $smooth_cwv_error = get_option( 'smooth_cwv_schedule_error' ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $smooth_cwv_error ); ?></p></div><?php endif; ?>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'Pages', 'smooth-cwv-reports' ); ?></h2>
    <p><?php esc_html_e( 'One row per page. Scores and metrics come from its latest completed test. Each cell shows mobile first, then desktop.', 'smooth-cwv-reports' ); ?></p>
    <?php Report_View::groups(); ?>
</div>
