<?php
/**
 * Packages follow-up 1 (pk1, schema 3.18.7): a ticket type may be ordered on its own and as a package component
 * (or in two packages) in one order. Each part gets an order line of its own; tickets name their line
 * (wpcap_tickets.item_id); discounts, service fees, refunds, credit notes, exchanges and reports work per
 * line. Tickets issued before 3.18.7 (item_id 0) belong to the first line of their type, as before.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Campaigns;
use PassCaptain\CapacityCounters;
use PassCaptain\Exchange\Service as Exchange;
use PassCaptain\Installer;
use PassCaptain\Invoices;
use PassCaptain\Modules\Exchange as ExchangeModule;
use PassCaptain\OrderLines;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\Packages;
use PassCaptain\ServiceFee;
use PassCaptain\Settings;
use PassCaptain\Webhooks\RefundObject;

require_once WPCAP_PATH . 'src/functions.php';

echo "PK1: packages and single tickets of the same type in one order (per-line keying)\n";
global $wpdb;
$p = $wpdb->prefix;
$pk1_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'require_terms' => 0, 'manual_instructions' => '' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;

/**
 * Saturday 25 € and Sunday 30 € (19 %), parking 10 € (7 %, add-on), package "Wochenende" 50 € = Saturday +
 * Sunday + parking, package "Samstag-Kombi" 30 € = Saturday + parking.
 */
function pk1_setup() {
	global $wpdb;
	$p = $wpdb->prefix;
	$event = ex_event( 'PK1 Festival' );
	$occ_sat = ex_occ( $event, 0, 170 );
	$occ_sun = ex_occ( $event, 0, 194 );
	$sat = ex_type( $occ_sat, 'Samstag', 2500, 0, 1900 );
	$sun = ex_type( $occ_sun, 'Sonntag', 3000, 0, 1900 );
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'tax_rate_bp' => 0, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking => 1 ) ) ) );
	$weekend = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Samstag-Kombi', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'tax_rate_bp' => 0, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $parking => 1 ) ) ) );
	return array( 'event' => $event, 'occ_sat' => $occ_sat, 'occ_sun' => $occ_sun, 'sat' => $sat, 'sun' => $sun, 'parking' => $parking, 'weekend' => $weekend, 'combi' => (int) $wpdb->insert_id );
}
/** Paid (manual) order of type => quantity; the order array or a WP_Error. */
function pk1_order( array $items, array $codes = array(), $pay = true ) {
	wpcap_test_reset_transients();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$order = Orders::create( array( 'email' => 'pk1-' . uniqid() . '@example.com', 'items' => $lines, 'idempotency_key' => 'pk1-' . wp_generate_uuid4(), 'campaign_codes' => $codes ) );
	if ( $pay && is_array( $order ) && 'paid' !== $order['payment_status'] ) { Orders::confirm_manual_payment( (int) $order['order_id'] ); }
	return $order;
}
function pk1_reason( $result ) {
	return is_wp_error( $result ) ? (string) ( $result->get_error_data()['reason'] ?? $result->get_error_code() ) : 'ok';
}
/** Ticket lines (no fee lines) of a type in item order. */
function pk1_lines( $order_id, $type_id ) {
	global $wpdb;
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d AND fee_kind='' ORDER BY item_id", (int) $order_id, (int) $type_id ) );
}
/** Tickets of a type: ticket_id => item_id. */
function pk1_tickets( $order_id, $type_id ) {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ticket_id,item_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d ORDER BY ticket_id", (int) $order_id, (int) $type_id ) ) as $t ) { $out[ (int) $t->ticket_id ] = (int) $t->item_id; }
	return $out;
}
$pk1_pkg = static fn( $line ) => (int) ( Packages::line_package( $line )['package_id'] ?? 0 );

