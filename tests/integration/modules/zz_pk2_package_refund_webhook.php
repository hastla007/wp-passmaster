<?php
/**
 * pk2 (07.12.2026):
 * - package follow-up 2: refund of whole packages in one step, including the share of the add-on components
 *   (Refunds::request()/preview() option `packages`, Sales\PackageRefunds, schema 3.18.8 wpcap_refunds.line_units):
 *   amount, VAT, idempotency, booking of the add-on/package units (refunded_quantity, capacity counters),
 *   credit note and report split per rate, approval/reject, conflicts, admin refund form;
 * - webhooks: admission_ticket_count in the order object, refund.packages and the add-on/package lines of a
 *   package refund in refund.lines; schema versions order.paid/order.cancelled/refund.reversed 1.2,
 *   order.refunded 1.3.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admin\Forms;
use PassCaptain\Admin\OrdersPage;
use PassCaptain\Installer;
use PassCaptain\Invoices;
use PassCaptain\Modules\Webhooks as WebhooksModule;
use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\Sales\PackageRefunds;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;
use PassCaptain\Webhooks\Dispatcher;
use PassCaptain\Webhooks\RefundObject;

echo "pk2: whole-package refunds with the add-on share, webhook admission_ticket_count\n";
global $wpdb;
$p = $wpdb->prefix;
$pk2_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'auto_refund_cancelled' => 0, 'refund_four_eyes_approvers' => 0 ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;

// ---------------------------------------------------------------- Schema 3.18.8
check( 'pk2 schema 3.18.8: wpcap_refunds.line_units exists, PackageRefunds::ready()', version_compare( Installer::DB_VERSION, '3.18.8', '>=' ) && null !== $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_refunds LIKE 'line_units'" ) && PackageRefunds::ready() );
$wpdb->query( "ALTER TABLE {$p}wpcap_refunds DROP COLUMN line_units" );
$pk2_create = '';
foreach ( Installer::schema_statements() as $pk2_sql ) { if ( false !== strpos( $pk2_sql, "CREATE TABLE {$p}wpcap_refunds " ) ) { $pk2_create = $pk2_sql; } }
if ( preg_match( '/^\s*(line_units text NULL)/m', $pk2_create, $pk2_m ) ) { $wpdb->query( "ALTER TABLE {$p}wpcap_refunds ADD COLUMN {$pk2_m[1]}" ); }
check( 'pk2 upgrade: dbDelta adds line_units as NULL; existing refunds keep no units (ticket refunds unchanged)', null !== $wpdb->get_row( "SHOW COLUMNS FROM {$p}wpcap_refunds LIKE 'line_units'" ) && ',r.line_units' === PackageRefunds::column() && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_refunds WHERE line_units IS NOT NULL" ) && array( 'packages' => array(), 'lines' => array() ) === PackageRefunds::decode( array( 'line_units' => null ) ) );

/**
 * Festival: Saturday 25 € and Sunday 30 € day tickets (19 %), parking on Saturday 10 € (7 %, add-on), package
 * "Wochenende" 50 € = Saturday + Sunday + parking (allocated 1923 / 2308 / 769 per package).
 */
