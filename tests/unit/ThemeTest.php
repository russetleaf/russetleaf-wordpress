<?php
/**
 * Tests for the russetleaf theme's functions and files (step 5.10).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\Theme;

/**
 * The theme's hooks, the comment form's privacy place, and what its files must not hold.
 */
final class ThemeTest extends TestCase {

	private const THEME = __DIR__ . '/../../wp-content/themes/russetleaf';

	public function test_hooks_are_added_and_the_emoji_script_removed(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( '__return_false', $hooks['wp_navigation_should_create_fallback'][0][0] );
		$this->assertSame( 'RussetLeaf\Theme\filter_comment_form_defaults', $hooks['comment_form_defaults'][0][0] );
		$removed = $GLOBALS['russetleaf_test_removed'];
		$this->assertContains( array( 'print_emoji_detection_script', 7 ), $removed['wp_head'] );
		$this->assertContains( array( 'wp_enqueue_emoji_styles', 10 ), $removed['wp_enqueue_scripts'] );
		$this->assertContains( array( 'print_emoji_styles', 10 ), $removed['wp_print_styles'] );
	}

	public function test_the_comment_form_is_unchanged_without_a_privacy_page(): void {
		$defaults = array( 'comment_notes_after' => '<p>after</p>' );
		$this->assertSame( $defaults, Theme\comment_form_privacy( $defaults, '' ) );
	}

	public function test_the_privacy_link_goes_under_the_comment_form(): void {
		$link   = '<a class="privacy-policy-link" href="https://russetleaf.dev/privacy/">Privacy notice</a>';
		$result = Theme\comment_form_privacy( array( 'comment_notes_after' => '<p>after</p>' ), $link );
		$this->assertSame( '<p>after</p><p class="rl-comment-privacy">' . $link . '</p>', $result['comment_notes_after'] );
		$result = Theme\comment_form_privacy( array(), $link );
		$this->assertSame( '<p class="rl-comment-privacy">' . $link . '</p>', $result['comment_notes_after'] );
	}

	public function test_the_spec_templates_and_patterns_exist(): void {
		foreach ( array( 'index', 'home', 'single', 'page', 'archive', '404', 'privacy-policy' ) as $template ) {
			$this->assertFileExists( self::THEME . '/templates/' . $template . '.html' );
		}
		foreach ( array( 'hero', 'post-cards', 'about-project', 'site-logo', 'footer-links' ) as $pattern ) {
			$this->assertFileExists( self::THEME . '/patterns/' . $pattern . '.php' );
		}
	}

	public function test_the_privacy_notice_lives_only_in_the_template(): void {
		// Step 5.12, decision 6A: no post-content block, so the page's database content
		// (core's suggested text) is never shown; the privacy address is given.
		$template = (string) file_get_contents( self::THEME . '/templates/privacy-policy.html' );
		$this->assertStringNotContainsString( 'wp:post-content', $template );
		$this->assertStringContainsString( 'mailto:privacy@russetleaf.dev', $template );
		$this->assertStringNotContainsString( 'gravatar', strtolower( $template ) );
	}

	public function test_theme_json_uses_light_dark_colors_and_the_system_fonts(): void {
		$json = json_decode( (string) file_get_contents( self::THEME . '/theme.json' ), true );
		$this->assertIsArray( $json );
		$this->assertSame( 3, $json['version'] );
		foreach ( $json['settings']['color']['palette'] as $color ) {
			$this->assertMatchesRegularExpression( '/^light-dark\(#[0-9A-F]{6}, #[0-9A-F]{6}\)$/', $color['color'], $color['slug'] );
		}
		$this->assertStringContainsString( 'color-scheme:light dark', $json['styles']['css'] );
		$this->assertSame( 'system-ui, sans-serif', $json['settings']['typography']['fontFamilies'][0]['fontFamily'] );
		$this->assertArrayNotHasKey( 'fontFace', $json['settings']['typography']['fontFamilies'][0] );
	}

	/**
	 * The theme holds no SVG markup (the logo is reserved and referred to by its file), no
	 * Site Logo block (attachment-based), no navigation post reference, and nothing loaded
	 * from another host.
	 */
	public function test_the_theme_files_hold_no_logo_and_no_other_hosts_assets(): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::THEME, FilesystemIterator::SKIP_DOTS ) );
		$count = 0;
		foreach ( $files as $file ) {
			$path = (string) $file;
			if ( str_contains( $path, '/assets/brand/' ) || ! preg_match( '/\.(html|php|json|css)$/', $path ) ) {
				continue;
			}
			++$count;
			$text = (string) file_get_contents( $path );
			$this->assertStringNotContainsString( '<svg', $text, $path );
			$this->assertStringNotContainsString( 'wp:site-logo', $text, $path );
			$this->assertDoesNotMatchRegularExpression( '/wp:navigation \{[^}]*"ref"/', $text, $path );
			$this->assertDoesNotMatchRegularExpression( '/(src|href)="https?:\/\/[^"]*\.(js|css|woff2?|png|jpe?g|gif|webp|svg)"/', $text, $path );
		}
		$this->assertGreaterThan( 10, $count );
	}
}