// ---------------------------------------------------------------- Schema 3.18.7 and upgrade
check( 'PK1 schema 3.18.7: tickets name their order line (wpcap_tickets.item_id)', version_compare( Installer::DB_VERSION, '3.18.7', '>=' ) && OrderLines::tickets_ready() );
$f = pk1_setup();
$o_legacy = pk1_order( array( $f['sat'] => 1 ) );
$wpdb->query( "ALTER TABLE {$p}wpcap_tickets DROP COLUMN item_id" );
$pk1_not_ready = null === $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_tickets LIKE 'item_id'" );
$pk1_create = '';
foreach ( Installer::schema_statements() as $pk1_sql ) { if ( false !== strpos( $pk1_sql, "CREATE TABLE {$p}wpcap_tickets " ) ) { $pk1_create = $pk1_sql; } }
if ( preg_match( '/^\s*(item_id bigint\(20\) unsigned NOT NULL DEFAULT 0)/m', $pk1_create, $pk1_m ) ) { $wpdb->query( "ALTER TABLE {$p}wpcap_tickets ADD COLUMN {$pk1_m[1]} AFTER capacity_released" ); }
$pk1_legacy_ticket = is_array( $o_legacy ) ? array_key_first( pk1_tickets( (int) $o_legacy['order_id'], $f['sat'] ) ) : 0;
check( 'PK1 upgrade: the column is added by the schema statement (default 0); existing tickets keep item_id 0 and resolve to the line of their type', $pk1_not_ready && OrderLines::tickets_ready() && $pk1_legacy_ticket && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT item_id FROM {$p}wpcap_tickets WHERE ticket_id=%d", $pk1_legacy_ticket ) ) && array( $pk1_legacy_ticket => (int) pk1_lines( (int) $o_legacy['order_id'], $f['sat'] )[0]->item_id ) === OrderLines::for_tickets( (int) $o_legacy['order_id'], array( $pk1_legacy_ticket ) ) );
$pk1_legacy_refund = $pk1_legacy_ticket ? Refunds::request( (int) $o_legacy['order_id'], array( $pk1_legacy_ticket ), 'Alt', 'pk1-legacy' ) : null;
check( 'PK1 upgrade: a legacy ticket (item_id 0) refunds its line as before (25 €, line refunded_quantity 1)', is_array( $pk1_legacy_refund ) && 2500 === (int) $pk1_legacy_refund['amount_minor'] && 1 === (int) pk1_lines( (int) $o_legacy['order_id'], $f['sat'] )[0]->refunded_quantity );

// ---------------------------------------------------------------- Mixed order: two single tickets + one package
$o_a = pk1_order( array( $f['sat'] => 2, $f['weekend'] => 1 ) );
$a = is_array( $o_a ) ? (int) $o_a['order_id'] : 0;
check( 'PK1 checkout: Saturday on its own (2) and in the package (1) in one order is accepted (no package_component_conflict), 2 × 25 € + 50 €', is_array( $o_a ) && 10000 === (int) $o_a['total_minor'] && 'paid' === Orders::get( $a )->payment_status );
$a_sat = pk1_lines( $a, $f['sat'] );
$a_sun = pk1_lines( $a, $f['sun'] );
$a_park = pk1_lines( $a, $f['parking'] );
check( 'PK1 lines: Saturday has two lines – on its own (2 × 25 €, no mark) and the package component (1923, marked)', 2 === count( $a_sat ) && 0 === $pk1_pkg( $a_sat[0] ) && 2 === (int) $a_sat[0]->quantity && 5000 === (int) $a_sat[0]->line_total_minor && 2500 === (int) $a_sat[0]->unit_price_minor && $f['weekend'] === $pk1_pkg( $a_sat[1] ) && 1 === (int) $a_sat[1]->quantity && 1923 === (int) $a_sat[1]->line_total_minor );
check( 'PK1 lines: the other components as before (Sunday 2308, parking 769), VAT per line, order VAT = sum', 1 === count( $a_sun ) && 2308 === (int) $a_sun[0]->line_total_minor && 1 === count( $a_park ) && 769 === (int) $a_park[0]->line_total_minor && Orders::gross_tax( 5000, 1900 ) + Orders::gross_tax( 1923, 1900 ) + Orders::gross_tax( 2308, 1900 ) + Orders::gross_tax( 769, 700 ) === (int) Orders::get( $a )->tax_minor );
$a_sat_t = pk1_tickets( $a, $f['sat'] );
$a_sat_own = array_keys( $a_sat_t, (int) $a_sat[0]->item_id, true );
$a_sat_pkg = array_keys( $a_sat_t, (int) $a_sat[1]->item_id, true );
$a_sun_t = pk1_tickets( $a, $f['sun'] );
check( 'PK1 issuance: each ticket names its line (2 Saturday tickets on the single line, 1 on the package line, Sunday on its line)', 3 === count( $a_sat_t ) && 2 === count( $a_sat_own ) && 1 === count( $a_sat_pkg ) && array( (int) $a_sun[0]->item_id ) === array_values( $a_sun_t ) && 0 === Orders::missing_tickets( $a ) );
check( 'PK1 exchange mark: the package ticket knows its package, the single tickets do not', is_array( Exchange::package_mark( Exchange::ticket( $a_sat_pkg[0] ) ) ) && null === Exchange::package_mark( Exchange::ticket( $a_sat_own[0] ) ) );
CapacityCounters::flush_dirty();
check( 'PK1 capacity: Saturday counts 3 units (2 single + 1 package), the date 3 seats', 3 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT sold_qty FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['sat'] ) ) && 3 === PassCaptain\Admin\Queries::sold_for_occurrence( $f['occ_sat'] ) );
$a_items = wpcap_get_order_items( $a );
$a_item_pkgs = is_array( $a_items ) ? array_map( static fn( $i ) => array( $i['ticket_type_id'], $i['quantity'], $i['package_id'] ), $a_items['items'] ) : array();
check( 'PK1 wpcap_get_order_items(): one item per line with package_id (0 for the single line); ticket_count 6, admission 4', is_array( $a_items ) && in_array( array( $f['sat'], 2, 0 ), $a_item_pkgs, true ) && in_array( array( $f['sat'], 1, $f['weekend'] ), $a_item_pkgs, true ) && 6 === $a_items['ticket_count'] && 4 === $a_items['admission_ticket_count'] );
$pk1_issued = $a_sat_t;
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_tickets SET item_id=0 WHERE order_id=%d", $a ) );
$pk1_missing_legacy = Orders::missing_tickets( $a );
$pk1_legacy_map = OrderLines::for_tickets( $a, array_keys( $a_sat_t ) );
foreach ( $pk1_issued as $pk1_tid => $pk1_iid ) { $wpdb->update( "{$p}wpcap_tickets", array( 'item_id' => $pk1_iid ), array( 'ticket_id' => $pk1_tid ) ); }
$wpdb->update( "{$p}wpcap_tickets", array( 'item_id' => (int) $a_sun[0]->item_id ), array( 'ticket_id' => array_key_first( $a_sun_t ) ) );
check( 'PK1 legacy: tickets without a line count for the lines of their type (nothing missing, first line with units)', 0 === $pk1_missing_legacy && array( (int) $a_sat[0]->item_id ) === array_values( array_unique( $pk1_legacy_map ) ) );

