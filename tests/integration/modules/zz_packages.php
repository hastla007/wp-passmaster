<?php
/**
 * Packages / combo tickets (owner decision 30.11.2026; schema 3.18.6, Sales\Packages).
 *
 * A ticket type of kind "package" bundles ticket types and add-on products of one event (also of other
 * dates) at one package price: buying it reserves every component atomically, issues one ticket per
 * ticket component unit, allocates the price to the components by list price (VAT per component rate)
 * and keeps refunds ticket based.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Admin\EventsPage;
use PassCaptain\CapacityCounters;
use PassCaptain\Installer;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\Addons;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;

echo "Packages (Kombi-/Paket-Tickets)\n";
global $wpdb;
$p = $wpdb->prefix;
$pk_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'auto_refund_cancelled' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();

check( 'PKG schema 3.18.6: ticket types have the components column; kind "package" is known', version_compare( Installer::DB_VERSION, '3.18.6', '>=' ) && Packages::ready() && in_array( 'package', Addons::KINDS, true ) );

// Upgrade: the column is added by dbDelta; existing types keep components NULL.
$pk_t0 = make_type( 0 );
$wpdb->query( "ALTER TABLE {$p}wpcap_ticket_types DROP COLUMN components" );
$pk_create = '';
foreach ( Installer::schema_statements() as $pk_sql ) { if ( false !== strpos( $pk_sql, "CREATE TABLE {$p}wpcap_ticket_types " ) ) { $pk_create = $pk_sql; } }
if ( preg_match( '/^\s*(components text NULL)/m', $pk_create, $pk_m ) ) { $wpdb->query( "ALTER TABLE {$p}wpcap_ticket_types ADD COLUMN {$pk_m[1]}" ); }
check( 'PKG upgrade: existing ticket types have no components and stay tickets', null === $wpdb->get_var( $wpdb->prepare( "SELECT components FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $pk_t0 ) ) && 'ticket' === $wpdb->get_var( $wpdb->prepare( "SELECT kind FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $pk_t0 ) ) && Packages::ready() );

// Allocation (largest remainder, whole units first).
$pk_alloc = Packages::allocate( 5000, array( 1 => 1, 2 => 1, 3 => 1 ), array( 1 => 2500, 2 => 3000, 3 => 1000 ) );
check( 'PKG allocate: 5000 over list prices 2500/3000/1000 = 1923/2308/769 (sum exact, remainder to the largest fraction)', array( 1 => 1923, 2 => 2308, 3 => 769 ) === $pk_alloc );
$pk_alloc2 = Packages::allocate( 1001, array( 'a' => 2, 'b' => 1 ), array( 'a' => 500, 'b' => 500 ) );
check( 'PKG allocate: a line of 2 units gets an even share where possible (668 + 333 = 1001)', 1001 === array_sum( $pk_alloc2 ) && 0 === $pk_alloc2['a'] % 2 );
check( 'PKG allocate: without list prices the amount is split by units; 0 stays 0', array( 'x' => 500, 'y' => 500 ) === Packages::allocate( 1000, array( 'x' => 1, 'y' => 1 ), array( 'x' => 0, 'y' => 0 ) ) && array( 'x' => 0 ) === Packages::allocate( 0, array( 'x' => 1 ), array( 'x' => 100 ) ) );

/**
 * Festival: Saturday (occurrence capacity $sat_seats) and Sunday; day tickets 25 € / 30 € at 19 %, parking on
 * Saturday 10 € at 7 % (add-on, capacity $parking); package "Wochenende" 50 € on Saturday = both day tickets + parking.
 */
