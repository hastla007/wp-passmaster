<?php
/**
 * SET-PC-P2 (rest): end-to-end paths with changed settings that p16/p17 left open –
 * WooCommerce block checkout (Store API), HPOS order storage, double clicks / repeated submissions
 * (checkout, payment return, refund, cancellation, trash) and backward compatibility with settings
 * and WooCommerce order meta written by release 1.4.0.
 *
 * Every check goes through the adapter entry points WooCommerce calls (reserve_store_api(),
 * sync_paid_order(), sync_refund(), sync_*_order/post()) or the core checkout (Orders::create(),
 * REST checkout), with settings at 0, empty, maximum and contradictory values.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Orders;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;
use PassCaptain\Integrations\WooCommerce\CheckoutGate as PrWooGate;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as PrWoo;

echo "SET-PC-P2 (rest): block checkout, HPOS, repeated submissions, 1.4.0 compatibility\n";
global $wpdb;
$p = $wpdb->prefix;
wpcap_test_route_exception();
// Same stand-in as zzzzzz_y6_integrations.php (first definition wins for the whole run).
if ( ! function_exists( 'get_post_type' ) ) { function get_post_type( $id ) { return $GLOBALS['y6_post_types'][ (int) $id ] ?? false; } }
$pr_saved     = get_option( Settings::OPTION, array() );
$pr_hold_wc   = get_option( 'woocommerce_hold_stock_minutes', null );
Settings::update( array( 'max_line_quantity' => 100, 'hold_minutes' => 10, 'woo_hold_minutes' => 0, 'woo_issue_on_completed_gateways' => 'cod', 'woo_collect_attendees' => 'fields' ) );
Settings::flush();

/** Remaining minutes of the active hold of a core order (rounded). */
function pr_hold_left( $core_id ) {
	global $wpdb;
	$until = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(expires_at) FROM {$wpdb->prefix}wpcap_reservations WHERE order_id=%d AND status='active'", $core_id ) );
	return $until ? (int) round( ( strtotime( $until . ' UTC' ) - time() ) / 60 ) : -1;
}
/** Store API checkout as WooCommerce runs it: gate (priority 5), then the hold (priority 10). Returns the core id or the exception. */
function pr_store_api( $wc ) {
	try {
		PrWooGate::store_api_checkout( $wc );
		PrWoo::reserve_store_api( $wc );
	} catch ( \Exception $e ) {
		return $e;
	}
	return absint( $wc->get_meta( PrWoo::ORDER_META ) );
}
/** Active (pending_payment) core orders of a ticket type. */
function pr_active_orders( $type_id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT o.order_id) FROM {$wpdb->prefix}wpcap_orders o INNER JOIN {$wpdb->prefix}wpcap_order_items i ON i.order_id=o.order_id WHERE i.ticket_type_id=%d AND o.status='pending_payment'", $type_id ) );
}
function pr_notes( $wc, $needle ) {
	return count( array_filter( (array) $wc->notes, static fn( $n ) => false !== strpos( $n, $needle ) ) );
}

/* ================================================================== Block checkout (Store API) */
echo "  Block checkout (Store API)\n";
// max_line_quantity at 1 (minimum): two tickets are refused with a RouteException 409 naming the limit.
Settings::update( array( 'max_line_quantity' => 1 ) );
$pr_t1 = make_type( 5, 10 );
$pr_wc = woo_t_order( 9710001, array( array( $pr_t1, 2, '50.00' ) ), 'stripe' );
$pr_r  = pr_store_api( $pr_wc );
check( 'BLK-1: max_line_quantity = 1 refuses 2 tickets in the block checkout (RouteException 409, names the limit, no hold)', $pr_r instanceof Automattic\WooCommerce\StoreApi\Exceptions\RouteException && 409 === $pr_r->status && false !== strpos( $pr_r->getMessage(), 'höchstens 1 Tickets' ) && '' === $pr_wc->get_meta( PrWoo::ORDER_META ) && 5 === Orders::availability( $pr_t1 ) );
// Maximum (1000) and the ticket type's max_per_order (10) contradict: the lower one applies.
Settings::update( array( 'max_line_quantity' => 1000 ) );
$pr_wc = woo_t_order( 9710002, array( array( $pr_t1, 11, '275.00' ) ), 'stripe' );
$pr_r  = pr_store_api( $pr_wc );
check( 'BLK-2: max_line_quantity = 1000 does not lift the ticket type limit (10): 11 are refused', $pr_r instanceof Exception && false !== strpos( $pr_r->getMessage(), 'höchstens 10 Tickets' ) );
check( 'BLK-2: the cart maximum is min(max_per_order, max_line_quantity, free seats)', 5 === PrWoo::quantity_limit( $pr_t1 ) );
Settings::update( array( 'max_line_quantity' => 100 ) );

