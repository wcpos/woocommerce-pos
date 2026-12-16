<?php
/**
 * Receipt template handler.
 *
 * @author   Paul Kilmurray <paul@kilbot.com>
 *
 * @see     http://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\Templates;

use Exception;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Closure_Print_Counter;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WCPOS\WooCommercePOS\Services\Receipt_Renderer_Factory;
use WCPOS\WooCommercePOS\Services\Template_Pdf_Service;
use WCPOS\WooCommercePOS\Templates as TemplatesManager;
use WCPOS\WooCommercePOS\Templates\Thermal\Html_Thermal_Emitter;
use WCPOS\WooCommercePOS\Templates\Thermal\Thermal_Renderer;

/**
 * Receipt class.
 */
class Receipt {
	/**
	 * The order ID.
	 *
	 * @var int
	 */
	private $order_id;

	/**
	 * Flag to track if we're rendering a template.
	 *
	 * @var bool
	 */
	private static $rendering = false;

	/**
	 * Constructor.
	 *
	 * @param int $order_id The order ID.
	 */
	public function __construct( int $order_id ) {
		$this->order_id = $order_id;

		add_filter( 'show_admin_bar', '__return_false' );
		add_action( 'wcpos_receipt_head', array( $this, 'receipt_head' ) );
		// Saved PHP templates fire the 1.x name themselves; a template is
		// merchant data, so the bridge lives on the listener side (ADR 0041).
		add_action( 'woocommerce_pos_receipt_head', array( $this, 'legacy_receipt_head' ) );
	}

	/**
	 * Re-fire `woocommerce_pos_receipt_head` (1.x) as `wcpos_receipt_head`.
	 */
	public function legacy_receipt_head(): void {
		_deprecated_hook( 'woocommerce_pos_receipt_head', '2.0.0', 'wcpos_receipt_head' );
		do_action( 'wcpos_receipt_head' );
	}

	/**
	 * Adds a script to the head of the WordPress template when the
	 * 'wcpos_receipt_head' action is triggered. The script listens for
	 * a 'message' event with a specific action ('wcpos-print-receipt') and, upon
	 * receiving such an event, triggers the browser's print functionality.
	 *
	 * Usage: Call `do_action( 'wcpos_receipt_head' );` at the desired
	 * location in your template file to include the script.
	 */
	public function receipt_head(): void {
		?>
		<script>
			window.addEventListener("message", ({data}) => {
				if (data.action && data.action === "wcpos-print-receipt") {
					window.print();
				}
			}, false);
		</script>
		<?php
	}


