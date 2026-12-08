<?php
// phpcs:ignoreFile
/**
 * SET-PC-P4 review round (December 2026) over the features since 25.11.2026: regression checks of the
 * confirmed findings.
 *
 * 1. The SMS HTTP gateway sends the administrator-only secret sms_http_secret to sms.http_endpoint; a person
 *    with wpcap_manage_settings (ticket admin package by default) could move the endpoint and receive the
 *    secret. Moving the destination of a stored secret is administrator-only (SettingsAccess::check(),
 *    settings import).
 * 2. The admin-post handler of the per-event cancellation rules checks the capability before the nonce.
 * 3. Uninstall with data removal also removes the WooCommerce time-slot links (line, order and product meta).
 */

use PassCaptain\Integrations\WooCommerce\MetaCleanup;
use PassCaptain\Integrations\WooCommerce\ServiceSlots;
use PassCaptain\Secrets;
use PassCaptain\Settings;
use PassCaptain\SettingsAccess;
use PassCaptain\SettingsManager;

echo "SET-PC-P4 review (12/2026): secret destinations, capability before nonce, uninstall of slot links\n";

$p4d_reset = static function () {
	$GLOBALS['wpcap_test_denied_caps'] = array();
	$GLOBALS['wpcap_test_user_id'] = 1;
};
$p4d_manager = static function () { $GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' ); };
$p4d_reset();

/* ------------------------------------------------------------------ 1. Secret destination */

$p4d_sms_before = Settings::get( 'sms' );
$p4d_secret_before = Secrets::get( 'sms_http_secret' );
$p4d_sms = is_array( $p4d_sms_before ) ? $p4d_sms_before : array();
$p4d_sms['http_endpoint'] = 'https://sms.example.com/send';
Settings::update( array( 'sms' => $p4d_sms ) );
Secrets::set( 'sms_http_secret', 'Bearer p4d-secret-value-1234567890' );
$p4d_moved = array( 'sms' => array_merge( $p4d_sms, array( 'http_endpoint' => 'https://attacker.example.net/collect' ) ) );

check( 'P4D-1: the SMS endpoint is declared as destination of sms_http_secret', 'sms_http_secret' === ( SettingsAccess::SECRET_DESTINATIONS['sms']['http_endpoint'] ?? '' ) );
$p4d_manager();
$p4d_refused = SettingsAccess::check( $p4d_moved );
check( 'P4D-1: a settings manager (no manage_options) cannot move the endpoint while a secret is stored', is_wp_error( $p4d_refused ) && 'wpcap_setting_forbidden' === $p4d_refused->get_error_code() && false !== strpos( $p4d_refused->get_error_message(), 'Endpunkt' ) );
check( 'P4D-1: unchanged endpoint and other SMS fields stay editable for the settings manager', true === SettingsAccess::check( array( 'sms' => array_merge( $p4d_sms, array( 'consent_text' => 'p4d changed text' ) ) ) ) );
check( 'P4D-1: clearing the endpoint stays allowed (nothing is sent anywhere)', true === SettingsAccess::check( array( 'sms' => array_merge( $p4d_sms, array( 'http_endpoint' => '' ) ) ) ) );
check( 'P4D-1: WP-CLI and code (no capability check) are not affected', true === SettingsAccess::check( $p4d_moved, false ) );
$p4d_doc = SettingsManager::export();
$p4d_doc['settings']['sms'] = $p4d_moved['sms'];
$p4d_preview = SettingsManager::preview( $p4d_doc, true );
check( 'P4D-1: the settings import skips the moved endpoint for a settings manager', is_array( $p4d_preview ) && 'admin_only' === ( $p4d_preview['skipped']['sms'] ?? '' ) && ! in_array( 'sms', array_column( $p4d_preview['rows'], 'key' ), true ) );
Secrets::set( 'sms_http_secret', '' );
check( 'P4D-1: without a stored secret the endpoint is an ordinary setting of the SMS page', true === SettingsAccess::check( $p4d_moved ) );
Secrets::set( 'sms_http_secret', 'Bearer p4d-secret-value-1234567890' );
$p4d_reset();
check( 'P4D-1: administrators may move the endpoint', true === SettingsAccess::check( $p4d_moved ) );
$p4d_admin_preview = SettingsManager::preview( $p4d_doc, true );
check( 'P4D-1: administrators import the moved endpoint', is_array( $p4d_admin_preview ) && ! isset( $p4d_admin_preview['skipped']['sms'] ) && in_array( 'sms', array_column( $p4d_admin_preview['rows'], 'key' ), true ) );
Secrets::set( 'sms_http_secret', (string) $p4d_secret_before );
Settings::update( array( 'sms' => is_array( $p4d_sms_before ) ? $p4d_sms_before : array() ) );

/* ------------------------------------------------------------------ 2. Capability before nonce */

$GLOBALS['wpcap_test_nonce_checks'] = array();
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_events' );
$p4d_died = false;
try {
	PassCaptain\BuyerCancellation::handle_event();
} catch ( Wpcap_Test_Die $e ) {
	$p4d_died = true;
} catch ( Wpcap_Test_Redirect $e ) {
	$p4d_died = false;
}
check( 'P4D-2: wpcap_storno_rules stops without wpcap_manage_events before the nonce is checked', $p4d_died && ! in_array( PassCaptain\BuyerCancellation::NONCE, (array) $GLOBALS['wpcap_test_nonce_checks'], true ) );
$p4d_reset();
$p4d_src = (string) file_get_contents( WPCAP_PATH . 'src/BuyerCancellation.php' );
$p4d_handler = substr( $p4d_src, (int) strpos( $p4d_src, 'function handle_event' ), 400 );
check( 'P4D-2: handle_event() calls require_any_cap() before Forms::verify()', false !== strpos( $p4d_handler, 'require_any_cap' ) && strpos( $p4d_handler, 'require_any_cap' ) < strpos( $p4d_handler, 'Forms::verify' ) );

/* ------------------------------------------------------------------ 3. Uninstall: time-slot links */

require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';
check( 'P4D-3: MetaCleanup knows the ServiceSlots meta keys', array( ServiceSlots::ITEM_BOOKING, ServiceSlots::ITEM_SLOT ) === MetaCleanup::SERVICE_ITEM_KEYS && array( ServiceSlots::REFUND_MAP_META ) === MetaCleanup::SERVICE_ORDER_KEYS && ServiceSlots::PRODUCT_META === MetaCleanup::SERVICE_PRODUCT_KEY );
final class P4d_Product extends WC_Product { public bool $saved = false; public function get_id() { return $this->id; } public function save() { $this->saved = true; return true; } }
$p4d_slot_product = new P4d_Product( 93871 );
$p4d_slot_product->update_meta_data( ServiceSlots::PRODUCT_META, 5 );
$p4d_other_product = new P4d_Product( 93872 );
$p4d_order = new WC_Order( 93870 );
$p4d_order->update_meta_data( '_wpcap_core_order_id', 424242 );
$p4d_order->update_meta_data( ServiceSlots::REFUND_MAP_META, array( 'x' => 1 ) );
$p4d_item = new WC_Order_Item_Product( 938701, $p4d_slot_product, 1, '10.00' );
$p4d_item->update_meta_data( ServiceSlots::ITEM_BOOKING, 77 );
$p4d_item->update_meta_data( ServiceSlots::ITEM_SLOT, 88 );
$p4d_order->items[] = $p4d_item;
if ( ! function_exists( 'wc_get_products' ) ) {
	function wc_get_products( $args = array() ) {
		return array_values( array_filter( $GLOBALS['a284_products'] ?? array(), static function ( $pr ) use ( $args ) {
			foreach ( (array) ( $args['meta_query'] ?? array() ) as $c ) { if ( '' === (string) $pr->get_meta( $c['key'] ) ) { return false; } }
			return true;
		} ) );
	}
}
$p4d_orders_before = $GLOBALS['wpcap_test_orders'] ?? array();
$p4d_products_before = $GLOBALS['a284_products'] ?? null;
$GLOBALS['wpcap_test_orders'] = array( 93870 => $p4d_order );
$GLOBALS['a284_products'] = array( $p4d_slot_product, $p4d_other_product );
$p4d_done = MetaCleanup::purge( 5 );
$GLOBALS['wpcap_test_orders'] = $p4d_orders_before;
if ( null === $p4d_products_before ) { unset( $GLOBALS['a284_products'] ); } else { $GLOBALS['a284_products'] = $p4d_products_before; }
check( 'P4D-3: purge removes booking and slot of the order line and the refund map of the order', '' === (string) $p4d_item->get_meta( ServiceSlots::ITEM_BOOKING ) && '' === (string) $p4d_item->get_meta( ServiceSlots::ITEM_SLOT ) && '' === $p4d_order->get_meta( ServiceSlots::REFUND_MAP_META ) && 1 === $p4d_done['orders'] );
check( 'P4D-3: purge removes the resource link of slot products and leaves other products alone', '' === (string) $p4d_slot_product->get_meta( ServiceSlots::PRODUCT_META ) && $p4d_slot_product->saved && ! $p4d_other_product->saved && 1 === $p4d_done['products'] && $p4d_done['complete'] );
