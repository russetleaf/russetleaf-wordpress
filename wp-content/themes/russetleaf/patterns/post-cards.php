<?php
/**
 * Title: Post cards
 * Slug: russetleaf/post-cards
 * Categories: query
 * Block Types: core/query
 * Description: The newest posts as cards (title, date, excerpt), from the page's own query, newest first, with pagination.
 *
 * Phase 1 step 5.10. This program is licensed under the terms of the GNU General Public
 * License v3.0.
 *
 * @package RussetLeaf
 */

?>
<!-- wp:query {"queryId":1,"query":{"inherit":true,"perPage":10,"postType":"post","order":"desc","orderBy":"date"},"layout":{"type":"default"}} -->
<div class="wp-block-query">
	<!-- wp:post-template {"layout":{"type":"default"}} -->
		<!-- wp:group {"tagName":"article","style":{"spacing":{"padding":{"top":"var:preset|spacing|40","right":"var:preset|spacing|40","bottom":"var:preset|spacing|40","left":"var:preset|spacing|40"},"margin":{"bottom":"var:preset|spacing|40"}},"border":{"color":"var:preset|color|border","width":"1px","style":"solid","radius":"0.375rem"}},"backgroundColor":"surface","layout":{"type":"default"}} -->
		<article class="wp-block-group has-border-color has-surface-background-color has-background" style="border-color:var(--wp--preset--color--border);border-style:solid;border-width:1px;border-radius:0.375rem;margin-bottom:var(--wp--preset--spacing--40);padding-top:var(--wp--preset--spacing--40);padding-right:var(--wp--preset--spacing--40);padding-bottom:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">
			<!-- wp:post-title {"level":2,"isLink":true,"fontSize":"large"} /-->

			<!-- wp:post-date /-->

			<!-- wp:post-excerpt {"moreText":"<?php echo esc_html__( 'Read the post', 'russetleaf' ); ?>","excerptLength":40} /-->
		</article>
		<!-- /wp:group -->
	<!-- /wp:post-template -->

	<!-- wp:query-pagination {"layout":{"type":"flex","justifyContent":"space-between"}} -->
		<!-- wp:query-pagination-previous {"label":"<?php echo esc_html__( 'Newer posts', 'russetleaf' ); ?>"} /-->
		<!-- wp:query-pagination-next {"label":"<?php echo esc_html__( 'Older posts', 'russetleaf' ); ?>"} /-->
	<!-- /wp:query-pagination -->

	<!-- wp:query-no-results -->
		<!-- wp:paragraph -->
		<p><?php echo esc_html__( 'No posts yet.', 'russetleaf' ); ?></p>
		<!-- /wp:paragraph -->
	<!-- /wp:query-no-results -->
</div>
<!-- /wp:query -->
