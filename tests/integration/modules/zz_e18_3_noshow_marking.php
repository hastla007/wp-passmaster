<?php
/**
 * E18-3: the payment order of a no-show fee (Services\NoShowFees, ticketless order with a fee line of
 * quantity 0) is marked as order type `noshow_fee`: field `order_type` in the webhook order.paid (schema
 * 1.1) and in the connector event order_paid (contract 1.3.0), `tickets` for every other order; the
 * revenue report lists the fee in its own row (page and CSV) while its totals stay unchanged.
 * Runs alone (svc_* helpers from lib/fixtures_*.php).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Integrations\ConnectorEvents;
use PassCaptain\Integrations\ConnectorInterface;
use PassCaptain\Jobs;
use PassCaptain\Orders;
use PassCaptain\Payments\Registry;
use PassCaptain\Reports\Data as ReportData;
use PassCaptain\ServiceBookings;
use PassCaptain\Services\NoShowFees;
use PassCaptain\Settings;
use PassCaptain\Webhooks\Dispatcher;

if ( ! function_exists( 'wp_enqueue_script' ) ) { function wp_enqueue_script( ...$a ) {} }

final class E183_Stub_Connector implements ConnectorInterface {
	public array $received = array();
	public function key() { return 'e183_stub'; }
	public function version() { return '1.0.0'; }
	public function capabilities() { return array(); }
	public function deliver( $event_name, array $payload, $idempotency_key ) {
		$this->received[] = array( 'event' => $event_name, 'payload' => $payload );
		return true;
	}
	public function paid( $order_id ) {
		foreach ( $this->received as $r ) {
			if ( 'order_paid' === $r['event'] && (int) $order_id === (int) ( $r['payload']['data']['order_id'] ?? 0 ) ) { return $r['payload']; }
		}
		return null;
	}
}

echo "E18-3: no-show fee payment order – order_type in order.paid / order_paid, own report row\n";
wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
wpcap_test_ensure_registered( PassCaptain\Modules\Webhooks::class );
wpcap_test_ensure_registered( ConnectorEvents::class );
global $wpdb;
$p = $wpdb->prefix;
$e183_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$e183_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
$e183_keys = array( 'enabled_providers', 'bank_iban', 'bank_recipient', 'auto_invoice', 'refund_approval_threshold', 'require_terms' );
$e183_settings = array();
foreach ( $e183_keys as $k ) { $e183_settings[ $k ] = Settings::get( $k ); }
Settings::update( array( 'enabled_providers' => array( 'manual' ), 'bank_iban' => 'AT611904300234573201', 'bank_recipient' => 'Segelschule Muster', 'auto_invoice' => 0, 'refund_approval_threshold' => 0, 'require_terms' => 0 ) );
Registry::reset();
wpcap_test_reset_transients();

// Webhook subscription for order.paid and an enabled stub connector.
$wpdb->query( "DELETE FROM {$p}wpcap_webhook_subscriptions" );
$e183_sub = Dispatcher::create_subscription( 'https://e183.hooks.example/in', array( 'order.paid' ), false );
$e183_stub = new E183_Stub_Connector();
$e183_filter = static function ( $list ) use ( $e183_stub ) { $list[] = $e183_stub; return $list; };
add_filter( 'wp_pass_captain_connectors_v1', $e183_filter );
$e183_enabled_before = get_option( 'wpcap_enabled_connectors', array() );
update_option( 'wpcap_enabled_connectors', array( 'e183_stub' ) );
$e183_run = static function () use ( $wpdb, $p ) {
	$wpdb->query( "UPDATE {$p}wpcap_jobs SET run_after='2000-01-01 00:00:00' WHERE job_type='connector_delivery' AND status='queued'" );
	Jobs::process_due( 200 );
};
$e183_webhook = static function ( $order_id ) use ( $wpdb, $p, $e183_sub ) {
	$public = (string) $wpdb->get_var( $wpdb->prepare( "SELECT public_id FROM {$p}wpcap_orders WHERE order_id=%d", $order_id ) );
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT payload FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=%d AND event_type='order.paid'", $e183_sub['subscription_id'] ) ) as $raw ) {
		$payload = json_decode( (string) $raw, true );
		if ( $public === ( $payload['data']['object']['id'] ?? '' ) ) { return $payload; }
	}
	return null;
};

// A booking order (tickets) and the payment order of its no-show fee (bank transfer, confirmed by staff).
list( $e183_event, $e183_type ) = svc_event( 4000 );
$e183_res = svc_resource( $e183_event, array( 'ticket_type_id' => $e183_type, 'capacity' => 20, 'rules' => array( 'noshow_policy' => 'forfeit', 'noshow_fee_minor' => 2500 ) ) );
$e183_slot = svc_slot( $e183_res, 48 + mt_rand( 1, 500 ) );
list( $e183_booking, $e183_ticket_order ) = svc_paid( $e183_slot, $e183_type, 'e183-noshow@svc.test' );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_service_slots SET starts_at=%s,ends_at=%s WHERE slot_id=%d", gmdate( 'Y-m-d H:i:s', time() - 7200 ), gmdate( 'Y-m-d H:i:s', time() - 3600 ), $e183_slot ) );
ServiceBookings::mark_no_show( $e183_booking );
$e183_sent = NoShowFees::send( $e183_booking, array( 'due_days' => 14 ) );
$e183_link = array( 0, '' );
foreach ( array_reverse( $GLOBALS['wpcap_test_mails'] ) as $m ) {
	if ( 'e183-noshow@svc.test' === $m['to'] && preg_match( '/wpcap_noshow_fee=(\d+)(?:&amp;|&)token=([a-f0-9]{64})/', $m['body'], $mm ) ) { $e183_link = array( (int) $mm[1], $mm[2] ); break; }
}
$e183_pay = NoShowFees::pay( $e183_link[0], $e183_link[1], 'manual' );
$e183_fee_order = (int) ( NoShowFees::for_booking( $e183_booking )->order_id ?? 0 );
Orders::confirm_manual_payment( $e183_fee_order );
$e183_run();
check( 'E18-3 setup: booking order paid, fee paid through its own payment order', ! is_wp_error( $e183_sent ) && ! is_wp_error( $e183_pay ) && $e183_ticket_order > 0 && $e183_fee_order > 0 && $e183_fee_order !== $e183_ticket_order && 'paid' === NoShowFees::for_booking( $e183_booking )->status && 'paid' === Orders::get( $e183_fee_order )->payment_status );

// 1. Marker.
check( 'E18-3: order type from the price snapshot – noshow_fee for the fee order, tickets otherwise (no schema change)', NoShowFees::ORDER_TYPE === NoShowFees::order_type_of_id( $e183_fee_order ) && 'noshow_fee' === NoShowFees::ORDER_TYPE && 'tickets' === NoShowFees::order_type_of_id( $e183_ticket_order ) && 'tickets' === NoShowFees::order_type_of_id( 999999999 ) && array( $e183_fee_order => true ) === NoShowFees::fee_orders( array( $e183_ticket_order, $e183_fee_order ) ) );

// 2. Webhook order.paid.
$e183_wh_fee = $e183_webhook( $e183_fee_order );
$e183_wh_tix = $e183_webhook( $e183_ticket_order );
check( 'E18-3: webhook order.paid schema 1.1 carries order_type noshow_fee for the fee order (ticket_count 0)', is_array( $e183_wh_fee ) && '1.1' === $e183_wh_fee['schema_version'] && '1.1' === Dispatcher::SCHEMA_VERSIONS['order.paid'] && 'noshow_fee' === ( $e183_wh_fee['data']['object']['order_type'] ?? '' ) && 0 === $e183_wh_fee['data']['object']['ticket_count'] );
check( 'E18-3: webhook order.paid carries order_type tickets for a normal order', is_array( $e183_wh_tix ) && 'tickets' === ( $e183_wh_tix['data']['object']['order_type'] ?? '' ) && 1 === $e183_wh_tix['data']['object']['ticket_count'] );
$e183_old_keys = array( 'object', 'id', 'status', 'payment_status', 'currency', 'total_minor', 'refunded_minor', 'payment_provider', 'ticket_count' );
check( 'E18-3: existing order.paid fields stay unchanged (additive)', is_array( $e183_wh_fee ) && $e183_old_keys === array_values( array_diff( array_keys( $e183_wh_fee['data']['object'] ), array( 'order_type' ) ) ) && 2500 === $e183_wh_fee['data']['object']['total_minor'] );
$e183_cancel = PassCaptain\Modules\Webhooks::order_object( $e183_fee_order );
check( 'E18-3: other order events keep their object (no order_type outside order.paid)', is_array( $e183_cancel ) && ! array_key_exists( 'order_type', $e183_cancel[0] ) );

// 3. Connector event order_paid.
$e183_c_fee = $e183_stub->paid( $e183_fee_order );
$e183_c_tix = $e183_stub->paid( $e183_ticket_order );
check( 'E18-3: connector order_paid (contract 1.3.0) carries order_type noshow_fee for the fee order', version_compare( ConnectorEvents::CONTRACT_VERSION, '1.3.0', '>=' ) && is_array( $e183_c_fee ) && ConnectorEvents::CONTRACT_VERSION === $e183_c_fee['contract_version'] && 'noshow_fee' === ( $e183_c_fee['data']['order_type'] ?? '' ) && 2500 === $e183_c_fee['data']['total_minor'] );
check( 'E18-3: connector order_paid carries order_type tickets for a normal order, existing fields kept', is_array( $e183_c_tix ) && 'tickets' === ( $e183_c_tix['data']['order_type'] ?? '' ) && array( 'order_id', 'public_id', 'status', 'payment_status', 'payment_provider', 'currency', 'total_minor', 'refunded_minor', 'created_at', 'order_type' ) === array_keys( $e183_c_tix['data'] ) );

// 4. Revenue report: own row, totals unchanged.
$e183_today = PassCaptain\Clock::today( PassCaptain\Reports\Scope::site_timezone() );
$e183_filters = array( 'from' => $e183_today, 'to' => $e183_today, 'event_id' => $e183_event );
$e183_report = ReportData::build( $e183_filters, null );
$e183_ticket_total = (int) Orders::get( $e183_ticket_order )->total_minor;
$e183_fee = $e183_report['noshow_fees']['EUR'] ?? array();
check( 'E18-3: report lists the no-show fee in its own row (orders, gross, VAT)', 1 === ( $e183_fee['orders'] ?? 0 ) && 2500 === ( $e183_fee['gross'] ?? 0 ) && (int) Orders::get( $e183_fee_order )->tax_minor === ( $e183_fee['tax'] ?? -1 ) && 2500 === ( $e183_fee['revenue'] ?? 0 ) );
check( 'E18-3: report totals are unchanged – they still include the fee, tickets only the booking, and reconcile', $e183_ticket_total + 2500 === (int) $e183_report['total']['gross'] && $e183_ticket_total + 2500 === (int) $e183_report['total']['revenue'] && 1 === (int) $e183_report['total']['tickets'] && array() === ReportData::reconcile( $e183_report ) );
$e183_csv = ReportData::csv_rows( $e183_report );
$e183_head = array_values( array_filter( $e183_csv, static fn( $r ) => 'No-Show-Gebühren (im Umsatz enthalten)' === ( $r[0] ?? '' ) ) );
$e183_row = array_values( array_filter( $e183_csv, static fn( $r ) => 'EUR' === ( $r[0] ?? '' ) && 8 === count( $r ) ) );
$e183_total_row = array_values( array_filter( $e183_csv, static fn( $r ) => $e183_report['total']['label'] === ( $r[0] ?? '' ) ) );
check( 'E18-3: report CSV has its own no-show fee section; the total row is unchanged', 1 === count( $e183_head ) && 1 === count( $e183_row ) && 1 === (int) $e183_row[0][1] && '25.00' === (string) $e183_row[0][2] && $e183_total_row && PassCaptain\Money::to_decimal( $e183_ticket_total + 2500, 'EUR' ) === (string) $e183_total_row[0][2] );
$_GET = array( 'page' => 'wpcap-reports', 'from' => $e183_today, 'to' => $e183_today, 'event_id' => (string) $e183_event );
ob_start();
try { PassCaptain\Reports\Page::render(); $e183_html = (string) ob_get_clean(); } catch ( Throwable $e ) { ob_end_clean(); $e183_html = 'EXCEPTION ' . $e->getMessage(); }
$_GET = array();
check( 'E18-3: report page shows the row "davon No-Show-Gebühren (EUR)"', str_contains( $e183_html, 'davon No-Show-Gebühren (EUR)' ) );

// Refund of the fee order: listed in the fee row, totals still reconcile.
$e183_refund = PassCaptain\Refunds::request_amount( $e183_fee_order, 2500, 'Kulanz', 'e183-refund-' . uniqid(), array( 'system' => true ) );
$e183_report2 = ReportData::build( $e183_filters, null );
$e183_fee2 = $e183_report2['noshow_fees']['EUR'] ?? array();
check( 'E18-3: a refund of the fee order is shown in the fee row (refunded, revenue 0) and the report reconciles', ! is_wp_error( $e183_refund ) && 'completed' === ( $e183_refund['status'] ?? '' ) && 2500 === ( $e183_fee2['refunded'] ?? 0 ) && 0 === ( $e183_fee2['revenue'] ?? -1 ) && 2500 === (int) $e183_report2['total']['refunded'] && array() === ReportData::reconcile( $e183_report2 ) );

// Restore.
remove_filter( 'wp_pass_captain_connectors_v1', $e183_filter );
update_option( 'wpcap_enabled_connectors', $e183_enabled_before );
$wpdb->query( "DELETE FROM {$p}wpcap_webhook_subscriptions" );
Settings::update( $e183_settings );
Registry::reset();
$GLOBALS['wpcap_test_denied_caps'] = $e183_denied;
$GLOBALS['wpcap_test_user_id'] = $e183_user;