function pk_setup( $parking = 0, $sat_seats = 0, $sun_capacity = 0 ) {
	global $wpdb;
	$p = $wpdb->prefix;
	$sat = make_type( 0, 10, 2500, $sat_seats );
	$occ_sat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sat ) );
	$event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $occ_sat ) );
	$wpdb->update( "{$p}wpcap_ticket_types", array( 'tax_rate_bp' => 1900, 'name' => 'Tagesticket Samstag' ), array( 'ticket_type_id' => $sat ) );
	$wpdb->insert( "{$p}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 8 * 86400 ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => 0, 'status' => 'scheduled' ) );
	$occ_sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sun, 'name' => 'Tagesticket Sonntag', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => $sun_capacity, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 1900 ) );
	$sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => $parking, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 700, 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking_id = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'status' => 'active', 'tax_rate_bp' => 0, 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking_id => 1 ) ) ) );
	return array( 'sat' => $sat, 'sun' => $sun, 'parking' => $parking_id, 'package' => (int) $wpdb->insert_id, 'occ_sat' => $occ_sat, 'occ_sun' => $occ_sun, 'event' => $event );
}
function pk_order( array $items, $pay = true, array $internal = array() ) {
	$GLOBALS['wpcap_test_transients'] = array();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$order = Orders::create( array( 'email' => 'pk-' . uniqid() . '@example.com', 'items' => $lines, 'idempotency_key' => 'pk-' . wp_generate_uuid4() ), $internal );
	if ( $pay && is_array( $order ) && 'pending' === $order['payment_status'] ) { Orders::confirm_manual_payment( (int) $order['order_id'] ); }
	return $order;
}
function pk_reason( $result ) {
	return is_wp_error( $result ) ? (string) ( $result->get_error_data()['reason'] ?? $result->get_error_code() ) : 'ok';
}
function pk_item( $order_id, $type_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d AND fee_kind='' ORDER BY item_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
function pk_tickets( $order_id, $type_id = 0 ) {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d" . ( $type_id ? ' AND ticket_type_id=' . (int) $type_id : '' ) . ' ORDER BY ticket_id', (int) $order_id ) ) );
}
function pk_units( $type_id ) {
	global $wpdb;
	CapacityCounters::flush_dirty();
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT sold_qty+held_qty FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id=%d", (int) $type_id ) );
}

// Admin: create/edit a package in the ticket type form.
$f = pk_setup();
$pk_new = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'Kombi Sa+So', 'currency' => 'EUR', 'price' => '45,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 10, 'kind' => 'package', 'attendee_name' => 'required', 'package_components' => array( $f['sat'] => '1', $f['sun'] => '1', $f['parking'] => '0' ) ) );
$pk_new_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE occurrence_id=%d AND name='Kombi Sa+So'", $f['occ_sat'] ) );
check( 'PKG admin: a package is saved with kind, components (0 = not included) and without attendee name', ! is_wp_error( $pk_new ) && $pk_new_row && 'package' === $pk_new_row->kind && array( $f['sat'] => 1, $f['sun'] => 1 ) === Packages::components( $pk_new_row ) && 'off' === $pk_new_row->attendee_name );
$pk_other = make_type( 0 );
$pk_bad_event = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'X', 'currency' => 'EUR', 'price' => '1,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 0, 'kind' => 'package', 'package_components' => array( $f['sat'] => 1, $pk_other => 1 ) ) );
$pk_bad_nested = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'Y', 'currency' => 'EUR', 'price' => '1,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 0, 'kind' => 'package', 'package_components' => array( $f['sat'] => 1, $f['package'] => 1 ) ) );
$pk_bad_empty = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'Z', 'currency' => 'EUR', 'price' => '1,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 0, 'kind' => 'package', 'package_components' => array( $f['sat'] => 0 ) ) );
$pk_bad_addon = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'W', 'currency' => 'EUR', 'price' => '1,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 0, 'kind' => 'package', 'package_components' => array( $f['parking'] => 2 ) ) );
$pk_bad_qty = EventsPage::save_ticket_type( array( 'occurrence_id' => $f['occ_sat'], 'name' => 'V', 'currency' => 'EUR', 'price' => '1,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 0, 'kind' => 'package', 'package_components' => array( $f['sat'] => 21 ) ) );
check( 'PKG admin: components of another event, nested packages, no component, add-ons only and quantity above 20 are refused', is_wp_error( $pk_bad_event ) && 'wpcap_package_component_type' === $pk_bad_event->get_error_code() && is_wp_error( $pk_bad_nested ) && 'wpcap_package_component_type' === $pk_bad_nested->get_error_code() && is_wp_error( $pk_bad_empty ) && 'wpcap_package_empty' === $pk_bad_empty->get_error_code() && is_wp_error( $pk_bad_addon ) && 'wpcap_package_no_ticket' === $pk_bad_addon->get_error_code() && is_wp_error( $pk_bad_qty ) && 'wpcap_package_quantity' === $pk_bad_qty->get_error_code() );
$pk_keep = EventsPage::save_ticket_type( array( 'ticket_type_id' => (int) $pk_new_row->ticket_type_id, 'name' => 'Kombi Sa+So', 'currency' => 'EUR', 'price' => '44,00', 'tax_rate' => '0', 'max_per_order' => 5, 'capacity' => 10 ) );
check( 'PKG admin: a form without kind/components keeps the stored package and its components', ! is_wp_error( $pk_keep ) && 'package' === $wpdb->get_var( $wpdb->prepare( "SELECT kind FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", (int) $pk_new_row->ticket_type_id ) ) && array( $f['sat'] => 1, $f['sun'] => 1 ) === Packages::components( $wpdb->get_row( $wpdb->prepare( "SELECT components FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", (int) $pk_new_row->ticket_type_id ) ) ) );
ob_start();
( new ReflectionMethod( EventsPage::class, 'package_components_row' ) )->invoke( null, $pk_new_row, PassCaptain\Admin\Queries::occurrence( $f['occ_sat'] ), null, '' );
$pk_form = (string) ob_get_clean();
check( 'PKG admin form: one quantity input per ticket type/add-on of the event, stored quantities preset, no package listed', false !== strpos( $pk_form, 'name="package_components[' . $f['sun'] . ']"' ) && false !== strpos( $pk_form, 'name="package_components[' . $f['parking'] . ']"' ) && false === strpos( $pk_form, 'name="package_components[' . $f['package'] . ']"' ) && 1 === preg_match( '/id="wpcap-tt-comp-' . $f['sun'] . '"[^>]*value="1"/', $pk_form ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'status' => 'paused' ), array( 'ticket_type_id' => (int) $pk_new_row->ticket_type_id ) );

// Availability: lowest over the components (parking capacity 2, Sunday 5) and the package's own limit.
$f = pk_setup( 2, 0, 5 );
Orders::flush_availability_cache();
check( 'PKG availability: min over components (parking 2, Sunday 5, Saturday unlimited) = 2', 2 === Orders::availability( $f['package'] ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'capacity' => 1 ), array( 'ticket_type_id' => $f['package'] ) );
Orders::flush_availability_cache();
check( 'PKG availability: the package\'s own capacity limits it as well (1)', 1 === Orders::availability( $f['package'] ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'capacity' => 0, 'components' => Packages::encode( array( $f['sat'] => 1, $f['sun'] => 2, $f['parking'] => 1 ) ) ), array( 'ticket_type_id' => $f['package'] ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'capacity' => 3 ), array( 'ticket_type_id' => $f['sun'] ) );
Orders::flush_availability_cache();
check( 'PKG availability: a component used twice per package counts twice (Sunday 3 / 2 = 1)', 1 === Orders::availability( $f['package'] ) );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'status' => 'paused' ), array( 'ticket_type_id' => $f['sun'] ) );
Orders::flush_availability_cache();
check( 'PKG availability: a paused component makes the package unavailable (0)', 0 === Orders::availability( $f['package'] ) );
check( 'PKG checkout: a paused component refuses the package (nothing sold)', 'ticket_type_unavailable' === pk_reason( pk_order( array( $f['package'] => 1 ), false ) ) );

// Checkout, issuance, VAT split.
$f = pk_setup( 2, 10 );
$pk_o = pk_order( array( $f['package'] => 1 ) );
$pk_oid = is_array( $pk_o ) ? (int) $pk_o['order_id'] : 0;
check( 'PKG checkout: one package costs the package price (50 €, not 65 € list)', is_array( $pk_o ) && 5000 === (int) $pk_o['total_minor'] && 'paid' === Orders::get( $pk_oid )->payment_status );
$pk_head = pk_item( $pk_oid, $f['package'] );
$pk_sat_line = pk_item( $pk_oid, $f['sat'] );
$pk_sun_line = pk_item( $pk_oid, $f['sun'] );
$pk_park_line = pk_item( $pk_oid, $f['parking'] );
check( 'PKG lines: the package line (1 × 50 €) carries no amount, the components carry 1923 / 2308 / 769', $pk_head && 1 === (int) $pk_head->quantity && 0 === (int) $pk_head->line_total_minor && 5000 === (int) $pk_head->unit_price_minor && 1923 === (int) $pk_sat_line->line_total_minor && 2308 === (int) $pk_sun_line->line_total_minor && 769 === (int) $pk_park_line->line_total_minor );
check( 'PKG lines: each component has its own VAT rate (19 %, 19 %, 7 %); the order VAT is their sum', 1900 === (int) $pk_sat_line->tax_rate_bp && 700 === (int) $pk_park_line->tax_rate_bp && Orders::gross_tax( 1923, 1900 ) + Orders::gross_tax( 2308, 1900 ) + Orders::gross_tax( 769, 700 ) === (int) Orders::get( $pk_oid )->tax_minor && 0 === (int) $pk_head->tax_minor );
$pk_mark = Packages::line_package( $pk_sun_line );
check( 'PKG lines: component lines name their package in the line snapshot', is_array( $pk_mark ) && $f['package'] === (int) $pk_mark['package_id'] && 'Wochenende' === $pk_mark['name'] && 1 === (int) $pk_mark['per_package'] && is_array( Packages::line_package( $pk_head )['components'] ?? null ) );
check( 'PKG issuance: one real ticket per ticket component (Saturday, Sunday), none for parking or the package line', array( 1, 1, 0, 0 ) === array( count( pk_tickets( $pk_oid, $f['sat'] ) ), count( pk_tickets( $pk_oid, $f['sun'] ) ), count( pk_tickets( $pk_oid, $f['parking'] ) ), count( pk_tickets( $pk_oid, $f['package'] ) ) ) && 0 === Orders::missing_tickets( $pk_oid ) );
$pk_sat_ticket = $wpdb->get_row( $wpdb->prepare( "SELECT t.*,tt.occurrence_id FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id WHERE t.ticket_id=%d", pk_tickets( $pk_oid, $f['sat'] )[0] ) );
check( 'PKG check-in: the Saturday ticket belongs to the Saturday date (scannable like a single ticket)', $pk_sat_ticket && $f['occ_sat'] === (int) $pk_sat_ticket->occurrence_id && 'valid' === $pk_sat_ticket->status );
$pk_sum = Orders::summary_lines( $pk_oid );
$pk_sum_head = array_values( array_filter( $pk_sum, static fn( $l ) => 'Wochenende (Paket)' === $l['ticket'] ) );
$pk_sum_parts = array_values( array_filter( $pk_sum, static fn( $l ) => ! empty( $l['package_part'] ) ) );
check( 'PKG summary (portal, mail): the package as one line (50 €) with three parts "im Paket"', 1 === count( $pk_sum_head ) && 5000 === $pk_sum_head[0]['gross_minor'] && 3 === count( $pk_sum_parts ) && false !== strpos( $pk_sum_parts[0]['ticket'], 'im Paket „Wochenende“' ) );
$pk_mail = PassCaptain\Mail\Blocks::order_items( $pk_sum );
check( 'PKG mail block: parts show their amount as "darin …"', false !== strpos( wp_json_encode( $pk_mail ), 'darin' ) );
$pk_inv = Invoices::issue_for_order( $pk_oid );
$pk_inv_lines = is_array( $pk_inv ) ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_invoice_lines WHERE invoice_id=%d ORDER BY invoice_line_id", (int) $pk_inv['invoice_id'] ) ) : array();
$pk_inv_rates = array();
foreach ( $pk_inv_lines as $pk_l ) { $pk_inv_rates[ (string) (float) $pk_l->tax_rate ] = ( $pk_inv_rates[ (string) (float) $pk_l->tax_rate ] ?? 0 ) + (int) $pk_l->tax_minor; }
check( 'PKG invoice: one line per component (no 0-line for the package), totals 5000, VAT per rate 19 % and 7 %', 3 === count( $pk_inv_lines ) && 5000 === array_sum( array_map( static fn( $l ) => (int) $l->total_minor, $pk_inv_lines ) ) && Orders::gross_tax( 1923, 1900 ) + Orders::gross_tax( 2308, 1900 ) === ( $pk_inv_rates['19'] ?? -1 ) && Orders::gross_tax( 769, 700 ) === ( $pk_inv_rates['7'] ?? -1 ) && false !== strpos( $pk_inv_lines[0]->description, 'im Paket „Wochenende“' ) );

// Capacity: seats of the dates are used by the ticket components only; the package line and parking use none.
CapacityCounters::flush_dirty();
check( 'PKG seats: the Saturday date counts 1 seat (the Saturday ticket), not the package line or parking', 1 === PassCaptain\Admin\Queries::sold_for_occurrence( $f['occ_sat'] ) && 1 === pk_units( $f['package'] ) && 1 === pk_units( $f['parking'] ) );
Orders::flush_availability_cache();
check( 'PKG seats: Saturday tickets left = 10 − 1', 9 === Orders::availability( $f['sat'] ) );

// Atomic: parking (capacity 2) sells out → the package is not buyable and nothing else is reserved.
check( 'PKG checkout: a second package fits (parking 2 of 2)', is_array( pk_order( array( $f['package'] => 1 ) ) ) );
$pk_before = array( pk_units( $f['sat'] ), pk_units( $f['sun'] ), pk_units( $f['package'] ) );
$pk_fail = pk_order( array( $f['package'] => 1 ), false );
check( 'PKG atomic: one component sold out (parking) → package refused with sold_out', 'sold_out' === pk_reason( $pk_fail ) );
check( 'PKG atomic: nothing of the refused package was reserved (Saturday, Sunday, package counters unchanged)', $pk_before === array( pk_units( $f['sat'] ), pk_units( $f['sun'] ), pk_units( $f['package'] ) ) );
Orders::flush_availability_cache();
check( 'PKG availability: sold-out parking → package availability 0, single tickets still on sale', 0 === Orders::availability( $f['package'] ) && 8 === Orders::availability( $f['sat'] ) );
check( 'PKG checkout: a component bought on its own and in a package in one order is refused (package_component_conflict, 409)', 'package_component_conflict' === pk_reason( $pk_conflict = pk_order( array( $f['sun'] => 1, $f['package'] => 1 ), false ) ) && 409 === (int) $pk_conflict->get_error_data()['status'] );
$pk_two = pk_setup();
check( 'PKG checkout: max_per_order of the package applies (5 > 4 refused)', 'quantity_limit' === pk_reason( pk_order( array( $pk_two['package'] => 5 ), false ) ) );
$pk_ok2 = pk_order( array( $pk_two['package'] => 2 ) );
check( 'PKG checkout: 2 packages = 2 × 50 € → lines with 2 units each, 2 tickets per day', is_array( $pk_ok2 ) && 10000 === (int) $pk_ok2['total_minor'] && 2 === (int) pk_item( (int) $pk_ok2['order_id'], $pk_two['sun'] )->quantity && 4616 === (int) pk_item( (int) $pk_ok2['order_id'], $pk_two['sun'] )->line_total_minor && 2 === count( pk_tickets( (int) $pk_ok2['order_id'], $pk_two['sat'] ) ) );
check( 'PKG addon rule: the parking component needs no single ticket (the package defines it)', is_array( $pk_ok2 ) && 2 === (int) pk_item( (int) $pk_ok2['order_id'], $pk_two['parking'] )->quantity );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'visibility' => 'hidden' ), array( 'ticket_type_id' => $pk_two['sun'] ) );
check( 'PKG visibility: a hidden component (sold only in the package) does not block the public package checkout', is_array( pk_order( array( $pk_two['package'] => 1 ) ) ) && 'ticket_type_unavailable' === pk_reason( pk_order( array( $pk_two['sun'] => 1 ), false ) ) );
$pk_drift = CapacityCounters::drift( array( $f['occ_sat'], $f['occ_sun'], $pk_two['occ_sat'], $pk_two['occ_sun'] ) );
check( 'PKG counters: no drift between maintained counters and source sums', array() === $pk_drift );