// Refunds per line: single ticket + package ticket together, then the rest.
$pk1_inv = Invoices::issue_for_order( $a );
$pk1_inv_lines = is_array( $pk1_inv ) ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_invoice_lines WHERE invoice_id=%d ORDER BY invoice_line_id", (int) $pk1_inv['invoice_id'] ) ) : array();
check( 'PK1 invoice: one line per order line (Saturday twice), total 100 €, VAT = order VAT', 4 === count( $pk1_inv_lines ) && 10000 === array_sum( array_map( static fn( $l ) => (int) $l->total_minor, $pk1_inv_lines ) ) && (int) Orders::get( $a )->tax_minor === array_sum( array_map( static fn( $l ) => (int) $l->tax_minor, $pk1_inv_lines ) ) );
$r1 = Refunds::request( $a, array( $a_sat_own[0], $a_sat_pkg[0] ), 'Samstag', 'pk1-r1-' . $a );
check( 'PK1 refund: a single and a package Saturday ticket refund their own line shares (2500 + 1923), VAT per line', is_array( $r1 ) && 'completed' === $r1['status'] && 4423 === (int) $r1['amount_minor'] && Orders::gross_tax( 2500, 1900 ) + Orders::gross_tax( 1923, 1900 ) === (int) $r1['tax_minor'] );
$a_sat = pk1_lines( $a, $f['sat'] );
check( 'PK1 capacity release: each ticket releases its own line (refunded_quantity 1 on both Saturday lines)', 1 === (int) $a_sat[0]->refunded_quantity && 1 === (int) $a_sat[1]->refunded_quantity );
$r1_obj = is_array( $r1 ) ? RefundObject::refund( (int) $r1['refund_id'] ) : null;
$r1_lines = is_array( $r1_obj ) ? $r1_obj['lines'] : array();
usort( $r1_lines, static fn( $x, $y ) => $x['line_id'] <=> $y['line_id'] );
check( 'PK1 webhook refund object: one entry per line, the ticket type twice with its own line_id', array( array( 'line_id' => (int) $a_sat[0]->item_id, 'ticket_type_id' => $f['sat'], 'quantity' => 1 ), array( 'line_id' => (int) $a_sat[1]->item_id, 'ticket_type_id' => $f['sat'], 'quantity' => 1 ) ) === $r1_lines );
$cn1 = is_array( $r1 ) ? Invoices::credit_note_for_refund( (int) $r1['refund_id'] ) : null;
check( 'PK1 credit note: total and VAT of the refund', is_array( $cn1 ) && 4423 === (int) $cn1['total_minor'] && (int) $r1['tax_minor'] === (int) $cn1['tax_minor'] );
$r2 = Refunds::request( $a, array( $a_sat_own[1] ), 'Samstag 2', 'pk1-r2-' . $a );
check( 'PK1 refund: the second single ticket refunds the rest of its line (25 €), the package share is untouched', is_array( $r2 ) && 2500 === (int) $r2['amount_minor'] );
$r3 = Refunds::request( $a, array_keys( $a_sun_t ), 'Rest', 'pk1-r3-' . $a );
check( 'PK1 refund: the last ticket refunds the rest of the package (2308 + 769 parking); order refunded', is_array( $r3 ) && 3077 === (int) $r3['amount_minor'] && 10000 === (int) Orders::get( $a )->refunded_minor && 'refunded' === Orders::get( $a )->payment_status );
$pk1_rvat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(tax_minor) FROM {$p}wpcap_refunds WHERE order_id=%d AND status='completed'", $a ) );
$pk1_cn_sum = 0;
foreach ( array( $r2, $r3 ) as $pk1_r ) { $pk1_cn = is_array( $pk1_r ) ? Invoices::credit_note_for_refund( (int) $pk1_r['refund_id'] ) : null; $pk1_cn_sum += is_array( $pk1_cn ) ? (int) $pk1_cn['total_minor'] : 0; }
check( 'PK1 refund: refund VAT and credit notes add up to the order (VAT, 100 €)', $pk1_rvat === (int) Orders::get( $a )->tax_minor && 10000 === $pk1_cn_sum + (int) ( $cn1['total_minor'] ?? 0 ) );

