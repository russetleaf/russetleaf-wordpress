<?php
/**
 * The metrics endpoint, served only by the metrics listener on port 9118 as /metrics
 * (config/apache/metrics.conf): loads WordPress without rendering a page, and prints the
 * metrics must-use plugin's output.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

define( 'RUSSETLEAF_METRICS_REQUEST', true );

require '/usr/src/wordpress/wp-load.php';

header( 'Content-Type: text/plain; version=0.0.4; charset=utf-8' );
header( 'Cache-Control: no-store' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prometheus's text format, built from numbers and escaped labels.
echo \RussetLeaf\Metrics\output();