// Double click on "Bestellung aufgeben": the same draft order is processed twice.
$pr_t2 = make_type( 2, 10 );
$pr_wc = woo_t_order( 9710003, array( array( $pr_t2, 2, '50.00' ) ), 'stripe' );
$pr_a  = pr_store_api( $pr_wc );
$pr_b  = pr_store_api( $pr_wc );
check( 'DBL-1: a repeated Store API checkout of the whole capacity succeeds (the first hold is released before the new one)', is_int( $pr_a ) && $pr_a > 0 && is_int( $pr_b ) && $pr_b > 0 && $pr_a !== $pr_b );
check( 'DBL-1: exactly one active hold remains, capacity counted once', 'cancelled' === Orders::get( $pr_a )->status && 'pending_payment' === Orders::get( $pr_b )->status && 1 === pr_active_orders( $pr_t2 ) && 0 === Orders::availability( $pr_t2 ) && 2 === (int) $pr_wc->get_meta( PrWoo::ATTEMPT_META ) );
// Two requests that read the order before either saved it (stale attempt counter): the second one
// reuses the first one's order through the idempotency key instead of creating a second hold.
$pr_wc2  = woo_t_order( 9710004, array( array( $pr_t1, 1, '25.00' ) ), 'stripe' );
$pr_snap = $pr_wc2->meta;
$pr_x    = pr_store_api( $pr_wc2 );
$pr_wc2->meta = $pr_snap; // Second request: meta as read before the first one saved.
$pr_y    = pr_store_api( $pr_wc2 );
check( 'DBL-2: parallel submissions with the same attempt share one core order (idempotency key), no second hold', $pr_x === $pr_y && 'pending_payment' === Orders::get( $pr_x )->status && 1 === pr_active_orders( $pr_t1 ) );
check( 'DBL-2: the reused attempt notes the real hold duration, not "0 Minuten" (regression: undefined hold_minutes)', 0 === pr_notes( $pr_wc2, 'für 0 Minuten' ) && 2 === pr_notes( $pr_wc2, 'für 60 Minuten' ) );
Orders::cancel_order( $pr_x, 'test' );
// A third submission after the payment was already confirmed must not touch the paid order.
$pr_wc->status = 'processing';
PrWoo::sync_paid_order( 9710003 );
$pr_c = pr_store_api( $pr_wc );
check( 'DBL-3: a late repeated checkout of a paid order keeps the paid order (no cancel, no new hold)', $pr_c === $pr_b && 'paid' === Orders::get( $pr_b )->payment_status && 2 === count( tickets( $pr_b, 'valid' ) ) && 2 === (int) $pr_wc->get_meta( PrWoo::ATTEMPT_META ) );

