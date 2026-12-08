<?php
/**
 * PASS-FE-17 follow-ups of the WooCommerce slot sale:
 *  - FE17-W1: picker configuration for the script, the add-to-cart form that replaces the add-to-cart
 *    blocks of slot products (posted without JavaScript like the classic form), Store API product data.
 *  - FE17-W2: participant fields of the resource's ticket type are asked in the WooCommerce checkout
 *    (classic and block) and reach the issued tickets.
 *  - FE17-W3: slot choice for orders created in the admin (order editor: nonce, capability, checks,
 *    booking on payment, immediate booking of an already paid order) and over REST (line meta
 *    _wpcap_service_slot_id, REST errors, slot of another resource refused at the hold).
 *
 * Uses the WooCommerce fakes of bootstrap.php and lib/fixtures_shared.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';

use PassCaptain\ServiceBookings;
use PassCaptain\Integrations\WooCommerce\Attendees;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Integrations\WooCommerce\ServiceSlotOrders;
use PassCaptain\Integrations\WooCommerce\ServiceSlotPicker;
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
if ( ! function_exists( 'wp_script_is' ) ) { function wp_script_is( $h, $l = 'enqueued' ) { return false; } }
if ( ! function_exists( 'wp_register_script' ) ) { function wp_register_script( ...$a ) { return true; } }
if ( ! function_exists( 'rest_url' ) ) { function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . ltrim( $p, '/' ); } }
if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( $u ) { return (string) $u; } }
if ( ! class_exists( 'WC_REST_Exception' ) ) {
	class WC_REST_Exception extends Exception { public $error_code; public function __construct( $code, $message, $status = 400 ) { parent::__construct( $message, $status ); $this->error_code = $code; } public function getErrorCode() { return $this->error_code; } }
}
class Fw_Order extends Wpcap_Test_Woo_Order {
	public function add_meta_data( $k, $v, $unique = false ) { $this->meta[ $k ] = array_merge( (array) ( $this->meta[ $k ] ?? array() ), array( $v ) ); }
}
class Fw_Product extends WC_Product { public function get_permalink() { return 'https://shop.example.test/produkt/' . $this->id . '/'; } public function get_id() { return $this->id; } }
class Fw_Cart extends Wpcap_Ms_Cart {}
class Fw_WC extends Wpcap_Ms_WC { public function payment_gateways() { return null; } }

wpcap_test_ensure_registered( ServiceSlots::class );

function fw_cart( $store_api = false ) {
	$wc = new Fw_WC();
	$wc->cart = new Fw_Cart();
	$wc->store_api = $store_api;
	$GLOBALS['wpcap_test_wc'] = $wc;
	return $wc;
}
function fw_product( $resource_id ) {
	static $id = 93000;
	$product = new Fw_Product( ++$id );
	$product->update_meta_data( ServiceSlots::PRODUCT_META, $resource_id );
	$GLOBALS['wpcap_test_products'][ $id ] = $product;
	return $product;
}
/** Cart line of a slot product (classic form fields → add_cart_item_data()). */
function fw_add( $wc, $product, $slot_id, $qty, $email = 'kunde@example.com' ) {
	svc_reset_limits();
	$_REQUEST = array( 'wpcap_service_slot' => $slot_id, 'wpcap_service_email' => $email, 'wpcap_service_form' => wp_generate_uuid4() );
	try {
		$data = ServiceSlots::add_cart_item_data( array(), $product->id, 0, $qty );
	} catch ( \Throwable $e ) {
		$_REQUEST = array();
		return $e->getMessage();
	}
	$_REQUEST = array();
	$key = 'fw' . count( $wc->cart->cart_contents ) . uniqid();
	$line = array( 'key' => $key, 'data' => $product, 'quantity' => $qty ) + $data;
	$wc->cart->cart_contents[ $key ] = $line;
	return $line;
}
/** Order line of a product (admin/REST: no cart data unless $line is given). */
function fw_item( $product, $qty, $line = null ) {
	static $item_id = 93500;
	$item = new WC_Order_Item_Product( ++$item_id, $product, $qty, number_format( 25 * $qty, 2, '.', '' ) );
	if ( $line ) {
		ServiceSlots::order_line_item( $item, $line['key'], $line );
	}
	return $item;
}
function fw_order( $id, array $items, $email = 'kunde@example.com' ) {
	$order = new Fw_Order( $id );
	$order->email = $email;
	$order->payment_method = 'stripe';
	$order->items = $items;
	$order->total = (string) ( 25 * array_sum( array_map( static fn( $i ) => $i->get_quantity(), $items ) ) );
	return $order;
}
function fw_notices() {
	$notices = get_transient( 'wpcap_admin_notices_' . get_current_user_id() );
	delete_transient( 'wpcap_admin_notices_' . get_current_user_id() );
	return implode( ' | ', array_column( is_array( $notices ) ? $notices : array(), 'message' ) );
}
function fw_rest( $item ) {
	try {
		ServiceSlotOrders::rest_set_item( $item, array() );
		return null;
	} catch ( \Exception $e ) {
		return $e;
	}
}

