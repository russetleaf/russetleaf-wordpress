<?php
/**
 * Tests for the site-meta must-use plugin (step 5.10).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\SiteMeta;

/**
 * The icons' and the Open Graph tags.
 */
final class SiteMetaTest extends TestCase {

	private const BASE = 'https://russetleaf.dev/wp-content/themes/russetleaf/assets/brand/';

	public function test_hooks_are_added_and_wordpress_site_icon_removed(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( array( 'RussetLeaf\SiteMeta\print_head', 5, 1 ), $hooks['wp_head'][0] );
		$this->assertSame( 'RussetLeaf\SiteMeta\print_login_head', $hooks['login_head'][0][0] );
		$this->assertSame( 'RussetLeaf\SiteMeta\redirect_favicon', $hooks['do_faviconico'][0][0] );
		$removed = $GLOBALS['russetleaf_test_removed'];
		$this->assertContains( array( 'wp_site_icon', 99 ), $removed['wp_head'] );
		$this->assertContains( array( 'wp_site_icon', 99 ), $removed['login_head'] );
	}

	public function test_icon_tags_point_at_the_theme_brand_folder(): void {
		$html = SiteMeta\icon_tags( self::BASE );
		$this->assertStringContainsString( '<link rel="icon" href="' . self::BASE . 'rl-icon.svg" type="image/svg+xml">', $html );
		$this->assertStringContainsString( '<link rel="icon" href="' . self::BASE . 'rl-icon-32.png" type="image/png" sizes="32x32">', $html );
		$this->assertStringContainsString( '<link rel="icon" href="' . self::BASE . 'rl-icon-192.png" type="image/png" sizes="192x192">', $html );
		$this->assertStringContainsString( '<link rel="apple-touch-icon" href="' . self::BASE . 'rl-icon-180.png" sizes="180x180">', $html );
		$this->assertSame( 4, substr_count( $html, '<link ' ) );
	}

	public function test_a_post_is_an_article_with_the_share_image(): void {
		$html = SiteMeta\og_tags(
			array(
				'title'     => 'Backups that restore',
				'type'      => 'article',
				'url'       => 'https://russetleaf.dev/backups-that-restore/',
				'site_name' => 'RussetLeaf',
			),
			self::BASE
		);
		$this->assertStringContainsString( '<meta property="og:title" content="Backups that restore">', $html );
		$this->assertStringContainsString( '<meta property="og:type" content="article">', $html );
		$this->assertStringContainsString( '<meta property="og:url" content="https://russetleaf.dev/backups-that-restore/">', $html );
		$this->assertStringContainsString( '<meta property="og:site_name" content="RussetLeaf">', $html );
		$this->assertStringContainsString( '<meta property="og:image" content="' . self::BASE . 'rl-share-1200x630.png">', $html );
		$this->assertStringContainsString( '<meta property="og:image:width" content="1200">', $html );
		$this->assertStringContainsString( '<meta property="og:image:height" content="630">', $html );
		$this->assertStringContainsString( '<meta property="og:image:alt" content="RussetLeaf">', $html );
	}

	public function test_anything_else_is_a_website(): void {
		$html = SiteMeta\og_tags(
			array(
				'title'     => 'RussetLeaf',
				'type'      => 'page',
				'url'       => 'https://russetleaf.dev/',
				'site_name' => 'RussetLeaf',
			),
			self::BASE
		);
		$this->assertStringContainsString( '<meta property="og:type" content="website">', $html );
	}

	public function test_an_empty_url_is_left_out(): void {
		$html = SiteMeta\og_tags(
			array(
				'title'     => 'Category: Backups',
				'type'      => 'website',
				'url'       => '',
				'site_name' => 'RussetLeaf',
			),
			self::BASE
		);
		$this->assertStringNotContainsString( 'og:url', $html );
		$this->assertStringContainsString( 'og:image', $html );
	}

	public function test_values_are_escaped(): void {
		$html = SiteMeta\og_tags(
			array(
				'title'     => 'A "quoted" <title>',
				'type'      => 'article',
				'url'       => 'javascript:alert(1)',
				'site_name' => 'RussetLeaf',
			),
			self::BASE
		);
		$this->assertStringContainsString( 'content="A &quot;quoted&quot; &lt;title&gt;"', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
	}
}