// ---------------------------------------------------------------- Two packages sharing components
$o_b = pk1_order( array( $f['weekend'] => 1, $f['combi'] => 1 ) );
$b = is_array( $o_b ) ? (int) $o_b['order_id'] : 0;
$b_sat = pk1_lines( $b, $f['sat'] );
$b_park = pk1_lines( $b, $f['parking'] );
check( 'PK1 two packages: Saturday and parking in both packages get one line per package (marked with their package)', is_array( $o_b ) && 8000 === (int) $o_b['total_minor'] && 2 === count( $b_sat ) && 2 === count( $b_park ) && array( $f['weekend'], $f['combi'] ) === array( $pk1_pkg( $b_sat[0] ), $pk1_pkg( $b_sat[1] ) ) && array( $f['weekend'], $f['combi'] ) === array( $pk1_pkg( $b_park[0] ), $pk1_pkg( $b_park[1] ) ) );
check( 'PK1 two packages: each package split by its own list prices (50 € = 1923/2308/769, 30 € = 2143/857)', 1923 === (int) $b_sat[0]->line_total_minor && 769 === (int) $b_park[0]->line_total_minor && 2143 === (int) $b_sat[1]->line_total_minor && 857 === (int) $b_park[1]->line_total_minor && 2 === count( pk1_tickets( $b, $f['sat'] ) ) );
$b_t = pk1_tickets( $b, $f['sat'] );
$b_rc = Refunds::request( $b, array_keys( $b_t, (int) $b_sat[1]->item_id, true ), 'Kombi', 'pk1-rb-' . $b );
// Add-on shares (parking) stay with the order until its last ticket (whole-package refunds: packages follow-up 2).
check( 'PK1 two packages: the Saturday ticket of "Samstag-Kombi" refunds the share of its own line (2143), not the other package\'s', is_array( $b_rc ) && 2143 === (int) $b_rc['amount_minor'] && Orders::gross_tax( 2143, 1900 ) === (int) $b_rc['tax_minor'] );
check( 'PK1 Woo attendees: a component on its own and in a package adds up (Saturday 2 + 1, Sunday 1, parking/package left out)', array( $f['sat'] => 3, $f['sun'] => 1 ) === Packages::attendee_quantities( array( $f['sat'] => 2, $f['weekend'] => 1 ) ) && array( $f['sat'] => 2, $f['sun'] => 1 ) === Packages::attendee_quantities( array( $f['weekend'] => 1, $f['combi'] => 1 ) ) );

