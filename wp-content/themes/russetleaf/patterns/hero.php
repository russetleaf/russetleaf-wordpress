<?php
/**
 * Title: Hero
 * Slug: russetleaf/hero
 * Categories: banner
 * Description: The home page's opening: what the site is, in one sentence, with links to the documentation and the source code.
 *
 * Phase 1 step 5.10. This program is licensed under the terms of the GNU General Public
 * License v3.0.
 *
 * @package RussetLeaf
 */

?>
<!-- wp:group {"tagName":"section","align":"wide","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->
<section class="wp-block-group alignwide" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--50)">
	<!-- wp:heading {"level":1} -->
	<h1 class="wp-block-heading"><?php echo esc_html__( 'How a small platform is built and run', 'russetleaf' ); ?></h1>
	<!-- /wp:heading -->

	<!-- wp:paragraph {"textColor":"secondary","fontSize":"large"} -->
	<p class="has-secondary-color has-text-color has-large-font-size"><?php echo esc_html__( 'Notes from building and operating this site: Kubernetes on premises and on AWS, GitOps, security and observability, with every decision and procedure published.', 'russetleaf' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:buttons -->
	<div class="wp-block-buttons">
		<!-- wp:button -->
		<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://docs.russetleaf.dev/"><?php echo esc_html__( 'Read the documentation', 'russetleaf' ); ?></a></div>
		<!-- /wp:button -->

		<!-- wp:button {"className":"is-style-outline"} -->
		<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="https://github.com/russetleaf"><?php echo esc_html__( 'See the source code', 'russetleaf' ); ?></a></div>
		<!-- /wp:button -->
	</div>
	<!-- /wp:buttons -->
</section>
<!-- /wp:group -->
