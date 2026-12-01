<?php
/**
 * SET-PC-42 (owner decision 30.11.2026, E4): Swiss QR-bill in the core (free, like the GiroCode A601).
 * Payload and checks are tested as strings; rendering of the QR code is optional (the local QR library
 * may be unavailable, see A103/A601/A618), so checks of the code itself only run when it renders.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Payments\SwissQrBill as Qb;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

echo "SET-PC-42: Swiss QR-bill\n";

// Account checks: IBAN (CH/LI, ISO 13616) and QR-IBAN (institution id 30000–31999).
check( 'SET-PC-42: CH and LI IBANs are accepted (normalised), others refused', 'CH9300762011623852957' === Qb::iban( 'ch93 0076 2011 6238 5295 7' ) && 'LI21088100002324013AA' === Qb::iban( 'LI21 0881 0000 2324 013A A' ) && '' === Qb::iban( 'DE89370400440532013000' ) && '' === Qb::iban( 'CH9300762011623852958' ) );
check( 'SET-PC-42: QR-IBAN is recognised by the institution id 30000–31999', Qb::is_qr_iban( 'CH44 3199 9123 0008 8901 2' ) && ! Qb::is_qr_iban( 'CH9300762011623852957' ) && ! Qb::is_qr_iban( 'CH4431999123000889013' ) );

// References: QR reference (mod 10 recursive) and creditor reference (ISO 11649).
check( 'SET-PC-42: QR reference check digit (mod 10 recursive) of the SIX example', 7 === Qb::mod10_check_digit( '21000000000313947143000901' ) && Qb::qr_reference_valid( '21 00000 00003 13947 14300 09017' ) && ! Qb::qr_reference_valid( '210000000003139471430009018' ) && ! Qb::qr_reference_valid( '21000000000313947143000901' ) );
check( 'SET-PC-42: QR reference from a number (zero padded, 27 digits, valid)', '000000000000000000000004711' !== Qb::qr_reference( 4711 ) && 27 === strlen( Qb::qr_reference( 4711 ) ) && Qb::qr_reference_valid( Qb::qr_reference( 4711 ) ) && 0 === strpos( Qb::qr_reference( 4711 ), '00000000000000000000004711' ) && '' === Qb::qr_reference( 'abc' ) );
check( 'SET-PC-42: creditor reference (ISO 11649) of the standard example and validation', 'RF18539007547034' === Qb::creditor_reference( '539007547034' ) && Qb::creditor_reference_valid( 'RF18 5390 0754 7034' ) && ! Qb::creditor_reference_valid( 'RF19539007547034' ) && ! Qb::creditor_reference_valid( 'XX18539007547034' ) );
check( 'SET-PC-42: creditor reference from an invoice number keeps letters/digits (max 21)', Qb::creditor_reference_valid( Qb::creditor_reference( 'RE-2026-000123' ) ) && 'RE2026000123' === substr( Qb::creditor_reference( 'RE-2026-000123' ), 4 ) && 25 === strlen( Qb::creditor_reference( str_repeat( 'A1', 20 ) ) ) && '' === Qb::creditor_reference( '--' ) );

// Structured address (type S) from the seller's free address lines.
$qb_addr = Qb::address( 'Theater Muster AG', "Bahnhofstrasse 12a\nCH-8001 Zürich\nSchweiz", 'CH' );
check( 'SET-PC-42: seller address split into street, building number, postcode and town', array( 'name' => 'Theater Muster AG', 'street' => 'Bahnhofstrasse', 'building' => '12a', 'postcode' => '8001', 'town' => 'Zürich', 'country' => 'CH' ) === $qb_addr );
check( 'SET-PC-42: address without postcode/town gives no structured address', array() === Qb::address( 'X AG', 'Irgendwo', 'CH' ) && 'Vaduz' === Qb::address( 'Y AG', "Städtle 1\nFL-9490 Vaduz", 'LI' )['town'] );

// Payload: SPC, 0200, coding 1, 31 elements, EPD trailer.
$qb_data = array( 'iban' => 'CH44 3199 9123 0008 8901 2', 'creditor' => $qb_addr, 'amount_minor' => 199550, 'currency' => 'CHF', 'debtor' => Qb::address( 'Pia-Maria Rutschmann-Schnyder', "Grosse Marktgasse 28\n9400 Rorschach", 'CH' ), 'reference_type' => 'QRR', 'reference' => '210000000003139471430009017', 'message' => 'Rechnung RE-1, Bestellung AB12' );
$qb_payload = Qb::payload( $qb_data );
$qb_lines = explode( "\r\n", $qb_payload );
check( 'SET-PC-42: payload header SPC / 0200 / 1 and IBAN without blanks', array( 'SPC', '0200', '1', 'CH4431999123000889012' ) === array_slice( $qb_lines, 0, 4 ) );
check( 'SET-PC-42: payload has 31 elements and ends with EPD (no trailing separator)', 31 === count( $qb_lines ) && 'EPD' === end( $qb_lines ) && "\r\n" !== substr( $qb_payload, -2 ) );
check( 'SET-PC-42: creditor address type S with street, number, postcode, town, country', array( 'S', 'Theater Muster AG', 'Bahnhofstrasse', '12a', '8001', 'Zürich', 'CH' ) === array_slice( $qb_lines, 4, 7 ) );
check( 'SET-PC-42: ultimate creditor stays empty', array_fill( 0, 7, '' ) === array_slice( $qb_lines, 11, 7 ) );
check( 'SET-PC-42: amount with point and two decimals, currency CHF', '1995.50' === $qb_lines[18] && 'CHF' === $qb_lines[19] );
check( 'SET-PC-42: debtor address type S', array( 'S', 'Pia-Maria Rutschmann-Schnyder', 'Grosse Marktgasse', '28', '9400', 'Rorschach', 'CH' ) === array_slice( $qb_lines, 20, 7 ) );
check( 'SET-PC-42: reference type QRR, reference and additional information', array( 'QRR', '210000000003139471430009017', 'Rechnung RE-1, Bestellung AB12' ) === array_slice( $qb_lines, 27, 3 ) );
$qb_scor = explode( "\r\n", Qb::payload( array( 'iban' => 'CH9300762011623852957', 'currency' => 'EUR', 'reference_type' => 'SCOR', 'reference' => 'RF18539007547034', 'debtor' => array() ) + $qb_data ) );
check( 'SET-PC-42: IBAN with creditor reference in EUR; empty debtor = 7 empty elements', 'EUR' === $qb_scor[19] && array_fill( 0, 7, '' ) === array_slice( $qb_scor, 20, 7 ) && 'SCOR' === $qb_scor[27] && 'RF18539007547034' === $qb_scor[28] );
$qb_non = explode( "\r\n", Qb::payload( array( 'iban' => 'CH9300762011623852957', 'reference_type' => '', 'reference' => '' ) + $qb_data ) );
check( 'SET-PC-42: IBAN without reference gives NON with an empty reference', 'NON' === $qb_non[27] && '' === $qb_non[28] );

// Validation errors.
$qb_err = static function ( array $change ) use ( $qb_data ) { $r = Qb::validate( $change + $qb_data ); return is_wp_error( $r ) ? $r->get_error_code() : ''; };
check( 'SET-PC-42: QR-IBAN needs a QR reference, IBAN must not use one', 'wpcap_qrbill_reference' === $qb_err( array( 'reference_type' => 'SCOR', 'reference' => 'RF18539007547034' ) ) && 'wpcap_qrbill_reference' === $qb_err( array( 'iban' => 'CH9300762011623852957' ) ) );
check( 'SET-PC-42: invalid QR reference / creditor reference is refused', 'wpcap_qrbill_reference' === $qb_err( array( 'reference' => '210000000003139471430009018' ) ) && 'wpcap_qrbill_reference' === $qb_err( array( 'iban' => 'CH9300762011623852957', 'reference_type' => 'SCOR', 'reference' => 'RF19539007547034' ) ) );
check( 'SET-PC-42: currency other than CHF/EUR, foreign IBAN, amount 0, missing address are refused', 'wpcap_qrbill_currency' === $qb_err( array( 'currency' => 'USD' ) ) && 'wpcap_qrbill_iban' === $qb_err( array( 'iban' => 'DE89370400440532013000' ) ) && 'wpcap_qrbill_amount' === $qb_err( array( 'amount_minor' => 0 ) ) && 'wpcap_qrbill_address' === $qb_err( array( 'creditor' => array( 'name' => 'X' ) ) ) && '' === Qb::payload( array( 'currency' => 'USD' ) + $qb_data ) );
check( 'SET-PC-42: texts are cut to the limits (name 70, information 140) and kept on one line', 70 === mb_strlen( explode( "\r\n", Qb::payload( array( 'creditor' => array( 'name' => str_repeat( 'n', 90 ) ) + $qb_addr ) + $qb_data ) )[5] ) && 140 === mb_strlen( explode( "\r\n", Qb::payload( array( 'message' => str_repeat( 'm', 200 ) ) + $qb_data ) )[29] ) && 31 === count( explode( "\r\n", Qb::payload( array( 'message' => "a\nb\rc" ) + $qb_data ) ) ) );

// Display formats.
check( 'SET-PC-42: display of QR reference (blocks of 5 from the right), creditor reference, IBAN and amount', '21 00000 00003 13947 14300 09017' === Qb::format_reference( 'QRR', '210000000003139471430009017' ) && 'RF18 5390 0754 7034' === Qb::format_reference( 'SCOR', 'RF18539007547034' ) && 'CH44 3199 9123 0008 8901 2' === Qb::format_iban( 'CH4431999123000889012' ) && '1 995.50' === Qb::format_amount( 199550 ) && '1 234 567.05' === Qb::format_amount( 123456705, 'EUR' ) && '0.05' === Qb::format_amount( 5 ) );

// Invoice integration: conditions.
$qb_saved = array();
foreach ( array( 'swiss_qr_bill', 'swiss_qr_iban', 'bank_iban', 'bank_recipient', 'seller_country', 'seller_address', 'seller_name' ) as $qb_key ) { $qb_saved[ $qb_key ] = Settings::get( $qb_key ); }
Settings::update( array( 'swiss_qr_bill' => 1, 'swiss_qr_iban' => '', 'bank_iban' => 'CH9300762011623852957', 'bank_recipient' => 'Theater Muster AG', 'seller_country' => 'CH', 'seller_name' => 'Theater Muster AG', 'seller_address' => "Bahnhofstrasse 12a\n8001 Zürich" ) );
$qb_seller = PassCaptain\Invoices::seller();
$qb_invoice = (object) array( 'invoice_id' => 4711, 'invoice_number' => 'RE-2026-0042', 'currency' => 'CHF', 'order_id' => 0 );
$qb_order = (object) array( 'order_id' => 0, 'public_id' => str_repeat( 'ab', 16 ), 'payment_provider' => 'manual', 'payment_status' => 'pending', 'total_minor' => 4500, 'currency' => 'CHF' );
$qb_buyer = array( 'company' => '', 'name' => 'Erika Muster', 'street' => 'Ringstrasse 3', 'postcode' => '3000', 'city' => 'Bern', 'country' => 'CH' );
$qb_inv = Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order );
check( 'SET-PC-42: CH seller, CHF, open bank transfer: QR-bill with creditor reference from the invoice number', is_array( $qb_inv ) && 'SCOR' === $qb_inv['reference_type'] && Qb::creditor_reference( 'RE-2026-0042' ) === $qb_inv['reference'] && 4500 === $qb_inv['amount_minor'] && 'Bern' === $qb_inv['debtor']['town'] && false !== strpos( $qb_inv['message'], 'RE-2026-0042' ) && 0 === strpos( $qb_inv['payload'], "SPC\r\n0200\r\n1\r\nCH9300762011623852957" ) );
Settings::update( array( 'swiss_qr_iban' => 'CH4431999123000889012' ) );
$qb_qrr = Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order );
check( 'SET-PC-42: with QR-IBAN the QR reference is built from the invoice id', is_array( $qb_qrr ) && 'QRR' === $qb_qrr['reference_type'] && Qb::qr_reference( 4711 ) === $qb_qrr['reference'] && 'CH4431999123000889012' === $qb_qrr['iban'] );
check( 'SET-PC-42: EUR is allowed too, other currencies not', is_array( Qb::for_invoice( (object) ( array( 'currency' => 'EUR' ) + (array) $qb_invoice ), $qb_seller, $qb_buyer, $qb_order ) ) && null === Qb::for_invoice( (object) ( array( 'currency' => 'USD' ) + (array) $qb_invoice ), $qb_seller, $qb_buyer, $qb_order ) );
check( 'SET-PC-42: no QR-bill for a seller outside CH/LI, a paid order or a card order', null === Qb::for_invoice( $qb_invoice, array( 'country' => 'DE' ) + $qb_seller, $qb_buyer, $qb_order ) && null === Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, (object) ( array( 'payment_status' => 'paid' ) + (array) $qb_order ) ) && null === Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, (object) ( array( 'payment_provider' => 'stripe' ) + (array) $qb_order ) ) );
check( 'SET-PC-42: LI seller gets the QR-bill as well', is_array( Qb::for_invoice( $qb_invoice, array( 'country' => 'LI', 'address' => "Städtle 1\n9490 Vaduz" ) + $qb_seller, $qb_buyer, $qb_order ) ) );
Settings::update( array( 'swiss_qr_bill' => 0 ) );
check( 'SET-PC-42: off by default / when the setting is off', null === Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order ) && 0 === (int) Settings::defaults()['swiss_qr_bill'] );
Settings::update( array( 'swiss_qr_bill' => 1, 'swiss_qr_iban' => '', 'bank_iban' => 'DE89370400440532013000' ) );
check( 'SET-PC-42: no QR-bill with a bank account outside CH/LI', null === Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order ) );
Settings::update( array( 'bank_iban' => 'CH9300762011623852957' ) );
check( 'SET-PC-42: no QR-bill without a structured seller address', null === Qb::for_invoice( $qb_invoice, array( 'address' => 'Postfach' ) + $qb_seller, $qb_buyer, $qb_order ) );
add_filter( 'wpcap_swiss_qr_bill_data', $qb_filter = static function ( $data ) { $data['message'] = 'Gefiltert'; return $data; } );
$qb_filtered = Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order );
remove_filter( 'wpcap_swiss_qr_bill_data', $qb_filter );
add_filter( 'wpcap_swiss_qr_bill_data', $qb_hide = static function () { return null; } );
$qb_hidden = Qb::for_invoice( $qb_invoice, $qb_seller, $qb_buyer, $qb_order );
remove_filter( 'wpcap_swiss_qr_bill_data', $qb_hide );
check( 'SET-PC-42: filter wpcap_swiss_qr_bill_data changes the data or hides the QR-bill', is_array( $qb_filtered ) && 'Gefiltert' === $qb_filtered['message'] && false !== strpos( $qb_filtered['payload'], "\r\nGefiltert\r\nEPD" ) && null === $qb_hidden );

// Display (HTML payment part); the QR code itself only when the local encoder works.
$qb_html = Qb::html( $qb_inv );
check( 'SET-PC-42: payment part with receipt, headings, account, reference, amount and currency', false !== strpos( $qb_html, 'Empfangsschein' ) && false !== strpos( $qb_html, 'Zahlteil' ) && false !== strpos( $qb_html, 'Konto / Zahlbar an' ) && false !== strpos( $qb_html, 'CH93 0076 2011 6238 5295 7' ) && false !== strpos( $qb_html, Qb::format_reference( 'SCOR', $qb_inv['reference'] ) ) && false !== strpos( $qb_html, '45.00' ) && false !== strpos( $qb_html, 'Annahmestelle' ) && false !== strpos( $qb_html, 'Vor der Einzahlung abzutrennen' ) );
$qb_svg = Qb::qr_svg( $qb_inv['payload'] );
if ( '' !== $qb_svg ) {
	check( 'SET-PC-42: QR code 46 mm with the Swiss cross', false !== strpos( $qb_svg, 'width="46mm"' ) && false !== strpos( $qb_html, 'wpcap-qrbill-code' ) && substr_count( $qb_svg, '<rect' ) >= 5 );
} else {
	echo "     (QR encoder not available locally: rendering of the code skipped)\n";
}
check( 'SET-PC-42: invoice view and PDF call the QR-bill', false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Invoices.php' ), 'SwissQrBill::for_invoice' ) && false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Printing/InvoicePdf.php' ), 'SwissQrBill::for_invoice' ) );

// Settings register.
check( 'SET-PC-42: settings in the register (bool marked for legal review, QR-IBAN validated)', 'bool' === SettingsSchema::get( 'swiss_qr_bill' )['type'] && true === SettingsSchema::get( 'swiss_qr_bill' )['legal'] && 'iban' === SettingsSchema::get( 'swiss_qr_iban' )['type'] && is_wp_error( SettingsSchema::validate( 'swiss_qr_iban', 'CH4431999123000889013' ) ) );

Settings::update( $qb_saved );