// ---------------------------------------------------------------- Limits
$wpdb->update( "{$p}wpcap_ticket_types", array( 'max_per_order' => 2 ), array( 'ticket_type_id' => $f['sat'] ) );
check( 'PK1 max_per_order: counts the units bought on their own (2 + package within a limit of 2)', is_array( pk1_order( array( $f['sat'] => 2, $f['weekend'] => 1 ), array(), false ) ) && 'quantity_limit' === pk1_reason( pk1_order( array( $f['sat'] => 3, $f['weekend'] => 1 ), array(), false ) ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'max_per_order' => 10 ), array( 'ticket_type_id' => $f['sat'] ) );
foreach ( (array) $wpdb->get_col( "SELECT order_id FROM {$p}wpcap_orders WHERE payment_status='pending'" ) as $pk1_pending ) { Orders::cancel_order( (int) $pk1_pending, 'test' ); }

// ---------------------------------------------------------------- Discount per line
$pk1_code = 'PK1' . strtoupper( substr( uniqid(), -6 ) );
Campaigns::create( array( 'code' => $pk1_code, 'currency' => 'EUR', 'kind' => 'percent', 'value' => 1000 ) );
$o_c = pk1_order( array( $f['sat'] => 1, $f['weekend'] => 1 ), array( $pk1_code ) );
$c = is_array( $o_c ) ? (int) $o_c['order_id'] : 0;
$c_order = Orders::get( $c );
$c_items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_order_items WHERE order_id=%d ORDER BY item_id", $c ) );
$c_split = (array) Orders::snapshot_line_discounts( $c_order );
$c_sat = pk1_lines( $c, $f['sat'] );
$c_tax_ok = true;
foreach ( $c_items as $pk1_i ) { if ( (int) $pk1_i->tax_minor !== Orders::gross_tax( (int) $pk1_i->line_total_minor - (int) $pk1_i->discount_minor, (int) $pk1_i->tax_rate_bp ) ) { $c_tax_ok = false; } }
check( 'PK1 discount: 10 % of 75 € spread per line; the snapshot keeps the per-type sum (Saturday = both lines)', is_array( $o_c ) && 750 === (int) $c_order->discount_minor && 750 === array_sum( array_map( static fn( $i ) => (int) $i->discount_minor, $c_items ) ) && 2 === count( $c_sat ) && (int) $c_sat[0]->discount_minor > 0 && (int) $c_sat[1]->discount_minor > 0 && (int) ( $c_split[ $f['sat'] ] ?? -1 ) === (int) $c_sat[0]->discount_minor + (int) $c_sat[1]->discount_minor );
check( 'PK1 discount: VAT of each line on its discounted amount; order VAT = sum', $c_tax_ok && (int) $c_order->tax_minor === array_sum( array_map( static fn( $i ) => (int) $i->tax_minor, $c_items ) ) );
check( 'PK1 split_per_type(): the stored per-type sums give each line its own discount back', array( 0 => (int) $c_sat[0]->discount_minor, 1 => (int) $c_sat[1]->discount_minor ) === OrderLines::split_per_type( $c_sat, array( $f['sat'] => (int) $c_split[ $f['sat'] ] ) ) );
$c_inv = Invoices::issue_for_order( $c );
$c_il = is_array( $c_inv ) ? $wpdb->get_row( $wpdb->prepare( "SELECT SUM(total_minor) AS total, SUM(tax_minor) AS tax, SUM(discount_minor) AS disc FROM {$p}wpcap_invoice_lines WHERE invoice_id=%d", (int) $c_inv['invoice_id'] ) ) : null;
check( 'PK1 discount invoice: lines add up to total, VAT and discount of the order', $c_il && (int) $c_il->total === (int) $c_order->total_minor && (int) $c_il->tax === (int) $c_order->tax_minor && (int) $c_il->disc === 750 );
$c_own = array_keys( pk1_tickets( $c, $f['sat'] ), (int) $c_sat[0]->item_id, true );
$c_r = Refunds::request( $c, $c_own, 'Einzel', 'pk1-rc-' . $c );
check( 'PK1 discount refund: the single Saturday ticket refunds its discounted line (2500 − its discount), VAT on that', is_array( $c_r ) && 2500 - (int) $c_sat[0]->discount_minor === (int) $c_r['amount_minor'] && (int) $c_sat[0]->tax_minor === (int) $c_r['tax_minor'] );
$c_rest = Refunds::request( $c, array(), 'Rest', 'pk1-rc2-' . $c );
check( 'PK1 discount refund: the rest refunds the discounted package; total = paid amount, VAT = order VAT', is_array( $c_rest ) && (int) $c_order->total_minor === (int) $c_r['amount_minor'] + (int) $c_rest['amount_minor'] && (int) $c_order->tax_minor === (int) $c_r['tax_minor'] + (int) $c_rest['tax_minor'] );

