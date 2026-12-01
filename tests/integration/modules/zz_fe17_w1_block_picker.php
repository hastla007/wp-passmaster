<?php
/**
 * FE17-W1: time slot picker for WooCommerce block product pages and Store API frontends
 * (Integrations\WooCommerce\ServiceSlotPicker, assets/woocommerce/service-picker.js).
 *
 * - render_block: the add-to-cart blocks of a slot product get the picker (wrapper + fieldset with the
 *   script configuration) when they do not contain the classic picker; ticket products, other blocks,
 *   product buttons in a query loop and blocks with the classic picker stay unchanged.
 * - The script is enqueued with the picker; its i18n catalogue uses the informal address.
 * - The classic form keeps its fields (and the script configuration, no inline style or handlers).
 * - Store API `cart/add-item` with `wpcap_service` is still validated by the server (missing slot,
 *   invalid e-mail, slot of another resource refused; a valid choice holds the slot).
 * - Store API product data `extensions.wpcap.service` for headless frontends.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';

use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Integrations\WooCommerce\ServiceSlotPicker;
use PassCaptain\Integrations\WooCommerce\ServiceSlots;

if ( ! function_exists( 'WC' ) ) {
	function WC() { return $GLOBALS['wpcap_test_wc']; }
}
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'user_email' => 'konto@example.com' ); }
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() { return ! empty( $GLOBALS['fe17w1_admin'] ); }
	$fe17w1_admin_stub = true;
}
if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
	function woocommerce_store_api_register_endpoint_data( $args ) { $GLOBALS['fe17w1_store_ext'][] = $args; }
}
if ( ! class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\ProductSchema' ) ) {
	eval( 'namespace Automattic\\WooCommerce\\StoreApi\\Schemas\\V1; class ProductSchema { const IDENTIFIER = "product"; }' );
}

if ( ! class_exists( 'Fe17w1_Product' ) ) {
	class Fe17w1_Product extends WC_Product { public function get_id() { return $this->id; } }
}

// Services module persistently (static guard); the checkout link (ServiceBookingFlow, no guard) and the
// WooCommerce slot hooks only for this file: later modules (zz_p30_e11_checkin_refund.php,
// zzzz_services_a_rules.php) register ServiceBookingFlow themselves, a second registration would link
// a booking twice in the same order transaction (the second link fails, the order is aborted).
wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
$fe17w1_saved_hooks  = $GLOBALS['wpcap_test_hooks'];
$fe17w1_saved_user   = $GLOBALS['wpcap_test_user_id'] ?? null;
$fe17w1_saved_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$fe17w1_saved_wc     = $GLOBALS['wpcap_test_wc'] ?? null;
svc_setup();
wpcap_test_route_exception();
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
wpcap_test_ensure_registered( ServiceSlots::class );

/** Resets the "assets enqueued" flag of the picker. */
function fe17w1_reset_enqueue() {
	$prop = new ReflectionProperty( ServiceSlotPicker::class, 'enqueued' );
	$prop->setValue( null, false );
}
/** Block instance with context. */
function fe17w1_block( array $context ) {
	return (object) array( 'context' => $context );
}

list( $fe_event, $fe_type ) = svc_event( 2500 );
$fe_res   = svc_resource( $fe_event, array( 'ticket_type_id' => $fe_type, 'capacity' => 3 ) );
$fe_other = svc_resource( $fe_event, array( 'ticket_type_id' => $fe_type, 'capacity' => 3 ) );
$fe_slot  = svc_slot( $fe_res, 72 );
$fe_slot2 = svc_slot( $fe_res, 96 );
$fe_foreign_slot = svc_slot( $fe_other, 80 );

$fe_prod = new Fe17w1_Product( 93101 );
$fe_prod->update_meta_data( ServiceSlots::PRODUCT_META, $fe_res );
$GLOBALS['wpcap_test_products'][93101] = $fe_prod;
$fe_ticket = new WC_Product( 93102 );
$fe_ticket->update_meta_data( Woo::PRODUCT_META, $fe_type );
$GLOBALS['wpcap_test_products'][93102] = $fe_ticket;