// Pending payment: holds for every line; expiry releases all of them.
$pk_pend = pk_order( array( $pk_two['package'] => 1 ), false, array( 'payment_provider' => 'manual' ) );
$pk_pend_holds = is_array( $pk_pend ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_reservations WHERE order_id=%d AND status='active'", (int) $pk_pend['order_id'] ) ) : 0;
check( 'PKG pending payment: one hold per line (package + 3 components)', is_array( $pk_pend ) && 'pending' === $pk_pend['payment_status'] && 4 === $pk_pend_holds );
if ( is_array( $pk_pend ) ) { Orders::cancel_order( (int) $pk_pend['order_id'], 'test' ); }

// Service fee: per admitting ticket unit (2 tickets per package), none for parking or the package line.
Settings::update( array( 'service_fee_ticket_minor' => 150 ) );
$pk_fee_f = pk_setup();
$pk_fee = pk_order( array( $pk_fee_f['package'] => 1 ), false );
Settings::update( array( 'service_fee_ticket_minor' => 0 ) );
check( 'PKG service fee: 2 × 1,50 € for the two tickets of the package (no fee for parking/package line)', is_array( $pk_fee ) && 3 === (int) $pk_fee['service_fee_minor'] / 100 && 5300 === (int) $pk_fee['total_minor'] );

// Refunds: a ticket refunds its component share; the last tickets refund the rest (parking included).
$pk_rt = pk_tickets( $pk_oid, $f['sat'] );
$pk_r1 = Refunds::request( $pk_oid, $pk_rt, 'Samstag verhindert', 'pk-r1-' . $pk_oid );
check( 'PKG refund per component: the Saturday ticket refunds its allocated share (19,23 €), VAT at 19 %', is_array( $pk_r1 ) && 'completed' === $pk_r1['status'] && 1923 === (int) $pk_r1['amount_minor'] && Orders::gross_tax( 1923, 1900 ) === (int) $pk_r1['tax_minor'] && 'paid' === Orders::get( $pk_oid )->payment_status );
$pk_r2 = Refunds::request( $pk_oid, pk_tickets( $pk_oid, $f['sun'] ), 'Rest', 'pk-r2-' . $pk_oid );
check( 'PKG refund: the last ticket refunds the rest of the package (2308 + 769 parking), order refunded', is_array( $pk_r2 ) && 3077 === (int) $pk_r2['amount_minor'] && 5000 === (int) Orders::get( $pk_oid )->refunded_minor && 'refunded' === Orders::get( $pk_oid )->payment_status );
$pk_rvat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(tax_minor) FROM {$p}wpcap_refunds WHERE order_id=%d AND status='completed'", $pk_oid ) );
check( 'PKG refund: refund VAT adds up to the order VAT (both rates)', $pk_rvat === (int) Orders::get( $pk_oid )->tax_minor );
$pk_full = pk_order( array( $pk_two['package'] => 1 ) );
$pk_full_r = Refunds::request( (int) $pk_full['order_id'], array(), 'Ganzes Paket', 'pk-full' );
check( 'PKG refund whole package: all tickets at once refund the package price (50 €), tickets revoked', is_array( $pk_full_r ) && 5000 === (int) $pk_full_r['amount_minor'] && 'refunded' === Orders::get( (int) $pk_full['order_id'] )->payment_status && ! array_filter( Orders::tickets_for_order( (int) $pk_full['order_id'] ), static fn( $t ) => 'valid' === $t->status ) );

check( 'PKG refund whole package (follow-up 2): a fully refunded order lists no package for "Ganzes Paket erstatten"; a paid one does', array() === Refunds::refundable_packages( (int) $pk_full['order_id'] ) && 1 === count( Refunds::refundable_packages( (int) pk_order( array( $pk_two['package'] => 1 ) )['order_id'] ) ) );

// Cancellation of one component's date: its ticket becomes refundable with the component's share.
$pk_c = pk_setup();
$pk_co = pk_order( array( $pk_c['package'] => 1 ) );
add_action( 'wpcap_occurrence_cancelled', array( PassCaptain\OccurrenceCancellation::class, 'handle' ), 10, 1 );
$pk_cancel = EventsPage::cancel_occurrence( array( 'occurrence_id' => $pk_c['occ_sun'], 'reason' => 'Unwetter', 'confirm' => '1' ) );
remove_action( 'wpcap_occurrence_cancelled', array( PassCaptain\OccurrenceCancellation::class, 'handle' ), 10 );
$pk_sun_t = pk_tickets( (int) $pk_co['order_id'], $pk_c['sun'] );
$pk_cprev = Refunds::preview( (int) $pk_co['order_id'], $pk_sun_t );
check( 'PKG cancellation: Sunday cancelled → the Sunday ticket is refundable with its share (23,08 €); Saturday stays valid', ! is_wp_error( $pk_cancel ) && is_array( $pk_cprev ) && 2308 === (int) $pk_cprev['amount_minor'] && 'valid' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}wpcap_tickets WHERE ticket_id=%d", pk_tickets( (int) $pk_co['order_id'], $pk_c['sat'] )[0] ) ) );
Orders::flush_availability_cache();
check( 'PKG cancellation: a package with a cancelled component date is no longer on sale', 0 === Orders::availability( $pk_c['package'] ) && 'occurrence_unavailable' === pk_reason( pk_order( array( $pk_c['package'] => 1 ), false ) ) );

// Report: packages counted, their tickets and add-ons counted as such with their shares.
$pk_rep_f = pk_setup();
pk_order( array( $pk_rep_f['package'] => 2 ) );
$pk_report = PassCaptain\Reports\Data::build( array( 'from' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), 'to' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'event_id' => $pk_rep_f['event'] ), null );
check( 'PKG report: 2 packages, 4 tickets, 2 add-ons, gross 100 €; reconciles', 2 === (int) $pk_report['total']['packages'] && 4 === (int) $pk_report['total']['tickets'] && 2 === (int) $pk_report['total']['addons'] && 10000 === (int) $pk_report['total']['gross'] && array() === PassCaptain\Reports\Data::reconcile( $pk_report ) );