// ---------------------------------------------------------------- Service fee per ticket line
Settings::update( array( 'service_fee_ticket_minor' => 150, 'service_fee_refund' => 'refund' ) );
$o_d = pk1_order( array( $f['sat'] => 1, $f['weekend'] => 1 ) );
Settings::update( array( 'service_fee_ticket_minor' => 0 ) );
$d = is_array( $o_d ) ? (int) $o_d['order_id'] : 0;
$d_lines = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_order_items WHERE order_id=%d ORDER BY item_id", $d ) );
$d_parent_ids = array();
foreach ( $d_lines as $pk1_l ) {
	if ( ! ServiceFee::is_fee_line( $pk1_l ) ) { continue; }
	$pk1_snap = json_decode( (string) $pk1_l->line_snapshot, true );
	$d_parent_ids[] = (int) ( $pk1_snap['fee_parent'] ?? 0 );
}
$d_sat = pk1_lines( $d, $f['sat'] );
$d_sun = pk1_lines( $d, $f['sun'] );
$d_expected = array( (int) $d_sat[0]->item_id, (int) $d_sat[1]->item_id, (int) $d_sun[0]->item_id );
sort( $d_parent_ids );
sort( $d_expected );
check( 'PK1 service fee: one fee line per ticket line (2 × Saturday, Sunday), each names its ticket line (fee_parent)', is_array( $o_d ) && 450 === (int) $o_d['service_fee_minor'] && 7950 === (int) $o_d['total_minor'] && $d_expected === $d_parent_ids );
$d_keyed = array();
foreach ( $d_lines as $pk1_l ) { $d_keyed[ (int) $pk1_l->item_id ] = $pk1_l; }
$d_map = OrderLines::fee_parents( $d_keyed );
check( 'PK1 fee_parents(): maps each fee line to its parent from the snapshot', 3 === count( $d_map ) && $d_expected === ( static function ( $m ) { $v = array_values( $m ); sort( $v ); return $v; } )( $d_map ) );
$d_pkg_t = array_keys( pk1_tickets( $d, $f['sat'] ), (int) $d_sat[1]->item_id, true );
$d_r = Refunds::request( $d, $d_pkg_t, 'Paket-Samstag', 'pk1-rd-' . $d );
check( 'PK1 service fee refund: the package Saturday ticket refunds its share plus the fee of its own line (1923 + 150)', is_array( $d_r ) && 2073 === (int) $d_r['amount_minor'] );
Settings::update( array( 'service_fee_refund' => $pk1_saved['service_fee_refund'] ?? 'retain' ) );

