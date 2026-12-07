<?php
/**
 * Invoice read API (Api\Invoices::get(), wpcap_get_invoice()), additive fields:
 *  - PASS-INV-15 / E-15: an invoice over two dates has no invoice-level service_date, but its period and the
 *    date per line; correction lines carry the period of the invoice lines with the same VAT rate.
 *  - swiss_qr (owner decision 07.12.2026): the structured Swiss QR-bill payment data of the invoice
 *    (SwissQrBill::for_invoice(), filter wpcap_swiss_qr_bill_data), null without a QR-bill.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once WPCAP_PATH . 'src/functions.php';

use PassCaptain\Api\Invoices as InvoiceApi;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Settings;

global $wpdb;
$p = $wpdb->prefix;
$e8i_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$GLOBALS['wpcap_test_user_id'] = 1;
$e8i_keys = array( 'swiss_qr_bill', 'swiss_qr_iban', 'bank_iban', 'bank_recipient', 'seller_country', 'seller_address', 'seller_name', 'enabled_providers', 'refund_approval_threshold', 'invoice_service_date_fallback' );
$e8i_saved = array();
foreach ( $e8i_keys as $k ) { $e8i_saved[ $k ] = Settings::get( $k ); }
Settings::update( array( 'refund_approval_threshold' => 0, 'invoice_service_date_fallback' => 'none' ) );

/** Local Y-m-d of an occurrence start. */
function e8i_day( $type_id ) {
	global $wpdb;
	$o = $wpdb->get_row( $wpdb->prepare( "SELECT o.starts_at,o.timezone FROM {$wpdb->prefix}wpcap_occurrences o INNER JOIN {$wpdb->prefix}wpcap_ticket_types tt ON tt.occurrence_id=o.occurrence_id WHERE tt.ticket_type_id=%d", $type_id ) );
	return wp_date( 'Y-m-d', strtotime( $o->starts_at . ' UTC' ), new DateTimeZone( $o->timezone ?: 'UTC' ) );
}

