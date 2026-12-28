<?php
/**
 * Tests for the POS frontend bootstrap.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests\Templates;

use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Templates\Frontend;
use WP_UnitTestCase;
use WPDieException;

/**
 * Class Test_Frontend
 */
class Test_Frontend extends WP_UnitTestCase {
	/** The browser POS receives the same tax ID keys as discovery. */
	public function test_footer_inline_site_includes_published_tax_id_meta_keys(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		wp_set_current_user( self::factory()->user->create() );
		set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_billing_eu_vat_number' ) );
		$vars    = null;
		$capture = static function ( $value ) use ( &$vars ) {
			$vars = $value;
			return $value;
		};
		add_filter( 'wcpos_inline_vars', $capture );
		ob_start();
		try {
			// Act.
			( new Frontend() )->footer();

			// Assert.
			$this->assertSame( Tax_Id_Detector::published_meta_keys(), $vars['site']['tax_id_meta_keys'] );
		} finally {
			ob_end_clean();
			remove_filter( 'wcpos_inline_vars', $capture );
			delete_transient( 'wcpos_tax_id_order_scan' );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * The web-bundle lane note uses a block comment for its aligned list.
	 */
	public function test_web_bundle_lane_note_uses_block_comment(): void {
		$source   = (string) file_get_contents( \WCPOS\WooCommercePOS\PLUGIN_PATH . 'includes/Templates/Frontend.php' );
		$expected = implode(
			"\n",
			array(
				"\t\t/*",
				"\t\t * One jsDelivr ref per lane, named after the lane (owner ruling, 2026-09-04):",
				"\t\t *   released lane → `@<major.minor>` (this default; the tag is cut at release)",
				"\t\t *   next lane     → `@next` — the `next` BRANCH of wcpos/web-bundle IS the dev",
				"\t\t *                   lane's tag. There is no versioned/prerelease tag for `next`.",
				"\t\t *                   dev-next sets WCPOS_WEB_BUNDLE_REF=next to load it.",
				"\t\t */",
			)
		);

		$this->assertStringContainsString( $expected, $source );
	}

	/**
	 * A released version maps to the lane's `@<major.minor>` jsDelivr range.
	 */
	public function test_cdn_ref_released_version_uses_major_minor_lane(): void {
		$this->assertSame( '1.11', Frontend::cdn_ref( '1.11.9' ) );
		$this->assertSame( '2.0', Frontend::cdn_ref( '2.0.0' ) );
	}

	/**
	 * A prerelease version pins the exact tag: jsDelivr's `@2.0` is a semver
	 * range that matches no prerelease tag, so it 404s until `2.0.0` is cut.
	 */
	public function test_cdn_ref_prerelease_version_pins_the_exact_tag(): void {
		$this->assertSame( '2.0.0-beta.2', Frontend::cdn_ref( '2.0.0-beta.2' ) );
		$this->assertSame( '2.1.0-rc.1', Frontend::cdn_ref( '2.1.0-rc.1' ) );
	}

	/**
	 * With no argument the ref is derived from the running plugin version.
	 */
	public function test_cdn_ref_defaults_to_the_plugin_version(): void {
		$this->assertSame( Frontend::cdn_ref( \WCPOS\WooCommercePOS\VERSION ), Frontend::cdn_ref() );
	}

	/**
	 * The `next` web-bundle override still wins over any version.
	 */
	public function test_cdn_ref_next_override_wins_over_prerelease_version(): void {
		$previous                     = $_ENV['WCPOS_WEB_BUNDLE_REF'] ?? null;
		$_ENV['WCPOS_WEB_BUNDLE_REF'] = 'next';
		try {
			$this->assertSame( 'next', Frontend::cdn_ref( '2.0.0-beta.2' ) );
		} finally {
			if ( null === $previous ) {
				unset( $_ENV['WCPOS_WEB_BUNDLE_REF'] );
			} else {
				$_ENV['WCPOS_WEB_BUNDLE_REF'] = $previous;
			}
		}
	}

	/**
	 * The manifest and worker cache keys include both SQLite assets.
	 */
	public function test_manifest_and_worker_cache_keys_match_sqlite_asset_hashes(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		ob_start();
		( new Frontend() )->footer();
		$output = (string) ob_get_clean();
		$hash   = hash(
			'sha256',
			hash_file( 'sha256', \WCPOS\WooCommercePOS\PLUGIN_PATH . 'assets/js/sqlite.worker.js' ) .
			hash_file( 'sha256', \WCPOS\WooCommercePOS\PLUGIN_PATH . 'assets/js/sqlite3.wasm' )
		);

		$this->assertStringContainsString( '/metadata.json?v=' . $hash, $output );
		$this->assertStringContainsString( "var opfsWorker = '" . \WCPOS\WooCommercePOS\PLUGIN_URL . 'assets/js/sqlite.worker.js?ver=' . $hash . "';", $output );
	}

	/**
	 * The frontend refuses a multi-role user missing the cashier capability.
	 */
	public function test_get_template_two_role_user_missing_publish_shop_orders_dies_with_capability_message(): void {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'frontend-denied-user',
				'user_pass'  => 'test-password',
				'role'       => 'customer',
			)
		);
		$user    = wp_set_current_user( $user_id );
		$user->add_role( 'administrator' );
		$user->add_cap( 'publish_shop_orders', false );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact test environment for cleanup.
		$https            = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		$handler          = static function () {
			return static function ( $message, $title, $args ) {
				self::assertSame( 403, $args['response'] );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Capture wp_die output for assertions, not rendering.
				throw new WPDieException( $message );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		// The template ends in exit; on code without the gate this test would
		// otherwise end the whole PHPUnit run with a success status. Fail loudly
		// instead if execution ever passes the gate.
		$past_gate = static function () {
			throw new \RuntimeException( 'Frontend gate let a user without publish_shop_orders through.' );
		};
		add_action( 'wcpos_frontend_template_redirect', $past_gate );
		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'publish_shop_orders' );

		try {
			( new Frontend() )->get_template();
		} finally {
			remove_action( 'wcpos_frontend_template_redirect', $past_gate );
			remove_filter( 'wp_die_handler', $handler );
			wp_set_current_user( 0 );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}
	}

	/**
	 * A session that cannot be minted still renders the page, with empty credentials and no token.
	 */
	public function test_get_template_mint_failure_renders_empty_credentials_without_tokens(): void {
		// Arrange: an administrator with no bearer; a refresh token expired at signing fails validation.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact test environment for cleanup.
		$https            = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		$expired          = static function ( $token ) {
			$token        = (array) $token;
			$token['exp'] = time() - HOUR_IN_SECONDS;

			return $token;
		};
		$no_http          = static function () {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		};
		$stop             = static function () {
			throw new \RuntimeException( 'wcpos_footer reached' );
		};
		add_filter( 'wcpos_jwt_refresh_token_before_sign', $expired );
		add_filter( 'pre_http_request', $no_http );
		add_action( 'wcpos_footer', $stop, 99 );
		$level = ob_get_level();
		ob_start();

		// Act.
		try {
			( new Frontend() )->get_template();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wcpos_footer reached', $e->getMessage() );
		} finally {
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush();
			}
			$output = (string) ob_get_clean();
			remove_action( 'wcpos_footer', $stop, 99 );
			remove_filter( 'pre_http_request', $no_http );
			remove_filter( 'wcpos_jwt_refresh_token_before_sign', $expired );
			wp_set_current_user( 0 );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}

		// Assert.
		$this->assertStringContainsString( 'var initialProps = ', $output );
		$this->assertStringContainsString( '"wp_credentials":[]', $output );
		foreach ( array( 'access_token', 'refresh_token', 'eyJ' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $output );
		}
	}
}