function pk2_setup() {
	global $wpdb;
	$p = $wpdb->prefix;
	$event = ex_event( 'Wochenend-Festival' );
	$sat_occ = ex_occ( $event, 0, 170 );
	$sun_occ = ex_occ( $event, 0, 194 );
	$sat = ex_type( $sat_occ, 'Tagesticket Samstag', 2500, 0, 1900 );
	$sun = ex_type( $sun_occ, 'Tagesticket Sonntag', 3000, 0, 1900 );
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $sat_occ, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 20, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $sat_occ, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 10, 'max_per_order' => 5, 'tax_rate_bp' => 1900, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking => 1 ) ) ) );
	return array( 'sat' => $sat, 'sun' => $sun, 'parking' => $parking, 'package' => (int) $wpdb->insert_id );
}
function pk2_buy( array $items ) {
	wpcap_test_reset_transients();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$r = Orders::create( array( 'email' => 'pk2-' . uniqid() . '@example.com', 'items' => $lines, 'idempotency_key' => 'pk2-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $r ) ) { echo '  pk2_buy: ' . $r->get_error_code() . "\n"; return 0; }
	if ( 'paid' !== $r['payment_status'] ) { Orders::confirm_external_payment( $r['order_id'], 'test' ); }
	return (int) $r['order_id'];
}
function pk2_line( $order_id, $type_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d ORDER BY item_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
function pk2_open( $order_id, $type_id ) {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d AND status='valid' AND refunded=0 ORDER BY ticket_id", (int) $order_id, (int) $type_id ) ) );
}

$f = pk2_setup();
$o = pk2_buy( array( $f['package'] => 3 ) );
$order = Orders::get( $o );
check( 'pk2 setup: 3 packages = 150 €, lines Saturday 5769 / Sunday 6924 / parking 2307 (+ package line), 6 tickets', $order && 15000 === (int) $order->total_minor && 5769 === (int) pk2_line( $o, $f['sat'] )->line_total_minor && 6924 === (int) pk2_line( $o, $f['sun'] )->line_total_minor && 2307 === (int) pk2_line( $o, $f['parking'] )->line_total_minor && 3 === (int) pk2_line( $o, $f['package'] )->quantity && 3 === count( pk2_open( $o, $f['sat'] ) ) && 3 === count( pk2_open( $o, $f['sun'] ) ) );
Invoices::issue_for_order( $o );

// ---------------------------------------------------------------- Webhook order object
$pk2_obj = WebhooksModule::order_object( $o );
check( 'pk2 webhook: order object keeps ticket_count (12 units incl. package line and parking) and adds admission_ticket_count 6 (tickets only)', is_array( $pk2_obj ) && 12 === $pk2_obj[0]['ticket_count'] && 6 === $pk2_obj[0]['admission_ticket_count'] );
check( 'pk2 webhook: admission_ticket_count is added after the existing fields (additive)', array( 'object', 'id', 'status', 'payment_status', 'currency', 'total_minor', 'refunded_minor', 'payment_provider', 'ticket_count', 'order_type', 'admission_ticket_count' ) === array_keys( $pk2_obj[0] ) );
check( 'pk2 webhook: schema versions order.paid/order.cancelled/refund.reversed 1.2, order.refunded 1.3 (api_version unchanged)', '1.2' === Dispatcher::SCHEMA_VERSIONS['order.paid'] && '1.2' === Dispatcher::SCHEMA_VERSIONS['order.cancelled'] && '1.2' === Dispatcher::SCHEMA_VERSIONS['refund.reversed'] && '1.3' === Dispatcher::SCHEMA_VERSIONS['order.refunded'] && '2026-11-01' === Dispatcher::API_VERSION );
$pk2_single = pk2_buy( array( $f['sat'] => 2 ) );
$pk2_single_obj = WebhooksModule::order_object( $pk2_single );
check( 'pk2 webhook: an order of single tickets has admission_ticket_count = ticket_count', 2 === $pk2_single_obj[0]['ticket_count'] && 2 === $pk2_single_obj[0]['admission_ticket_count'] );

// ---------------------------------------------------------------- Overview and preview
$pk2_over = PackageRefunds::overview( $order );
check( 'pk2 overview: the package line lists 3 bought, 0 refunded, 3 refundable as a whole', isset( $pk2_over[ $f['package'] ] ) && 3 === $pk2_over[ $f['package'] ]['quantity'] && 0 === $pk2_over[ $f['package'] ]['refunded'] && 3 === $pk2_over[ $f['package'] ]['refundable'] && 'Wochenende' === $pk2_over[ $f['package'] ]['name'] );
$pk2_prev = Refunds::preview( $order, array(), array( 'packages' => array( $f['package'] => 1 ) ) );
$pk2_tax_exp = (int) round( (int) pk2_line( $o, $f['sat'] )->tax_minor / 3 + (int) pk2_line( $o, $f['sun'] )->tax_minor / 3 + (int) pk2_line( $o, $f['parking'] )->tax_minor / 3 );
check( 'pk2 preview: one whole package = 50 € (Saturday + Sunday + parking share), 2 tickets, VAT of both rates', is_array( $pk2_prev ) && 5000 === (int) $pk2_prev['amount_minor'] && 2 === count( $pk2_prev['ticket_ids'] ) && $pk2_tax_exp === (int) $pk2_prev['tax_minor'] && array( $f['package'] => 1 ) === $pk2_prev['packages'] );
$pk2_tickets_only = Refunds::preview( $order, $pk2_prev['ticket_ids'] );
check( 'pk2 preview: the same two tickets without the package option refund only their shares (42,31 €, as before)', is_array( $pk2_tickets_only ) && 4231 === (int) $pk2_tickets_only['amount_minor'] );
$pk2_mixed = Refunds::preview( $order, array( pk2_open( $o, $f['sat'] )[0] ), array( 'packages' => array( $f['package'] => 1 ) ) );
$pk2_zero = Refunds::preview( $order, array(), array( 'packages' => array( $f['package'] => 0 ) ) );
$pk2_unknown = Refunds::preview( $order, array(), array( 'packages' => array( $f['sat'] => 1 ) ) );
$pk2_many = Refunds::preview( $order, array(), array( 'packages' => array( $f['package'] => 4 ) ) );
check( 'pk2 validation: tickets and packages at once 400 wpcap_refund_package_mixed; 0 packages wpcap_refund_packages; a non-package 400 wpcap_refund_package_unknown; more than bought 409 wpcap_refund_package_count', is_wp_error( $pk2_mixed ) && 'wpcap_refund_package_mixed' === $pk2_mixed->get_error_code() && is_wp_error( $pk2_zero ) && 'wpcap_refund_packages' === $pk2_zero->get_error_code() && is_wp_error( $pk2_unknown ) && 'wpcap_refund_package_unknown' === $pk2_unknown->get_error_code() && 400 === (int) $pk2_unknown->get_error_data()['status'] && is_wp_error( $pk2_many ) && 'wpcap_refund_package_count' === $pk2_many->get_error_code() && 409 === (int) $pk2_many->get_error_data()['status'] );

// ---------------------------------------------------------------- Refund of one package
$pk2_sold_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT sold_qty FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['parking'] ) );
$pk2_r1 = Refunds::request( $o, array(), 'Ein Paket storniert', 'pk2-r1', array( 'packages' => array( $f['package'] => 1 ) ) );
$pk2_r1_units = is_array( $pk2_r1 ) ? PackageRefunds::decode( $pk2_r1 ) : array();
check( 'pk2 refund: one package of three completes with 50 € (tickets + parking share), order stays paid', is_array( $pk2_r1 ) && 'completed' === $pk2_r1['status'] && 5000 === (int) $pk2_r1['amount_minor'] && $pk2_tax_exp === (int) $pk2_r1['tax_minor'] && 5000 === (int) Orders::get( $o )->refunded_minor && 'paid' === Orders::get( $o )->payment_status );
check( 'pk2 refund: the refund stores its tickets (Saturday + Sunday) and the units of parking and package line', 2 === count( (array) json_decode( (string) $pk2_r1['ticket_ids'], true ) ) && array( $f['package'] => 1 ) === $pk2_r1_units['packages'] && array( $f['parking'] => 1, $f['package'] => 1 ) == array_column( $pk2_r1_units['lines'], 'quantity', 'ticket_type_id' ) && 2 === count( $pk2_r1_units['lines'] ) );
check( 'pk2 refund: refunded_quantity 1 on every line of the package (tickets, parking, package line); 2 + 2 tickets stay valid', 1 === (int) pk2_line( $o, $f['sat'] )->refunded_quantity && 1 === (int) pk2_line( $o, $f['sun'] )->refunded_quantity && 1 === (int) pk2_line( $o, $f['parking'] )->refunded_quantity && 1 === (int) pk2_line( $o, $f['package'] )->refunded_quantity && 2 === count( pk2_open( $o, $f['sat'] ) ) && 2 === count( pk2_open( $o, $f['sun'] ) ) );
if ( PassCaptain\CapacityCounters::maintained() ) {
	check( 'pk2 refund: the capacity of the add-on product is released (sold counter − 1)', $pk2_sold_before - 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT sold_qty FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $f['parking'] ) ) );
}
$pk2_r1_again = Refunds::request( $o, array(), 'Ein Paket storniert', 'pk2-r1', array( 'packages' => array( $f['package'] => 1 ) ) );
check( 'pk2 idempotent: the same key returns the same refund; nothing is refunded or booked twice', is_array( $pk2_r1_again ) && (int) $pk2_r1['refund_id'] === (int) $pk2_r1_again['refund_id'] && 5000 === (int) Orders::get( $o )->refunded_minor && 1 === (int) pk2_line( $o, $f['parking'] )->refunded_quantity );
$pk2_book_again = PackageRefunds::book( Refunds::get( (int) $pk2_r1['refund_id'] ) );
check( 'pk2 idempotent: booking the units of a booked refund again changes no line', array() === $pk2_book_again && 1 === (int) pk2_line( $o, $f['parking'] )->refunded_quantity && 1 === (int) pk2_line( $o, $f['package'] )->refunded_quantity );