list( $fw_event, $fw_type ) = svc_event( 2500 );
$fw_res = svc_resource( $fw_event, array( 'ticket_type_id' => $fw_type, 'capacity' => 3 ) );
$fw_other_res = svc_resource( $fw_event, array( 'ticket_type_id' => $fw_type, 'capacity' => 3 ) );
$fw_slot = svc_slot( $fw_res, 72 );
$fw_slot2 = svc_slot( $fw_res, 96 );
$fw_slot3 = svc_slot( $fw_res, 120 );
$fw_slot4 = svc_slot( $fw_res, 144 );
$fw_other_slot = svc_slot( $fw_other_res, 80 );
$fw_prod = fw_product( $fw_res );
$fw_plain = new Fw_Product( 93999 );
$GLOBALS['wpcap_test_products'][93999] = $fw_plain;

echo "FE17-W1: slot picker for block product pages and Store API frontends\n";
$GLOBALS['wpcap_test_user_id'] = 0; // Guest on the product page (no prefilled account e-mail).
$GLOBALS['product'] = $fw_prod;
ob_start();
ServiceSlots::render_picker();
$fw_classic = (string) ob_get_clean();
unset( $GLOBALS['product'] );
preg_match( '/data-wpcap-wc-service="([^"]*)"/', $fw_classic, $fw_m );
$fw_cfg = json_decode( html_entity_decode( $fw_m[1] ?? '', ENT_QUOTES ), true );
check( 'classic picker carries the script configuration (classic mode: the form is posted normally)', is_array( $fw_cfg ) && 'classic' === $fw_cfg['mode'] && $fw_event === $fw_cfg['eventId'] && $fw_res === $fw_cfg['resourceId'] && 'Europe/Vienna' === $fw_cfg['tz'] && $fw_cfg['productId'] === $fw_prod->id && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $fw_cfg['week'] ) && $fw_cfg['lastWeek'] >= $fw_cfg['week'] && 3 === $fw_cfg['maxQty'] );
check( 'classic picker keeps its fields and gets the hooks of the script (list, live region, week labels)', false !== strpos( $fw_classic, 'name="wpcap_service_slot" value="' . $fw_slot . '"' ) && false !== strpos( $fw_classic, 'class="wpcap-wc-service-list"' ) && false !== strpos( $fw_classic, 'aria-live="polite"' ) && false !== strpos( $fw_classic, 'data-next-label=' ) );

