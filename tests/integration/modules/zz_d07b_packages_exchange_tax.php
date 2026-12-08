<?php
/**
 * Owner decisions of 07.12.2026 on packages (d07b):
 * - follow-up 5: a ticket of a package is exchanged only within its own ticket type (same name and list price,
 *   another date); the package reference moves to the new order line; other exchanges are refused
 *   (wpcap_exchange_package), and a unit never merges into a line of another package or a single line
 *   (since pk1/schema 3.18.7 it gets a line of its own; before: reason package_line_conflict);
 * - follow-up 6 (interim, tax review pending): a WooCommerce package product is taxed by its components – the
 *   line amount is split by the components' single prices and each share carries the component's rate
 *   (Integrations\WooCommerce\PackageTax); the core split stays exact and deterministic;
 * - contract: admission_ticket_count next to ticket_count (wpcap_get_order_items(), wpcap_create_order()).
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Exchange\Service as Exchange;
use PassCaptain\Integrations\WooCommerce\CartPricing;
use PassCaptain\Integrations\WooCommerce\PackageTax;
use PassCaptain\Modules\Exchange as ExchangeModule;
use PassCaptain\Orders;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;

require_once WPCAP_PATH . 'src/functions.php';
require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';

echo "D07b: package tickets in exchanges, WooCommerce tax of package products, admission_ticket_count\n";
global $wpdb;
$p = $wpdb->prefix;
$d7_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'require_terms' => 0, 'manual_instructions' => '' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
ExchangeModule::register();
ex_policy( array() );

/**
 * Event with three dates: "Tagesticket" 25 € (19 %) on A, B and C (C: 30 €), "VIP" 40 € (19 %) on B, "Standard"
 * 25 € (19 %) on B, parking 10 € (7 %, add-on) on A, package "Kombi" 30 € on A = Tagesticket A + parking.
 */