// Credit note and report split: the parking share at 7 %, the tickets at 19 %.
$pk2_cn = Invoices::credit_note_for_refund( (int) $pk2_r1['refund_id'] );
$pk2_cn_lines = is_array( $pk2_cn ) ? Invoices::credit_note_lines( array( (int) $pk2_cn['credit_note_id'] ) )[ (int) $pk2_cn['credit_note_id'] ] ?? array() : array();
$pk2_by_rate = array();
foreach ( $pk2_cn_lines as $pk2_l ) { $pk2_by_rate[ (int) $pk2_l->tax_rate_bp ] = array( (int) $pk2_l->total_minor, (int) $pk2_l->tax_minor ); }
check( 'pk2 credit note: 50 € split 42,31 € at 19 % and 7,69 € (parking) at 7 %, VAT per rate of the parts', is_array( $pk2_cn ) && 5000 === (int) $pk2_cn['total_minor'] && 4231 === ( $pk2_by_rate[1900][0] ?? 0 ) && 769 === ( $pk2_by_rate[700][0] ?? 0 ) && PassCaptain\Orders::gross_tax( 769, 700 ) === ( $pk2_by_rate[700][1] ?? -1 ) && (int) $pk2_r1['tax_minor'] === array_sum( array_column( $pk2_by_rate, 1 ) ) );
$pk2_rates = Invoices::credit_note_rates( Refunds::get( (int) $pk2_r1['refund_id'] ), 5000, (int) $pk2_r1['tax_minor'] );
$pk2_rate_gross = array_column( $pk2_rates, 'gross', 'rate_bp' );
$pk2_history = Invoices::refund_history( array( $o ) );
$pk2_report_lines = PassCaptain\Reports\Data::lines_by_order( array( $o ) )[ $o ] ?? array();
$pk2_split = PassCaptain\Reports\Data::refund_split( (object) array( 'refund_id' => (int) $pk2_r1['refund_id'], 'order_id' => $o, 'amount_minor' => 5000, 'tax_minor' => (int) $pk2_r1['tax_minor'], 'ticket_ids' => $pk2_r1['ticket_ids'], 'discount_minor' => 0, 'has_voucher' => 0 ), $pk2_report_lines, $pk2_history[ $o ] ?? array() );
$pk2_split_parking = 0;
foreach ( $pk2_split as $pk2_part ) { if ( (int) $pk2_report_lines[ $pk2_part['index'] ]->ticket_type_id === $f['parking'] ) { $pk2_split_parking += $pk2_part['amount']; } }
check( 'pk2 reports: correction rates and the report split put the parking share (7,69 €) on the parking line at 7 %', 769 === ( $pk2_rate_gross[700] ?? 0 ) && 4231 === ( $pk2_rate_gross[1900] ?? 0 ) && 769 === $pk2_split_parking );

