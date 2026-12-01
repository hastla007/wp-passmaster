<?php
/**
 * FE17-W2 / FE17-W3: time-slot products in the WooCommerce checkout and in orders without checkout.
 *
 * W2: the checkout asks participant data for the price ticket type of a time-slot line (classic and
 * block), the answers reach the tickets of the booking; before, a ticket type with required fields made
 * the checkout fail with the field message.
 * W3: the admin order editor offers a slot choice for slot lines (capability, nonce, resource and
 * capacity checks, locked once booked); a paid order refused with wpcap_service_slot_missing issues
 * its tickets after the slot is saved; REST orders may pass `_wpcap_service_slot_id` as line meta
 * (validated before insert); a slot of another price position is refused when reserving.
 *
 * Uses the WooCommerce fakes of bootstrap.php and lib/fixtures_shared.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';
require_once dirname( __DIR__ ) . '/lib/wp_stubs.php';

use PassCaptain\ServiceBookings;
use PassCaptain\Integrations\WooCommerce\Attendees;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Integrations\WooCommerce\ServiceSlots;

// Services module persistently (static guard, like zz_p27); the checkout link (ServiceBookingFlow) and the
// WooCommerce slot hooks only for this file: zzzz_services_a_rules.php registers ServiceBookingFlow itself.
wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
$fe17_saved_hooks = $GLOBALS['wpcap_test_hooks'];
$fe17_saved_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$fe17_saved_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
svc_setup();
wpcap_test_route_exception();
global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;

if ( ! function_exists( 'WC' ) ) {
	function WC() { return $GLOBALS['wpcap_test_wc']; }
}
if ( ! function_exists( 'woocommerce_form_field' ) ) {
	function woocommerce_form_field( $key, $args, $value = null ) { echo '<input name="' . esc_attr( $key ) . '"' . ( ! empty( $args['required'] ) ? ' required' : '' ) . '>'; }
}
if ( ! class_exists( 'Fe17_Order' ) ) {
	class Fe17_Order extends Wpcap_Test_Woo_Order {
		public function add_meta_data( $k, $v, $unique = false ) { $this->meta[ $k ] = array_merge( (array) ( $this->meta[ $k ] ?? array() ), array( $v ) ); }
	}
	class Fe17_Cart extends Wpcap_Ms_Cart {
		public function get_cart_contents() { return $this->cart_contents; }
		public function set_cart_contents( $contents ) { $this->cart_contents = $contents; }
	}
}
wpcap_test_ensure_registered( ServiceSlots::class );

function fe17_cart() {
	$wc = new Wpcap_Ms_WC();
	$wc->cart = new Fe17_Cart();
	$GLOBALS['wpcap_test_wc'] = $wc;
	return $wc;
}
function fe17_product( $resource_id ) {
	static $id = 175000;
	$product = new WC_Product( ++$id );
	$product->update_meta_data( ServiceSlots::PRODUCT_META, $resource_id );
	$GLOBALS['wpcap_test_products'][ $id ] = $product;
	return $product;
}
function fe17_add( $wc, $product, $slot_id, $qty, $email = 'kunde@example.com' ) {
	svc_reset_limits();
	$_REQUEST = array( 'wpcap_service_slot' => $slot_id, 'wpcap_service_email' => $email, 'wpcap_service_form' => wp_generate_uuid4() );
	try {
		$data = ServiceSlots::add_cart_item_data( array(), $product->id, 0, $qty );
	} catch ( \Throwable $e ) {
		$_REQUEST = array();
		return $e->getMessage();
	}
	$_REQUEST = array();
	$key = 'fe17' . count( $wc->cart->cart_contents ) . uniqid();
	$line = array( 'key' => $key, 'data' => $product, 'quantity' => $qty ) + $data;
	$wc->cart->cart_contents[ $key ] = $line;
	return $line;
}
/** Order from cart lines (checkout path) or [product, qty] pairs (admin/REST path, no booking). */
function fe17_order( $id, array $lines, $email = 'kunde@example.com' ) {
	static $item_id = 175500;
	$order = new Fe17_Order( $id );
	$order->email = $email;
	$order->payment_method = 'stripe';
	foreach ( $lines as $line ) {
		$product = $line['data'] ?? $line[0];
		$qty = (int) ( $line['quantity'] ?? $line[1] );
		$item = new WC_Order_Item_Product( ++$item_id, $product, $qty, number_format( 30 * $qty, 2, '.', '' ) );
		if ( isset( $line['key'] ) ) { ServiceSlots::order_line_item( $item, $line['key'], $line ); }
		$order->items[] = $item;
	}
	$order->total = (string) ( 30 * array_sum( array_map( static fn( $i ) => $i->get_quantity(), $order->items ) ) );
	return $order;
}
function fe17_answers( $core_id ) {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_participant_answers a INNER JOIN {$wpdb->prefix}wpcap_tickets t ON t.ticket_id=a.ticket_id WHERE t.order_id=" . (int) $core_id );
}
function fe17_render( $item, $product ) {
	ob_start();
	ServiceSlots::admin_item_slot( $item->get_id(), $item, $product );
	return (string) ob_get_clean();
}
function fe17_save( $order, array $choice, $nonce = 'n' ) {
	return ServiceSlots::save_item_slots( $order->get_id(), array( ServiceSlots::ADMIN_FIELD => $choice, ServiceSlots::ADMIN_NONCE => $nonce ) );
}

