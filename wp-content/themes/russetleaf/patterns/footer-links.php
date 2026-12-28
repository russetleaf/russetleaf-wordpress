<?php
/**
 * Title: Footer links
 * Slug: russetleaf/footer-links
 * Inserter: no
 * Description: The footer's links: the documentation, the source code, the license, and the privacy notice once it is published.
 *
 * Phase 1 step 5.10. The privacy link is the place step 5.12 fills: WordPress's
 * get_the_privacy_policy_link() prints nothing until a privacy page is published and set
 * as the site's privacy policy page, which step 5.12 does.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

?>
<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between"}} -->
<div class="wp-block-group">
	<!-- wp:paragraph {"fontSize":"small"} -->
	<p class="has-small-font-size"><a href="https://docs.russetleaf.dev/"><?php echo esc_html__( 'Documentation', 'russetleaf' ); ?></a> · <a href="https://github.com/russetleaf"><?php echo esc_html__( 'Source code', 'russetleaf' ); ?></a> · <a href="https://www.gnu.org/licenses/gpl-3.0.html"><?php echo esc_html__( 'GPL v3.0', 'russetleaf' ); ?></a></p>
	<!-- /wp:paragraph -->

	<!-- wp:html -->
	<p class="rl-privacy-link has-small-font-size"><?php echo wp_kses_post( get_the_privacy_policy_link() ); ?></p>
	<!-- /wp:html -->
</div>
<!-- /wp:group -->