$fw_block = new class( $fw_prod->id ) { public $context; public function __construct( $id ) { $this->context = array( 'postId' => $id ); } };
$fw_html = ServiceSlotPicker::render_block( '<form class="wc-block-add-to-cart-with-options">native</form>', array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), $fw_block );
check( 'block page: the add-to-cart block of a slot product becomes the slot form (picker, places, button)', false === strpos( $fw_html, 'native' ) && false !== strpos( $fw_html, '<legend>Zeitfenster wählen</legend>' ) && false !== strpos( $fw_html, 'name="add-to-cart" value="' . $fw_prod->id . '"' ) && false !== strpos( $fw_html, 'name="quantity"' ) && false !== strpos( $fw_html, 'max="3"' ) && false !== strpos( $fw_html, 'role="status"' ) );
check( 'block page form: store mode for the script, posts to the product page without JavaScript, no inline handlers', false !== strpos( $fw_html, '&quot;mode&quot;:&quot;store&quot;' ) && false !== strpos( $fw_html, 'method="post"' ) && false !== strpos( $fw_html, 'action="https://shop.example.test/produkt/' . $fw_prod->id . '/"' ) && ! preg_match( '/\son[a-z]+=/i', $fw_html ) );
check( 'block page form: every field the add-to-cart handler reads is in the form', false !== strpos( $fw_html, 'name="wpcap_service_slot"' ) && false !== strpos( $fw_html, 'name="wpcap_service_email"' ) && false !== strpos( $fw_html, 'name="wpcap_service_form"' ) );
$fw_wc = fw_cart();
preg_match( '/name="wpcap_service_form" value="([^"]+)"/', $fw_html, $fw_form );
$_REQUEST = array( 'add-to-cart' => $fw_prod->id, 'quantity' => 1, 'wpcap_service_slot' => $fw_slot, 'wpcap_service_email' => 'block@example.com', 'wpcap_service_form' => $fw_form[1] ?? '' );
svc_reset_limits();
$fw_posted = ServiceSlots::add_cart_item_data( array(), $fw_prod->id, 0, 1 );
$_REQUEST = array();
check( 'block page form posted without JavaScript: the slot is held like from the classic form', 'held' === svc_status( (int) ( $fw_posted['wpcap_service']['booking_id'] ?? 0 ) ) );
ServiceBookings::release_hold( (int) $fw_posted['wpcap_service']['booking_id'] );
check( 'a block output that already contains the classic picker stays unchanged', '<div id="wpcap-wc-service">x</div>' === ServiceSlotPicker::render_block( '<div id="wpcap-wc-service">x</div>', array( 'blockName' => 'woocommerce/add-to-cart-form' ), $fw_block ) );
$fw_plain_block = new class() { public $context = array( 'postId' => 93999 ); };
check( 'other products and other blocks keep their output', 'native' === ServiceSlotPicker::render_block( 'native', array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), $fw_plain_block ) && 'native' === ServiceSlotPicker::render_block( 'native', array( 'blockName' => 'core/paragraph' ), $fw_block ) );
$fw_data = ServiceSlotPicker::product_data( $fw_prod );
check( 'Store API product data: resource, event, time zone, places and the slots route', $fw_res === $fw_data['service_slots']['resource_id'] && $fw_event === $fw_data['service_slots']['event_id'] && 'Europe/Vienna' === $fw_data['service_slots']['timezone'] && 3 === $fw_data['service_slots']['max_quantity'] && str_ends_with( $fw_data['service_slots']['slots_url'], 'pass-captain/v1/events/' . $fw_event . '/service-slots' ) );
check( 'Store API product data is null for other products', array( 'service_slots' => null ) === ServiceSlotPicker::product_data( $fw_plain ) );
$fw_strings = ServiceSlotPicker::i18n();
check( 'script strings are translatable source strings (no empty entries)', count( $fw_strings ) >= 15 && ! in_array( '', $fw_strings, true ) );

$GLOBALS['wpcap_test_user_id'] = 1;

