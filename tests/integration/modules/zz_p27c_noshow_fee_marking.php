<?php
/**
 * E18-3: the payment order of a no-show fee is marked as such – webhook order object `order_type`
 * (`noshow_fee`, else `standard`; additive, schema minor step), no ticket revenue in the sales report
 * (own block `noshow_fees`, also in the CSV and on the report page) and in the settlement sheet of the
 * occurrence (outside the deal basis); the fee invoice carries the date of the missed slot as service date
 * (PASS-INV-15). Tax treatment untouched (E18-2). Runs alone (svc_* helpers from lib/fixtures_*.php).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once WPCAP_PATH . 'src/functions.php';

use PassCaptain\Admin\ServicesPage;
use PassCaptain\Api\Invoices as InvoiceApi;
use PassCaptain\Orders;
use PassCaptain\Reports\Data as ReportData;
use PassCaptain\Reports\Settlement as SettlementSheet;
use PassCaptain\ServiceBookings;
use PassCaptain\ServiceResources;
use PassCaptain\Services\NoShowFees;
use PassCaptain\Services\Portal as SvcPortal;
use PassCaptain\Settings;
use PassCaptain\Webhooks\Dispatcher;

if ( ! function_exists( 'wp_enqueue_script' ) ) { function wp_enqueue_script( ...$a ) {} }

wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
wpcap_test_ensure_registered( PassCaptain\Modules\Webhooks::class );
$e8_invoice_hook = array( PassCaptain\Invoices::class, 'maybe_auto_issue' );
$e8_added_hook = false === has_action( 'wpcap_order_paid', $e8_invoice_hook );
if ( $e8_added_hook ) { add_action( 'wpcap_order_paid', $e8_invoice_hook ); }
global $wpdb;
$p = $wpdb->prefix;
$e8_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$e8_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
$e8_keys = array( 'enabled_providers', 'bank_iban', 'bank_recipient', 'auto_invoice', 'refund_approval_threshold', 'require_terms' );
$e8_settings = array();
foreach ( $e8_keys as $k ) { $e8_settings[ $k ] = Settings::get( $k ); }
$e8_sequences = (array) $wpdb->get_results( "SELECT * FROM {$p}wpcap_invoice_sequences", ARRAY_A );
$e8_invoice_max = (int) $wpdb->get_var( "SELECT COALESCE(MAX(invoice_id),0) FROM {$p}wpcap_invoices" );
Settings::update( array( 'enabled_providers' => array( 'manual' ), 'bank_iban' => 'AT611904300234573201', 'bank_recipient' => 'Segelschule Muster', 'auto_invoice' => 1, 'refund_approval_threshold' => 0, 'require_terms' => 0 ) );
PassCaptain\Payments\Registry::reset();
wpcap_test_reset_transients();

$e8_sub = Dispatcher::create_subscription( 'https://e8.hooks.example/in', array( 'order.paid', 'order.refunded', 'ticket.issued' ) );
$e8_payload = static function ( $type, $order_public_id ) use ( $wpdb, $p, $e8_sub ) {
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT payload FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=%d AND event_type=%s ORDER BY delivery_id DESC", $e8_sub['subscription_id'], $type ) ) as $raw ) {
		$payload = json_decode( (string) $raw, true );
		if ( ( $payload['data']['object']['id'] ?? '' ) === $order_public_id ) { return $payload; }
	}
	return null;
};

list( $e8_event, $e8_type ) = svc_event( 4000 );
$e8_res = svc_resource( $e8_event, array( 'ticket_type_id' => $e8_type, 'capacity' => 20, 'rules' => array( 'noshow_policy' => 'forfeit', 'noshow_fee_minor' => 2500 ) ) );
$e8_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $e8_type ) );
$e8_slot = svc_slot( $e8_res, 48 );
list( $e8_booking ) = svc_paid( $e8_slot, $e8_type, 'e8-noshow@svc.test' );
$e8_booking_order = Orders::get( (int) ServiceBookings::get( $e8_booking )->order_id );
$e8_slot_start = gmdate( 'Y-m-d H:i:s', time() - 7200 );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_service_slots SET starts_at=%s,ends_at=%s WHERE slot_id=%d", $e8_slot_start, gmdate( 'Y-m-d H:i:s', time() - 3600 ), $e8_slot ) );
ServiceBookings::mark_no_show( $e8_booking );

echo "E18-3: webhooks mark the fee payment order (order_type)\n";
$e8_std = $e8_booking_order ? $e8_payload( 'order.paid', (string) $e8_booking_order->public_id ) : null;
check( 'E18-3: order.paid of an ordinary order carries order_type "standard" and schema_version 1.2 (additive; 1.1 order_type, 1.2 admission_ticket_count – pk2)', $e8_std && 'standard' === ( $e8_std['data']['object']['order_type'] ?? '' ) && '1.2' === $e8_std['schema_version'] && Dispatcher::API_VERSION === $e8_std['api_version'] );
check( 'E18-3: schema versions of the order events are minor steps (order.paid/cancelled, refund.reversed 1.2, order.refunded 1.3 since pk2 admission_ticket_count)', '1.2' === Dispatcher::SCHEMA_VERSIONS['order.paid'] && '1.2' === Dispatcher::SCHEMA_VERSIONS['order.cancelled'] && '1.2' === Dispatcher::SCHEMA_VERSIONS['refund.reversed'] && '1.3' === Dispatcher::SCHEMA_VERSIONS['order.refunded'] );

$e8_report_before = ReportData::build( array( 'from' => gmdate( 'Y-m-d', time() - 86400 ), 'to' => gmdate( 'Y-m-d', time() + 86400 ) ), null );
$e8_sheet_before = SettlementSheet::build( $e8_occ );

$e8_mails = count( $GLOBALS['wpcap_test_mails'] );
ServicesPage::admin_action( array( 'do' => 'noshow_fee_send', 'id' => $e8_booking, 'due_days' => 14, 'return_view' => 'noshow_fees' ) );
$e8_fee = NoShowFees::for_booking( $e8_booking );
$e8_token = '';
foreach ( array_slice( $GLOBALS['wpcap_test_mails'], $e8_mails ) as $m ) {
	if ( preg_match( '/wpcap_noshow_fee=\d+(?:&amp;|&)token=([a-f0-9]{64})/', $m['body'], $mm ) ) { $e8_token = $mm[1]; }
}
$e8_pay = SvcPortal::perform( array( 'do' => 'noshow_fee_pay', 'id' => (int) $e8_fee->fee_id, 'token' => $e8_token, 'provider' => 'manual' ) );
$e8_order_id = (int) NoShowFees::for_booking( $e8_booking )->order_id;
Orders::confirm_manual_payment( $e8_order_id );
$e8_order = Orders::get( $e8_order_id );
check( 'E18-3: setup – the fee was paid by bank transfer through its payment order', ! is_wp_error( $e8_pay ) && $e8_order && 'paid' === $e8_order->payment_status && 'paid' === NoShowFees::for_booking( $e8_booking )->status );
check( 'E18-3: NoShowFees::order_type() names the fee order and every other order', NoShowFees::ORDER_TYPE === NoShowFees::order_type( $e8_order ) && 'noshow_fee' === NoShowFees::ORDER_TYPE && NoShowFees::ORDER_TYPE_STANDARD === NoShowFees::order_type( $e8_booking_order ) && 'standard' === NoShowFees::order_type( (object) array( 'price_snapshot' => '{"noshow_fee":null}' ) ) && 'standard' === NoShowFees::order_type( null ) );
$e8_paid = $e8_payload( 'order.paid', (string) $e8_order->public_id );
$e8_obj = $e8_paid['data']['object'] ?? array();
check( 'E18-3: order.paid of the fee order: order_type "noshow_fee", no tickets, no ticket.issued; the other fields unchanged', 'noshow_fee' === ( $e8_obj['order_type'] ?? '' ) && 0 === ( $e8_obj['ticket_count'] ?? -1 ) && 2500 === ( $e8_obj['total_minor'] ?? 0 ) && 'paid' === ( $e8_obj['payment_status'] ?? '' ) && 'manual' === ( $e8_obj['payment_provider'] ?? '' ) && ! isset( $e8_obj['customer_email'] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=%d AND event_type='ticket.issued' AND payload LIKE %s", $e8_sub['subscription_id'], '%' . $wpdb->esc_like( (string) $e8_order->public_id ) . '%' ) ) );
check( 'E18-3: the order object keeps every documented field (additive change only)', array( 'object', 'id', 'status', 'payment_status', 'currency', 'total_minor', 'refunded_minor', 'payment_provider', 'ticket_count', 'order_type', 'admission_ticket_count' ) === array_keys( $e8_obj ) && 0 === $e8_obj['admission_ticket_count'] );

echo "E18-3: the sales report shows the fee apart from the ticket revenue\n";
$e8_range = array( 'from' => gmdate( 'Y-m-d', time() - 86400 ), 'to' => gmdate( 'Y-m-d', time() + 86400 ) );
$e8_report = ReportData::build( $e8_range, null );
$e8_ns0 = $e8_report_before['noshow_fees']['EUR'] ?? array( 'orders' => 0, 'gross' => 0, 'tax' => 0, 'refunded' => 0 );
$e8_ns = $e8_report['noshow_fees']['EUR'] ?? array();
$e8_line = $wpdb->get_row( $wpdb->prepare( "SELECT line_total_minor,tax_minor,tax_rate_bp FROM {$p}wpcap_order_items WHERE order_id=%d", $e8_order_id ) );
check( 'E18-3: totals, events, ticket types, rates and channels are unchanged by the fee payment', $e8_report_before['total'] === $e8_report['total'] && ( $e8_report_before['dimensions']['event'][ $e8_event ] ?? null ) === ( $e8_report['dimensions']['event'][ $e8_event ] ?? null ) && ( $e8_report_before['dimensions']['ticket_type'][ $e8_type ] ?? null ) === ( $e8_report['dimensions']['ticket_type'][ $e8_type ] ?? null ) && $e8_report_before['rates'] === $e8_report['rates'] && $e8_report_before['channels'] === $e8_report['channels'] && $e8_report_before['campaigns'] === $e8_report['campaigns'] );
check( 'E18-3: own block noshow_fees per currency: one more payment of 25 € with its VAT (as charged) and its rate', $e8_ns && 1 === $e8_ns['orders'] - $e8_ns0['orders'] && 2500 === $e8_ns['gross'] - $e8_ns0['gross'] && (int) $e8_line->tax_minor === $e8_ns['tax'] - $e8_ns0['tax'] && $e8_ns['gross'] - $e8_ns['tax'] === $e8_ns['net'] && $e8_ns['gross'] - $e8_ns['refunded'] === $e8_ns['revenue'] && isset( $e8_ns['rates'][ (int) $e8_line->tax_rate_bp ] ) );
check( 'E18-3: the report still reconciles (no bucket got the fee)', array() === ReportData::reconcile( $e8_report ) );
$e8_csv = PassCaptain\Reports\Scope::csv( ReportData::csv_rows( $e8_report ) );
check( 'E18-3: report CSV has the section "No-Show-Gebühren (nicht im Ticketumsatz)" with a total row per currency', str_contains( $e8_csv, 'No-Show-Gebühren (nicht im Ticketumsatz)' ) && (bool) preg_match( '/EUR;Gesamt;' . (int) $e8_ns['orders'] . ';/', $e8_csv ) );
$_GET = array( 'page' => 'wpcap-reports', 'from' => $e8_range['from'], 'to' => $e8_range['to'] );
ob_start();
PassCaptain\Reports\Page::render();
$e8_page = (string) ob_get_clean();
$_GET = array();
check( 'E18-3: report page lists the fees in their own line outside the ticket revenue', str_contains( $e8_page, 'No-Show-Gebühren (EUR, nicht im Ticketumsatz)' ) );

echo "E18-3: settlement sheet of the occurrence\n";
$e8_sheet = SettlementSheet::build( $e8_occ );
check( 'E18-3: settlement sheet: ticket figures and deal basis unchanged, the fee shown apart', $e8_sheet_before['total'] === $e8_sheet['total'] && $e8_sheet_before['deal'] === $e8_sheet['deal'] && 2500 === $e8_sheet['noshow_fees']['gross'] - $e8_sheet_before['noshow_fees']['gross'] && str_contains( SettlementSheet::html( $e8_sheet ), 'nicht Teil der Deal-Basis' ) && str_contains( PassCaptain\Reports\Scope::csv( SettlementSheet::csv_rows( $e8_sheet ) ), 'No-Show-Gebühren nach Erstattungen' ) );

echo "E18-3: refund of the fee\n";
$e8_refund = PassCaptain\Refunds::request_amount( $e8_order_id, 1000, 'Kulanz', 'e8-ref-' . uniqid() );
$e8_report2 = ReportData::build( $e8_range, null );
$e8_ns2 = $e8_report2['noshow_fees']['EUR'] ?? array();
$e8_refunded = $e8_payload( 'order.refunded', (string) $e8_order->public_id );
check( 'E18-3: a refund of the fee counts in noshow_fees, never as ticket refund', ! is_wp_error( $e8_refund ) && 'completed' === ( $e8_refund['status'] ?? '' ) && 1000 === $e8_ns2['refunded'] - $e8_ns['refunded'] && $e8_ns2['revenue'] === $e8_ns2['gross'] - $e8_ns2['refunded'] && $e8_report['total'] === $e8_report2['total'] && array() === ReportData::reconcile( $e8_report2 ) );
check( 'E18-3: order.refunded of the fee order carries order_type "noshow_fee" (schema 1.3 since pk2)', $e8_refunded && 'noshow_fee' === ( $e8_refunded['data']['object']['order_type'] ?? '' ) && '1.3' === $e8_refunded['schema_version'] && 1000 === ( $e8_refunded['data']['object']['refund']['amount_minor'] ?? 0 ) );
$e8_sheet2 = SettlementSheet::build( $e8_occ );
check( 'E18-3: settlement sheet nets the fee refund in the fee block only', 1000 === $e8_sheet2['noshow_fees']['refunded'] - $e8_sheet['noshow_fees']['refunded'] && $e8_sheet['total'] === $e8_sheet2['total'] );

echo "PASS-INV-15: service date of the fee invoice\n";
$e8_invoice_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE order_id=%d", $e8_order_id ) );
$e8_doc = InvoiceApi::get( $e8_invoice_id );
$e8_slot_row = ServiceResources::slot( $e8_slot );
$e8_tz = ServiceResources::timezone_of( ServiceResources::resource( $e8_res ) );
$e8_day = wp_date( 'Y-m-d', strtotime( $e8_slot_start . ' UTC' ), new DateTimeZone( '' !== $e8_tz ? $e8_tz : 'UTC' ) );
check( 'PASS-INV-15: the fee line and the invoice carry the local date of the missed slot (not the event of the price type)', $e8_doc && $e8_slot_row && $e8_day === $e8_doc['lines'][0]['service_date'] && $e8_day === $e8_doc['service_date'] && array( 'start' => $e8_day, 'end' => $e8_day ) === $e8_doc['service_period'] && $e8_doc === wpcap_get_invoice( $e8_invoice_id ) );
if ( ! has_action( 'wpcap_refund_completed', array( PassCaptain\Invoices::class, 'credit_note_for_refund' ) ) && ! is_wp_error( $e8_refund ) ) { PassCaptain\Invoices::credit_note_for_refund( (int) $e8_refund['refund_id'] ); }
$e8_corr_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT credit_note_id FROM {$p}wpcap_credit_notes WHERE invoice_id=%d ORDER BY credit_note_id DESC LIMIT 1", $e8_invoice_id ) );
$e8_corr = $e8_corr_id ? InvoiceApi::get( $e8_corr_id, 'correction' ) : null;
check( 'PASS-INV-15: the correction of the fee refund carries the service date per line as well', $e8_corr && $e8_day === $e8_corr['lines'][0]['service_date'] && $e8_day === $e8_corr['lines'][0]['service_date_end'] && $e8_day === $e8_corr['service_date'] );

// Restore: invoices of this module and the invoice counter, settings, subscription, user.
$e8_invoices = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE invoice_id>%d", $e8_invoice_max ) ) );
if ( $e8_invoices ) {
	$e8_in = implode( ',', $e8_invoices );
	$wpdb->query( "DELETE FROM {$p}wpcap_credit_note_lines WHERE credit_note_id IN (SELECT credit_note_id FROM {$p}wpcap_credit_notes WHERE invoice_id IN ($e8_in))" );
	$wpdb->query( "DELETE FROM {$p}wpcap_credit_notes WHERE invoice_id IN ($e8_in)" );
	$wpdb->query( "DELETE FROM {$p}wpcap_invoice_lines WHERE invoice_id IN ($e8_in)" );
	$wpdb->query( "DELETE FROM {$p}wpcap_invoices WHERE invoice_id IN ($e8_in)" );
}
$wpdb->query( "DELETE FROM {$p}wpcap_invoice_sequences" );
foreach ( $e8_sequences as $row ) { $wpdb->insert( "{$p}wpcap_invoice_sequences", $row ); }
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=%d", $e8_sub['subscription_id'] ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_webhook_subscriptions WHERE subscription_id=%d", $e8_sub['subscription_id'] ) );
Settings::update( $e8_settings );
if ( $e8_added_hook ) { remove_action( 'wpcap_order_paid', $e8_invoice_hook ); }
PassCaptain\Payments\Registry::reset();
$GLOBALS['wpcap_test_denied_caps'] = $e8_denied;
$GLOBALS['wpcap_test_user_id'] = $e8_user;
