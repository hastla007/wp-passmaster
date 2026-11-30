<?php
/**
 * P2-05 (owner decision 30.11.2026, "Eigener Stornobeleg"): a reversed correction (refund failed at the
 * provider after booking) is reported by the document API as status "reversed" with reversal_number and
 * reversed_at; the reversal is a document of its own (type correction_reversal, number from the correction
 * range, positive lines, references to correction and invoice), announced once through
 * wp_pass_captain_invoice_created_v1, shown in print view and PDF, booked in the accounting export, and
 * the correction range stays gap-free. The former void path creates the same document; without the
 * reversal columns (deferred upgrade) the former "voided" marking still works.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

use PassCaptain\Api\Invoices as P205Api;
use PassCaptain\DocumentNumbers;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Printing\InvoicePdf;
use PassCaptain\Refunds;
use PassCaptain\Sales\TaxProfiles;
use PassCaptain\Settings;

require_once WPCAP_PATH . 'src/functions.php';

echo "P2-05: own reversal document for reversed corrections\n";
global $wpdb;
$p = $wpdb->prefix;
$p205_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0 ) );

// One occurrence with 23,80 at 19 % and 10,70 at 7 %.
$p205_t19 = make_type( 100, 10, 2380 );
$wpdb->update( $p . 'wpcap_ticket_types', array( 'tax_rate_bp' => 1900 ), array( 'ticket_type_id' => $p205_t19 ) );
$p205_occ = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $p205_t19 ) );
$wpdb->insert( $p . 'wpcap_ticket_types', array( 'occurrence_id' => $p205_occ, 'name' => 'Ermäßigt', 'price_minor' => 1070, 'currency' => 'EUR', 'capacity' => 100, 'max_per_order' => 10, 'tax_rate_bp' => 700, 'status' => 'active' ) );
$p205_t7 = (int) $wpdb->insert_id;
TaxProfiles::set_event_country( (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $p205_occ ) ), 'LU' );

/** Paid, invoiced order (2 × 19 %, 1 × 7 %), fully refunded with a correction; returns [order_id, invoice row, refund_id, credit note row]. */
function p205_corrected_order() {
	global $wpdb, $p205_t19, $p205_t7;
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => 'p205-' . uniqid() . '@example.com', 'items' => array( array( 'ticket_type_id' => $p205_t19, 'quantity' => 2 ), array( 'ticket_type_id' => $p205_t7, 'quantity' => 1 ) ), 'idempotency_key' => 'p205-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $order ) ) { return array( 0, null, 0, null ); }
	Orders::confirm_manual_payment( $order['order_id'] );
	$invoice = Invoices::issue_for_order( $order['order_id'] );
	$tickets = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d ORDER BY ticket_id", $order['order_id'] ) ) );
	$refund = Refunds::request( $order['order_id'], $tickets, 'P2-05', 'p205-' . wp_generate_uuid4() );
	$refund_id = is_array( $refund ) ? (int) $refund['refund_id'] : 0;
	$credit = $refund_id ? Invoices::credit_note_for_refund( $refund_id ) : null;
	return array( (int) $order['order_id'], is_array( $invoice ) ? $invoice : null, $refund_id, is_array( $credit ) ? $credit : null );
}

$p205_created = array();
$p205_on_created = static function ( $id, $type, $context ) use ( &$p205_created ) { $p205_created[] = array( $id, $type, $context ); };
add_action( 'wp_pass_captain_invoice_created_v1', $p205_on_created, 10, 3 );
$p205_reversal_hooks = static function () use ( &$p205_created ) { return array_values( array_filter( $p205_created, static fn( $c ) => 'correction_reversal' === $c[1] ) ); };

