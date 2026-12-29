<?php
/**
 * The front-end quality gates' fixed sample content (Phase 1 step 5.11), loaded into the
 * Compose site by scripts/test/front-end-test.sh through WP-CLI:
 *
 *   docker compose exec -T wordpress wp eval-file - < tests/e2e/seed/seed.php
 *
 * It deletes every post, page, attachment and comment, then creates the same content on
 * every run: four posts with fixed dates in the category "Notes"
 * (rl-e2e-notes), the oldest (rl-e2e-first-post) open for comments and with an approved
 * comment for step 5.12's privacy check, the newest (rl-e2e-newest-post) with a featured
 * image and an image in its text, both drawn here with GD, so a screenshot changes only when the theme does
 * and no image file is kept in the repo. It also lets the browser read Moto's test
 * bucket without signing (a bucket policy). It refuses to run unless
 * WP_ENVIRONMENT_TYPE is "local", as only the Compose site sets it.
 *
 * No page is created, except the privacy page under the project's own theme (step 5.12):
 * Twenty Twenty-Five's header then lists pages through the Page List
 * block nested in the Navigation block's list (<ul> inside <ul>), which axe-core reports
 * as a serious "list" violation, a fault of the bundled theme that step 5.10's theme
 * replaces; the step 5.10 theme's navigation is checked by the same test.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- a WP-CLI script writing to standard error.

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'WP_CLI' ) ) {
	fwrite( STDERR, "run through wp eval-file\n" );
	exit( 1 );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'the seed content deletes every post: it runs only where WP_ENVIRONMENT_TYPE is "local"' );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

/**
 * Deletes every post, page and attachment (with their files in the bucket), and every
 * comment, so the content is the same on every run.
 */
