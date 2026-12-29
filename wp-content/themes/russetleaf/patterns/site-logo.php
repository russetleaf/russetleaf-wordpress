<?php
/**
 * Title: Site logo
 * Slug: russetleaf/site-logo
 * Inserter: no
 * Description: The logo, linked to the home page.
 *
 * Phase 1 step 5.10. The logo is referred to by its file, which the image build copies
 * from brand/web/ into assets/brand/, and is never inlined here: the logo is reserved and
 * not covered by this theme's license (ADR 1049). A PHP pattern, because the URL is built
 * from the theme's folder, which a block template (HTML) cannot do; not the Site Logo
 * block, which takes a media-library attachment from the database.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

?>
<!-- wp:html -->
<a class="rl-site-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home"><img src="<?php echo esc_url( get_theme_file_uri( 'assets/brand/rl-logo.svg' ) ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" width="210" height="48"></a>
<!-- /wp:html -->