echo "FE17-W2: participant fields of the price ticket type in the WooCommerce checkout\n";
woo_t_field( $fw_type, 'fw_alter', 'Alter' );
$fw_wc = fw_cart();
$fw_line = fw_add( $fw_wc, $fw_prod, $fw_slot, 2 );
$fw_req = Attendees::cart_data()['attendee_types'];
check( 'the checkout asks the participant fields for a slot line (block: cart extension data)', 1 === count( $fw_req ) && $fw_type === $fw_req[0]['ticket_type_id'] && 2 === $fw_req[0]['quantity'] && 'fw_alter' === $fw_req[0]['fields'][0]['key'] );
check( 'checkout quantities: tickets plus slot price positions; ticket limits keep counting tickets only', array( $fw_type => 2 ) === Woo::checkout_quantities() && array() === Woo::cart_quantities() );
$_POST = array();
$fw_errors = new WP_Error();
Attendees::validate_classic( array(), $fw_errors );
check( 'classic checkout: missing required answers of the slot line are reported', '' !== (string) $fw_errors->get_error_code() && false !== strpos( $fw_errors->get_error_message(), 'Alter' ) );
$_POST = array( Attendees::POST_KEY => array( $fw_type => array( array( 'name' => 'Ada', 'answers' => array( 'fw_alter' => '31' ) ), array( 'name' => 'Bob', 'answers' => array( 'fw_alter' => '42' ) ) ) ) );
$fw_errors = new WP_Error();
Attendees::validate_classic( array(), $fw_errors );
$fw_order = fw_order( 93101, array( fw_item( $fw_prod, 2, $fw_line ) ) );
Attendees::save_classic( $fw_order );
$_POST = array();
check( 'classic checkout: complete answers pass and are stored on the order', ! '' !== (string) $fw_errors->get_error_code() && 2 === count( Attendees::for_order( $fw_order ) ) );
$fw_core = Woo::reserve( $fw_order );
$fw_bid = (int) $fw_order->items[0]->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'the hold succeeds with the answers (before W2: refused with the field message)', is_int( $fw_core ) && (int) ServiceBookings::get( $fw_bid )->order_id === $fw_core );
$fw_order->status = 'processing';
$fw_order->paid = true;
Woo::sync_paid_order( 93101 );
$fw_answers = $wpdb->get_col( "SELECT a.answer FROM {$p}wpcap_participant_answers a INNER JOIN {$p}wpcap_tickets t ON t.ticket_id=a.ticket_id WHERE t.order_id=" . (int) $fw_core . ' ORDER BY a.answer' );
check( 'payment confirms the booking; its tickets carry the participant answers', 'confirmed' === svc_status( $fw_bid ) && array( '31', '42' ) === $fw_answers );
$fw_wc = fw_cart( true );
$fw_line_b = fw_add( $fw_wc, $fw_prod, $fw_slot2, 1, 'block@example.com' );
$fw_order_b = fw_order( 93102, array( fw_item( $fw_prod, 1, $fw_line_b ) ), 'block@example.com' );
$fw_route = null;
try {
	Attendees::save_store_api( $fw_order_b, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '' ) ) ) );
} catch ( \Throwable $e ) {
	$fw_route = $e;
}
check( 'checkout block: missing answers of the slot line refuse the order with the field message', $fw_route && false !== strpos( $fw_route->getMessage(), 'Alter' ) );
Attendees::save_store_api( $fw_order_b, array( 'extensions' => array( 'wpcap' => array( 'attendees' => wp_json_encode( array( $fw_type => array( array( 'answers' => array( 'fw_alter' => '50' ) ) ) ) ) ) ) ) );
check( 'checkout block: the answers for the slot line are accepted and the hold succeeds', 1 === count( Attendees::for_order( $fw_order_b ) ) && is_int( Woo::reserve( $fw_order_b ) ) );
$wpdb->query( "UPDATE {$p}wpcap_participant_fields SET status='inactive' WHERE ticket_type_id=" . (int) $fw_type );