echo "FE17-W1: picker on block product templates\n";
$fe_block_html = '<form class="wp-block-add-to-cart-with-options" data-wp-interactive="woocommerce/add-to-cart-with-options" data-wp-on--submit="actions.addToCart"><input type="number" class="qty" name="quantity" value="1"><button type="submit" class="wc-block-components-product-button__button">In den Warenkorb</button></form>';
check( 'FE17-W1: render_block filter registered', false !== has_filter( 'render_block', array( ServiceSlotPicker::class, 'render_block' ) ) );

fe17w1_reset_enqueue();
$fe_out = ServiceSlotPicker::render_block( $fe_block_html, array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), fe17w1_block( array( 'postId' => 93101 ) ) );
preg_match( '/data-wpcap-wcsp="([^"]*)"/', $fe_out, $fe_m );
$fe_cfg = $fe_m ? json_decode( html_entity_decode( $fe_m[1], ENT_QUOTES ), true ) : null;
check( 'FE17-W1: slot product block gets the picker in a wrapper before the block output', str_starts_with( $fe_out, '<div class="wpcap-wc-block-service"><fieldset class="wpcap-wc-service"' ) && str_ends_with( $fe_out, $fe_block_html . '</div>' ) );
check( 'FE17-W1: picker lists the free slots and has the e-mail field, the form token and the regions', false !== strpos( $fe_out, 'name="wpcap_service_slot" value="' . $fe_slot . '"' ) && false !== strpos( $fe_out, 'name="wpcap_service_email"' ) && false !== strpos( $fe_out, 'name="wpcap_service_form"' ) && false !== strpos( $fe_out, '<legend>Zeitfenster wählen</legend>' ) && false !== strpos( $fe_out, 'class="wpcap-wc-service-error" role="alert"' ) && false !== strpos( $fe_out, 'role="status" aria-live="polite"' ) );
check( 'FE17-W1: e-mail field has a label', (bool) preg_match( '/<label for="(wpcap-service-email[^"]*)">E-Mail-Adresse für die Buchung<\/label> <input type="email" id="\1"/', $fe_out ) );
check( 'FE17-W1: script configuration names product, event, resource, week and bounds', is_array( $fe_cfg ) && 93101 === $fe_cfg['product'] && $fe_event === $fe_cfg['event'] && $fe_res === $fe_cfg['resource'] && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $fe_cfg['week'] ) && '' !== $fe_cfg['lastWeek'] && 3 === $fe_cfg['maxQty'] && '' !== $fe_cfg['tz'] );
check( 'FE17-W1: no inline handlers or styles in the picker', ! preg_match( '/\son[a-z]+=|\sstyle=/i', $fe_out ) );
check( 'FE17-W1: the picker script is enqueued with the picker', ServiceSlotPicker::assets_enqueued() );

fe17w1_reset_enqueue();
$fe_unchanged = ServiceSlotPicker::render_block( $fe_block_html, array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), fe17w1_block( array( 'postId' => 93102 ) ) );
check( 'FE17-W1: ticket products keep the block output, no script', $fe_block_html === $fe_unchanged && ! ServiceSlotPicker::assets_enqueued() );
check( 'FE17-W1: other blocks are not touched', '<p>x</p>' === ServiceSlotPicker::render_block( '<p>x</p>', array( 'blockName' => 'core/paragraph' ), fe17w1_block( array( 'postId' => 93101 ) ) ) );
check( 'FE17-W1: product buttons in a product collection keep linking to the product page', '<a>Termin wählen</a>' === ServiceSlotPicker::render_block( '<a>Termin wählen</a>', array( 'blockName' => 'woocommerce/product-button' ), fe17w1_block( array( 'postId' => 93101, 'queryId' => 4 ) ) ) );
check( 'FE17-W1: product buttons inside "Add to Cart with Options" are left to the outer block', '<button>x</button>' === ServiceSlotPicker::render_block( '<button>x</button>', array( 'blockName' => 'woocommerce/product-button' ), fe17w1_block( array( 'postId' => 93101, 'woocommerce/isDescendantOfAddToCartWithOptions' => true ) ) ) );
$fe_single = ServiceSlotPicker::render_block( '<a class="add_to_cart_button">Termin wählen</a>', array( 'blockName' => 'woocommerce/product-button' ), fe17w1_block( array( 'postId' => 93101 ) ) );
check( 'FE17-W1: a standalone product button (Single Product block) gets the picker', str_starts_with( $fe_single, '<div class="wpcap-wc-block-service"><fieldset' ) && false !== strpos( $fe_single, 'id="wpcap-wc-service-' ) && false !== strpos( $fe_single, 'id="wpcap-service-email-' ) );

