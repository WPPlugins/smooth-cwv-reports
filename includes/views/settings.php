<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
$smooth_cwv_connected = Settings::credentials()['connected'];
$smooth_cwv_account = $smooth_cwv_connected ? Account::status() : [];
$smooth_cwv_has_pagespeed_key = '' !== PageSpeed::key();
?>
<div id="cwv-public-dns" data-nonce="<?php echo esc_attr( wp_create_nonce( 'smooth_cwv_public_dns' ) ); ?>" hidden>
    <div role="status" aria-live="polite">
        <p class="description" data-dns-checking><?php esc_html_e( 'Checking site availability…', 'smooth-cwv-reports' ); ?></p>
        <div class="notice notice-error inline" data-dns-playground hidden><p><?php esc_html_e( 'This page is not publicly available via web. Google PageSpeed Insights cannot run a test on this page.', 'smooth-cwv-reports' ); ?></p></div>
        <div class="notice notice-error inline" data-dns-failed hidden><p><?php esc_html_e( 'This page is not publicly available via web. Google PageSpeed Insights cannot run a test on this page.', 'smooth-cwv-reports' ); ?></p></div>
        <div class="notice notice-warning inline" data-dns-unknown hidden><p><?php esc_html_e( 'Could not check whether this page is publicly available.', 'smooth-cwv-reports' ); ?></p></div>
    </div>
</div>
<?php self::form_start( 'save' ); ?>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'PageSpeed Insights', 'smooth-cwv-reports' ); ?></h2>
    <p><?php esc_html_e( 'Use your own Google API key to test publicly accessible pages on this site.', 'smooth-cwv-reports' ); ?> <a href="https://developers.google.com/speed/docs/insights/v5/get-started" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create an API key', 'smooth-cwv-reports' ); ?></a></p>
    <table class="form-table" role="presentation"><tbody>
        <?php if ( $smooth_cwv_has_pagespeed_key ) : ?>
        <tr><th scope="row"><?php esc_html_e( 'API key', 'smooth-cwv-reports' ); ?></th><td><button type="submit" class="button" form="cwv-remove-pagespeed-key"><?php esc_html_e( 'Remove API key', 'smooth-cwv-reports' ); ?></button></td></tr>
        <?php else : ?>
        <?php $this->field( 'pagespeed_api_key', __( 'API key', 'smooth-cwv-reports' ), '', __( 'Enable the PageSpeed Insights API in your Google Cloud project and paste its API key here.', 'smooth-cwv-reports' ), 'password' ); ?>
        <?php endif; ?>
    </tbody></table>
    <p class="description"><?php esc_html_e( 'Each report uses two API requests: mobile and desktop. Google must be able to reach the selected page; local and private sites cannot be tested. Saving a key enables sending selected page URLs to Google for manual, scheduled and update-triggered tests.', 'smooth-cwv-reports' ); ?></p>
</div>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'Automatic tests', 'smooth-cwv-reports' ); ?></h2>
    <table class="form-table" role="presentation"><tbody>
        <?php $this->field( 'website_url', __( 'Website URL', 'smooth-cwv-reports' ), $smooth_cwv_settings['website_url'], __( 'If your public website uses a different URL from WordPress (for example, with headless WordPress), enter its URL here. Availability checks and all tests will use this URL, preserving page paths. Leave empty to use the WordPress URL. Save settings to apply.', 'smooth-cwv-reports' ), 'url' ); ?>
        <tr><th scope="row"><?php esc_html_e( 'Run test on update', 'smooth-cwv-reports' ); ?></th><td><label><input type="checkbox" name="run_on_update" value="1" <?php checked( $smooth_cwv_settings['run_on_update'] ); ?>> <?php esc_html_e( 'Test published content after an update', 'smooth-cwv-reports' ); ?></label><p class="description"><?php esc_html_e( 'Runs in the background for public pages, posts and custom post types. Drafts, private content, password-protected content and autosaves are skipped.', 'smooth-cwv-reports' ); ?></p></td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Exclude content types', 'smooth-cwv-reports' ); ?></th><td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Exclude from tests on update', 'smooth-cwv-reports' ); ?></legend>
            <?php foreach ( Targets::types() as $smooth_cwv_type ) : ?><label class="smooth-cwv-check"><input type="checkbox" name="excluded_types[]" value="<?php echo esc_attr( $smooth_cwv_type->name ); ?>" <?php checked( in_array( $smooth_cwv_type->name, (array) $smooth_cwv_settings['excluded_types'], true ) ); ?>> <?php echo esc_html( $smooth_cwv_type->labels->name ); ?></label><?php endforeach; ?>
            <p class="description"><?php esc_html_e( 'Selected types will not trigger tests when updated. You can still test them manually.', 'smooth-cwv-reports' ); ?></p>
        </fieldset></td></tr>
    </tbody></table>