echo "FE17-W3: slot choice in the order editor\n";
$GLOBALS['wpcap_test_wc'] = null;
$fw_a_item = fw_item( $fw_prod, 2 );
$fw_a = fw_order( 93201, array( $fw_a_item ), 'admin@example.com' );
ob_start();
ServiceSlotOrders::render_item( $fw_a_item->get_id(), $fw_a_item, $fw_prod );
$fw_sel = (string) ob_get_clean();
check( 'editor: a slot line without slot shows the selector of free slots with hint and nonce', false !== strpos( $fw_sel, 'name="wpcap_service_slot[' . $fw_a_item->get_id() . ']"' ) && false !== strpos( $fw_sel, '<option value="' . $fw_slot2 . '"' ) && false === strpos( $fw_sel, '<option value="' . $fw_other_slot . '"' ) && false !== strpos( $fw_sel, 'name="wpcap_service_slot_nonce"' ) && false !== strpos( $fw_sel, 'keine Tickets aus' ) && false !== strpos( $fw_sel, '<label for="wpcap-wc-order-slot-' . $fw_a_item->get_id() . '"' ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'edit_shop_orders' );
ob_start();
ServiceSlotOrders::render_item( $fw_a_item->get_id(), $fw_a_item, $fw_prod );
check( 'editor: users without edit_shop_orders see no selector', '' === ob_get_clean() );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot2 ), 'wpcap_service_slot_nonce' => 'n' ) );
check( 'editor: saving without edit_shop_orders is refused', '' === (string) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) && false !== strpos( fw_notices(), 'Berechtigung' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot2 ), 'wpcap_service_slot_nonce' => 'forged' ) );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot2 ) ) );
check( 'editor: a missing or wrong nonce is refused', '' === (string) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_other_slot ), 'wpcap_service_slot_nonce' => 'n' ) );
check( 'editor: a slot of another resource is refused with a message', '' === (string) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) && false !== strpos( fw_notices(), 'gehört nicht zu diesem Produkt' ) );
$fw_taken = ServiceBookings::reserve( $fw_slot2, 'voll@example.com', 2, 0, 10, 'fw-full-' . uniqid(), array( 'actor' => 'admin' ) );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot2 ), 'wpcap_service_slot_nonce' => 'n' ) );
check( 'editor: a slot without room for the quantity is refused with the free places', '' === (string) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) && false !== strpos( fw_notices(), 'nicht genug Platz frei (frei: 0)' ) );
ServiceBookings::release_hold( (int) $fw_taken['booking_id'] );
$fw_held = ServiceBookings::reserve( $fw_slot3, 'admin@example.com', 2, 0, 15, 'fw-held-' . uniqid(), array( 'actor' => 'admin' ) );
$fw_a_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_slot3 );
$fw_a_item->update_meta_data( ServiceSlots::ITEM_BOOKING, (int) $fw_held['booking_id'] );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot2 ), 'wpcap_service_slot_nonce' => 'n' ) );
check( 'editor: a valid choice is stored with the visible date; the hold of an earlier choice is released', $fw_slot2 === (int) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) && '' !== (string) $fw_a_item->get_meta( 'Termin' ) && '' === (string) $fw_a_item->get_meta( ServiceSlots::ITEM_BOOKING ) && 'expired' === svc_status( (int) $fw_held['booking_id'] ) );
check( 'editor: the choice is noted on the order and audited', (bool) array_filter( $fw_a->notes, static fn( $n ) => false !== strpos( $n, 'Zeitfenster gewählt' ) ) && (bool) svc_audit( 'woocommerce_order_slot_chosen', 93201 ) );
check( 'editor: choosing a slot on an unpaid order books nothing yet (booking with the payment)', ! Woo::core_order_ids( $fw_a ) );
$fw_a->status = 'processing';
$fw_a->paid = true;
Woo::sync_paid_order( 93201 );
$fw_a_bid = (int) $fw_a_item->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'payment of the admin order books the chosen slot through the checkout path and confirms it', $fw_a_bid > 0 && 'confirmed' === svc_status( $fw_a_bid ) && $fw_slot2 === (int) ServiceBookings::get( $fw_a_bid )->slot_id && 2 === count( tickets( Woo::core_order_ids( $fw_a )[0] ) ) );
ob_start();
ServiceSlotOrders::render_item( $fw_a_item->get_id(), $fw_a_item, $fw_prod );
$fw_locked = (string) ob_get_clean();
check( 'editor: a booked line shows its booking instead of a selector', false === strpos( $fw_locked, '<select' ) && false !== strpos( $fw_locked, 'Buchung #' . $fw_a_bid ) );
ServiceSlotOrders::save_items( 93201, array( 'wpcap_service_slot' => array( $fw_a_item->get_id() => $fw_slot ), 'wpcap_service_slot_nonce' => 'n' ) );
check( 'editor: a booked line cannot be moved to another slot', $fw_slot2 === (int) $fw_a_item->get_meta( ServiceSlots::ITEM_SLOT ) && 'confirmed' === svc_status( $fw_a_bid ) );