// (1) Reversal through Invoices::reverse_credit_note() (the A348 path of Refunds::reverse()).
list( $p205_o1, $p205_i1, $p205_r1, $p205_c1 ) = p205_corrected_order();
$p205_cid = $p205_c1 ? (int) $p205_c1['credit_note_id'] : 0;
$p205_before = P205Api::get( $p205_cid, 'correction' );
check( 'P2-05: a correction that is not reversed reports status issued and empty reversal fields', is_array( $p205_before ) && 'issued' === $p205_before['status'] && '' === $p205_before['reversal_number'] && '' === $p205_before['reversed_at'] && null === P205Api::get( $p205_cid, 'correction_reversal' ) && 2 === count( $p205_before['lines'] ) );
check( 'P2-05: correction_reversal is a known document type', in_array( 'correction_reversal', P205Api::TYPES, true ) );
$p205_rev = Invoices::reverse_credit_note( $p205_r1 );
$p205_again = Invoices::reverse_credit_note( $p205_r1 );
$p205_hooks = $p205_reversal_hooks();
check( 'P2-05: reversal gets its own number, idempotent', is_array( $p205_rev ) && '' !== (string) $p205_rev['reversal_number'] && $p205_rev['reversal_number'] !== $p205_rev['credit_note_number'] && is_array( $p205_again ) && $p205_again['reversal_number'] === $p205_rev['reversal_number'] );
check(
	'P2-05: wp_pass_captain_invoice_created_v1 fires exactly once with "correction_reversal" and context',
	1 === count( $p205_hooks ) && $p205_cid === $p205_hooks[0][0] && is_array( $p205_rev )
	&& (string) $p205_rev['reversal_number'] === $p205_hooks[0][2]['number'] && $p205_r1 === $p205_hooks[0][2]['refund_id'] && $p205_o1 === $p205_hooks[0][2]['order_id']
	&& (int) $p205_i1['invoice_id'] === $p205_hooks[0][2]['invoice_id'] && $p205_cid === $p205_hooks[0][2]['correction_id'] && (string) $p205_c1['credit_note_number'] === $p205_hooks[0][2]['correction_number']
);
$p205_corr = P205Api::get( $p205_cid, 'correction' );
check( 'P2-05: the reversed correction reports status "reversed", reversal_number and reversed_at (ISO 8601)', is_array( $p205_corr ) && P205Api::STATUS_REVERSED === $p205_corr['status'] && 'reversed' === $p205_corr['status'] && is_array( $p205_rev ) && (string) $p205_rev['reversal_number'] === $p205_corr['reversal_number'] && preg_match( '/^\d{4}-\d{2}-\d{2}T/', $p205_corr['reversed_at'] ) );
check( 'P2-05: the correction itself keeps number, date and negative amounts', is_array( $p205_corr ) && $p205_before['number'] === $p205_corr['number'] && $p205_before['totals'] === $p205_corr['totals'] && $p205_before['lines'] === $p205_corr['lines'] && $p205_corr['totals']['gross_minor'] < 0 );
$p205_doc = P205Api::get( $p205_cid, 'correction_reversal' );
check( 'P2-05: reversal document: own type, number, date, status issued', is_array( $p205_doc ) && 'correction_reversal' === $p205_doc['type'] && $p205_cid === $p205_doc['id'] && $p205_corr['reversal_number'] === $p205_doc['number'] && 1 === $p205_doc['version'] && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $p205_doc['date'] ) && 'issued' === $p205_doc['status'] );
$p205_neg = static function ( array $lines ) { return array_map( static fn( $l ) => array( $l['vat_rate'], -$l['net_minor'], -$l['vat_minor'], -$l['gross_minor'] ), $lines ); };
$p205_pos = static function ( array $lines ) { return array_map( static fn( $l ) => array( $l['vat_rate'], $l['net_minor'], $l['vat_minor'], $l['gross_minor'] ), $lines ); };
check( 'P2-05: reversal lines are the correction lines with the opposite sign (positive)', is_array( $p205_doc ) && $p205_neg( $p205_corr['lines'] ) === $p205_pos( $p205_doc['lines'] ) && 2 === count( $p205_doc['lines'] ) && min( array_column( $p205_doc['lines'], 'gross_minor' ) ) > 0 );
check(
	'P2-05: reversal lines, VAT breakdown and totals add up (= -correction)',
	is_array( $p205_doc ) && 5830 === $p205_doc['totals']['gross_minor'] && -$p205_corr['totals']['gross_minor'] === $p205_doc['totals']['gross_minor'] && -$p205_corr['totals']['vat_minor'] === $p205_doc['totals']['vat_minor']
	&& $p205_doc['totals']['gross_minor'] === array_sum( array_column( $p205_doc['lines'], 'gross_minor' ) ) && $p205_doc['totals']['vat_minor'] === array_sum( array_column( $p205_doc['lines'], 'vat_minor' ) )
	&& $p205_doc['totals']['net_minor'] === array_sum( array_column( $p205_doc['vat_breakdown'], 'net_minor' ) ) && $p205_doc['totals']['net_minor'] + $p205_doc['totals']['vat_minor'] === $p205_doc['totals']['gross_minor']
);
check(
	'P2-05: reversal references the correction and the invoice',
	is_array( $p205_doc ) && $p205_cid === $p205_doc['references']['correction_id'] && (string) $p205_c1['credit_note_number'] === $p205_doc['references']['correction_number'] && $p205_corr['date'] === $p205_doc['references']['correction_date']
	&& (int) $p205_i1['invoice_id'] === $p205_doc['references']['invoice_id'] && (string) $p205_i1['invoice_number'] === $p205_doc['references']['invoice_number'] && $p205_r1 === $p205_doc['references']['refund_id'] && 'provider_refund_failed' === $p205_doc['references']['reversal_reason']
	&& $p205_corr['buyer'] === $p205_doc['buyer'] && $p205_corr['seller'] === $p205_doc['seller'] && false !== strpos( $p205_doc['lines'][0]['description'], (string) $p205_c1['credit_note_number'] )
);
check( 'P2-05: the invoice lists the reversal document; wpcap_get_invoice() reads the new type', in_array( $p205_cid, P205Api::get( (int) $p205_i1['invoice_id'] )['correction_reversals'], true ) && $p205_doc === wpcap_get_invoice( $p205_cid, 'correction_reversal' ) );