</div>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'Scheduled tests', 'smooth-cwv-reports' ); ?></h2>
    <table class="form-table" role="presentation"><tbody>
        <tr><th scope="row"><label for="frequency"><?php esc_html_e( 'Frequency', 'smooth-cwv-reports' ); ?></label></th><td><select id="frequency" name="frequency"><?php foreach ( [ 'manual' => __( 'No scheduled tests', 'smooth-cwv-reports' ), 'daily' => __( 'Daily', 'smooth-cwv-reports' ), 'weekly' => __( 'Weekly', 'smooth-cwv-reports' ) ] as $smooth_cwv_value => $smooth_cwv_label ) : ?><option value="<?php echo esc_attr( $smooth_cwv_value ); ?>" <?php selected( $smooth_cwv_settings['frequency'], $smooth_cwv_value ); ?>><?php echo esc_html( $smooth_cwv_label ); ?></option><?php endforeach; ?></select><p class="description"><?php esc_html_e( 'Test the selected page regularly, even when its content has not changed.', 'smooth-cwv-reports' ); ?></p></td></tr>
        <tr><th scope="row"><label for="cwv-url"><?php esc_html_e( 'Page URL', 'smooth-cwv-reports' ); ?></label></th><td><?php $this->picker( $smooth_cwv_settings['target'] ); ?><p class="description" id="cwv-url-help"><?php esc_html_e( 'Search by title or local URL and select a published page.', 'smooth-cwv-reports' ); ?></p></td></tr>
    </tbody></table>
