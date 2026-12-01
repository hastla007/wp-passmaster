<?php
/**
 * R1-01: Mollie has no event ids of its own (`mollie-<id>-<status>`). After a full refund months later
 * Mollie calls the webhook again with status "paid"; once the event row is gone after the retention
 * period, that repeat must not open a "paid for closed order" case, alert the admin or queue a refund.
 * (a) Webhooks::apply() acknowledges a repeat of the order's own settled payment ("already_settled");
 * (b) the housekeeping keeps processed `mollie-…-paid` rows as lasting duplicate markers.
 * Genuine late payments (cancelled unpaid order, other payment reference) still open their case.
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Modules\Mollie;
use PassCaptain\Orders;
use PassCaptain\Payments\Registry;
use PassCaptain\Privacy\Retention;
use PassCaptain\Refunds;
use PassCaptain\Settings;

if ( ! defined( 'WPCAP_URL' ) ) { define( 'WPCAP_URL', 'https://example.test/wp-content/plugins/pass-captain/' ); }

echo "R1-01: late Mollie webhook after a full refund\n";
Mollie::register();
global $wpdb;
$p = $wpdb->prefix;
$r101_keys = array( 'mollie_api_key', 'enabled_providers', 'refund_approval_threshold', 'auto_refund_unmatched_payments', 'late_payment_auto_refund' );
$r101_before = array();
foreach ( $r101_keys as $r101_k ) { $r101_before[ $r101_k ] = Settings::get( $r101_k ); }
Settings::update( array( 'mollie_api_key' => 'test_' . str_repeat( 'Rq1', 10 ), 'enabled_providers' => array( 'manual', 'mollie' ), 'refund_approval_threshold' => 0, 'auto_refund_unmatched_payments' => 1, 'late_payment_auto_refund' => 1 ) );
Registry::reset();
$r101_mollie = Registry::get( 'mollie' );
$GLOBALS['wpcap_test_filters']['wpcap_mollie_webhook_ip_limit'] = 1000;

$r101_alerts = array();
$r101_hook = static function ( $topic ) use ( &$r101_alerts ) { $r101_alerts[] = $topic; };
add_action( 'wpcap_alert', $r101_hook, 10, 1 );
$r101_type = make_type( 50, 10, 2500 );
$r101_order = static function ( $key, $reference, $qty = 2 ) use ( $r101_type ) {
	$r = Orders::create( array( 'email' => $key . '@example.com', 'items' => array( array( 'ticket_type_id' => $r101_type, 'quantity' => $qty ) ), 'idempotency_key' => $key ), array( 'payment_provider' => 'mollie', 'hold_minutes' => 30 ) );
	Orders::set_provider_reference( $r['order_id'], $reference );
	return (array) Orders::get( $r['order_id'] );
};
$r101_cases = static fn( $reference ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE provider=%s AND reference=%s', $p . 'wpcap_payment_cases', 'mollie', $reference ) );
$r101_jobs_total = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_type IN ('payment_case_refund','late_payment_refund')", $p . 'wpcap_jobs' ) );
$r101_drop_events = static fn( $payment_id ) => $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE provider=%s AND provider_event_id LIKE %s', $p . 'wpcap_payment_events', 'mollie', 'mollie-' . $payment_id . '-%' ) );

/* ---- (a) refunded order: repeat of the booked payment ---- */
$r101_a = $r101_order( 'r101-a', 'tr_R101paidA' );
http_reset();
http_push( mollie_payment( 'tr_R101paidA', 'paid', $r101_a ), 200, '/v2/payments/tr_R101paidA' );
check( 'R1-01: precondition: paid webhook books the order', 'paid' === mollie_deliver( $r101_mollie, 'tr_R101paidA' ) && 'paid' === Orders::get( $r101_a['order_id'] )->payment_status && 2 === count( tickets( $r101_a['order_id'], 'valid' ) ) );
$r101_drop_events( 'tr_R101paidA' ); // Retention period over (rows of the old schema behaviour gone).
http_push( array( 'resource' => 'refund', 'id' => 're_R101full', 'status' => 'pending', 'amount' => array( 'value' => '50.00', 'currency' => 'EUR' ) ), 201, '/refunds' );
$r101_rf = Refunds::request( $r101_a['order_id'], array_map( static fn( $t ) => (int) $t->ticket_id, tickets( $r101_a['order_id'] ) ), 'R1-01', 'r101-full' );
check( 'R1-01: full refund through the plugin marks the order refunded', ! is_wp_error( $r101_rf ) && 'refunded' === Orders::get( $r101_a['order_id'] )->status );
$r101_alerts = array();
$GLOBALS['wpcap_test_mails'] = array();
$r101_jobs0 = $r101_jobs_total();
$r101_own = array( 'refunds' => array( array( 'id' => 're_R101full', 'status' => 'refunded', 'amount' => array( 'value' => '50.00', 'currency' => 'EUR' ), 'metadata' => array( 'wpcap_refund' => 'wpcap-refund-' . (int) ( $r101_rf['refund_id'] ?? 0 ) ) ) ) );
http_push( mollie_payment( 'tr_R101paidA', 'paid', $r101_a, array( 'amountRefunded' => array( 'value' => '50.00', 'currency' => 'EUR' ), '_embedded' => $r101_own ) ), 200, '/v2/payments/tr_R101paidA' );
$r101_res = mollie_deliver( $r101_mollie, 'tr_R101paidA' );
check( 'R1-01: repeated "paid" snapshot after the refund is acknowledged as already settled', 'already_settled' === $r101_res );
check( 'R1-01: no case, no admin alert, no refund job', 0 === $r101_cases( 'tr_R101paidA' ) && ! in_array( 'payment_review', $r101_alerts, true ) && ! $GLOBALS['wpcap_test_mails'] && $r101_jobs0 === $r101_jobs_total() );
check( 'R1-01: order stays refunded without tickets', 'refunded' === Orders::get( $r101_a['order_id'] )->status && ! tickets( $r101_a['order_id'], 'valid' ) );