// REST GET /events: packages with their contents (additive field "components").
$pk_rest_f = pk_setup();
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_events SET name='PKG REST Event' WHERE event_id=%d", $pk_rest_f['event'] ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences SET starts_at=%s WHERE occurrence_id=%d", gmdate( 'Y-m-d H:i:s', time() + 100 ), $pk_rest_f['occ_sat'] ) );
$pk_events = PassCaptain\Rest\Controller::events( new WP_REST_Request( 'GET', '/pass-captain/v1/events' ) );
$pk_events = $pk_events instanceof WP_REST_Response ? $pk_events->get_data() : $pk_events;
$pk_rest_pkg = null;
foreach ( (array) $pk_events as $pk_e ) { foreach ( (array) ( $pk_e['tickets'] ?? array() ) as $pk_tt ) { if ( $pk_rest_f['package'] === $pk_tt['ticket_type_id'] ) { $pk_rest_pkg = $pk_tt; } } }
check( 'PKG REST /events: the package is listed with kind "package", its price and components [{ticket_type_id, name, kind, quantity}]', is_array( $pk_rest_pkg ) && 'package' === $pk_rest_pkg['kind'] && 5000 === $pk_rest_pkg['price_minor'] && 3 === count( $pk_rest_pkg['components'] ) && array( 'ticket_type_id' => $pk_rest_f['parking'], 'name' => 'Parkplatz', 'kind' => 'addon', 'quantity' => 1 ) === $pk_rest_pkg['components'][2] );
require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
$pk_contract = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/contracts/public.json' ), true );
$pk_shape = $pk_contract['endpoints']['GET /events']['response'][0]['tickets'][0]['components'] ?? null;
check( 'PKG REST contract: "components" is part of the public contract (tests/contracts/public.json)', is_array( $pk_shape ) && array() === wpcap_contract_violations( $pk_shape, $pk_rest_pkg['components'] ?? null ) );