/* ---- hold duration with changed settings ---- */
$pr_hold = static function ( $id ) {
	$wc = woo_t_order( $id, array( array( make_type( 5, 10 ), 1, '25.00' ) ), 'stripe' );
	$core = pr_store_api( $wc );
	$left = is_int( $core ) ? pr_hold_left( $core ) : -2;
	if ( is_int( $core ) && $core ) { Orders::cancel_order( $core, 'test' ); }
	return $left;
};
update_option( 'woocommerce_hold_stock_minutes', 60 );
Settings::update( array( 'woo_hold_minutes' => 0 ) );
check( 'HOLD-1: woo_hold_minutes = 0 (automatic) uses WooCommerce "hold stock" (60)', 60 === $pr_hold( 9710010 ) );
Settings::update( array( 'woo_hold_minutes' => 5 ) );
check( 'HOLD-2: a shorter own value (5) never undercuts "hold stock" (contradiction: 60 wins)', 60 === $pr_hold( 9710011 ) );
Settings::update( array( 'woo_hold_minutes' => 1440 ) );
check( 'HOLD-3: the maximum (1440) extends the hold', 1440 === $pr_hold( 9710012 ) );
check( 'HOLD-3: 1441 is reported, not clamped', is_wp_error( SettingsSchema::validate( 'woo_hold_minutes', 1441 ) ) && is_wp_error( SettingsSchema::validate( 'woo_hold_minutes', -1 ) ) );
Settings::update( array( 'woo_hold_minutes' => 0 ) );
update_option( 'woocommerce_hold_stock_minutes', '' ); // WooCommerce: empty = stock is not held.
check( 'HOLD-4: "hold stock" empty and own value 0: at least the built-in 10 minutes', Orders::HOLD_MINUTES === $pr_hold( 9710013 ) );
Settings::update( array( 'hold_minutes' => 30 ) );
check( 'HOLD-5: "hold stock" empty: the Pass Captain checkout hold (30) applies, as the help text says (regression)', 30 === $pr_hold( 9710014 ) );
update_option( 'woocommerce_hold_stock_minutes', 20 );
check( 'HOLD-5: the longer of Pass Captain hold (30) and "hold stock" (20) applies', 30 === $pr_hold( 9710015 ) );
Settings::update( array( 'hold_minutes' => 1 ) );
check( 'HOLD-5: a Pass Captain hold of 1 minute never shortens the WooCommerce hold (20)', 20 === $pr_hold( 9710016 ) );
Settings::update( array( 'hold_minutes' => 10 ) );
update_option( 'woocommerce_hold_stock_minutes', 60 );

/* ---- issuing status per gateway with changed settings ---- */
$pr_issue = static function ( $id, $method, $status = 'processing' ) {
	$wc = woo_t_order( $id, array( array( make_type( 5, 10 ), 1, '25.00' ) ), $method );
	$core = PrWoo::reserve( $wc );
	$wc->status = $status;
	PrWoo::sync_paid_order( $id );
	return count( tickets( $core, 'valid' ) );
};
Settings::update( array( 'woo_issue_on_completed_gateways' => '' ) );
check( 'GW-1: empty list: cash on delivery issues at "processing" (nothing deferred)', 1 === $pr_issue( 9710020, 'cod' ) );
Settings::update( array( 'woo_issue_on_completed_gateways' => ' COD ;  bacs,,' ) );
check( 'GW-2: list with upper case, spaces and empty entries: cod and bacs wait for "completed"', 0 === $pr_issue( 9710021, 'cod' ) && 0 === $pr_issue( 9710022, 'bacs' ) && 1 === $pr_issue( 9710023, 'stripe' ) && 1 === $pr_issue( 9710024, 'bacs', 'completed' ) );
Settings::update( array( 'woo_issue_on_completed_gateways' => 'bacs' ) );
check( 'GW-3: without cod in the list cash on delivery issues at "processing"', 1 === $pr_issue( 9710025, 'cod' ) );
Settings::update( array( 'woo_issue_on_completed_gateways' => 'cod' ) );

