<?php
/**
 * Service time slots sold through WooCommerce (PASS-FE-17): product ↔ resource link, add to cart
 * creates a hold (classic and Store API), double add / over capacity refused, cart validation after
 * an expired hold, removal releases the hold, checkout links the bookings to the Pass Captain order,
 * payment confirms exactly once (replayed status changes), cancellation and failed payment release,
 * WooCommerce refunds with quantities shrink/cancel the booking (two bookings in one order: the
 * refunded line's booking), a customer cancellation creates a WooCommerce refund (idempotent; manual
 * note for gateways without refunds), admin order link (HPOS edit URL and posts fallback).
 *
 * Uses the WooCommerce fakes of bootstrap.php and lib/fixtures_shared.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';

use PassCaptain\Orders;
use PassCaptain\ServiceBookings;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Integrations\WooCommerce\ServiceSlots;

svc_setup();
wpcap_test_route_exception();
global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;

if ( ! function_exists( 'WC' ) ) {
	function WC() { return $GLOBALS['wpcap_test_wc']; }
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key = '', $single = false ) { $product = $GLOBALS['wpcap_test_products'][ (int) $id ] ?? null; return $product ? $product->get_meta( $key ) : ''; }
}
if ( ! function_exists( 'wc_create_refund' ) ) {
	/** wc_create_refund() fake: refund lines from line_items, then woocommerce_order_refunded (like WooCommerce). */
	function wc_create_refund( $args = array() ) {
		static $id = 96000, $item_id = 97000;
		$GLOBALS['wcsv_refund_calls'][] = $args;
		if ( ! empty( $GLOBALS['wcsv_refund_fail'] ) ) { return new WP_Error( 'refund_failed', 'Gateway refused' ); }
		$order = wc_get_order( (int) $args['order_id'] );
		$refund = new Wpcap_Test_Woo_Refund( ++$id );
		$refund->amount = (string) $args['amount'];
		$refund->reason = (string) ( $args['reason'] ?? '' );
		foreach ( (array) ( $args['line_items'] ?? array() ) as $original_id => $line ) {
			$original = $GLOBALS['wpcap_test_items'][ (int) $original_id ];
			$item = new WC_Order_Item_Product( ++$item_id, $original->get_product(), -(int) $line['qty'], (string) -(float) $line['refund_total'] );
			$item->update_meta_data( '_refunded_item_id', (int) $original_id );
			$refund->items[] = $item;
		}
		$order->refund_list[] = $refund;
		do_action( 'woocommerce_order_refunded', (int) $order->get_id(), (int) $refund->get_id() );
		return $refund;
	}
}
class Wcsv_Order extends Wpcap_Test_Woo_Order {
	public string $edit_url = '';
	public function add_meta_data( $k, $v, $unique = false ) { $this->meta[ $k ] = array_merge( (array) ( $this->meta[ $k ] ?? array() ), array( $v ) ); }
}
class Wcsv_Hpos_Order extends Wcsv_Order {
	public function get_edit_order_url() { return 'https://shop.example.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id; }
}
class Wcsv_Gateway { public function __construct( public bool $refunds ) {} public function supports( $feature ) { return 'refunds' === $feature && $this->refunds; } }
class Wcsv_Gateways { public function payment_gateways() { return array( 'stripe' => new Wcsv_Gateway( true ), 'bacs' => new Wcsv_Gateway( false ) ); } }
class Wcsv_Cart extends Wpcap_Ms_Cart {
	public function get_cart_contents() { return $this->cart_contents; }
	public function set_cart_contents( $contents ) { $this->cart_contents = $contents; }
}
class Wcsv_WC extends Wpcap_Ms_WC { public function payment_gateways() { return new Wcsv_Gateways(); } }

wpcap_test_ensure_registered( ServiceSlots::class );
if ( false === has_action( 'woocommerce_order_refunded', array( Woo::class, 'sync_refund' ) ) ) {
	add_action( 'woocommerce_order_refunded', array( Woo::class, 'sync_refund' ), 20, 2 );
}

/** Fresh cart (classic unless $store_api). */
function wcsv_cart( $store_api = false ) {
	$wc = new Wcsv_WC();
	$wc->cart = new Wcsv_Cart();
	$wc->store_api = $store_api;
	$GLOBALS['wpcap_test_wc'] = $wc;
	return $wc;
}
/** Slot product linked to $resource_id. */
function wcsv_product( $resource_id ) {
	static $id = 95000;
	$product = new WC_Product( ++$id );
	$product->update_meta_data( ServiceSlots::PRODUCT_META, $resource_id );
	$GLOBALS['wpcap_test_products'][ $id ] = $product;
	return $product;
}
/** Adds the slot to the cart (classic form fields); returns the cart line or the refusal message. */
function wcsv_add( $wc, $product, $slot_id, $qty, $email = 'kunde@example.com', $form = '' ) {
	svc_reset_limits();
	$_REQUEST = array( 'wpcap_service_slot' => $slot_id, 'wpcap_service_email' => $email, 'wpcap_service_form' => '' !== $form ? $form : wp_generate_uuid4() );
	try {
		$data = ServiceSlots::add_cart_item_data( array(), $product->id, 0, $qty );
	} catch ( \Throwable $e ) {
		$_REQUEST = array();
		return $e->getMessage();
	}
	$_REQUEST = array();
	$key = 'sv' . count( $wc->cart->cart_contents ) . uniqid();
	$line = array( 'key' => $key, 'data' => $product, 'quantity' => $qty ) + $data;
	$wc->cart->cart_contents[ $key ] = $line;
	return $line;
}
/** WooCommerce order from cart lines (classic checkout copies the booking to the order lines). */
function wcsv_order( $id, array $lines, $email = 'kunde@example.com', $method = 'stripe', $class = 'Wcsv_Order' ) {
	static $item_id = 95500;
	$order = new $class( $id );
	$order->email = $email;
	$order->payment_method = $method;
	$total = 0;
	foreach ( $lines as $line ) {
		$item = new WC_Order_Item_Product( ++$item_id, $line['data'], (int) $line['quantity'], number_format( 25 * (int) $line['quantity'], 2, '.', '' ) );
		ServiceSlots::order_line_item( $item, $line['key'], $line );
		$order->items[] = $item;
		$total += 25 * (int) $line['quantity'];
	}
	$order->total = (string) $total;
	return $order;
}
function wcsv_booking( $line ) { return ServiceBookings::get( (int) $line['wpcap_service']['booking_id'] ); }
function wcsv_confirmed_audits( $booking_id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='service_booking_confirmed' AND object_id=%d", $booking_id ) );
}

list( $wcsv_event, $wcsv_type ) = svc_event( 2500 );
$wcsv_res = svc_resource( $wcsv_event, array( 'ticket_type_id' => $wcsv_type, 'capacity' => 3 ) );
$wcsv_free_res = svc_resource( $wcsv_event, array( 'capacity' => 3 ) );
$wcsv_slot = svc_slot( $wcsv_res, 72 );
$wcsv_slot2 = svc_slot( $wcsv_res, 96 );

echo "WooCommerce time slots: product ↔ resource link\n";
$wcsv_prod = new WC_Product( 94001 );
$GLOBALS['wpcap_test_products'][94001] = $wcsv_prod;
$_POST = array( ServiceSlots::PRODUCT_META => (string) $wcsv_res );
ServiceSlots::save_product_field( $wcsv_prod );
check( 'linking a product to a paid resource stores the link', $wcsv_res === (int) $wcsv_prod->get_meta( ServiceSlots::PRODUCT_META ) );
check( 'the slot product sells the resource price position (ticket type) in the ticket pipeline', $wcsv_type === ServiceSlots::product_ticket_type_id( $wcsv_prod ) && $wcsv_type === Woo::line_type_id( $wcsv_prod ) && 0 === Woo::product_ticket_type_id( $wcsv_prod ) );
$wcsv_free_prod = new WC_Product( 94002 );
$_POST = array( ServiceSlots::PRODUCT_META => (string) $wcsv_free_res );
ServiceSlots::save_product_field( $wcsv_free_prod );
check( 'a free resource (no ticket type) cannot be linked', '' === $wcsv_free_prod->get_meta( ServiceSlots::PRODUCT_META ) );
$wcsv_ticket_prod = new WC_Product( 94003 );
$wcsv_ticket_prod->update_meta_data( Woo::PRODUCT_META, $wcsv_type );
$_POST = array( ServiceSlots::PRODUCT_META => (string) $wcsv_res );
ServiceSlots::save_product_field( $wcsv_ticket_prod );
check( 'a ticket product cannot also sell time slots', '' === $wcsv_ticket_prod->get_meta( ServiceSlots::PRODUCT_META ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_manage_events' );
$wcsv_guarded = new WC_Product( 94004 );
$_POST = array( ServiceSlots::PRODUCT_META => (string) $wcsv_res );
ServiceSlots::save_product_field( $wcsv_guarded );
check( 'staff without rights for the resource cannot link it', '' === $wcsv_guarded->get_meta( ServiceSlots::PRODUCT_META ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$_POST = array();
check( 'archive buttons lead to the product page (no AJAX add-to-cart)', false === ServiceSlots::product_supports( true, 'ajax_add_to_cart', $wcsv_prod ) && true === ServiceSlots::product_supports( true, 'ajax_add_to_cart', $wcsv_ticket_prod ) && 'Termin wählen' === ServiceSlots::archive_text( 'In den Warenkorb', $wcsv_prod ) );
check( 'quantity field is capped at the resource capacity', 3 === ServiceSlots::quantity_args( array( 'max_value' => -1 ), $wcsv_prod )['max_value'] );
$wcsv_week = ServiceSlots::week_slots( ServiceSlots::product_resource( $wcsv_prod ) );
check( 'the product page lists the free slots of the first week with free slots', in_array( $wcsv_slot, array_map( static fn( $s ) => (int) $s['slot_id'], $wcsv_week['slots'] ), true ) && '' === $wcsv_week['prev'] );

$GLOBALS['product'] = $wcsv_prod;
ob_start();
ServiceSlots::render_picker();
$wcsv_html = (string) ob_get_clean();
check( 'product page form: slot radios, required e-mail field, form token, no inline handlers', false !== strpos( $wcsv_html, 'name="wpcap_service_slot" value="' . $wcsv_slot . '"' ) && false !== strpos( $wcsv_html, 'name="wpcap_service_email"' ) && false !== strpos( $wcsv_html, 'name="wpcap_service_form"' ) && false !== strpos( $wcsv_html, '<legend>Zeitfenster wählen</legend>' ) && ! preg_match( '/\son[a-z]+=/i', $wcsv_html ) );
$GLOBALS['product'] = $wcsv_ticket_prod;
ob_start();
ServiceSlots::render_picker();
check( 'ticket products get no slot picker', '' === ob_get_clean() );
unset( $GLOBALS['product'] );

echo "WooCommerce time slots: add to cart holds the slot\n";
$wc = wcsv_cart();
$wcsv_free_before = svc_free( $wcsv_slot );
$wcsv_line = wcsv_add( $wc, $wcsv_prod, $wcsv_slot, 2, 'kunde@example.com', 'form-a' );
$wcsv_b = is_array( $wcsv_line ) ? wcsv_booking( $wcsv_line ) : null;
check( 'adding to the cart creates a hold of the chosen places', $wcsv_b && 'held' === $wcsv_b->status && 2 === (int) $wcsv_b->quantity && 0 === (int) $wcsv_b->order_id && $wcsv_free_before - 2 === svc_free( $wcsv_slot ) );
check( 'the hold lasts the native 15 minutes', $wcsv_b && abs( strtotime( $wcsv_b->expires_at . ' UTC' ) - ( time() + 15 * 60 ) ) <= 5 );
$wcsv_again = wcsv_add( $wc, $wcsv_prod, $wcsv_slot, 2, 'kunde@example.com', 'form-a' );
check( 'submitting the same form twice is refused (already in the cart), no second hold', is_string( $wcsv_again ) && false !== strpos( $wcsv_again, 'bereits in deinem Warenkorb' ) && $wcsv_free_before - 2 === svc_free( $wcsv_slot ) );
$wcsv_over = wcsv_add( $wc, $wcsv_prod, $wcsv_slot, 2, 'andere@example.com' );
check( 'over capacity is refused with the slot message', is_string( $wcsv_over ) && false !== strpos( $wcsv_over, 'nicht genügend Plätze' ) && $wcsv_free_before - 2 === svc_free( $wcsv_slot ) );
check( 'a missing slot choice is refused', 'Bitte wähle ein Zeitfenster.' === wcsv_add( $wc, $wcsv_prod, 0, 1 ) );
check( 'a slot of another resource is refused', is_string( wcsv_add( $wc, $wcsv_prod, svc_slot( svc_resource( $wcsv_event, array( 'ticket_type_id' => $wcsv_type ) ), 50 ), 1 ) ) );
$wcsv_store = wcsv_cart( true );
svc_reset_limits();
$wcsv_route = null;
try {
	$wcsv_data = ServiceSlots::store_api_add_data( array( 'id' => $wcsv_prod->id, 'quantity' => 9, 'cart_item_data' => array() ), new class() { public function get_param( $k ) { return 'wpcap_service' === $k ? array( 'slot_id' => $GLOBALS['wcsv_slot2'], 'email' => 'block@example.com', 'form' => 'blockform' ) : null; } } );
	ServiceSlots::add_cart_item_data( $wcsv_data['cart_item_data'], $wcsv_prod->id, 0, 9 );
} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
	$wcsv_route = $e;
}
check( 'Store API add-item over capacity: RouteException with the booking error code', $wcsv_route && 'wpcap_slot_full' === $wcsv_route->error_code && 409 === $wcsv_route->status );
$wcsv_store_data = ServiceSlots::add_cart_item_data( ServiceSlots::store_api_add_data( array( 'cart_item_data' => array() ), new class() { public function get_param( $k ) { return 'wpcap_service' === $k ? array( 'slot_id' => $GLOBALS['wcsv_slot2'], 'email' => 'block@example.com', 'form' => 'blockform' ) : null; } } )['cart_item_data'], $wcsv_prod->id, 0, 1 );
check( 'Store API add-item with wpcap_service holds the slot', 'held' === svc_status( (int) $wcsv_store_data['wpcap_service']['booking_id'] ) && ! isset( $wcsv_store_data['wpcap_service_request'] ) );
check( 'Store API: slot lines have a fixed quantity', false === ServiceSlots::store_api_quantity_editable( true, $wcsv_prod, array( 'wpcap_service' => array() ) ) && is_wp_error( ServiceSlots::store_api_validate_quantity( true, 2, $wcsv_prod, array( 'quantity' => 1, 'wpcap_service' => $wcsv_store_data['wpcap_service'] ) ) ) );
ServiceSlots::removed_cart_item( 'x', (object) array( 'cart_contents' => array( 'x' => $wcsv_store_data ) ) );
check( 'removing the line from the cart releases the hold', 'expired' === svc_status( (int) $wcsv_store_data['wpcap_service']['booking_id'] ) );

$wcsv_qc = wcsv_cart();
$wcsv_q_line = wcsv_add( $wcsv_qc, $wcsv_prod, $wcsv_slot2, 1, 'menge@example.com' );
$wcsv_q_old = (int) $wcsv_q_line['wpcap_service']['booking_id'];
svc_reset_limits();
$wcsv_q_ok = ServiceSlots::validate_cart_update( true, $wcsv_q_line['key'], $wcsv_q_line, 2 );
$wcsv_q_new = (int) $wcsv_qc->cart->cart_contents[ $wcsv_q_line['key'] ]['wpcap_service']['booking_id'];
check( 'classic cart: a new quantity re-reserves the slot with the new places', true === $wcsv_q_ok && 'expired' === svc_status( $wcsv_q_old ) && 'held' === svc_status( $wcsv_q_new ) && 2 === (int) ServiceBookings::get( $wcsv_q_new )->quantity );
$wcsv_q_line = $wcsv_qc->cart->cart_contents[ $wcsv_q_line['key'] ];
$wcsv_q_line['quantity'] = 2;
$GLOBALS['wpcap_test_notices'] = array();
svc_reset_limits();
$wcsv_q_bad = ServiceSlots::validate_cart_update( true, $wcsv_q_line['key'], $wcsv_q_line, 4 );
$wcsv_q_back = (int) $wcsv_qc->cart->cart_contents[ $wcsv_q_line['key'] ]['wpcap_service']['booking_id'];
check( 'classic cart: more places than free are refused, the previous places stay held', false === $wcsv_q_bad && $GLOBALS['wpcap_test_notices'] && 'held' === svc_status( $wcsv_q_back ) && 2 === (int) ServiceBookings::get( $wcsv_q_back )->quantity );
ServiceSlots::removed_cart_item( $wcsv_q_line['key'], $wcsv_qc->cart );
check( 'removing the line (WC_Cart contents) releases the hold', 'expired' === svc_status( $wcsv_q_back ) );

echo "WooCommerce time slots: cart validation and expired holds\n";
$GLOBALS['wpcap_test_wc'] = $wc;
check( 'a valid hold passes the cart check', array() === ServiceSlots::cart_errors() );
$wpdb->update( "{$p}wpcap_service_bookings", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'booking_id' => $wcsv_b->booking_id ) );
check( 'an expired hold no longer blocks the place', $wcsv_free_before === svc_free( $wcsv_slot ) );
check( 'an expired hold passes while the slot still has room (checkout re-reserves)', array() === ServiceSlots::cart_errors() );
$wcsv_other = svc_book( $wcsv_slot, 'fremd@example.com', 2 );
$wcsv_err = ServiceSlots::cart_errors();
check( 'once others took the places the cart reports the slot as gone', is_array( $wcsv_other ) && 1 === count( $wcsv_err ) && false !== strpos( $wcsv_err[0], 'nicht mehr frei' ) );
ServiceBookings::release_hold( (int) $wcsv_other['booking_id'] );

echo "WooCommerce time slots: checkout and payment\n";
$GLOBALS['wpcap_test_notices'] = array();
$wcsv_o = wcsv_order( 95101, array( $wcsv_line ), 'rechnung@example.com' );
$wcsv_core = Woo::reserve( $wcsv_o );
$wcsv_bid = (int) $wcsv_o->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
$wcsv_bk = ServiceBookings::get( $wcsv_bid );
check( 'checkout re-reserves the lapsed hold and links the booking to the Pass Captain order', is_int( $wcsv_core ) && $wcsv_bk && (int) $wcsv_bk->order_id === $wcsv_core && 'held' === $wcsv_bk->status && $wcsv_bid !== (int) $wcsv_b->booking_id );
check( 'the booking takes the billing address of the order', $wcsv_bk && 'rechnung@example.com' === $wcsv_bk->customer_email );
check( 'the hold now runs with the order hold (longer than the cart hold)', $wcsv_bk && strtotime( $wcsv_bk->expires_at . ' UTC' ) > time() + 30 * 60 );
check( 'the order note names the reserved booking', (bool) array_filter( $wcsv_o->notes, static fn( $n ) => false !== strpos( $n, 'Buchung #' . $wcsv_bid ) ) );
$wcsv_items = $wpdb->get_row( "SELECT ticket_type_id,quantity FROM {$p}wpcap_order_items WHERE order_id=" . (int) $wcsv_core );
check( 'the Pass Captain order carries the price position with the places', $wcsv_items && $wcsv_type === (int) $wcsv_items->ticket_type_id && 2 === (int) $wcsv_items->quantity );
$wcsv_o->status = 'processing';
$wcsv_o->paid = true;
Woo::sync_paid_order( 95101 );
Woo::sync_paid_order( 95101 );
$wcsv_o->status = 'completed';
Woo::sync_paid_order( 95101 );
ServiceBookings::on_order_paid( $wcsv_core );
$wcsv_bk = ServiceBookings::get( $wcsv_bid );
check( 'payment confirms the booking with its tickets', 'confirmed' === $wcsv_bk->status && 2 === count( (array) json_decode( (string) $wcsv_bk->ticket_ids, true ) ) );
check( 'replayed status changes confirm only once (one confirmation, two tickets)', 1 === wcsv_confirmed_audits( $wcsv_bid ) && 2 === count( tickets( $wcsv_core ) ) );
check( 'a second checkout attempt of a paid order changes nothing', $wcsv_core === Woo::reserve( $wcsv_o ) && $wcsv_bid === (int) $wcsv_o->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) );

echo "WooCommerce time slots: cancellation, failed payment, retry\n";
$wc = wcsv_cart();
$wcsv_c_line = wcsv_add( $wc, $wcsv_prod, $wcsv_slot2, 1, 'storno@example.com' );
$wcsv_c = wcsv_order( 95102, array( $wcsv_c_line ), 'storno@example.com' );
$wcsv_c_core = Woo::reserve( $wcsv_c );
$wcsv_free2 = svc_free( $wcsv_slot2 );
$wcsv_c->status = 'cancelled';
Woo::sync_cancelled_order( 95102 );
check( 'a cancelled WooCommerce order releases the hold', 'expired' === svc_status( (int) $wcsv_c->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) ) && $wcsv_free2 + 1 === svc_free( $wcsv_slot2 ) );
$wcsv_f_line = wcsv_add( $wc, $wcsv_prod, $wcsv_slot2, 1, 'fehl@example.com' );
$wcsv_f = wcsv_order( 95103, array( $wcsv_f_line ), 'fehl@example.com' );
$wcsv_f_core = Woo::reserve( $wcsv_f );
$wcsv_f_first = (int) $wcsv_f->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
$wcsv_f->status = 'failed';
Woo::sync_failed_order( 95103 );
check( 'a failed payment releases the hold', 'expired' === svc_status( $wcsv_f_first ) );
$wcsv_f->status = 'processing';
$wcsv_f->paid = true;
Woo::sync_paid_order( 95103 );
$wcsv_f_now = (int) $wcsv_f->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'a later successful payment books the slot again and confirms it', $wcsv_f_now !== $wcsv_f_first && 'confirmed' === svc_status( $wcsv_f_now ) );
$wcsv_r_line = wcsv_add( $wc, $wcsv_prod, $wcsv_slot2, 1, 'retry@example.com' );
$wcsv_r = wcsv_order( 95104, array( $wcsv_r_line ), 'retry@example.com' );
$wcsv_r1 = Woo::reserve( $wcsv_r );
$wcsv_r2 = Woo::reserve( $wcsv_r );
$wcsv_rb = ServiceBookings::get( (int) $wcsv_r->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) );
check( 'a repeated checkout of the open order moves the booking to the new attempt', is_int( $wcsv_r2 ) && $wcsv_r1 !== $wcsv_r2 && (int) $wcsv_rb->order_id === $wcsv_r2 && 'held' === $wcsv_rb->status );
$wcsv_full = ServiceBookings::reserve( $wcsv_slot2, 'voll@example.com', svc_free( $wcsv_slot2 ), 0, 10, 'wcsv-full-' . uniqid(), array( 'actor' => 'admin' ) );
$wpdb->update( "{$p}wpcap_service_bookings", array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'booking_id' => (int) $wcsv_r_line['wpcap_service']['booking_id'] ) );
$wcsv_n_line = $wcsv_r_line;
$wcsv_n = wcsv_order( 95105, array( $wcsv_n_line ), 'retry@example.com' );
$wcsv_n_res = Woo::reserve( $wcsv_n );
check( 'checkout refuses a slot whose places are gone (no order, no payment)', is_wp_error( $wcsv_n_res ) && 'wpcap_slot_full' === $wcsv_n_res->get_error_code() && '' === (string) $wcsv_n->get_meta( Woo::ORDER_META ) );
ServiceBookings::release_hold( (int) $wcsv_full['booking_id'] );
$wcsv_nometa = new Wcsv_Order( 95106 );
$wcsv_nometa->items[] = new WC_Order_Item_Product( 95999, $wcsv_prod, 1, '25.00' );
$wcsv_nometa_res = Woo::reserve( $wcsv_nometa );
check( 'an order line without a chosen slot (admin/REST order) is refused', is_wp_error( $wcsv_nometa_res ) && 'wpcap_service_slot_missing' === $wcsv_nometa_res->get_error_code() );

