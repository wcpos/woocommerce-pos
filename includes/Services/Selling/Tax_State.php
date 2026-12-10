<?php
/**
 * The tax state a pushed sale's money is judged at.
 *
 * @package WCPOS\WooCommercePOS\Services\Selling
 */

namespace WCPOS\WooCommercePOS\Services\Selling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Built once per push by Selling_Guard after the tax judgement, from the stored order and the judged forward; set by the
 * constructor only.
 */
final class Tax_State {
	/**
	 * The taxable location (get_taxable_location()).
	 *
	 * @var array
	 */
	private array $location;

	/**
	 * The tax basis.
	 *
	 * @var string
	 */
	private string $basis;

	/**
	 * Whether the sale is VAT exempt as WooCommerce reads it.
	 *
	 * @var bool
	 */
	private bool $exempt;

	/**
	 * Whether prices include tax.
	 *
	 * @var bool
	 */
	private bool $prices_include_tax;

	/**
	 * The store's price decimals.
	 *
	 * @var int
	 */
	private int $dp;

	/**
	 * Set the state once.
	 *
	 * @param array  $location           The taxable location.
	 * @param string $basis              The tax basis.
	 * @param bool   $exempt             Whether the sale is VAT exempt.
	 * @param bool   $prices_include_tax Whether prices include tax.
	 * @param int    $dp                 The store's price decimals.
	 */
	public function __construct( array $location, string $basis, bool $exempt, bool $prices_include_tax, int $dp ) {
		list( $this->location, $this->basis, $this->exempt, $this->prices_include_tax, $this->dp ) = array( $location, $basis, $exempt, $prices_include_tax, $dp );
	}

	/** The taxable location (get_taxable_location()). */
	public function location(): array {
		return $this->location;
	}

	/** The tax basis. */
	public function basis(): string {
		return $this->basis;
	}

	/** Whether the sale is VAT exempt as WooCommerce reads it. */
	public function exempt(): bool {
		return $this->exempt;
	}

	/** Whether prices include tax. */
	public function prices_include_tax(): bool {
		return $this->prices_include_tax;
	}

	/** The store's price decimals. */
	public function dp(): int {
		return $this->dp;
	}
}