$fw_p_item = fw_item( $fw_prod, 1 );
$fw_po = fw_order( 93202, array( $fw_p_item ), 'paid@example.com' );
$fw_po->status = 'processing';
$fw_po->paid = true;
$fw_refused = Woo::sync_paid_order( 93202 );
check( 'a paid admin order without slot is refused (order note names the editor)', is_wp_error( $fw_refused ) && 'wpcap_service_slot_missing' === $fw_refused->get_error_code() && (bool) array_filter( $fw_po->notes, static fn( $n ) => false !== strpos( $n, 'bei der Position' ) ) );
ServiceSlotOrders::save_items( 93202, array( 'wpcap_service_slot' => array( $fw_p_item->get_id() => $fw_slot3 ), 'wpcap_service_slot_nonce' => 'n' ) );
$fw_p_bid = (int) $fw_p_item->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'choosing the slot of that paid order books and confirms it right away', $fw_p_bid > 0 && 'confirmed' === svc_status( $fw_p_bid ) && 1 === count( Woo::core_order_ids( $fw_po ) ) );

echo "FE17-W3: slot as line meta of REST orders\n";
$fw_r_item = fw_item( $fw_prod, 1 );
$fw_r_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_other_slot );
$fw_e = fw_rest( $fw_r_item );
check( 'REST: a slot of another resource is refused (400)', $fw_e instanceof WC_REST_Exception && 'wpcap_service_slot_invalid' === $fw_e->getErrorCode() && 400 === $fw_e->getCode() );
$fw_r_item->update_meta_data( ServiceSlots::ITEM_SLOT, 999999 );
check( 'REST: an unknown slot is refused', fw_rest( $fw_r_item ) instanceof WC_REST_Exception );
$fw_r_big = fw_item( $fw_prod, 3 );
$fw_r_big->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_slot );
check( 'REST: a slot without room for the quantity is refused', fw_rest( $fw_r_big ) instanceof WC_REST_Exception );
$fw_r_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_slot4 );
check( 'REST: a valid slot is accepted and gets the visible date', null === fw_rest( $fw_r_item ) && '' !== (string) $fw_r_item->get_meta( 'Termin' ) );
$fw_n_item = fw_item( $fw_prod, 1 );
check( 'REST: a line without slot is accepted (it can be chosen in the editor)', null === fw_rest( $fw_n_item ) && null === fw_rest( fw_item( $fw_plain, 1 ) ) );
$fw_ro = fw_order( 93203, array( $fw_r_item ), 'rest@example.com' );
$fw_ro->status = 'processing';
$fw_ro->paid = true;
ServiceSlotOrders::rest_inserted( $fw_ro );
$fw_r_bid = (int) $fw_r_item->get_meta( ServiceSlots::ITEM_BOOKING );
check( 'REST: a paid order with the slot as line meta is booked and confirmed', $fw_r_bid > 0 && 'confirmed' === svc_status( $fw_r_bid ) );
$fw_r_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_slot3 );
$fw_e = fw_rest( $fw_r_item );
check( 'REST: moving a booked line to another slot is refused (409)', $fw_e instanceof WC_REST_Exception && 'wpcap_service_slot_locked' === $fw_e->getErrorCode() && 409 === $fw_e->getCode() );
$fw_r_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_slot4 );
check( 'REST: an update that keeps the booked slot passes', null === fw_rest( $fw_r_item ) );
$fw_x_item = fw_item( $fw_prod, 1 );
$fw_x_item->update_meta_data( ServiceSlots::ITEM_SLOT, $fw_other_slot );
$fw_x = Woo::reserve( fw_order( 93204, array( $fw_x_item ), 'x@example.com' ) );
check( 'hold: a slot of another resource set past the REST check is refused (no booking)', is_wp_error( $fw_x ) && 'wpcap_service_slot_invalid' === $fw_x->get_error_code() && '' === (string) $fw_x_item->get_meta( ServiceSlots::ITEM_BOOKING ) );

$GLOBALS['wpcap_test_wc'] = null;