echo "WooCommerce time slots: WooCommerce refunds\n";
$wcsv_slot3 = svc_slot( $wcsv_res, 120 );
$wcsv_slot4 = svc_slot( $wcsv_res, 144 );
$wc = wcsv_cart();
$wcsv_l3 = wcsv_add( $wc, $wcsv_prod, $wcsv_slot3, 2, 'erst@example.com' );
$wcsv_l4 = wcsv_add( $wc, $wcsv_prod, $wcsv_slot4, 2, 'erst@example.com' );
$wcsv_ro = wcsv_order( 95107, array( $wcsv_l3, $wcsv_l4 ), 'erst@example.com' );
$wcsv_ro_core = Woo::reserve( $wcsv_ro );
$wcsv_ro->status = 'processing';
$wcsv_ro->paid = true;
Woo::sync_paid_order( 95107 );
$wcsv_b3 = (int) $wcsv_ro->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
$wcsv_b4 = (int) $wcsv_ro->items[1]->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'two slot lines in one order: two confirmed bookings in one Pass Captain order', 'confirmed' === svc_status( $wcsv_b3 ) && 'confirmed' === svc_status( $wcsv_b4 ) && $wcsv_ro_core === (int) ServiceBookings::get( $wcsv_b4 )->order_id );
$wcsv_free3 = svc_free( $wcsv_slot3 );
// The first line's booking has the older tickets: without the booking preference the refund would take the newest ones (second line).
woo_t_refund( 95201, $wcsv_ro, '25.00', array( array( 0, 1, 25 ) ) );
Woo::sync_refund( 95107, 95201 );
Woo::sync_refund( 95107, 95201 );
$wcsv_bk3 = ServiceBookings::get( $wcsv_b3 );
check( 'a refund with quantity shrinks the booking of the refunded line (not the other one)', 1 === (int) $wcsv_bk3->quantity && 'confirmed' === $wcsv_bk3->status && 1 === count( (array) json_decode( (string) $wcsv_bk3->ticket_ids, true ) ) && 2 === (int) ServiceBookings::get( $wcsv_b4 )->quantity && 2 === count( (array) json_decode( (string) ServiceBookings::get( $wcsv_b4 )->ticket_ids, true ) ) && $wcsv_free3 + 1 === svc_free( $wcsv_slot3 ) );
check( 'the shrunk booking keeps the amount of its remaining ticket', 2500 === (int) $wcsv_bk3->amount_minor && (bool) svc_audit( 'service_booking_reduced', $wcsv_b3 ) );
woo_t_refund( 95202, $wcsv_ro, '25.00', array( array( 0, 1, 25 ) ) );
Woo::sync_refund( 95107, 95202 );
$wcsv_bk3 = ServiceBookings::get( $wcsv_b3 );
check( 'refunding the last place cancels the booking without a second refund', 'cancelled' === $wcsv_bk3->status && 'order_ended' === $wcsv_bk3->cancel_reason && ! (int) $wcsv_bk3->refund_id && 'confirmed' === svc_status( $wcsv_b4 ) );
woo_t_refund( 95203, $wcsv_ro, '50.00', array( array( 1, 2, 50 ) ) );
$wcsv_ro->status = 'refunded';
Woo::sync_fully_refunded_order( 95107 );
Woo::sync_refund( 95107, 95203 );
check( 'a full refund ends the remaining booking', 'cancelled' === svc_status( $wcsv_b4 ) && 'refunded' === Orders::get( $wcsv_ro_core )->status );

