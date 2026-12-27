<?php
/**
 * Customer collection writer.
 *
 * @package WCPOS\WooCommercePOS\API\V2\Writers
 */

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Lifecycle docblocks are intentionally concise.

namespace WCPOS\WooCommercePOS\API\V2\Writers;

use WCPOS\WooCommercePOS\Services\Settings as SettingsService;
use WCPOS\WooCommercePOS\Services\Tax_Id_Writer;
use WCPOS\WooCommercePOS\Sync\Order_Write_Payload;

/** Adapts customer tax IDs and walk-in billing emails around wc/v3. */
class Customer_Writer extends Null_Writer {
	/** The wc/v3 route a customer create forwards to. */
	private const CREATE_ROUTE = '/wc/v3/customers';

	/**
	 * Forward a create with wc/v3's checkout-driven username/password requirement lifted.
	 *
	 * wc/v3 marks `username` / `password` required from the store's checkout options, so WordPress
	 * refuses them missing before WooCommerce can generate them (POS-2QW). The till never sends a
	 * password, nor a username while the POS `generate_username` setting is on. Filter scoped to this forward.
	 */
	public function forward( array $prepared, callable $forward ) {
		if ( 'POST' !== $prepared['method'] || self::CREATE_ROUTE !== $prepared['route'] ) {
			return parent::forward( $prepared, $forward );
		}
		$fields = SettingsService::instance()->generate_username_enabled() ? array( 'username', 'password' ) : array( 'password' );
		$relax  = static function ( $endpoints ) use ( $fields ) {
			foreach ( $endpoints[ self::CREATE_ROUTE ] ?? array() as $key => $handler ) {
				$methods = \is_int( $key ) ? ( $handler['methods'] ?? '' ) : '';
				$methods = \is_array( $methods ) ? $methods : explode( ',', (string) $methods );
				if ( ! \in_array( 'POST', array_map( 'strtoupper', array_map( 'trim', $methods ) ), true ) ) {
					continue;
				}
				foreach ( $fields as $field ) {
					if ( isset( $handler['args'][ $field ] ) ) {
						$endpoints[ self::CREATE_ROUTE ][ $key ]['args'][ $field ]['required'] = false;
					}
				}
			}
			return $endpoints;
		};
		add_filter( 'rest_endpoints', $relax );
		try {
			return parent::forward( $prepared, $forward );
		} finally {
			remove_filter( 'rest_endpoints', $relax );
		}
	}

	/** Prepare a customer create. */
	public function prepare_create( array $meta, array $payload, callable $validate_tax_ids ) {
		$error = $validate_tax_ids( $payload );
		return is_wp_error( $error ) ? $error : parent::prepare_create( $meta, $this->prepare_payload( $payload ), $validate_tax_ids );
	}

	/** Prepare a customer update. */
	public function prepare_update( array $meta, int $id, array $payload, callable $validate_tax_ids ) {
		$error = $validate_tax_ids( $payload );
		if ( ! is_wp_error( $error ) && is_array( $payload['tax_ids'] ?? null ) && is_array( $payload['meta_data'] ?? null ) ) {
			$payload['meta_data'] = Tax_Id_Writer::without_tax_id_rows( $payload['meta_data'], $payload['tax_ids'], ( new \WC_Customer( $id ) )->get_meta_data(), true );
		}
		return is_wp_error( $error ) ? $error : parent::prepare_update( $meta, $id, $this->prepare_payload( $payload ), $validate_tax_ids );
	}

	/** Persist customer tax IDs after create. */
	public function after_create( int $id, array $payload ): void {
		$this->write_tax_ids( $id, $payload );
	}

	/** Persist customer tax IDs after recovery. */
	public function after_recovery( int $id, array $payload ): void {
		$this->write_tax_ids( $id, $payload );
	}

	/** Persist customer tax IDs after update, naming each one left because another plugin saved it. */
	public function after_update( int $id, array $payload, array $current, array $response_data, array $context ): array {
		$refused = array();
		foreach ( $this->write_tax_ids( $id, $payload ) as $number ) {
			$refused[] = array(
				'code'    => 'wcpos_tax_id_saved_elsewhere',
				'message' => sprintf(
					/* translators: %s: the tax ID another plugin saved. */
					__( 'Another plugin saved the tax ID %s on this customer, so WCPOS left it as it is.', 'woocommerce-pos' ),
					$number
				),
				'kept'    => false,
			);
		}
		return $refused;
	}

	/** The one tax-ID write every lifecycle phase shares, returning the numbers it left; identity itself never carries tax ids. */
	private function write_tax_ids( int $id, array $payload ): array {
		if ( $id <= 0 || ! is_array( $payload['tax_ids'] ?? null ) ) {
			return array();
		}
		return ( new Tax_Id_Writer() )->write_for_user( $id, $payload['tax_ids'] )['left'];
	}

	/** Remove customer-only fields from the wc/v3 forward. */
	private function prepare_payload( array $payload ): array {
		unset( $payload['tax_ids'] );
		return ( new Order_Write_Payload() )->without_empty_billing_email( $payload );
	}
}
