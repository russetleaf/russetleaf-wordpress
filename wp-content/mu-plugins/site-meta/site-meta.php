<?php
/**
 * Site meta: the icons' <link> tags and the Open Graph tags, from the active theme's
 * assets/brand/ folder (Phase 1 step 5.10).
 *
 * - Icons: the SVG icon, 32 and 192 pixel PNGs and the 180 pixel Apple touch icon, from
 *   the files the image build copies from brand/web/ into the theme, so the site needs no
 *   media-library site icon in the database. WordPress's own wp_site_icon() is removed,
 *   so a site icon chosen in the settings is never printed beside them; /favicon.ico,
 *   which WordPress answers itself (do_favicon), redirects to the theme's favicon.ico
 *   (PNG and .ico fallbacks, since SVG icons need Safari 26 or later).
 * - Open Graph (WordPress prints none): og:title, og:type ("article" for a post,
 *   "website" otherwise), og:url, og:site_name, and og:image with its width, height and
 *   alt text: the 1200 by 630 share image.
 *
 * The logo and icons are reserved (ADR 1049): this plugin refers to their files and
 * never contains them.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\SiteMeta;

defined( 'ABSPATH' ) || exit;

// The brand files' folder in the theme, and their names (brand/README.md).
const BRAND_PATH  = 'assets/brand/';
const SHARE_IMAGE = 'rl-share-1200x630.png';
const SHARE_W     = 1200;
const SHARE_H     = 630;

/**
 * The icons' <link> tags.
 *
 * @param string $base The brand folder's URL, ending in a slash.
 * @return string
 */
function icon_tags( string $base ): string {
	$tags = array(
		array( 'icon', 'rl-icon.svg', 'image/svg+xml', '' ),
		array( 'icon', 'rl-icon-32.png', 'image/png', '32x32' ),
		array( 'icon', 'rl-icon-192.png', 'image/png', '192x192' ),
		array( 'apple-touch-icon', 'rl-icon-180.png', '', '180x180' ),
	);
	$html = '';
	foreach ( $tags as list( $rel, $file, $type, $sizes ) ) {
		$html .= '<link rel="' . esc_attr( $rel ) . '" href="' . esc_url( $base . $file ) . '"'
			. ( '' !== $type ? ' type="' . esc_attr( $type ) . '"' : '' )
			. ( '' !== $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : '' )
			. ">\n";
	}
	return $html;
}

/**
 * The Open Graph tags.
 *
 * @param array{title: string, type: string, url: string, site_name: string} $page The page's title, type, URL and the site's name.
 * @param string                                                             $base The brand folder's URL, ending in a slash.
 * @return string
 */
function og_tags( array $page, string $base ): string {
	$properties = array(
		'og:title'        => $page['title'],
		'og:type'         => 'article' === $page['type'] ? 'article' : 'website',
		'og:url'          => $page['url'],
		'og:site_name'    => $page['site_name'],
		'og:image'        => $base . SHARE_IMAGE,
		'og:image:width'  => (string) SHARE_W,
		'og:image:height' => (string) SHARE_H,
		'og:image:alt'    => $page['site_name'],
	);
	$html       = '';
	foreach ( $properties as $property => $content ) {
		if ( '' === $content ) {
			continue;
		}
		$value = in_array( $property, array( 'og:url', 'og:image' ), true ) ? esc_url( $content ) : esc_attr( $content );
		$html .= '<meta property="' . esc_attr( $property ) . '" content="' . $value . "\">\n";
	}
	return $html;
}

/**
 * The brand folder's URL in the active theme.
 *
 * @return string
 */
function brand_url(): string {
	return trailingslashit( get_theme_file_uri( BRAND_PATH ) );
}

/**
 * The current page's title, type, URL and the site's name.
 *
 * @return array{title: string, type: string, url: string, site_name: string}
 */
function current_page(): array {
	$singular = is_singular();
	$url      = $singular ? (string) wp_get_canonical_url() : '';
	if ( '' === $url ) {
		$url = is_front_page() || is_home() ? home_url( '/' ) : '';
	}
	return array(
		'title'     => $singular ? (string) single_post_title( '', false ) : wp_get_document_title(),
		'type'      => is_singular( 'post' ) ? 'article' : 'website',
		'url'       => $url,
		'site_name' => (string) get_bloginfo( 'name' ),
	);
}

/**
 * The wp_head action: prints the icons' and the Open Graph tags.
 */
function print_head(): void {
	$base = brand_url();
	// Built from escaped parts in icon_tags() and og_tags().
	echo icon_tags( $base ) . og_tags( current_page(), $base ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * The login_head action: prints the icons' tags on the sign-in page.
 */
function print_login_head(): void {
	// Built from escaped parts in icon_tags().
	echo icon_tags( brand_url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * The do_faviconico action: /favicon.ico redirects to the theme's favicon.ico instead of
 * WordPress's default image.
 */
function redirect_favicon(): void {
	wp_safe_redirect( brand_url() . 'favicon.ico', 302, 'RussetLeaf' );
	exit;
}

/**
 * Adds the hooks.
 */
function register(): void {
	remove_action( 'wp_head', 'wp_site_icon', 99 );
	remove_action( 'login_head', 'wp_site_icon', 99 );
	add_action( 'wp_head', __NAMESPACE__ . '\print_head', 5 );
	add_action( 'login_head', __NAMESPACE__ . '\print_login_head' );
	add_action( 'do_faviconico', __NAMESPACE__ . '\redirect_favicon' );
}

register();