/* ================================================================== Repeated submissions */
echo "  Repeated submissions (payment return, refund, cancellation)\n";
$pr_t3  = make_type( 10, 10, 2500 );
$pr_wc3 = woo_t_order( 9710030, array( array( $pr_t3, 2, '50.00' ) ), 'stripe' );
$pr_c3  = pr_store_api( $pr_wc3 );
$pr_wc3->status = 'processing';
// Payment return + webhook + status change: payment_complete, processing and completed all fire.
PrWoo::sync_paid_order( 9710030 );
PrWoo::sync_paid_order( 9710030 );
$pr_wc3->status = 'completed';
PrWoo::sync_paid_order( 9710030 );
check( 'DBL-4: payment_complete, processing and completed issue the tickets once (one note)', 2 === count( tickets( $pr_c3 ) ) && 1 === pr_notes( $pr_wc3, 'Tickets ausgestellt' ) );
// Refund: WooCommerce fires woocommerce_order_refunded again (double click on "Erstatten", retried request).
$pr_ref = woo_t_refund( 9710031, $pr_wc3, '25.00', array( array( 0, 1, 25 ) ) );
PrWoo::sync_refund( 9710030, 9710031 );
PrWoo::sync_refund( 9710030, 9710031 );
$pr_ref->meta = array(); // A lost REFUND_META (e.g. the save failed): the ledger key still blocks a second refund.
PrWoo::sync_refund( 9710030, 9710031 );
check( 'DBL-5: the same WooCommerce refund three times revokes one ticket and books one ledger row', 1 === count( tickets( $pr_c3, 'revoked' ) ) && ( ! PrWoo::can_record_refunds() || ( 1 === count( PassCaptain\Refunds::for_order( $pr_c3 ) ) && 2500 === (int) Orders::get( $pr_c3 )->refunded_minor ) ) );
// Cancellation twice (status "cancelled" set again, bulk action repeated).
$pr_wc4 = woo_t_order( 9710032, array( array( $pr_t3, 1, '25.00' ) ), 'stripe' );
$pr_c4  = pr_store_api( $pr_wc4 );
$pr_av  = Orders::availability( $pr_t3 );
PrWoo::sync_cancelled_order( 9710032 );
PrWoo::sync_cancelled_order( 9710032 );
PrWoo::sync_failed_order( 9710032 );
check( 'DBL-6: cancelling twice (and a late "failed") releases the hold once', 'cancelled' === Orders::get( $pr_c4 )->status && $pr_av + 1 === Orders::availability( $pr_t3 ) );
// The REST checkout with the same idempotency key while "open orders per e-mail" is at its minimum (1).
Settings::update( array( 'manual_open_orders_per_email' => 1 ) );
$GLOBALS['wpcap_test_transients'] = array();
$pr_body = array( 'email' => 'pr-dbl@example.com', 'items' => array( array( 'ticket_type_id' => $pr_t3, 'quantity' => 1 ) ), 'provider' => 'manual', 'idempotency_key' => 'pr-dbl-' . wp_generate_uuid4() );
$pr_req = new WP_REST_Request( 'POST' );
$pr_req->set_body( wp_json_encode( $pr_body ) );
$pr_r1 = PassCaptain\Rest\Controller::checkout( $pr_req );
$pr_r2 = PassCaptain\Rest\Controller::checkout( $pr_req );
$pr_d1 = $pr_r1 instanceof WP_REST_Response ? $pr_r1->get_data() : $pr_r1;
$pr_d2 = $pr_r2 instanceof WP_REST_Response ? $pr_r2->get_data() : $pr_r2;
check( 'DBL-7: a resubmitted REST checkout (same key) returns the same order, not "too many open orders" (regression)', is_array( $pr_d1 ) && is_array( $pr_d2 ) && isset( $pr_d1['reference'] ) && $pr_d1['reference'] === ( $pr_d2['reference'] ?? null ) && $pr_d1['total_minor'] === $pr_d2['total_minor'] );
$pr_body['idempotency_key'] = 'pr-dbl-' . wp_generate_uuid4();
$pr_req3 = new WP_REST_Request( 'POST' );
$pr_req3->set_body( wp_json_encode( $pr_body ) );
$pr_r3 = PassCaptain\Rest\Controller::checkout( $pr_req3 );
check( 'DBL-7: a new attempt (other key) of the same e-mail is still refused by the limit', is_wp_error( $pr_r3 ) && 'wpcap_manual_open_orders' === $pr_r3->get_error_code() );
$pr_open = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$p}wpcap_orders WHERE customer_email=%s AND status='pending_payment'", 'pr-dbl@example.com' ) );
check( 'DBL-7: only one open order exists for the e-mail', 1 === count( $pr_open ) );
foreach ( $pr_open as $pr_oid ) { Orders::cancel_order( (int) $pr_oid, 'test' ); }
Settings::forget( array( 'manual_open_orders_per_email' ) );