function d7_setup( $price_minor = 3000 ) {
	global $wpdb;
	$p = $wpdb->prefix;
	$event = ex_event( 'Kombi-Festival' );
	$occ_a = ex_occ( $event, 0, 170 );
	$occ_b = ex_occ( $event, 0, 194 );
	$occ_c = ex_occ( $event, 0, 218 );
	$day_a = ex_type( $occ_a, 'Tagesticket', 2500, 0, 1900 );
	$day_b = ex_type( $occ_b, 'Tagesticket', 2500, 0, 1900 );
	$day_c = ex_type( $occ_c, 'tagesticket ', 3000, 0, 1900 );
	$vip_b = ex_type( $occ_b, 'VIP', 4000, 0, 1900 );
	$std_b = ex_type( $occ_b, 'Standard', 2500, 0, 1900 );
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_a, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_a, 'name' => 'Kombi', 'price_minor' => $price_minor, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'tax_rate_bp' => 1900, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $day_a => 1, $parking => 1 ) ) ) );
	return array( 'event' => $event, 'day_a' => $day_a, 'day_b' => $day_b, 'day_c' => $day_c, 'vip_b' => $vip_b, 'std_b' => $std_b, 'parking' => $parking, 'package' => (int) $wpdb->insert_id );
}
/** Paid order of the given lines (type => quantity); returns the order id. */
function d7_buy( array $items ) {
	wpcap_test_reset_transients();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$r = Orders::create( array( 'email' => 'd7-' . uniqid() . '@example.com', 'items' => $lines, 'idempotency_key' => 'd7-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $r ) ) { echo '  d7_buy: ' . $r->get_error_code() . "\n"; return 0; }
	if ( 'paid' !== $r['payment_status'] ) { Orders::confirm_external_payment( $r['order_id'], 'test' ); }
	return (int) $r['order_id'];
}
function d7_ticket( $order_id, $type_id, $status = 'valid' ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d AND status=%s ORDER BY ticket_id LIMIT 1", (int) $order_id, (int) $type_id, $status ) );
}
function d7_line( $order_id, $type_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d ORDER BY item_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
$d7_reason = static fn( $r ) => is_wp_error( $r ) ? (string) ( $r->get_error_data()['reason'] ?? $r->get_error_code() ) : 'ok';

// ---------------------------------------------------------------- Follow-up 5: exchange of package tickets
$f = d7_setup();
$o1 = d7_buy( array( $f['package'] => 1 ) );
$t1 = d7_ticket( $o1, $f['day_a'] );
$mark = Exchange::package_mark( Exchange::ticket( $t1 ) );
check( 'd07b exchange: the ticket of a package component knows its package (mark of the order line)', $t1 && is_array( $mark ) && $f['package'] === (int) $mark['package_id'] && 'Kombi' === $mark['name'] );
$x_vip = Exchange::request( $t1, $f['vip_b'], array( 'channel' => 'admin' ) );
check( 'd07b exchange: a package ticket into another ticket type is refused (wpcap_exchange_package, 400), the ticket stays valid', is_wp_error( $x_vip ) && 'wpcap_exchange_package' === $x_vip->get_error_code() && 400 === (int) ( $x_vip->get_error_data()['status'] ?? 0 ) && 'valid' === ex_ticket( $t1 )->status );
$x_price = Exchange::quote( $t1, $f['day_c'] );
check( 'd07b exchange: the same name with another list price is another ticket type (refused)', is_wp_error( $x_price ) && 'wpcap_exchange_package' === $x_price->get_error_code() );
$x_addon = Exchange::quote( $t1, $f['parking'] );
check( 'd07b exchange: never into an add-on product or the package itself', is_wp_error( $x_addon ) && is_wp_error( Exchange::quote( $t1, $f['package'] ) ) );
$opts = Exchange::options( $t1 );
check( 'd07b exchange: the options of a package ticket list only its own ticket type on other dates', array( $f['day_b'] ) === array_map( static fn( $o ) => (int) $o['ticket_type_id'], $opts ) && 0 === (int) $opts[0]['difference_minor'] );
$share = (int) d7_line( $o1, $f['day_a'] )->line_total_minor;
$quote = Exchange::quote( $t1, $f['day_b'] );
check( 'd07b exchange: the quote keeps the package share as price (no difference, nothing due)', ! is_wp_error( $quote ) && $share === (int) $quote['old_value_minor'] && $share === (int) $quote['new_price_minor'] && 0 === (int) $quote['due_minor'] && 0 === (int) $quote['refund_minor'] && $share > 0 && $share < 2500 );
$x1 = Exchange::request( $t1, $f['day_b'], array( 'channel' => 'admin' ) );
$t1_new = is_array( $x1 ) ? (int) $x1['new_ticket_id'] : 0;
$new_line = d7_line( $o1, $f['day_b'] );
$new_mark = $new_line ? Packages::line_package( $new_line ) : null;
check( 'd07b exchange: into the same ticket type on another date it completes; the new ticket is valid in the same order', is_array( $x1 ) && 'completed' === $x1['status'] && $t1_new && 'valid' === ex_ticket( $t1_new )->status && $o1 === (int) ex_ticket( $t1_new )->order_id && 'revoked' === ex_ticket( $t1 )->status );
check( 'd07b exchange: the package reference moves to the new order line (same package, name and units per package)', is_array( $new_mark ) && $mark === $new_mark && $share === (int) $new_line->line_total_minor );
check( 'd07b exchange: the new ticket counts as package ticket (further exchanges follow the rule)', is_array( Exchange::package_mark( Exchange::ticket( $t1_new ) ) ) && is_wp_error( Exchange::quote( $t1_new, $f['vip_b'] ) ) );
$x1_back = Exchange::request( $t1_new, $f['day_a'], array( 'channel' => 'admin' ) );
check( 'd07b exchange: back to the first date merges into the old line of the same package', is_array( $x1_back ) && 'completed' === $x1_back['status'] && 1 === (int) d7_line( $o1, $f['day_a'] )->quantity && is_array( Packages::line_package( d7_line( $o1, $f['day_a'] ) ) ) );

// A package unit never merges into a line sold on its own, a single ticket never into a package line. Since
// packages follow-up 1 (pk1, schema 3.18.7) the unit gets a line of its own instead of 409 package_line_conflict.
$o2 = d7_buy( array( $f['package'] => 1, $f['day_b'] => 1, $f['std_b'] => 2 ) );
$t2_pkg = d7_ticket( $o2, $f['day_a'] );
$x2 = Exchange::request( $t2_pkg, $f['day_b'], array( 'channel' => 'admin' ) );
$d7_lines = static fn( $order_id, $type_id ) => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d AND fee_kind='' ORDER BY item_id", (int) $order_id, (int) $type_id ) );
$x2_lines = $d7_lines( $o2, $f['day_b'] );
$x2_new = is_array( $x2 ) ? (int) $x2['new_ticket_id'] : 0;
check( 'd07b exchange (pk1): a package ticket into a type the order also has on its own gets a line of its own with the package mark (no package_line_conflict)', is_array( $x2 ) && 'completed' === $x2['status'] && 2 === count( $x2_lines ) && null === Packages::line_package( $x2_lines[0] ) && 1 === (int) $x2_lines[0]->quantity && $f['package'] === (int) ( Packages::line_package( $x2_lines[1] )['package_id'] ?? 0 ) && 1 === (int) $x2_lines[1]->quantity && (int) $x2_lines[1]->item_id === (int) $wpdb->get_var( $wpdb->prepare( "SELECT item_id FROM {$p}wpcap_tickets WHERE ticket_id=%d", $x2_new ) ) && is_array( Exchange::package_mark( Exchange::ticket( $x2_new ) ) ) );
$t2_std = d7_ticket( $o2, $f['std_b'] );
$x3 = Exchange::quote( $t2_std, $f['day_a'] );
check( 'd07b exchange (pk1): a single ticket into the type of a package line of the same order is possible (would get a line of its own)', ! is_wp_error( $x3 ) && null === Exchange::package_mark( Exchange::ticket( $t2_std ) ) );
$x4 = Exchange::quote( $t2_std, $f['vip_b'] );
check( 'd07b exchange: tickets sold on their own keep the usual rules (into another type with a difference)', ! is_wp_error( $x4 ) && 1500 === (int) $x4['difference_minor'] );
$x4_line = Exchange::request( d7_ticket( $o2, $f['day_b'] ), $f['vip_b'], array( 'channel' => 'admin', 'waive' => true ) );
check( 'd07b exchange: a single ticket exchanged into a type without a line of this order keeps no package mark', is_array( $x4_line ) && null === Packages::line_package( d7_line( $o2, $f['vip_b'] ) ) );

// Fee: an exchange fee is paid with a supplement; the paid exchange still carries the package reference.
ex_policy( array( 'fee_minor' => 200 ) );
$o5 = d7_buy( array( $f['package'] => 1 ) );
$t5 = d7_ticket( $o5, $f['day_a'] );
$x5 = Exchange::request( $t5, $f['day_b'], array( 'channel' => 'admin', 'provider' => 'manual' ) );
$x5_done = ! is_wp_error( $x5 ) && ! empty( $x5['supplementary_order_id'] ) ? ( Orders::confirm_external_payment( (int) $x5['supplementary_order_id'], 'test' ) ? Exchange::get( (int) $x5['exchange_id'] ) : null ) : null;
check( 'd07b exchange: with a fee only the fee is due (no price difference); after payment the new line carries the package', ! is_wp_error( $x5 ) && 200 === (int) ( $x5['due_minor'] ?? 0 ) && 0 === (int) ( $x5['difference_minor'] ?? -1 ) && is_array( $x5_done ) && 'completed' === $x5_done['status'] && is_array( Packages::line_package( d7_line( $o5, $f['day_b'] ) ) ) );
ex_policy( array() );

// ---------------------------------------------------------------- Follow-up 6: tax split of package products
$rate = static fn( $r ) => array( 'rate' => $r, 'label' => 'USt', 'shipping' => 'no', 'compound' => 'no' );
$blend = PackageTax::blend( array( array( 'weight' => 2500, 'rates' => array( 1 => $rate( 19 ) ) ), array( 'weight' => 1000, 'rates' => array( 2 => $rate( 7 ) ) ) ) );
$sum = is_array( $blend ) ? array_sum( array_column( $blend, 'rate' ) ) : 0;
// WooCommerce's inclusive formula per regular rate: price × r / (100 + Σr); exclusive: net × r / 100.
$incl = static fn( $price, $r ) => $price * $r / ( 100 + $sum );
check( 'd07b tax: blended rates give each rate exactly the tax of its share (incl. tax: 2500 × 19/119, 1000 × 7/107)', is_array( $blend ) && abs( $incl( 3500, $blend[1]['rate'] ) - 2500 * 19 / 119 ) < 1e-9 && abs( $incl( 3500, $blend[2]['rate'] ) - 1000 * 7 / 107 ) < 1e-9 && 'USt' === $blend[1]['label'] );
$net = 2500 / 1.19 + 1000 / 1.07;
check( 'd07b tax: the same rates give the shares\' tax on the net amount (prices excl. tax)', is_array( $blend ) && abs( $net * $blend[1]['rate'] / 100 - 2500 * 19 / 119 ) < 1e-9 && abs( $net * $blend[2]['rate'] / 100 - 1000 * 7 / 107 ) < 1e-9 );
check( 'd07b tax: a 0 % share carries no rate but counts in the split; equal rates add up; compound rates or no weight give null', abs( array_sum( array_column( (array) PackageTax::blend( array( array( 'weight' => 1000, 'rates' => array( 1 => $rate( 19 ) ) ), array( 'weight' => 1000, 'rates' => array() ) ) ), 'rate' ) ) - 19 * ( 1000 / 1.19 ) / ( 1000 / 1.19 + 1000 ) ) < 1e-9 && abs( PackageTax::blend( array( array( 'weight' => 1, 'rates' => array( 1 => $rate( 19 ) ) ), array( 'weight' => 3, 'rates' => array( 1 => $rate( 19 ) ) ) ) )[1]['rate'] - 19 ) < 1e-9 && null === PackageTax::blend( array( array( 'weight' => 1, 'rates' => array( 1 => array( 'rate' => 5, 'compound' => 'yes' ) ) ) ) ) && null === PackageTax::blend( array( array( 'weight' => 0, 'rates' => array() ) ) ) );
$parts = PackageTax::parts( $f['package'] );
check( 'd07b tax: the parts of a package are its components with weight = list price × units and their own rate', array( array( 'ticket_type_id' => $f['day_a'], 'weight' => 2500, 'rate_bp' => 1900 ), array( 'ticket_type_id' => $f['parking'], 'weight' => 1000, 'rate_bp' => 700 ) ) === $parts && null === PackageTax::parts( $f['day_a'] ) );
$classes = array( 'reduced-rate', '', 'zero-rate' );
$base = static fn( $class ) => array( '' => 19.0, 'reduced-rate' => 7.0, 'zero-rate' => 0.0 )[ $class ] ?? null;
$at_location = static fn( $class ) => array( '' => array( 1 => $rate( 19 ) ), 'reduced-rate' => array( 2 => $rate( 7 ) ), 'zero-rate' => array() )[ $class ] ?? array();
check( 'd07b tax: each component rate is mapped to the WooCommerce class with that base rate (rates at the customer location)', $blend == PackageTax::rates_for_type( $f['package'], $classes, $base, $at_location ) && 'reduced-rate' === PackageTax::class_for_rate( 700, $classes, $base ) && '' === PackageTax::class_for_rate( 1900, $classes, $base ) );
check( 'd07b tax: a component rate without a matching WooCommerce class leaves the line alone (null)', null === PackageTax::rates_for_type( $f['package'], array( '' ), $base, $at_location ) && null === PackageTax::rates_for_type( $f['day_a'], $classes, $base, $at_location ) );
check( 'd07b tax: the blended total rate of the package from the components\' own rates (no rate table needed)', abs( (float) PackageTax::core_percent( $f['package'] ) - $sum ) < 1e-9 && null === PackageTax::core_percent( $f['day_a'] ) );
if ( ! function_exists( 'wc_prices_include_tax' ) ) {
	function wc_prices_include_tax() { return 'yes' === get_option( 'woocommerce_prices_include_tax', 'yes' ); }
}
$cp_rate = new ReflectionMethod( CartPricing::class, 'tax_rate_percent' );
$cp_rate->setAccessible( true );
update_option( 'woocommerce_prices_include_tax', 'no' );
$cp_type = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['package'] ) );
$cp_percent = $cp_rate->invoke( null, new WC_Product( 9701 ), $cp_type );
update_option( 'woocommerce_prices_include_tax', 'yes' );
check( 'd07b tax: Pass Captain prices excl. tax convert a package price with the blended rate, not the package type\'s own 19 %', abs( $cp_percent - $sum ) < 1e-9 && $sum < 19 && $sum > 7 );
check( 'd07b tax: without WooCommerce tax rates on the cart line nothing is changed', array( 5 => 1.0 ) === PackageTax::item_totals_taxes( array( 5 => 1.0 ), (object) array( 'tax_rates' => array(), 'product' => new WC_Product( 9702 ) ) ) );

// Core checkout (no WooCommerce): the same split, exact in minor units and deterministic.
$o6 = d7_buy( array( $f['package'] => 3 ) );
$l_day = d7_line( $o6, $f['day_a'] );
$l_park = d7_line( $o6, $f['parking'] );
$l_pkg = d7_line( $o6, $f['package'] );
check( 'd07b core split: three packages of 30 € = 9000 split by list prices 2500/1000 (6429/2571), sum exact, package line 0', 9000 === (int) $l_day->line_total_minor + (int) $l_park->line_total_minor && 0 === (int) $l_pkg->line_total_minor && 6429 === (int) $l_day->line_total_minor && 2571 === (int) $l_park->line_total_minor );
check( 'd07b core split: each share carries its component\'s rate (19 % / 7 %)', 1900 === (int) $l_day->tax_rate_bp && 700 === (int) $l_park->tax_rate_bp && Orders::gross_tax( 6429, 1900 ) === (int) $l_day->tax_minor && Orders::gross_tax( 2571, 700 ) === (int) $l_park->tax_minor );
$d7_alloc = array();
for ( $i = 0; $i < 3; $i++ ) { $d7_alloc[] = Packages::allocate( 10001, array( 'a' => 3, 'b' => 1, 'c' => 2 ), array( 'a' => 2500, 'b' => 999, 'c' => 1000 ) ); }
check( 'd07b core split: deterministic (same input, same split) and exact to the minor unit', 1 === count( array_unique( array_map( 'serialize', $d7_alloc ) ) ) && 10001 === array_sum( $d7_alloc[0] ) );

// ---------------------------------------------------------------- Contract: admission_ticket_count
$items = wpcap_get_order_items( $o6 );
check( 'd07b contract: wpcap_get_order_items() keeps ticket_count (all units: 3 packages + 3 tickets + 3 parking = 9) and adds admission_ticket_count 3', is_array( $items ) && 9 === $items['ticket_count'] && 3 === $items['admission_ticket_count'] );
$items2 = wpcap_get_order_items( $o2 );
check( 'd07b contract: single tickets count as admission too (package + 3 single tickets → 4 of 6)', is_array( $items2 ) && 4 === $items2['admission_ticket_count'] && 6 === $items2['ticket_count'] );
$free = d7_setup( 0 );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_ticket_types SET price_minor=0 WHERE ticket_type_id IN (%d,%d)", $free['day_a'], $free['parking'] ) );
$created = wpcap_create_order( array( 'email' => 'd7-api@example.com', 'payment_provider' => 'free', 'items' => array( array( 'ticket_type_id' => $free['package'], 'quantity' => 2 ) ) ), array( 'idempotency_key' => 'd7-api-' . substr( md5( uniqid( '', true ) ), 0, 12 ) ) );
$fx = wpcap_contract_fixture( 'actions' );
check( 'd07b contract: wpcap_create_order() returns ticket_count 6 and admission_ticket_count 2 for two packages (ticket + parking each)', is_array( $created ) && 6 === $created['ticket_count'] && 2 === $created['admission_ticket_count'] && array() === wpcap_contract_violations( $fx['endpoints']['create_order']['response'], $created ) && 'int' === ( $fx['endpoints']['create_order']['response']['admission_ticket_count'] ?? '' ) );
$plain = make_type( 0, 10, 0 );
$items3 = wpcap_get_order_items( d7_buy( array( $plain => 2 ) ) );
check( 'd07b contract: without packages and add-ons both counts are equal', is_array( $items3 ) && 2 === $items3['ticket_count'] && 2 === $items3['admission_ticket_count'] );
$d7_docs = (string) file_get_contents( WPCAP_PATH . 'docs/EXTENSIONS.md' ) . (string) file_get_contents( WPCAP_PATH . 'docs/CONTRACTS.md' );
check( 'd07b contract: EXTENSIONS.md and CONTRACTS.md document admission_ticket_count; EXCHANGE.md the package rule', 2 <= substr_count( $d7_docs, 'admission_ticket_count' ) && false !== strpos( (string) file_get_contents( WPCAP_PATH . 'docs/EXCHANGE.md' ), 'wpcap_exchange_package' ) );

Settings::update( $d7_saved );
