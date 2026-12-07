<?php
/**
 * Conversion tracking remainder (TODO "Datenschutzkonformes Conversion-Tracking"): after a hosted payment
 * (Stripe, PayPal, Mollie) the return notice carries the `purchase` data for assets/tracking.js
 * (data-wpcap-purchase) – keyed return URL only, short order number, minor units, no personal data.
 * JS side in tests/js/tracking.test.js.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Orders as TrpOrders;
use PassCaptain\Payments\ReturnNotice as TrpNotice;

global $wpdb;
$p = $wpdb->prefix;
wpcap_test_reset_transients();
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); } }
if ( ! function_exists( 'admin_url' ) ) { function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); } }

echo "Conversion tracking: purchase event data on the payment return page\n";
$trp_type = make_type( 20, 10, 2500 );
$trp = TrpOrders::create( array( 'email' => 'trp-buyer@example.com', 'name' => 'Trp Buyer', 'items' => array( array( 'ticket_type_id' => $trp_type, 'quantity' => 2 ) ), 'idempotency_key' => 'trp-' . microtime() ), array( 'skip_rate_limit' => true ) );
$trp_id = is_wp_error( $trp ) ? 0 : (int) $trp['order_id'];
$trp_order = $trp_id ? TrpOrders::get( $trp_id ) : null;
$trp_public = $trp_order ? (string) $trp_order->public_id : '';
$trp_key = TrpNotice::key( $trp_public );
$trp_ref = PassCaptain\Frontend\Format::order_reference( $trp_public );

$trp_data = TrpNotice::purchase_data( $trp_public, $trp_key );
check( 'purchase data: short order number, currency, total and the ticket line in minor units', is_array( $trp_data ) && $trp_ref === $trp_data['transaction_id'] && (string) $trp_order->currency === $trp_data['currency'] && (int) $trp_order->total_minor === $trp_data['value_minor'] && 1 === count( $trp_data['items'] ) && (string) $trp_type === $trp_data['items'][0]['item_id'] && 2500 === $trp_data['items'][0]['price_minor'] && 2 === $trp_data['items'][0]['quantity'] );
$trp_json = (string) wp_json_encode( $trp_data );
check( 'purchase data holds no personal data and not the public id', false === strpos( $trp_json, 'trp-buyer' ) && false === strpos( $trp_json, 'Trp Buyer' ) && false === strpos( $trp_json, $trp_public ) );
check( 'purchase data only with the keyed return URL', null === TrpNotice::purchase_data( $trp_public, str_repeat( '0', 32 ) ) && null === TrpNotice::purchase_data( 'abc', $trp_key ) );

$trp_html = TrpNotice::html( 'success', $trp_public, $trp_key );
check( 'success notice carries data-wpcap-purchase (escaped JSON)', false !== strpos( $trp_html, 'data-wpcap-purchase="' ) && false !== strpos( $trp_html, esc_attr( (string) wp_json_encode( $trp_data ) ) ) );
check( 'other states and a wrong key carry no purchase data', false === strpos( TrpNotice::html( 'cancel', $trp_public, $trp_key ), 'data-wpcap-purchase' ) && false === strpos( TrpNotice::html( 'pending', $trp_public, $trp_key ), 'data-wpcap-purchase' ) && false === strpos( TrpNotice::html( 'success', $trp_public, str_repeat( '0', 32 ) ), 'data-wpcap-purchase' ) );

$wpdb->update( "{$p}wpcap_orders", array( 'payment_provider' => 'woocommerce' ), array( 'order_id' => $trp_id ) );
check( 'WooCommerce orders: no purchase data (the shop tracks its own checkout)', null === TrpNotice::purchase_data( $trp_public, $trp_key ) );
$wpdb->update( "{$p}wpcap_orders", array( 'payment_provider' => 'stripe' ), array( 'order_id' => $trp_id ) );
TrpOrders::cancel_order( $trp_id, 'trp_cleanup' );
check( 'cancelled order: no purchase data', null === TrpNotice::purchase_data( $trp_public, $trp_key ) && false === strpos( TrpNotice::html( 'success', $trp_public, $trp_key ), 'data-wpcap-purchase' ) );

// A package is one item with its package price (component lines left out), as in the checkout form.
$trp_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $trp_type ) );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $trp_occ, 'name' => 'Trp Tag', 'price_minor' => 2000, 'currency' => 'EUR', 'capacity' => 10, 'max_per_order' => 4, 'tax_rate_bp' => 1900, 'status' => 'active' ) );
$trp_component = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $trp_occ, 'name' => 'Trp Kombi', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'tax_rate_bp' => 1900, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => PassCaptain\Sales\Packages::encode( array( $trp_component => 2 ) ) ) );
$trp_package = (int) $wpdb->insert_id;
$trp_pk = TrpOrders::create( array( 'email' => 'trp-pk@example.com', 'items' => array( array( 'ticket_type_id' => $trp_package, 'quantity' => 1 ) ), 'idempotency_key' => 'trp-pk-' . microtime() ), array( 'skip_rate_limit' => true ) );
$trp_pk_public = is_wp_error( $trp_pk ) ? '' : (string) TrpOrders::get( (int) $trp_pk['order_id'] )->public_id;
$trp_pk_data = TrpNotice::purchase_data( $trp_pk_public, TrpNotice::key( $trp_pk_public ) );
check( 'package order: one item with the package price, component lines left out', is_array( $trp_pk_data ) && 1 === count( $trp_pk_data['items'] ) && (string) $trp_package === $trp_pk_data['items'][0]['item_id'] && 3000 === $trp_pk_data['items'][0]['price_minor'] && 1 === $trp_pk_data['items'][0]['quantity'] && 3000 === $trp_pk_data['value_minor'] );
if ( ! is_wp_error( $trp_pk ) ) { TrpOrders::cancel_order( (int) $trp_pk['order_id'], 'trp_cleanup' ); }