// Webhook refund object of the package refund.
$pk2_wh = RefundObject::refund( (int) $pk2_r1['refund_id'] );
$pk2_wh_lines = is_array( $pk2_wh ) ? array_column( $pk2_wh['lines'], 'quantity', 'ticket_type_id' ) : array();
check( 'pk2 webhook refund: kind tickets, packages [{package, 1}], lines name tickets, parking and package line', is_array( $pk2_wh ) && 'tickets' === $pk2_wh['kind'] && array( array( 'ticket_type_id' => $f['package'], 'quantity' => 1 ) ) === $pk2_wh['packages'] && array( $f['sat'] => 1, $f['sun'] => 1, $f['parking'] => 1, $f['package'] => 1 ) == $pk2_wh_lines && 4 === count( $pk2_wh['lines'] ) && 2 === count( $pk2_wh['ticket_ids'] ) );
$pk2_plain = Refunds::request( $pk2_single, array( pk2_open( $pk2_single, $f['sat'] )[0] ), 'Einzeln', 'pk2-plain' );
$pk2_plain_wh = is_array( $pk2_plain ) ? RefundObject::refund( (int) $pk2_plain['refund_id'] ) : null;
check( 'pk2 webhook refund: a ticket refund has packages [] and only its ticket lines', is_array( $pk2_plain_wh ) && array() === $pk2_plain_wh['packages'] && 1 === count( $pk2_plain_wh['lines'] ) && 'completed' === $pk2_plain['status'] );