/* ================================================================== HPOS */
echo "  HPOS order storage\n";
// HPOS: orders are no posts (get_post_type() is false for the order id); only the woocommerce_* hooks fire.
$pr_t5  = make_type( 3, 10 );
$pr_wc5 = woo_t_order( 9710040, array( array( $pr_t5, 2, '50.00' ) ), 'stripe' );
$pr_c5  = pr_store_api( $pr_wc5 );
PrWoo::sync_trashed_post( 9710040 );
check( 'HPOS-1: wp_trash_post for an id that is no shop_order post changes nothing', 'pending_payment' === Orders::get( $pr_c5 )->status );
PrWoo::sync_trashed_order( 9710040 );
check( 'HPOS-1: woocommerce_trash_order releases the hold', 'cancelled' === Orders::get( $pr_c5 )->status && 3 === Orders::availability( $pr_t5 ) );
PrWoo::sync_untrashed_order( 9710040 );
$pr_c5b = absint( $pr_wc5->get_meta( PrWoo::ORDER_META ) );
check( 'HPOS-1: woocommerce_untrash_order reserves again', $pr_c5b && $pr_c5b !== $pr_c5 && 1 === Orders::availability( $pr_t5 ) );
// Block checkout drafts ("checkout-draft") that WooCommerce deletes after a day release their hold.
$pr_wc5->status = 'checkout-draft';
PrWoo::sync_deleted_order( 9710040 );
check( 'HPOS-2: a deleted checkout draft releases the hold', 'cancelled' === Orders::get( $pr_c5b )->status && 3 === Orders::availability( $pr_t5 ) );
// Posts storage with HPOS sync (compatibility mode): wp_trash_post and woocommerce_trash_order both fire.
$pr_wc6 = woo_t_order( 9710041, array( array( $pr_t5, 1, '25.00' ) ), 'stripe' );
$pr_c6  = pr_store_api( $pr_wc6 );
$pr_wc6->status = 'processing';
PrWoo::sync_paid_order( 9710041 );
$GLOBALS['y6_post_types'][9710041] = 'shop_order';
$pr_audit = static fn( $core ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='woocommerce_paid_order_removed' AND object_id=%d", $core ) );
PrWoo::sync_trashed_post( 9710041 );
PrWoo::sync_trashed_order( 9710041 );
check( 'HPOS-3: trashing a paid order fires both hooks: one note and one audit entry (regression)', 1 === pr_notes( $pr_wc6, 'Papierkorb' ) && 1 === $pr_audit( $pr_c6 ) && 1 === count( tickets( $pr_c6, 'valid' ) ) );
PrWoo::sync_deleted_post( 9710041 );
PrWoo::sync_deleted_order( 9710041 );
check( 'HPOS-3: deleting it afterwards is recorded once more (a different action), tickets stay valid', 2 === $pr_audit( $pr_c6 ) && 1 === count( tickets( $pr_c6, 'valid' ) ) );
unset( $GLOBALS['y6_post_types'][9710041] );

/* ================================================================== Backward compatibility (1.4.0) */
echo "  Backward compatibility with 1.4.0\n";
// Settings as 1.4.0 stored them: flat core keys (partly strings from the form), groups with the 1.4.0
// sub keys only, no keys added since (woo_*, max_line_quantity, …).
$pr_v140 = array(
	'hold_minutes' => '15', 'manual_hold_hours' => 72, 'enabled_providers' => array( 'manual' ), 'manual_instructions' => '',
	'bank_recipient' => 'Testverein', 'bank_iban' => 'AT611904300234573201', 'bank_bic' => '', 'stripe_mode' => 'test', 'paypal_mode' => 'sandbox',
	'terms_text' => '', 'consumer_info_text' => '', 'require_terms' => 0, 'refund_approval_threshold' => 0, 'require_2fa_for_refunds' => 0,
	'attendee_retention_days' => 0, 'attendee_edit_hours' => 0, 'seller_name' => 'Testverein', 'seller_address' => "Teststraße 1\n1010 Wien",
	'seller_vat_id' => '', 'seller_tax_number' => '12/345/67890', 'seller_country' => 'AT', 'invoice_prefix' => 'WPC', 'billing_required_threshold_minor' => 25000,
	'credit_note_prefix' => 'GS', 'auto_invoice' => 0, 'voucher_default_purpose' => 'multi', 'delete_data_on_uninstall' => 0, 'scanner_show_attendee' => 0,
	'device_max_hours' => 24, 'admission_day_cutoff_hour' => 0, 'auto_refund_cancelled' => 0,
	'admission' => array( 'offline_max_age_hours' => 12 ), 'boxoffice_receipt_prefix' => 'BON', 'boxoffice_receipt_footer' => '',
	'calendar' => array( 'checkout_url' => '', 'attach_ics' => 1 ), 'partners' => array( 'settlement_prefix' => 'PA', 'self_billing_prefix' => 'GU', 'rate_limit' => 120 ),
	'sms' => array( 'provider' => '', 'default_country_code' => '+49', 'allowed_prefixes' => '+43,+49,+41', 'twilio_from' => '', 'http_endpoint' => '', 'http_auth_header' => 'Authorization', 'http_content_type' => 'json' ),
	'webhooks' => array( 'retention_days' => 30 ), 'print_attach_invoice_pdf' => 0,
);
update_option( Settings::OPTION, $pr_v140 );
Settings::flush();
check( 'BC-1: 1.4.0 values load unchanged (string "15" read as 15 minutes)', 15 === absint( Settings::get( 'hold_minutes' ) ) && 0 === (int) Settings::get( 'attendee_edit_hours' ) && array( 'manual' ) === Settings::get( 'enabled_providers' ) && 'AT' === Settings::get( 'seller_country' ) );
check( 'BC-1: settings added after 1.4.0 default to the 1.4.0 behaviour (WooCommerce hold automatic, cod at completed, attendee fields only when needed)', 0 === (int) Settings::get( 'woo_hold_minutes' ) && 'cod' === Settings::get( 'woo_issue_on_completed_gateways' ) && 'fields' === Settings::get( 'woo_collect_attendees' ) && 100 === (int) Settings::get( 'max_line_quantity' ) );
check( 'BC-1: group settings without the sub keys added since read their defaults', 1 === (int) ( ( (array) Settings::get( 'calendar' ) )['first_weekday'] ?? 1 ) && PassCaptain\Sms\Verification::required() && 'EUR' === PassCaptain\Sms\Costs::currency() );
// Every value 1.4.0 accepted at its limits is still accepted by the register (re-saving the page after the update never fails).
$pr_limits = array( 'hold_minutes' => array( 1, 120 ), 'manual_hold_hours' => array( 1, 720 ), 'device_max_hours' => array( 1, 720 ), 'admission_day_cutoff_hour' => array( 0, 12 ), 'attendee_retention_days' => array( 0, 3650 ), 'attendee_edit_hours' => array( 0, 720 ) );
$pr_narrowed = array();
foreach ( $pr_limits as $pr_key => $pr_range ) {
	foreach ( $pr_range as $pr_value ) {
		if ( null !== SettingsSchema::get( $pr_key ) && is_wp_error( SettingsSchema::validate( $pr_key, $pr_value ) ) ) { $pr_narrowed[] = "$pr_key=$pr_value"; }
	}
}
check( 'BC-2: the 1.4.0 limits (min/max) of the numeric settings are still valid' . ( $pr_narrowed ? ' – narrowed: ' . implode( ', ', $pr_narrowed ) : '' ), array() === $pr_narrowed );
$GLOBALS['wpcap_test_transients'] = array();
$pr_bc = Orders::create( array( 'email' => 'pr-bc@example.com', 'items' => array( array( 'ticket_type_id' => make_type( 5, 10 ), 'quantity' => 1 ) ), 'idempotency_key' => 'pr-bc-' . wp_generate_uuid4() ) );
check( 'BC-3: a checkout with the 1.4.0 settings holds for the stored 15 minutes', is_array( $pr_bc ) && 15 === (int) $pr_bc['hold_minutes'] && 15 === pr_hold_left( (int) $pr_bc['order_id'] ) );
if ( is_array( $pr_bc ) ) { Orders::cancel_order( (int) $pr_bc['order_id'], 'test' ); }
check( 'BC-3: the WooCommerce hold with 1.4.0 settings equals the 1.4.0 formula max(10, "hold stock")', 60 === $pr_hold( 9710050 ) );
// A WooCommerce order reserved by 1.4.0 (only _wpcap_core_order_id and _wpcap_checkout_attempt, no
// allocation snapshot, no provider reference) and paid after the update.
$pr_t7  = make_type( 5, 10, 2500 );
$pr_wc7 = woo_t_order( 9710060, array( array( $pr_t7, 2, '50.00' ) ), 'stripe' );
$GLOBALS['wpcap_test_transients'] = array();
$pr_old = Orders::create( array( 'email' => 'buyer@example.com', 'items' => array( array( 'ticket_type_id' => $pr_t7, 'quantity' => 2 ) ), 'idempotency_key' => '9710060-1' ), array( 'external' => true, 'currency' => 'EUR', 'hold_minutes' => 60, 'source' => 'woocommerce', 'key_namespace' => 'woocommerce' ) );
$pr_wc7->meta = array( PrWoo::ORDER_META => (int) $pr_old['order_id'], PrWoo::ATTEMPT_META => 1 );
check( 'BC-4: the 1.4.0 order link is recognised (same idempotency key derivation)', array( (int) $pr_old['order_id'] ) === PrWoo::core_order_ids( $pr_wc7 ) );
$pr_wc7->status = 'processing';
PrWoo::sync_paid_order( 9710060 );
PrWoo::sync_paid_order( 9710060 );
check( 'BC-4: paid after the update: tickets issued once for the 1.4.0 order, no second hold', 2 === count( tickets( (int) $pr_old['order_id'], 'valid' ) ) && 3 === Orders::availability( $pr_t7 ) && (int) $pr_old['order_id'] === absint( $pr_wc7->get_meta( PrWoo::ORDER_META ) ) );
$pr_ref7 = woo_t_refund( 9710061, $pr_wc7, '25.00', array( array( 0, 1, 25 ) ) );
PrWoo::sync_refund( 9710060, 9710061 );
$pr_ref_old = woo_t_refund( 9710062, $pr_wc7, '25.00', array( array( 0, 1, 25 ) ) );
$pr_ref_old->meta[ PrWoo::REFUND_META ] = 1; // Already mirrored by 1.4.0 (flag value 1).
PrWoo::sync_refund( 9710060, 9710062 );
check( 'BC-5: refunds of the 1.4.0 order: a new refund is mirrored, one flagged by 1.4.0 is not booked again', 1 === count( tickets( (int) $pr_old['order_id'], 'revoked' ) ) && 1 === count( tickets( (int) $pr_old['order_id'], 'valid' ) ) );
// A stored option that is no array (e.g. emptied by hand) falls back to the defaults.
update_option( Settings::OPTION, '' );
Settings::flush();
check( 'BC-6: an empty/non-array option reads the defaults', 10 === (int) Settings::get( 'hold_minutes' ) && 'cod' === Settings::get( 'woo_issue_on_completed_gateways' ) );

// Restore.
update_option( Settings::OPTION, $pr_saved );
if ( null === $pr_hold_wc ) { unset( $GLOBALS['wpcap_test_options']['woocommerce_hold_stock_minutes'] ); } else { update_option( 'woocommerce_hold_stock_minutes', $pr_hold_wc ); }
Settings::flush();