// Gap-free: correction, reversal and the next correction take consecutive numbers of the correction range.
list( , , , $p205_c2 ) = p205_corrected_order();
$p205_nums = array( (string) $p205_c1['credit_note_number'], is_array( $p205_rev ) ? (string) $p205_rev['reversal_number'] : '', $p205_c2 ? (string) $p205_c2['credit_note_number'] : '' );
$p205_parsed = array_map( array( DocumentNumbers::class, 'parse' ), $p205_nums );
check( 'P2-05: reversal number comes from the correction range, consecutive with the next correction', ! in_array( null, $p205_parsed, true ) && $p205_parsed[0]['range'] === $p205_parsed[1]['range'] && $p205_parsed[1]['range'] === $p205_parsed[2]['range'] && $p205_parsed[1]['number'] > $p205_parsed[0]['number'] && $p205_parsed[2]['number'] === $p205_parsed[1]['number'] + 1 );
$p205_year = gmdate( 'Y' );
$p205_missing = array_merge( array(), ...array_values( Invoices::document_gaps( $p205_year . '-01-01', $p205_year . '-12-31' ) ) );
check( 'P2-05: the gap check counts reversal numbers (the range has no gap at the reversal)', ! in_array( $p205_nums[1], $p205_missing, true ) && array() === Invoices::number_gaps( array( $p205_nums[1], $p205_nums[2] ) ) );

// Print view and PDF.
$p205_html = Invoices::render_html( (int) $p205_i1['invoice_id'] );
check( 'P2-05: print view shows the reversal document (number, reference, positive amount)', false !== strpos( $p205_html, 'Stornobeleg ' . $p205_nums[1] ) && false !== strpos( $p205_html, 'Storno der Rechnungskorrektur ' . $p205_nums[0] ) && false !== strpos( $p205_html, 'Stornobetrag' ) && false !== strpos( $p205_html, 'Storniert durch Beleg ' . $p205_nums[1] ) );
$p205_pdf = InvoicePdf::render( (int) $p205_i1['invoice_id'], $p205_cid );
check( 'P2-05: the PDF of the correction carries the reversal page', is_string( $p205_pdf ) && 0 === strpos( $p205_pdf, '%PDF' ) && substr_count( $p205_pdf, '/Type /Page' ) - substr_count( $p205_pdf, '/Type /Pages' ) >= 2 );

// Accounting export and DATEV: the reversal is booked positive under its own number, referencing the correction.
$p205_rows = Invoices::export_rows( gmdate( 'Y-m-d', time() - 86400 ), gmdate( 'Y-m-d', time() + 86400 ) );
$p205_rev_rows = array_values( array_filter( $p205_rows, static fn( $r ) => (string) $r[1] === $p205_nums[1] ) );
check( 'P2-05: export lists the reversal per rate, positive, referencing the correction, summing to the document', 2 === count( $p205_rev_rows ) && $p205_nums[0] === (string) $p205_rev_rows[0][4] && 5830 === array_sum( array_map( static fn( $r ) => Invoices::decimal_to_minor( $r[10], 'EUR' ), $p205_rev_rows ) ) );
$p205_datev = array_values( array_filter( Invoices::datev_rows( gmdate( 'Y-m-d', time() - 86400 ), gmdate( 'Y-m-d', time() + 86400 ) ), static fn( $r ) => preg_replace( '/[^A-Za-z0-9$&%*+\-\/._]/', '', $p205_nums[1] ) === $r[7] ) );
check( 'P2-05: DATEV books the reversal as debit (S) per rate', 2 === count( $p205_datev ) && array( 'S', 'S' ) === array_column( $p205_datev, 1 ) );