// ---------------------------------------------------------------- Pending refund, reject, conflicts
$pk2_pend = Refunds::request( $o, array(), 'Paket mit Freigabe', 'pk2-pend', array( 'packages' => array( $f['package'] => 1 ), 'require_approval' => true ) );
$pk2_over2 = PackageRefunds::overview( Orders::get( $o ), (array) json_decode( (string) $pk2_pend['ticket_ids'], true ) );
check( 'pk2 approval: a package refund can wait for approval; the overview counts it as running (1 refunded, 1 pending, 1 refundable)', is_array( $pk2_pend ) && 'pending_approval' === $pk2_pend['status'] && 1 === $pk2_over2[ $f['package'] ]['refunded'] && 1 === $pk2_over2[ $f['package'] ]['pending'] && 1 === $pk2_over2[ $f['package'] ]['refundable'] );
$pk2_two = Refunds::request( $o, array(), 'Zwei weitere', 'pk2-two', array( 'packages' => array( $f['package'] => 2 ) ) );
check( 'pk2 approval: while one package waits, only one more can be requested (409 wpcap_refund_package_count)', is_wp_error( $pk2_two ) && 'wpcap_refund_package_count' === $pk2_two->get_error_code() );
Refunds::reject( (int) $pk2_pend['refund_id'], 'Test' );
$pk2_over3 = PackageRefunds::overview( Orders::get( $o ) );
check( 'pk2 approval: a rejected package refund frees its packages again (2 refundable), no line booked', 2 === $pk2_over3[ $f['package'] ]['refundable'] && 1 === (int) pk2_line( $o, $f['parking'] )->refunded_quantity );

// A ticket refunded on its own blocks a second whole package; the last ticket refunds the rest of the order.
$pk2_sat_single = pk2_open( $o, $f['sat'] )[0];
$pk2_r2 = Refunds::request( $o, array( $pk2_sat_single ), 'Samstag einzeln', 'pk2-r2' );
check( 'pk2 mixed: a single Saturday ticket refunds only its share (19,23 €) as before', is_array( $pk2_r2 ) && 1923 === (int) $pk2_r2['amount_minor'] );
$pk2_over4 = PackageRefunds::overview( Orders::get( $o ) );
$pk2_two_b = Refunds::preview( Orders::get( $o ), array(), array( 'packages' => array( $f['package'] => 2 ) ) );
check( 'pk2 mixed: with one Saturday ticket left only one whole package is offered; two are refused (409 wpcap_refund_package_tickets)', 1 === $pk2_over4[ $f['package'] ]['refundable'] && is_wp_error( $pk2_two_b ) && 'wpcap_refund_package_tickets' === $pk2_two_b->get_error_code() );

