<?php
/**
 * The Compose setup's install step (docker compose run --rm install), shared with step
 * 5.4: creates the media bucket in Moto with ACLs disabled (Object Ownership
 * BucketOwnerEnforced, as production's bucket), then installs WordPress with a
 * throwaway administrator whose generated password is never printed (--quiet). Safe to
 * run twice.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- a command-line script outside WordPress.

$russetleaf_endpoint = (string) getenv( 'S3_UPLOADS_ENDPOINT' );
$russetleaf_bucket   = (string) getenv( 'S3_UPLOADS_BUCKET' );
if ( '' === $russetleaf_endpoint || '' === $russetleaf_bucket ) {
	fwrite( STDERR, "S3_UPLOADS_ENDPOINT and S3_UPLOADS_BUCKET must be set\n" );
	exit( 1 );
}

// Moto accepts unsigned requests; a 409 means the bucket already exists.
$russetleaf_context = stream_context_create(
	array(
		'http' => array(
			'method'        => 'PUT',
			'header'        => "x-amz-object-ownership: BucketOwnerEnforced\r\nContent-Length: 0\r\n",
			'ignore_errors' => true,
			'timeout'       => 10,
		),
	)
);
file_get_contents( $russetleaf_endpoint . '/' . rawurlencode( $russetleaf_bucket ), false, $russetleaf_context );
$russetleaf_status = isset( $http_response_header[0] ) ? $http_response_header[0] : 'no response';
if ( 1 !== preg_match( '#^HTTP/\S+ (200|409)#', $russetleaf_status ) ) {
	fwrite( STDERR, "creating the bucket failed: {$russetleaf_status}\n" );
	exit( 1 );
}
echo "bucket {$russetleaf_bucket}: {$russetleaf_status}\n";

$russetleaf_command = array(
	'/usr/local/bin/wp',
	'core',
	'install',
	'--url=' . (string) getenv( 'WP_HOME' ),
	'--title=RussetLeaf (Compose test)',
	'--admin_user=rl-ci-admin-test',
	'--admin_email=rl-ci-admin-test@example.com',
	'--skip-email',
	'--quiet',
);
$russetleaf_process = proc_open( $russetleaf_command, array( STDIN, STDOUT, STDERR ), $russetleaf_pipes );
if ( false === $russetleaf_process ) {
	fwrite( STDERR, "cannot run wp\n" );
	exit( 1 );
}
$russetleaf_exit = proc_close( $russetleaf_process );
if ( 0 !== $russetleaf_exit ) {
	fwrite( STDERR, "wp core install exited {$russetleaf_exit}\n" );
	exit( $russetleaf_exit );
}
echo "WordPress installed\n";