echo "WooCommerce time slots: cancellation in Pass Captain refunds in WooCommerce\n";
$GLOBALS['wcsv_refund_calls'] = array();
$wc = wcsv_cart();
$wcsv_slot5 = svc_slot( $wcsv_res, 168 );
$wcsv_l5 = wcsv_add( $wc, $wcsv_prod, $wcsv_slot5, 2, 'portal@example.com' );
$wcsv_po = wcsv_order( 95108, array( $wcsv_l5 ), 'portal@example.com', 'stripe' );
$wcsv_po_core = Woo::reserve( $wcsv_po );
$wcsv_po->status = 'processing';
$wcsv_po->paid = true;
Woo::sync_paid_order( 95108 );
$wcsv_b5 = (int) $wcsv_po->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
$wcsv_cancel = ServiceBookings::cancel( $wcsv_b5, array( 'actor' => 'customer' ) );
$wcsv_bk5 = ServiceBookings::get( $wcsv_b5 );
$wcsv_ledger = PassCaptain\Refunds::for_order( $wcsv_po_core );
check( 'customer cancellation creates one WooCommerce refund of the booking line (quantity, gateway refund)', 1 === count( $GLOBALS['wcsv_refund_calls'] ) && true === $GLOBALS['wcsv_refund_calls'][0]['refund_payment'] && 2 === $GLOBALS['wcsv_refund_calls'][0]['line_items'][ $wcsv_po->items[0]->get_id() ]['qty'] && '50.00' === $GLOBALS['wcsv_refund_calls'][0]['amount'] );
check( 'the WooCommerce refund is recorded in the ledger and linked to the booking', 'cancelled' === $wcsv_bk5->status && (int) $wcsv_bk5->refund_id > 0 && 1 === count( $wcsv_ledger ) && 5000 === (int) $wcsv_ledger[0]['amount_minor'] && 2 === count( tickets( $wcsv_po_core, 'revoked' ) ) );
ServiceBookings::cancel( $wcsv_b5, array( 'actor' => 'customer' ) );
ServiceBookings::refund( $wcsv_b5 );
check( 'repeating the cancellation/refund creates no second WooCommerce refund', 1 === count( $GLOBALS['wcsv_refund_calls'] ) && 1 === count( PassCaptain\Refunds::for_order( $wcsv_po_core ) ) );
$wcsv_slot6 = svc_slot( $wcsv_res, 192 );
$wcsv_l6 = wcsv_add( $wc, $wcsv_prod, $wcsv_slot6, 1, 'bank@example.com' );
$wcsv_bo = wcsv_order( 95109, array( $wcsv_l6 ), 'bank@example.com', 'bacs' );
Woo::reserve( $wcsv_bo );
$wcsv_bo->status = 'processing';
$wcsv_bo->paid = true;
Woo::sync_paid_order( 95109 );
$wcsv_b6 = (int) $wcsv_bo->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
$wcsv_jobs_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_jobs WHERE type='service_booking_refund'" );
$wcsv_bank = ServiceBookings::cancel( $wcsv_b6, array( 'actor' => 'customer' ) );
check( 'a gateway without automatic refunds gets an order note instead (no WooCommerce refund, no retry job)', 1 === count( $GLOBALS['wcsv_refund_calls'] ) && 'pending_approval' === ( $wcsv_bank['refund']['status'] ?? '' ) && (bool) array_filter( $wcsv_bo->notes, static fn( $n ) => false !== strpos( $n, 'manuell erstatten' ) ) && $wcsv_jobs_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_jobs WHERE type='service_booking_refund'" ) );

echo "WooCommerce time slots: admin order link (HPOS and posts storage)\n";
$wc = wcsv_cart();
$wcsv_slot7 = svc_slot( $wcsv_res, 216 );
$wcsv_l7 = wcsv_add( $wc, $wcsv_prod, $wcsv_slot7, 1, 'hpos@example.com' );
$wcsv_ho = wcsv_order( 95110, array( $wcsv_l7 ), 'hpos@example.com', 'stripe', 'Wcsv_Hpos_Order' );
$wcsv_ho_core = Woo::reserve( $wcsv_ho );
$wcsv_ho->status = 'processing';
$wcsv_ho->paid = true;
Woo::sync_paid_order( 95110 );
check( 'HPOS: booking confirmed through the CRUD-only path', 'confirmed' === svc_status( (int) $wcsv_ho->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) ) );
$wcsv_cell = PassCaptain\Admin\ServicesPage::order_cell( $wcsv_ho_core );
check( 'HPOS: the booking list links the WooCommerce order through its edit URL', false !== strpos( $wcsv_cell, 'page=wc-orders&amp;action=edit&amp;id=95110' ) && false !== strpos( $wcsv_cell, 'WooCommerce #95110' ) );
$wcsv_cell_posts = PassCaptain\Admin\ServicesPage::order_cell( $wcsv_core );
check( 'posts storage: the link falls back to the order editor', false !== strpos( $wcsv_cell_posts, 'post.php?post=95101' ) );
$wcsv_native = Orders::create( array( 'email' => 'nat@example.com', 'items' => array( array( 'ticket_type_id' => $wcsv_type, 'quantity' => 1 ) ), 'idempotency_key' => 'wcsv-native-' . uniqid() ), array( 'skip_rate_limit' => true ) );
check( 'native orders show only their number', '#' . (int) $wcsv_native['order_id'] === PassCaptain\Admin\ServicesPage::order_cell( (int) $wcsv_native['order_id'] ) && '—' === PassCaptain\Admin\ServicesPage::order_cell( 0 ) );

$GLOBALS['wpcap_test_wc'] = null;