// Admin form: packages[...] field, mixing refused, preview argument "id:n".
$pk2_admin_mixed = OrdersPage::refund( array( 'order_id' => $o, 'ticket_ids' => array( pk2_open( $o, $f['sun'] )[0] ), 'packages' => array( $f['package'] => 1 ), 'reason' => 'Test', 'idempotency_key' => wp_generate_uuid4() ) );
check( 'pk2 admin: tickets and packages in one form are refused (wpcap_refund_package_mixed); refund_packages() reads both forms', is_wp_error( $pk2_admin_mixed ) && 'wpcap_refund_package_mixed' === $pk2_admin_mixed->get_error_code() && array( 5 => 1, 7 => 2 ) === OrdersPage::refund_packages( array( 'packages' => '5:1,7:2,8:0,x:1' ) ) && array( 9 => 3 ) === OrdersPage::refund_packages( array( 'packages' => array( 9 => '3', 10 => '', 11 => '-1' ) ) ) );
$_GET = array( 'page' => OrdersPage::SLUG, 'order_id' => $o );
// In the full suite an earlier module stubs only wp_add_inline_script() (zz_phase1_privacy) without
// wp_register_script(): Assets::inline_script() then fails after the form (test environment only), so the
// script is checked only where the page can print it; with zz_phase1_privacy's stub the script lands in
// $GLOBALS['p1p_inline'] instead of the page.
$pk2_stubbed = function_exists( 'wp_add_inline_script' ) && ! function_exists( 'wp_register_script' );
ob_start();
try { OrdersPage::render(); } catch ( Throwable $e ) { echo 'EXCEPTION ' . $e->getMessage(); }
$pk2_html = ob_get_clean();
$_GET = array();
check( 'pk2 admin: the order shows "Ganze Pakete erstatten" with a number field (max 1) carrying the amounts, and the live sum script', ( $pk2_stubbed || false === strpos( $pk2_html, 'EXCEPTION' ) ) && false !== strpos( $pk2_html, 'Ganze Pakete erstatten' ) && 1 === preg_match( '/class="wpcap-refund-package small-text" name="packages\[' . $f['package'] . '\]" min="0" max="1"/', $pk2_html ) && false !== strpos( $pk2_html, 'data-amounts="[5000]"' ) && ( $pk2_stubbed || false !== strpos( $pk2_html, 'D.sumPackages' ) || false !== strpos( wp_json_encode( $GLOBALS['p1p_inline'] ?? array() ), 'D.sumPackages' ) ) );
$pk2_admin = OrdersPage::refund( array( 'order_id' => $o, 'packages' => array( $f['package'] => 1 ), 'reason' => 'Zweites Paket', 'idempotency_key' => wp_generate_uuid4() ) );
check( 'pk2 admin: the form refunds one more whole package (50 €, parking and package line booked: 2 of 3)', is_array( $pk2_admin ) && 'completed' === $pk2_admin['refund']['status'] && 5000 === (int) $pk2_admin['refund']['amount_minor'] && 2 === (int) pk2_line( $o, $f['parking'] )->refunded_quantity && 2 === (int) pk2_line( $o, $f['package'] )->refunded_quantity );
check( 'pk2 admin: the refund table names the whole packages of a refund', ( static function () use ( $pk2_admin ) { ob_start(); OrdersPage::render_refund_table( array( Refunds::get( (int) $pk2_admin['refund']['refund_id'] ) ), 'EUR', false ); return false !== strpos( (string) ob_get_clean(), '1 ganzes Paket' ); } )() );
$pk2_none = Refunds::preview( Orders::get( $o ), array(), array( 'packages' => array( $f['package'] => 1 ) ) );
check( 'pk2 mixed: the third package lacks its Saturday ticket now (409 wpcap_refund_package_tickets)', is_wp_error( $pk2_none ) && 'wpcap_refund_package_tickets' === $pk2_none->get_error_code() );
$pk2_last = Refunds::request( $o, array(), 'Rest', 'pk2-last' );
$pk2_vat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(tax_minor) FROM {$p}wpcap_refunds WHERE order_id=%d AND status='completed'", $o ) );
check( 'pk2 rest: the last Sunday ticket refunds the rest of the order (Sunday 23,08 € + parking 7,69 €); order refunded, VAT complete', is_array( $pk2_last ) && 3077 === (int) $pk2_last['amount_minor'] && 15000 === (int) Orders::get( $o )->refunded_minor && 'refunded' === Orders::get( $o )->payment_status && $pk2_vat === (int) Orders::get( $o )->tax_minor );

// Execution conflict: a package refund approved after its units were booked by another refund fails.
$o2 = pk2_buy( array( $f['package'] => 2 ) );
$pk2_a = Refunds::request( $o2, array(), 'A', 'pk2-a', array( 'packages' => array( $f['package'] => 1 ), 'require_approval' => true ) );
$pk2_a_row = Refunds::get( (int) $pk2_a['refund_id'] );
$wpdb->update( "{$p}wpcap_order_items", array( 'refunded_quantity' => 2 ), array( 'item_id' => (int) pk2_line( $o2, $f['parking'] )->item_id ) );
check( 'pk2 conflict: units taken in the meantime make the execution check refuse the package refund', '' !== PackageRefunds::conflict( $pk2_a_row ) && null !== PackageRefunds::conflict( $pk2_a_row ) );
$wpdb->update( "{$p}wpcap_order_items", array( 'refunded_quantity' => 0 ), array( 'item_id' => (int) pk2_line( $o2, $f['parking'] )->item_id ) );
check( 'pk2 conflict: with the units on their lines there is no conflict', '' === PackageRefunds::conflict( $pk2_a_row ) );
Refunds::reject( (int) $pk2_a['refund_id'], 'Test' );

