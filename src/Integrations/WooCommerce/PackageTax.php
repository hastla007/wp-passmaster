<?php
/**
 * WooCommerce tax of package products with mixed VAT rates (package follow-up 6).
 *
 * WooCommerce taxes a cart line with the tax class of its product. A Pass Captain package (Sales\Packages)
 * may combine components with different rates (e.g. 19 % admission, 7 % parking); the Pass Captain order
 * splits the package price by the components' list prices and taxes each share with the component's
 * own rate. Interim rule until the tax review decides (owner decision 07.12.2026, "Steuerprüfung"): the
 * WooCommerce line of a package product is taxed the same way – the line amount is split in proportion to
 * the components' single prices and each share carries the WooCommerce rate(s) of the component's rate.
 *
 * How:
 * - Each component's rate (Tax\Profiles::resolve(), channel woocommerce: normally the ticket type's rate)
 *   is mapped to the WooCommerce tax class whose base rates add up to it (the product's own class first,
 *   then the standard class, then the other classes). A component with 0 % carries no rate.
 * - The component rates at the customer's location are blended into one rate list for the line
 *   (blend()): rate × share factor, where the factor is the component's share of the line's net amount.
 *   WooCommerce's own calculation (inclusive or exclusive prices) then yields per rate exactly the tax
 *   of the component shares, up to WooCommerce's rounding; the Pass Captain order splits the line amount
 *   again to the minor unit (Sales\Packages::allocate()) and taxes each component line itself.
 * - Applied to the line totals (`woocommerce_calculate_item_totals_taxes`), to the line subtotals after
 *   the calculation (`woocommerce_after_calculate_totals`; WooCommerce has no filter there) and to the
 *   recalculation of an order in the admin (`woocommerce_order_item_after_calculate_taxes`).
 * - Nothing changes when a component rate matches no WooCommerce tax class, a matched class has a
 *   compound rate, taxes are off, the product is not taxable or the customer has no rates (e.g. VAT
 *   exempt): the line then keeps WooCommerce's own tax of the product's class.
 * Limitation: with prices entered including tax and a customer outside the shop's base location,
 * WooCommerce first adjusts the line price with the product's own class; the split applies to that price.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class PackageTax {
	/** Per-request cache: package type id => components (see parts()) or null. */
	private static $parts = array();

	/** Registers the hooks (called from OrderAdapter::register()). */
	public static function register() {
		add_filter( 'woocommerce_calculate_item_totals_taxes', array( __CLASS__, 'item_totals_taxes' ), 20, 2 );
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'fix_subtotals' ), 20, 1 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( __CLASS__, 'order_item_taxes' ), 20, 2 );
	}

	/** Forgets the request cache. */
	public static function flush_cache() {
		self::$parts = array();
	}

	/**
	 * Components of a package type for the tax split: weight (list price × units per package; units when
	 * no component has a price) and VAT rate in basis points. Null when the type is no package.
	 *
	 * @param int $type_id Ticket type id.
	 * @return list<array{ticket_type_id:int, weight:int, rate_bp:int}>|null
	 */
	public static function parts( $type_id ) {
		$type_id = absint( $type_id );
		if ( array_key_exists( $type_id, self::$parts ) ) {
			return self::$parts[ $type_id ];
		}
		self::$parts[ $type_id ] = null;
		if ( ! $type_id || ! \PassCaptain\Sales\Packages::ready() ) {
			return null;
		}
		global $wpdb;
		$p = $wpdb->prefix;
		$package = $wpdb->get_row( $wpdb->prepare( 'SELECT ticket_type_id,kind,components FROM %i WHERE ticket_type_id=%d', $p . 'wpcap_ticket_types', $type_id ) );
		if ( ! $package || ! \PassCaptain\Sales\Packages::is_package( $package ) ) {
			return null;
		}
		$components = \PassCaptain\Sales\Packages::components( $package );
		if ( ! $components ) {
			return null;
		}
		$rows = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id IN (" . implode( ',', array_map( 'intval', array_keys( $components ) ) ) . ')' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list; SELECT *: Tax\Profiles reads the tax columns.
			$rows[ (int) $row->ticket_type_id ] = $row;
		}
		$priced = false;
		foreach ( $components as $id => $qty ) {
			if ( isset( $rows[ $id ] ) && (int) $rows[ $id ]->price_minor > 0 ) {
				$priced = true;
			}
		}
		$out = array();
		foreach ( $components as $id => $qty ) {
			if ( ! isset( $rows[ $id ] ) ) {
				return null;
			}
			$resolved = \PassCaptain\Tax\Profiles::resolve( $rows[ $id ], null, '', 'woocommerce' );
			$out[] = array(
				'ticket_type_id' => (int) $id,
				'weight'         => (int) $qty * ( $priced ? (int) $rows[ $id ]->price_minor : 1 ),
				'rate_bp'        => (int) $resolved['rate_bp'],
			);
		}
		self::$parts[ $type_id ] = $out;
		return $out;
	}

	/**
	 * Blends the rates of several shares into one rate list. Each share k has a weight w_k (gross list
	 * price) and its rates (non-compound, total rho_k). Its factor is its share of the net amount,
	 * f_k = (w_k / (1 + rho_k)) / sum_j (w_j / (1 + rho_j)); each rate of the share contributes rate × f_k.
	 * With these rates WooCommerce's inclusive calculation gives every rate exactly the tax of its share
	 * (share × rate / (1 + rho_k)), and the exclusive calculation the tax of the share's net amount.
	 *
	 * @param list<array{weight:int|float, rates:array}> $shares Rates as WooCommerce rate rows (rate, label, shipping, compound) by rate id.
	 * @return array|null Rate id => rate row with the blended rate; null with a compound rate or no weight.
	 */
	public static function blend( array $shares ) {
		$net = array();
		$sum = 0.0;
		foreach ( $shares as $index => $share ) {
			$rho = 0.0;
			foreach ( (array) ( $share['rates'] ?? array() ) as $rate ) {
				if ( 'yes' === ( $rate['compound'] ?? 'no' ) ) {
					return null;
				}
				$rho += (float) ( $rate['rate'] ?? 0 );
			}
			$net[ $index ] = max( 0.0, (float) ( $share['weight'] ?? 0 ) ) / ( 1 + $rho / 100 );
			$sum += $net[ $index ];
		}
		if ( $sum <= 0 ) {
			return null;
		}
		$out = array();
		foreach ( $shares as $index => $share ) {
			$factor = $net[ $index ] / $sum;
			foreach ( (array) ( $share['rates'] ?? array() ) as $rate_id => $rate ) {
				if ( ! isset( $out[ $rate_id ] ) ) {
					$out[ $rate_id ] = array_merge( (array) $rate, array( 'rate' => 0.0 ) );
				}
				$out[ $rate_id ]['rate'] += (float) ( $rate['rate'] ?? 0 ) * $factor;
			}
		}
		return $out;
	}

	/**
	 * Total blended rate (percent) of a package type from the components' own rates (no WooCommerce rate
	 * table needed): the rate whose inclusive tax equals the sum of the component taxes. Null for other types.
	 *
	 * @param int $type_id Ticket type id.
	 */
	public static function core_percent( $type_id ) {
		$parts = self::parts( $type_id );
		if ( ! $parts ) {
			return null;
		}
		$shares = array();
		foreach ( $parts as $part ) {
			$shares[] = array( 'weight' => $part['weight'], 'rates' => $part['rate_bp'] > 0 ? array( 'c' . $part['ticket_type_id'] => array( 'rate' => $part['rate_bp'] / 100, 'compound' => 'no' ) ) : array() );
		}
		$rates = self::blend( $shares );
		return null === $rates ? null : (float) array_sum( array_column( $rates, 'rate' ) );
	}

	/**
	 * Blended rates of a package type.
	 *
	 * @param int      $type_id      Package ticket type.
	 * @param string[] $classes      Candidate WooCommerce tax classes ('' = standard), preferred first.
	 * @param callable $base_percent Class => total base rate in percent (null: class unusable, e.g. compound).
	 * @param callable $class_rates  Class => rate rows at the customer's location.
	 * @return array|null Rate rows, or null when the type is no package or a rate cannot be mapped.
	 */
	public static function rates_for_type( $type_id, array $classes, callable $base_percent, callable $class_rates ) {
		$parts = self::parts( $type_id );
		if ( ! $parts ) {
			return null;
		}
		$shares = array();
		foreach ( $parts as $part ) {
			$rates = array();
			if ( $part['rate_bp'] > 0 ) {
				$tax_class = self::class_for_rate( $part['rate_bp'], $classes, $base_percent );
				if ( null === $tax_class ) {
					return null;
				}
				$rates = (array) $class_rates( $tax_class );
			}
			$shares[] = array( 'weight' => $part['weight'], 'rates' => $rates );
		}
		return self::blend( $shares );
	}

	/**
	 * First tax class whose base rates add up to the rate.
	 *
	 * @param int      $rate_bp      Rate in basis points.
	 * @param string[] $classes      Candidate classes, preferred first.
	 * @param callable $base_percent Class => total base rate in percent, or null.
	 * @return string|null
	 */
	public static function class_for_rate( $rate_bp, array $classes, callable $base_percent ) {
		foreach ( array_values( array_unique( array_map( 'strval', $classes ) ) ) as $tax_class ) {
			$percent = $base_percent( $tax_class );
			if ( null !== $percent && abs( (float) $percent * 100 - (int) $rate_bp ) < 0.5 ) {
				return $tax_class;
			}
		}
		return null;
	}

	/** Package type id of a WooCommerce product (0 when it sells no package). */
	private static function package_type_id( $product ) {
		if ( ! is_object( $product ) ) {
			return 0;
		}
		$type_id = OrderAdapter::line_type_id( $product );
		return $type_id && null !== self::parts( $type_id ) ? $type_id : 0;
	}

	/** Candidate tax classes: the product's class first, then standard, then all others. */
	private static function classes( $product ) {
		$classes = array();
		if ( is_object( $product ) && is_callable( array( $product, 'get_tax_class' ) ) ) {
			$classes[] = (string) $product->get_tax_class( 'unfiltered' );
		}
		$classes[] = '';
		if ( class_exists( '\\WC_Tax' ) && is_callable( array( '\\WC_Tax', 'get_tax_class_slugs' ) ) ) {
			$classes = array_merge( $classes, array_map( 'strval', (array) \WC_Tax::get_tax_class_slugs() ) );
		}
		return $classes;
	}

	/** Total base rate (percent) of a WooCommerce tax class; null with a compound rate. */
	public static function wc_base_percent( $tax_class ) {
		if ( ! class_exists( '\\WC_Tax' ) ) {
			return null;
		}
		$total = 0.0;
		foreach ( (array) \WC_Tax::get_base_tax_rates( (string) $tax_class ) as $rate ) {
			if ( 'yes' === ( $rate['compound'] ?? 'no' ) ) {
				return null;
			}
			$total += (float) ( $rate['rate'] ?? 0 );
		}
		return $total;
	}

	/** Blended rates of a cart line's product at the customer's location, or null. */
	private static function cart_rates( $product ) {
		if ( ! class_exists( '\\WC_Tax' ) || ( function_exists( 'wc_tax_enabled' ) && ! wc_tax_enabled() ) ) {
			return null;
		}
		$type_id = self::package_type_id( $product );
		if ( ! $type_id ) {
			return null;
		}
		$customer = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_customer() : null;
		return self::rates_for_type(
			$type_id,
			self::classes( $product ),
			array( __CLASS__, 'wc_base_percent' ),
			static function ( $tax_class ) use ( $customer ) {
				return \WC_Tax::get_rates( $tax_class, $customer );
			}
		);
	}

	/**
	 * Line taxes of a package product in the cart (filter woocommerce_calculate_item_totals_taxes).
	 *
	 * @param array  $taxes Taxes by rate id (in cents, unrounded).
	 * @param mixed  $item  WC_Cart_Totals item (product, total, tax_rates, price_includes_tax).
	 * @return array
	 */
	public static function item_totals_taxes( $taxes, $item = null ) {
		if ( ! is_object( $item ) || empty( $item->tax_rates ) || empty( $item->product ) ) {
			return $taxes;
		}
		$rates = self::cart_rates( $item->product );
		if ( null === $rates ) {
			return $taxes;
		}
		return \WC_Tax::calc_tax( $item->total, $rates, ! empty( $item->price_includes_tax ) );
	}

	/**
	 * Line subtotals of package products after the cart calculation (action woocommerce_after_calculate_totals):
	 * WooCommerce computes subtotal taxes with the product's class and offers no filter; the gross subtotal
	 * (prices including tax) or the net subtotal (prices excluding tax) is kept, the taxes are split like the
	 * totals, and the cart subtotal follows the difference.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function fix_subtotals( $cart ) {
		$contents = is_object( $cart ) ? ( get_object_vars( $cart )['cart_contents'] ?? null ) : null;
		if ( ! is_array( $contents ) || ! class_exists( '\\WC_Tax' ) ) {
			return;
		}
		$inclusive = function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax();
		$net_delta = 0.0;
		$tax_delta = 0.0;
		foreach ( $contents as $key => $line ) {
			$product = $line['data'] ?? null;
			$old_taxes = (array) ( $line['line_tax_data']['subtotal'] ?? array() );
			if ( ! $old_taxes || ! is_object( $product ) || ! isset( $line['line_subtotal'] ) ) {
				continue;
			}
			$rates = self::cart_rates( $product );
			if ( null === $rates ) {
				continue;
			}
			$old_net = (float) $line['line_subtotal'];
			$old_tax = (float) array_sum( $old_taxes );
			$amount = $inclusive ? $old_net + $old_tax : $old_net;
			$new_taxes = \WC_Tax::calc_tax( $amount, $rates, $inclusive );
			$new_tax = (float) array_sum( $new_taxes );
			$new_net = $inclusive ? $amount - $new_tax : $old_net;
			$cart->cart_contents[ $key ]['line_tax_data']['subtotal'] = $new_taxes;
			$cart->cart_contents[ $key ]['line_subtotal'] = $new_net;
			$cart->cart_contents[ $key ]['line_subtotal_tax'] = (float) array_sum( array_map( 'wc_round_tax_total', $new_taxes ) );
			$net_delta += $new_net - $old_net;
			$tax_delta += $cart->cart_contents[ $key ]['line_subtotal_tax'] - (float) ( $line['line_subtotal_tax'] ?? $old_tax );
		}
		if ( ( $net_delta || $tax_delta ) && is_callable( array( $cart, 'set_subtotal' ) ) && is_callable( array( $cart, 'set_subtotal_tax' ) ) ) {
			$cart->set_subtotal( (string) ( (float) $cart->get_subtotal() + $net_delta ) );
			$cart->set_subtotal_tax( (string) ( (float) $cart->get_subtotal_tax() + $tax_delta ) );
		}
	}

	/**
	 * Recalculated taxes of a package line in the admin (action woocommerce_order_item_after_calculate_taxes):
	 * WooCommerce recalculates order lines from their net amounts with the product's class.
	 *
	 * @param mixed          $item              Order line (WC_Order_Item_Product).
	 * @param array          $calculate_tax_for country, state, postcode, city.
	 */
	public static function order_item_taxes( $item, $calculate_tax_for = array() ) {
		if ( ! class_exists( '\\WC_Tax' ) || ! is_object( $item ) || ! is_callable( array( $item, 'get_product' ) ) || ! is_callable( array( $item, 'get_taxes' ) ) ) {
			return;
		}
		$taxes = (array) $item->get_taxes();
		if ( empty( $taxes['total'] ) ) {
			return; // Not taxable, taxes off or no rates at this location: nothing to split.
		}
		$product = $item->get_product();
		$type_id = absint( $item->get_meta( OrderAdapter::ITEM_META, true ) );
		$type_id = $type_id ? $type_id : OrderAdapter::line_type_id( $product );
		if ( ! $type_id || null === self::parts( $type_id ) ) {
			return;
		}
		$location = array_intersect_key( (array) $calculate_tax_for, array_flip( array( 'country', 'state', 'postcode', 'city' ) ) );
		$rates = self::rates_for_type(
			$type_id,
			self::classes( $product ),
			array( __CLASS__, 'wc_base_percent' ),
			static function ( $tax_class ) use ( $location ) {
				return \WC_Tax::find_rates( $location + array( 'tax_class' => $tax_class ) );
			}
		);
		if ( null === $rates ) {
			return;
		}
		$new = array( 'total' => \WC_Tax::calc_tax( (float) $item->get_total(), $rates, false ) );
		if ( is_callable( array( $item, 'get_subtotal' ) ) ) {
			$new['subtotal'] = \WC_Tax::calc_tax( (float) $item->get_subtotal(), $rates, false );
		}
		$item->set_taxes( $new );
	}

	/**
	 * Total blended base rate (percent) of a package product: converts the gross core price into a net
	 * WooCommerce entry price when prices are entered excluding tax (CartPricing). Null for other products.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function base_percent( $product ) {
		if ( ! class_exists( '\\WC_Tax' ) ) {
			return null;
		}
		$type_id = self::package_type_id( $product );
		if ( ! $type_id ) {
			return null;
		}
		$rates = self::rates_for_type(
			$type_id,
			self::classes( $product ),
			array( __CLASS__, 'wc_base_percent' ),
			static function ( $tax_class ) {
				return \WC_Tax::get_base_tax_rates( $tax_class );
			}
		);
		if ( null === $rates ) {
			return null;
		}
		return (float) array_sum( array_map( static function ( $rate ) { return (float) ( $rate['rate'] ?? 0 ); }, $rates ) );
	}
}