function russetleaf_e2e_clear() {
	$ids = get_posts(
		array(
			'post_type'      => array( 'post', 'page', 'attachment' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $ids as $id ) {
		if ( 'attachment' === get_post_type( $id ) ) {
			wp_delete_attachment( $id, true );
		} else {
			wp_delete_post( $id, true );
		}
	}
	foreach ( get_comments( array( 'fields' => 'ids' ) ) as $comment_id ) {
		wp_delete_comment( $comment_id, true );
	}
}

/**
 * Draws a fixed picture (horizontal bands between two colors) and adds it to the media
 * library.
 *
 * @param string $name  The file's base name.
 * @param int[]  $from  The top color, as red, green and blue.
 * @param int[]  $to    The bottom color, as red, green and blue.
 * @param string $alt   The alternative text.
 * @return int The attachment's ID.
 */
function russetleaf_e2e_image( $name, $from, $to, $alt ) {
	$width  = 1200;
	$height = 675;
	$image  = imagecreatetruecolor( $width, $height );
	for ( $y = 0; $y < $height; $y += 15 ) {
		$share = $y / $height;
		$color = imagecolorallocate(
			$image,
			(int) round( $from[0] + ( $to[0] - $from[0] ) * $share ),
			(int) round( $from[1] + ( $to[1] - $from[1] ) * $share ),
			(int) round( $from[2] + ( $to[2] - $from[2] ) * $share )
		);
		imagefilledrectangle( $image, 0, $y, $width - 1, $y + 14, $color );
	}
	$path = "/tmp/{$name}.jpg";
	imagejpeg( $image, $path, 80 );
	imagedestroy( $image );

	$id = media_handle_sideload(
		array(
			'name'     => "{$name}.jpg",
			'tmp_name' => $path,
		),
		0,
		null,
		array(
			'post_date'     => '2026-01-01 09:00:00',
			'post_date_gmt' => '2026-01-01 09:00:00',
		)
	);
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( "{$name}: " . $id->get_error_message() );
	}
	update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	return $id;
}

/**
 * Creates a post or page with a fixed date.
 *
 * @param array $fields The post's fields (post_title, post_name, post_content and others).
 * @return int The post's ID.
 */
function russetleaf_e2e_post( $fields ) {
	$id = wp_insert_post(
		array_merge(
			array(
				'post_status'    => 'publish',
				'post_author'    => 1,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'post_date_gmt'  => $fields['post_date'],
			),
			$fields
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( "{$fields['post_name']}: " . $id->get_error_message() );
	}
	return $id;
}

/**
 * Lets the browser read the media from Moto's test bucket without signing, as visitors
 * read production's media through its own front: the bucket's ACLs are disabled, so a
 * bucket policy allowing s3:GetObject is the only way. Only where S3_UPLOADS_ENDPOINT
 * is the Compose setup's Moto (host "moto", over plain HTTP) and the bucket is its test
 * bucket (rl-ci-media-test); anything else is refused before any change.
 */
function russetleaf_e2e_public_media() {
	$bucket   = (string) getenv( 'S3_UPLOADS_BUCKET' );
	$endpoint = wp_parse_url( (string) getenv( 'S3_UPLOADS_ENDPOINT' ) );
	if ( ! is_array( $endpoint ) || 'http' !== ( $endpoint['scheme'] ?? '' ) || 'moto' !== ( $endpoint['host'] ?? '' ) || 'rl-ci-media-test' !== $bucket ) {
		WP_CLI::error( 'S3_UPLOADS_ENDPOINT must be the Compose setup\'s Moto (http://moto:5000) and S3_UPLOADS_BUCKET its test bucket, rl-ci-media-test' );
	}
	S3_Uploads\Plugin::get_instance()->s3()->putBucketPolicy(
		array(
			'Bucket' => $bucket,
			'Policy' => (string) wp_json_encode(
				array(
					'Version'   => '2012-10-17',
					'Statement' => array(
						array(
							'Sid'       => 'RlE2ePublicRead',
							'Effect'    => 'Allow',
							'Principal' => '*',
							'Action'    => 's3:GetObject',
							'Resource'  => "arn:aws:s3:::{$bucket}/*",
						),
					),
				)
			),
		)
	);
}

russetleaf_e2e_public_media();
russetleaf_e2e_clear();

update_option( 'blogname', 'RussetLeaf (Compose test)' );
update_option( 'blogdescription', 'Fixed sample content for the front-end checks' );
update_option( 'timezone_string', 'UTC' );
update_option( 'posts_per_page', 10 );
wp_update_user(
	array(
		'ID'           => 1,
		'display_name' => 'RussetLeaf',
	)
);

$russetleaf_category = term_exists( 'rl-e2e-notes', 'category' );
if ( ! $russetleaf_category ) {
	$russetleaf_category = wp_insert_term( 'Notes', 'category', array( 'slug' => 'rl-e2e-notes' ) );
}
$russetleaf_category = (int) $russetleaf_category['term_id'];

$russetleaf_featured = russetleaf_e2e_image( 'rl-e2e-featured', array( 140, 70, 40 ), array( 240, 200, 150 ), 'Bands of russet fading to sand' );
$russetleaf_inline   = russetleaf_e2e_image( 'rl-e2e-inline', array( 40, 80, 60 ), array( 200, 220, 190 ), 'Bands of dark green fading to pale green' );

$russetleaf_paragraph = '<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->';

$russetleaf_older = array(
	array( 'rl-e2e-first-post', 'Setting up the cluster', '2026-01-02 09:00:00' ),
	array( 'rl-e2e-second-post', 'Backups that restore', '2026-01-03 09:00:00' ),
	array( 'rl-e2e-third-post', 'Watching the site from outside', '2026-01-04 09:00:00' ),
);
$russetleaf_ids = array();
foreach ( $russetleaf_older as $russetleaf_fields ) {
	$russetleaf_ids[ $russetleaf_fields[0] ] = russetleaf_e2e_post(
		array(
			'post_name'     => $russetleaf_fields[0],
			'post_title'    => $russetleaf_fields[1],
			'post_date'     => $russetleaf_fields[2],
			'post_category' => array( $russetleaf_category ),
			'post_content'  => sprintf( $russetleaf_paragraph, 'A post of fixed text, dated and ordered the same way on every run, so the archive and the home page change only when the theme does.' ),
		)
	);
}

// Step 5.12's privacy check (privacy.spec.js): the oldest post open for comments (so its
// comment form, with the privacy link, is drawn) and with an approved comment. The post's
// own page is not a screenshot; the home page and the archive list it by title, text and
// date only (no comment count, as their baselines show), so the baselines stay as they are.
wp_update_post(
	array(
		'ID'             => $russetleaf_ids['rl-e2e-first-post'],
		'comment_status' => 'open',
	)
);
$russetleaf_comment = wp_insert_comment(
	array(
		'comment_post_ID'      => $russetleaf_ids['rl-e2e-first-post'],
		'comment_author'       => 'Seed commenter',
		'comment_author_email' => 'rl-e2e-commenter@example.com',
		'comment_author_url'   => '',
		'comment_content'      => 'A comment from the seed content.',
		'comment_approved'     => 1,
		'comment_date'         => '2026-01-02 10:00:00',
		'comment_date_gmt'     => '2026-01-02 10:00:00',
	)
);
if ( ! $russetleaf_comment ) {
	WP_CLI::error( 'the approved comment for the privacy check was not created' );
}

// The privacy page, as the chart's install Job sets it in production and staging (step
// 5.12, decision 6A): published, titled "Privacy notice" and set as
// wp_page_for_privacy_policy, so the footer and the comment form carry its link. Only
// with the project's theme: under Twenty Twenty-Five a page joins the header's page list,
// which axe-core reports (see above).
if ( 'russetleaf' === get_stylesheet() ) {
	$russetleaf_privacy = russetleaf_e2e_post(
		array(
			'post_type'    => 'page',
			'post_name'    => 'privacy-policy',
			'post_title'   => 'Privacy notice',
			'post_date'    => '2026-01-01 09:00:00',
			'post_content' => '',
		)
	);
	update_option( 'wp_page_for_privacy_policy', $russetleaf_privacy );
}

$russetleaf_newest = russetleaf_e2e_post(
	array(
		'post_name'     => 'rl-e2e-newest-post',
		'post_title'    => 'Releases signed and verified',
		'post_date'     => '2026-01-05 09:00:00',
		'post_category' => array( $russetleaf_category ),
		'post_excerpt'  => 'Every image is signed when it is built and verified before it runs.',
		'post_content'  => implode(
			"\n\n",
			array(
				sprintf( $russetleaf_paragraph, 'Every image is signed when it is built and verified before it runs. This post holds the kinds of content the theme styles: a heading, a list, an image with its caption, and a quotation.' ),
				'<!-- wp:heading --><h2 class="wp-block-heading">What is checked</h2><!-- /wp:heading -->',
				'<!-- wp:list --><ul class="wp-block-list"><li>The signature, against the build workflow\'s identity</li><li>The software bill of materials</li><li>The vulnerability report</li></ul><!-- /wp:list -->',
				sprintf(
					'<!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="%3$s" class="wp-image-%1$d"/><figcaption class="wp-element-caption">A picture drawn by the seed script.</figcaption></figure><!-- /wp:image -->',
					$russetleaf_inline,
					esc_url( (string) wp_get_attachment_image_url( $russetleaf_inline, 'large' ) ),
					esc_attr( (string) get_post_meta( $russetleaf_inline, '_wp_attachment_image_alt', true ) )
				),
				'<!-- wp:quote --><blockquote class="wp-block-quote"><!-- wp:paragraph --><p>A change that cannot be verified does not run.</p><!-- /wp:paragraph --></blockquote><!-- /wp:quote -->',
			)
		),
	)
);
set_post_thumbnail( $russetleaf_newest, $russetleaf_featured );

WP_CLI::success( 'seed content loaded' );