// ---------------------------------------------------------------- Exchange into a type the order has in a package
ExchangeModule::register();
ex_policy( array() );
$o_e = pk1_order( array( $f['sat'] => 1, $f['weekend'] => 1 ) );
$e = is_array( $o_e ) ? (int) $o_e['order_id'] : 0;
$e_sat = pk1_lines( $e, $f['sat'] );
$e_own = array_keys( pk1_tickets( $e, $f['sat'] ), (int) $e_sat[0]->item_id, true );
$x = Exchange::request( $e_own[0], $f['sun'], array( 'channel' => 'admin', 'waive' => true ) );
$e_sun = pk1_lines( $e, $f['sun'] );
$x_new = is_array( $x ) ? (int) $x['new_ticket_id'] : 0;
check( 'PK1 exchange: a single ticket into Sunday (in the package of this order) gets a new line without package mark; the package line stays', is_array( $x ) && 'completed' === $x['status'] && 2 === count( $e_sun ) && $f['weekend'] === $pk1_pkg( $e_sun[0] ) && 1 === (int) $e_sun[0]->quantity && 0 === $pk1_pkg( $e_sun[1] ) && 1 === (int) $e_sun[1]->quantity && (int) $e_sun[1]->item_id === (int) ex_ticket( $x_new )->item_id && null === Exchange::package_mark( Exchange::ticket( $x_new ) ) );
$e_sun_pkg = array_keys( pk1_tickets( $e, $f['sun'] ), (int) $e_sun[0]->item_id, true );
check( 'PK1 exchange: the package Sunday ticket still refunds from its package line', 1 === count( $e_sun_pkg ) && 2308 === (int) ( Refunds::preview( $e, $e_sun_pkg )['amount_minor'] ?? 0 ) );

// ---------------------------------------------------------------- Report
$f2 = pk1_setup();
pk1_order( array( $f2['sat'] => 2, $f2['weekend'] => 1 ) );
pk1_order( array( $f2['weekend'] => 1, $f2['combi'] => 1 ) );
$pk1_report = PassCaptain\Reports\Data::build( array( 'from' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), 'to' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'event_id' => $f2['event'] ), null );
check( 'PK1 report: 3 packages, 7 tickets (2 single + 5 in packages), 3 add-ons, gross 180 €; reconciles', 3 === (int) $pk1_report['total']['packages'] && 7 === (int) $pk1_report['total']['tickets'] && 3 === (int) $pk1_report['total']['addons'] && 18000 === (int) $pk1_report['total']['gross'] && array() === PassCaptain\Reports\Data::reconcile( $pk1_report ) );
check( 'PK1 counters: no drift between maintained counters and source sums', array() === CapacityCounters::drift( array( $f['occ_sat'], $f['occ_sun'], $f2['occ_sat'], $f2['occ_sun'] ) ) );

Settings::update( $pk1_saved );
