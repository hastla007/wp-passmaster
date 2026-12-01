<?php
/**
 * Time slot picker of WooCommerce slot products (FE17-W1): one markup for the classic add-to-cart
 * form, the block product templates and Store API frontends.
 *
 * - Classic form (`woocommerce_before_add_to_cart_button`, also printed by the block "Add to Cart
 *   with Options" through its compatibility layer, which then posts a regular form): the picker is
 *   part of the form; the script only loads other weeks without a page reload.
 * - Block product templates without the classic form (compatibility layer off, or a standalone
 *   "Add to Cart" button of a Single Product block): the `render_block` filter puts the same picker
 *   in front of the block output inside a wrapper (.wpcap-wc-block-service). The script catches the
 *   block's add-to-cart (form submit or button click, capture phase, before the Interactivity API
 *   handlers) and sends `POST /wc/store/v1/cart/add-item` with `wpcap_service` {slot_id, email, form}.
 *   ServiceSlots::add_cart_item_data() validates it exactly like the classic form.
 * - Store API frontends: the product response carries `extensions.wpcap.service` (event, resource,
 *   time zone, maximum places) so a headless shop knows which products need a slot and where to load
 *   them (`GET pass-captain/v1/events/{id}/service-slots?resource=&week=`). The script's pure helpers
 *   (window.wpcapWcServicePicker) build the add-item request for such frontends.
 *
 * Without JavaScript the classic form works as before; in the block-only case the picker is shown
 * but the block's add-to-cart is refused by the server ("Bitte wähle ein Zeitfenster.").
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WooCommerce;

use PassCaptain\ServiceBookingFlow;
use PassCaptain\ServiceBookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class ServiceSlotPicker {
	/** Script handle (assets/woocommerce/service-picker.js). */
	const HANDLE = 'wpcap-wc-service-picker';
	/** Store API extension namespace (same as the participant fields). */
	const EXT_NS = 'wpcap';
	/** WooCommerce blocks that sell the product of the page. */
	const BLOCKS = array( 'woocommerce/add-to-cart-with-options', 'woocommerce/add-to-cart-form', 'woocommerce/product-button' );

	/** Pickers rendered in this request (unique ids). */
	private static $instances = 0;
	/** Whether this request enqueued the picker script. */
	private static $enqueued = false;

	/** Registers the hooks (from ServiceSlots::register()). */
	public static function register() {
		add_filter( 'render_block', array( __CLASS__, 'render_block' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		}
	}

	/** Registers (not enqueues) the script with the REST bases, the Store API nonce and its strings. */
	public static function register_assets() {
		if ( ! function_exists( 'wp_register_script' ) ) {
			return;
		}
		wp_register_script( self::HANDLE, WPCAP_URL . 'assets/woocommerce/service-picker.js', array(), WPCAP_VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'WPCAP_WC_SERVICE',
			array(
				'restUrl'  => esc_url_raw( rest_url( 'pass-captain/v1/' ) ),
				'storeUrl' => esc_url_raw( rest_url( 'wc/store/v1/' ) ),
				'nonce'    => wp_create_nonce( 'wc_store_api' ),
				'cartUrl'  => function_exists( 'wc_get_cart_url' ) ? esc_url_raw( (string) wc_get_cart_url() ) : '',
				'i18n'     => self::i18n(),
			)
		);
	}

	/** Strings of assets/woocommerce/service-picker.js (German source strings, text domain pass-captain). */
	public static function i18n() {
		return array(
			'prevWeek'    => __( '← Vorherige Woche', 'pass-captain' ),
			'nextWeek'    => __( 'Nächste Woche →', 'pass-captain' ),
			/* translators: 1: first day of the week, 2: last day of the week */
			'weekRange'   => __( 'Woche vom %1$s bis %2$s', 'pass-captain' ),
			'loading'     => __( 'Zeitfenster werden geladen …', 'pass-captain' ),
			'loadFailed'  => __( 'Die Zeitfenster konnten nicht geladen werden. Bitte versuche es erneut.', 'pass-captain' ),
			'noSlotsWeek' => __( 'In dieser Woche sind keine Zeitfenster frei. Wähle eine andere Woche.', 'pass-captain' ),
			'noSlots'     => __( 'Für dieses Angebot sind derzeit keine Zeitfenster frei.', 'pass-captain' ),
			/* translators: 1: week, e.g. "Woche vom 16.11.2026 bis 22.11.2026", 2: number of free slots */
			'weekAnnounce' => __( '%1$s: %2$d freie Zeitfenster.', 'pass-captain' ),
			'freeOne'     => __( '1 Platz frei', 'pass-captain' ),
			/* translators: %d: number of free places (2 or more) */
			'freeMany'    => __( '%d Plätze frei', 'pass-captain' ),
			/* translators: 1: date and start time, 2: end time, 3: free places, e.g. "3 Plätze frei" */
			'slotLabel'   => __( '%1$s–%2$s · %3$s', 'pass-captain' ),
			'selectSlot'  => __( 'Bitte wähle ein Zeitfenster.', 'pass-captain' ),
			'errEmail'    => __( 'Bitte gib eine gültige E-Mail-Adresse ein, z. B. name@example.com.', 'pass-captain' ),
			/* translators: %d: maximum number of places */
			'errQuantity' => __( 'Bitte wähle zwischen 1 und %d Plätzen.', 'pass-captain' ),
			'adding'      => __( 'Zeitfenster wird reserviert …', 'pass-captain' ),
			/* translators: %d: minutes the time slot stays reserved in the cart */
			'added'       => sprintf( _n( 'Das Zeitfenster liegt für %d Minute in deinem Warenkorb.', 'Das Zeitfenster liegt für %d Minuten in deinem Warenkorb.', ServiceSlots::HOLD_MINUTES, 'pass-captain' ), ServiceSlots::HOLD_MINUTES ),
			'viewCart'    => __( 'Warenkorb ansehen', 'pass-captain' ),
			'failed'      => __( 'Das Zeitfenster konnte nicht in den Warenkorb gelegt werden. Bitte versuche es erneut.', 'pass-captain' ),
		);
	}

	/** Enqueues the script and the public stylesheet (registering them first when needed). */
	public static function enqueue() {
		self::$enqueued = true;
		if ( ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		if ( ! function_exists( 'wp_script_is' ) || ! wp_script_is( self::HANDLE, 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_script( self::HANDLE );
		if ( function_exists( 'wp_style_is' ) && ! wp_style_is( 'wpcap-public', 'registered' ) && class_exists( '\\PassCaptain\\PublicEvents' ) ) {
			\PassCaptain\PublicEvents::register_styles();
		}
		wp_enqueue_style( 'wpcap-public' );
	}

	/** Whether this request enqueued the picker script (tests, diagnostics). */
	public static function assets_enqueued() {
		return self::$enqueued;
	}

	/* ------------------------------------------------------------------ */
	/* Markup                                                              */
	/* ------------------------------------------------------------------ */

	/** Event time zone of a resource. */
	private static function zone( $row ) {
		try {
			return new \DateTimeZone( ServiceBookingFlow::timezone( (int) $row->event_id ) );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	/** Monday (event time zone) of the week of the last open future slot of the resource, '' when none. */
	private static function last_week( $row, \DateTimeZone $zone ) {
		global $wpdb;
		$last = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(starts_at) FROM %i WHERE resource_id=%d AND status='open' AND starts_at>%s", $wpdb->prefix . 'wpcap_service_slots', (int) $row->resource_id, \PassCaptain\Clock::mysql() ) );
		return '' !== $last ? \PassCaptain\Frontend\ServiceBooking::week_of( $last, $zone ) : '';
	}

	/**
	 * Picker markup of a slot product ('' for other products): week navigation (links, so it works
	 * without JavaScript), slot radios, e-mail field and form token; the data attribute configures the
	 * script. Field names are those of the classic form (ServiceSlots::add_cart_item_data()).
	 */
	public static function html( $product ) {
		$resource = ServiceSlots::product_resource( $product );
		if ( ! $resource ) {
			return '';
		}
		++self::$instances;
		$id    = 1 === self::$instances ? 'wpcap-wc-service' : 'wpcap-wc-service-' . self::$instances;
		$week  = sanitize_text_field( wp_unslash( $_GET['wpcap_week'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$data  = ServiceSlots::week_slots( $resource, $week );
		$zone  = self::zone( $resource );
		$tf    = \PassCaptain\Frontend\Format::time_format();
		$start = new \DateTimeImmutable( $data['week'] . ' 00:00:00', $zone );
		$user  = get_current_user_id() ? wp_get_current_user() : null;
		$email = ( is_object( $user ) && isset( $user->user_email ) ) ? (string) $user->user_email : '';
		// Keeps the choice after a refused classic add-to-cart.
		$chosen = absint( wp_unslash( $_REQUEST['wpcap_service_slot'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$config = array(
			'product'   => is_callable( array( $product, 'get_id' ) ) ? (int) $product->get_id() : 0,
			'event'     => (int) $resource->event_id,
			'resource'  => (int) $resource->resource_id,
			'week'      => (string) $data['week'],
			'todayWeek' => \PassCaptain\Frontend\ServiceBooking::week_of( \PassCaptain\Clock::now(), $zone ),
			'lastWeek'  => self::last_week( $resource, $zone ),
			'tz'        => $zone->getName(),
			'locale'    => str_replace( '_', '-', determine_locale() ),
			'maxQty'    => min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $resource->capacity ) ),
		);
		$html  = '<fieldset class="wpcap-wc-service" id="' . esc_attr( $id ) . '" data-wpcap-wcsp="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$html .= '<legend>' . esc_html__( 'Zeitfenster wählen', 'pass-captain' ) . '</legend>';
		$html .= '<p class="wpcap-wc-service-week">';
		if ( '' !== $data['prev'] ) {
			$html .= '<a class="wpcap-wc-service-prev" href="' . esc_url( add_query_arg( 'wpcap_week', $data['prev'] ) . '#' . $id ) . '">' . esc_html__( '← Vorherige Woche', 'pass-captain' ) . '</a> ';
		}
		/* translators: 1: first day of the week, 2: last day of the week */
		$html .= '<strong class="wpcap-wc-service-label">' . esc_html( sprintf( __( 'Woche vom %1$s bis %2$s', 'pass-captain' ), wp_date( 'd.m.Y', $start->getTimestamp(), $zone ), wp_date( 'd.m.Y', $start->modify( '+6 days' )->getTimestamp(), $zone ) ) ) . '</strong>';
		if ( '' !== $data['next'] ) {
			$html .= ' <a class="wpcap-wc-service-next" href="' . esc_url( add_query_arg( 'wpcap_week', $data['next'] ) . '#' . $id ) . '">' . esc_html__( 'Nächste Woche →', 'pass-captain' ) . '</a>';
		}
		$html .= '</p><div class="wpcap-wc-service-list" id="' . esc_attr( $id ) . '-list">';
		if ( ! $data['slots'] ) {
			$html .= '<p class="wpcap-wc-service-empty">' . esc_html( '' !== $data['next'] ? __( 'In dieser Woche sind keine Zeitfenster frei. Wähle eine andere Woche.', 'pass-captain' ) : __( 'Für dieses Angebot sind derzeit keine Zeitfenster frei.', 'pass-captain' ) ) . '</p>';
		} else {
			$html .= '<ul class="wpcap-wc-service-slots">';
			foreach ( $data['slots'] as $slot ) {
				$slot_id = (int) $slot['slot_id'];
				$ends    = strtotime( (string) $slot['ends_at'] . ' UTC' );
				$free    = 1 === (int) $slot['available'] ? __( '1 Platz frei', 'pass-captain' ) : sprintf( /* translators: %d: number of free places (2 or more) */ __( '%d Plätze frei', 'pass-captain' ), (int) $slot['available'] );
				$label   = \PassCaptain\Frontend\Format::event_start( (string) $slot['starts_at'], $zone->getName() ) . '–' . wp_date( $tf, (int) $ends, $zone ) . ' · ' . $free;
				$html   .= '<li><label><input type="radio" name="wpcap_service_slot" value="' . (int) $slot_id . '" data-available="' . (int) $slot['available'] . '" required' . ( $chosen === $slot_id ? ' checked' : '' ) . '> ' . esc_html( $label ) . '</label></li>';
			}
			$html .= '</ul>';
		}
		$html .= '</div>';
		$html .= '<p><label for="' . esc_attr( 'wpcap-service-email' . ( 1 === self::$instances ? '' : '-' . self::$instances ) ) . '">' . esc_html__( 'E-Mail-Adresse für die Buchung', 'pass-captain' ) . '</label> ';
		$html .= '<input type="email" id="' . esc_attr( 'wpcap-service-email' . ( 1 === self::$instances ? '' : '-' . self::$instances ) ) . '" name="wpcap_service_email" value="' . esc_attr( $email ) . '" autocomplete="email" required></p>';
		$html .= '<input type="hidden" name="wpcap_service_form" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		$html .= '<p class="wpcap-wc-service-error" role="alert" hidden></p>';
		$html .= '<p class="wpcap-wc-service-live" role="status" aria-live="polite"></p>';
		$html .= '</fieldset>';
		self::enqueue();
		return $html;
	}

	/* ------------------------------------------------------------------ */
	/* Block product templates                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * render_block: a WooCommerce add-to-cart block of a slot product without the classic picker gets
	 * the picker in front of its output (wrapper .wpcap-wc-block-service; the script sends the slot with
	 * the block's Store API add-to-cart). Blocks that already contain the picker (classic form or the
	 * compatibility layer of "Add to Cart with Options") are left unchanged. Product buttons inside a
	 * product collection or query loop keep linking to the product page.
	 *
	 * @param string $content Block output.
	 * @param array  $parsed  Parsed block.
	 * @param mixed  $block   WP_Block instance (context).
	 */
	public static function render_block( $content, $parsed = array(), $block = null ) {
		$name = is_array( $parsed ) ? (string) ( $parsed['blockName'] ?? '' ) : '';
		if ( ! in_array( $name, self::BLOCKS, true ) || ! is_string( $content ) || '' === trim( $content ) || ! ServiceSlots::active() ) {
			return $content;
		}
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $content; // Editor previews: no picker.
		}
		$context = ( is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ) ? $block->context : array();
		if ( 'woocommerce/product-button' === $name && ( isset( $context['queryId'] ) || isset( $context['query'] ) || ! empty( $context['woocommerce/isDescendantOfAddToCartWithOptions'] ) ) ) {
			return $content;
		}
		$product = null;
		if ( ! empty( $context['postId'] ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( absint( $context['postId'] ) );
		}
		if ( ! $product && isset( $GLOBALS['product'] ) && is_object( $GLOBALS['product'] ) ) {
			$product = $GLOBALS['product'];
		}
		if ( ! ServiceSlots::product_resource( $product ) ) {
			return $content;
		}
		if ( false !== strpos( $content, 'data-wpcap-wcsp=' ) ) {
			self::enqueue(); // Picker already in the block (classic form).
			return $content;
		}
		return '<div class="wpcap-wc-block-service">' . self::html( $product ) . $content . '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Store API product data                                              */
	/* ------------------------------------------------------------------ */

	/** Adds `extensions.wpcap.service` to Store API product responses. */
	public static function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\ProductSchema' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema::IDENTIFIER,
				'namespace'       => self::EXT_NS,
				'data_callback'   => array( __CLASS__, 'product_data' ),
				'schema_callback' => array( __CLASS__, 'product_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API product extension: null for products without time slots, else where to load the slots
	 * and the bounds of `cart/add-item` with `wpcap_service`.
	 *
	 * @return array{service:array<string,mixed>|null}
	 */
	public static function product_data( $product = null ) {
		$resource = ServiceSlots::product_resource( $product );
		if ( ! $resource ) {
			return array( 'service' => null );
		}
		return array(
			'service' => array(
				'event_id'     => (int) $resource->event_id,
				'resource_id'  => (int) $resource->resource_id,
				'timezone'     => self::zone( $resource )->getName(),
				'max_quantity' => min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $resource->capacity ) ),
				'slots_url'    => esc_url_raw( add_query_arg( 'resource', (int) $resource->resource_id, rest_url( 'pass-captain/v1/events/' . (int) $resource->event_id . '/service-slots' ) ) ),
			),
		);
	}

	/** Schema of the product extension data. */
	public static function product_schema() {
		return array(
			'service' => array(
				'description' => __( 'Zeitfenster-Produkt: Ressource und Adresse der freien Zeitfenster. Beim Hinzufügen zum Warenkorb ist wpcap_service (slot_id, email, form) nötig.', 'pass-captain' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}
}