// Webhook payload of a package refund through the dispatcher (order.refunded 1.3).
$pk2_sub = Dispatcher::create_subscription( 'https://pk2.hooks.example/in', array( 'order.refunded' ) );
$pk2_r3 = Refunds::request( $o2, array(), 'Paket', 'pk2-r3', array( 'packages' => array( $f['package'] => 1 ) ) );
WebhooksModule::refund_completed( (int) $pk2_r3['refund_id'], $o2 );
$pk2_payload = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=%d AND event_type='order.refunded' ORDER BY delivery_id DESC LIMIT 1", is_array( $pk2_sub ) ? (int) $pk2_sub['subscription_id'] : 0 ) ), true );
check( 'pk2 webhook payload: order.refunded 1.3 with admission_ticket_count 4 and refund.packages', is_array( $pk2_payload ) && '1.3' === $pk2_payload['schema_version'] && 4 === ( $pk2_payload['data']['object']['admission_ticket_count'] ?? 0 ) && array( array( 'ticket_type_id' => $f['package'], 'quantity' => 1 ) ) === ( $pk2_payload['data']['object']['refund']['packages'] ?? null ) );
if ( is_array( $pk2_sub ) ) { Dispatcher::delete_subscription( (int) $pk2_sub['subscription_id'] ); }

// Packages follow-up 1 (pk1): the same ticket type on its own and in a package in one order. A whole-package
// refund takes the tickets and add-on units of the package's own lines only.
$o3 = pk2_buy( array( $f['sat'] => 2, $f['parking'] => 1, $f['package'] => 1 ) );
$pk2_lines3 = (array) $wpdb->get_results( $wpdb->prepare( "SELECT item_id,ticket_type_id,quantity,refunded_quantity,line_snapshot FROM {$p}wpcap_order_items WHERE order_id=%d ORDER BY item_id", $o3 ) );
$pk2_in_pkg = array();
$pk2_single = array();
foreach ( $pk2_lines3 as $pk2_l ) {
	$pk2_mark = Packages::line_package( $pk2_l );
	if ( (int) ( $pk2_mark['package_id'] ?? 0 ) === $f['package'] ) { $pk2_in_pkg[ (int) $pk2_l->ticket_type_id ] = (int) $pk2_l->item_id; } elseif ( (int) $pk2_l->ticket_type_id !== $f['package'] ) { $pk2_single[ (int) $pk2_l->ticket_type_id ] = (int) $pk2_l->item_id; }
}
$pk2_r4 = Refunds::request( $o3, array(), 'Paket', 'pk2-mixed-lines', array( 'packages' => array( $f['package'] => 1 ) ) );
$pk2_r4_lines = is_array( $pk2_r4 ) ? PassCaptain\OrderLines::for_tickets( $o3, (array) json_decode( (string) $pk2_r4['ticket_ids'], true ) ) : array();
$pk2_rq = static function ( $item_id ) use ( $wpdb, $p ) { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT refunded_quantity FROM {$p}wpcap_order_items WHERE item_id=%d", $item_id ) ); };
check( 'pk2 pk1 lines: with Saturday and parking also bought on their own, one package refunds 50 € from the package lines only', $o3 && isset( $pk2_in_pkg[ $f['sat'] ], $pk2_single[ $f['sat'] ], $pk2_in_pkg[ $f['parking'] ], $pk2_single[ $f['parking'] ] ) && is_array( $pk2_r4 ) && 'completed' === $pk2_r4['status'] && 5000 === (int) $pk2_r4['amount_minor'] && 2 === count( $pk2_r4_lines ) && ! in_array( $pk2_single[ $f['sat'] ], $pk2_r4_lines, true ) && in_array( $pk2_in_pkg[ $f['sat'] ], $pk2_r4_lines, true ) );
check( 'pk2 pk1 lines: refunded_quantity on the package lines (Saturday, parking), the single lines stay untouched; 2 single Saturday tickets valid', 1 === $pk2_rq( $pk2_in_pkg[ $f['sat'] ] ) && 1 === $pk2_rq( $pk2_in_pkg[ $f['parking'] ] ) && 0 === $pk2_rq( $pk2_single[ $f['sat'] ] ) && 0 === $pk2_rq( $pk2_single[ $f['parking'] ] ) && 2 === count( pk2_open( $o3, $f['sat'] ) ) );

// Documentation.
$pk2_doc = (string) file_get_contents( WPCAP_PATH . 'docs/WEBHOOKS.md' );
check( 'pk2 docs: WEBHOOKS.md names admission_ticket_count and refund.packages', false !== strpos( $pk2_doc, 'admission_ticket_count' ) && false !== strpos( $pk2_doc, '"packages"' ) );

Settings::update( $pk2_saved );