echo "PASS-INV-15: two dates on one invoice, service dates of correction lines\n";
$e8i_a = make_type( 20, 10, 2380 );
$e8i_b = make_type( 20, 10, 1070 );
$wpdb->query( "UPDATE {$p}wpcap_ticket_types SET tax_rate_bp=1900 WHERE ticket_type_id=$e8i_a" );
$wpdb->query( "UPDATE {$p}wpcap_ticket_types SET tax_rate_bp=700 WHERE ticket_type_id=$e8i_b" );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences SET starts_at=%s,ends_at=NULL WHERE occurrence_id=(SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d)", gmdate( 'Y-m-d 12:00:00', time() + 20 * 86400 ), $e8i_b ) );
wpcap_test_reset_transients();
$e8i_order = Orders::create( array( 'email' => 'e8i@example.com', 'items' => array( array( 'ticket_type_id' => $e8i_a, 'quantity' => 1 ), array( 'ticket_type_id' => $e8i_b, 'quantity' => 1 ) ), 'idempotency_key' => 'e8i-' . uniqid() ) );
Orders::confirm_manual_payment( $e8i_order['order_id'] );
$e8i_inv = Invoices::issue_for_order( $e8i_order['order_id'] );
$e8i_doc = is_wp_error( $e8i_inv ) ? null : InvoiceApi::get( $e8i_inv['invoice_id'] );
$e8i_day_a = e8i_day( $e8i_a );
$e8i_day_b = e8i_day( $e8i_b );
$e8i_line = static function ( array $doc, $rate ) { foreach ( $doc['lines'] as $l ) { if ( (float) $rate === (float) $l['vat_rate'] ) { return $l; } } return array(); };
check( 'PASS-INV-15: two dates – no invoice-level service_date, the period spans both, each line has its own date', $e8i_doc && $e8i_day_a !== $e8i_day_b && '' === $e8i_doc['service_date'] && array( 'start' => min( $e8i_day_a, $e8i_day_b ), 'end' => max( $e8i_day_a, $e8i_day_b ) ) === $e8i_doc['service_period'] && $e8i_day_a === ( $e8i_line( $e8i_doc, 19 )['service_date'] ?? '' ) && $e8i_day_b === ( $e8i_line( $e8i_doc, 7 )['service_date'] ?? '' ) );
$e8i_ticket_b = 0;
foreach ( Orders::tickets_for_order( $e8i_order['order_id'] ) as $t ) { if ( (int) $t->ticket_type_id === $e8i_b ) { $e8i_ticket_b = (int) $t->ticket_id; } }
$e8i_refund = PassCaptain\Refunds::request( $e8i_order['order_id'], array( $e8i_ticket_b ), 'E8I', 'e8i-ref-' . uniqid() );
if ( ! is_wp_error( $e8i_refund ) && ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_credit_notes WHERE refund_id=%d", (int) $e8i_refund['refund_id'] ) ) ) { Invoices::credit_note_for_refund( (int) $e8i_refund['refund_id'] ); }
$e8i_corr_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT credit_note_id FROM {$p}wpcap_credit_notes WHERE refund_id=%d", is_wp_error( $e8i_refund ) ? 0 : (int) $e8i_refund['refund_id'] ) );
$e8i_corr = InvoiceApi::get( $e8i_corr_id, 'correction' );
check( 'PASS-INV-15: correction line (7 %) carries the date of the 7 % invoice line, the document keeps the invoice period', $e8i_corr && 1 === count( $e8i_corr['lines'] ) && 7.0 === $e8i_corr['lines'][0]['vat_rate'] && $e8i_day_b === $e8i_corr['lines'][0]['service_date'] && $e8i_day_b === $e8i_corr['lines'][0]['service_date_end'] && $e8i_doc['service_period'] === $e8i_corr['service_period'] );
check( 'PASS-INV-15: wpcap_get_invoice() returns the same document', InvoiceApi::get( $e8i_inv['invoice_id'] ) === wpcap_get_invoice( $e8i_inv['invoice_id'] ) && $e8i_corr === wpcap_get_invoice( $e8i_corr_id, 'correction' ) );

echo "Invoice read API: swiss_qr (Swiss QR-bill payment data)\n";
check( 'swiss_qr: key present and null without a QR-bill (setting off)', array_key_exists( 'swiss_qr', $e8i_doc ) && null === $e8i_doc['swiss_qr'] && ! array_key_exists( 'swiss_qr', $e8i_corr ) );
Settings::update( array( 'enabled_providers' => array( 'manual' ), 'swiss_qr_bill' => 1, 'swiss_qr_iban' => '', 'bank_iban' => 'CH9300762011623852957', 'bank_recipient' => 'Theater Muster AG', 'seller_country' => 'CH', 'seller_name' => 'Theater Muster AG', 'seller_address' => "Bahnhofstrasse 12a\n8001 Zürich" ) );
PassCaptain\Payments\Registry::reset();
$e8i_chf = make_type( 20, 10, 4500 );
$wpdb->query( "UPDATE {$p}wpcap_ticket_types SET currency='CHF',tax_rate_bp=810 WHERE ticket_type_id=$e8i_chf" );
wpcap_test_reset_transients();
$e8i_qr_order = Orders::create( array( 'email' => 'e8i-qr@example.com', 'items' => array( array( 'ticket_type_id' => $e8i_chf, 'quantity' => 1 ) ), 'idempotency_key' => 'e8i-qr-' . uniqid(), 'payment_provider' => 'manual' ) );
$e8i_qr_oid = is_wp_error( $e8i_qr_order ) ? 0 : (int) $e8i_qr_order['order_id'];
// An invoice for the order that waits for the transfer (as with an invoice before payment).
$e8i_qr_inv = $e8i_qr_oid ? Invoices::issue_for_order( $e8i_qr_oid ) : null;
if ( is_wp_error( $e8i_qr_inv ) || ! $e8i_qr_inv ) {
	// Invoices are issued after payment by default: issue for the paid order, then put it back to "waiting for the transfer".
	Orders::confirm_manual_payment( $e8i_qr_oid );
	$e8i_qr_inv = Invoices::issue_for_order( $e8i_qr_oid );
	$wpdb->update( "{$p}wpcap_orders", array( 'payment_status' => 'pending', 'status' => 'pending_payment' ), array( 'order_id' => $e8i_qr_oid ) );
}
$e8i_qr_id = is_wp_error( $e8i_qr_inv ) ? 0 : (int) $e8i_qr_inv['invoice_id'];
$e8i_qr_doc = InvoiceApi::get( $e8i_qr_id );
$e8i_qr = $e8i_qr_doc['swiss_qr'] ?? null;
$e8i_bill = PassCaptain\Payments\SwissQrBill::for_invoice( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_invoices WHERE invoice_id=%d", $e8i_qr_id ) ), PassCaptain\Invoices::seller() );
check( 'swiss_qr: CH seller, CHF invoice waiting for a bank transfer → structured payment data with the documented keys', is_array( $e8i_qr ) && array( 'iban', 'reference_type', 'reference', 'amount_minor', 'currency', 'creditor', 'debtor', 'additional_information', 'payable' ) === array_keys( $e8i_qr ) && true === $e8i_qr['payable'] && array( 'name', 'street', 'building_number', 'postal_code', 'city', 'country' ) === array_keys( (array) $e8i_qr['creditor'] ) );
check( 'swiss_qr: values are those of the payment part (SwissQrBill::for_invoice())', is_array( $e8i_qr ) && is_array( $e8i_bill ) && 'CH9300762011623852957' === $e8i_qr['iban'] && 'SCOR' === $e8i_qr['reference_type'] && $e8i_bill['reference'] === $e8i_qr['reference'] && 4500 === $e8i_qr['amount_minor'] && 'CHF' === $e8i_qr['currency'] && 'Theater Muster AG' === $e8i_qr['creditor']['name'] && 'Bahnhofstrasse' === $e8i_qr['creditor']['street'] && '12a' === $e8i_qr['creditor']['building_number'] && '8001' === $e8i_qr['creditor']['postal_code'] && 'Zürich' === $e8i_qr['creditor']['city'] && 'CH' === $e8i_qr['creditor']['country'] && $e8i_bill['message'] === $e8i_qr['additional_information'] && false !== strpos( $e8i_qr['additional_information'], (string) $e8i_qr_doc['number'] ) );
Settings::update( array( 'swiss_qr_iban' => 'CH4431999123000889012' ) );
$e8i_qrr = InvoiceApi::get( $e8i_qr_id )['swiss_qr'] ?? null;
check( 'swiss_qr: with a QR-IBAN the QR reference (QRR) of the invoice id', is_array( $e8i_qrr ) && 'QRR' === $e8i_qrr['reference_type'] && PassCaptain\Payments\SwissQrBill::qr_reference( (string) $e8i_qr_id ) === $e8i_qrr['reference'] && 'CH4431999123000889012' === $e8i_qrr['iban'] );
add_filter( 'wpcap_swiss_qr_bill_data', $e8i_filter = static function ( $data ) { $data['message'] = 'Gefiltert'; return $data; } );
$e8i_filtered = InvoiceApi::get( $e8i_qr_id )['swiss_qr'] ?? null;
remove_filter( 'wpcap_swiss_qr_bill_data', $e8i_filter );
add_filter( 'wpcap_swiss_qr_bill_data', $e8i_hide = static function () { return null; } );
$e8i_hidden = InvoiceApi::get( $e8i_qr_id );
remove_filter( 'wpcap_swiss_qr_bill_data', $e8i_hide );
check( 'swiss_qr: the filter wpcap_swiss_qr_bill_data applies (changed data, or null when it hides the QR-bill)', 'Gefiltert' === ( $e8i_filtered['additional_information'] ?? '' ) && is_array( $e8i_hidden ) && null === $e8i_hidden['swiss_qr'] );
Settings::update( array( 'swiss_qr_bill' => 0 ) );
$e8i_off = InvoiceApi::get( $e8i_qr_id );
check( 'swiss_qr: null when the QR-bill setting is off', is_array( $e8i_off ) && array_key_exists( 'swiss_qr', $e8i_off ) && null === $e8i_off['swiss_qr'] );
Settings::update( array( 'swiss_qr_bill' => 1 ) );
$wpdb->update( "{$p}wpcap_orders", array( 'payment_status' => 'paid', 'status' => 'complete' ), array( 'order_id' => $e8i_qr_oid ) );
$e8i_paid = InvoiceApi::get( $e8i_qr_id );
$wpdb->update( "{$p}wpcap_orders", array( 'payment_status' => 'pending', 'status' => 'pending_payment' ), array( 'order_id' => $e8i_qr_oid ) );
$e8i_open = InvoiceApi::get( $e8i_qr_id );
$wpdb->update( "{$p}wpcap_orders", array( 'payment_status' => 'paid', 'status' => 'complete' ), array( 'order_id' => $e8i_qr_oid ) );
$e8i_strip = static function ( $qr ) { unset( $qr['payable'] ); return $qr; };
check( 'swiss_qr: after payment the same payment data with payable false (independent of the fetch time)', is_array( $e8i_paid['swiss_qr'] ?? null ) && false === $e8i_paid['swiss_qr']['payable'] && is_array( $e8i_open['swiss_qr'] ?? null ) && true === $e8i_open['swiss_qr']['payable'] && $e8i_strip( $e8i_open['swiss_qr'] ) === $e8i_strip( $e8i_paid['swiss_qr'] ) );
$e8i_inv_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_invoices WHERE invoice_id=%d", $e8i_qr_id ) );
check( 'swiss_qr: the printed invoice keeps showing the QR part only while payable', null === PassCaptain\Payments\SwissQrBill::for_invoice( $e8i_inv_row, PassCaptain\Invoices::seller() ) && false === strpos( (string) Invoices::render_html( $e8i_qr_id ), 'Zahlteil' ) );

Settings::update( $e8i_saved );
PassCaptain\Payments\Registry::reset();
$GLOBALS['wpcap_test_user_id'] = $e8i_user;