// Compatibility layer of "Add to Cart with Options" (WooCommerce 10+): the classic picker is inside the form.
$GLOBALS['product'] = $fe_prod;
ob_start();
ServiceSlots::render_picker();
$fe_classic = (string) ob_get_clean();
unset( $GLOBALS['product'] );
$fe_legacy_block = '<form class="wp-block-add-to-cart-with-options cart" method="post">' . $fe_classic . '<button type="submit">In den Warenkorb</button></form>';
fe17w1_reset_enqueue();
check( 'FE17-W1: a block that already contains the classic picker is not changed (no second picker)', $fe_legacy_block === ServiceSlotPicker::render_block( $fe_legacy_block, array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), fe17w1_block( array( 'postId' => 93101 ) ) ) && ServiceSlotPicker::assets_enqueued() );
check( 'FE17-W1: classic form keeps its fields and gets the script configuration, no inline style', false !== strpos( $fe_classic, 'name="wpcap_service_slot" value="' . $fe_slot . '"' ) && false !== strpos( $fe_classic, 'data-wpcap-wcsp=' ) && false === strpos( $fe_classic, 'style=' ) && false === strpos( $fe_classic, 'wpcap-wc-block-service' ) );
$fe_add_to_cart_form = ServiceSlotPicker::render_block( '<div class="wp-block-add-to-cart-form"><form class="cart">x</form></div>', array( 'blockName' => 'woocommerce/add-to-cart-form' ), fe17w1_block( array( 'postId' => 93101 ) ) );
check( 'FE17-W1: "Add to Cart Form" without the hook output gets the picker too', false !== strpos( $fe_add_to_cart_form, 'data-wpcap-wcsp=' ) );
if ( ! empty( $fe17w1_admin_stub ) ) {
	$GLOBALS['fe17w1_admin'] = true;
	check( 'FE17-W1: no picker in admin/editor renders', $fe_block_html === ServiceSlotPicker::render_block( $fe_block_html, array( 'blockName' => 'woocommerce/add-to-cart-with-options' ), fe17w1_block( array( 'postId' => 93101 ) ) ) );
	$GLOBALS['fe17w1_admin'] = false;
}

echo "FE17-W1: script strings\n";
$fe_i18n = ServiceSlotPicker::i18n();
$fe_js   = (string) file_get_contents( WPCAP_PATH . 'assets/woocommerce/service-picker.js' );
preg_match_all( '/\bt\.([A-Za-z_]+)/', $fe_js, $fe_keys );
check( 'FE17-W1: every string the script reads is in the catalogue', $fe_keys[1] && ! array_diff( array_unique( $fe_keys[1] ), array_keys( $fe_i18n ) ) );
check( 'FE17-W1: catalogue uses the informal address (no "Sie"/"Ihr")', ! preg_grep( '/\b(Sie|Ihre?n?)\b/', $fe_i18n ) );
check( 'FE17-W1: script has no inline handlers and no eval', ! preg_match( '/\.innerHTML\s*=\s*[^\'"]|\beval\(|new Function|setAttribute\(\s*[\'"]on/', $fe_js ) );