list( $fe17_event, $fe17_type ) = svc_event( 3000 );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $fe17_type, 'field_key' => 'groesse', 'label' => 'Körpergröße', 'field_type' => 'text', 'required' => 1, 'status' => 'active' ) );
$fe17_res = svc_resource( $fe17_event, array( 'ticket_type_id' => $fe17_type, 'capacity' => 3 ) );
$fe17_prod = fe17_product( $fe17_res );
$fe17_slot = svc_slot( $fe17_res, 80 );

echo "FE17-W2: participant data of the price ticket type in the WooCommerce checkout\n";
$wc = fe17_cart();
$fe17_line = fe17_add( $wc, $fe17_prod, $fe17_slot, 2, 'teil@example.com' );
check( 'FE17-W2: precondition – the slot line is in the cart with a hold', is_array( $fe17_line ) && ! empty( $fe17_line['wpcap_service']['booking_id'] ) );
check( 'FE17-W2: ticket-only quantities still exclude the slot (unchanged), the checkout quantities include its price position', array() === Woo::cart_quantities() && array( $fe17_type => 2 ) === Attendees::checkout_quantities() );
$fe17_cd = Attendees::cart_data();
check( 'FE17-W2: the checkout block gets the slot price position with its required field', 1 === count( $fe17_cd['attendee_types'] ) && $fe17_type === $fe17_cd['attendee_types'][0]['ticket_type_id'] && 2 === $fe17_cd['attendee_types'][0]['quantity'] && 'groesse' === $fe17_cd['attendee_types'][0]['fields'][0]['key'] );
ob_start();
Attendees::render_classic();
$fe17_html = (string) ob_get_clean();
check( 'FE17-W2: the classic checkout renders one fieldset per place of the slot line with the required field', 2 === substr_count( $fe17_html, '<fieldset class="wpcap-woo-attendee"' ) && false !== strpos( $fe17_html, 'name="wpcap_attendees[' . $fe17_type . '][1][answers][groesse]" required' ) );
$_POST = array();
$fe17_errors = new WP_Error();
Attendees::validate_classic( array(), $fe17_errors );
check( 'FE17-W2: the classic checkout names the missing required answer before the order is placed', (bool) $fe17_errors->get_error_code() && 'wpcap_attendees' === $fe17_errors->get_error_code() );
$_POST = array( Attendees::POST_KEY => array( $fe17_type => array( array( 'name' => 'Ada', 'answers' => array( 'groesse' => '170' ) ), array( 'name' => 'Bo', 'answers' => array( 'groesse' => '182' ) ) ) ) );
$fe17_errors = new WP_Error();
Attendees::validate_classic( array(), $fe17_errors );
$fe17_o = fe17_order( 175101, array( $fe17_line ), 'teil@example.com' );
Attendees::save_classic( $fe17_o );
$_POST = array();
check( 'FE17-W2: filled answers pass and are stored on the order', ! (bool) $fe17_errors->get_error_code() && 2 === count( Attendees::for_order( $fe17_o ) ) );
$fe17_core = Woo::reserve( $fe17_o );
check( 'FE17-W2: the checkout no longer fails with the field message: Pass Captain order with the linked booking', is_int( $fe17_core ) && (int) ServiceBookings::get( (int) $fe17_o->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) )->order_id === $fe17_core );
$fe17_o->status = 'processing';
$fe17_o->paid = true;
Woo::sync_paid_order( 175101 );
$fe17_bk = ServiceBookings::get( (int) $fe17_o->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) );
check( 'FE17-W2: payment confirms the booking; its tickets carry the answers', 'confirmed' === $fe17_bk->status && 2 === count( tickets( $fe17_core ) ) && 2 === fe17_answers( $fe17_core ) );

