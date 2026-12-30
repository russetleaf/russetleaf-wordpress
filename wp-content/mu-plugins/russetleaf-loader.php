<?php
/**
 * Plugin Name: RussetLeaf loader
 * Description: Loads the must-use plugins kept in folders: the project's own and the two third-party plugins Composer installs here (S3-Uploads, Redis Object Cache), so none needs activating in the database or can be turned off from the admin screens.
 * Author: RussetLeaf
 * License: GPL-3.0-or-later
 *
 * WordPress loads only the PHP files at the top of wp-content/mu-plugins; this file
 * loads the plugins in its folders, in this order.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

defined( 'ABSPATH' ) || exit;

foreach (
	array(
		// The project's own.
		'comment-cleanup/comment-cleanup.php',
		'comment-privacy/comment-privacy.php',
		'erasure-log/erasure-log.php',
		'harden-users/harden-users.php',
		'lock-site-editor/lock-site-editor.php',
		'metrics/metrics.php',
		'privacy-exports/privacy-exports.php',
		'privacy-settings/privacy-settings.php',
		's3-endpoint/s3-endpoint.php',
		'security-headers/security-headers.php',
		'site-meta/site-meta.php',
		'smtp-ses/smtp-ses.php',
		'trace-ids/trace-ids.php',
		'xmlrpc-off/xmlrpc-off.php',
		// Third-party, from composer.lock.
		'redis-cache/redis-cache.php',
		's3-uploads/s3-uploads.php',
	) as $russetleaf_mu_plugin
) {
	require_once __DIR__ . '/' . $russetleaf_mu_plugin;
}
unset( $russetleaf_mu_plugin );