// Event card: own fieldset with "enthält …".
$pk_listing_rows = array( (object) array( 'event_id' => $pk_rest_f['event'], 'name' => 'PKG REST Event', 'description' => '', 'occurrence_id' => $pk_rest_f['occ_sat'], 'location' => 'Wien' ) );
$pk_listing = PassCaptain\PublicEvents::listing_data( $pk_listing_rows );
$pk_card_pkg = null;
foreach ( $pk_listing[ $pk_rest_f['occ_sat'] ] ?? array() as $pk_ct ) { if ( $pk_rest_f['package'] === (int) $pk_ct->ticket_type_id ) { $pk_card_pkg = $pk_ct; } }
check( 'PKG card data: the package carries its contents "enthält 1 × Tagesticket Samstag, 1 × Tagesticket Sonntag, 1 × Parkplatz"', $pk_card_pkg && 'enthält 1 × Tagesticket Samstag, 1 × Tagesticket Sonntag, 1 × Parkplatz' === $pk_card_pkg->package_contents && 'package' === $pk_card_pkg->kind );
$pk_tpl = (string) file_get_contents( WPCAP_PATH . 'templates/event-card.php' );
check( 'PKG card template: own fieldset .wpcap-packages, data-kind="package", contents in the description', false !== strpos( $pk_tpl, 'class="wpcap-packages"' ) && false !== strpos( $pk_tpl, "data-kind=\"package\"" ) && false !== strpos( $pk_tpl, 'package_contents' ) );
check( 'PKG card: the package is no ticket for "price from" and seats (Addons::tickets())', array() === Addons::tickets( array( (object) array( 'kind' => 'package' ) ) ) );