// Checkout block: the cart now shows the fields, the order payload is validated against the same quantities.
$wc = fe17_cart();
$fe17_bl = fe17_add( $wc, $fe17_prod, $fe17_slot, 1, 'block@example.com' );
$fe17_bo = fe17_order( 175102, array( $fe17_bl ), 'block@example.com' );
$fe17_thrown = '';
try {
	Attendees::save_store_api( $fe17_bo, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '' ) ) ) );
} catch ( \Exception $e ) {
	$fe17_thrown = $e->getMessage();
}
check( 'FE17-W2: checkout block without the required answer is refused with the field message', '' !== $fe17_thrown );
Attendees::save_store_api( $fe17_bo, array( 'extensions' => array( 'wpcap' => array( 'attendees' => wp_json_encode( array( $fe17_type => array( array( 'name' => 'Cy', 'answers' => array( 'groesse' => '160' ) ) ) ) ) ) ) ) );
$fe17_bcore = Woo::reserve( $fe17_bo );
$fe17_bo->status = 'processing';
$fe17_bo->paid = true;
Woo::sync_paid_order( 175102 );
check( 'FE17-W2: checkout block with the answer: tickets issued with the answer', is_int( $fe17_bcore ) && 1 === count( tickets( $fe17_bcore ) ) && 1 === fe17_answers( $fe17_bcore ) );
$GLOBALS['wpcap_test_wc'] = null;

