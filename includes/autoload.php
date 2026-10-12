<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
foreach ( [ 'settings', 'targets', 'storage', 'data', 'pagespeed', 'public_dns', 'smooth_client', 'account', 'connection', 'runner', 'report_view', 'toolbar', 'admin' ] as $smooth_cwv_class ) {
    require_once __DIR__ . '/class_' . $smooth_cwv_class . '.php';
}
unset( $smooth_cwv_class );
