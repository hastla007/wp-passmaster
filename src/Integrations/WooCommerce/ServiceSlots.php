<?php
/**
 * WooCommerce sale of service time slots (PASS-FE-17): a product linked to a paid service resource
 * sells places in one of its slots, mirroring the ticket products of OrderAdapter.
 *
 * 1. Product: the field "Pass Captain Zeitfenster (Ressource)" links a product to a resource with a
 *    price (ticket type). The resource's ticket type is the price position of the order line, so the
 *    whole ticket pipeline of OrderAdapter (allocation per seller, Pass Captain order with hold,
 *    issuance after payment, refunds) applies to these lines (OrderAdapter::line_type_id()).
 * 2. Product page (classic add-to-cart form): week navigation over the free slots of the resource
 *    (server rendered, ?wpcap_week=YYYY-MM-DD), slot choice, e-mail address of the booking; the
 *    quantity field is the number of places. Shop archives link to the product page instead of adding
 *    to the cart directly.
 * 3. Add to cart (classic and Store API `cart/add-item` with `wpcap_service`): the slot is reserved with
 *    ServiceBookings::reserve() (hold of 15 minutes, booking rules of a customer, idempotent per form);
 *    the booking travels as cart item data. Removing the line releases the hold, a quantity change in
 *    the classic cart re-reserves, the Store API keeps the quantity fixed.
 * 4. Cart and checkout validation (classic and Store API) re-check every line without locking: a lapsed
 *    hold passes while the slot still has room (it is re-reserved at checkout), otherwise an error.
 * 5. Checkout (OrderAdapter::reserve()): prepare_bookings() makes sure every slot line has a valid,
 *    unlinked hold for the billing address (re-reserving lapsed ones); the Pass Captain order is created
 *    with the trusted option service_booking_ids, which links the bookings inside the order transaction
 *    (ServiceBookingFlow::link_order()) – all or none. Payment confirms the bookings exactly once
 *    (ServiceBookings::on_order_paid()), cancellation/failed payment releases them, a full refund ends
 *    them (ServiceBookings::release_order()), a refund with quantities cancels or shrinks them
 *    (release_refunded_tickets()).
 * 6. Cancellation inside Pass Captain (portal, booking page, admin): the refund is created as a
 *    WooCommerce refund of the booking's order line (filter wpcap_service_refund_external), which the
 *    adapter then records in the ledger; gateways without automatic refunds get an order note.
 * 7. Orders without checkout (FE17-W3): the admin order editor offers a slot choice per slot line
 *    (line meta ITEM_SLOT, capability + nonce, non-locking capacity check); REST orders pass the same
 *    line meta and are validated before insert. The binding reservation happens on payment (5.).
 *
 * Participant fields of the price ticket type are asked by the WooCommerce checkout like for ticket
 * products (Attendees::checkout_quantities(), FE17-W2).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WooCommerce;

use PassCaptain\Audit;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\ServiceBookingFlow;
use PassCaptain\ServiceBookings;
use PassCaptain\ServiceResources;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class ServiceSlots {
	/** Product meta: linked service resource. */
	const PRODUCT_META = '_wpcap_service_resource_id';
	/** Order line meta: booking and slot of the line. */
	const ITEM_BOOKING = '_wpcap_service_booking_id';
	const ITEM_SLOT    = '_wpcap_service_slot_id';
	/** Cart item data key. */
	const CART_KEY = 'wpcap_service';
	/** Order meta: idempotency key of a Pass Captain refund => WooCommerce refund id / manual marker. */
	const REFUND_MAP_META = '_wpcap_service_refunds';
	/** Minutes a slot is held after adding it to the cart (the longest hold of the native booking flow). */
	const HOLD_MINUTES = 15;

	/** Registers the hooks (called from OrderAdapter::register(), only when WooCommerce is active). */
	public static function register() {
		// Product configuration.
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_field' ), 20 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_field' ), 20 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'guard_product_link' ), 10, 1 );
		add_action( 'woocommerce_before_product_variation_object_save', array( __CLASS__, 'guard_product_link' ), 10, 1 );
		// Product page and shop archives.
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render_picker' ), 5 );
		add_filter( 'woocommerce_quantity_input_args', array( __CLASS__, 'quantity_args' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( __CLASS__, 'archive_url' ), 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( __CLASS__, 'archive_text' ), 20, 2 );
		add_filter( 'woocommerce_product_supports', array( __CLASS__, 'product_supports' ), 20, 3 );
		// Cart (classic and Store API).
		add_filter( 'woocommerce_store_api_add_to_cart_data', array( __CLASS__, 'store_api_add_data' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'add_cart_item_data' ), 10, 4 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'removed_cart_item' ), 10, 2 );
		add_filter( 'woocommerce_update_cart_validation', array( __CLASS__, 'validate_cart_update' ), 20, 4 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( __CLASS__, 'store_api_quantity_editable' ), 10, 3 );
		add_filter( 'woocommerce_store_api_cart_item_quantity_validation', array( __CLASS__, 'store_api_validate_quantity' ), 20, 4 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart_items' ) );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'store_api_cart_errors' ), 10, 1 );
		// Checkout: booking on the order line.
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_line_item' ), 10, 3 );
		// Orders without checkout (FE17-W3): slot choice in the admin order editor, validation of REST orders.
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'admin_item_slot' ), 10, 3 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'admin_save_item_slots' ), 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( __CLASS__, 'rest_validate_order' ), 10, 1 );
		// Refunds in both directions.
		add_action( 'wpcap_refund_completed', array( __CLASS__, 'on_refund_completed' ), 20, 2 );
		add_filter( 'wpcap_service_refund_external', array( __CLASS__, 'refund_external' ), 10, 7 );
	}

	/** Whether the services module is switched on (otherwise slot products are plain products). */
	public static function active() {
		return class_exists( '\\PassCaptain\\Modules\\Services' ) && \PassCaptain\Modules::enabled( \PassCaptain\Modules\Services::class );
	}

	/* ------------------------------------------------------------------ */
	/* Product configuration                                               */
	/* ------------------------------------------------------------------ */

	/** Linked resource id of a product (variations inherit from the parent), 0 when none. */
	public static function product_resource_id( $product ) {
		if ( ! is_object( $product ) || ! is_callable( array( $product, 'get_meta' ) ) || ! self::active() ) {
			return 0;
		}
		$id = absint( $product->get_meta( self::PRODUCT_META, true ) );
		if ( ! $id && is_callable( array( $product, 'get_parent_id' ) ) && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$id     = $parent ? absint( $parent->get_meta( self::PRODUCT_META, true ) ) : 0;
		}
		return $id;
	}

	/** Paid, existing resource linked to a product, or null. */
	public static function product_resource( $product ) {
		$id       = self::product_resource_id( $product );
		$resource = $id ? ServiceResources::resource( $id ) : null;
		return ( $resource && (int) $resource->ticket_type_id ) ? $resource : null;
	}

	/** Ticket type (price position) of a slot product, 0 for other products. */
	public static function product_ticket_type_id( $product ) {
		$resource = self::product_resource( $product );
		return $resource ? (int) $resource->ticket_type_id : 0;
	}

	/** Renders the resource selector in the product "General" tab (below the ticket type field). */
	public static function product_field() {
		global $product_object;
		if ( ! self::active() || ! function_exists( 'woocommerce_wp_select' ) ) {
			return;
		}
		$current = ( $product_object && is_callable( array( $product_object, 'get_meta' ) ) ) ? absint( $product_object->get_meta( self::PRODUCT_META, true ) ) : 0;
		$options = array( '' => __( '— Kein Zeitfenster-Produkt —', 'pass-captain' ) );
		foreach ( (array) ServiceResources::resources( null ) as $row ) {
			if ( ! (int) $row->ticket_type_id || ! ServiceResources::can_manage( $row ) ) {
				continue;
			}
			$label = sprintf( '%1$s · %2$s', $row->event_name, $row->name );
			if ( 'active' !== $row->status ) {
				$label .= ' (' . __( 'nicht im Verkauf', 'pass-captain' ) . ')';
			}
			$options[ (string) (int) $row->resource_id ] = $label;
		}
		$locked = $current && ! self::can_link_resource( $current );
		if ( $locked ) {
			$resource = ServiceResources::resource( $current );
			$options  = array( (string) $current => sprintf( '%1$s (%2$s)', $resource ? $resource->name : '#' . $current, __( 'keine Berechtigung für diese Veranstaltung – nicht änderbar', 'pass-captain' ) ) );
		} elseif ( $current && ! isset( $options[ (string) $current ] ) ) {
			/* translators: %d: resource ID */
			$options[ (string) $current ] = sprintf( __( 'Unbekannte Ressource #%d', 'pass-captain' ), $current );
		}
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'                => self::PRODUCT_META,
				'label'             => __( 'Pass Captain Zeitfenster (Ressource)', 'pass-captain' ),
				'description'       => __( 'Verkauft Plätze in Zeitfenstern dieser Ressource. Die Kundschaft wählt auf der Produktseite Woche und Zeitfenster, die Menge ist die Zahl der Plätze. Kapazität, Buchungsregeln und Stornofristen kommen aus Pass Captain; der Preis kommt aus WooCommerce. Nur Ressourcen mit Preis (Ticketart) sind wählbar. Nicht zusammen mit einer Ticketart verwenden.', 'pass-captain' ),
				'desc_tip'          => true,
				'options'           => $options,
				'value'             => $current ? (string) $current : '',
				'custom_attributes' => $locked ? array( 'disabled' => 'disabled' ) : array(),
			)
		);
		echo '</div>';
	}

	/** Whether the current user may link (or unlink) this resource; unknown resources only for administrators. */
	public static function can_link_resource( $resource_id ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$resource = ServiceResources::resource( absint( $resource_id ) );
		return $resource ? ServiceResources::can_manage( $resource ) : false;
	}

	/** Saves the resource link (after OrderAdapter::save_product_field()). */
	public static function save_product_field( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'update_meta_data' ) ) {
			return;
		}
		// Nonce is verified by WooCommerce before woocommerce_admin_process_product_object fires.
		$posted      = isset( $_POST[ self::PRODUCT_META ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$resource_id = absint( wp_unslash( $_POST[ self::PRODUCT_META ] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$current     = absint( $product->get_meta( self::PRODUCT_META, true ) );
		if ( $resource_id !== $current && ( ( $current && ! self::can_link_resource( $current ) ) || ( $resource_id && ! self::can_link_resource( $resource_id ) ) ) ) {
			if ( $posted ) {
				self::admin_error( __( 'Die Ressource wurde nicht geändert: Du darfst nur Ressourcen verknüpfen, die du verwaltest.', 'pass-captain' ) );
			}
			return;
		}
		$resource = $resource_id ? ServiceResources::resource( $resource_id ) : null;
		if ( $resource && absint( $product->get_meta( OrderAdapter::PRODUCT_META, true ) ) ) {
			self::admin_error( __( 'Ein Produkt verkauft entweder Tickets oder Zeitfenster. Die Ressource wurde nicht verknüpft.', 'pass-captain' ) );
			return;
		}
		if ( $resource && ! (int) $resource->ticket_type_id ) {
			self::admin_error( __( 'Diese Ressource ist kostenlos (keine Ticketart) und kann nicht über WooCommerce verkauft werden.', 'pass-captain' ) );
			return;
		}
		if ( $resource ) {
			$product->update_meta_data( self::PRODUCT_META, $resource_id );
			$product->set_virtual( true );
		} else {
			$product->delete_meta_data( self::PRODUCT_META );
		}
	}

	/**
	 * Before a product is saved by a logged-in user: a changed resource link the user may not set or
	 * remove is reset to the stored value (REST API, quick edit, CSV import), like ticket type links.
	 */
	public static function guard_product_link( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) || ! get_current_user_id() ) {
			return;
		}
		$id     = method_exists( $product, 'get_id' ) ? absint( $product->get_id() ) : 0;
		$stored = $id ? absint( get_post_meta( $id, self::PRODUCT_META, true ) ) : 0;
		$new    = absint( $product->get_meta( self::PRODUCT_META, true ) );
		if ( $new === $stored ) {
			return;
		}
		if ( ( $stored && ! self::can_link_resource( $stored ) ) || ( $new && ! self::can_link_resource( $new ) ) ) {
			if ( $stored ) {
				$product->update_meta_data( self::PRODUCT_META, $stored );
			} else {
				$product->delete_meta_data( self::PRODUCT_META );
			}
			Audit::record( 'woocommerce_product_link_refused', 'product', $id, array( 'resource_id' => $new, 'kept' => $stored ) );
		}
	}

	private static function admin_error( $message ) {
		if ( class_exists( '\WC_Admin_Meta_Boxes' ) && is_callable( array( '\WC_Admin_Meta_Boxes', 'add_error' ) ) ) {
			\WC_Admin_Meta_Boxes::add_error( $message );
			return;
		}
		\PassCaptain\Admin\Forms::flash( 'error', $message );
	}

	/* ------------------------------------------------------------------ */
	/* Product page and archives                                           */
	/* ------------------------------------------------------------------ */

	/** Event time zone of a resource (the booking page uses the same weeks). */
	private static function zone( $row ) {
		try {
			return new \DateTimeZone( ServiceBookingFlow::timezone( (int) $row->event_id ) );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	/**
	 * Free slots of the resource in the week starting on $week (Monday, event time zone), the shown
	 * week and its neighbours ('' when there is nothing to navigate to).
	 *
	 * @return array{week:string,prev:string,next:string,slots:array}
	 */
	public static function week_slots( $row, $week = '' ) {
		$zone      = self::zone( $row );
		$event_id  = (int) $row->event_id;
		$today     = \PassCaptain\Frontend\ServiceBooking::week_of( \PassCaptain\Clock::now(), $zone );
		$first     = ServiceBookings::public_slots( $event_id, array( 'resource_id' => (int) $row->resource_id, 'limit' => 1 ) );
		$range     = '' !== (string) $week ? \PassCaptain\Frontend\ServiceBooking::week_range( $event_id, $week ) : null;
		if ( ! $range || $week < $today ) {
			$week  = $first ? \PassCaptain\Frontend\ServiceBooking::week_of( (string) $first[0]['starts_at'], $zone ) : $today;
			$range = \PassCaptain\Frontend\ServiceBooking::week_range( $event_id, $week );
		}
		$slots = $range ? ServiceBookings::public_slots( $event_id, array( 'resource_id' => (int) $row->resource_id, 'from' => $range['from'], 'to' => $range['to'] ) ) : array();
		$monday = new \DateTimeImmutable( $week . ' 00:00:00', $zone );
		$later  = $range ? ServiceBookings::public_slots( $event_id, array( 'resource_id' => (int) $row->resource_id, 'from' => $range['to'], 'limit' => 1 ) ) : array();
		return array(
			'week'  => $week,
			'prev'  => $week > $today ? $monday->modify( '-7 days' )->format( 'Y-m-d' ) : '',
			'next'  => $later ? $monday->modify( '+7 days' )->format( 'Y-m-d' ) : '',
			'slots' => $slots,
		);
	}

	/** Slot choice, week navigation and e-mail field in the add-to-cart form of a slot product. */
	public static function render_picker() {
		global $product;
		$resource = self::product_resource( $product );
		if ( ! $resource ) {
			return;
		}
		$week  = sanitize_text_field( wp_unslash( $_GET['wpcap_week'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$data  = self::week_slots( $resource, $week );
		$zone  = self::zone( $resource );
		$tf    = \PassCaptain\Frontend\Format::time_format();
		$start = new \DateTimeImmutable( $data['week'] . ' 00:00:00', $zone );
		$email = '';
		if ( get_current_user_id() ) {
			$email = (string) wp_get_current_user()->user_email;
		}
		$chosen = absint( wp_unslash( $_REQUEST['wpcap_service_slot'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- keeps the choice after a refused add-to-cart.
		echo '<fieldset class="wpcap-wc-service" id="wpcap-wc-service">';
		echo '<legend>' . esc_html__( 'Zeitfenster wählen', 'pass-captain' ) . '</legend>';
		echo '<p class="wpcap-wc-service-week">';
		if ( '' !== $data['prev'] ) {
			echo '<a href="' . esc_url( add_query_arg( 'wpcap_week', $data['prev'] ) . '#wpcap-wc-service' ) . '">' . esc_html__( '← Vorherige Woche', 'pass-captain' ) . '</a> ';
		}
		/* translators: 1: first day of the week, 2: last day of the week */
		echo '<strong>' . esc_html( sprintf( __( 'Woche vom %1$s bis %2$s', 'pass-captain' ), wp_date( 'd.m.Y', $start->getTimestamp(), $zone ), wp_date( 'd.m.Y', $start->modify( '+6 days' )->getTimestamp(), $zone ) ) ) . '</strong>';
		if ( '' !== $data['next'] ) {
			echo ' <a href="' . esc_url( add_query_arg( 'wpcap_week', $data['next'] ) . '#wpcap-wc-service' ) . '">' . esc_html__( 'Nächste Woche →', 'pass-captain' ) . '</a>';
		}
		echo '</p>';
		if ( ! $data['slots'] ) {
			echo '<p>' . esc_html( '' !== $data['next'] ? __( 'In dieser Woche sind keine Zeitfenster frei. Wähle eine andere Woche.', 'pass-captain' ) : __( 'Für dieses Angebot sind derzeit keine Zeitfenster frei.', 'pass-captain' ) ) . '</p>';
		} else {
			echo '<ul class="wpcap-wc-service-slots" style="list-style:none;margin-left:0">';
			foreach ( $data['slots'] as $slot ) {
				$id    = (int) $slot['slot_id'];
				$ends  = strtotime( (string) $slot['ends_at'] . ' UTC' );
				$free  = 1 === (int) $slot['available'] ? __( '1 Platz frei', 'pass-captain' ) : sprintf( /* translators: %d: number of free places (2 or more) */ __( '%d Plätze frei', 'pass-captain' ), (int) $slot['available'] );
				$label = \PassCaptain\Frontend\Format::event_start( (string) $slot['starts_at'], $zone->getName() ) . '–' . wp_date( $tf, (int) $ends, $zone ) . ' · ' . $free;
				echo '<li><label><input type="radio" name="wpcap_service_slot" value="' . (int) $id . '" required' . ( $chosen === $id ? ' checked' : '' ) . '> ' . esc_html( $label ) . '</label></li>';
			}
			echo '</ul>';
		}
		echo '<p><label for="wpcap-service-email">' . esc_html__( 'E-Mail-Adresse für die Buchung', 'pass-captain' ) . '</label> ';
		echo '<input type="email" id="wpcap-service-email" name="wpcap_service_email" value="' . esc_attr( $email ) . '" autocomplete="email" required></p>';
		echo '<input type="hidden" name="wpcap_service_form" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		echo '</fieldset>';
	}

	/** Quantity field of a slot product: places, at most the resource capacity (and 20 per booking). */
	public static function quantity_args( $args, $product = null ) {
		$resource = self::product_resource( $product );
		if ( ! $resource || ! is_array( $args ) ) {
			return $args;
		}
		$args['max_value'] = min( ServiceBookings::MAX_QUANTITY, max( 1, (int) $resource->capacity ) );
		return $args;
	}

	/** Shop archives and product blocks link to the product page: the slot is chosen there. */
	public static function archive_url( $url, $product = null ) {
		return ( self::product_resource( $product ) && is_callable( array( $product, 'get_permalink' ) ) ) ? (string) $product->get_permalink() : $url;
	}

	public static function archive_text( $text, $product = null ) {
		return self::product_resource( $product ) ? __( 'Termin wählen', 'pass-captain' ) : $text;
	}

	/** No AJAX add-to-cart from archives for slot products. */
	public static function product_supports( $supports, $feature = '', $product = null ) {
		return ( 'ajax_add_to_cart' === $feature && self::product_resource( $product ) ) ? false : $supports;
	}

	/* ------------------------------------------------------------------ */
	/* Cart                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Store API `cart/add-item`: the optional request field `wpcap_service` ({slot_id, email, form})
	 * becomes cart item data, which add_cart_item_data() turns into a hold.
	 */
	public static function store_api_add_data( $data, $request = null ) {
		if ( ! is_array( $data ) || ! is_object( $request ) || ! is_callable( array( $request, 'get_param' ) ) ) {
			return $data;
		}
		$service = $request->get_param( self::CART_KEY );
		if ( is_array( $service ) ) {
			$data['cart_item_data']                         = (array) ( $data['cart_item_data'] ?? array() );
			$data['cart_item_data'][ self::CART_KEY . '_request' ] = array(
				'slot_id' => absint( $service['slot_id'] ?? 0 ),
				'email'   => sanitize_email( (string) ( is_scalar( $service['email'] ?? null ) ? $service['email'] : '' ) ),
				'form'    => sanitize_key( (string) ( is_scalar( $service['form'] ?? null ) ? $service['form'] : '' ) ),
			);
		}
		return $data;
	}

	/**
	 * Adding a slot product to the cart (classic form or Store API): reserves the chosen slot for the
	 * quantity and stores the booking on the cart line. Throwing refuses the add-to-cart with the message
	 * (classic: notice; Store API: error response).
	 */
	public static function add_cart_item_data( $data, $product_id = 0, $variation_id = 0, $quantity = 1 ) {
		$data     = is_array( $data ) ? $data : array();
		$product  = wc_get_product( absint( $variation_id ) ? absint( $variation_id ) : absint( $product_id ) );
		$resource = self::product_resource( $product );
		if ( ! $resource ) {
			return $data;
		}
		$input = $data[ self::CART_KEY . '_request' ] ?? null;
		unset( $data[ self::CART_KEY . '_request' ] );
		if ( ! is_array( $input ) ) {
			// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce's add-to-cart form has no nonce.
			$input = array(
				'slot_id' => absint( wp_unslash( $_REQUEST['wpcap_service_slot'] ?? 0 ) ),
				'email'   => sanitize_email( (string) wp_unslash( is_scalar( $_REQUEST['wpcap_service_email'] ?? null ) ? $_REQUEST['wpcap_service_email'] : '' ) ),
				'form'    => sanitize_key( (string) wp_unslash( is_scalar( $_REQUEST['wpcap_service_form'] ?? null ) ? $_REQUEST['wpcap_service_form'] : '' ) ),
			);
			// phpcs:enable WordPress.Security.NonceVerification
		}
		$slot_id = absint( $input['slot_id'] ?? 0 );
		$email   = (string) ( $input['email'] ?? '' );
		if ( ! $slot_id ) {
			self::refuse( __( 'Bitte wähle ein Zeitfenster.', 'pass-captain' ), 'wpcap_service_slot_missing', 400 );
		}
		if ( ! is_email( $email ) ) {
			self::refuse( __( 'Bitte gib eine gültige E-Mail-Adresse ein, z. B. name@example.com.', 'pass-captain' ), 'wpcap_service_email', 400 );
		}
		$slot = ServiceResources::slot( $slot_id );
		if ( ! $slot || (int) $slot->resource_id !== (int) $resource->resource_id ) {
			self::refuse( __( 'Dieses Zeitfenster gehört nicht zu diesem Produkt.', 'pass-captain' ), 'wpcap_service_slot_invalid', 400 );
		}
		$type_id = (int) $resource->ticket_type_id;
		$seller  = SellerSplit::add_to_cart_error( $type_id, array_keys( self::cart_types() ) );
		if ( '' !== $seller ) {
			self::refuse( $seller, 'wpcap_mixed_sellers', 400 );
		}
		$form = substr( preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) ( $input['form'] ?? '' ) ) ), 0, 64 );
		$key  = 'woocommerce-cart-' . ( '' !== $form ? $form : wp_generate_uuid4() ) . '-' . $slot_id;
		$hold = ServiceBookings::reserve( $slot_id, $email, max( 1, absint( $quantity ) ), 0, self::HOLD_MINUTES, $key, array( 'actor' => 'customer' ) );
		if ( is_wp_error( $hold ) ) {
			self::refuse( $hold->get_error_message(), (string) $hold->get_error_code(), (int) ( ( (array) $hold->get_error_data() )['status'] ?? 409 ) );
		}
		$booking_id = (int) $hold['booking_id'];
		if ( ! empty( $hold['reused'] ) && self::cart_line_of_booking( $booking_id ) ) {
			/* translators: %s: resource and start */
			self::refuse( sprintf( __( '„%s“ liegt bereits in deinem Warenkorb.', 'pass-captain' ), ServiceBookingFlow::describe( $slot ) ), 'wpcap_service_in_cart', 409 );
		}
		$data[ self::CART_KEY ] = array(
			'booking_id'  => $booking_id,
			'slot_id'     => $slot_id,
			'resource_id' => (int) $resource->resource_id,
			'email'       => $email,
			'quantity'    => max( 1, absint( $quantity ) ),
		);
		return $data;
	}

	/**
	 * Refuses an add-to-cart: Store API RouteException (error response), else an exception (classic notice).
	 *
	 * @return never
	 */
	private static function refuse( $message, $code, $status ) {
		if ( self::is_store_api_request() && class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( '' !== (string) $code ? (string) $code : 'wpcap_service_slot' ), esc_html( $message ), (int) ( $status ? $status : 409 ) );
		}
		throw new \Exception( esc_html( $message ) );
	}

	private static function is_store_api_request() {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		$wc = WC();
		return is_object( $wc ) && is_callable( array( $wc, 'is_store_api_request' ) ) && $wc->is_store_api_request();
	}

	/** Cart lines (key => item) of the current cart. */
	private static function cart_items() {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! $wc->cart || ! is_callable( array( $wc->cart, 'get_cart' ) ) ) {
			return array();
		}
		return (array) $wc->cart->get_cart();
	}

	/** Cart line key holding $booking_id, or ''. */
	private static function cart_line_of_booking( $booking_id ) {
		foreach ( self::cart_items() as $key => $item ) {
			if ( is_array( $item ) && (int) ( $item[ self::CART_KEY ]['booking_id'] ?? 0 ) === (int) $booking_id ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * Ticket types (tickets and slot price positions) in the cart => quantity. Also the quantities the
	 * WooCommerce checkout asks participant data for (Attendees, FE17-W2).
	 */
	public static function cart_types() {
		$types = OrderAdapter::cart_quantities();
		foreach ( self::cart_items() as $item ) {
			$type_id = is_array( $item ) && ! empty( $item['data'] ) ? self::product_ticket_type_id( $item['data'] ) : 0;
			if ( $type_id ) {
				$types[ $type_id ] = ( $types[ $type_id ] ?? 0 ) + absint( $item['quantity'] ?? 0 );
			}
		}
		return $types;
	}

	/** Shows the slot on the cart line (classic cart, mini cart, cart/checkout blocks). */
	public static function item_data( $item_data, $cart_item = array() ) {
		$service = is_array( $cart_item ) ? ( $cart_item[ self::CART_KEY ] ?? null ) : null;
		if ( ! is_array( $service ) ) {
			return $item_data;
		}
		$slot = ServiceResources::slot( absint( $service['slot_id'] ?? 0 ) );
		if ( $slot ) {
			$item_data   = is_array( $item_data ) ? $item_data : array();
			$item_data[] = array(
				'key'   => __( 'Termin', 'pass-captain' ),
				'value' => ServiceBookingFlow::describe( $slot ),
			);
		}
		return $item_data;
	}

	/** Removing a slot line from the cart releases its hold at once. */
	public static function removed_cart_item( $cart_item_key, $cart = null ) {
		if ( is_object( $cart ) && is_callable( array( $cart, 'get_cart_contents' ) ) ) {
			$contents = (array) $cart->get_cart_contents();
		} else {
			$contents = ( is_object( $cart ) && isset( $cart->cart_contents ) && is_array( $cart->cart_contents ) ) ? $cart->cart_contents : self::cart_items();
		}
		$booking  = absint( $contents[ $cart_item_key ][ self::CART_KEY ]['booking_id'] ?? 0 );
		if ( $booking ) {
			ServiceBookings::release_hold( $booking );
		}
	}

	/**
	 * Classic cart: a new quantity for a slot line re-reserves the slot with the new number of places
	 * (the old hold is released first). If that fails, the old quantity is held again and the change is
	 * refused with the reason.
	 */
	public static function validate_cart_update( $passed, $cart_item_key, $values, $quantity ) {
		$service = is_array( $values ) ? ( $values[ self::CART_KEY ] ?? null ) : null;
		if ( ! $passed || ! is_array( $service ) || absint( $quantity ) === absint( $values['quantity'] ?? 0 ) || absint( $quantity ) < 1 ) {
			return $passed;
		}
		$slot_id = absint( $service['slot_id'] ?? 0 );
		$email   = (string) ( $service['email'] ?? '' );
		ServiceBookings::release_hold( absint( $service['booking_id'] ?? 0 ) );
		$hold  = ServiceBookings::reserve( $slot_id, $email, absint( $quantity ), 0, self::HOLD_MINUTES, 'woocommerce-cart-' . wp_generate_uuid4() . '-' . $slot_id, array( 'actor' => 'customer' ) );
		$fresh = $hold;
		if ( is_wp_error( $hold ) ) {
			$fresh = ServiceBookings::reserve( $slot_id, $email, max( 1, absint( $values['quantity'] ?? 1 ) ), 0, self::HOLD_MINUTES, 'woocommerce-cart-' . wp_generate_uuid4() . '-' . $slot_id, array( 'actor' => 'customer' ) );
		}
		$cart = function_exists( 'WC' ) && is_object( WC() ) && WC()->cart ? WC()->cart : null;
		if ( is_array( $fresh ) && is_object( $cart ) && is_callable( array( $cart, 'get_cart_contents' ) ) && is_callable( array( $cart, 'set_cart_contents' ) ) ) {
			$contents = (array) $cart->get_cart_contents();
			if ( isset( $contents[ $cart_item_key ] ) ) {
				$contents[ $cart_item_key ][ self::CART_KEY ]['booking_id'] = (int) $fresh['booking_id'];
				$contents[ $cart_item_key ][ self::CART_KEY ]['quantity']   = is_wp_error( $hold ) ? absint( $values['quantity'] ?? 1 ) : absint( $quantity );
				$cart->set_cart_contents( $contents );
			}
		}
		if ( is_wp_error( $hold ) ) {
			wc_add_notice( $hold->get_error_message(), 'error' );
			return false;
		}
		return $passed;
	}

	/** Store API: the places of a slot line are fixed (remove the line and choose again). */
	public static function store_api_quantity_editable( $editable, $product = null, $cart_item = null ) {
		return ( is_array( $cart_item ) && isset( $cart_item[ self::CART_KEY ] ) ) ? false : $editable;
	}

	/** Store API update-item: a different quantity for a slot line is refused. */
	public static function store_api_validate_quantity( $valid, $quantity, $product = null, $cart_item = null ) {
		if ( is_wp_error( $valid ) || ! is_array( $cart_item ) || ! isset( $cart_item[ self::CART_KEY ] ) ) {
			return $valid;
		}
		if ( absint( $quantity ) === absint( $cart_item['quantity'] ?? 0 ) ) {
			return $valid;
		}
		$slot = ServiceResources::slot( absint( $cart_item[ self::CART_KEY ]['slot_id'] ?? 0 ) );
		/* translators: %s: resource and start */
		return new \WP_Error( 'wpcap_service_quantity', sprintf( __( 'Die Zahl der Plätze für „%s“ kann im Warenkorb nicht geändert werden. Entferne das Zeitfenster und wähle es mit der gewünschten Anzahl neu.', 'pass-captain' ), $slot ? ServiceBookingFlow::describe( $slot ) : '#' ) );
	}

	/** Classic cart/checkout validation. */
	public static function check_cart_items() {
		if ( self::is_store_api_request() ) {
			return;
		}
		foreach ( self::cart_errors() as $error ) {
			wc_add_notice( $error, 'error' );
		}
	}

	/** Cart/Checkout Blocks validation. */
	public static function store_api_cart_errors( $errors ) {
		if ( ! is_object( $errors ) || ! is_callable( array( $errors, 'add' ) ) ) {
			return;
		}
		foreach ( self::cart_errors() as $index => $error ) {
			$errors->add( 'wpcap_service_slot_unavailable_' . $index, $error );
		}
	}

	/**
	 * Errors of the slot lines in the cart (non-locking, like the ticket checks): a valid hold passes;
	 * a lapsed hold passes while the slot still has room for the line (checkout re-reserves it);
	 * otherwise the slot is reported as gone. Also the mixed-seller rule over tickets and slots.
	 *
	 * @return string[]
	 */
	public static function cart_errors() {
		$errors = array();
		$items  = self::cart_items();
		$has    = false;
		foreach ( $items as $item ) {
			$service = is_array( $item ) ? ( $item[ self::CART_KEY ] ?? null ) : null;
			if ( ! is_array( $service ) ) {
				if ( is_array( $item ) && ! empty( $item['data'] ) && self::product_resource( $item['data'] ) ) {
					$errors[] = __( 'Bitte wähle ein Zeitfenster.', 'pass-captain' );
				}
				continue;
			}
			$has   = true;
			$error = self::line_error( $service, absint( $item['quantity'] ?? 0 ) );
			if ( '' !== $error ) {
				$errors[] = $error;
			}
		}
		if ( $has && '' === SellerSplit::mixed_error( array_keys( OrderAdapter::cart_quantities() ) ) ) {
			$mixed = SellerSplit::mixed_error( array_keys( self::cart_types() ) );
			if ( '' !== $mixed ) {
				$errors[] = $mixed;
			}
		}
		return $errors;
	}

	/** Customer facing error of one slot line ('' when it can be ordered). */
	public static function line_error( array $service, $quantity ) {
		$slot = ServiceBookings::bookable_slot( absint( $service['slot_id'] ?? 0 ) );
		$name = $slot ? ServiceBookingFlow::describe( $slot ) : '#' . absint( $service['slot_id'] ?? 0 );
		/* translators: %s: resource and start */
		$gone    = sprintf( __( 'Das Zeitfenster „%s“ ist nicht mehr frei. Bitte entferne es aus dem Warenkorb und wähle ein anderes.', 'pass-captain' ), $name );
		$booking = ServiceBookings::get( absint( $service['booking_id'] ?? 0 ) );
		if ( $booking && 'held' === $booking->status && ! (int) $booking->order_id && ServiceBookings::is_active( $booking ) && (int) $booking->quantity === (int) $quantity && (int) $booking->slot_id === (int) ( $service['slot_id'] ?? 0 ) ) {
			return '';
		}
		if ( ! $slot || 'open' !== (string) $slot->status || (string) $slot->starts_at <= \PassCaptain\Clock::mysql() ) {
			return $gone;
		}
		$free = (int) $slot->capacity - ServiceBookings::booked( (int) $slot->slot_id ) - \PassCaptain\ServiceWaitlist::held_quantity( (int) $slot->slot_id );
		if ( $free < (int) $quantity ) {
			return $gone;
		}
		$rule = ServiceBookings::rule_error( $slot, (string) ( $service['email'] ?? '' ), 0, max( 1, (int) $quantity ) );
		return $rule ? $rule->get_error_message() : '';
	}

	/* ------------------------------------------------------------------ */
	/* Checkout                                                            */
	/* ------------------------------------------------------------------ */

	/** Copies the booking of a cart line to the order line (classic checkout and Store API). */
	public static function order_line_item( $item, $cart_item_key = '', $values = array() ) {
		$service = is_array( $values ) ? ( $values[ self::CART_KEY ] ?? null ) : null;
		if ( ! is_array( $service ) || ! is_object( $item ) || ! is_callable( array( $item, 'update_meta_data' ) ) ) {
			return;
		}
		$item->update_meta_data( self::ITEM_BOOKING, absint( $service['booking_id'] ?? 0 ) );
		$item->update_meta_data( self::ITEM_SLOT, absint( $service['slot_id'] ?? 0 ) );
		$slot = ServiceResources::slot( absint( $service['slot_id'] ?? 0 ) );
		if ( $slot ) {
			$item->update_meta_data( __( 'Termin', 'pass-captain' ), ServiceBookingFlow::describe( $slot ) );
		}
	}

	/** Whether an order line sells a slot (booking meta, or a slot product). */
	public static function is_slot_item( $item ) {
		if ( ! is_object( $item ) || ! is_callable( array( $item, 'get_meta' ) ) ) {
			return false;
		}
		return absint( $item->get_meta( self::ITEM_SLOT, true ) ) > 0 || ( is_callable( array( $item, 'get_product' ) ) && self::product_resource_id( $item->get_product() ) > 0 );
	}

	/**
	 * Called by OrderAdapter::reserve() after earlier unpaid Pass Captain orders of the WooCommerce
	 * order were cancelled: every slot line gets a valid, unlinked hold of its quantity for $email.
	 * A hold that lapsed or belonged to a cancelled attempt is reserved again (customer rules while
	 * unpaid; after a payment only capacity and collisions count, like a late payment).
	 *
	 * @return array|\WP_Error bookings: list of {booking_id, ticket_type_id, until, label}; regular: ticket
	 *                         types of ordinary ticket lines. WP_Error refuses the checkout.
	 */
	public static function prepare_bookings( $wc_order, $email, $after_payment = false ) {
		$out = array( 'bookings' => array(), 'regular' => array() );
		if ( ! is_object( $wc_order ) || ! is_callable( array( $wc_order, 'get_items' ) ) ) {
			return $out;
		}
		$paid  = $after_payment || ( is_callable( array( $wc_order, 'is_paid' ) ) && $wc_order->is_paid() );
		$actor = $paid ? 'system' : 'customer';
		foreach ( $wc_order->get_items( 'line_item' ) as $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( ! self::is_slot_item( $item ) ) {
				$type_id = OrderAdapter::product_ticket_type_id( $product );
				if ( $type_id ) {
					$out['regular'][ $type_id ] = true;
				}
				continue;
			}
			$quantity = absint( $item->get_quantity() );
			$slot_id  = absint( $item->get_meta( self::ITEM_SLOT, true ) );
			$name     = is_callable( array( $item, 'get_name' ) ) ? (string) $item->get_name() : '';
			if ( ! $slot_id ) {
				/* translators: %s: product name */
				return new \WP_Error( 'wpcap_service_slot_missing', sprintf( __( 'Für „%s“ fehlt die Auswahl des Zeitfensters.', 'pass-captain' ), '' !== $name ? $name : '#' . (int) $item->get_id() ) );
			}
			$slot     = ServiceResources::slot( $slot_id );
			$resource = $slot ? ServiceResources::resource( (int) $slot->resource_id ) : null;
			if ( ! $slot || ! $resource || ! (int) $resource->ticket_type_id || ! $quantity ) {
				return new \WP_Error( 'wpcap_slot_unavailable', __( 'Dieses Zeitfenster ist nicht mehr buchbar.', 'pass-captain' ), array( 'status' => 409 ) );
			}
			// A slot set without the checkout (admin editor, REST meta) must sell the price position of its line;
			// otherwise the booking would not be linked to the Pass Captain order of the line.
			$line_type = absint( $item->get_meta( OrderAdapter::ITEM_META, true ) );
			$line_type = $line_type ? $line_type : self::product_ticket_type_id( $product );
			if ( $line_type && $line_type !== (int) $resource->ticket_type_id ) {
				/* translators: %s: product name */
				return new \WP_Error( 'wpcap_service_slot_invalid', sprintf( __( 'Das Zeitfenster von „%s“ gehört nicht zu diesem Produkt.', 'pass-captain' ), '' !== $name ? $name : '#' . (int) $item->get_id() ), array( 'status' => 400 ) );
			}
			$booking =ServiceBookings::get( absint( $item->get_meta( self::ITEM_BOOKING, true ) ) );
			$usable  = $booking && 'held' === $booking->status && ! (int) $booking->order_id && ServiceBookings::is_active( $booking ) && (int) $booking->slot_id === $slot_id && (int) $booking->quantity === $quantity;
			if ( $usable && strtolower( (string) $booking->customer_email ) !== strtolower( (string) $email ) ) {
				$moved = ServiceBookings::change_hold_email( (int) $booking->booking_id, $email );
				if ( is_wp_error( $moved ) ) {
					return $moved;
				}
			}
			if ( ! $usable ) {
				if ( $booking ) {
					ServiceBookings::release_hold( (int) $booking->booking_id );
				}
				$attempt = absint( $wc_order->get_meta( OrderAdapter::ATTEMPT_META, true ) ) + 1;
				$hold    = ServiceBookings::reserve( $slot_id, $email, $quantity, 0, self::HOLD_MINUTES, 'woocommerce-' . $wc_order->get_id() . '-' . $item->get_id() . '-' . $attempt . '-' . wp_generate_uuid4(), array( 'actor' => $actor, 'skip_rate_limit' => true ) );
				if ( is_wp_error( $hold ) ) {
					return $hold;
				}
				$item->update_meta_data( self::ITEM_BOOKING, (int) $hold['booking_id'] );
				if ( is_callable( array( $item, 'save' ) ) ) {
					$item->save();
				}
				$booking = ServiceBookings::get( (int) $hold['booking_id'] );
			}
			$out['bookings'][] = array(
				'booking_id'     => (int) $booking->booking_id,
				'ticket_type_id' => (int) $resource->ticket_type_id,
				'until'          => (string) $slot->starts_at,
				'label'          => ServiceBookingFlow::describe( $slot ),
			);
		}
		return $out;
	}

	/**
	 * Trusted Orders::create() options for the Pass Captain order of one seller with ticket types
	 * $types: the bookings to link (ServiceBookingFlow::link_order()), and – when the order consists of
	 * slot lines only – door-sale rules for the price position (its own sales window and occurrence
	 * start do not apply, the booking rules do; like ServiceBookingFlow::checkout()).
	 */
	public static function core_internal( array $prepared, array $types ) {
		$ids     = array();
		$service = array();
		foreach ( (array) ( $prepared['bookings'] ?? array() ) as $row ) {
			if ( in_array( (int) $row['ticket_type_id'], array_map( 'intval', $types ), true ) ) {
				$ids[ (int) $row['booking_id'] ] = (string) $row['until'];
				$service[ (int) $row['ticket_type_id'] ] = true;
			}
		}
		if ( ! $ids ) {
			return array();
		}
		$internal = array( 'service_booking_ids' => $ids );
		$only     = true;
		foreach ( $types as $type_id ) {
			if ( empty( $service[ (int) $type_id ] ) || ! empty( $prepared['regular'][ (int) $type_id ] ) ) {
				$only = false;
			}
		}
		if ( $only ) {
			$internal['allow_door_sales'] = true;
		}
		return $internal;
	}

	/** Order note after the hold: which bookings belong to the order. */
	public static function note_bookings( $wc_order, array $prepared ) {
		$labels = array();
		foreach ( (array) ( $prepared['bookings'] ?? array() ) as $row ) {
			/* translators: 1: booking id, 2: resource and start */
			$labels[] = sprintf( __( 'Buchung #%1$d (%2$s)', 'pass-captain' ), (int) $row['booking_id'], (string) $row['label'] );
		}
		if ( $labels && is_object( $wc_order ) && is_callable( array( $wc_order, 'add_order_note' ) ) ) {
			/* translators: %s: list of bookings */
			$wc_order->add_order_note( sprintf( __( 'Pass Captain: Zeitfenster reserviert: %s.', 'pass-captain' ), implode( ', ', $labels ) ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Orders without checkout (admin order editor, REST) – FE17-W3        */
	/* ------------------------------------------------------------------ */

	/** Field name (per order line id) and nonce of the slot choice in the admin order editor. */
	const ADMIN_FIELD  = 'wpcap_service_slot_item';
	const ADMIN_NONCE  = 'wpcap_service_slot_nonce';
	const NONCE_ACTION = 'wpcap_wc_service_slot';
	/** Capability for choosing a slot in the order editor (the one WooCommerce requires for editing orders). */
	const ADMIN_CAP = 'edit_shop_orders';

	/**
	 * Booking of an order line that already belongs to a Pass Captain order or was confirmed: its slot
	 * can no longer be changed in the order editor (rebooking runs through the booking management).
	 * Null while the line has no booking, only an unlinked hold, or one that lapsed/was cancelled.
	 */
	public static function locked_booking( $item ) {
		$booking = is_object( $item ) && is_callable( array( $item, 'get_meta' ) ) ? ServiceBookings::get( absint( $item->get_meta( self::ITEM_BOOKING, true ) ) ) : null;
		if ( ! $booking || in_array( (string) $booking->status, array( 'expired', 'cancelled' ), true ) ) {
			return null;
		}
		return ( (int) $booking->order_id || 'held' !== (string) $booking->status ) ? $booking : null;
	}

	/** Places of a slot that are neither booked nor held for the waiting list. */
	private static function free_places( $slot ) {
		return (int) $slot->capacity - ServiceBookings::booked( (int) $slot->slot_id ) - \PassCaptain\ServiceWaitlist::held_quantity( (int) $slot->slot_id );
	}

	/**
	 * Non-locking check of a slot chosen without the checkout (order editor, REST meta), like the cart
	 * check: the slot belongs to the resource of the product, is bookable, open, in the future and has
	 * room for the places of the line ($own_booking: the line's current hold, whose places count as
	 * free). Customer booking rules do not apply (staff decision; a paid order books like a late
	 * payment). The binding reservation happens when the order is paid (OrderAdapter::reserve()).
	 *
	 * @return string Error message, '' when the slot can be used.
	 */
	public static function staff_slot_error( $slot_id, $resource_id, $quantity, $own_booking = 0 ) {
		$slot = ServiceBookings::bookable_slot( absint( $slot_id ) );
		if ( ! $slot || (int) $slot->resource_id !== (int) $resource_id ) {
			return __( 'Dieses Zeitfenster gehört nicht zu diesem Produkt.', 'pass-captain' );
		}
		$name = ServiceBookingFlow::describe( $slot );
		if ( 'open' !== (string) $slot->status || (string) $slot->starts_at <= \PassCaptain\Clock::mysql() ) {
			/* translators: %s: resource and start */
			return sprintf( __( 'Das Zeitfenster „%s“ ist nicht buchbar (geschlossen oder bereits begonnen).', 'pass-captain' ), $name );
		}
		$free = self::free_places( $slot );
		$own  = $own_booking ? ServiceBookings::get( absint( $own_booking ) ) : null;
		if ( $own && (int) $own->slot_id === (int) $slot->slot_id && ServiceBookings::is_active( $own ) ) {
			$free += (int) $own->quantity;
		}
		if ( $free < max( 1, (int) $quantity ) ) {
			/* translators: 1: resource and start, 2: free places, 3: places of the order line */
			return sprintf( __( 'Im Zeitfenster „%1$s“ sind nur noch %2$d Plätze frei, die Position braucht %3$d.', 'pass-captain' ), $name, max( 0, $free ), max( 1, (int) $quantity ) );
		}
		return '';
	}

	/** Open future slots of a resource (at most 100, chronological) plus the current choice, with resource name and event. */
	private static function admin_slot_rows( $resource_row, $current ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.*,r.event_id,r.name AS resource_name FROM %i s INNER JOIN %i r ON r.resource_id=s.resource_id WHERE s.resource_id=%d AND ( ( s.status='open' AND s.starts_at>%s ) OR s.slot_id=%d ) ORDER BY s.starts_at,s.slot_id LIMIT 101", $wpdb->prefix . 'wpcap_service_slots', $wpdb->prefix . 'wpcap_resources', (int) $resource_row->resource_id, \PassCaptain\Clock::mysql(), absint( $current ) ) );
	}

	/**
	 * Admin order editor (`woocommerce_after_order_itemmeta`): slot choice for a line of a time-slot
	 * product as long as its booking is not linked to a Pass Captain order. Lists the open future slots
	 * of the resource with free places; the current choice stays selectable.
	 */
	public static function admin_item_slot( $item_id, $item = null, $product = null ) {
		if ( ! self::active() || ! is_object( $item ) || ! is_callable( array( $item, 'get_meta' ) ) || ! current_user_can( self::ADMIN_CAP ) ) {
			return;
		}
		$product  = is_object( $product ) ? $product : ( is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null );
		$resource = self::product_resource( $product );
		$current  = absint( $item->get_meta( self::ITEM_SLOT, true ) );
		if ( ! $resource ) {
			return;
		}
		$locked = self::locked_booking( $item );
		echo '<div class="wpcap-wc-service-admin">';
		if ( $locked ) {
			/* translators: %d: booking id */
			echo '<p class="description">' . esc_html( sprintf( __( 'Zeitfenster gebucht (Buchung #%d). Umbuchen kannst du unter „Ressourcen & Zeitfenster“.', 'pass-captain' ), (int) $locked->booking_id ) ) . '</p></div>';
			return;
		}
		$quantity = max( 1, absint( is_callable( array( $item, 'get_quantity' ) ) ? $item->get_quantity() : 1 ) );
		$options  = array();
		foreach ( self::admin_slot_rows( $resource, $current ) as $slot ) {
			$free   = self::free_places( $slot );
			$usable = 'open' === (string) $slot->status && (string) $slot->starts_at > \PassCaptain\Clock::mysql() && $free > 0;
			if ( ! $usable && (int) $slot->slot_id !== $current ) {
				continue;
			}
			/* translators: 1: resource and start, 2: free places */
			$options[ (int) $slot->slot_id ] = sprintf( __( '%1$s (%2$d frei)', 'pass-captain' ), ServiceBookingFlow::describe( $slot ), max( 0, $free ) );
		}
		if ( $current && ! isset( $options[ $current ] ) ) {
			/* translators: %d: slot id */
			$options[ $current ] = sprintf( __( 'Zeitfenster #%d (nicht mehr vorhanden)', 'pass-captain' ), $current );
		}
		$id = 'wpcap-service-slot-' . absint( $item_id );
		echo '<p><label for="' . esc_attr( $id ) . '"><strong>' . esc_html__( 'Zeitfenster (Pass Captain)', 'pass-captain' ) . '</strong></label><br>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::ADMIN_FIELD . '[' . absint( $item_id ) . ']' ) . '">';
		echo '<option value="">' . esc_html__( '— Zeitfenster wählen —', 'pass-captain' ) . '</option>';
		foreach ( $options as $slot_id => $label ) {
			echo '<option value="' . (int) $slot_id . '"' . ( $slot_id === $current ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		/* translators: %d: places of the order line */
		echo '<p class="description">' . esc_html( sprintf( _n( 'Die Position bucht %d Platz. Gebucht wird, sobald die Bestellung bezahlt ist; die Kapazität wird beim Speichern geprüft.', 'Die Position bucht %d Plätze. Gebucht wird, sobald die Bestellung bezahlt ist; die Kapazität wird beim Speichern geprüft.', $quantity, 'pass-captain' ), $quantity ) ) . '</p>';
		echo '<input type="hidden" name="' . esc_attr( self::ADMIN_NONCE ) . '" value="' . esc_attr( wp_create_nonce( self::NONCE_ACTION ) ) . '">';
		echo '</div>';
	}

	/**
	 * `woocommerce_saved_order_items` (order editor: "Save" of the items via AJAX and the full order
	 * form): stores the chosen slot as line meta `_wpcap_service_slot_id` after capability, nonce and
	 * capacity checks. A changed slot releases an unlinked hold of the line (re-reserved on payment).
	 * When the order is already paid and has no Pass Captain order yet (e.g. refused earlier with
	 * `wpcap_service_slot_missing`), the tickets are issued right away like for a paid checkout order.
	 *
	 * @param int   $order_id WooCommerce order.
	 * @param array $items    Posted order item fields (parsed form).
	 */
	public static function admin_save_item_slots( $order_id, $items = array() ) {
		self::save_item_slots( $order_id, $items );
	}

	/**
	 * Does the work of admin_save_item_slots().
	 *
	 * @return array{saved:int[],errors:string[]} Saved line ids and refusals.
	 */
	public static function save_item_slots( $order_id, $items = array() ) {
		$out    = array( 'saved' => array(), 'errors' => array() );
		$items  = is_array( $items ) ? $items : array();
		$posted = isset( $items[ self::ADMIN_FIELD ] ) && is_array( $items[ self::ADMIN_FIELD ] ) ? $items[ self::ADMIN_FIELD ] : null;
		if ( null === $posted || ! self::active() ) {
			return $out;
		}
		if ( ! current_user_can( self::ADMIN_CAP ) ) {
			$out['errors'][] = __( 'Du darfst Zeitfenster von Bestellungen nicht ändern.', 'pass-captain' );
			return $out;
		}
		$nonce = isset( $items[ self::ADMIN_NONCE ] ) && is_scalar( $items[ self::ADMIN_NONCE ] ) ? sanitize_text_field( (string) $items[ self::ADMIN_NONCE ] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			$out['errors'][] = __( 'Die Sitzung ist abgelaufen. Bitte lade die Bestellung neu und wähle das Zeitfenster erneut.', 'pass-captain' );
			self::admin_error( $out['errors'][0] );
			return $out;
		}
		$wc_order = wc_get_order( absint( $order_id ) );
		if ( ! $wc_order || ! is_callable( array( $wc_order, 'get_items' ) ) ) {
			return $out;
		}
		$changed = false;
		foreach ( $wc_order->get_items( 'line_item' ) as $item ) {
			$item_id = (int) $item->get_id();
			if ( ! isset( $posted[ $item_id ] ) ) {
				continue;
			}
			$slot_id  = absint( is_scalar( $posted[ $item_id ] ) ? $posted[ $item_id ] : 0 );
			$current  = absint( $item->get_meta( self::ITEM_SLOT, true ) );
			$resource = self::product_resource( is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null );
			if ( ! $resource || $slot_id === $current || ! $slot_id ) {
				continue; // An empty choice keeps the line as it is (it is refused on payment while no slot is set).
			}
			$name = is_callable( array( $item, 'get_name' ) ) ? (string) $item->get_name() : '#' . $item_id;
			if ( self::locked_booking( $item ) ) {
				/* translators: %s: product name */
				$out['errors'][] = sprintf( __( 'Das Zeitfenster von „%s“ ist bereits gebucht und kann hier nicht geändert werden. Umbuchen kannst du unter „Ressourcen & Zeitfenster“.', 'pass-captain' ), $name );
				continue;
			}
			$own   = absint( $item->get_meta( self::ITEM_BOOKING, true ) );
			$error = self::staff_slot_error( $slot_id, (int) $resource->resource_id, absint( $item->get_quantity() ), $own );
			if ( '' !== $error ) {
				/* translators: 1: product name, 2: reason */
				$out['errors'][] = sprintf( __( 'Zeitfenster für „%1$s“ nicht gespeichert: %2$s', 'pass-captain' ), $name, $error );
				continue;
			}
			if ( $own ) {
				ServiceBookings::release_hold( $own );
				$item->delete_meta_data( self::ITEM_BOOKING );
			}
			$slot = ServiceResources::slot( $slot_id );
			$item->update_meta_data( self::ITEM_SLOT, (string) $slot_id );
			$item->update_meta_data( __( 'Termin', 'pass-captain' ), ServiceBookingFlow::describe( $slot ) );
			$item->save();
			$out['saved'][] = $item_id;
			$changed        = true;
			/* translators: 1: product name, 2: resource and start */
			$wc_order->add_order_note( sprintf( __( 'Pass Captain: Zeitfenster für „%1$s“ gewählt: %2$s.', 'pass-captain' ), $name, ServiceBookingFlow::describe( $slot ) ) );
			Audit::record( 'woocommerce_service_slot_set', 'woocommerce_order', (int) $wc_order->get_id(), array( 'item_id' => $item_id, 'slot_id' => $slot_id, 'previous_slot_id' => $current ) );
		}
		foreach ( $out['errors'] as $error ) {
			self::admin_error( $error );
			$wc_order->add_order_note( 'Pass Captain: ' . $error );
		}
		if ( $changed && is_callable( array( $wc_order, 'is_paid' ) ) && $wc_order->is_paid() && ! OrderAdapter::core_order_ids( $wc_order ) ) {
			OrderAdapter::sync_paid_order( (int) $wc_order->get_id() );
		}
		return $out;
	}

	/**
	 * `woocommerce_rest_pre_insert_shop_order_object`: REST orders may carry the slot as line meta
	 * `_wpcap_service_slot_id`. A slot of another resource, a closed or past slot or one without room
	 * for the line's places is refused with HTTP 400 (non-locking, like the order editor). Lines whose
	 * booking is already linked are not checked again; lines without a slot stay allowed and are refused
	 * with `wpcap_service_slot_missing` when the order is paid.
	 */
	public static function rest_validate_order( $order ) {
		if ( is_wp_error( $order ) || ! is_object( $order ) || ! is_callable( array( $order, 'get_items' ) ) || ! self::active() ) {
			return $order;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$slot_id  = absint( $item->get_meta( self::ITEM_SLOT, true ) );
			$resource = self::product_resource( is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null );
			if ( ! $slot_id || ! $resource || self::locked_booking( $item ) ) {
				continue;
			}
			$error = self::staff_slot_error( $slot_id, (int) $resource->resource_id, absint( $item->get_quantity() ), absint( $item->get_meta( self::ITEM_BOOKING, true ) ) );
			if ( '' !== $error ) {
				return new \WP_Error( 'wpcap_service_slot_invalid', $error, array( 'status' => 400 ) );
			}
			$slot = ServiceResources::slot( $slot_id );
			if ( $slot && '' === (string) $item->get_meta( __( 'Termin', 'pass-captain' ), true ) ) {
				$item->update_meta_data( __( 'Termin', 'pass-captain' ), ServiceBookingFlow::describe( $slot ) );
			}
		}
		return $order;
	}

	/* ------------------------------------------------------------------ */
	/* Refunds                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * `wpcap_refund_completed`: a refund booked on a WooCommerce Pass Captain order (WooCommerce refund
	 * with quantities) cancels or shrinks the bookings whose tickets it refunded.
	 */
	public static function on_refund_completed( $refund_id, $order_id = 0 ) {
		$order = Orders::get( absint( $order_id ) );
		if ( $order && 'woocommerce' === (string) $order->payment_provider ) {
			ServiceBookings::release_refunded_tickets( (int) $order->order_id );
		}
	}

	/**
	 * Tickets a WooCommerce refund should take first: for every refunded line of a slot booking, the
	 * booking's own valid tickets (as many as the refunded quantity). OrderAdapter::refund_plans() picks
	 * these before other tickets of the same type, so the refund hits the booking of the refunded line.
	 *
	 * @return int[]
	 */
	public static function refund_preferred_tickets( $refund ) {
		global $wpdb;
		$out = array();
		if ( ! is_object( $refund ) || ! is_callable( array( $refund, 'get_items' ) ) ) {
			return $out;
		}
		foreach ( $refund->get_items( 'line_item' ) as $refund_item ) {
			$qty         = abs( (int) $refund_item->get_quantity() );
			$original_id = absint( $refund_item->get_meta( '_refunded_item_id', true ) );
			$original    = ( $qty && $original_id && class_exists( '\WC_Order_Factory' ) ) ? \WC_Order_Factory::get_order_item( $original_id ) : null;
			$booking     = $original ? ServiceBookings::get( absint( $original->get_meta( self::ITEM_BOOKING, true ) ) ) : null;
			$ids         = $booking ? array_values( array_filter( array_map( 'absint', (array) json_decode( (string) $booking->ticket_ids, true ) ) ) ) : array();
			if ( ! $ids ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built for the integer list.
			$valid = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT ticket_id FROM %i WHERE refunded=0 AND ticket_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY ticket_id DESC', array_merge( array( $wpdb->prefix . 'wpcap_tickets' ), $ids ) ) ) );
			$out   = array_merge( $out, array_slice( $valid, 0, $qty ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Filter `wpcap_service_refund_external` (Services\Refunder): a service booking refund of a
	 * WooCommerce order becomes a WooCommerce refund of the booking's order line, paid back through the
	 * gateway (refund_payment) and then recorded in the ledger by OrderAdapter::sync_refund(). Idempotent
	 * per $key (order meta REFUND_MAP_META). Gateways without automatic refunds, and refunds above the
	 * approval threshold requested by customers, get an order note for a manual refund in WooCommerce and
	 * answer status `pending_approval` (no retry).
	 *
	 * @return array|\WP_Error|null
	 */
	public static function refund_external( $result, $order_id, $ticket_ids = array(), $amount_minor = null, $reason = '', $key = '', $actor = 'system' ) {
		if ( null !== $result ) {
			return $result;
		}
		$core = Orders::get( absint( $order_id ) );
		$wc   = $core ? OrderAdapter::wc_order_for_core( (int) $core->order_id ) : null;
		if ( ! $core || ! $wc ) {
			return null;
		}
		$ticket_ids = array_values( array_filter( array_map( 'absint', (array) $ticket_ids ) ) );
		$map        = $wc->get_meta( self::REFUND_MAP_META, true );
		$map        = is_array( $map ) ? $map : array();
		$hash       = substr( hash( 'sha256', (string) $key ), 0, 32 );
		if ( isset( $map[ $hash ] ) ) {
			return self::refund_result( $wc, $core, (array) $map[ $hash ] );
		}
		$lines = self::refund_lines( $wc, $core, $ticket_ids, $amount_minor, (string) $key );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}
		$amount   = (int) $lines['amount_minor'];
		$decimals = OrderAdapter::currency_decimals( $wc->get_currency() );
		$money    = number_format( $amount / ( 10 ** $decimals ), $decimals, ',', '.' ) . ' ' . $wc->get_currency();
		$threshold = (int) Settings::get( 'refund_approval_threshold' );
		$staff     = in_array( $actor, array( 'admin', 'partner' ), true ) && current_user_can( Refunds::APPROVE_CAP );
		$manual    = '';
		if ( $threshold > 0 && (int) $core->refunded_minor + $amount > $threshold && ! $staff ) {
			/* translators: 1: reason, 2: amount */
			$manual = sprintf( __( 'Pass Captain: Die Erstattung für „%1$s“ über %2$s wartet auf Freigabe (Freigabegrenze). Bitte prüfen und in WooCommerce erstatten.', 'pass-captain' ), $reason, $money );
		} elseif ( ! self::gateway_refunds( $wc ) ) {
			/* translators: 1: reason, 2: amount */
			$manual = sprintf( __( 'Pass Captain: „%1$s“ – die Zahlart erstattet nicht automatisch. Bitte %2$s in WooCommerce manuell erstatten (Position mit Menge, damit die Tickets widerrufen werden).', 'pass-captain' ), $reason, $money );
		}
		if ( '' !== $manual ) {
			$map[ $hash ] = array( 'manual' => $amount );
			$wc->update_meta_data( self::REFUND_MAP_META, $map );
			$wc->save();
			$wc->add_order_note( $manual );
			Audit::record( 'woocommerce_service_refund_manual', 'order', (int) $core->order_id, array( 'wc_order_id' => (int) $wc->get_id(), 'amount_minor' => $amount ) );
			return self::refund_result( $wc, $core, $map[ $hash ] );
		}
		if ( ! function_exists( 'wc_create_refund' ) ) {
			return new \WP_Error( 'wpcap_refund_woocommerce', __( 'WooCommerce-Bestellungen bitte in WooCommerce erstatten; die Tickets werden automatisch widerrufen.', 'pass-captain' ), array( 'status' => 409 ) );
		}
		$refund = wc_create_refund(
			array(
				'amount'         => number_format( $amount / ( 10 ** $decimals ), $decimals, '.', '' ),
				'reason'         => (string) $reason,
				'order_id'       => (int) $wc->get_id(),
				'line_items'     => $lines['line_items'],
				'refund_payment' => true,
				'restock_items'  => false,
			)
		);
		$message = is_wp_error( $refund ) ? $refund->get_error_message() : '';
		if ( is_wp_error( $refund ) || ! is_object( $refund ) ) {
			/* translators: 1: reason, 2: error message */
			$wc->add_order_note( sprintf( __( 'Pass Captain: Erstattung für „%1$s“ in WooCommerce fehlgeschlagen: %2$s. Sie wird automatisch wiederholt.', 'pass-captain' ), $reason, \PassCaptain\Redact::text( $message, false ) ) );
			return new \WP_Error( 'wpcap_refund_woocommerce_failed', '' !== $message ? $message : __( 'Die Erstattung in WooCommerce ist fehlgeschlagen.', 'pass-captain' ), array( 'status' => 502, 'retryable' => true ) );
		}
		$fresh = wc_get_order( (int) $wc->get_id() );
		$wc    = is_object( $fresh ) ? $fresh : $wc;
		$map   = $wc->get_meta( self::REFUND_MAP_META, true );
		$map   = is_array( $map ) ? $map : array();
		$map[ $hash ] = array( 'refund_id' => (int) $refund->get_id() );
		$wc->update_meta_data( self::REFUND_MAP_META, $map );
		$wc->save();
		return self::refund_result( $wc, $core, $map[ $hash ] );
	}

	/** Ledger row of a WooCommerce refund (recording it now if the adapter has not yet), or the manual marker. */
	private static function refund_result( $wc, $core, array $entry ) {
		global $wpdb;
		if ( isset( $entry['manual'] ) ) {
			return array( 'refund_id' => 0, 'order_id' => (int) $core->order_id, 'status' => 'pending_approval', 'amount_minor' => (int) $entry['manual'], 'currency' => (string) $core->currency, 'manual' => true );
		}
		$refund_id = absint( $entry['refund_id'] ?? 0 );
		$find      = static function () use ( $wpdb, $core, $refund_id ) {
			return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key=%s', $wpdb->prefix . 'wpcap_refunds', hash( 'sha256', 'external-refund|' . (int) $core->order_id . '|woocommerce-refund-' . $refund_id ) ), ARRAY_A );
		};
		$row = $find();
		if ( ! $row ) {
			OrderAdapter::sync_refund( (int) $wc->get_id(), $refund_id );
			$row = $find();
		}
		return $row ? $row : \PassCaptain\Errors::busy();
	}

	/** Whether the gateway of the order can refund automatically (unknown gateway list: assume yes). */
	private static function gateway_refunds( $wc_order ) {
		$method = is_callable( array( $wc_order, 'get_payment_method' ) ) ? (string) $wc_order->get_payment_method() : '';
		if ( '' === $method ) {
			return false;
		}
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! is_callable( array( $wc, 'payment_gateways' ) ) ) {
			return true;
		}
		$gateways = $wc->payment_gateways();
		$list     = ( is_object( $gateways ) && is_callable( array( $gateways, 'payment_gateways' ) ) ) ? (array) $gateways->payment_gateways() : array();
		$gateway  = $list[ $method ] ?? null;
		return is_object( $gateway ) && is_callable( array( $gateway, 'supports' ) ) && $gateway->supports( 'refunds' );
	}

	/**
	 * WooCommerce refund lines for tickets (the lines of the bookings holding them, else lines of the
	 * tickets' type) or an amount (the line of the booking named in $key, without quantity). Gross
	 * amounts come from the Pass Captain order (= WooCommerce line totals); net and tax are split in
	 * the proportion of the line.
	 *
	 * @return array|\WP_Error amount_minor, line_items.
	 */
	private static function refund_lines( $wc, $core, array $ticket_ids, $amount_minor, $key ) {
		global $wpdb;
		$items   = array();
		$by_book = array();
		foreach ( $wc->get_items( 'line_item' ) as $item ) {
			$items[ (int) $item->get_id() ] = $item;
			$booking_id = absint( $item->get_meta( self::ITEM_BOOKING, true ) );
			if ( $booking_id ) {
				$by_book[ $booking_id ] = (int) $item->get_id();
			}
		}
		$parts = array(); // item id => [qty, gross minor]
		if ( $ticket_ids ) {
			$left = $ticket_ids;
			foreach ( $by_book as $booking_id => $item_id ) {
				$booking = ServiceBookings::get( $booking_id );
				$own     = $booking ? array_values( array_intersect( $left, array_map( 'absint', (array) json_decode( (string) $booking->ticket_ids, true ) ) ) ) : array();
				if ( $own ) {
					$parts[ $item_id ] = array( count( $own ), Refunds::gross_for_tickets( $core, $own ) );
					$left              = array_values( array_diff( $left, $own ) );
				}
			}
			if ( $left ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built for the integer list.
				$types = $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_id,ticket_type_id FROM %i WHERE order_id=%d AND ticket_id IN (' . implode( ',', array_fill( 0, count( $left ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'wpcap_tickets', (int) $core->order_id ), $left ) ) );
				foreach ( (array) $types as $row ) {
					foreach ( $items as $item_id => $item ) {
						if ( absint( $item->get_meta( OrderAdapter::ITEM_META, true ) ) === (int) $row->ticket_type_id ) {
							$parts[ $item_id ] = array( ( $parts[ $item_id ][0] ?? 0 ) + 1, ( $parts[ $item_id ][1] ?? 0 ) + Refunds::gross_for_tickets( $core, array( (int) $row->ticket_id ) ) );
							break;
						}
					}
				}
			}
		} elseif ( null !== $amount_minor && (int) $amount_minor > 0 ) {
			$item_id = 0;
			if ( preg_match( '/service-(?:booking|rebook)-(\d+)/', $key, $m ) && isset( $by_book[ (int) $m[1] ] ) ) {
				$item_id = $by_book[ (int) $m[1] ];
			} elseif ( $by_book ) {
				$item_id = (int) reset( $by_book );
			}
			$amount = min( (int) $amount_minor, max( 0, (int) $core->total_minor - (int) $core->refunded_minor ) );
			if ( $item_id && $amount > 0 ) {
				$parts[ $item_id ] = array( 0, $amount );
			}
		}
		if ( ! $parts ) {
			return new \WP_Error( 'wpcap_service_refund_empty', __( 'Für diese Buchung gibt es nichts zu erstatten.', 'pass-captain' ), array( 'status' => 409 ) );
		}
		$decimals = OrderAdapter::currency_decimals( $wc->get_currency() );
		$factor   = 10 ** $decimals;
		$lines    = array();
		$total    = 0;
		foreach ( $parts as $item_id => list( $qty, $gross ) ) {
			$item       = $items[ $item_id ];
			$line_gross = (int) round( ( (float) $item->get_total() + (float) $item->get_total_tax() ) * $factor );
			$ratio      = $line_gross > 0 ? min( 1, $gross / $line_gross ) : 0;
			$taxes      = array();
			$tax_sum    = 0;
			$item_taxes = is_callable( array( $item, 'get_taxes' ) ) ? (array) ( $item->get_taxes()['total'] ?? array() ) : array();
			foreach ( $item_taxes as $rate_id => $tax ) {
				$part               = (int) round( (float) $tax * $factor * $ratio );
				$taxes[ $rate_id ]  = number_format( $part / $factor, $decimals, '.', '' );
				$tax_sum           += $part;
			}
			$lines[ $item_id ] = array(
				'qty'          => (int) $qty,
				'refund_total' => number_format( ( $gross - $tax_sum ) / $factor, $decimals, '.', '' ),
				'refund_tax'   => $taxes,
			);
			$total += (int) $gross;
		}
		return array( 'amount_minor' => $total, 'line_items' => $lines );
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Order cell of the booking list: Pass Captain order number plus, for orders paid in WooCommerce,
	 * a link to the WooCommerce order (HPOS: get_edit_order_url(), else the post editor). Escaped HTML.
	 */
	public static function admin_order_cell( $core_order_id ) {
		$core_order_id = absint( $core_order_id );
		if ( ! $core_order_id ) {
			return '—';
		}
		$html = '#' . $core_order_id;
		$core = Orders::get( $core_order_id );
		if ( ! $core || 'woocommerce' !== (string) $core->payment_provider || ! class_exists( '\\WooCommerce' ) ) {
			return $html;
		}
		$wc = OrderAdapter::wc_order_for_core( $core_order_id );
		if ( ! $wc ) {
			return $html;
		}
		$url = is_callable( array( $wc, 'get_edit_order_url' ) ) ? (string) $wc->get_edit_order_url() : admin_url( 'post.php?post=' . (int) $wc->get_id() . '&action=edit' );
		/* translators: %d: WooCommerce order id */
		return $html . ' · <a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'WooCommerce #%d', 'pass-captain' ), (int) $wc->get_id() ) ) . '</a>';
	}
}