echo "FE17-W3: slot choice in the admin order editor\n";
$fe17_slot2 = svc_slot( $fe17_res, 104 );
$fe17_past = svc_slot( $fe17_res, -5 );
$fe17_other_res = svc_resource( $fe17_event, array( 'ticket_type_id' => $fe17_type, 'capacity' => 3 ) );
$fe17_other_slot = svc_slot( $fe17_other_res, 90 );
$fe17_ao = fe17_order( 175201, array( array( $fe17_prod, 2 ) ), 'admin@example.com' );
$fe17_item = $fe17_ao->items[0];
$fe17_html = fe17_render( $fe17_item, $fe17_prod );
check( 'FE17-W3: the order editor offers the open future slots of the resource with a nonce', false !== strpos( $fe17_html, 'name="' . ServiceSlots::ADMIN_FIELD . '[' . $fe17_item->get_id() . ']"' ) && false !== strpos( $fe17_html, 'value="' . $fe17_slot2 . '"' ) && false === strpos( $fe17_html, 'value="' . $fe17_past . '"' ) && false === strpos( $fe17_html, 'value="' . $fe17_other_slot . '"' ) && false !== strpos( $fe17_html, 'name="' . ServiceSlots::ADMIN_NONCE . '"' ) && ! preg_match( '/\son[a-z]+=/i', $fe17_html ) );
check( 'FE17-W3: ticket products get no slot choice', '' === fe17_render( new WC_Order_Item_Product( 175990, new WC_Product( 175991 ), 1, '10.00' ), new WC_Product( 175991 ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'edit_shop_orders' );
check( 'FE17-W3: staff without the order capability see no slot choice', '' === fe17_render( $fe17_item, $fe17_prod ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_slot2 ) );
check( 'FE17-W3: saving without the order capability changes nothing', array() === $fe17_r['saved'] && $fe17_r['errors'] && '' === $fe17_item->get_meta( ServiceSlots::ITEM_SLOT ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_slot2 ), 'forged' );
check( 'FE17-W3: an invalid nonce changes nothing', array() === $fe17_r['saved'] && '' === $fe17_item->get_meta( ServiceSlots::ITEM_SLOT ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_other_slot ) );
check( 'FE17-W3: a slot of another resource is refused', array() === $fe17_r['saved'] && false !== strpos( implode( ' ', $fe17_r['errors'] ), 'gehört nicht' ) && '' === $fe17_item->get_meta( ServiceSlots::ITEM_SLOT ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_past ) );
check( 'FE17-W3: a slot that already started is refused', array() === $fe17_r['saved'] && false !== strpos( implode( ' ', $fe17_r['errors'] ), 'nicht buchbar' ) );
$fe17_block = svc_book( $fe17_slot2, 'voll@example.com', 2, array( 'actor' => 'admin' ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_slot2 ) );
check( 'FE17-W3: a slot without room for the places of the line is refused (capacity like the checkout)', array() === $fe17_r['saved'] && false !== strpos( implode( ' ', $fe17_r['errors'] ), 'nur noch 1 Plätze frei' ) && (bool) array_filter( $fe17_ao->notes, static fn( $n ) => false !== strpos( $n, 'nicht gespeichert' ) ) );
ServiceBookings::release_hold( (int) $fe17_block['booking_id'] );

// Paid order refused earlier because the slot was missing: saving the slot issues the tickets.
$fe17_ao->status = 'processing';
$fe17_ao->paid = true;
$fe17_first = Woo::sync_paid_order( 175201 );
check( 'FE17-W3: precondition – a paid admin order without slot is refused with wpcap_service_slot_missing', is_wp_error( $fe17_first ) && 'wpcap_service_slot_missing' === $fe17_first->get_error_code() && ! Woo::core_order_ids( $fe17_ao ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => (string) $fe17_slot2 ) );
$fe17_acore = Woo::core_order_ids( $fe17_ao );
$fe17_abk = ServiceBookings::get( (int) $fe17_item->get_meta( ServiceSlots::ITEM_BOOKING ) );
check( 'FE17-W3: the slot is stored as line meta with the visible date and an order note', array( $fe17_item->get_id() ) === $fe17_r['saved'] && $fe17_slot2 === (int) $fe17_item->get_meta( ServiceSlots::ITEM_SLOT ) && '' !== (string) $fe17_item->get_meta( 'Termin' ) && (bool) array_filter( $fe17_ao->notes, static fn( $n ) => false !== strpos( $n, 'Zeitfenster für' ) && false !== strpos( $n, 'gewählt' ) ) );
check( 'FE17-W3: after saving, the paid order books the slot and issues the tickets like a checkout order', $fe17_acore && $fe17_abk && 'confirmed' === $fe17_abk->status && (int) $fe17_abk->order_id === (int) $fe17_acore[0] && $fe17_slot2 === (int) $fe17_abk->slot_id && 2 === count( tickets( (int) $fe17_acore[0] ) ) );
check( 'FE17-W3: the issued booking uses the billing address of the order', 'admin@example.com' === (string) $fe17_abk->customer_email );
$fe17_html = fe17_render( $fe17_item, $fe17_prod );
check( 'FE17-W3: once booked, the editor shows the booking instead of a choice', false !== strpos( $fe17_html, 'Buchung #' . (int) $fe17_abk->booking_id ) && false === strpos( $fe17_html, '<select' ) );
$fe17_r = fe17_save( $fe17_ao, array( $fe17_item->get_id() => $fe17_slot ) );
check( 'FE17-W3: a booked line cannot be moved to another slot in the editor', array() === $fe17_r['saved'] && $fe17_slot2 === (int) $fe17_item->get_meta( ServiceSlots::ITEM_SLOT ) && 'confirmed' === svc_status( (int) $fe17_abk->booking_id ) );
Woo::sync_paid_order( 175201 );
check( 'FE17-W3: a replayed paid status changes nothing (still two tickets)', 2 === count( tickets( (int) $fe17_acore[0] ) ) );

// Unpaid admin order: the slot is saved, the booking happens on payment (pending orders are not reserved).
$fe17_slot3 = svc_slot( $fe17_res, 128 );
$fe17_po = fe17_order( 175202, array( array( $fe17_prod, 1 ) ), 'pending@example.com' );
$fe17_r = fe17_save( $fe17_po, array( $fe17_po->items[0]->get_id() => $fe17_slot3 ) );
check( 'FE17-W3: an unpaid order only stores the choice (no hold, no Pass Captain order yet)', array( $fe17_po->items[0]->get_id() ) === $fe17_r['saved'] && ! Woo::core_order_ids( $fe17_po ) && '' === (string) $fe17_po->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) );
$fe17_po->status = 'processing';
$fe17_po->paid = true;
Woo::sync_paid_order( 175202 );
$fe17_pcore = Woo::core_order_ids( $fe17_po );
check( 'FE17-W3: paying the order later books the chosen slot and issues the ticket', $fe17_pcore && 'confirmed' === svc_status( (int) $fe17_po->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) ) && 1 === count( tickets( (int) $fe17_pcore[0] ) ) );
check( 'FE17-W3: the missing participant data of an order without checkout is noted, tickets are issued anyway', (bool) array_filter( $fe17_po->notes, static fn( $n ) => false !== strpos( $n, 'Pflichtangaben' ) ) );