// Box office sale.
PassCaptain\Modules\BoxOffice::register();
$pk_pos_f = pk_setup();
PassCaptain\BoxOffice\Service::open_session( 0 );
$pk_pos = PassCaptain\BoxOffice\Service::sell( PassCaptain\BoxOffice\Page::sale_input( array( 'occurrence_id' => $pk_pos_f['occ_sat'], 'qty' => array( $pk_pos_f['package'] => 1 ), 'method' => 'invoice', 'email' => 'pk-pos@example.com', 'form_key' => 'pk-pos-' . bin2hex( random_bytes( 8 ) ) ) ) );
$pk_pos_order = is_wp_error( $pk_pos ) ? 0 : (int) $pk_pos['sale']->order_id;
$pk_receipt = $pk_pos_order ? PassCaptain\BoxOffice\Service::receipt( (int) $pk_pos['sale']->sale_id ) : null;
check( 'PKG box office: a package is sold at the box office (50 €, 2 tickets)', $pk_pos_order && 5000 === (int) Orders::get( $pk_pos_order )->total_minor && 2 === count( pk_tickets( $pk_pos_order ) ) );
check( 'PKG box office receipt: 3 component lines (no 0-line), VAT table 19 % and 7 %', is_array( $pk_receipt ) && 3 === count( $pk_receipt['items'] ) && array( 700, 1900 ) === array_keys( $pk_receipt['vat'] ) && false !== strpos( $pk_receipt['items'][0]['name'], 'im Paket' ) );
if ( is_wp_error( $pk_pos ) ) { echo '  note box office: ' . $pk_pos->get_error_code() . ' ' . $pk_pos->get_error_message() . "\n"; }

// WooCommerce: a product linked to the package sells it (price from WooCommerce, split per component).
$pk_woo_f = pk_setup();
$pk_wc = make_wc_order( 99701, $pk_woo_f['package'], 1, '48.00', '0' );
$pk_core = PassCaptain\Integrations\WooCommerce\OrderAdapter::reserve( $pk_wc );
check( 'PKG WooCommerce: a product linked to the package reserves the package and its components (48 € split)', is_int( $pk_core ) && 4800 === (int) Orders::get( $pk_core )->total_minor && 3 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_order_items WHERE order_id=%d AND line_total_minor>0", $pk_core ) ) );

Settings::update( $pk_saved );
