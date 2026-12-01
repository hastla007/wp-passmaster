<?php
/**
 * Packages follow-up (2): refund of whole packages in one step (schema 3.18.8, Sales\PackageRefunds,
 * Refunds::request_package(), wpcap_refunds.line_units).
 *
 * One refund gives back N whole packages: their tickets, the share of their add-on components and the
 * package line; the add-on and package units leave their lines, the credit note splits by component rate.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Admin\OrdersPage;
use PassCaptain\CapacityCounters;
use PassCaptain\Installer;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\PackageRefunds;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;

echo "Packages: whole-package refunds (Paket-Erstattung in einem Schritt)\n";
global $wpdb;
$p = $wpdb->prefix;
$plr_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'auto_refund_cancelled' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();

check( 'PLR schema 3.18.8: wpcap_refunds has line_units; whole-package refunds are ready', version_compare( Installer::DB_VERSION, '3.18.8', '>=' ) && Refunds::lines_ready() && PackageRefunds::ready() );

// Upgrade: the column is added by dbDelta (from the CREATE TABLE statement); refunds stored before keep NULL.
$plr_old = Refunds::line_units( array( 'line_units' => null ) );
$wpdb->query( "ALTER TABLE {$p}wpcap_refunds DROP COLUMN line_units" );
$plr_no_col = ! PassCaptain\Log::has_column( 'wpcap_refunds', 'line_units' ) || null === $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_refunds LIKE 'line_units'" );
$plr_cols_before = Refunds::fee_columns();
$plr_create = '';
foreach ( Installer::schema_statements() as $plr_sql ) { if ( false !== strpos( $plr_sql, "CREATE TABLE {$p}wpcap_refunds " ) ) { $plr_create = $plr_sql; } }
// No dbDelta() here: the test harness stub drops and recreates the table, which empties wpcap_refunds
// and restarts its ids, so later modules' refunds collide with credit notes of earlier refund ids.
if ( null === $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_refunds LIKE 'line_units'" ) && preg_match( '/^\s*(line_units text NULL)/m', $plr_create, $plr_m ) ) { $wpdb->query( "ALTER TABLE {$p}wpcap_refunds ADD COLUMN {$plr_m[1]}" ); }
check( 'PLR upgrade: CREATE TABLE wpcap_refunds declares line_units text NULL; re-adding it after a drop works; old rows decode to no line units', $plr_no_col && 1 === preg_match( '/^\s*line_units text NULL,$/m', $plr_create ) && null !== $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_refunds LIKE 'line_units'" ) && array() === $plr_old && false !== strpos( Refunds::fee_columns(), 'line_units' ) );
$plr_legacy = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_refunds WHERE line_units IS NOT NULL" );
check( 'PLR upgrade: existing refunds keep line_units NULL (read as ticket-only refunds)', 0 === $plr_legacy );

/** Saturday 25 € / Sunday 30 € (19 %), parking 10 € add-on (7 %), package "Wochenende" 50 € (max 4). */
function plr_setup() {
	global $wpdb;
	$p = $wpdb->prefix;
	$sat = make_type( 0, 10, 2500, 0 );
	$occ_sat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sat ) );
	$event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $occ_sat ) );
	$wpdb->update( "{$p}wpcap_ticket_types", array( 'tax_rate_bp' => 1900, 'name' => 'Tagesticket Samstag' ), array( 'ticket_type_id' => $sat ) );
	$wpdb->insert( "{$p}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 8 * 86400 ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => 0, 'status' => 'scheduled' ) );
	$occ_sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sun, 'name' => 'Tagesticket Sonntag', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 1900 ) );
	$sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 10, 'max_per_order' => 10, 'status' => 'active', 'tax_rate_bp' => 700, 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 10, 'max_per_order' => 4, 'status' => 'active', 'tax_rate_bp' => 0, 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking => 1 ) ) ) );
	return array( 'sat' => $sat, 'sun' => $sun, 'parking' => $parking, 'package' => (int) $wpdb->insert_id, 'occ_sat' => $occ_sat, 'occ_sun' => $occ_sun, 'event' => $event );
}
function plr_order( $package, $qty ) {
	$GLOBALS['wpcap_test_transients'] = array();
	$order = Orders::create( array( 'email' => 'plr-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $package, 'quantity' => $qty ) ), 'idempotency_key' => 'plr-' . wp_generate_uuid4() ), array() );
	if ( is_array( $order ) && 'pending' === $order['payment_status'] ) { Orders::confirm_manual_payment( (int) $order['order_id'] ); }
	return is_array( $order ) ? (int) $order['order_id'] : 0;
}
function plr_line( $order_id, $type_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d AND fee_kind='' ORDER BY item_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
function plr_units( $type_id ) {
	global $wpdb;
	CapacityCounters::flush_dirty();
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT sold_qty+held_qty FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id=%d", (int) $type_id ) );
}
function plr_valid( $order_id ) {
	return count( array_filter( Orders::tickets_for_order( (int) $order_id ), static fn( $t ) => 'valid' === $t->status ) );
}

// Two packages in one order: 100 € = 2 × (1923 + 2308 + 769).
$f = plr_setup();
$oid = plr_order( $f['package'], 2 );
$plr_park = plr_line( $oid, $f['parking'] );
check( 'PLR setup: 2 packages = 100 €, parking line 2 units 15,38 €', $oid && 10000 === (int) Orders::get( $oid )->total_minor && 2 === (int) $plr_park->quantity && 1538 === (int) $plr_park->line_total_minor );
$plr_list = Refunds::refundable_packages( $oid );
check( 'PLR form data: the order lists the package with 2 of 2 open, one package refunds 50 €', 1 === count( $plr_list ) && $f['package'] === $plr_list[0]['package_id'] && 2 === $plr_list[0]['open'] && 2 === $plr_list[0]['quantity'] && 5000 === $plr_list[0]['amount_minor'] && 'Wochenende' === $plr_list[0]['name'] );
$plr_prev = Refunds::preview( $oid, array(), array( 'package' => array( $f['package'], 1 ) ) );
check( 'PLR preview: one package = 1 Saturday + 1 Sunday ticket and the parking share (19,23 + 23,08 + 7,69 = 50 €), line units package 1 + parking 1', is_array( $plr_prev ) && 5000 === (int) $plr_prev['amount_minor'] && 2 === count( $plr_prev['ticket_ids'] ) && array( $f['parking'] => 1, $f['package'] => 1 ) == $plr_prev['line_units'] );

$plr_released = array();
$plr_hook = static function ( $order_id, $reason, $data ) use ( &$plr_released ) { $plr_released[ (int) $data['ticket_type_id'] ] = ( $plr_released[ (int) $data['ticket_type_id'] ] ?? 0 ) + (int) $data['quantity']; };
add_action( 'wpcap_capacity_released', $plr_hook, 10, 3 );
$plr_before = array( plr_units( $f['package'] ), plr_units( $f['parking'] ), plr_units( $f['sat'] ) );
$r1 = Refunds::request_package( $oid, $f['package'], 1, 'Eine Person verhindert', 'plr-r1-' . $oid );
remove_action( 'wpcap_capacity_released', $plr_hook, 10 );
$plr_sat_line = plr_line( $oid, $f['sat'] );
$plr_sun_line = plr_line( $oid, $f['sun'] );
$plr_park = plr_line( $oid, $f['parking'] );
$plr_head = plr_line( $oid, $f['package'] );
$plr_tax_expected = ( (int) $plr_sat_line->tax_minor + (int) $plr_sun_line->tax_minor + (int) $plr_park->tax_minor ) / 2;
check( 'PLR refund one of two packages: one refund, completed, 50 € incl. the parking share, VAT of all three components', is_array( $r1 ) && 'completed' === $r1['status'] && 5000 === (int) $r1['amount_minor'] && abs( (int) $r1['tax_minor'] - $plr_tax_expected ) <= 1 );
check( 'PLR refund: 2 tickets revoked (one per day), 2 stay valid, the order stays paid with 50 € refunded', is_array( $r1 ) && 2 === count( json_decode( $r1['ticket_ids'], true ) ) && 2 === plr_valid( $oid ) && 'paid' === Orders::get( $oid )->payment_status && 5000 === (int) Orders::get( $oid )->refunded_minor );
check( 'PLR refund: line_units stored on the refund (package 1, parking 1)', is_array( $r1 ) && array( $f['parking'] => 1, $f['package'] => 1 ) == Refunds::line_units( $r1 ) );
check( 'PLR booking: parking line and package line count 1 refunded unit each (in the completing statement)', 1 === (int) $plr_park->refunded_quantity && 1 === (int) $plr_head->refunded_quantity );
check( 'PLR capacity: package, parking and Saturday counters each released one unit', array( $plr_before[0] - 1, $plr_before[1] - 1, $plr_before[2] - 1 ) === array( plr_units( $f['package'] ), plr_units( $f['parking'] ), plr_units( $f['sat'] ) ) );
check( 'PLR capacity hook: wpcap_capacity_released fired for the parking and package units too', 1 === ( $plr_released[ $f['parking'] ] ?? 0 ) && 1 === ( $plr_released[ $f['package'] ] ?? 0 ) && 1 === ( $plr_released[ $f['sat'] ] ?? 0 ) );
check( 'PLR counters: no drift after the package refund', array() === CapacityCounters::drift( array( $f['occ_sat'], $f['occ_sun'] ) ) );
$plr_rates = is_array( $r1 ) ? Invoices::credit_note_rates( $r1, (int) $r1['amount_minor'], (int) $r1['tax_minor'] ) : array();
$plr_by_rate = array();
foreach ( $plr_rates as $plr_rate ) { $plr_by_rate[ (int) $plr_rate['rate_bp'] ] = (int) $plr_rate['gross']; }
check( 'PLR credit note: split per component rate – 19 % 42,31 € (both tickets), 7 % 7,69 € (parking)', array( 700 => 769, 1900 => 4231 ) === $plr_by_rate );
$plr_audit = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='refund_requested' AND object_type='order' AND object_id=%d ORDER BY audit_id DESC LIMIT 1", $oid ) );
$plr_audit = json_decode( (string) $plr_audit, true );
check( 'PLR audit: refund_requested names the package and the number of packages', is_array( $plr_audit ) && $f['package'] === (int) ( $plr_audit['package_id'] ?? 0 ) && 1 === (int) ( $plr_audit['packages'] ?? 0 ) );

$r1b = Refunds::request_package( $oid, $f['package'], 1, 'Eine Person verhindert', 'plr-r1-' . $oid );
check( 'PLR idempotent: the same key returns the same refund (nothing refunded twice)', is_array( $r1b ) && (int) $r1b['refund_id'] === (int) $r1['refund_id'] && 5000 === (int) Orders::get( $oid )->refunded_minor );
$plr_list = Refunds::refundable_packages( $oid );
check( 'PLR form data after one refund: 1 of 2 open', 1 === count( $plr_list ) && 1 === $plr_list[0]['open'] );
$plr_too_many = Refunds::request_package( $oid, $f['package'], 2, 'Zu viel', 'plr-r2x-' . $oid );
check( 'PLR more packages than open (2 > 1) is refused with wpcap_refund_package_open (409)', is_wp_error( $plr_too_many ) && 'wpcap_refund_package_open' === $plr_too_many->get_error_code() && 409 === (int) $plr_too_many->get_error_data()['status'] && 1 === (int) $plr_too_many->get_error_data()['open'] );
$r2 = Refunds::request_package( $oid, $f['package'], 1, 'Zweite Person', 'plr-r2-' . $oid );
check( 'PLR last package: refunds the rest (50 €), order refunded, refunds add up to the order total and VAT', is_array( $r2 ) && 'completed' === $r2['status'] && 5000 === (int) $r2['amount_minor'] && 'refunded' === Orders::get( $oid )->payment_status && 10000 === (int) Orders::get( $oid )->refunded_minor && (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(tax_minor) FROM {$p}wpcap_refunds WHERE order_id=%d AND status='completed'", $oid ) ) === (int) Orders::get( $oid )->tax_minor );
check( 'PLR last package: all package and parking units refunded on their lines', 2 === (int) plr_line( $oid, $f['parking'] )->refunded_quantity && 2 === (int) plr_line( $oid, $f['package'] )->refunded_quantity && array() === Refunds::refundable_packages( $oid ) );
$plr_report = PassCaptain\Reports\Data::build( array( 'from' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), 'to' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'event_id' => $f['event'] ), null );
check( 'PLR report: sales report reconciles after the package refunds', array() === PassCaptain\Reports\Data::reconcile( $plr_report ) );

// Pending approval binds its tickets and units: a second package refund takes the other package.
$f2 = plr_setup();
$oid2 = plr_order( $f2['package'], 2 );
$p1 = Refunds::request_package( $oid2, $f2['package'], 1, 'Wartet', 'plr-p1-' . $oid2, array( 'require_approval' => true ) );
$plr_list2 = Refunds::refundable_packages( $oid2 );
$p2 = Refunds::request_package( $oid2, $f2['package'], 1, 'Zweites', 'plr-p2-' . $oid2, array( 'require_approval' => true ) );
$p3 = Refunds::request_package( $oid2, $f2['package'], 1, 'Drittes', 'plr-p3-' . $oid2 );
check( 'PLR pending: a package refund waiting for approval binds its package (1 of 2 open left)', is_array( $p1 ) && 'pending_approval' === $p1['status'] && 1 === count( $plr_list2 ) && 1 === $plr_list2[0]['open'] );
check( 'PLR pending: the second request takes the other tickets (no overlap), a third finds no whole package', is_array( $p2 ) && ! array_intersect( json_decode( $p1['ticket_ids'], true ), json_decode( $p2['ticket_ids'], true ) ) && is_wp_error( $p3 ) && 'wpcap_refund_package_open' === $p3->get_error_code() );
// Execution re-checks the units: parking taken in the meantime → conflict, nothing paid out.
$wpdb->update( "{$p}wpcap_order_items", array( 'refunded_quantity' => 2 ), array( 'item_id' => (int) plr_line( $oid2, $f2['parking'] )->item_id ) );
$wpdb->update( "{$p}wpcap_refunds", array( 'status' => 'approved' ), array( 'refund_id' => (int) $p1['refund_id'] ) );
CapacityCounters::sync_order_now( $oid2 ); // The test took the units out of the line directly.
$plr_exec = Refunds::execute( (int) $p1['refund_id'] );
check( 'PLR execution: add-on units no longer open → refund fails with wpcap_refund_conflict, order untouched', is_wp_error( $plr_exec ) && 'wpcap_refund_conflict' === $plr_exec->get_error_code() && 0 === (int) Orders::get( $oid2 )->refunded_minor && 4 === plr_valid( $oid2 ) );

// A ticket refunded on its own: the package is no longer whole.
$f3 = plr_setup();
$oid3 = plr_order( $f3['package'], 1 );
$plr_sat_ticket = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d", $oid3, $f3['sat'] ) );
$plr_single = Refunds::request( $oid3, array( $plr_sat_ticket ), 'Samstag', 'plr-single-' . $oid3, array( 'line_units' => array( $f3['parking'] => 1 ) ) );
check( 'PLR ticket refund: injected line_units are ignored (ticket share only, nothing stored)', is_array( $plr_single ) && 1923 === (int) $plr_single['amount_minor'] && array() === Refunds::line_units( $plr_single ) && 0 === (int) plr_line( $oid3, $f3['parking'] )->refunded_quantity );
$plr_broken = Refunds::request_package( $oid3, $f3['package'], 1, 'Rest', 'plr-broken-' . $oid3 );
check( 'PLR a package with a ticket refunded on its own is not refundable as a whole (409, explained)', array() === Refunds::refundable_packages( $oid3 ) && is_wp_error( $plr_broken ) && 'wpcap_refund_package_open' === $plr_broken->get_error_code() && false !== strpos( $plr_broken->get_error_message(), 'einzeln' ) );
$plr_amb = Refunds::request( $oid3, array( $plr_sat_ticket ), 'X', 'plr-amb-' . $oid3, array( 'package' => array( $f3['package'], 1 ) ) );
$plr_foreign = Refunds::request_package( $oid3, $f['package'], 1, 'X', 'plr-foreign-' . $oid3 );
check( 'PLR input: package and tickets at once → wpcap_refund_ambiguous; a package of another order → wpcap_refund_package', is_wp_error( $plr_amb ) && 'wpcap_refund_ambiguous' === $plr_amb->get_error_code() && is_wp_error( $plr_foreign ) && 'wpcap_refund_package' === $plr_foreign->get_error_code() );

// Approval threshold applies like every refund (cumulative).
Settings::update( array( 'refund_approval_threshold' => 1000, 'refund_four_eyes_approvers' => 1 ) );
$f4 = plr_setup();
$oid4 = plr_order( $f4['package'], 2 );
$plr_thr = Refunds::request_package( $oid4, $f4['package'], 1, 'Schwelle', 'plr-thr-' . $oid4 );
Settings::update( array( 'refund_approval_threshold' => 0, 'refund_four_eyes_approvers' => 0 ) );
check( 'PLR approval: above the refund threshold the package refund waits for a second person (nothing booked yet)', is_array( $plr_thr ) && 'pending_approval' === $plr_thr['status'] && 0 === (int) plr_line( $oid4, $f4['parking'] )->refunded_quantity && 4 === plr_valid( $oid4 ) );

// Admin: the order page form posts refund_package / refund_package_count to the existing refund handler.
$f5 = plr_setup();
$oid5 = plr_order( $f5['package'], 3 );
ob_start();
( new ReflectionMethod( OrdersPage::class, 'render_package_refund' ) )->invoke( null, Orders::get( $oid5 ) );
$plr_form = (string) ob_get_clean();
check( 'PLR admin form: "Ganzes Paket erstatten" with the package option (3 von 3 offen, je 50,00 €), count and reason, posting to wpcap_refund_order', false !== strpos( $plr_form, 'id="wpcap-refund-package-form"' ) && false !== strpos( $plr_form, 'name="refund_package"' ) && false !== strpos( $plr_form, 'value="' . $f5['package'] . '"' ) && false !== strpos( $plr_form, '3 von 3 offen' ) && false !== strpos( $plr_form, 'name="refund_package_count"' ) && false !== strpos( $plr_form, 'wpcap_refund_order' ) );
$plr_admin_amb = OrdersPage::refund( array( 'order_id' => $oid5, 'reason' => 'Admin', 'idempotency_key' => wp_generate_uuid4(), 'refund_package' => $f5['package'], 'refund_all' => '1' ) );
$plr_admin = OrdersPage::refund( array( 'order_id' => $oid5, 'reason' => 'Admin', 'idempotency_key' => wp_generate_uuid4(), 'refund_package' => $f5['package'], 'refund_package_count' => '2' ) );
check( 'PLR admin: package plus "all tickets" is ambiguous; 2 of 3 packages refunded in one refund (100 €, 4 tickets, parking 2 units)', is_wp_error( $plr_admin_amb ) && 'wpcap_refund_ambiguous' === $plr_admin_amb->get_error_code() && is_array( $plr_admin ) && 10000 === (int) $plr_admin['refund']['amount_minor'] && 4 === count( json_decode( $plr_admin['refund']['ticket_ids'], true ) ) && 2 === (int) plr_line( $oid5, $f5['parking'] )->refunded_quantity && 2 === plr_valid( $oid5 ) );
check( 'PLR admin: the permissions map needs no new handler (same wpcap_refund_order action)', false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Admin/Menu.php' ), "'wpcap_refund_order' => array( OrdersPage::class, 'handle_refund' )" ) );

// Service fee per ticket (A425): goes back with the package's tickets when chosen; never for parking/package line.
Settings::update( array( 'service_fee_ticket_minor' => 150 ) );
$f6 = plr_setup();
$oid6 = plr_order( $f6['package'], 2 );
Settings::update( array( 'service_fee_ticket_minor' => 0 ) );
$plr_fee = Refunds::request_package( $oid6, $f6['package'], 1, 'Mit Gebühr', 'plr-fee-' . $oid6, array( 'service_fee' => 'refund' ) );
$plr_fee_kept = Refunds::request_package( $oid6, $f6['package'], 1, 'Ohne Gebühr', 'plr-fee2-' . $oid6, array( 'service_fee' => 'retain' ) );
check( 'PLR service fee: total 106 €; one package with fee refunds 53 € (2 × 1,50 € fee), the last without fee keeps 3 €', 10600 === (int) Orders::get( $oid6 )->total_minor && is_array( $plr_fee ) && 5300 === (int) $plr_fee['amount_minor'] && 300 === (int) $plr_fee['fee_minor'] && is_array( $plr_fee_kept ) && 5000 === (int) $plr_fee_kept['amount_minor'] && 300 === (int) $plr_fee_kept['fee_kept_minor'] );

Settings::update( $plr_saved );