// (2) The former void path creates the same reversal document (once).
list( , , $p205_r3, $p205_c3 ) = p205_corrected_order();
$p205_hooks_before = count( $p205_reversal_hooks() );
$p205_void = Invoices::void_credit_note_for_refund( $p205_r3 );
$p205_void_again = Invoices::void_credit_note_for_refund( $p205_r3 );
$p205_row3 = $p205_c3 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_credit_notes WHERE credit_note_id=%d", (int) $p205_c3['credit_note_id'] ) ) : null;
$p205_doc3 = $p205_c3 ? P205Api::get( (int) $p205_c3['credit_note_id'], 'correction_reversal' ) : null;
check( 'P2-05: void_credit_note_for_refund() issues the reversal document once (hook once, idempotent)', true === $p205_void && false === $p205_void_again && $p205_row3 && '' !== (string) $p205_row3->reversal_number && 'issued' === $p205_row3->status && count( $p205_reversal_hooks() ) === $p205_hooks_before + 1 && is_array( $p205_doc3 ) && 'reversed' === P205Api::get( (int) $p205_c3['credit_note_id'], 'correction' )['status'] );
check( 'P2-05: a refund without a correction has nothing to void', false === Invoices::void_credit_note_for_refund( 999999999 ) && null === Invoices::reverse_credit_note( 999999999 ) );

// (3) Deferred upgrade: without the reversal columns the former marking ("voided") still works.
list( $p205_o4, $p205_i4, $p205_r4, $p205_c4 ) = p205_corrected_order();
$p205_cid4 = $p205_c4 ? (int) $p205_c4['credit_note_id'] : 0;
$p205_version = get_option( 'wpcap_db_version' );
$wpdb->query( "ALTER TABLE {$p}wpcap_credit_notes DROP COLUMN reversal_number, DROP COLUMN reversed_at" );
update_option( 'wpcap_db_version', '3.10.10' );
$p205_hooks_before = count( $p205_reversal_hooks() );
$p205_old = P205Api::get( $p205_cid4, 'correction' );
check( 'P2-05 deferred upgrade: columns missing, correction reads as issued with empty reversal fields', false === Invoices::credit_reversal_ready() && is_array( $p205_old ) && 'issued' === $p205_old['status'] && '' === $p205_old['reversal_number'] && '' === $p205_old['reversed_at'] && null === P205Api::get( $p205_cid4, 'correction_reversal' ) && array() === P205Api::get( (int) $p205_i4['invoice_id'] )['correction_reversals'] );
check( 'P2-05 deferred upgrade: reverse_credit_note() does nothing, void marks the correction "voided"', null === Invoices::reverse_credit_note( $p205_r4 ) && true === Invoices::void_credit_note_for_refund( $p205_r4 ) && 'voided' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}wpcap_credit_notes WHERE credit_note_id=%d", $p205_cid4 ) ) && count( $p205_reversal_hooks() ) === $p205_hooks_before );
$p205_voided = P205Api::get( $p205_cid4, 'correction' );
check( 'P2-05 deferred upgrade: a voided correction reports "reversed" with reversed_at, without reversal document', is_array( $p205_voided ) && 'reversed' === $p205_voided['status'] && '' === $p205_voided['reversal_number'] && '' !== $p205_voided['reversed_at'] && null === P205Api::get( $p205_cid4, 'correction_reversal' ) );
$p205_old_rows = Invoices::export_rows( gmdate( 'Y-m-d', time() - 86400 ), gmdate( 'Y-m-d', time() + 86400 ) );
check( 'P2-05 deferred upgrade: print view, export and gap check still work', false !== strpos( Invoices::render_html( (int) $p205_i4['invoice_id'] ), 'Storniert am' ) && count( $p205_old_rows ) > 1 && is_array( Invoices::document_gaps( $p205_year . '-01-01', $p205_year . '-12-31' ) ) );
// Upgrade finishes: columns back (as dbDelta would add them), the voided correction stays without a reversal document.
$wpdb->query( "ALTER TABLE {$p}wpcap_credit_notes ADD COLUMN reversal_number varchar(40) NOT NULL DEFAULT '', ADD COLUMN reversed_at datetime NULL DEFAULT NULL" );
update_option( 'wpcap_db_version', $p205_version );
check( 'P2-05 after the upgrade: the voided correction stays reversed without new number; void does not issue one later', true === Invoices::credit_reversal_ready() && 'reversed' === P205Api::get( $p205_cid4, 'correction' )['status'] && false === Invoices::void_credit_note_for_refund( $p205_r4 ) && null === P205Api::get( $p205_cid4, 'correction_reversal' ) && count( $p205_reversal_hooks() ) === $p205_hooks_before );

remove_action( 'wp_pass_captain_invoice_created_v1', $p205_on_created, 10 );
update_option( Settings::OPTION, $p205_saved );
Settings::flush();
