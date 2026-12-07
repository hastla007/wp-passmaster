<?php
/**
 * D07a (owner decisions 07.12.2026): no-show fees outside the organizer settlements and marked everywhere –
 *  - Partners\Settlements: the payment order of a no-show fee is never a settlement line (no ticket revenue, no
 *    commission, no ticket fee, not in the payout) and is shown as its own line (totals.noshow_fees, document
 *    note, CSV section); a refund of the fee only changes that line; a fee sale settled before the change keeps
 *    its correction (legacy);
 *  - partner API: /reports block `noshow_fees`, /orders `order_type`, /settlements `noshow_fees` and
 *    `service_period` (all additive);
 *  - network report: `noshow_fees` per site / `noshow_totals` and CSV rows with order_type `noshow_fee`, the
 *    existing figures unchanged;
 *  - connector events: `order_type` in order payloads and refund_completed;
 *  - PASS-INV-15: settlement documents carry the settled month as service period (document, CSV, read API).
 * Tax treatment untouched (E18-2). Runs alone (svc_* helpers from lib/fixtures_*.php).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once WPCAP_PATH . 'src/functions.php';

use PassCaptain\Admin\ServicesPage;
use PassCaptain\Api\Invoices as InvoiceApi;
use PassCaptain\Integrations\ConnectorEvents;
use PassCaptain\Ops\Network;
use PassCaptain\Orders;
use PassCaptain\Partners\AdminPage as D7Admin;
use PassCaptain\Partners\Api as D7Api;
use PassCaptain\Partners\Repository as D7Partners;
use PassCaptain\Partners\Settlements as D7Settlements;
use PassCaptain\Reports\Scope;
use PassCaptain\ServiceBookings;
use PassCaptain\Services\NoShowFees;
use PassCaptain\Services\Portal as SvcPortal;
use PassCaptain\Settings;

if ( ! function_exists( 'wp_enqueue_script' ) ) { function wp_enqueue_script( ...$a ) {} }
if ( ! function_exists( 'register_rest_route' ) ) { function register_rest_route( $ns, $route, $args ) { $GLOBALS['wpcap_test_routes'][ $ns . $route ] = $args; return true; } }

echo "D07a: no-show fees in organizer settlements, partner API, network report and connector events\n";

wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
$d7_invoice_hook = array( PassCaptain\Invoices::class, 'maybe_auto_issue' );
$d7_added_hook = false === has_action( 'wpcap_order_paid', $d7_invoice_hook );
if ( $d7_added_hook ) { add_action( 'wpcap_order_paid', $d7_invoice_hook ); }
global $wpdb;
$p = $wpdb->prefix;
$d7_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$d7_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '203.0.113.9';
$d7_keys = array( 'enabled_providers', 'bank_iban', 'bank_recipient', 'auto_invoice', 'refund_approval_threshold', 'require_terms' );
$d7_settings = array();
foreach ( $d7_keys as $k ) { $d7_settings[ $k ] = Settings::get( $k ); }
$d7_sequences = (array) $wpdb->get_results( "SELECT * FROM {$p}wpcap_invoice_sequences", ARRAY_A );
$d7_invoice_max = (int) $wpdb->get_var( "SELECT COALESCE(MAX(invoice_id),0) FROM {$p}wpcap_invoices" );
Settings::update( array( 'enabled_providers' => array( 'manual' ), 'bank_iban' => 'AT611904300234573201', 'bank_recipient' => 'Segelschule Muster', 'auto_invoice' => 1, 'refund_approval_threshold' => 0, 'require_terms' => 0 ) );
PassCaptain\Payments\Registry::reset();
wpcap_test_reset_transients();

$d7_api = static function ( $callback, $scope, $token, array $params = array() ) {
	$req = new WP_REST_Request( 'GET' );
	$req->set_header( 'Authorization', 'Bearer ' . $token );
	foreach ( $params as $k => $v ) { $req->set_param( $k, $v ); }
	$auth = call_user_func( D7Api::permission( $scope ), $req );
	if ( true !== $auth ) { return $auth; }
	$res = call_user_func( array( D7Api::class, $callback ), $req );
	return $res instanceof WP_REST_Response ? $res->get_data() : $res;
};
$d7_private = static function ( $class, $method, ...$args ) {
	$m = new ReflectionMethod( $class, $method );
	$m->setAccessible( true );
	return $m->invoke( null, ...$args );
};
$d7_line_keys = static fn( array $c ) => array_column( $c['lines'], 'item_key' );
$d7_without_noshow = static function ( array $totals ) { unset( $totals['noshow_fees'] ); return $totals; };

// Months: the fee is paid in the current month; the ticket sale of the booking is moved to the previous month.
$d7_now = PassCaptain\Clock::now();
$d7_month = gmdate( 'Y-m', $d7_now );
$d7_prev = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01', $d7_now ) . ' -1 month' ) );
$d7_today = gmdate( 'Y-m-d', $d7_now );

// Service event with a priced resource (forfeit rule, fee 25 €), one paid booking that becomes a no-show.
list( $d7_event, $d7_type ) = svc_event( 4000 );
$d7_res = svc_resource( $d7_event, array( 'ticket_type_id' => $d7_type, 'capacity' => 20, 'rules' => array( 'noshow_policy' => 'forfeit', 'noshow_fee_minor' => 2500 ) ) );
$d7_slot = svc_slot( $d7_res, 48 );
list( $d7_booking, $d7_booking_order_id ) = svc_paid( $d7_slot, $d7_type, 'd7-noshow@svc.test' );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_service_slots SET starts_at=%s,ends_at=%s WHERE slot_id=%d", gmdate( 'Y-m-d H:i:s', $d7_now - 7200 ), gmdate( 'Y-m-d H:i:s', $d7_now - 3600 ), $d7_slot ) );
ServiceBookings::mark_no_show( $d7_booking );

// Organizer (agent model) of the service event since before the previous month; the ticket sale dates from it.
$d7_pid = (int) D7Partners::save( array( 'name' => 'D07a Bootsverleih GmbH', 'contact_email' => 'abrechnung@d07a.example', 'billing_address' => "Seeweg 1\n5020 Salzburg", 'vat_id' => 'ATU12345678', 'sales_model' => 'agent', 'currency' => 'EUR', 'commission_bp' => 1000, 'fee_per_ticket_minor' => 50, 'fee_tax_rate_bp' => 2000, 'settlement_start' => $d7_prev . '-01' ) );
D7Partners::set_events( $d7_pid, array( $d7_event ) );
$d7_since = gmdate( 'Y-m-d H:i:s', strtotime( $d7_prev . '-01 00:00:00 UTC' ) - 5 * DAY_IN_SECONDS );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_partner_event_history SET valid_from=%s WHERE partner_id=%d AND event_id=%d", $d7_since, $d7_pid, $d7_event ) );
$d7_sale_at = $d7_prev . '-15 10:00:00';
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_orders SET created_at=%s,paid_at=%s WHERE order_id=%d", $d7_sale_at, $d7_sale_at, $d7_booking_order_id ) );
$d7_partner = D7Partners::get( $d7_pid );
check( 'D07a: setup – organizer with the service event, booking sale in the previous month, booking is a no-show', $d7_pid && $d7_partner && array( $d7_event ) === D7Partners::event_ids( $d7_pid ) && 'no_show' === (string) ServiceBookings::get( $d7_booking )->status );

// Baselines before the fee payment.
$d7_c0 = D7Settlements::compute( $d7_partner, $d7_month );
$d7_n0 = Network::site_period( 1, $d7_today, $d7_today );

// Fee by payment link, paid by bank transfer.
$d7_mails = count( $GLOBALS['wpcap_test_mails'] );
ServicesPage::admin_action( array( 'do' => 'noshow_fee_send', 'id' => $d7_booking, 'due_days' => 14, 'return_view' => 'noshow_fees' ) );
$d7_fee = NoShowFees::for_booking( $d7_booking );
$d7_token = '';
foreach ( array_slice( $GLOBALS['wpcap_test_mails'], $d7_mails ) as $m ) {
	if ( preg_match( '/wpcap_noshow_fee=\d+(?:&amp;|&)token=([a-f0-9]{64})/', $m['body'], $mm ) ) { $d7_token = $mm[1]; }
}
$d7_pay = $d7_fee ? SvcPortal::perform( array( 'do' => 'noshow_fee_pay', 'id' => (int) $d7_fee->fee_id, 'token' => $d7_token, 'provider' => 'manual' ) ) : null;
$d7_fee_order_id = (int) ( NoShowFees::for_booking( $d7_booking )->order_id ?? 0 );
Orders::confirm_manual_payment( $d7_fee_order_id );
$d7_fee_order = Orders::get( $d7_fee_order_id );
$d7_fee_line = $wpdb->get_row( $wpdb->prepare( "SELECT item_id,tax_minor,tax_rate_bp FROM {$p}wpcap_order_items WHERE order_id=%d", $d7_fee_order_id ) );
check( 'D07a: setup – the fee was paid through its payment order (order_type noshow_fee)', ! is_wp_error( $d7_pay ) && $d7_fee_order && 'paid' === $d7_fee_order->payment_status && NoShowFees::ORDER_TYPE === NoShowFees::order_type( $d7_fee_order ) && $d7_fee_line );
check( 'D07a: NoShowFees::snapshot_like() matches the fee order in SQL, not the booking order', 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_orders WHERE order_id IN (%d,%d) AND COALESCE(price_snapshot,'') LIKE %s", $d7_fee_order_id, $d7_booking_order_id, NoShowFees::snapshot_like() ) ) );

echo "D07a: organizer settlement – the fee is no ticket revenue, own line\n";
$d7_c1 = D7Settlements::compute( $d7_partner, $d7_month );
$d7_ns1 = $d7_c1['totals']['noshow_fees'];
check( 'D07a: settlement lines and every ticket figure (incl. commission, fees, payout) are unchanged by the fee payment', $d7_line_keys( $d7_c0 ) === $d7_line_keys( $d7_c1 ) && $d7_without_noshow( $d7_c0['totals'] ) === $d7_without_noshow( $d7_c1['totals'] ) && ! in_array( $d7_fee_order_id, array_column( $d7_c1['lines'], 'order_id' ), true ) );
check( 'D07a: totals.noshow_fees shows the fee as its own line (1 payment, 25 € with VAT as charged, at its rate)', 0 === $d7_c0['totals']['noshow_fees']['gross'] && 1 === $d7_ns1['orders'] && 2500 === $d7_ns1['gross'] && (int) $d7_fee_line->tax_minor === $d7_ns1['tax'] && 2500 - (int) $d7_fee_line->tax_minor === $d7_ns1['net'] && 2500 === $d7_ns1['revenue'] && isset( $d7_ns1['rates'][ (int) $d7_fee_line->tax_rate_bp ] ) );
$d7_prev_compute = D7Settlements::compute( $d7_partner, $d7_prev );
check( 'D07a: the previous month settles the ticket sale only (the fee is paid later, never a line there)', 1 === count( $d7_prev_compute['lines'] ) && $d7_booking_order_id === $d7_prev_compute['lines'][0]['order_id'] && 'sale' === $d7_prev_compute['lines'][0]['kind'] && 0 === $d7_prev_compute['totals']['noshow_fees']['orders'] );

echo "PASS-INV-15: service period of the settlement documents\n";
$d7_prev_draft = D7Settlements::create_draft( $d7_pid, $d7_prev );
$d7_fin = is_wp_error( $d7_prev_draft ) ? $d7_prev_draft : D7Settlements::finalize( $d7_prev_draft );
$d7_prev_last = gmdate( 'Y-m-t', strtotime( $d7_prev . '-01 00:00:00 UTC' ) );
$d7_label = wp_date( PassCaptain\Frontend\Format::date_format(), strtotime( $d7_prev . '-01 00:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) . ' – ' . wp_date( PassCaptain\Frontend\Format::date_format(), strtotime( $d7_prev_last . ' 00:00:00 UTC' ), new DateTimeZone( 'UTC' ) );
check( 'PASS-INV-15: setup – the previous month was finalized with the ticket sale (commission and fee)', ! is_wp_error( $d7_fin ) && 'finalized' === $d7_fin->status && (int) $d7_fin->commission_minor > 0 );
$d7_doc = is_wp_error( $d7_fin ) ? null : InvoiceApi::get( (int) $d7_fin->settlement_id, 'settlement' );
check( 'PASS-INV-15: Settlements::service_period() is the settled month (local dates)', array( 'start' => $d7_prev . '-01', 'end' => $d7_prev_last ) === D7Settlements::service_period( $d7_fin ) && array( 'start' => '', 'end' => '' ) === D7Settlements::service_period( (object) array( 'period' => 'kaputt' ) ) );
check( 'PASS-INV-15: settlement read API – service_period on the document and service dates on every line (service_date "" for a month)', $d7_doc && '' === $d7_doc['service_date'] && array( 'start' => $d7_prev . '-01', 'end' => $d7_prev_last ) === $d7_doc['service_period'] && $d7_doc['lines'] && ! array_filter( $d7_doc['lines'], static fn( $l ) => $d7_prev . '-01' !== $l['service_date'] || $d7_prev_last !== $l['service_date_end'] ) && $d7_doc === wpcap_get_invoice( (int) $d7_fin->settlement_id, 'settlement' ) );
check( 'D07a: settlement read API – settlement.noshow_fees (additive, zeros for this month)', $d7_doc && array( 'orders' => 0, 'gross_minor' => 0, 'tax_minor' => 0, 'net_minor' => 0, 'refunded_minor' => 0, 'refunded_tax_minor' => 0, 'revenue_minor' => 0, 'revenue_tax_minor' => 0, 'revenue_net_minor' => 0, 'rates' => array() ) === ( $d7_doc['settlement']['noshow_fees'] ?? null ) && isset( $d7_doc['settlement']['payout_minor'] ) && array_key_exists( 'self_billing', $d7_doc['settlement'] ) );
$d7_fin_html = is_wp_error( $d7_fin ) ? '' : D7Settlements::render_html( $d7_fin );
$d7_fin_csv = is_wp_error( $d7_fin ) ? array() : D7Settlements::csv_rows( $d7_fin );
check( 'PASS-INV-15: the document names the service period (header and fee invoice) as dates', str_contains( $d7_fin_html, 'Leistungszeitraum: ' . $d7_label ) && str_contains( $d7_fin_html, 'Leistungszeitraum: ' . $d7_label . '.' ) && ! str_contains( $d7_fin_html, 'wpcap-noshow-fee-note' ) );
check( 'PASS-INV-15: the CSV export has the row "Leistungszeitraum" with start and end date', in_array( array( 'Leistungszeitraum', $d7_prev . '-01', $d7_prev_last ), $d7_fin_csv, true ) );

echo "D07a: draft of the current month – document and CSV\n";
$d7_draft = D7Settlements::create_draft( $d7_pid, $d7_month );
$d7_ds = is_wp_error( $d7_draft ) ? null : D7Settlements::get( $d7_draft );
$d7_html = $d7_ds ? D7Settlements::render_html( $d7_ds ) : '';
$d7_csv = $d7_ds ? Scope::csv( D7Settlements::csv_rows( $d7_ds ) ) : '';
$d7_money = static fn( $minor ) => Scope::money( $minor, 'EUR' );
check( 'D07a: draft – no line of the fee order, ticket revenue 0, payout 0 (the fee is not paid out with it)', $d7_ds && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_partner_settlement_lines WHERE settlement_id=%d AND order_id=%d", (int) $d7_ds->settlement_id, $d7_fee_order_id ) ) && 0 === (int) $d7_ds->gross_minor && 0 === (int) $d7_ds->payout_minor && 0 === (int) $d7_ds->commission_minor );
check( 'D07a: document shows the no-show fees as their own line outside the amounts and the payout', str_contains( $d7_html, 'wpcap-noshow-fee-note' ) && str_contains( $d7_html, 'No-Show-Gebühren: 1 Zahlung(en), ' . $d7_money( 2500 ) . ' brutto' ) && str_contains( $d7_html, 'nicht im Ticketumsatz, ohne Provision und Ticketgebühr' ) );
check( 'D07a: CSV has the section "No-Show-Gebühren (nicht im Ticketumsatz)" with a total row', str_contains( $d7_csv, 'No-Show-Gebühren (nicht im Ticketumsatz)' ) && (bool) preg_match( '/Gesamt;1;25[.,]00;/', $d7_csv ) );

echo "D07a: partner API\n";
$d7_key = D7Admin::admin_action( array( 'do' => 'issue_key', 'id' => $d7_pid, 'label' => 'D07a', 'scopes' => array( 'events:read', 'orders:read', 'reports:read', 'settlements:read' ) ) );
$d7_tok = (string) ( $d7_key['key'] ?? '' );
$d7_report = $d7_api( 'reports', 'reports:read', $d7_tok, array( 'from' => $d7_prev . '-01', 'to' => $d7_today ) );
$d7_rep_fee = is_array( $d7_report ) ? array_values( array_filter( (array) ( $d7_report['noshow_fees'] ?? array() ), static fn( $f ) => 'EUR' === $f['currency'] ) ) : array();
check( 'D07a: /reports – block noshow_fees per currency (1 payment, 25 €), like the revenue report', 1 === count( $d7_rep_fee ) && 1 === $d7_rep_fee[0]['orders'] && 2500 === $d7_rep_fee[0]['gross_minor'] && (int) $d7_fee_line->tax_minor === $d7_rep_fee[0]['tax_minor'] && 2500 === $d7_rep_fee[0]['revenue_minor'] && (int) $d7_fee_line->tax_rate_bp === $d7_rep_fee[0]['rates'][0]['tax_rate_bp'] );
check( 'D07a: /reports – the fee is not in the ticket figures (total = the booking ticket only); documented keys kept', is_array( $d7_report ) && 1 === $d7_report['total']['tickets'] && 4000 === $d7_report['total']['gross_minor'] && array( 'from', 'to', 'timezone', 'currency', 'total', 'rates', 'events', 'occurrences', 'noshow_fees' ) === array_keys( $d7_report ) );
$d7_orders = $d7_api( 'orders', 'orders:read', $d7_tok );
$d7_types = is_array( $d7_orders ) ? array_column( (array) $d7_orders['orders'], 'order_type', 'id' ) : array();
check( 'D07a: /orders – order_type marks the fee order (noshow_fee) and the ticket order (standard)', 'noshow_fee' === ( $d7_types[ (string) $d7_fee_order->public_id ] ?? '' ) && 'standard' === ( $d7_types[ (string) Orders::get( $d7_booking_order_id )->public_id ] ?? '' ) );
$d7_set = is_wp_error( $d7_fin ) ? null : $d7_api( 'settlement', 'settlements:read', $d7_tok, array( 'settlement_id' => (int) $d7_fin->settlement_id ) );
check( 'D07a: /settlements/{id} – service_period and noshow_fees (additive)', is_array( $d7_set ) && array( 'start' => $d7_prev . '-01', 'end' => $d7_prev_last ) === $d7_set['service_period'] && 0 === $d7_set['noshow_fees']['gross_minor'] && isset( $d7_set['lines'], $d7_set['payout_minor'] ) );

echo "D07a: network report and connector events\n";
$d7_n1 = Network::site_period( 1, $d7_today, $d7_today );
$d7_nf0 = $d7_n0['noshow_fees']['EUR'] ?? array( 'orders' => 0, 'gross' => 0, 'refunded' => 0, 'net' => 0 );
$d7_nf1 = $d7_n1['noshow_fees']['EUR'] ?? array();
check( 'D07a: network report – noshow_fees names the fee part (1 order, 25 €); currencies keep their figures and keys', $d7_nf1 && 1 === $d7_nf1['orders'] - $d7_nf0['orders'] && 2500 === $d7_nf1['gross'] - $d7_nf0['gross'] && 2500 === ( $d7_n1['currencies']['EUR']['gross'] ?? 0 ) - ( $d7_n0['currencies']['EUR']['gross'] ?? 0 ) && array( 'orders', 'tickets', 'gross', 'refunded', 'net' ) === array_keys( $d7_n1['currencies']['EUR'] ) );
$d7_nr = Network::period_report( $d7_today, $d7_today, array( 1 ) );
$d7_nrows = Network::period_csv_rows( $d7_nr );
$d7_nmarked = array_values( array_filter( $d7_nrows, static fn( $r ) => isset( $r[2] ) && 'noshow_fee' === $r[2] ) );
check( 'D07a: network CSV – existing header unchanged, extra rows with order_type noshow_fee (site and total)', 'net' === end( $d7_nrows[0] ) && 'site_id' === $d7_nrows[0][0] && in_array( array( 'site_id', 'site', 'order_type', 'from', 'to', 'currency', 'orders', 'gross', 'refunded', 'net' ), $d7_nrows, true ) && 2 === count( $d7_nmarked ) && 'total' === $d7_nmarked[1][1] && ( $d7_nr['noshow_totals']['EUR']['gross'] ?? 0 ) === $d7_nf1['gross'] );
$d7_cfee = $d7_private( ConnectorEvents::class, 'order_data', $d7_fee_order_id );
$d7_cstd = $d7_private( ConnectorEvents::class, 'order_data', $d7_booking_order_id );
check( 'D07a: connector order payloads carry order_type (noshow_fee / standard), other fields unchanged', 'noshow_fee' === ( $d7_cfee['order_type'] ?? '' ) && 'standard' === ( $d7_cstd['order_type'] ?? '' ) && array( 'order_id', 'public_id', 'status', 'payment_status', 'payment_provider', 'currency', 'total_minor', 'refunded_minor', 'created_at', 'order_type' ) === array_keys( $d7_cfee ) );

echo "D07a: refund of the fee\n";
// Baseline after finalizing the previous month (the booking sale is settled there now).
$d7_c1b = D7Settlements::compute( $d7_partner, $d7_month );
$d7_refund = PassCaptain\Refunds::request_amount( $d7_fee_order_id, 1000, 'Kulanz', 'd7-ref-' . uniqid() );
$d7_c2 = D7Settlements::compute( $d7_partner, $d7_month );
$d7_ns2 = $d7_c2['totals']['noshow_fees'];
check( 'D07a: a refund of the fee changes only the no-show line (no refund/correction line, ticket figures unchanged)', ! is_wp_error( $d7_refund ) && 'completed' === ( $d7_refund['status'] ?? '' ) && array() === $d7_c1b['lines'] && $d7_line_keys( $d7_c1b ) === $d7_line_keys( $d7_c2 ) && $d7_without_noshow( $d7_c1b['totals'] ) === $d7_without_noshow( $d7_c2['totals'] ) && 0 === $d7_c1b['totals']['noshow_fees']['refunded'] && 1000 === $d7_ns2['refunded'] && 1500 === $d7_ns2['revenue'] && 2500 === $d7_ns2['gross'] );
$d7_n2 = Network::site_period( 1, $d7_today, $d7_today );
check( 'D07a: network report – the fee refund is in noshow_fees.refunded as well', 1000 === ( $d7_n2['noshow_fees']['EUR']['refunded'] ?? 0 ) - $d7_nf0['refunded'] );
$d7_cref = is_wp_error( $d7_refund ) ? array() : $d7_private( ConnectorEvents::class, 'refund_data', (int) $d7_refund['refund_id'] );
check( 'D07a: connector refund_completed payload carries order_type noshow_fee', 'noshow_fee' === ( $d7_cref['order_type'] ?? '' ) && 1000 === ( $d7_cref['amount_minor'] ?? 0 ) && $d7_fee_order_id === ( $d7_cref['order_id'] ?? 0 ) );

echo "D07a: legacy – a fee sale settled before the change keeps its refund correction\n";
$wpdb->insert( "{$p}wpcap_partner_settlement_lines", array( 'settlement_id' => (int) $d7_fin->settlement_id, 'partner_id' => $d7_pid, 'kind' => 'sale', 'item_key' => 'sale:' . (int) $d7_fee_line->item_id, 'source_key' => 'sale:' . (int) $d7_fee_line->item_id, 'order_id' => $d7_fee_order_id, 'refund_id' => 0, 'item_id' => (int) $d7_fee_line->item_id, 'event_id' => $d7_event, 'event_name' => 'D07a', 'origin_period' => $d7_month, 'occurred_at' => PassCaptain\Clock::mysql(), 'tax_rate_bp' => (int) $d7_fee_line->tax_rate_bp, 'tickets' => 0, 'gross_minor' => 2500, 'tax_minor' => (int) $d7_fee_line->tax_minor, 'net_minor' => 2500 - (int) $d7_fee_line->tax_minor, 'commission_minor' => 0, 'fee_minor' => 0 ) );
$d7_legacy_line = (int) $wpdb->insert_id;
$d7_c3 = D7Settlements::compute( $d7_partner, $d7_month );
$d7_corr = array_values( array_filter( $d7_c3['lines'], static fn( $l ) => $d7_fee_order_id === $l['order_id'] ) );
check( 'D07a: legacy – the refund of a settled fee sale is still settled (refund line), and not in the no-show line', $d7_legacy_line && 1 === count( $d7_corr ) && 'refund' === $d7_corr[0]['kind'] && -1000 === $d7_corr[0]['gross_minor'] && 0 === $d7_c3['totals']['noshow_fees']['refunded'] );
$wpdb->delete( "{$p}wpcap_partner_settlement_lines", array( 'line_id' => $d7_legacy_line ) );

// Restore: drafts, partner links, invoices of this module and the invoice counter, settings, user.
if ( $d7_ds ) { D7Settlements::delete_draft( (int) $d7_ds->settlement_id ); }
D7Partners::set_events( $d7_pid, array() );
$d7_invoices = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE invoice_id>%d", $d7_invoice_max ) ) );
if ( $d7_invoices ) {
	$d7_in = implode( ',', $d7_invoices );
	$wpdb->query( "DELETE FROM {$p}wpcap_credit_note_lines WHERE credit_note_id IN (SELECT credit_note_id FROM {$p}wpcap_credit_notes WHERE invoice_id IN ($d7_in))" );
	$wpdb->query( "DELETE FROM {$p}wpcap_credit_notes WHERE invoice_id IN ($d7_in)" );
	$wpdb->query( "DELETE FROM {$p}wpcap_invoice_lines WHERE invoice_id IN ($d7_in)" );
	$wpdb->query( "DELETE FROM {$p}wpcap_invoices WHERE invoice_id IN ($d7_in)" );
}
$wpdb->query( "DELETE FROM {$p}wpcap_invoice_sequences" );
foreach ( $d7_sequences as $row ) { $wpdb->insert( "{$p}wpcap_invoice_sequences", $row ); }
Settings::update( $d7_settings );
if ( $d7_added_hook ) { remove_action( 'wpcap_order_paid', $d7_invoice_hook ); }
PassCaptain\Payments\Registry::reset();
$GLOBALS['wpcap_test_denied_caps'] = $d7_denied;
$GLOBALS['wpcap_test_user_id'] = $d7_user;
