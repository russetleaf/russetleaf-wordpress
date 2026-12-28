<?php
/**
 * Title: About this project
 * Slug: russetleaf/about-project
 * Categories: about
 * Description: What the project is, with links to its repositories and its architecture decisions.
 *
 * Phase 1 step 5.10. This program is licensed under the terms of the GNU General Public
 * License v3.0.
 *
 * @package RussetLeaf
 */

?>
<!-- wp:group {"tagName":"section","style":{"spacing":{"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|50"}}},"layout":{"type":"constrained"}} -->
<section class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)">
	<!-- wp:heading -->
	<h2 class="wp-block-heading"><?php echo esc_html__( 'About this project', 'russetleaf' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:paragraph -->
	<p><?php echo esc_html__( 'This site runs on a platform built in the open: every piece of code, every configuration and every decision is in public repositories, under the GNU General Public License v3.0.', 'russetleaf' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:list -->
	<ul class="wp-block-list">
		<!-- wp:list-item -->
		<li><a href="https://docs.russetleaf.dev/"><?php echo esc_html__( 'The documentation', 'russetleaf' ); ?></a><?php echo esc_html__( ': the plans, the design and the runbooks.', 'russetleaf' ); ?></li>
		<!-- /wp:list-item -->

		<!-- wp:list-item -->
		<li><a href="https://docs.russetleaf.dev/overview/"><?php echo esc_html__( 'The architecture decisions', 'russetleaf' ); ?></a><?php echo esc_html__( ': each choice, its reasons and the options turned down.', 'russetleaf' ); ?></li>
		<!-- /wp:list-item -->

		<!-- wp:list-item -->
		<li><a href="https://github.com/russetleaf/russetleaf-infra">russetleaf-infra</a><?php echo esc_html__( ': the infrastructure, in OpenTofu.', 'russetleaf' ); ?></li>
		<!-- /wp:list-item -->

		<!-- wp:list-item -->
		<li><a href="https://github.com/russetleaf/russetleaf-gitops">russetleaf-gitops</a><?php echo esc_html__( ': what runs in the clusters, deployed by Argo CD.', 'russetleaf' ); ?></li>
		<!-- /wp:list-item -->

		<!-- wp:list-item -->
		<li><a href="https://github.com/russetleaf/russetleaf-wordpress">russetleaf-wordpress</a><?php echo esc_html__( ': this site\'s image, chart and theme.', 'russetleaf' ); ?></li>
		<!-- /wp:list-item -->
	</ul>
	<!-- /wp:list -->
</section>
<!-- /wp:group -->