	/**
	 * Get the receipt template.
	 *
	 * @return void
	 */
	public function get_template(): void {
		// The POS reads this page cross-origin to preview and print it (the hosted web app), so it
		// answers every origin like the plugin's other POS-facing responses ({@see Rest_Cors},
		// {@see Init::send_headers()}). `*` admits no credentialed read: a page gated on the
		// cookie (closure documents, previews) stays unreadable to another origin.
		if ( ! headers_sent() ) {
			header( 'Access-Control-Allow-Origin: *' );
		}

		try {
			// Closure selectors are orderless; authorise them before the order-key gate.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Document access is capability checked.
			$document = sanitize_text_field( wp_unslash( $_GET['document'] ?? '' ) );
			$orderless = (bool) preg_match( '/\A(closure|xreport|handover):/', $document );
			if ( $orderless && ! current_user_can( 'access_woocommerce_pos' ) ) {
				wp_die( esc_html__( 'You do not have permission to view this receipt.', 'woocommerce-pos' ), '', array( 'response' => 403 ) );
			}
			$order = $orderless ? new \WC_Order() : wc_get_order( $this->order_id );
			$receipt_data = $orderless ? $this->resolve_document_payload( $order, 'live' ) : null;

			// Validate order key for security. Missing orders share the permission
			// message and status so unauthenticated requests cannot enumerate order IDs.
			$order_key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			if ( ! $orderless && ( ! $order || empty( $order_key ) || ! hash_equals( $order->get_order_key(), $order_key ) ) ) {
				wp_die( esc_html__( 'You do not have permission to view this receipt.', 'woocommerce-pos' ), '', array( 'response' => 403 ) );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$is_preview = isset( $_GET['wcpos_preview_template'] ) && current_user_can( 'manage_woocommerce_pos' );
			$receipt_data = $receipt_data ?? $this->resolve_document_payload( $order, $is_preview ? 'preview' : 'live' );

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$format = isset( $_GET['format'] ) ? sanitize_text_field( wp_unslash( $_GET['format'] ) ) : '';
			if ( 'pdf' === $format ) {
				$this->render_pdf( $order, $receipt_data, $is_preview );
			}

			/*
			 * Fires before rendering the receipt template.
			 *
			 * @param int             $order_id Order ID.
			 * @param WC_Abstract_Order $order   Order object.
			 *
			 * @since 1.8.0
			 *
			 * @hook wcpos_before_template_render
			 */
			do_action( 'wcpos_before_template_render', $this->order_id, $order );
			do_action_deprecated( 'woocommerce_pos_before_template_render', array( $this->order_id, $order ), '2.0.0', 'wcpos_before_template_render' );

			/**
			 * Check for custom template first.
			 */
			$document_type   = ! empty( $receipt_data['fiscal']['is_closure_document'] ) ? 'closure' : 'receipt';
			$custom_template = $this->get_custom_template( $document_type );
			if ( null === $custom_template && 'closure' === $document_type ) {
				// The fallback below is the legacy SALE receipt: for a closure it would print an empty sale
				// and, on a print intent, count the closure as printed. Refuse as the PDF branch does.
				wp_die( esc_html__( 'No closure template is enabled.', 'woocommerce-pos' ), '', array( 'response' => 404 ) );
			}
			$receipt_data    = $receipt_data ?? $this->get_receipt_data( $order, $is_preview ? 'preview' : 'live' );

			// Start output buffering and register shutdown handler for fatal errors.
			self::$rendering = true;
			register_shutdown_function( array( __CLASS__, 'handle_shutdown' ) );
			ob_start();

			$render = function ( array $receipt_data ) use ( $custom_template, $order ): string {
				ob_start();
				try {
					if ( $custom_template ) {
						$this->render_custom_template( $custom_template, $order, $receipt_data );
					} else {
						include $this->get_template_path( 'receipt.php' );
					}
					return ob_get_contents();
				} finally {
					ob_end_clean();
				}
			};
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated document render intent.
			$counting = ! $is_preview && 'print' === sanitize_text_field( wp_unslash( $_GET['intent'] ?? '' ) ) && 'closure' === ( $receipt_data['fiscal']['document_type'] ?? '' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template renderer owns escaping.
			echo $counting ? ( new Closure_Print_Counter() )->count_after( $receipt_data, $render ) : $render( $receipt_data );

			// If we got here, template rendered successfully.
			self::$rendering = false;
			ob_end_flush();

			/*
			 * Fires after rendering the receipt template.
			 *
			 * @param int             $order_id Order ID.
			 * @param WC_Abstract_Order $order   Order object.
			 *
			 * @since 1.8.0
			 *
			 * @hook wcpos_after_template_render
			 */
			do_action( 'wcpos_after_template_render', $this->order_id, $order );
			do_action_deprecated( 'woocommerce_pos_after_template_render', array( $this->order_id, $order ), '2.0.0', 'wcpos_after_template_render' );

			exit;
		} catch ( Exception $e ) {
			self::$rendering = false;
			if ( ob_get_level() ) {
				ob_end_clean();
			}
			wc_print_notice( $e->getMessage(), 'error' );
		}
	}

	/**
	 * Render and serve a custom receipt template as a PDF download.
	 *
	 * @param \WC_Abstract_Order $order        Order object.
	 * @param array|null         $receipt_data Optional frozen document payload.
	 * @param bool               $is_preview   Whether this is a template preview.
	 *
	 * @return void
	 */
	private function render_pdf( \WC_Abstract_Order $order, ?array $receipt_data, bool $is_preview = false ): void {
		/*
		 * Filters the receipt template used for storefront PDF downloads.
		 *
		 * Receives the same template array resolved for the HTML receipt surface
		 * (including the wcpos_active_receipt_template filter and the
		 * ?template= query param), so both surfaces stay in sync by default.
		 *
		 * @param null|array        $template Resolved template data or null.
		 * @param WC_Abstract_Order $order    Order object.
		 *
		 * @returns null|array Template data or null.
		 *
		 * @since 1.9.11
		 *
		 * @hook wcpos_storefront_receipt_template
		 */
		$template = apply_filters( 'wcpos_storefront_receipt_template', $this->get_custom_template( ! empty( $receipt_data['fiscal']['is_closure_document'] ) ? 'closure' : 'receipt' ), $order );
		$template = apply_filters_deprecated( 'woocommerce_pos_storefront_receipt_template', array( $template, $order ), '2.0.0', 'wcpos_storefront_receipt_template' );
		if ( ! \is_array( $template ) || empty( $template ) ) {
			wp_die(
				esc_html__( 'No receipt template is configured.', 'woocommerce-pos' ),
				'',
				array( 'response' => 404 )
			);
		}

		/*
		 * Filters prepared document data passed to the storefront PDF service.
		 *
		 * @param array|null        $receipt_data Frozen payload, or null to build sale data.
		 * @param WC_Abstract_Order $order        Order object.
		 * @returns array|null Prepared receipt data.
		 * @hook wcpos_receipt_pdf_data
		 */
		$receipt_data = apply_filters( 'wcpos_receipt_pdf_data', $receipt_data, $order );
		$receipt_data = apply_filters_deprecated( 'woocommerce_pos_receipt_pdf_data', array( $receipt_data, $order ), '2.0.0', 'wcpos_receipt_pdf_data' );

		try {
			$render = static function ( $data ) use ( $template, $order ): string {
				return ( new Template_Pdf_Service() )->render( $template, $order, $data );
			};
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated document render intent.
			$counting = ! $is_preview && 'print' === sanitize_text_field( wp_unslash( $_GET['intent'] ?? '' ) ) && 'closure' === ( $receipt_data['fiscal']['document_type'] ?? '' );
			$pdf = $counting ? ( new Closure_Print_Counter() )->count_after( $receipt_data, $render ) : $render( $receipt_data );
		} catch ( \Throwable $e ) {
			Logger::log( sprintf( 'Storefront receipt PDF render failed for order %d: %s', $order->get_id(), $e->getMessage() ) );
			wp_die(
				esc_html__( 'Could not generate the receipt PDF.', 'woocommerce-pos' ),
				'',
				array( 'response' => 500 )
			);
		}
		if ( '' === $pdf ) {
			Logger::log( sprintf( 'Storefront receipt PDF render failed for order %d: renderer returned no data.', $order->get_id() ) );
			wp_die(
				esc_html__( 'Could not generate the receipt PDF.', 'woocommerce-pos' ),
				'',
				array( 'response' => 500 )
			);
		}

		// Discard any open output buffers (e.g. zlib compression) so the
		// Content-Length header matches the bytes actually sent.
		while ( ob_get_level() ) {
			if ( ! ob_end_clean() ) {
				wp_die(
					esc_html__( 'Could not generate the receipt PDF.', 'woocommerce-pos' ),
					'',
					array( 'response' => 500 )
				);
			}
		}

		$order_number = sanitize_file_name( (string) $order->get_order_number() );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="receipt-' . $order_number . '.pdf"' );

		// A remaining (non-removable) output buffer may transform the body on
		// flush, e.g. ob_gzhandler, making the raw PDF byte count wrong. Only
		// declare Content-Length when the output stream is unbuffered; browsers
		// fall back to reading until the response ends.
		if ( 0 === ob_get_level() ) {
			header( 'Content-Length: ' . \strlen( $pdf ) );
		}
		header( 'Cache-Control: no-store' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $pdf;
		exit;
	}

	/**
	 * Render a custom template for the browser print surface.
	 *
	 * This route serves the HTML the POS prints via window.print(); PDFs render
	 * through Template_Pdf_Service and never pass here. Logicless output is
	 * wrapped with a print-only grayscale filter so physical printouts stay
	 * black-and-white while on-screen and PDF output keep their colour. Browsers
	 * that ignore the filter still print acceptably because template colours are
	 * print-safe (dark accent ink, near-white fills). Legacy PHP templates emit a
	 * full HTML document and own their print styling, so they render untouched.
	 *
	 * @param array              $custom_template Template metadata/content.
	 * @param \WC_Abstract_Order $order           Order object.
	 * @param array              $receipt_data    Canonical receipt payload.
	 */
	private function render_custom_template( array $custom_template, \WC_Abstract_Order $order, array $receipt_data ): void {
		$template_engine = $this->get_template_engine( $custom_template );
		if ( 'thermal' === $template_engine ) {
			$ast          = ( new Thermal_Renderer() )->build_ast( $custom_template, $order, $receipt_data );
			$thermal_html = ( new Html_Thermal_Emitter() )->emit( $ast );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The emitter escapes every dynamic value.
			echo $thermal_html;

			return;
		}

		$renderer = ( new Receipt_Renderer_Factory() )->create( $template_engine );

		if ( 'logicless' !== $template_engine ) {
			$renderer->render( $custom_template, $order, $receipt_data );

			return;
		}

		echo '<style>@media print { .wcpos-receipt-print-root { -webkit-filter: grayscale(1); filter: grayscale(1); } }</style>';
		echo '<div class="wcpos-receipt-print-root">';
		$renderer->render( $custom_template, $order, $receipt_data );
		echo '</div>';
	}

	/**
	 * Get template engine type from metadata.
	 *
	 * @param array $template Template metadata.
	 *
	 * @return string
	 */
	private function get_template_engine( array $template ): string {
		$engine = isset( $template['engine'] ) ? sanitize_text_field( $template['engine'] ) : 'legacy-php';

		return in_array( $engine, array( 'logicless', 'thermal', 'legacy-php' ), true ) ? $engine : 'legacy-php';
	}

	/**
	 * Shutdown handler to catch fatal errors during template rendering.
	 *
	 * @return void
	 */
	public static function handle_shutdown(): void {
		if ( ! self::$rendering ) {
			return;
		}

		$error = error_get_last();

		// Check if there was a fatal error.
		if ( $error && \in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
			// Clean any partial output.
			if ( ob_get_level() ) {
				ob_end_clean();
			}

			// Display a user-friendly error page.
			self::display_error_page( $error );
		}
	}

	/**
	 * Display a user-friendly error page.
	 *
	 * @param array $error Error details from error_get_last().
	 *
	 * @return void
	 */
	private static function display_error_page( array $error ): void {
		$error_type = self::get_error_type_name( $error['type'] );

		// Only show detailed error info to administrators.
		$show_details = current_user_can( 'manage_options' ) || ( \defined( 'WP_DEBUG' ) && WP_DEBUG );

		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php /* translators: Short WCPOS UI label; keep concise. */ esc_html_e( 'Receipt Error', 'woocommerce-pos' ); ?></title>
			<style>
				* { box-sizing: border-box; margin: 0; padding: 0; }
				body {
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
					background: #f0f0f1;
					color: #1d2327;
					padding: 20px;
					line-height: 1.6;
				}
				.error-container {
					max-width: 600px;
					margin: 40px auto;
					background: #fff;
					border-left: 4px solid #d63638;
					box-shadow: 0 1px 1px rgba(0,0,0,.04);
					padding: 24px;
				}
				h1 {
					color: #d63638;
					font-size: 1.3em;
					margin-bottom: 16px;
					display: flex;
					align-items: center;
					gap: 10px;
				}
				h1::before {
					content: "⚠️";
				}
				p { margin-bottom: 12px; }
				.error-details {
					background: #f6f7f7;
					border: 1px solid #dcdcde;
					padding: 16px;
					margin-top: 16px;
					font-family: Consolas, Monaco, monospace;
					font-size: 13px;
					overflow-x: auto;
					word-break: break-word;
				}
				.error-details strong { color: #d63638; }
				.suggestions {
					margin-top: 20px;
					padding: 16px;
					background: #fcf9e8;
					border: 1px solid #dba617;
				}
				.suggestions h2 {
					font-size: 1em;
					margin-bottom: 10px;
				}
				.suggestions ul {
					margin-left: 20px;
				}
				.suggestions li {
					margin-bottom: 6px;
				}
			</style>
		</head>
		<body>
			<div class="error-container">
				<h1><?php /* translators: Short WCPOS UI label; keep concise. */ esc_html_e( 'Receipt Template Error', 'woocommerce-pos' ); ?></h1>
				<p><?php esc_html_e( 'There was a problem rendering the receipt template. This is usually caused by a syntax error or undefined variable in the template code.', 'woocommerce-pos' ); ?></p>

				<?php if ( $show_details ) { ?>
					<div class="error-details">
						<strong><?php echo esc_html( $error_type ); ?>:</strong><br>
						<?php echo esc_html( $error['message'] ); ?><br><br>
						<strong><?php /* translators: Short WCPOS UI label; keep concise. */ esc_html_e( 'File:', 'woocommerce-pos' ); ?></strong> <?php echo esc_html( $error['file'] ); ?><br>
						<strong><?php /* translators: Short WCPOS UI label; keep concise. */ esc_html_e( 'Line:', 'woocommerce-pos' ); ?></strong> <?php echo esc_html( $error['line'] ); ?>
					</div>

					<div class="suggestions">
						<h2><?php /* translators: Short WCPOS UI label; keep concise. */ esc_html_e( 'Suggestions:', 'woocommerce-pos' ); ?></h2>
						<ul>
							<li><?php /* translators: Help text shown on the receipt template fatal error page. */ esc_html_e( 'Check the template file for syntax errors (missing semicolons, brackets, etc.)', 'woocommerce-pos' ); ?></li>
							<li><?php /* translators: Help text shown on the receipt template fatal error page. */ esc_html_e( 'Ensure all variables used in the template are defined', 'woocommerce-pos' ); ?></li>
							<li><?php esc_html_e( 'Verify that any custom functions or classes exist', 'woocommerce-pos' ); ?></li>
							<li><?php esc_html_e( 'Try resetting to the default receipt template', 'woocommerce-pos' ); ?></li>
						</ul>
					</div>
				<?php } else { ?>
					<p><?php esc_html_e( 'Please contact the site administrator for assistance.', 'woocommerce-pos' ); ?></p>
				<?php } ?>
			</div>
		</body>
		</html>
		<?php
	}

	/**
	 * Get human-readable error type name.
	 *
	 * @param int $type Error type constant.
	 *
	 * @return string Human-readable error type.
	 */
	private static function get_error_type_name( int $type ): string {
		$types = array(
			E_ERROR         => 'Fatal Error',
			E_PARSE         => 'Parse Error',
			E_CORE_ERROR    => 'Core Error',
			E_COMPILE_ERROR => 'Compile Error',
		);

		return $types[ $type ] ?? 'Error';
	}

	/**
	 * Get the template path.
	 *
	 * @param string $file_name The template file name.
	 *
	 * @return null|mixed
	 */
	private function get_template_path( string $file_name ) {
		/*
		 * Filters the path to the receipt template file.
		 *
		 * @param {string} $path Full server path to the template file.
		 *
		 * @returns {string} $path Full server path to the template file.
		 *
		 * @since 1.0.0
		 *
		 * @hook wcpos_print_receipt_path
		 */
		$filtered = apply_filters( 'wcpos_print_receipt_path', wcpos_locate_template( $file_name ) );
		return apply_filters_deprecated( 'woocommerce_pos_print_receipt_path', array( $filtered ), '2.0.0', 'wcpos_print_receipt_path' );
	}

	/**
	 * Resolve a requested document before dispatching HTML or PDF rendering.
	 *
	 * @param \WC_Abstract_Order $order Order object.
	 * @param string             $mode  Receipt mode.
	 * @return array|null Frozen payload, or null when no document applies.
	 */
	private function resolve_document_payload( \WC_Abstract_Order $order, string $mode ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$query_mode = isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : '';
		// Preview remains sample/live data, never a frozen refund document.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['document'] ) && ( preg_match( '/\A(closure|xreport|handover):/', sanitize_text_field( wp_unslash( $_GET['document'] ) ) ) || ( 'preview' !== $mode && 'preview' !== $query_mode ) ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$document = sanitize_text_field( wp_unslash( $_GET['document'] ) );
			$payload = ( new Fiscal_Record_Store() )->resolve_document( $order->get_id(), $document );
			if ( is_wp_error( $payload ) ) {
				wp_die( esc_html( $payload->get_error_message() ), '', array( 'response' => (int) ( $payload->get_error_data()['status'] ?? 404 ) ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cash capability protects the audit write.
			if ( 'closure' === ( $payload['fiscal']['document_type'] ?? '' ) && 'print' === sanitize_text_field( wp_unslash( $_GET['intent'] ?? '' ) ) && ! current_user_can( 'manage_woocommerce_pos_cash' ) ) {
				wp_die( esc_html__( 'The closure request could not be completed.', 'woocommerce-pos' ), '', array( 'response' => 403 ) );
			}
			return $payload;
		}
		return null;
	}

	/**
	 * Get receipt data payload for the selected mode.
	 *
	 * @param \WC_Abstract_Order $order Order object.
	 * @param string             $mode  Receipt mode.
	 *
	 * @return array
	 */
	private function get_receipt_data( \WC_Abstract_Order $order, string $mode ): array {
		$mode = 'fiscal' === $mode ? 'live' : $mode;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$store_id  = 'preview' === $mode && isset( $_GET['store_id'] ) ? (int) $_GET['store_id'] : 0;
		$pos_store = $store_id > 0 ? wcpos_get_store( $store_id ) : null;
		if ( $store_id > 0 && ! \is_object( $pos_store ) ) {
			$pos_store = null;
		}

		return ( new Receipt_Data_Builder() )->build( $order, $mode, $pos_store );
	}

	/**
	 * Get the active custom receipt template.
	 *
	 * @param string $type Document template type.
	 * @return null|array Custom template data or null if not found.
	 */
	private function get_custom_template( string $type = 'receipt' ): ?array {
		/**
		 * Filters the active receipt template.
		 *
		 * @param null|array $template Active template data or null.
		 *
		 * @returns array|null Active template data or null.
		 *
		 * @since 1.8.0
		 *
		 * @hook wcpos_active_receipt_template
		 */
		$template = null;
		if ( 'receipt' === $type ) {
			$template = apply_filters( 'wcpos_active_receipt_template', null );
			$template = apply_filters_deprecated( 'woocommerce_pos_active_receipt_template', array( $template ), '2.0.0', 'wcpos_active_receipt_template' );
		}

		if ( $template ) {
			return $template;
		}

		// Check for preview template parameter (used in admin preview).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['wcpos_preview_template'] ) && current_user_can( 'manage_woocommerce_pos' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$preview_id = sanitize_text_field( wp_unslash( $_GET['wcpos_preview_template'] ) );

			return TemplatesManager::find_template_or_gallery( $preview_id, $type );
		}

		// Check for template selection parameter (used by POS app to switch templates).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['template'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$template_id = sanitize_text_field( wp_unslash( $_GET['template'] ) );

			$template = is_numeric( $template_id ) && 'publish' !== get_post_status( (int) $template_id )
				? null
				: TemplatesManager::find_template_or_gallery( $template_id, $type );

			// Only allow published receipt templates.
			if ( $template && ( $template['type'] ?? '' ) === $type ) {
				return $template;
			}
		}

		// Get active receipt template (can be virtual or from database).
		return TemplatesManager::get_active_template( $type );
	}
}