echo "FE17-W1: Store API add-item with wpcap_service is validated by the server\n";
/** Store API add-item: store_api_add_data() + add_cart_item_data(); returns cart data or the RouteException. */
function fe17w1_store_add( $product_id, $service, $qty = 1 ) {
	svc_reset_limits();
	$wc = new Wpcap_Ms_WC();
	$wc->cart = new Wpcap_Ms_Cart();
	$wc->store_api = true;
	$GLOBALS['wpcap_test_wc'] = $wc;
	$request = new class( $service ) { public function __construct( public $service ) {} public function get_param( $k ) { return 'wpcap_service' === $k ? $this->service : null; } };
	try {
		$data = ServiceSlots::store_api_add_data( array( 'id' => $product_id, 'quantity' => $qty, 'cart_item_data' => array() ), $request );
		return ServiceSlots::add_cart_item_data( $data['cart_item_data'], $product_id, 0, $qty );
	} catch ( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
		return $e;
	}
}
$fe_r = fe17w1_store_add( 93101, array( 'slot_id' => 0, 'email' => 'block@example.com', 'form' => 'f1' ) );
check( 'FE17-W1: Store API without a slot is refused (wpcap_service_slot_missing, 400)', $fe_r instanceof \Exception && 'wpcap_service_slot_missing' === $fe_r->error_code && 400 === $fe_r->status );
$fe_r = fe17w1_store_add( 93101, array( 'slot_id' => $fe_slot, 'email' => 'kein-mail', 'form' => 'f1' ) );
check( 'FE17-W1: Store API with an invalid e-mail is refused (wpcap_service_email)', $fe_r instanceof \Exception && 'wpcap_service_email' === $fe_r->error_code );
$fe_r = fe17w1_store_add( 93101, array( 'slot_id' => $fe_foreign_slot, 'email' => 'block@example.com', 'form' => 'f1' ) );
check( 'FE17-W1: Store API with a slot of another resource is refused (wpcap_service_slot_invalid)', $fe_r instanceof \Exception && 'wpcap_service_slot_invalid' === $fe_r->error_code );
$fe_r = fe17w1_store_add( 93101, array( 'slot_id' => $fe_slot2, 'email' => 'block@example.com', 'form' => 'f1' ), 9 );
check( 'FE17-W1: Store API over capacity is refused with the booking error (wpcap_slot_full, 409)', $fe_r instanceof \Exception && 'wpcap_slot_full' === $fe_r->error_code && 409 === $fe_r->status );
$fe_r = fe17w1_store_add( 93101, array( 'slot_id' => $fe_slot2, 'email' => 'block@example.com', 'form' => 'f-ok' ), 2 );
check( 'FE17-W1: Store API with a valid choice holds the slot for the places', is_array( $fe_r ) && 'held' === svc_status( (int) $fe_r['wpcap_service']['booking_id'] ) && 2 === (int) $fe_r['wpcap_service']['quantity'] && $fe_slot2 === (int) $fe_r['wpcap_service']['slot_id'] );
$fe_r = fe17w1_store_add( 93101, null );
check( 'FE17-W1: Store API without wpcap_service is refused for a slot product', $fe_r instanceof \Exception && 'wpcap_service_slot_missing' === $fe_r->error_code );
$_REQUEST = array();

echo "FE17-W1: Store API product data for headless frontends\n";
$GLOBALS['fe17w1_store_ext'] = array();
ServiceSlotPicker::register_store_api();
$fe_ext = $GLOBALS['fe17w1_store_ext'][0] ?? array();
check( 'FE17-W1: product endpoint extension registered under the wpcap namespace', 'product' === ( $fe_ext['endpoint'] ?? '' ) && 'wpcap' === ( $fe_ext['namespace'] ?? '' ) && is_callable( $fe_ext['data_callback'] ?? null ) );
$fe_data = ServiceSlotPicker::product_data( $fe_prod );
check( 'FE17-W1: slot product exposes event, resource, time zone, maximum places and the slots URL', $fe_event === $fe_data['service']['event_id'] && $fe_res === $fe_data['service']['resource_id'] && 3 === $fe_data['service']['max_quantity'] && false !== strpos( $fe_data['service']['slots_url'], 'pass-captain/v1/events/' . $fe_event . '/service-slots' ) && false !== strpos( $fe_data['service']['slots_url'], 'resource=' . $fe_res ) );
check( 'FE17-W1: other products expose service null', array( 'service' => null ) === ServiceSlotPicker::product_data( $fe_ticket ) && array( 'service' => null ) === ServiceSlotPicker::product_data( null ) );

$GLOBALS['wpcap_test_hooks']       = $fe17w1_saved_hooks;
$GLOBALS['wpcap_test_user_id']     = $fe17w1_saved_user;
$GLOBALS['wpcap_test_denied_caps'] = $fe17w1_saved_denied;
$GLOBALS['wpcap_test_wc']          = $fe17w1_saved_wc;