// A cart hold on the line (order created from a checkout that never finished) is released when staff pick another slot.
$wc = fe17_cart();
$fe17_hl = fe17_add( $wc, $fe17_prod, $fe17_slot3, 1, 'hold@example.com' );
$fe17_ho = fe17_order( 175203, array( $fe17_hl ), 'hold@example.com' );
$fe17_old_hold = (int) $fe17_hl['wpcap_service']['booking_id'];
$fe17_r = fe17_save( $fe17_ho, array( $fe17_ho->items[0]->get_id() => $fe17_slot2 ) );
check( 'FE17-W3: changing the slot of a line with an unlinked hold releases the hold', array( $fe17_ho->items[0]->get_id() ) === $fe17_r['saved'] && 'expired' === svc_status( $fe17_old_hold ) && '' === (string) $fe17_ho->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) );
$GLOBALS['wpcap_test_wc'] = null;

echo "FE17-W3: REST orders with _wpcap_service_slot_id\n";
$fe17_ro = fe17_order( 175301, array( array( $fe17_prod, 1 ) ), 'rest@example.com' );
$fe17_ro->items[0]->update_meta_data( ServiceSlots::ITEM_SLOT, $fe17_other_slot );
$fe17_v = ServiceSlots::rest_validate_order( $fe17_ro );
check( 'FE17-W3: REST: a slot of another resource is refused before the order is stored (HTTP 400)', is_wp_error( $fe17_v ) && 'wpcap_service_slot_invalid' === $fe17_v->get_error_code() && 400 === $fe17_v->get_error_data()['status'] );
$fe17_ro->items[0]->update_meta_data( ServiceSlots::ITEM_SLOT, $fe17_past );
check( 'FE17-W3: REST: a past slot is refused', is_wp_error( ServiceSlots::rest_validate_order( $fe17_ro ) ) );
$fe17_ro->items[0]->update_meta_data( ServiceSlots::ITEM_SLOT, $fe17_slot3 );
$fe17_v = ServiceSlots::rest_validate_order( $fe17_ro );
check( 'FE17-W3: REST: a valid slot passes and gets the visible date', $fe17_v === $fe17_ro && '' !== (string) $fe17_ro->items[0]->get_meta( 'Termin' ) );
$fe17_nometa = fe17_order( 175302, array( array( $fe17_prod, 1 ) ) );
check( 'FE17-W3: REST: lines without slot stay allowed (refused on payment as before)', $fe17_nometa === ServiceSlots::rest_validate_order( $fe17_nometa ) );
$fe17_ro->status = 'processing';
$fe17_ro->paid = true;
Woo::sync_paid_order( 175301 );
$fe17_rcore = Woo::core_order_ids( $fe17_ro );
check( 'FE17-W3: REST: the paid order books the slot from the line meta and issues the ticket', $fe17_rcore && 'confirmed' === svc_status( (int) $fe17_ro->items[0]->get_meta( ServiceSlots::ITEM_BOOKING ) ) && 1 === count( tickets( (int) $fe17_rcore[0] ) ) );

// Slot of a resource with another price position (bypassing the REST check): refused when reserving.
list( $fe17_event2, $fe17_type2 ) = svc_event( 1000 );
$fe17_res2 = svc_resource( $fe17_event2, array( 'ticket_type_id' => $fe17_type2, 'capacity' => 3 ) );
$fe17_slot_t2 = svc_slot( $fe17_res2, 85 );
$fe17_xo = fe17_order( 175303, array( array( $fe17_prod, 1 ) ) );
$fe17_xo->items[0]->update_meta_data( ServiceSlots::ITEM_SLOT, $fe17_slot_t2 );
$fe17_x = Woo::reserve( $fe17_xo, true );
check( 'FE17-W3: a slot whose resource sells another price position is refused (no unlinked booking)', is_wp_error( $fe17_x ) && 'wpcap_service_slot_invalid' === $fe17_x->get_error_code() && ! Woo::core_order_ids( $fe17_xo ) );

$GLOBALS['wpcap_test_hooks'] = $fe17_saved_hooks;
$GLOBALS['wpcap_test_user_id'] = $fe17_saved_user;
$GLOBALS['wpcap_test_denied_caps'] = $fe17_saved_denied;
$GLOBALS['wpcap_test_wc'] = null;