/* ---- (b) the processed Mollie "paid" row outlives the retention period ---- */
$r101_old = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at=%s, created_at=%s WHERE provider=%s AND provider_event_id=%s', $p . 'wpcap_payment_events', $r101_old, $r101_old, 'mollie', 'mollie-tr_R101paidA-paid' ) );
$r101_other = array();
foreach ( array( array( 'mollie', 'mollie-tr_R101paidA-refunded-500', 'processed' ), array( 'mollie', 'mollie-tr_R101proc1-paid', 'processing' ), array( 'stripe', 'evt_r101_paid', 'processed' ) ) as $r101_row ) {
	$wpdb->insert( "{$p}wpcap_payment_events", array( 'provider' => $r101_row[0], 'provider_event_id' => $r101_row[1], 'event_type' => 'paid', 'order_id' => 0, 'status' => $r101_row[2], 'created_at' => $r101_old, 'updated_at' => $r101_old ) );
	$r101_other[] = (int) $wpdb->insert_id;
}
Retention::housekeeping( time(), 30.0 );
check( 'R1-01: housekeeping keeps the processed mollie-<id>-paid marker', '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE provider=%s AND provider_event_id=%s', $p . 'wpcap_payment_events', 'mollie', 'mollie-tr_R101paidA-paid' ) ) );
check( 'R1-01: other old events (other Mollie ids, abandoned claims, other providers) are still deleted', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_payment_events WHERE payment_event_id IN (" . implode( ',', $r101_other ) . ')' ) );
http_push( mollie_payment( 'tr_R101paidA', 'paid', $r101_a, array( 'amountRefunded' => array( 'value' => '50.00', 'currency' => 'EUR' ), '_embedded' => $r101_own ) ), 200, '/v2/payments/tr_R101paidA' );
check( 'R1-01: after the housekeeping the repeat is a plain duplicate', 'duplicate' === mollie_deliver( $r101_mollie, 'tr_R101paidA' ) );

/* ---- (a) paid order cancelled later (paid_at set): repeat is settled too ---- */
$r101_c = $r101_order( 'r101-c', 'tr_R101paidC', 1 );
http_push( mollie_payment( 'tr_R101paidC', 'paid', $r101_c ), 200, '/v2/payments/tr_R101paidC' );
mollie_deliver( $r101_mollie, 'tr_R101paidC' );
Orders::cancel_order( $r101_c['order_id'], 'r101_test' );
$r101_drop_events( 'tr_R101paidC' );
$r101_alerts = array();
$r101_jobs0 = $r101_jobs_total();
http_push( mollie_payment( 'tr_R101paidC', 'paid', $r101_c ), 200, '/v2/payments/tr_R101paidC' );
$r101_res = mollie_deliver( $r101_mollie, 'tr_R101paidC' );
check( 'R1-01: paid then cancelled order: repeat of its payment settled (no case, no alert, no job)', 'cancelled' === Orders::get( $r101_c['order_id'] )->status && '' !== (string) Orders::get( $r101_c['order_id'] )->paid_at && 'already_settled' === $r101_res && 0 === $r101_cases( 'tr_R101paidC' ) && ! $r101_alerts && $r101_jobs0 === $r101_jobs_total() );

/* ---- genuine late payments still open their case ---- */
Settings::update( array( 'late_payment_auto_refund' => 0, 'auto_refund_unmatched_payments' => 0 ) );
$r101_d = $r101_order( 'r101-d', 'tr_R101lateD', 1 );
Orders::cancel_order( $r101_d['order_id'], 'r101_test' );
$r101_alerts = array();
http_push( mollie_payment( 'tr_R101lateD', 'paid', $r101_d ), 200, '/v2/payments/tr_R101lateD' );
$r101_res = mollie_deliver( $r101_mollie, 'tr_R101lateD' );
check( 'R1-01: late payment for a cancelled unpaid order still opens the case and alerts', 'paid_for_closed_order' === $r101_res && 1 === $r101_cases( 'tr_R101lateD' ) && in_array( 'payment_review', $r101_alerts, true ) && ! tickets( $r101_d['order_id'] ) );
Settings::update( array( 'late_payment_auto_refund' => 1 ) );
$r101_e = $r101_order( 'r101-e', 'tr_R101lateE', 1 );
Orders::cancel_order( $r101_e['order_id'], 'r101_test' );
http_push( mollie_payment( 'tr_R101lateE', 'paid', $r101_e ), 200, '/v2/payments/tr_R101lateE' );
check( 'R1-01: with late_payment_auto_refund the late payment still queues its refund', 'paid_for_closed_order' === mollie_deliver( $r101_mollie, 'tr_R101lateE' ) && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_jobs WHERE idempotency_key=%s", hash( 'sha256', 'late-payment-refund|' . $r101_e['order_id'] ) ) ) );
Settings::update( array( 'late_payment_auto_refund' => 0 ) );
// Another payment of the refunded order (different reference) is new money: case.
$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (payment_id,order_id,created_at) VALUES (%s,%d,%s)', $p . 'wpcap_mollie_payments', 'tr_R101other', $r101_a['order_id'], gmdate( 'Y-m-d H:i:s' ) ) );
$r101_alerts = array();
http_push( mollie_payment( 'tr_R101other', 'paid', $r101_a ), 200, '/v2/payments/tr_R101other' );
$r101_res = mollie_deliver( $r101_mollie, 'tr_R101other' );
check( 'R1-01: a payment with another reference on the refunded order still opens a case', 'paid_for_closed_order' === $r101_res && 1 === $r101_cases( 'tr_R101other' ) && in_array( 'payment_review', $r101_alerts, true ) );

remove_action( 'wpcap_alert', $r101_hook, 10 );
unset( $GLOBALS['wpcap_test_filters']['wpcap_mollie_webhook_ip_limit'] );
Settings::update( $r101_before );
Registry::reset();
