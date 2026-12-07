<?php
/**
 * Public, versioned read API for invoice documents (contract version 1) plus the add-on hooks around them.
 *
 * Document types:
 *  - invoice     customer invoice of an order (table wpcap_invoices; id = invoice_id),
 *  - correction  invoice correction / credit note for a refund (wpcap_credit_notes; id = credit_note_id),
 *  - settlement  finalized organizer settlement: platform fee invoice, for own-name organizers with the
 *                self-billing part (wpcap_partner_settlements; id = settlement_id; drafts are no documents).
 *  - correction_reversal  reversal document ("Stornobeleg", P2-05) of a correction whose refund failed at the
 *                provider after booking (wpcap_credit_notes.reversal_number; id = credit_note_id of the
 *                reversed correction; null while the correction is not reversed). Amounts positive.
 *
 * Hooks (docs/HOOKS.md, docs/EXTENSIONS.md "Pass Captain Pro / Add-on-Schnittstellen"):
 *  - action `wp_pass_captain_invoice_created_v1( int $id, string $type, array $context )` after a document
 *    was committed (fired once per document; exceptions of callbacks are logged, never break the core),
 *  - filter `wp_pass_captain_invoice_mail_attachments_v1( string[] $files, int $id, string $type, array $context )`
 *    for the mail that carries the document (ticket mail for invoices, refund confirmation for corrections),
 *  - filter `wp_pass_captain_invoice_links_v1( array $links, int $id, string $type, array $context )` for extra
 *    links/downloads next to the document (admin order page, order portal, HTML document views).
 *
 * The arrays returned by get() only change compatibly within version 1 (new keys may be added).
 * Since contract 1.2.0 (WPCAP_CONTRACT_VERSION): service_date / service_period per document and service_date /
 * service_date_end per line (PASS-INV-15; local dates Y-m-d of the occurrences). Lines of corrections and their
 * reversal documents carry them too (period of the invoice lines with the same VAT rate; additive, E18 round).
 * Settlement documents (D07a, additive): service_date / service_period (the settled month, also per line and in
 * settlement.self_billing) and settlement.noshow_fees (E18-3, no-show fees apart from the ticket revenue).
 * Amounts are integers in minor units of `currency`; `currency_decimals` says how many decimals that is.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Api;

use PassCaptain\Billing;
use PassCaptain\Frontend\Format;
use PassCaptain\Localization;
use PassCaptain\Log;
use PassCaptain\Partners\SalesModel;
use PassCaptain\Partners\Settlements;
use PassCaptain\TempFiles;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Invoices {
	const VERSION = 1;
	const TYPES = array( 'invoice', 'correction', 'settlement', 'correction_reversal' );
	/** Type of the reversal document of a correction (P2-05). */
	const TYPE_CORRECTION_REVERSAL = 'correction_reversal';
	/** Status of a correction that was reversed (also for corrections voided before the reversal document existed). */
	const STATUS_REVERSED = 'reversed';
	const CREATED_ACTION = 'wp_pass_captain_invoice_created_v1';
	const MAIL_ATTACHMENTS_FILTER = 'wp_pass_captain_invoice_mail_attachments_v1';
	const LINKS_FILTER = 'wp_pass_captain_invoice_links_v1';

	/**
	 * Document as a stable array, or null when it does not exist (or is a settlement draft).
	 *
	 * @param int    $id   Document id of the type (invoice_id, credit_note_id, settlement_id).
	 * @param string $type invoice|correction|settlement|correction_reversal.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id, $type = 'invoice' ) {
		$id = absint( $id );
		if ( ! $id ) { return null; }
		switch ( (string) $type ) {
			case 'invoice':
				return self::invoice( $id );
			case 'correction':
				return self::correction( $id );
			case 'settlement':
				return self::settlement( $id );
			case self::TYPE_CORRECTION_REVERSAL:
				return self::correction_reversal( $id );
		}
		return null;
	}

	/** Invoice of an order (or null). */
	public static function for_order( $order_id ) {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d LIMIT 1', $wpdb->prefix . 'wpcap_invoices', absint( $order_id ) ) );
		return $id ? self::invoice( $id ) : null;
	}

	/**
	 * Invoice id for the buyer's personal order link (same check as the core buyer views: public order id,
	 * unexpired access token). 0 when the link is invalid or the order has no invoice.
	 */
	public static function for_order_access( $public_id, $token ) {
		global $wpdb;
		$public_id = sanitize_text_field( (string) $public_id );
		$token = strtolower( (string) preg_replace( '/[^a-fA-F0-9]/', '', (string) $token ) );
		if ( '' === $public_id || 64 !== strlen( $token ) ) { return 0; }
		$order = $wpdb->get_row( $wpdb->prepare( 'SELECT order_id,access_token_hash,access_expires_at FROM %i WHERE public_id=%s', $wpdb->prefix . 'wpcap_orders', $public_id ) );
		if ( ! $order || ! $order->access_expires_at || $order->access_expires_at <= \PassCaptain\Clock::mysql() || ! hash_equals( (string) $order->access_token_hash, hash( 'sha256', $token ) ) ) { return 0; }
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_invoices', (int) $order->order_id ) );
	}

	/**
	 * Invoice ID of an order for the logged-in account (contract 1.14.0): the counterpart of for_order_access() for
	 * links in "Mein Konto → Tickets" (location account_tickets, no access token). 0 unless $user_id is logged in
	 * (the current user) and the order is listed in that account.
	 *
	 * @param string $public_id Public order ID (context order_public_id).
	 * @param int    $user_id   Context user_id; must be the current user.
	 */
	public static function for_account_user( $public_id, $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id || ! function_exists( 'get_current_user_id' ) || get_current_user_id() !== $user_id ) { return 0; }
		$order_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM %i WHERE public_id=%s', $wpdb->prefix . 'wpcap_orders', sanitize_text_field( (string) $public_id ) ) );
		if ( ! $order_id || ! \PassCaptain\AccountTickets::user_has_order( $user_id, $order_id ) ) { return 0; }
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d ORDER BY invoice_id LIMIT 1', $wpdb->prefix . 'wpcap_invoices', $order_id ) );
	}

	/**
	 * Whether the current user may see a document in the admin (finance roles; order managers of every
	 * event of the order; settlements: finance or the organizer's linked users for finalized ones).
	 */
	public static function current_user_can_view( $id, $type = 'invoice' ) {
		global $wpdb;
		$id = absint( $id );
		if ( 'settlement' === $type ) {
			return Settlements::can_view( Settlements::get( $id ) );
		}
		$order_id = in_array( $type, array( 'correction', self::TYPE_CORRECTION_REVERSAL ), true )
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT i.order_id FROM %i c INNER JOIN %i i ON i.invoice_id=c.invoice_id WHERE c.credit_note_id=%d', $wpdb->prefix . 'wpcap_credit_notes', $wpdb->prefix . 'wpcap_invoices', $id ) )
			: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM %i WHERE invoice_id=%d', $wpdb->prefix . 'wpcap_invoices', $id ) );
		return $order_id && \PassCaptain\Printing\InvoicePdf::can_view_order_finance( $order_id );
	}

	/* ------------------------------------------------------------------ Hooks fired by the core */

	/** Fires wp_pass_captain_invoice_created_v1 (after the document's transaction was committed). */
	public static function created( $id, $type, array $context = array() ) {
		try {
			do_action( 'wp_pass_captain_invoice_created_v1', absint( $id ), (string) $type, $context );
		} catch ( \Throwable $e ) {
			Log::warning( 'invoice_created_hook_failed', 'A callback of wp_pass_captain_invoice_created_v1 failed.', array( 'id' => absint( $id ), 'type' => (string) $type, 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * Extra attachments for the mail that carries a document. Files are temporary: the core deletes them
	 * after sending (use temp_file()). Only readable files are kept.
	 *
	 * @return string[]
	 */
	public static function mail_attachments( $id, $type, array $context = array() ) {
		$files = apply_filters( 'wp_pass_captain_invoice_mail_attachments_v1', array(), absint( $id ), (string) $type, $context );
		$out = array();
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( is_string( $file ) && '' !== $file && is_file( $file ) && is_readable( $file ) ) { $out[] = $file; }
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * wpcap_ticket_mail filter (priority 30): attachments of add-ons for the order's invoice, if the order has
	 * one when the ticket mail is sent (paid orders with automatic invoices always do).
	 */
	public static function filter_ticket_mail( $mail, $order = null ) {
		if ( ! is_array( $mail ) || ! is_object( $order ) || empty( $order->order_id ) ) { return $mail; }
		global $wpdb;
		$invoice_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_invoices', (int) $order->order_id ) );
		if ( ! $invoice_id ) { return $mail; }
		$files = self::mail_attachments( $invoice_id, 'invoice', array( 'mail' => 'tickets', 'order_id' => (int) $order->order_id ) );
		if ( $files ) { $mail['attachments'] = array_values( array_unique( array_merge( (array) ( $mail['attachments'] ?? array() ), $files ) ) ); }
		return $mail;
	}

	/** Attachments for the refund confirmation of a refund with a correction document. */
	public static function correction_mail_attachments( $refund_id, $order_id ) {
		global $wpdb;
		$credit_note_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT credit_note_id FROM %i WHERE refund_id=%d', $wpdb->prefix . 'wpcap_credit_notes', absint( $refund_id ) ) );
		return $credit_note_id ? self::mail_attachments( $credit_note_id, 'correction', array( 'mail' => 'refund_confirmation', 'order_id' => absint( $order_id ), 'refund_id' => absint( $refund_id ) ) ) : array();
	}

	/**
	 * Writes a temporary file (unguessable private directory; kept for the mail TTL, see TempFiles::track_attachment()) for a mail
	 * attachment, e.g. an XML e-invoice. Returns the path or '' on failure.
	 */
	public static function temp_file( $filename, $contents ) {
		$filename = sanitize_file_name( (string) $filename );
		$dir = TempFiles::private_dir();
		if ( '' === $filename || ! $dir ) { return ''; }
		$file = $dir . '/' . $filename;
		TempFiles::track_attachment( $file, $dir ); // N06: kept for queued mails (TTL).
		return TempFiles::put( $file, (string) $contents ) ? $file : '';
	}

	/**
	 * Extra links of add-ons for a document. Each link: label (text), url (http(s) or site-relative), optional
	 * download (bool). Invalid entries are dropped.
	 *
	 * @param array $context audience (admin|customer), location (admin_order|portal|invoice_view|settlement_view|
	 *                       account_tickets), order_id, order_public_id, access_token (customer audience; '' in
	 *                       account_tickets), user_id (account_tickets only; check with for_account_user()).
	 * @return array<int,array{label:string,url:string,download:bool}>
	 */
	public static function links( $id, $type, array $context ) {
		$links = apply_filters( 'wp_pass_captain_invoice_links_v1', array(), absint( $id ), (string) $type, $context );
		$out = array();
		foreach ( is_array( $links ) ? $links : array() as $link ) {
			if ( ! is_array( $link ) ) { continue; }
			$label = sanitize_text_field( (string) ( $link['label'] ?? '' ) );
			$url = trim( (string) ( $link['url'] ?? '' ) );
			if ( '' === $label || ! preg_match( '#^(https?://|/(?!/))#i', $url ) ) { continue; }
			$out[] = array( 'label' => $label, 'url' => esc_url_raw( $url ), 'download' => ! empty( $link['download'] ) );
		}
		return $out;
	}

	/** Escaped HTML list of the extra links ('' without links). */
	public static function links_html( $id, $type, array $context, $separator = '<br>' ) {
		$parts = array();
		foreach ( self::links( $id, $type, $context ) as $link ) {
			$parts[] = '<a class="wpcap-invoice-link" href="' . esc_attr( $link['url'] ) . '"' . ( $link['download'] ? ' download' : '' ) . ' rel="noopener">' . esc_html( $link['label'] ) . '</a>';
		}
		return $parts ? '<span class="wpcap-invoice-links">' . implode( $separator, $parts ) . '</span>' : '';
	}

	/* ------------------------------------------------------------------ Builders */

	private static function invoice( $id ) {
		global $wpdb;
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT i.*,o.public_id AS order_public_id FROM %i i LEFT JOIN %i o ON o.order_id=i.order_id WHERE i.invoice_id=%d', $wpdb->prefix . 'wpcap_invoices', $wpdb->prefix . 'wpcap_orders', $id ) );
		if ( ! $invoice ) { return null; }
		$snapshot = (array) json_decode( (string) $invoice->buyer_snapshot, true );
		$currency = (string) $invoice->currency;
		$lines = array();
		$position = 0;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id=%d ORDER BY invoice_line_id', $wpdb->prefix . 'wpcap_invoice_lines', $id ) );
		// PASS-INV-15: service dates per line (stored with the invoice since contract 1.2.0, in line order).
		$service_dates = array_values( (array) ( $snapshot['service_dates'] ?? array() ) );
		foreach ( $rows as $row ) {
			$gross = (int) $row->total_minor;
			$vat = (int) $row->tax_minor;
			$dates = (array) ( $service_dates[ $position ] ?? array() );
			$lines[] = array(
				'service_date' => (string) ( $dates['start'] ?? '' ),
				'service_date_end' => (string) ( $dates['end'] ?? ( $dates['start'] ?? '' ) ),
				'position' => ++$position,
				'description' => (string) $row->description,
				'quantity' => (int) $row->quantity,
				'unit_gross_minor' => (int) $row->unit_minor,
				'discount_minor' => (int) $row->discount_minor,
				'net_minor' => $gross - $vat,
				'vat_rate' => (float) $row->tax_rate,
				'vat_minor' => $vat,
				'gross_minor' => $gross,
			);
		}
		$voucher_minor = 0;
		foreach ( (array) ( $snapshot['payments']['vouchers'] ?? array() ) as $voucher ) {
			if ( \PassCaptain\Integrations\Vouchers\Checkout::PURPOSE_MULTI === ( $voucher['purpose'] ?? '' ) ) { $voucher_minor += (int) ( $voucher['amount_minor'] ?? 0 ); }
		}
		$gross = (int) $invoice->total_minor;
		$vat = (int) $invoice->tax_minor;
		list( $service_date, $service_period ) = self::service_period( $lines, (int) $invoice->order_id );
		return array(
			'version' => self::VERSION,
			'id' => (int) $invoice->invoice_id,
			'type' => 'invoice',
			'number' => (string) $invoice->invoice_number,
			'date' => self::local_date( $invoice->issued_at ),
			'issued_at' => self::iso( $invoice->issued_at ),
			'service_date' => $service_date,
			'service_period' => $service_period,
			'status' => (string) $invoice->status,
			'currency' => $currency,
			'currency_decimals' => Localization::currency_decimals( $currency ),
			'sales_model' => (string) ( $snapshot['sales_model'] ?? '' ),
			'seller' => self::seller_party( (array) ( $snapshot['seller'] ?? \PassCaptain\Invoices::seller() ) ),
			'buyer' => self::buyer_party( $snapshot ),
			'agent' => empty( $snapshot['agent'] ) ? null : self::seller_party( (array) $snapshot['agent'] ),
			'lines' => $lines,
			'vat_breakdown' => self::breakdown( $lines ),
			'totals' => array( 'net_minor' => $gross - $vat, 'vat_minor' => $vat, 'gross_minor' => $gross, 'discount_minor' => (int) ( $snapshot['discount_minor'] ?? 0 ), 'voucher_payments_minor' => $voucher_minor, 'paid_minor' => $gross, 'due_minor' => 0 ),
			'references' => array( 'order_id' => (int) $invoice->order_id, 'order_public_id' => (string) $invoice->order_public_id, 'buyer_reference' => (string) ( $snapshot['po_number'] ?? '' ), 'terms_version' => (string) ( $snapshot['terms_version'] ?? '' ) ),
			'notes' => array_values( array_map( 'strval', \PassCaptain\Invoices::seller_notes( $snapshot ) ) ),
			// Swiss QR-bill payment data (SET-PC-42; owner decision 07.12.2026: for ZUGFeRD/XRechnung of add-ons):
			// the data of the payment part, independent of the payment state (payable = still shown on the
			// invoice view); null when the invoice has no QR-bill at all.
			'swiss_qr' => self::swiss_qr( \PassCaptain\Payments\SwissQrBill::invoice_data( $invoice, (array) ( $snapshot['seller'] ?? \PassCaptain\Invoices::seller() ), $snapshot ) ),
			// SET-PC-14: layout and mandatory data frozen with the invoice (language, logo, footer, payment term and
			// note, seller identifiers); null for invoices issued without one (additive, contract minor version).
			'layout' => self::layout( $snapshot, (string) $invoice->invoice_number, true ),
			'corrections' => array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT credit_note_id FROM %i WHERE invoice_id=%d ORDER BY credit_note_id', $wpdb->prefix . 'wpcap_credit_notes', $id ) ) ),
			// P2-05: ids (= credit_note_id) of the reversal documents of its corrections.
			'correction_reversals' => \PassCaptain\Invoices::credit_reversal_ready()
				? array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT credit_note_id FROM %i WHERE invoice_id=%d AND reversal_number<>'' ORDER BY credit_note_id", $wpdb->prefix . 'wpcap_credit_notes', $id ) ) )
				: array(),
		);
	}

	/**
	 * Reversal state of a credit note row: reversal document (reversal_number, schema 3.10.11) or the
	 * former marking (status voided, voided_at). Rows of a deferred upgrade have neither column.
	 *
	 * @return array{reversed:bool,number:string,at:string}
	 */
	private static function reversal_state( $credit ) {
		$number = (string) ( $credit->reversal_number ?? '' );
		if ( '' !== $number ) {
			return array( 'reversed' => true, 'number' => $number, 'at' => self::iso( (string) ( $credit->reversed_at ?? '' ) ) );
		}
		if ( 'voided' === (string) ( $credit->status ?? '' ) ) {
			return array( 'reversed' => true, 'number' => '', 'at' => self::iso( (string) ( $credit->voided_at ?? '' ) ) );
		}
		return array( 'reversed' => false, 'number' => '', 'at' => '' );
	}

	private static function correction( $id ) {
		global $wpdb;
		$credit = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE credit_note_id=%d', $wpdb->prefix . 'wpcap_credit_notes', $id ) );
		if ( ! $credit ) { return null; }
		$invoice = self::invoice( (int) $credit->invoice_id );
		if ( ! $invoice ) { return null; }
		$reversal = self::reversal_state( $credit );
		$refund = $wpdb->get_row( $wpdb->prepare( 'SELECT refund_id,reason FROM %i WHERE refund_id=%d', $wpdb->prefix . 'wpcap_refunds', (int) $credit->refund_id ) );
		$gross = (int) $credit->total_minor;
		$vat = (int) $credit->tax_minor;
		// Per VAT rate (P2-02): the same figures as print view, PDF and accounting export. Primary source
		// is the ledger wpcap_credit_note_lines (frozen at issue); it is used only when it adds up to the
		// header (gross and VAT), like Invoices::credit_rates() does with its stored breakdown. Otherwise
		// (documents from before the ledger, deferred upgrade, inconsistent rows) the breakdown of the
		// print view is used (Invoices::credit_rates(): stored rates or the same computation from the
		// refund). VAT is never apportioned by gross share, so a 0 % rate never receives VAT.
		$parts = array();
		$ledger = \PassCaptain\Invoices::credit_note_lines( array( (int) $credit->credit_note_id ) );
		foreach ( (array) ( $ledger[ (int) $credit->credit_note_id ] ?? array() ) as $row ) {
			$key = (string) ( (int) $row->tax_rate_bp / 100 );
			$parts[ $key ] = array( ( $parts[ $key ][0] ?? 0 ) + (int) $row->total_minor, ( $parts[ $key ][1] ?? 0 ) + (int) $row->tax_minor );
		}
		if ( $parts && ( array_sum( array_column( $parts, 0 ) ) !== $gross || array_sum( array_column( $parts, 1 ) ) !== $vat ) ) {
			$parts = array();
		}
		if ( ! $parts ) {
			foreach ( \PassCaptain\Invoices::credit_rates( $credit ) as $r ) {
				$key = (string) ( (int) $r['rate_bp'] / 100 );
				$parts[ $key ] = array( ( $parts[ $key ][0] ?? 0 ) + (int) $r['gross'], ( $parts[ $key ][1] ?? 0 ) + (int) $r['tax'] );
			}
		}
		$parts = $parts ? $parts : array( '0' => array( $gross, $vat ) );
		uksort( $parts, static function ( $a, $b ) { return (float) $a <=> (float) $b; } );
		// PASS-INV-15: service dates per correction line = the period of the invoice lines with that VAT rate
		// (the invoice period when no line has that rate); '' when unknown.
		$rate_dates = array();
		foreach ( $invoice['lines'] as $invoice_line ) {
			if ( '' === (string) $invoice_line['service_date'] ) { continue; }
			$key = number_format( (float) $invoice_line['vat_rate'], 2, '.', '' );
			$rate_dates[ $key ] = array(
				'start' => min( $rate_dates[ $key ]['start'] ?? $invoice_line['service_date'], $invoice_line['service_date'] ),
				'end' => max( $rate_dates[ $key ]['end'] ?? $invoice_line['service_date_end'], $invoice_line['service_date_end'] ),
			);
		}
		$lines = array();
		$position = 0;
		foreach ( $parts as $rate => $part ) {
			list( $part_gross, $part_vat ) = $part;
			$dates = $rate_dates[ number_format( (float) $rate, 2, '.', '' ) ] ?? $invoice['service_period'];
			$lines[] = array(
				'service_date' => (string) $dates['start'],
				'service_date_end' => (string) $dates['end'],
				'position' => ++$position,
				/* translators: %s: invoice number */
				'description' => sprintf( __( 'Korrektur zu Rechnung %s', 'pass-captain' ), $invoice['number'] ),
				'quantity' => 1,
				'unit_gross_minor' => -$part_gross,
				'discount_minor' => 0,
				'net_minor' => -( $part_gross - $part_vat ),
				'vat_rate' => (float) $rate,
				'vat_minor' => -$part_vat,
				'gross_minor' => -$part_gross,
			);
		}
		return array(
			'version' => self::VERSION,
			'id' => (int) $credit->credit_note_id,
			'type' => 'correction',
			'number' => (string) $credit->credit_note_number,
			'date' => self::local_date( $credit->issued_at ),
			'issued_at' => self::iso( $credit->issued_at ),
			'service_date' => $invoice['service_date'],
			'service_period' => $invoice['service_period'],
			// P2-05: "reversed" once the correction has a reversal document (or was voided before 3.10.11).
			'status' => $reversal['reversed'] ? self::STATUS_REVERSED : 'issued',
			'reversal_number' => $reversal['number'],
			'reversed_at' => $reversal['at'],
			'currency' => (string) $credit->currency,
			'currency_decimals' => Localization::currency_decimals( (string) $credit->currency ),
			'sales_model' => $invoice['sales_model'],
			'seller' => $invoice['seller'],
			'buyer' => $invoice['buyer'],
			'agent' => $invoice['agent'],
			'lines' => $lines,
			'vat_breakdown' => self::breakdown( $lines ),
			'totals' => array( 'net_minor' => -( $gross - $vat ), 'vat_minor' => -$vat, 'gross_minor' => -$gross, 'discount_minor' => 0, 'voucher_payments_minor' => 0, 'paid_minor' => 0, 'due_minor' => 0 ),
			'references' => array( 'order_id' => $invoice['references']['order_id'], 'order_public_id' => $invoice['references']['order_public_id'], 'buyer_reference' => $invoice['references']['buyer_reference'], 'invoice_id' => $invoice['id'], 'invoice_number' => $invoice['number'], 'invoice_date' => $invoice['date'], 'refund_id' => (int) $credit->refund_id, 'reason' => $refund ? (string) $refund->reason : '' ),
			'notes' => $invoice['notes'],
			// SET-PC-14: layout of the invoice, without payment term and note (a correction is not payable).
			'layout' => self::without_payment( $invoice['layout'] ),
			'lines_allocated' => count( $lines ) > 1,
		);
	}

	/**
	 * Reversal document of a correction (P2-05, "Stornobeleg"): own number (correction number range) and
	 * date, the lines of the correction with the opposite sign (positive), references to the correction and
	 * the invoice. null while the correction has no reversal document. Wording: legal review pending.
	 */
	private static function correction_reversal( $id ) {
		global $wpdb;
		if ( ! \PassCaptain\Invoices::credit_reversal_ready() ) { return null; }
		$credit = $wpdb->get_row( $wpdb->prepare( 'SELECT credit_note_id,reversal_number,reversed_at FROM %i WHERE credit_note_id=%d', $wpdb->prefix . 'wpcap_credit_notes', $id ) );
		if ( ! $credit || '' === (string) $credit->reversal_number ) { return null; }
		$correction = self::correction( $id );
		if ( ! $correction ) { return null; }
		$lines = array();
		foreach ( $correction['lines'] as $line ) {
			$lines[] = array_merge(
				$line,
				array(
					/* translators: %s: correction (credit note) number */
					'description' => sprintf( __( 'Storno der Rechnungskorrektur %s', 'pass-captain' ), $correction['number'] ),
					'unit_gross_minor' => -$line['unit_gross_minor'],
					'net_minor' => -$line['net_minor'],
					'vat_minor' => -$line['vat_minor'],
					'gross_minor' => -$line['gross_minor'],
				)
			);
		}
		$totals = $correction['totals'];
		foreach ( array( 'net_minor', 'vat_minor', 'gross_minor' ) as $key ) { $totals[ $key ] = -$totals[ $key ]; }
		return array(
			'version' => self::VERSION,
			'id' => (int) $credit->credit_note_id,
			'type' => self::TYPE_CORRECTION_REVERSAL,
			'number' => (string) $credit->reversal_number,
			'date' => self::local_date( $credit->reversed_at ),
			'issued_at' => self::iso( $credit->reversed_at ),
			'service_date' => $correction['service_date'],
			'service_period' => $correction['service_period'],
			'status' => 'issued',
			'currency' => $correction['currency'],
			'currency_decimals' => $correction['currency_decimals'],
			'sales_model' => $correction['sales_model'],
			'seller' => $correction['seller'],
			'buyer' => $correction['buyer'],
			'agent' => $correction['agent'],
			'lines' => $lines,
			'vat_breakdown' => self::breakdown( $lines ),
			'totals' => $totals,
			'references' => array_merge(
				$correction['references'],
				array(
					'correction_id' => (int) $correction['id'],
					'correction_number' => $correction['number'],
					'correction_date' => $correction['date'],
					'reversal_reason' => 'provider_refund_failed',
				)
			),
			'notes' => $correction['notes'],
			'layout' => $correction['layout'],
			'lines_allocated' => $correction['lines_allocated'],
		);
	}

	private static function settlement( $id ) {
		$s = Settlements::get( $id );
		if ( ! $s || 'draft' === $s->status ) { return null; }
		$snapshot = (array) json_decode( (string) $s->partner_snapshot, true );
		$totals = Settlements::decoded_totals( $s );
		$terms = (array) ( $totals['terms'] ?? array() );
		$currency = (string) $s->currency;
		$reverse_charge = ! empty( $totals['fee_reverse_charge'] );
		$rate = $reverse_charge ? 0.0 : (float) ( (int) ( $terms['fee_tax_rate_bp'] ?? 0 ) / 100 );
		$seller = (array) ( $snapshot['seller'] ?? SalesModel::platform_seller() );
		$supplier = (array) ( $snapshot['supplier'] ?? array( 'name' => (string) ( $snapshot['partner']['name'] ?? '' ), 'address' => (string) ( $snapshot['partner']['billing_address'] ?? '' ), 'vat_id' => (string) ( $snapshot['partner']['vat_id'] ?? '' ) ) );
		// P2-13: electronic address of the organizer (BT-49/BT-34) from the finalized snapshot.
		$supplier_email = sanitize_email( (string) ( $snapshot['partner']['contact_email'] ?? '' ) );
		$fee_net = array( 'commission' => (int) $s->commission_minor, 'fee' => (int) $s->fee_minor );
		$fee_vat = self::allocate( array_map( 'abs', $fee_net ), (int) $s->platform_fee_tax_minor );
		$labels = array(
			/* translators: %s: commission percent */
			'commission' => sprintf( __( 'Provision %s vom Nettoumsatz', 'pass-captain' ), number_format_i18n( (int) ( $terms['commission_bp'] ?? 0 ) / 100, 2 ) . ' %' ),
			'fee' => __( 'Ticketgebühren', 'pass-captain' ),
		);
		$lines = array();
		$position = 0;
		// PASS-INV-15: service period of the settlement document = the settled month (Settlements::service_period()),
		// on every line and – through the invoice rule (service_period()) – on the document.
		$month = Settlements::service_period( $s );
		foreach ( $fee_net as $key => $net ) {
			if ( 0 === $net ) { continue; }
			$vat = $fee_vat[ $key ] * ( $net < 0 ? -1 : 1 );
			$lines[] = array( 'position' => ++$position, 'description' => $labels[ $key ], 'quantity' => 1, 'unit_gross_minor' => $net + $vat, 'discount_minor' => 0, 'net_minor' => $net, 'vat_rate' => $rate, 'vat_minor' => $vat, 'gross_minor' => $net + $vat, 'service_date' => $month['start'], 'service_date_end' => $month['end'] );
		}
		list( $service_date, $service_period ) = self::service_period( array( array( 'service_date' => $month['start'], 'service_date_end' => $month['end'] ) ), 0 );
		$self_billing = null;
		if ( ! empty( $s->self_billing_number ) && is_array( $totals['self_billing'] ?? null ) ) {
			$sb = $totals['self_billing'];
			$sb_rates = array();
			foreach ( (array) ( $sb['rates'] ?? array() ) as $bp => $r ) {
				$sb_rates[] = array( 'vat_rate' => (float) ( (int) $bp / 100 ), 'net_minor' => (int) $r['net'], 'vat_minor' => (int) $r['tax'], 'gross_minor' => (int) $r['gross'] );
			}
			$self_billing = array(
				'number' => (string) $s->self_billing_number,
				'seller' => array_merge( self::seller_party( $supplier ), array( 'email' => $supplier_email ) ),
				'buyer' => self::seller_party( $seller ),
				'vat_breakdown' => $sb_rates,
				'totals' => array( 'net_minor' => (int) ( $sb['net'] ?? 0 ), 'vat_minor' => (int) ( $sb['tax'] ?? 0 ), 'gross_minor' => (int) ( $sb['gross'] ?? 0 ) ),
				'reverse_charge' => ! empty( $sb['reverse_charge'] ),
				'small_business' => ! empty( $sb['small_business'] ),
				// PASS-INV-15: the organizer's supply is settled for the same month.
				'service_date' => $service_date,
				'service_period' => $service_period,
			);
		}
		return array(
			'version' => self::VERSION,
			'id' => (int) $s->settlement_id,
			'type' => 'settlement',
			'number' => (string) $s->document_number,
			'date' => self::local_date( $s->finalized_at ? $s->finalized_at : $s->updated_at ),
			'issued_at' => self::iso( $s->finalized_at ? $s->finalized_at : $s->updated_at ),
			'service_date' => $service_date,
			'service_period' => $service_period,
			'status' => (string) $s->status,
			'currency' => $currency,
			'currency_decimals' => Localization::currency_decimals( $currency ),
			'sales_model' => (string) ( $snapshot['sales_model'] ?? ( $totals['sales_model'] ?? '' ) ),
			'seller' => self::seller_party( $seller ),
			'buyer' => array_merge( self::seller_party( $supplier ), array( 'email' => $supplier_email ) ),
			'agent' => null,
			'lines' => $lines,
			'vat_breakdown' => self::breakdown( $lines ),
			'totals' => array( 'net_minor' => (int) $s->platform_fee_net_minor, 'vat_minor' => (int) $s->platform_fee_tax_minor, 'gross_minor' => (int) $s->platform_fee_gross_minor, 'discount_minor' => 0, 'voucher_payments_minor' => 0, 'paid_minor' => 'paid' === $s->status ? (int) $s->platform_fee_gross_minor : 0, 'due_minor' => 0 ),
			'references' => array( 'settlement_id' => (int) $s->settlement_id, 'partner_id' => (int) $s->partner_id, 'period' => (string) $s->period, 'payment_reference' => (string) ( $s->payment_reference ?? '' ) ),
			'notes' => $reverse_charge ? array( SalesModel::reverse_charge_note() ) : array(),
			'settlement' => array(
				'document_type' => Settlements::document_type( $s ),
				'reverse_charge' => $reverse_charge,
				'ticket_revenue_gross_minor' => (int) $s->gross_minor,
				'ticket_revenue_vat_minor' => (int) $s->tax_minor,
				'payout_minor' => (int) $s->payout_minor,
				'self_billing' => $self_billing,
				// E18-3 (owner decision 07.12.2026): no-show fees of the organizer's events in the period – no ticket
				// revenue, not part of any amount of this document (orders, gross, tax, refunded, revenue … in minor units).
				'noshow_fees' => Settlements::noshow_payload( Settlements::noshow_fees( $s ) ),
			),
		);
	}

	/* ------------------------------------------------------------------ Helpers */

	/**
	 * SET-PC-14: layout of a document from the invoice snapshot, null without one: language ('' = language of
	 * the viewer), logo_id (media id, 0 = none), footer, payment_days, due_date (Y-m-d, '' = none),
	 * payment_terms (the printed payment line in the document language, '' = none) and seller_identifiers
	 * (list of label/value).
	 */
	private static function layout( array $snapshot, $number, $with_payment ) {
		if ( empty( $snapshot['layout'] ) || ! is_array( $snapshot['layout'] ) ) { return null; }
		$layout = \PassCaptain\InvoiceLayout::of( $snapshot );
		$terms = \PassCaptain\InvoiceLayout::in_locale( $layout, static function () use ( $layout, $number ) { return \PassCaptain\InvoiceLayout::payment_text( $layout, $number ); } );
		return self::without_payment( array(
			'language' => $layout['locale'],
			'logo_id' => $layout['logo'],
			'footer' => $layout['footer'],
			'payment_days' => $layout['payment_days'],
			'due_date' => $layout['due_date'],
			'payment_terms' => (string) $terms,
			'seller_identifiers' => $layout['seller_ids'],
		), ! $with_payment );
	}

	/** Layout without payment term and note (corrections and reversal documents); null stays null. */
	private static function without_payment( $layout, $strip = true ) {
		if ( ! is_array( $layout ) || ! $strip ) { return $layout; }
		return array_merge( $layout, array( 'payment_days' => 0, 'due_date' => '', 'payment_terms' => '' ) );
	}

	/** Seller-like party (free-text address split into lines). */
	private static function seller_party( array $seller ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $seller['address'] ?? '' ) ) as $line ) {
			if ( '' !== trim( $line ) ) { $lines[] = trim( $line ); }
		}
		return array(
			'name' => (string) ( $seller['name'] ?? '' ),
			'company' => '',
			'address_lines' => $lines,
			'street' => '',
			'postcode' => '',
			'city' => '',
			'country' => (string) ( $seller['country'] ?? '' ),
			'vat_id' => (string) ( $seller['vat_id'] ?? '' ),
			'tax_number' => (string) ( $seller['tax_number'] ?? '' ),
			'email' => '',
			'small_business' => ! empty( $seller['small_business'] ),
		);
	}

	/** Buyer from the invoice snapshot (structured billing data when given, else only the e-mail). */
	private static function buyer_party( array $snapshot ) {
		$name = trim( (string) ( $snapshot['name'] ?? trim( ( $snapshot['first_name'] ?? '' ) . ' ' . ( $snapshot['last_name'] ?? '' ) ) ) );
		return array(
			'name' => $name,
			'company' => (string) ( $snapshot['company'] ?? '' ),
			'address_lines' => Billing::address_lines( $snapshot ),
			'street' => (string) ( $snapshot['street'] ?? '' ),
			'postcode' => (string) ( $snapshot['postcode'] ?? '' ),
			'city' => (string) ( $snapshot['city'] ?? '' ),
			'country' => (string) ( $snapshot['country'] ?? '' ),
			'vat_id' => (string) ( $snapshot['vat_id'] ?? '' ),
			'tax_number' => '',
			'email' => (string) ( $snapshot['email'] ?? '' ),
			'small_business' => false,
		);
	}

	/** Net/VAT/gross per VAT rate of document lines (ascending rate). */
	private static function breakdown( array $lines ) {
		$rates = array();
		foreach ( $lines as $line ) {
			$key = (string) $line['vat_rate'];
			$rates[ $key ] = $rates[ $key ] ?? array( 'vat_rate' => (float) $line['vat_rate'], 'net_minor' => 0, 'vat_minor' => 0, 'gross_minor' => 0 );
			$rates[ $key ]['net_minor'] += (int) $line['net_minor'];
			$rates[ $key ]['vat_minor'] += (int) $line['vat_minor'];
			$rates[ $key ]['gross_minor'] += (int) $line['gross_minor'];
		}
		ksort( $rates, SORT_NUMERIC );
		return array_values( $rates );
	}

	/**
	 * Splits $total proportionally to $weights (largest remainder; parts sum up to $total exactly).
	 *
	 * @param array<string|int,int> $weights Non-negative weights.
	 * @return array<string|int,int>
	 */
	private static function allocate( array $weights, $total ) {
		$total = (int) $total;
		$sum = array_sum( array_map( 'intval', $weights ) );
		$parts = array_fill_keys( array_keys( $weights ), 0 );
		if ( ! $weights ) { return $parts; }
		if ( $sum <= 0 ) {
			$parts[ array_key_first( $parts ) ] = $total;
			return $parts;
		}
		$remainders = array();
		$assigned = 0;
		foreach ( $weights as $key => $weight ) {
			$exact = $total * (int) $weight / $sum;
			$parts[ $key ] = (int) floor( $exact );
			$remainders[ $key ] = $exact - $parts[ $key ];
			$assigned += $parts[ $key ];
		}
		arsort( $remainders );
		foreach ( array_keys( $remainders ) as $key ) {
			if ( $assigned >= $total ) { break; }
			++$parts[ $key ];
			++$assigned;
		}
		return $parts;
	}

	/**
	 * Invoice-level service date (PASS-INV-15): service_date = the single date when every line has the same
	 * start and end date, else ''; service_period = {start, end} over all lines (always set; '' when unknown).
	 * Invoices issued before the dates were stored fall back to the dates of the order's occurrences.
	 *
	 * @return array{0:string,1:array{start:string,end:string}}
	 */
	private static function service_period( array $lines, $order_id ) {
		$starts = array_filter( array_column( $lines, 'service_date' ) );
		$ends = array_filter( array_column( $lines, 'service_date_end' ) );
		if ( ! $starts && $order_id ) {
			global $wpdb;
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT o.starts_at,o.ends_at,o.timezone FROM %i oi INNER JOIN %i tt ON tt.ticket_type_id=oi.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE oi.order_id=%d', $wpdb->prefix . 'wpcap_order_items', $wpdb->prefix . 'wpcap_ticket_types', $wpdb->prefix . 'wpcap_occurrences', absint( $order_id ) ) );
			foreach ( $rows as $row ) {
				$dates = \PassCaptain\Invoices::service_dates_of( $row );
				if ( '' !== $dates['start'] ) { $starts[] = $dates['start']; $ends[] = $dates['end']; }
			}
		}
		if ( ! $starts ) { return array( '', array( 'start' => '', 'end' => '' ) ); }
		$period = array( 'start' => min( $starts ), 'end' => max( array_merge( $starts, $ends ) ) );
		return array( $period['start'] === $period['end'] ? $period['start'] : '', $period );
	}

	/**
	 * Stable shape of the Swiss QR-bill data (SwissQrBill::invoice_data(), already validated and filtered by
	 * wpcap_swiss_qr_bill_data), or null.
	 *
	 * @param array|null $bill Normalised QR-bill data (iban, creditor, debtor, amount_minor, currency, reference_type, reference, message, payable).
	 * @return array<string,mixed>|null
	 */
	private static function swiss_qr( $bill ) {
		if ( ! is_array( $bill ) ) { return null; }
		$party = static function ( $address ) {
			if ( ! is_array( $address ) || ! $address ) { return null; }
			return array(
				'name' => (string) ( $address['name'] ?? '' ),
				'street' => (string) ( $address['street'] ?? '' ),
				'building_number' => (string) ( $address['building'] ?? '' ),
				'postal_code' => (string) ( $address['postcode'] ?? '' ),
				'city' => (string) ( $address['town'] ?? '' ),
				'country' => strtoupper( (string) ( $address['country'] ?? '' ) ),
			);
		};
		return array(
			'iban' => (string) $bill['iban'],
			'reference_type' => (string) $bill['reference_type'],
			'reference' => (string) $bill['reference'],
			'amount_minor' => isset( $bill['amount_minor'] ) ? (int) $bill['amount_minor'] : null,
			'currency' => (string) $bill['currency'],
			'creditor' => $party( $bill['creditor'] ?? null ),
			'debtor' => $party( $bill['debtor'] ?? null ),
			'additional_information' => (string) ( $bill['message'] ?? '' ),
			'payable' => ! empty( $bill['payable'] ),
		);
	}

	private static function local_date( $utc ) {
		return '' !== (string) $utc ? wp_date( 'Y-m-d', strtotime( $utc . ' UTC' ), Format::site_timezone() ) : '';
	}

	private static function iso( $utc ) {
		return '' !== (string) $utc ? gmdate( 'c', strtotime( $utc . ' UTC' ) ) : '';
	}
}
