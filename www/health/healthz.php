<?php
/**
 * The liveness check, served at /healthz on port 8080: Apache and PHP answer. It does
 * not load WordPress or reach the database, so a database outage does not restart the
 * pods.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

header( 'Content-Type: text/plain; charset=utf-8' );
header( 'Cache-Control: no-store' );
echo "ok\n";