</div>
<div class="card smooth-cwv-card">
    <div class="smooth-cwv-card-heading"><h2><?php esc_html_e( 'Report storage', 'smooth-cwv-reports' ); ?></h2><?php if ( $smooth_cwv_connected ) : ?><button class="button" type="submit" form="cwv-refresh"><?php esc_html_e( 'Refresh', 'smooth-cwv-reports' ); ?></button><?php endif; ?></div>
    <table class="widefat striped"><tbody>
        <tr><th scope="row"><?php esc_html_e( 'Status', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( $smooth_cwv_connected ? ( $smooth_cwv_settings['user_email'] ? sprintf(
            /* translators: %s: Email address of the connected Smooth Bundle account. */
            __( 'Connected (%s)', 'smooth-cwv-reports' ), $smooth_cwv_settings['user_email'] ) : __( 'Connected', 'smooth-cwv-reports' ) ) : __( 'Not connected', 'smooth-cwv-reports' ) ); ?></td></tr>
        <?php if ( $smooth_cwv_connected ) : ?>
        <tr><th scope="row"><?php esc_html_e( 'Connected project', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( $smooth_cwv_settings['project_name'] ?: $smooth_cwv_settings['project_id'] ); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e( 'User plan', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( Account::plan( $smooth_cwv_account['plan'] ?? null ) ); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Used requests', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( Account::metric( $smooth_cwv_account['requests'] ?? null, $smooth_cwv_account['max_requests'] ?? null ) ); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Used bandwidth', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( Account::metric( $smooth_cwv_account['bandwidth'] ?? null, $smooth_cwv_account['max_bandwidth'] ?? null, true ) ); ?></td></tr>
        <tr><th scope="row"><?php esc_html_e( 'Account storage', 'smooth-cwv-reports' ); ?></th><td><?php echo esc_html( Account::metric( $smooth_cwv_account['storage'] ?? null, $smooth_cwv_account['max_storage'] ?? null, true ) ); ?></td></tr>
        <?php endif; ?>
    </tbody></table>
    <?php if ( $smooth_cwv_connected ) : ?>
    <?php if ( ! empty( $smooth_cwv_account['error'] ) ) : ?><p class="smooth-cwv-error" role="status"><?php echo esc_html( $smooth_cwv_account['error'] ); ?></p><?php endif; ?>
    <p class="description"><?php esc_html_e( 'Quota for requests, bandwidth, and account storage depends on your selected Smooth Bundle plan.', 'smooth-cwv-reports' ); ?> <a href="https://smoothbundle.com/pricing#plan-comparison" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'More info and plan details', 'smooth-cwv-reports' ); ?></a></p>
    <p><button class="button" type="submit" form="cwv-disconnect"><?php esc_html_e( 'Disconnect', 'smooth-cwv-reports' ); ?></button></p>
    <?php endif; ?>
<?php if ( ! $smooth_cwv_connected ) : ?>
<div class="smooth-cwv-connect">
    <p><?php esc_html_e( 'Connect your Smooth Bundle account or continue in guest mode.', 'smooth-cwv-reports' ); ?></p>
    <p><button class="button button-primary button-large" type="submit" form="cwv-connect"><?php esc_html_e( 'Connect with Smooth Bundle account', 'smooth-cwv-reports' ); ?></button></p>
    <hr>
    <fieldset>
        <label><input id="cwv-privacy" type="checkbox"> <?php esc_html_e( 'I agree to the Terms of Service and acknowledge the Privacy Policy of Smooth Bundle.', 'smooth-cwv-reports' ); ?></label>
        <p><a href="https://smoothbundle.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Service', 'smooth-cwv-reports' ); ?></a></p>
        <p><a href="https://smoothbundle.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'smooth-cwv-reports' ); ?></a></p>
        <p><button class="button button-secondary" id="cwv-guest" type="button" disabled><?php esc_html_e( 'Continue as guest', 'smooth-cwv-reports' ); ?></button></p>
        <p id="cwv-auth-status" role="status" aria-live="polite"></p>
    </fieldset>
    <p class="description"><?php esc_html_e( 'Without a connection, reports stay in WordPress. PDFs are available only with Smooth Bundle. Connecting moves reports to a private project and removes local copies after verification.', 'smooth-cwv-reports' ); ?></p>
</div>
<?php endif; ?>
</div>
<div class="card smooth-cwv-card">
    <h2><?php esc_html_e( 'Report logs', 'smooth-cwv-reports' ); ?></h2>
    <p><?php esc_html_e( 'Clear all report history, queued tests, error logs and local report files. Your settings and files stored in Smooth Bundle will be kept.', 'smooth-cwv-reports' ); ?></p>
    <button type="submit" class="button" form="cwv-clear-logs"><?php esc_html_e( 'Clear all logs', 'smooth-cwv-reports' ); ?></button>
</div>
<?php submit_button( __( 'Save settings', 'smooth-cwv-reports' ) ); ?></form>
<?php if ( $smooth_cwv_has_pagespeed_key ) : ?>
<form id="cwv-remove-pagespeed-key" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
    <?php wp_nonce_field( 'smooth_cwv_action', '_wpnonce', false ); ?>
    <input type="hidden" name="action" value="smooth_cwv_action">
    <input type="hidden" name="operation" value="remove_pagespeed_key">
</form>
<?php endif; ?>
<?php // Keep connection actions separate from the settings form. ?>
<?php foreach ( ( $smooth_cwv_connected ? [ 'refresh', 'disconnect' ] : [ 'connect' ] ) as $smooth_cwv_operation ) : ?>
<form id="cwv-<?php echo esc_attr( $smooth_cwv_operation ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'smooth_cwv_action', '_wpnonce', false ); ?><input type="hidden" name="action" value="smooth_cwv_action"><input type="hidden" name="operation" value="<?php echo esc_attr( $smooth_cwv_operation ); ?>"></form>
<?php endforeach; ?>
    <form id="cwv-clear-logs" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="smooth-cwv-form" data-confirm="<?php esc_attr_e( 'Delete all report logs and local report files? This cannot be undone. Files stored in Smooth Bundle will be kept.', 'smooth-cwv-reports' ); ?>">
        <?php wp_nonce_field( 'smooth_cwv_action', '_wpnonce', false ); ?>
        <input type="hidden" name="action" value="smooth_cwv_action">
        <input type="hidden" name="operation" value="clear_logs">
        <input type="hidden" name="confirm_clear_logs" value="">
    </form>
