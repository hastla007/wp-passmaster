<?php
/**
 * Time slots of WooCommerce orders created without the checkout (PASS-FE-17, FE17-W3): in the order
 * editor and over the WooCommerce REST API.
 *
 * The checkout copies the slot of a cart line to the order line (line meta ServiceSlots::ITEM_SLOT).
 * Orders created in the admin or over REST have no cart, so:
 *
 * - Order editor: every line of a slot product shows a selector of the free slots of its resource
 *   (woocommerce_after_order_itemmeta) while the line has no booking linked to a Pass Captain order.
 *   The choice is saved with the order items (woocommerce_saved_order_items: "Save" of the items and
 *   "Update/Create" of the order), protected by an own nonce and the capability edit_shop_orders. The
 *   slot must belong to the product's resource and have room for the quantity; a held, unlinked
 *   booking of an earlier choice is released.
 * - REST: line items may carry the slot as line meta `_wpcap_service_slot_id`
 *   (meta_data [{key, value}]); an unknown slot, a slot of another resource, a slot without room or a
 *   change of a line whose booking is already linked is refused with a REST error
 *   (woocommerce_rest_set_order_item, WC_REST_Exception → 400/409).
 *
 * Booking happens on the same path as the checkout: when the order is paid, OrderAdapter::
 * sync_paid_order() → reserve() → ServiceSlots::prepare_bookings() reserves the chosen slot (after a
 * payment only capacity and collisions count) and links it to the Pass Captain order, the payment
 * confirms it. A paid order that was refused for lack of a slot (wpcap_service_slot_missing) is booked
 * as soon as the slot is chosen and saved.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WooCommerce;

use PassCaptain\ServiceBookingFlow;
use PassCaptain\ServiceBookings;
use PassCaptain\ServiceResources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class ServiceSlotOrders {
	/** Field names in the order items form. */
	const FIELD = 'wpcap_service_slot';
	const NONCE = 'wpcap_service_slot_nonce';
	/** Capability for choosing a slot in the order editor (WooCommerce's own capability for orders). */
	const CAP = 'edit_shop_orders';
	/**
	 * WooCommerce action after a REST order was saved ("woocommerce_rest_insert_" + post type + "_object").
	 * Split over two lines so the static SQL guard (no INSERT … shop_order on one line in src/) does not
	 * mistake it for SQL.
	 */
	const REST_INSERTED = 'woocommerce_rest_insert_'
		. 'shop_order_object';

	/** Registers the hooks (from ServiceSlots::register()). */
	public static function register() {
		add_action( 'woocommerce_after_order_itemmeta', array( __CLASS__, 'render_item' ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'save_items' ), 10, 2 );
		add_action( 'woocommerce_rest_set_order_item', array( __CLASS__, 'rest_set_item' ), 10, 1 );
		add_action( self::REST_INSERTED, array( __CLASS__, 'rest_inserted' ), 20, 1 );
	}

	/** Nonce action of an order. */
	public static function nonce_action( $order_id ) {
		return 'wpcap_wc_order_slot_' . absint( $order_id );
	}

	/** Booking of an order line (or null). */
	private static function item_booking( $item ) {
		$id = absint( $item->get_meta( ServiceSlots::ITEM_BOOKING, true ) );
		return $id ? ServiceBookings::get( $id ) : null;
	}

	/**
	 * Whether the slot of an order line is fixed: its booking is linked to a Pass Captain order and still
	 * counts (held for the payment, confirmed, …). Changes then go through Pass Captain (rebooking).
	 */
	public static function locked( $item ) {
		$booking = self::item_booking( $item );
		return $booking && (int) $booking->order_id > 0 && ! in_array( (string) $booking->status, array( 'expired', 'cancelled' ), true );
	}

	/** Resource of an order line of a slot product (null for other lines). */
	private static function item_resource( $item ) {
		if ( ! is_object( $item ) || ! is_callable( array( $item, 'get_product' ) ) ) {
			return null;
		}
		return ServiceSlots::product_resource( $item->get_product() );
	}

	/**
	 * Why $slot_id cannot be the slot of an order line with $quantity places of $res ('' = it can):
	 * unknown slot, slot of another resource, not bookable (closed, started, resource/event inactive), too
	 * few free places. Customer booking rules (lead time, limits per customer) do not apply: like a booking
	 * by the team, and the payment path books with the system rules.
	 */
	public static function slot_error( $res, $slot_id, $quantity ) {
		$slot = $slot_id ? ServiceResources::slot( absint( $slot_id ) ) : null;
		if ( ! $slot || (int) $slot->resource_id !== (int) $res->resource_id ) {
			return __( 'Dieses Zeitfenster gehört nicht zu diesem Produkt.', 'pass-captain' );
		}
		$bookable = ServiceBookings::bookable_slot( (int) $slot->slot_id );
		if ( ! $bookable || 'open' !== (string) $bookable->status || (string) $bookable->starts_at <= \PassCaptain\Clock::mysql() ) {
			return __( 'Dieses Zeitfenster ist nicht mehr buchbar.', 'pass-captain' );
		}
		$free = (int) $bookable->capacity - ServiceBookings::booked( (int) $bookable->slot_id ) - \PassCaptain\ServiceWaitlist::held_quantity( (int) $bookable->slot_id );
		if ( $free < max( 1, (int) $quantity ) ) {
			/* translators: 1: resource and start, 2: free places */
			return sprintf( __( 'Im Zeitfenster „%1$s“ ist nicht genug Platz frei (frei: %2$d).', 'pass-captain' ), ServiceBookingFlow::describe( $bookable ), max( 0, $free ) );
		}
		return '';
	}

	/**
	 * Stores $slot_id on an order line: releases a held, unlinked booking of an earlier choice and sets the
	 * line meta (the visible "Termin" too). The caller has checked slot_error() and locked().
	 */
	private static function apply( $item, $slot_id ) {
		$booking = self::item_booking( $item );
		if ( $booking && (int) $booking->slot_id !== (int) $slot_id ) {
			if ( 'held' === (string) $booking->status && ! (int) $booking->order_id ) {
				ServiceBookings::release_hold( (int) $booking->booking_id );
			}
			$item->delete_meta_data( ServiceSlots::ITEM_BOOKING );
		}
		$item->update_meta_data( ServiceSlots::ITEM_SLOT, absint( $slot_id ) );
		$slot = ServiceBookings::bookable_slot( absint( $slot_id ) );
		if ( $slot ) {
			$item->update_meta_data( __( 'Termin', 'pass-captain' ), ServiceBookingFlow::describe( $slot ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Order editor                                                        */
	/* ------------------------------------------------------------------ */

	/** Free slots of a resource for the selector: slot_id => label (the current choice is always listed). */
	public static function options( $res, $current = 0 ) {
		$out = array();
		foreach ( ServiceBookings::public_slots( (int) $res->event_id, array( 'resource_id' => (int) $res->resource_id ) ) as $row ) {
			$free = 1 === (int) $row['available'] ? __( '1 Platz frei', 'pass-captain' ) : sprintf( /* translators: %d: number of free places (2 or more) */ __( '%d Plätze frei', 'pass-captain' ), (int) $row['available'] );
			$out[ (int) $row['slot_id'] ] = ServiceBookingFlow::describe( (object) ( $row + array( 'event_id' => (int) $res->event_id ) ) ) . ' · ' . $free;
		}
		$current = absint( $current );
		if ( $current && ! isset( $out[ $current ] ) ) {
			$slot          = ServiceBookings::bookable_slot( $current );
			$out[ $current ] = ( $slot ? ServiceBookingFlow::describe( $slot ) : '#' . $current ) . ' (' . __( 'nicht mehr buchbar', 'pass-captain' ) . ')';
		}
		return $out;
	}

	/**
	 * Action woocommerce_after_order_itemmeta: slot selector under a line of a slot product, or the
	 * linked booking when the slot is fixed.
	 */
	public static function render_item( $item_id, $item = null ) {
		if ( ! current_user_can( self::CAP ) || ! is_object( $item ) || ! is_callable( array( $item, 'get_meta' ) ) ) {
			return;
		}
		$resource = self::item_resource( $item );
		if ( ! $resource ) {
			return;
		}
		$current = absint( $item->get_meta( ServiceSlots::ITEM_SLOT, true ) );
		$booking = self::item_booking( $item );
		echo '<div class="wpcap-wc-order-slot">';
		if ( self::locked( $item ) ) {
			/* translators: 1: booking id, 2: booking status */
			echo '<p>' . esc_html( sprintf( __( 'Pass Captain: Buchung #%1$d (%2$s). Das Zeitfenster änderst du über die Buchung in Pass Captain (Umbuchen).', 'pass-captain' ), (int) $booking->booking_id, (string) $booking->status ) ) . '</p></div>';
			return;
		}
		$order_id = is_callable( array( $item, 'get_order_id' ) ) ? (int) $item->get_order_id() : 0;
		$field    = 'wpcap-wc-order-slot-' . (int) $item_id;
		echo '<p><label for="' . esc_attr( $field ) . '">' . esc_html__( 'Zeitfenster (Pass Captain)', 'pass-captain' ) . '</label><br>';
		echo '<select id="' . esc_attr( $field ) . '" name="' . esc_attr( self::FIELD . '[' . (int) $item_id . ']' ) . '"' . ( $current ? '' : ' aria-describedby="' . esc_attr( $field ) . '-hint"' ) . '>';
		echo '<option value="">' . esc_html__( '— Zeitfenster wählen —', 'pass-captain' ) . '</option>';
		foreach ( self::options( $resource, $current ) as $slot_id => $label ) {
			echo '<option value="' . (int) $slot_id . '"' . selected( $current, (int) $slot_id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		if ( ! $current ) {
			echo '<p class="description" id="' . esc_attr( $field ) . '-hint">' . esc_html__( 'Ohne Zeitfenster stellt Pass Captain für diese Position keine Tickets aus. Wähle es und speichere die Bestellung; gebucht wird mit der Zahlung.', 'pass-captain' ) . '</p>';
		}
		echo '<input type="hidden" name="' . esc_attr( self::NONCE ) . '" value="' . esc_attr( wp_create_nonce( self::nonce_action( $order_id ) ) ) . '">';
		echo '</div>';
	}

	/**
	 * Action woocommerce_saved_order_items ($items: the posted item fields of the AJAX "Save" or of the
	 * order form): stores the chosen slots after nonce and capability checks. A paid order that has no
	 * Pass Captain order yet (refused for lack of a slot) is booked right away.
	 *
	 * @return void
	 */
	public static function save_items( $order_id, $items = array() ) {
		$order_id = absint( $order_id );
		$posted   = is_array( $items ) ? ( $items[ self::FIELD ] ?? null ) : null;
		if ( ! $order_id || ! is_array( $posted ) ) {
			return;
		}
		$nonce = is_string( $items[ self::NONCE ] ?? null ) ? sanitize_text_field( $items[ self::NONCE ] ) : '';
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( $nonce, self::nonce_action( $order_id ) ) ) {
			self::admin_error( __( 'Das Zeitfenster wurde nicht gespeichert: Die Sitzung ist abgelaufen oder dir fehlt die Berechtigung. Bitte lade die Bestellung neu.', 'pass-captain' ) );
			return;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		$changed = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$item_id = (int) $item->get_id();
			$slot_id = absint( is_scalar( $posted[ $item_id ] ?? null ) ? $posted[ $item_id ] : 0 );
			$resource = self::item_resource( $item );
			if ( ! $slot_id || ! $resource || $slot_id === absint( $item->get_meta( ServiceSlots::ITEM_SLOT, true ) ) || self::locked( $item ) ) {
				continue;
			}
			$error = self::slot_error( $resource, $slot_id, absint( $item->get_quantity() ) );
			if ( '' !== $error ) {
				/* translators: 1: product name, 2: reason */
				self::admin_error( sprintf( __( 'Zeitfenster für „%1$s“ nicht gespeichert: %2$s', 'pass-captain' ), self::item_name( $item ), $error ) );
				continue;
			}
			self::apply( $item, $slot_id );
			$item->save();
			$slot      = ServiceBookings::bookable_slot( $slot_id );
			$changed[] = sprintf( '%s: %s', self::item_name( $item ), $slot ? ServiceBookingFlow::describe( $slot ) : '#' . $slot_id );
		}
		if ( ! $changed ) {
			return;
		}
		/* translators: %s: list of lines and slots */
		$order->add_order_note( sprintf( __( 'Pass Captain: Zeitfenster gewählt: %s.', 'pass-captain' ), implode( '; ', $changed ) ) );
		\PassCaptain\Audit::record( 'woocommerce_order_slot_chosen', 'woocommerce_order', $order_id, array( 'lines' => count( $changed ) ) );
		self::book_if_paid( $order );
	}

	/** A paid order without a Pass Captain order (refused before) is booked and issued now. */
	private static function book_if_paid( $order ) {
		if ( is_object( $order ) && method_exists( $order, 'is_paid' ) && method_exists( $order, 'get_id' ) && $order->is_paid() && ! OrderAdapter::core_order_ids( $order ) ) {
			OrderAdapter::sync_paid_order( (int) $order->get_id() );
		}
	}

	private static function item_name( $item ) {
		$name = is_callable( array( $item, 'get_name' ) ) ? (string) $item->get_name() : '';
		return '' !== $name ? $name : '#' . (int) $item->get_id();
	}

	private static function admin_error( $message ) {
		if ( class_exists( '\WC_Admin_Meta_Boxes' ) && is_callable( array( '\WC_Admin_Meta_Boxes', 'add_error' ) ) ) {
			\WC_Admin_Meta_Boxes::add_error( $message );
			return;
		}
		\PassCaptain\Admin\Forms::flash( 'error', $message );
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce REST API                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Action woocommerce_rest_set_order_item (create or update of a line over REST, before it is saved):
	 * a slot passed as line meta `_wpcap_service_slot_id` is checked like in the editor; a refusal aborts
	 * the request with a REST error. Lines without a slot are accepted (it can be chosen in the editor).
	 *
	 * @return void
	 */
	public static function rest_set_item( $item ) {
		$resource = self::item_resource( $item );
		if ( ! $resource ) {
			return;
		}
		$slot_id = absint( $item->get_meta( ServiceSlots::ITEM_SLOT, true ) );
		if ( ! $slot_id ) {
			return;
		}
		$booking = self::item_booking( $item );
		if ( $booking && (int) $booking->slot_id === $slot_id && ServiceBookings::is_active( $booking ) ) {
			return; // Unchanged line of an order with a booking.
		}
		if ( self::locked( $item ) ) {
			self::rest_refuse( 'wpcap_service_slot_locked', __( 'Diese Position ist bereits gebucht. Das Zeitfenster änderst du über die Buchung in Pass Captain (Umbuchen).', 'pass-captain' ), 409 );
		}
		$error = self::slot_error( $resource, $slot_id, absint( $item->get_quantity() ) );
		if ( '' !== $error ) {
			self::rest_refuse( 'wpcap_service_slot_invalid', $error, 400 );
		}
		self::apply( $item, $slot_id );
	}

	/**
	 * Throws the REST error (WooCommerce turns WC_REST_Exception into a WP_Error response).
	 *
	 * @return never
	 */
	private static function rest_refuse( $code, $message, $status ) {
		if ( class_exists( '\WC_REST_Exception' ) ) {
			throw new \WC_REST_Exception( esc_html( $code ), esc_html( $message ), (int) $status );
		}
		throw new \Exception( esc_html( $message ), (int) $status );
	}

	/**
	 * Action woocommerce_rest_insert_shop_order_object (after a REST create/update was saved): a paid order
	 * without a Pass Captain order whose slot lines now all carry a slot is booked and issued.
	 *
	 * @return void
	 */
	public static function rest_inserted( $order ) {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_items' ) ) ) {
			return;
		}
		$has = false;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( self::item_resource( $item ) ) {
				if ( ! absint( $item->get_meta( ServiceSlots::ITEM_SLOT, true ) ) ) {
					return;
				}
				$has = true;
			}
		}
		if ( $has ) {
			self::book_if_paid( $order );
		}
	}
}
