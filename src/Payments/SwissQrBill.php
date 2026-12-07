<?php
/**
 * Swiss QR-bill (SET-PC-42, owner decision 30.11.2026, E4): payment part with Swiss QR Code on the invoice
 * view for sellers in CH/LI, free in the core like the GiroCode (A601).
 *
 * Implements the payload of the Swiss Implementation Guidelines for the QR-bill (Swiss Payment Standards,
 * QR type "SPC", version 0200, coding 1, structured addresses type "S" only), the checks of the account
 * (IBAN or QR-IBAN of CH/LI, ISO 13616 check digits; QR-IBAN = institution id 30000–31999) and of the
 * references (QR reference: 27 digits with modulo 10 recursive check digit; creditor reference: ISO 11649
 * "RF", modulo 97) and the layout of receipt and payment part (A6 landscape, QR code 46 mm with the Swiss
 * cross 7 mm). The QR matrix comes from the bundled, namespace-prefixed bacon/bacon-qr-code (QrCode, error
 * correction M). Legal review ("Rechtsprüfung"): whether a QR-bill satisfies an invoice requirement is not
 * decided here; the layout follows the style guide but is not certified by SIX.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Payments;

use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class SwissQrBill {
	/** Countries whose IBANs (and sellers) take part in the QR-bill. */
	const COUNTRIES = array( 'CH', 'LI' );

	/** Currencies the QR-bill allows. */
	const CURRENCIES = array( 'CHF', 'EUR' );

	/** Element separator of the payload (the standard accepts CR+LF or LF). */
	const SEPARATOR = "\r\n";

	/* ------------------------------------------------------------------ checks */

	/** IBAN without blanks, upper case, if it is a valid (ISO 13616) CH/LI IBAN of 21 characters; else ''. */
	public static function iban( $iban ) {
		$iban = \PassCaptain\PayoutAccount::normalize_iban( $iban );
		return ( '' !== $iban && 21 === strlen( $iban ) && in_array( substr( $iban, 0, 2 ), self::COUNTRIES, true ) && ctype_digit( substr( $iban, 4, 5 ) ) ) ? $iban : '';
	}

	/** Whether the IBAN is a QR-IBAN (valid CH/LI IBAN with institution id 30000–31999). */
	public static function is_qr_iban( $iban ) {
		$iban = self::iban( $iban );
		if ( '' === $iban ) { return false; }
		$iid = (int) substr( $iban, 4, 5 );
		return $iid >= 30000 && $iid <= 31999;
	}

	/** Modulo 10 recursive check digit of a digit string (QR reference, ESR). */
	public static function mod10_check_digit( $digits ) {
		$table = array( 0, 9, 4, 6, 8, 2, 7, 1, 3, 5 );
		$carry = 0;
		foreach ( str_split( preg_replace( '/\D/', '', (string) $digits ) ) as $digit ) {
			if ( '' === $digit ) { continue; }
			$carry = $table[ ( $carry + (int) $digit ) % 10 ];
		}
		return ( 10 - $carry ) % 10;
	}

	/** Whether the text is a valid QR reference (27 digits, last = modulo 10 recursive check digit); blanks ignored. */
	public static function qr_reference_valid( $reference ) {
		$reference = preg_replace( '/\s+/', '', (string) $reference );
		return 1 === preg_match( '/^\d{27}$/', $reference ) && (int) substr( $reference, -1 ) === self::mod10_check_digit( substr( $reference, 0, 26 ) );
	}

	/** QR reference from a number (up to 26 digits, zero padded, plus check digit); '' without digits. */
	public static function qr_reference( $number ) {
		$digits = preg_replace( '/\D/', '', (string) $number );
		if ( '' === $digits || strlen( $digits ) > 26 || '' === ltrim( $digits, '0' ) ) { return ''; }
		$digits = str_pad( $digits, 26, '0', STR_PAD_LEFT );
		return $digits . self::mod10_check_digit( $digits );
	}

	/** Remainder modulo 97 of an alphanumeric string (letters A=10 … Z=35, ISO 7064). */
	private static function mod97( $text ) {
		$digits = '';
		foreach ( str_split( (string) $text ) as $char ) { $digits .= ctype_alpha( $char ) ? (string) ( ord( $char ) - 55 ) : $char; }
		$rest = 0;
		foreach ( str_split( $digits, 7 ) as $chunk ) { $rest = (int) ( (string) $rest . $chunk ) % 97; }
		return $rest;
	}

	/** Whether the text is a valid creditor reference (ISO 11649: "RF", 2 check digits, 1–21 characters A–Z/0–9); blanks ignored. */
	public static function creditor_reference_valid( $reference ) {
		$reference = strtoupper( preg_replace( '/\s+/', '', (string) $reference ) );
		if ( ! preg_match( '/^RF\d{2}[A-Z0-9]{1,21}$/', $reference ) ) { return false; }
		return 1 === self::mod97( substr( $reference, 4 ) . substr( $reference, 0, 4 ) );
	}

	/** Creditor reference (ISO 11649) for a text (letters and digits kept, max. 21); '' without any. */
	public static function creditor_reference( $base ) {
		$base = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $base ) );
		if ( '' === $base ) { return ''; }
		$base = substr( $base, -21 ); // The distinctive end (running number) is kept.
		$check = 98 - self::mod97( $base . 'RF00' );
		return 'RF' . str_pad( (string) $check, 2, '0', STR_PAD_LEFT ) . $base;
	}

	/* ------------------------------------------------------------------ addresses */

	/**
	 * Structured address (type S) from a name and free address lines: the last line with a postcode
	 * ("8000 Zürich", "CH-8000 Zürich", "FL-9490 Vaduz", "9490 Vaduz") gives postcode and town, the line
	 * before it street and building number ("Bahnhofstrasse 12a"). A trailing country line is ignored.
	 *
	 * @return array name, street, building, postcode, town, country; empty array when postcode/town are missing.
	 */
	public static function address( $name, $address, $country ) {
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $address ) ), static function ( $line ) { return '' !== $line; } ) );
		$postcode = '';
		$town = '';
		$street_line = '';
		for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
			if ( preg_match( '/^(?:(?:CH|LI|FL)\s*-\s*)?(\d{4,5})\s+(.+)$/u', $lines[ $i ], $m ) ) {
				$postcode = $m[1];
				$town = trim( $m[2] );
				$street_line = $i > 0 ? $lines[ $i - 1 ] : '';
				break;
			}
		}
		$country = strtoupper( (string) $country );
		if ( '' === $postcode || '' === $town || ! preg_match( '/^[A-Z]{2}$/', $country ) || '' === trim( (string) $name ) ) { return array(); }
		$street = $street_line;
		$building = '';
		if ( preg_match( '/^(.*\D)\s+(\d+\s?[A-Za-z]?(?:\s?[-\/]\s?\d+[A-Za-z]?)?)$/u', $street_line, $m ) ) {
			$street = trim( $m[1] );
			$building = str_replace( ' ', '', $m[2] );
		}
		return array( 'name' => trim( (string) $name ), 'street' => $street, 'building' => $building, 'postcode' => $postcode, 'town' => $town, 'country' => $country );
	}

	/* ------------------------------------------------------------------ payload */

	/** Text element: one line, no control characters, cut to $max characters. */
	private static function field( $text, $max ) {
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $text ) );
		$text = (string) preg_replace( '/\s{2,}/u', ' ', $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/** Seven address elements (type S) or seven empty elements. */
	private static function address_elements( array $address ) {
		if ( ! $address ) { return array_fill( 0, 7, '' ); }
		return array(
			'S',
			self::field( $address['name'] ?? '', 70 ),
			self::field( $address['street'] ?? '', 70 ),
			self::field( $address['building'] ?? '', 16 ),
			self::field( $address['postcode'] ?? '', 16 ),
			self::field( $address['town'] ?? '', 35 ),
			strtoupper( (string) ( $address['country'] ?? '' ) ),
		);
	}

	/**
	 * Checks QR-bill data and normalises IBAN, currency, reference type and reference.
	 *
	 * @param array $data iban, creditor (address()), amount_minor, currency, debtor (address() or empty),
	 *                    reference_type (QRR|SCOR|NON, '' = derived from the account), reference, message.
	 * @return array|\WP_Error Normalised data.
	 */
	public static function validate( array $data ) {
		$iban = self::iban( $data['iban'] ?? '' );
		if ( '' === $iban ) { return new \WP_Error( 'wpcap_qrbill_iban', __( 'Für die QR-Rechnung ist eine gültige IBAN oder QR-IBAN aus der Schweiz oder Liechtenstein nötig.', 'pass-captain' ) ); }
		$currency = strtoupper( (string) ( $data['currency'] ?? '' ) );
		if ( ! in_array( $currency, self::CURRENCIES, true ) ) { return new \WP_Error( 'wpcap_qrbill_currency', __( 'Die QR-Rechnung gibt es nur in CHF oder EUR.', 'pass-captain' ) ); }
		$amount = (int) ( $data['amount_minor'] ?? 0 );
		if ( $amount < 1 || $amount > 99999999999 ) { return new \WP_Error( 'wpcap_qrbill_amount', __( 'Der Betrag der QR-Rechnung muss zwischen 0.01 und 999 999 999.99 liegen.', 'pass-captain' ) ); }
		$creditor = is_array( $data['creditor'] ?? null ) ? $data['creditor'] : array();
		foreach ( array( 'name', 'postcode', 'town', 'country' ) as $key ) {
			if ( '' === trim( (string) ( $creditor[ $key ] ?? '' ) ) ) { return new \WP_Error( 'wpcap_qrbill_address', __( 'Für die QR-Rechnung braucht der Rechnungssteller Name, Postleitzahl, Ort und Land (strukturierte Adresse).', 'pass-captain' ) ); }
		}
		if ( ! preg_match( '/^[A-Z]{2}$/', strtoupper( (string) $creditor['country'] ) ) ) { return new \WP_Error( 'wpcap_qrbill_address', __( 'Für die QR-Rechnung braucht der Rechnungssteller Name, Postleitzahl, Ort und Land (strukturierte Adresse).', 'pass-captain' ) ); }
		$debtor = is_array( $data['debtor'] ?? null ) ? $data['debtor'] : array();
		foreach ( array( 'name', 'postcode', 'town', 'country' ) as $key ) {
			if ( $debtor && '' === trim( (string) ( $debtor[ $key ] ?? '' ) ) ) { $debtor = array(); }
		}
		$qr = self::is_qr_iban( $iban );
		$type = strtoupper( (string) ( $data['reference_type'] ?? '' ) );
		$reference = strtoupper( preg_replace( '/\s+/', '', (string) ( $data['reference'] ?? '' ) ) );
		if ( '' === $type ) { $type = $qr ? 'QRR' : ( '' !== $reference ? 'SCOR' : 'NON' ); }
		if ( $qr && 'QRR' !== $type ) { return new \WP_Error( 'wpcap_qrbill_reference', __( 'Mit einer QR-IBAN ist eine QR-Referenz Pflicht.', 'pass-captain' ) ); }
		if ( ! $qr && 'QRR' === $type ) { return new \WP_Error( 'wpcap_qrbill_reference', __( 'Eine QR-Referenz ist nur mit einer QR-IBAN zulässig.', 'pass-captain' ) ); }
		if ( 'QRR' === $type && ! self::qr_reference_valid( $reference ) ) { return new \WP_Error( 'wpcap_qrbill_reference', __( 'Die QR-Referenz ist ungültig (27 Ziffern mit Prüfziffer).', 'pass-captain' ) ); }
		if ( 'SCOR' === $type && ! self::creditor_reference_valid( $reference ) ) { return new \WP_Error( 'wpcap_qrbill_reference', __( 'Die Creditor Reference (ISO 11649) ist ungültig.', 'pass-captain' ) ); }
		if ( ! in_array( $type, array( 'QRR', 'SCOR', 'NON' ), true ) ) { return new \WP_Error( 'wpcap_qrbill_reference', __( 'Unbekannte Referenzart der QR-Rechnung.', 'pass-captain' ) ); }
		return array(
			'iban' => $iban,
			'creditor' => $creditor,
			'amount_minor' => $amount,
			'currency' => $currency,
			'debtor' => $debtor,
			'reference_type' => $type,
			'reference' => 'NON' === $type ? '' : $reference,
			'message' => self::field( $data['message'] ?? '', 140 ),
		);
	}

	/**
	 * Swiss QR Code payload ("SPC", version 0200, coding 1; 31 elements ending with trailer "EPD", no
	 * ultimate creditor, no alternative procedures) or '' when the data is not valid (validate()).
	 */
	public static function payload( array $data ) {
		$data = self::validate( $data );
		if ( is_wp_error( $data ) ) { return ''; }
		$elements = array_merge(
			array( 'SPC', '0200', '1', $data['iban'] ),
			self::address_elements( $data['creditor'] ),
			array_fill( 0, 7, '' ), // Ultimate creditor: reserved for future use, must stay empty.
			array( \PassCaptain\Money::to_decimal( $data['amount_minor'], $data['currency'] ), $data['currency'] ), // CHF/EUR: "1995.50".
			self::address_elements( $data['debtor'] ),
			array( $data['reference_type'], $data['reference'], $data['message'], 'EPD' )
		);
		return implode( self::SEPARATOR, $elements );
	}

	/* ------------------------------------------------------------------ invoice */

	/** Account used for the QR-bill: the QR-IBAN setting, else the bank transfer IBAN (both only CH/LI). */
	public static function account_iban() {
		$qr_iban = self::iban( Settings::get( 'swiss_qr_iban', '' ) );
		return '' !== $qr_iban ? $qr_iban : self::iban( Settings::get( 'bank_iban', '' ) );
	}

	/**
	 * QR-bill data of an invoice, or null when none is shown: the data of invoice_data() while the order
	 * waits for a bank transfer (payable), else null (the invoice view and PDF show the payment part only then).
	 *
	 * @param object      $invoice Row of wpcap_invoices.
	 * @param array       $seller  Seller of the invoice snapshot (Invoices::seller() keys).
	 * @param array       $buyer   Buyer snapshot (billing fields).
	 * @param object|null $order   Row of wpcap_orders (null = read it).
	 * @return array|null Normalised data plus 'payload' and 'payable' (true).
	 */
	public static function for_invoice( $invoice, array $seller, array $buyer = array(), $order = null ) {
		$data = self::invoice_data( $invoice, $seller, $buyer, $order );
		return $data && $data['payable'] ? $data : null;
	}

	/**
	 * QR-bill data an invoice has by its configuration, independent of the payment state (read API: the same
	 * document always gives the same data): setting `swiss_qr_bill` on, seller country CH/LI, currency
	 * CHF/EUR, a configured bank account (BankTransfer::has_account()) with a CH/LI IBAN or QR-IBAN and a
	 * structured seller address. Reference: QR-IBAN = QR reference from the invoice id, else creditor
	 * reference from the invoice number. Filter `wpcap_swiss_qr_bill_data` adjusts the data (null hides the
	 * QR-bill); the result is validated again. `payable` = the order still waits for the bank transfer
	 * (BankTransfer::applies()), i.e. the invoice view shows the payment part.
	 *
	 * @param object      $invoice Row of wpcap_invoices.
	 * @param array       $seller  Seller of the invoice snapshot (Invoices::seller() keys).
	 * @param array       $buyer   Buyer snapshot (billing fields).
	 * @param object|null $order   Row of wpcap_orders (null = read it).
	 * @return array|null Normalised data plus 'payload' and 'payable' (bool).
	 */
	public static function invoice_data( $invoice, array $seller, array $buyer = array(), $order = null ) {
		if ( ! Settings::get( 'swiss_qr_bill', 0 ) || ! is_object( $invoice ) ) { return null; }
		$country = strtoupper( (string) ( $seller['country'] ?? '' ) );
		$currency = strtoupper( (string) ( $invoice->currency ?? '' ) );
		if ( ! in_array( $country, self::COUNTRIES, true ) || ! in_array( $currency, self::CURRENCIES, true ) ) { return null; }
		if ( null === $order ) {
			global $wpdb;
			$order = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_orders', (int) ( $invoice->order_id ?? 0 ) ) );
		}
		if ( ! $order || ! BankTransfer::has_account() ) { return null; }
		$iban = self::account_iban();
		if ( '' === $iban ) { return null; }
		$recipient = BankTransfer::recipient();
		$qr = self::is_qr_iban( $iban );
		$debtor_name = trim( (string) ( $buyer['company'] ?? '' ) );
		if ( '' === $debtor_name ) { $debtor_name = trim( (string) ( $buyer['name'] ?? trim( ( $buyer['first_name'] ?? '' ) . ' ' . ( $buyer['last_name'] ?? '' ) ) ) ); }
		$debtor = self::address( $debtor_name, trim( (string) ( $buyer['street'] ?? '' ) . "\n" . ( $buyer['postcode'] ?? '' ) . ' ' . ( $buyer['city'] ?? '' ) ), (string) ( $buyer['country'] ?? '' ) );
		$data = array(
			'iban' => $iban,
			'creditor' => self::address( '' !== $recipient ? $recipient : (string) ( $seller['name'] ?? '' ), (string) ( $seller['address'] ?? '' ), $country ),
			'amount_minor' => (int) ( $order->total_minor ?? 0 ),
			'currency' => $currency,
			'debtor' => $debtor,
			'reference_type' => $qr ? 'QRR' : 'SCOR',
			'reference' => $qr ? self::qr_reference( (string) (int) $invoice->invoice_id ) : self::creditor_reference( (string) ( $invoice->invoice_number ?? '' ) ),
			/* translators: 1: invoice number, 2: short order number */
			'message' => sprintf( __( 'Rechnung %1$s, Bestellung %2$s', 'pass-captain' ), (string) ( $invoice->invoice_number ?? '' ), \PassCaptain\Frontend\Format::order_reference( (string) ( $order->public_id ?? '' ) ) ),
		);
		if ( 'SCOR' === $data['reference_type'] && '' === $data['reference'] ) { $data['reference_type'] = 'NON'; }
		/**
		 * QR-bill data of an invoice (SET-PC-42): change address, reference or message; null hides the QR-bill.
		 *
		 * @param array  $data    See validate().
		 * @param object $invoice Invoice row.
		 * @param object $order   Order row.
		 */
		$data = apply_filters( 'wpcap_swiss_qr_bill_data', $data, $invoice, $order );
		if ( ! is_array( $data ) ) { return null; }
		$valid = self::validate( $data );
		if ( is_wp_error( $valid ) ) { return null; }
		$valid['payload'] = self::payload( $valid );
		$valid['payable'] = BankTransfer::applies( $order );
		return '' !== $valid['payload'] ? $valid : null;
	}

	/* ------------------------------------------------------------------ display */

	/** IBAN in groups of four. */
	public static function format_iban( $iban ) {
		return BankTransfer::format_iban( $iban );
	}

	/** Reference for display: QR reference in blocks of five from the right, creditor reference in groups of four. */
	public static function format_reference( $type, $reference ) {
		$reference = preg_replace( '/\s+/', '', (string) $reference );
		if ( 'QRR' === $type ) { return trim( strrev( chunk_split( strrev( $reference ), 5, ' ' ) ) ); }
		return trim( chunk_split( $reference, 4, ' ' ) );
	}

	/** Amount for display: blank as thousands separator, point as decimal sign ("1 234.50"). */
	public static function format_amount( $minor, $currency = 'CHF' ) {
		$parts = explode( '.', \PassCaptain\Money::to_decimal( $minor, $currency ) );
		$parts[0] = trim( strrev( chunk_split( strrev( $parts[0] ), 3, ' ' ) ) );
		return implode( '.', $parts );
	}

	/** Address lines for display: name, street + number, postcode + town. */
	private static function address_lines( array $address ) {
		if ( ! $address ) { return array(); }
		$lines = array( (string) $address['name'] );
		$street = trim( ( $address['street'] ?? '' ) . ' ' . ( $address['building'] ?? '' ) );
		if ( '' !== $street ) { $lines[] = $street; }
		$town = trim( ( $address['postcode'] ?? '' ) . ' ' . ( $address['town'] ?? '' ) );
		if ( ! in_array( strtoupper( (string) ( $address['country'] ?? '' ) ), self::COUNTRIES, true ) ) { $town = strtoupper( (string) $address['country'] ) . '-' . $town; }
		$lines[] = $town;
		return $lines;
	}

	/**
	 * SVG of the Swiss QR Code (46 × 46 mm) with the Swiss cross (7 × 7 mm) in the middle; '' when no QR
	 * encoder is available (the payment part is then shown without the code).
	 */
	public static function qr_svg( $payload ) {
		$rows = \PassCaptain\QrCode::matrix( $payload );
		if ( ! $rows ) { return ''; }
		$n = count( $rows );
		$path = '';
		foreach ( $rows as $y => $row ) {
			$x = 0;
			$w = count( $row );
			while ( $x < $w ) {
				if ( ! $row[ $x ] ) { ++$x; continue; }
				$start = $x;
				while ( $x < $w && $row[ $x ] ) { ++$x; }
				$path .= 'M' . $start . ' ' . $y . 'h' . ( $x - $start ) . 'v1h-' . ( $x - $start ) . 'z';
			}
		}
		// Swiss cross: 7 mm of 46 mm, centred; white border, black square, white cross (style guide proportions).
		$s = $n * 7 / 46;
		$o = ( $n - $s ) / 2;
		$f = static function ( $v ) { return rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' ); };
		$b = $s / 7 * 0.5; // White border around the black square.
		$arm = $s * 0.2;
		$len = $s * 0.6;
		$cx = $n / 2;
		return '<svg xmlns="http://www.w3.org/2000/svg" class="wpcap-qrbill-code" width="46mm" height="46mm" viewBox="0 0 ' . $n . ' ' . $n . '" shape-rendering="crispEdges" role="img" aria-label="' . esc_attr__( 'Swiss QR Code', 'pass-captain' ) . '">'
			. '<rect width="' . $n . '" height="' . $n . '" fill="#fff"/><path fill="#000" d="' . $path . '"/>'
			. '<g shape-rendering="geometricPrecision"><rect x="' . $f( $o ) . '" y="' . $f( $o ) . '" width="' . $f( $s ) . '" height="' . $f( $s ) . '" fill="#fff"/>'
			. '<rect x="' . $f( $o + $b ) . '" y="' . $f( $o + $b ) . '" width="' . $f( $s - 2 * $b ) . '" height="' . $f( $s - 2 * $b ) . '" fill="#000"/>'
			. '<rect x="' . $f( $cx - $arm / 2 ) . '" y="' . $f( $cx - $len / 2 ) . '" width="' . $f( $arm ) . '" height="' . $f( $len ) . '" fill="#fff"/>'
			. '<rect x="' . $f( $cx - $len / 2 ) . '" y="' . $f( $cx - $arm / 2 ) . '" width="' . $f( $len ) . '" height="' . $f( $arm ) . '" fill="#fff"/></g></svg>';
	}

	/** Labelled block (heading + lines) of the receipt or payment part. */
	private static function block( $heading, array $lines, $css_class = '' ) {
		if ( ! $lines ) { return ''; }
		return '<div class="wpcap-qrbill-block' . ( '' !== $css_class ? ' ' . esc_attr( $css_class ) : '' ) . '"><h4>' . esc_html( $heading ) . '</h4><p>' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p></div>';
	}

	/** Empty box with corner marks (payable by without address, amount without value). */
	private static function blank_box( $width_mm, $height_mm ) {
		$w = (float) $width_mm;
		$h = (float) $height_mm;
		$d = 'M0 3V0H3M' . ( $w - 3 ) . ' 0H' . $w . 'V3M' . $w . ' ' . ( $h - 3 ) . 'V' . $h . 'H' . ( $w - 3 ) . 'M3 ' . $h . 'H0V' . ( $h - 3 );
		return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . 'mm" height="' . $h . 'mm" viewBox="0 0 ' . $w . ' ' . $h . '" aria-hidden="true"><path d="' . $d . '" fill="none" stroke="#000" stroke-width="0.4"/></svg>';
	}

	/**
	 * HTML of receipt and payment part (A6 landscape, 210 × 105 mm, at the end of the printed invoice on its
	 * own page). Headings in the invoice language (official texts in de/fr/it/en through the translations).
	 *
	 * @param array $data Result of for_invoice().
	 */
	public static function html( array $data ) {
		$creditor = array_merge( array( self::format_iban( $data['iban'] ) ), self::address_lines( $data['creditor'] ) );
		$reference = '' !== $data['reference'] ? array( self::format_reference( $data['reference_type'], $data['reference'] ) ) : array();
		$debtor = self::address_lines( $data['debtor'] );
		$amount = self::format_amount( $data['amount_minor'], $data['currency'] );
		$qr = self::qr_svg( $data['payload'] );
		// Without a structured buyer address: empty box with corner marks (receipt 52 × 20 mm, payment part 65 × 25 mm).
		$by = static function ( $width, $height ) use ( $debtor ) {
			return $debtor ? self::block( __( 'Zahlbar durch', 'pass-captain' ), $debtor ) : '<div class="wpcap-qrbill-block"><h4>' . esc_html__( 'Zahlbar durch (Name/Adresse)', 'pass-captain' ) . '</h4>' . self::blank_box( $width, $height ) . '</div>';
		};
		$payable_by = $by( 65, 25 );
		$receipt_by = $by( 52, 20 );
		$sums = '<div class="wpcap-qrbill-sums"><div><h4>' . esc_html__( 'Währung', 'pass-captain' ) . '</h4><p>' . esc_html( $data['currency'] ) . '</p></div><div><h4>' . esc_html__( 'Betrag', 'pass-captain' ) . '</h4><p>' . esc_html( $amount ) . '</p></div></div>';
		$css = '.wpcap-qrbill{width:210mm;height:105mm;box-sizing:border-box;display:flex;border-top:1px dashed #000;font-family:Arial,Helvetica,"Liberation Sans",sans-serif;color:#000;background:#fff;margin:2rem 0 0;position:relative;break-before:page;page-break-before:always;break-inside:avoid}'
			. '.wpcap-qrbill h3{font-size:11pt;font-weight:700;margin:0 0 5mm}.wpcap-qrbill h4{font-size:8pt;font-weight:700;margin:0;line-height:11pt}.wpcap-qrbill p{font-size:10pt;margin:0 0 3mm;line-height:11pt}'
			. '.wpcap-qrbill-receipt{width:62mm;padding:5mm;box-sizing:border-box;border-right:1px dashed #000;display:flex;flex-direction:column}.wpcap-qrbill-receipt h4{font-size:6pt;line-height:9pt}.wpcap-qrbill-receipt p{font-size:8pt;line-height:9pt}'
			. '.wpcap-qrbill-receipt .wpcap-qrbill-accept{margin-top:auto;text-align:right;font-size:6pt;font-weight:700}'
			. '.wpcap-qrbill-pay{width:148mm;padding:5mm;box-sizing:border-box;display:flex}.wpcap-qrbill-left{width:56mm;flex:none}.wpcap-qrbill-left svg.wpcap-qrbill-code{display:block;margin:0 0 5mm}'
			. '.wpcap-qrbill-right{flex:1}.wpcap-qrbill-sums{display:flex;gap:5mm}.wpcap-qrbill-cut{position:absolute;top:-1.4em;left:0;font-size:8pt}@media print{.wpcap-qrbill{margin:0}}';
		return '<style>' . $css . '</style><section class="wpcap-qrbill" aria-label="' . esc_attr__( 'Zahlteil mit QR-Code (QR-Rechnung)', 'pass-captain' ) . '">'
			. '<span class="wpcap-qrbill-cut">' . esc_html__( 'Vor der Einzahlung abzutrennen', 'pass-captain' ) . '</span>'
			. '<div class="wpcap-qrbill-receipt"><h3>' . esc_html__( 'Empfangsschein', 'pass-captain' ) . '</h3>'
			. self::block( __( 'Konto / Zahlbar an', 'pass-captain' ), $creditor )
			. self::block( __( 'Referenz', 'pass-captain' ), $reference )
			. $receipt_by . $sums
			. '<p class="wpcap-qrbill-accept">' . esc_html__( 'Annahmestelle', 'pass-captain' ) . '</p></div>'
			. '<div class="wpcap-qrbill-pay"><div class="wpcap-qrbill-left"><h3>' . esc_html__( 'Zahlteil', 'pass-captain' ) . '</h3>' . $qr . $sums . '</div>'
			. '<div class="wpcap-qrbill-right">'
			. self::block( __( 'Konto / Zahlbar an', 'pass-captain' ), $creditor )
			. self::block( __( 'Referenz', 'pass-captain' ), $reference )
			. self::block( __( 'Zusätzliche Informationen', 'pass-captain' ), '' !== $data['message'] ? array( $data['message'] ) : array() )
			. $payable_by . '</div></div></section>';
	}
}
