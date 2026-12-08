<?php
/**
 * Time-slot picker for block product pages and Store API frontends (PASS-FE-17, FE17-W1).
 *
 * The classic add-to-cart form shows the slot choice through ServiceSlots::render_picker() (hook
 * woocommerce_before_add_to_cart_button). Block themes render the product page with the block
 * "Add to Cart with Options", which no longer runs the classic form hooks. For slot products this class
 *
 * 1. replaces the output of the add-to-cart blocks (render_block) with a complete, server-rendered
 *    add-to-cart form: the same picker, the number of places and the button. Without JavaScript it is
 *    posted like the classic form (?add-to-cart, ServiceSlots::add_cart_item_data()), so the page
 *    works progressively; a block output that already contains the classic picker is left alone;
 * 2. enqueues assets/woocommerce/service-slots.js (built on the helpers of assets/service-booking.js):
 *    week navigation without a page load (GET /pass-captain/v1/events/{id}/service-slots) on classic
 *    and block product pages, and on block pages the add-to-cart through the Store API
 *    (POST /wc/store/v1/cart/add-item with `wpcap_service` {slot_id, email, form}); the mini cart is
 *    refreshed from the response. The classic form is still posted normally;
 * 3. exposes the slot data of a product in the Store API product response (extensions.wpcap.service_slots:
 *    resource, event, time zone, maximum places and the slots route), so headless frontends can show the
 *    choice and send `wpcap_service` themselves.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WooCommerce;

use PassCaptain\ServiceBookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class ServiceSlotPicker {
	const HANDLE = 'wpcap-wc-service-slots';
	/** Blocks whose output is replaced for slot products (unless they render the classic form). */
	const BLOCKS = array( 'woocommerce/add-to-cart-with-options', 'woocommerce/add-to-cart-form' );

	/** Registers the hooks (from ServiceSlots::register()). */
	public static function register() {
		add_filter( 'render_block', array( __CLASS__, 'render_block' ), 20, 3 );
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'enqueue' ), 6 );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Block product page                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Filter render_block: the add-to-cart block of a slot product becomes the slot form. Output that
	 * already contains the classic picker (the block rendered the classic template) stays unchanged.
	 */
	public static function render_block( $content, $block = array(), $instance = null ) {
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( ! in_array( $name, self::BLOCKS, true ) || false !== strpos( (string) $content, 'wpcap-wc-service' ) ) {
			return $content;
		}
		$product = self::block_product( $instance );
		if ( ! $product || ! ServiceSlots::product_resource( $product ) ) {
			return $content;
		}
		return self::form( $product );
	}

	/** Product of a block: the block context (postId), else the global product of the page. */
	private static function block_product( $instance ) {
		$post_id = ( is_object( $instance ) && isset( $instance->context ) && is_array( $instance->context ) ) ? absint( $instance->context['postId'] ?? 0 ) : 0;
		if ( $post_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post_id );
			if ( $product ) {
				return $product;
			}
		}
		$global = $GLOBALS['product'] ?? null;
		return is_object( $global ) ? $global : null;
	}

	/**
	 * Complete add-to-cart form of a slot product (block pages): picker, places, button. Posted
	 * without JavaScript like the classic form; with JavaScript the Store API adds the line.
	 */
	public static function form( $product ) {
		$resource = ServiceSlots::product_resource( $product );
		if ( ! $resource || ! is_callable( array( $product, 'get_id' ) ) ) {
			return '';
		}
		// The picker reads WooCommerce's global product (like on the classic product page); restored afterwards.
		$previous           = $GLOBALS['product'] ?? null;
		$GLOBALS['product'] = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own global.
		ob_start();
		ServiceSlots::render_picker( 'store' );
		$picker             = (string) ob_get_clean();
		$GLOBALS['product'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restores WooCommerce's global.
		$id     = (int) $product->get_id();
		$max    = min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $resource->capacity ) );
		$action = is_callable( array( $product, 'get_permalink' ) ) ? (string) $product->get_permalink() : '';
		$html   = '<form class="cart wpcap-wc-service-form" method="post" enctype="multipart/form-data"' . ( '' !== $action ? ' action="' . esc_url( $action ) . '"' : '' ) . '>';
		$html  .= $picker;
		$html  .= '<p class="wpcap-wc-service-qty"><label for="wpcap-wc-service-qty-' . $id . '">' . esc_html__( 'Anzahl der Plätze', 'pass-captain' ) . '</label> ';
		$html  .= '<input type="number" id="wpcap-wc-service-qty-' . $id . '" class="input-text qty text" name="quantity" value="1" min="1" max="' . (int) $max . '" step="1" inputmode="numeric" required></p>';
		$html  .= '<button type="submit" name="add-to-cart" value="' . $id . '" class="single_add_to_cart_button button alt wp-element-button">' . esc_html__( 'In den Warenkorb', 'pass-captain' ) . '</button>';
		$html  .= '<div class="wpcap-wc-service-status" role="status" aria-live="polite"></div>';
		$html  .= '</form>';
		self::enqueue();
		return $html;
	}

	/**
	 * Configuration of one picker for the script (data attribute of the fieldset): product, resource,
	 * event, time zone, the shown week and the week range with open slots.
	 */
	public static function config( $product, $res, array $week, $mode ) {
		$zone     = self::zone( $res );
		$event_id = (int) $res->event_id;
		$today    = \PassCaptain\Frontend\ServiceBooking::week_of( \PassCaptain\Clock::now(), $zone );
		$rows     = \PassCaptain\Frontend\ServiceBooking::resources( $event_id, (int) $res->resource_id, $zone );
		$row      = $rows[ (int) $res->resource_id ] ?? array();
		$last     = (string) ( $row['lastWeek'] ?? '' );
		return array(
			'mode'       => 'store' === $mode ? 'store' : 'classic',
			'productId'  => is_callable( array( $product, 'get_id' ) ) ? (int) $product->get_id() : 0,
			'eventId'    => $event_id,
			'resourceId' => (int) $res->resource_id,
			'tz'         => $zone->getName(),
			'locale'     => str_replace( '_', '-', determine_locale() ),
			'week'       => (string) $week['week'],
			'todayWeek'  => $today,
			'lastWeek'   => '' !== $last ? $last : (string) $week['week'],
			'maxQty'     => min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $res->capacity ) ),
		);
	}

	private static function zone( $res ) {
		try {
			return new \DateTimeZone( \PassCaptain\ServiceBookingFlow::timezone( (int) $res->event_id ) );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	/** Enqueues the picker script (needs the helpers of assets/service-booking.js). */
	public static function enqueue() {
		global $product;
		if ( ! function_exists( 'wp_enqueue_script' ) || ! defined( 'WPCAP_URL' ) ) {
			return;
		}
		if ( 'woocommerce_before_add_to_cart_button' === current_filter() && ! ServiceSlots::product_resource( $product ) ) {
			return;
		}
		if ( ! wp_script_is( \PassCaptain\Frontend\ServiceBooking::HANDLE, 'registered' ) ) {
			\PassCaptain\Frontend\ServiceBooking::register_assets();
		}
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_register_script( self::HANDLE, WPCAP_URL . 'assets/woocommerce/service-slots.js', array( \PassCaptain\Frontend\ServiceBooking::HANDLE ), WPCAP_VERSION, true );
			wp_localize_script( self::HANDLE, 'WPCAP_WC_SERVICE', self::script_data() );
		}
		wp_enqueue_script( self::HANDLE );
	}

	/** Global data of the script: REST bases, Store API nonce, cart link and strings. */
	public static function script_data() {
		return array(
			'restUrl'  => esc_url_raw( rest_url( 'pass-captain/v1/' ) ),
			'storeUrl' => esc_url_raw( rest_url( 'wc/store/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wc_store_api' ),
			'cartUrl'  => function_exists( 'wc_get_cart_url' ) ? esc_url_raw( (string) wc_get_cart_url() ) : '',
			'i18n'     => self::i18n(),
		);
	}

	/** Strings of assets/woocommerce/service-slots.js (German source strings, text domain pass-captain). */
	public static function i18n() {
		return array(
			'loading'      => __( 'Zeitfenster werden geladen …', 'pass-captain' ),
			'loadFailed'   => __( 'Die Zeitfenster konnten nicht geladen werden. Bitte versuche es erneut.', 'pass-captain' ),
			'noSlotsWeek'  => __( 'In dieser Woche sind keine Zeitfenster frei. Wähle eine andere Woche.', 'pass-captain' ),
			/* translators: 1: first day of the week, 2: last day of the week */
			'weekRange'    => __( 'Woche vom %1$s bis %2$s', 'pass-captain' ),
			/* translators: 1: week, e.g. "Woche vom 16. November bis 22. November", 2: number of free slots */
			'weekAnnounce' => __( '%1$s: %2$d freie Zeitfenster.', 'pass-captain' ),
			/* translators: %s: week, e.g. "Woche vom 16. November bis 22. November" */
			'weekAnnounceNone' => __( '%s: keine freien Zeitfenster.', 'pass-captain' ),
			'freeOne'      => __( '1 Platz frei', 'pass-captain' ),
			/* translators: %d: number of free places (2 or more) */
			'freeMany'     => __( '%d Plätze frei', 'pass-captain' ), // n>1: service-slots.js uses freeOne for 1
			/* translators: 1: start time, 2: end time */
			'timeRange'    => __( '%1$s–%2$s', 'pass-captain' ),
			'selectSlot'   => __( 'Bitte wähle ein Zeitfenster.', 'pass-captain' ),
			'errEmail'     => __( 'Bitte gib eine gültige E-Mail-Adresse ein, z. B. name@example.com.', 'pass-captain' ),
			/* translators: %d: maximum number of places */
			'errQuantity'  => __( 'Bitte wähle zwischen 1 und %d Plätzen.', 'pass-captain' ),
			'adding'       => __( 'Das Zeitfenster wird reserviert …', 'pass-captain' ),
			'added'        => __( 'Das Zeitfenster liegt für 15 Minuten reserviert in deinem Warenkorb.', 'pass-captain' ),
			'viewCart'     => __( 'Warenkorb ansehen', 'pass-captain' ),
			'failed'       => __( 'Das Zeitfenster konnte nicht in den Warenkorb gelegt werden. Bitte versuche es erneut.', 'pass-captain' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Store API product data                                              */
	/* ------------------------------------------------------------------ */

	/** Registers extensions.wpcap on the Store API product response. */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\ProductSchema' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema::IDENTIFIER,
				'namespace'       => Attendees::EXT_NS,
				'data_callback'   => array( __CLASS__, 'product_data' ),
				'schema_callback' => array( __CLASS__, 'product_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API product extension data: `service_slots` (null for other products) with the linked
	 * resource, its event, the time zone of the weeks, the maximum places per line and the public
	 * slots route (?resource=&week=).
	 */
	public static function product_data( $product = null ) {
		$resource = ServiceSlots::product_resource( $product );
		if ( ! $resource ) {
			return array( 'service_slots' => null );
		}
		return array(
			'service_slots' => array(
				'resource_id'  => (int) $resource->resource_id,
				'event_id'     => (int) $resource->event_id,
				'timezone'     => self::zone( $resource )->getName(),
				'max_quantity' => min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $resource->capacity ) ),
				'slots_url'    => esc_url_raw( rest_url( 'pass-captain/v1/events/' . (int) $resource->event_id . '/service-slots' ) ),
			),
		);
	}

	public static function product_schema() {
		return array(
			'service_slots' => array(
				'description' => __( 'Zeitfenster-Produkt: Ressource, Veranstaltung, Zeitzone, höchste Platzzahl und Route der freien Zeitfenster (leer bei anderen Produkten). In den Warenkorb mit wpcap_service (slot_id, email, form).', 'pass-captain' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}
}
