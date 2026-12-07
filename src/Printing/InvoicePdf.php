<?php
/**
 * Invoice and credit note PDFs built from the Invoices tables (same content as Invoices::render_html).
 * Admin download (admin-post wpcap_invoice_pdf), buyer download via the order access token
 * (?wpcap_invoice_pdf=<public_id>&wpcap_access=<token>) and optional ticket mail attachment.
 */
namespace PassCaptain\Printing;

use PassCaptain\Access;
use PassCaptain\Billing;
use PassCaptain\Invoices;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class InvoicePdf {
	/** Same rule as Invoices::can_view_order_finance(): finance roles globally, order managers per event. */
	public static function can_view_order_finance( $order_id ) {
		if ( current_user_can( 'manage_options' ) || ( current_user_can( Invoices::FINANCE_CAP ) && Access::order_in_scope( $order_id ) ) ) { return true; }
		global $wpdb;
		$event_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT o.event_id FROM %i oi INNER JOIN %i tt ON tt.ticket_type_id=oi.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE oi.order_id=%d', $wpdb->prefix . 'wpcap_order_items', $wpdb->prefix . 'wpcap_ticket_types', $wpdb->prefix . 'wpcap_occurrences', absint( $order_id ) ) );
		if ( ! $event_ids ) { return false; }
		foreach ( $event_ids as $event_id ) {
			if ( ! Access::can_access_event( (int) $event_id, 'wpcap_manage_orders' ) ) { return false; }
		}
		return Access::order_in_scope( $order_id );
	}

	private static function money( $minor, $currency ) {
		return \PassCaptain\Money::format( $minor, $currency );
	}

	private static function date( $utc ) {
		return \PassCaptain\Frontend\Format::local( $utc, null, 'date' );
	}

	/**
	 * Header block with seller data; returns the y position below it. SET-PC-14: the layout of the document
	 * adds the logo (top right) and the seller identifiers (below VAT ID and tax number).
	 */
	private static function header( PdfWriter $pdf, array $seller, array $layout = array() ) {
		$y = 790;
		$logo = ! empty( $layout['logo'] ) ? Templates::logo( (int) $layout['logo'] ) : null;
		if ( $logo ) { $pdf->image( 395, 752, 150, 60, $logo, 'right' ); }
		// Seller = platform (own_name) or organizer (agent model), see Invoices::seller_lines().
		$lines = array_merge( Invoices::seller_lines( $seller ), \PassCaptain\InvoiceLayout::seller_id_lines( $layout ) );
		$pdf->text( 50, $y, 12, (string) array_shift( $lines ), true );
		foreach ( $lines as $line ) {
			$y -= 13;
			$pdf->text( 50, $y, 9, $line );
		}
		return $y - 36;
	}

	/** Seller-side notes (agent "Vermittelt durch …", small business); returns the y position below them. */
	private static function seller_notes( PdfWriter $pdf, $y, array $snapshot ) {
		foreach ( Invoices::seller_notes( $snapshot ) as $note ) {
			foreach ( PdfWriter::wrap( $note, 9, 495 ) as $part ) {
				$pdf->text( 50, max( 60, $y ), 9, $part );
				$y -= 12;
			}
		}
		return $y;
	}

	/**
	 * Recipient block from the buyer snapshot (company, name, address, VAT ID, buyer reference,
	 * optionally the e-mail address); returns the y position of the last line.
	 */
	private static function recipient( PdfWriter $pdf, $y, array $snapshot, $with_email ) {
		$pdf->text( 50, $y, 10, __( 'Rechnungsempfänger:', 'pass-captain' ), true );
		$lines = array_merge( Billing::address_lines( $snapshot ), Billing::detail_lines( $snapshot ) );
		if ( $with_email && '' !== (string) ( $snapshot['email'] ?? '' ) ) { $lines[] = (string) $snapshot['email']; }
		foreach ( $lines as $line ) {
			foreach ( PdfWriter::wrap( $line, 10, 300 ) as $part ) {
				$y -= 13;
				$pdf->text( 50, $y, 10, $part );
			}
		}
		return $y;
	}

	/**
	 * Page of the reversal document of a credit note (P2-05, "Stornobeleg"; same content as
	 * Invoices::reversal_html(): own number and date, references, positive amounts per VAT rate).
	 * Wording: legal review pending (TODO P2-05).
	 */
	private static function reversal_page( PdfWriter $pdf, $credit, $invoice, array $seller, array $snapshot, callable $footer, array $layout = array() ) {
		$cur = (string) $credit->currency;
		$pdf->add_page( 595.28, 841.89 );
		$y = self::header( $pdf, $seller, $layout );
		$pdf->text( 50, $y, 18, _x( 'Stornobeleg', 'reversal of an invoice correction', 'pass-captain' ) . ' ' . $credit->reversal_number, true );
		$y -= 22;
		/* translators: 1: correction number, 2: correction date, 3: invoice number */
		$pdf->text( 50, $y, 10, sprintf( __( 'Storno der Rechnungskorrektur %1$s vom %2$s zu Rechnung %3$s', 'pass-captain' ), $credit->credit_note_number, self::date( (string) $credit->issued_at ), $invoice->invoice_number ) );
		$y -= 14;
		$pdf->text( 50, $y, 10, __( 'Datum:', 'pass-captain' ) . ' ' . self::date( (string) $credit->reversed_at ) . ' · ' . __( 'Empfänger:', 'pass-captain' ) . ' ' . ( $snapshot['email'] ?? '' ) );
		if ( Billing::address_lines( $snapshot ) ) { $y = self::recipient( $pdf, $y - 20, $snapshot, false ); }
		$y -= 18;
		$pdf->text( 50, $y, 10, __( 'Grund: Die Erstattung ist beim Zahlungsanbieter gescheitert; der Betrag wurde nicht zurückgezahlt.', 'pass-captain' ) );
		$y -= 36;
		$rates = Invoices::credit_rates( $credit );
		$pdf->line( 50, $y + 6, 545, $y + 6 );
		$y -= 10;
		$pdf->text( 50, $y, 9, __( 'Aufstellung nach Steuersätzen', 'pass-captain' ), true );
		$pdf->text( 330, $y, 9, __( 'Netto', 'pass-captain' ), true, 'right' );
		$pdf->text( 440, $y, 9, __( 'USt.', 'pass-captain' ), true, 'right' );
		$pdf->text( 545, $y, 9, __( 'Brutto', 'pass-captain' ), true, 'right' );
		foreach ( $rates as $r ) {
			$y -= 13;
			$pdf->text( 50, $y, 9, __( 'USt-Satz', 'pass-captain' ) . ' ' . Invoices::rate_label( $r['rate_bp'] ) );
			$pdf->text( 330, $y, 9, self::money( $r['net'], $cur ), false, 'right' );
			$pdf->text( 440, $y, 9, self::money( $r['tax'], $cur ), false, 'right' );
			$pdf->text( 545, $y, 9, self::money( $r['gross'], $cur ), false, 'right' );
		}
		$y -= 30;
		$rows = array( array( __( 'Nettobetrag', 'pass-captain' ), self::money( $credit->net_minor, $cur ), false ) );
		foreach ( $rates as $r ) {
			$rows[] = array( sprintf( /* translators: %s: VAT rate */ __( 'Umsatzsteuer %s %%', 'pass-captain' ), number_format_i18n( $r['rate_bp'] / 100, 2 ) ), self::money( $r['tax'], $cur ), false );
		}
		$rows[] = array( __( 'Stornobetrag', 'pass-captain' ), self::money( $credit->total_minor, $cur ), true );
		foreach ( $rows as $row ) {
			$pdf->text( 300, $y, 10, $row[0], $row[2] );
			$pdf->text( 545, $y, 10, $row[1], $row[2], 'right' );
			$y -= 16;
		}
		$footer( $pdf, $credit->reversal_number );
	}

	/**
	 * PDF for an invoice incl. its credit notes (each on its own page), or a single credit note.
	 *
	 * @return string PDF bytes or '' when not found.
	 */
	public static function render( $invoice_id, $credit_note_id = 0 ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$invoice = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id=%d', $p . 'wpcap_invoices', absint( $invoice_id ) ) );
		if ( ! $invoice ) { return ''; }
		$lines = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id=%d ORDER BY invoice_line_id', $p . 'wpcap_invoice_lines', $invoice->invoice_id ) );
		$credits = $credit_note_id
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id=%d AND credit_note_id=%d', $p . 'wpcap_credit_notes', $invoice->invoice_id, absint( $credit_note_id ) ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE invoice_id=%d ORDER BY credit_note_id', $p . 'wpcap_credit_notes', $invoice->invoice_id ) );
		if ( $credit_note_id && ! $credits ) { return ''; }
		$snapshot = (array) json_decode( (string) $invoice->buyer_snapshot, true );
		return self::render_document( $invoice, (array) $lines, (array) $credits, $snapshot, $credit_note_id );
	}

	/**
	 * PDF of an invoice document from its rows (render(); the layout preview of SET-PC-14 passes a sample
	 * invoice), in the language of its layout (InvoiceLayout::of()).
	 *
	 * @param object   $invoice        Invoice row.
	 * @param object[] $lines          Invoice lines.
	 * @param object[] $credits        Credit notes to print.
	 * @param array    $snapshot       Buyer snapshot of the invoice.
	 * @param int      $credit_note_id Only this credit note (0 = the invoice with all its credit notes).
	 * @return string PDF bytes.
	 */
	public static function render_document( $invoice, array $lines, array $credits, array $snapshot, $credit_note_id = 0 ) {
		$layout = \PassCaptain\InvoiceLayout::of( $snapshot );
		return (string) \PassCaptain\InvoiceLayout::in_locale( $layout, static function () use ( $invoice, $lines, $credits, $snapshot, $credit_note_id, $layout ) {
			return self::document_pdf( $invoice, $lines, $credits, $snapshot, $credit_note_id, $layout );
		} );
	}

	/** render_document() in the language of the document. */
	private static function document_pdf( $invoice, array $lines, array $credits, array $snapshot, $credit_note_id, array $layout ) {
		$seller = (array) ( $snapshot['seller'] ?? Invoices::seller() );
		$cur = $invoice->currency;
		$pdf = new PdfWriter();
		// Page label and rule above it keep the print margin (setting print_margin_mm); the text column
		// starts 50 pt (17.6 mm) from the edge, more than the largest allowed margin.
		$foot = max( 38.0, Templates::margin_mm() * PdfWriter::MM + 2 );
		// SET-PC-14: footer text of the layout (at most PDF_FOOTER_LINES lines, 7 pt) between the rule and the page label.
		$footer_lines = array();
		foreach ( \PassCaptain\InvoiceLayout::footer_lines( $layout ) as $footer_line ) {
			$footer_lines = array_merge( $footer_lines, PdfWriter::wrap( $footer_line, 7, 400 ) );
		}
		$footer_lines = array_slice( $footer_lines, 0, \PassCaptain\InvoiceLayout::PDF_FOOTER_LINES );
		$footer = static function ( PdfWriter $pdf, $page_label ) use ( $foot, $footer_lines ) {
			$rule = $foot + 12 + 8 * max( 0, count( $footer_lines ) - 1 );
			$pdf->line( 50, $rule, 545, $rule );
			$pdf->text( 545, $foot, 8, $page_label, false, 'right' );
			foreach ( $footer_lines as $i => $footer_line ) {
				$pdf->text( 50, $rule - 12 - 8 * $i, 7, $footer_line );
			}
		};

		if ( ! $credit_note_id ) {
			$pdf->add_page( 595.28, 841.89 );
			$y = self::header( $pdf, $seller, $layout );
			$pdf->text( 50, $y, 18, __( 'Rechnung', 'pass-captain' ) . ' ' . $invoice->invoice_number, true );
			$y -= 22;
			$pdf->text( 50, $y, 10, __( 'Rechnungsdatum:', 'pass-captain' ) . ' ' . self::date( $invoice->issued_at ) );
			$y -= 14;
			if ( Billing::address_lines( $snapshot ) ) {
				$y = self::recipient( $pdf, $y - 6, $snapshot, true );
			} else {
				$pdf->text( 50, $y, 10, __( 'Rechnungsempfänger:', 'pass-captain' ) . ' ' . ( $snapshot['email'] ?? '' ) );
			}
			$y -= 28;
			$cols = array( array( 50, 'left', __( 'Leistung', 'pass-captain' ) ), array( 330, 'right', __( 'Menge', 'pass-captain' ) ), array( 400, 'right', __( 'Einzelpreis', 'pass-captain' ) ), array( 455, 'right', __( 'Rabatt', 'pass-captain' ) ), array( 490, 'right', __( 'USt.', 'pass-captain' ) ), array( 545, 'right', __( 'Gesamt', 'pass-captain' ) ) );
			$table_header = static function ( $y ) use ( $pdf, $cols ) {
				foreach ( $cols as $c ) { $pdf->text( $c[0], $y, 9, $c[2], true, $c[1] ); }
				$pdf->line( 50, $y - 5, 545, $y - 5 );
				return $y - 18;
			};
			$y = $table_header( $y );
			$rates = Invoices::rate_summary( $lines );
			$page = 1;
			foreach ( $lines as $line ) {
				$desc = PdfWriter::wrap( $line->description, 9, 250 );
				if ( $y - 12 * count( $desc ) < 90 ) {
					$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page++ ) );
					$pdf->add_page( 595.28, 841.89 );
					$y = $table_header( 790 );
				}
				$pdf->text( 330, $y, 9, (string) (int) $line->quantity, false, 'right' );
				$pdf->text( 400, $y, 9, self::money( $line->unit_minor, $cur ), false, 'right' );
				$pdf->text( 455, $y, 9, self::money( $line->discount_minor, $cur ), false, 'right' );
				$pdf->text( 490, $y, 9, number_format_i18n( (float) $line->tax_rate, 2 ) . ' %', false, 'right' );
				$pdf->text( 545, $y, 9, self::money( $line->total_minor, $cur ), false, 'right' );
				foreach ( $desc as $d ) { $pdf->text( 50, $y, 9, $d ); $y -= 12; }
				$y -= 4;
			}
			// Totals block: VAT breakdown (net/tax/gross per rate) plus the sums.
			if ( $y < 130 + 28 * count( $rates ) ) {
				$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page++ ) );
				$pdf->add_page( 595.28, 841.89 );
				$y = 790;
			}
			$pdf->line( 50, $y + 6, 545, $y + 6 );
			$y -= 10;
			$pdf->text( 50, $y, 9, __( 'Aufstellung nach Steuersätzen', 'pass-captain' ), true );
			$pdf->text( 330, $y, 9, __( 'Netto', 'pass-captain' ), true, 'right' );
			$pdf->text( 440, $y, 9, __( 'USt.', 'pass-captain' ), true, 'right' );
			$pdf->text( 545, $y, 9, __( 'Brutto', 'pass-captain' ), true, 'right' );
			foreach ( $rates as $rate => $sum ) {
				$y -= 13;
				$pdf->text( 50, $y, 9, __( 'USt-Satz', 'pass-captain' ) . ' ' . number_format_i18n( (float) $rate, 2 ) . ' %' );
				$pdf->text( 330, $y, 9, self::money( $sum['net'], $cur ), false, 'right' );
				$pdf->text( 440, $y, 9, self::money( $sum['tax'], $cur ), false, 'right' );
				$pdf->text( 545, $y, 9, self::money( $sum['gross'], $cur ), false, 'right' );
			}
			$y -= 22;
			$pdf->line( 300, $y + 10, 545, $y + 10 );
			$pdf->text( 300, $y, 10, __( 'Nettobetrag', 'pass-captain' ) );
			$pdf->text( 545, $y, 10, self::money( (int) $invoice->total_minor - (int) $invoice->tax_minor, $cur ), false, 'right' );
			foreach ( $rates as $rate => $sum ) {
				$y -= 14;
				$pdf->text( 300, $y, 10, sprintf( /* translators: %s: VAT rate */ __( 'Umsatzsteuer %s %%', 'pass-captain' ), number_format_i18n( (float) $rate, 2 ) ) );
				$pdf->text( 545, $y, 10, self::money( $sum['tax'], $cur ), false, 'right' );
			}
			$y -= 18;
			$pdf->text( 300, $y, 11, __( 'Rechnungsbetrag', 'pass-captain' ), true );
			$pdf->text( 545, $y, 11, self::money( $invoice->total_minor, $cur ), true, 'right' );
			$y = self::payments( $pdf, $y, $invoice, $snapshot, $page, $footer );
			// SET-PC-14: payment term / note below the totals.
			$payment_text = \PassCaptain\InvoiceLayout::payment_text( $layout, (string) $invoice->invoice_number );
			if ( '' !== $payment_text ) {
				$parts = PdfWriter::wrap( $payment_text, 10, 495 );
				if ( $y - 30 - 13 * count( $parts ) < 90 ) {
					$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page++ ) );
					$pdf->add_page( 595.28, 841.89 );
					$y = 820;
				}
				$y -= 30;
				foreach ( $parts as $part ) {
					$pdf->text( 50, $y, 10, $part );
					$y -= 13;
				}
			}
			if ( Invoices::seller_notes( $snapshot ) && $y - 30 - 24 * count( Invoices::seller_notes( $snapshot ) ) < 60 ) {
				$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page++ ) );
				$pdf->add_page( 595.28, 841.89 );
				$y = 820;
			}
			$y = self::seller_notes( $pdf, $y - 30, $snapshot );
			$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page ) );
			// SET-PC-42: Swiss QR-bill (receipt and payment part) on its own page while a bank transfer is open.
			$qr_bill = \PassCaptain\Payments\SwissQrBill::for_invoice( $invoice, $seller, $snapshot );
			if ( $qr_bill ) {
				$pdf->add_page( 595.28, 841.89 );
				self::qr_bill( $pdf, $qr_bill );
			}
		}

		foreach ( $credits as $credit ) {
			$pdf->add_page( 595.28, 841.89 );
			$y = self::header( $pdf, $seller, $layout );
			$pdf->text( 50, $y, 18, __( 'Rechnungskorrektur', 'pass-captain' ) . ' ' . $credit->credit_note_number, true );
			$y -= 22;
			$pdf->text( 50, $y, 10, sprintf( /* translators: 1: invoice number, 2: invoice date */ __( 'Korrektur zu Rechnung %1$s vom %2$s', 'pass-captain' ), $invoice->invoice_number, self::date( $invoice->issued_at ) ) );
			$y -= 14;
			$pdf->text( 50, $y, 10, __( 'Datum:', 'pass-captain' ) . ' ' . self::date( $credit->issued_at ) . ' · ' . __( 'Empfänger:', 'pass-captain' ) . ' ' . ( $snapshot['email'] ?? '' ) );
			if ( Billing::address_lines( $snapshot ) ) { $y = self::recipient( $pdf, $y - 20, $snapshot, false ); }
			if ( 'voided' === ( $credit->status ?? '' ) ) {
				$y -= 18;
				$pdf->text( 50, $y, 10, sprintf( /* translators: %s: date */ __( 'Storniert am %s: Die Erstattung ist beim Zahlungsanbieter fehlgeschlagen; der Betrag wurde nicht zurückgezahlt.', 'pass-captain' ), self::date( (string) $credit->voided_at ) ), true );
			}
			if ( '' !== (string) ( $credit->reversal_number ?? '' ) ) {
				$y -= 18;
				$pdf->text( 50, $y, 10, sprintf( /* translators: 1: reversal document number, 2: date */ __( 'Storniert durch Beleg %1$s vom %2$s (Erstattung beim Zahlungsanbieter gescheitert)', 'pass-captain' ), $credit->reversal_number, self::date( (string) $credit->reversed_at ) ), true );
			}
			$y -= 36;
			// VAT breakdown per rate (net/tax/gross), like the invoice.
			$credit_rates = Invoices::credit_rates( $credit );
			$pdf->line( 50, $y + 6, 545, $y + 6 );
			$y -= 10;
			$pdf->text( 50, $y, 9, __( 'Aufstellung nach Steuersätzen', 'pass-captain' ), true );
			$pdf->text( 330, $y, 9, __( 'Netto', 'pass-captain' ), true, 'right' );
			$pdf->text( 440, $y, 9, __( 'USt.', 'pass-captain' ), true, 'right' );
			$pdf->text( 545, $y, 9, __( 'Brutto', 'pass-captain' ), true, 'right' );
			foreach ( $credit_rates as $r ) {
				$y -= 13;
				$pdf->text( 50, $y, 9, __( 'USt-Satz', 'pass-captain' ) . ' ' . Invoices::rate_label( $r['rate_bp'] ) );
				$pdf->text( 330, $y, 9, '-' . self::money( $r['net'], $credit->currency ), false, 'right' );
				$pdf->text( 440, $y, 9, '-' . self::money( $r['tax'], $credit->currency ), false, 'right' );
				$pdf->text( 545, $y, 9, '-' . self::money( $r['gross'], $credit->currency ), false, 'right' );
			}
			$y -= 30;
			$rows = array( array( __( 'Nettobetrag', 'pass-captain' ), '-' . self::money( $credit->net_minor, $credit->currency ), false ) );
			foreach ( $credit_rates as $r ) {
				$rows[] = array( sprintf( /* translators: %s: VAT rate */ __( 'Umsatzsteuer %s %%', 'pass-captain' ), number_format_i18n( $r['rate_bp'] / 100, 2 ) ), '-' . self::money( $r['tax'], $credit->currency ), false );
			}
			$rows[] = array( __( 'Korrekturbetrag', 'pass-captain' ), '-' . self::money( $credit->total_minor, $credit->currency ), true );
			foreach ( $rows as $r ) {
				$pdf->text( 300, $y, 10, $r[0], $r[2] );
				$pdf->text( 545, $y, 10, $r[1], $r[2], 'right' );
				$y -= 16;
			}
			$footer( $pdf, $credit->credit_note_number );
			if ( '' !== (string) ( $credit->reversal_number ?? '' ) ) {
				self::reversal_page( $pdf, $credit, $invoice, $seller, $snapshot, $footer, $layout );
			}
		}
		return $pdf->output( $credit_note_id ? $credits[0]->credit_note_number : $invoice->invoice_number );
	}

	/** Invoice id of an order (issuing it when the order is paid but has none yet, like the core print view). */
	public static function invoice_for_order( $order_id, $issue = true ) {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_invoices', absint( $order_id ) ) );
		if ( $id || ! $issue ) { return $id; }
		$result = Invoices::issue_for_order( $order_id );
		return is_wp_error( $result ) ? $result : (int) $result['invoice_id'];
	}

	/** Admin download: admin-post.php?action=wpcap_invoice_pdf&order_id=…[&credit_note_id=…] */
	public static function handle_admin_download() {
		$order_id = absint( $_GET['order_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only download, capability and scope checked.
		$credit_note_id = absint( $_GET['credit_note_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $order_id || ! self::can_view_order_finance( $order_id ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		// Downloading an existing invoice is read-only; issuing a new invoice number is a state change
		// and needs a nonce (same as Invoices::handle_admin_print). Link: wp_nonce_url( …, 'wpcap_issue_invoice_' . $order_id ).
		if ( ! $credit_note_id && ! self::invoice_for_order( $order_id, false ) ) { check_admin_referer( 'wpcap_issue_invoice_' . $order_id ); }
		$result = self::admin_pdf( $order_id, $credit_note_id );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 400 ) );
		}
		\PassCaptain\Privacy\AccessLog::export( 'invoice_pdf', 'order', $order_id, array( 'credit_note_id' => $credit_note_id ) );
		\PassCaptain\Reports\Scope::send_download( $result['pdf'], $result['filename'], 'application/pdf' );
	}

	/** @return array{pdf:string,filename:string}|\WP_Error */
	public static function admin_pdf( $order_id, $credit_note_id = 0 ) {
		if ( ! $order_id || ! self::can_view_order_finance( $order_id ) ) {
			return new \WP_Error( 'wpcap_forbidden', __( 'Keine Berechtigung.', 'pass-captain' ), array( 'status' => 403 ) );
		}
		$invoice_id = self::invoice_for_order( $order_id, ! $credit_note_id );
		if ( is_wp_error( $invoice_id ) ) { return new \WP_Error( $invoice_id->get_error_code(), $invoice_id->get_error_message(), array( 'status' => 409 ) ); }
		$pdf = $invoice_id ? self::render( $invoice_id, $credit_note_id ) : '';
		if ( '' === $pdf ) { return new \WP_Error( 'wpcap_invoice_missing', __( 'Beleg nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ); }
		return array( 'pdf' => $pdf, 'filename' => self::filename( $invoice_id, $credit_note_id ) );
	}

	private static function filename( $invoice_id, $credit_note_id ) {
		global $wpdb;
		$number = $credit_note_id
			? $wpdb->get_var( $wpdb->prepare( 'SELECT credit_note_number FROM %i WHERE credit_note_id=%d', $wpdb->prefix . 'wpcap_credit_notes', $credit_note_id ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_number FROM %i WHERE invoice_id=%d', $wpdb->prefix . 'wpcap_invoices', $invoice_id ) );
		return ( $credit_note_id ? 'rechnungskorrektur-' : 'rechnung-' ) . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $number ) . '.pdf';
	}

	/**
	 * Buyer download with the personal order link (same check as Invoices::maybe_render_customer_invoice).
	 *
	 * @return array{pdf:string,filename:string}|\WP_Error
	 */
	public static function customer_pdf( $public_id, $token ) {
		global $wpdb;
		$public_id = sanitize_text_field( \PassCaptain\Security\Input::text( $public_id ) );
		$token = \PassCaptain\Security\Input::hex( $token );
		$denied = new \WP_Error( 'wpcap_not_found', __( 'Nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) );
		if ( '' === $public_id || 64 !== strlen( $token ) ) { return $denied; }
		$order = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE public_id=%s', $wpdb->prefix . 'wpcap_orders', $public_id ) );
		if ( ! \PassCaptain\Orders::access_matches( $order, $token ) ) { return $denied; }
		$invoice_id = self::invoice_for_order( $order->order_id, false );
		if ( ! $invoice_id ) { return $denied; }
		return array( 'pdf' => self::render( $invoice_id ), 'filename' => self::filename( $invoice_id, 0 ) );
	}

	/** template_redirect: ?wpcap_invoice_pdf=<public_id>&wpcap_access=<token> */
	public static function maybe_customer_download() {
		if ( ! isset( $_GET['wpcap_invoice_pdf'] ) ) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// A283: personal download, also the 404 answer – never stored by a page cache or CDN.
		\PassCaptain\PageCache::no_store( 'invoice_pdf' );
		$public_id = sanitize_text_field( \PassCaptain\Security\Input::text( wp_unslash( $_GET['wpcap_invoice_pdf'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
		$from_url = \PassCaptain\Security\Input::hex( wp_unslash( $_GET['wpcap_access'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
		// Without token in the URL: the order's short-lived access cookie (Security\AccessCookie, SEC-7).
		$token = '' !== $from_url || '' === $public_id ? $from_url : \PassCaptain\Security\AccessCookie::resolve( 'order', $public_id );
		if ( '' === $token && '' !== $public_id && \PassCaptain\Security\AccessCookie::marker_present() ) { \PassCaptain\Security\AccessCookie::blocked_page(); }
		$result = self::customer_pdf( $public_id, $token );
		if ( is_wp_error( $result ) ) { status_header( 404 ); \PassCaptain\Http::end(); }
		if ( '' !== $from_url ) { \PassCaptain\Security\AccessCookie::exchange( 'order', $public_id, $from_url, add_query_arg( 'wpcap_invoice_pdf', $public_id, home_url( '/' ) ) ); }
		\PassCaptain\Security\PrivatePage::send(); // No cache copy, no framing, no indexing (secret link).
		\PassCaptain\Reports\Scope::send_download( $result['pdf'], $result['filename'], 'application/pdf' );
	}

	/** wpcap_ticket_mail filter: attaches the invoice PDF when enabled and an invoice exists (or auto_invoice is on). */
	public static function attach_to_ticket_mail( $mail, $order = null, $issued = array() ) {
		if ( ! is_array( $mail ) || ! $order || ! Settings::get( 'print_attach_invoice_pdf' ) ) { return $mail; }
		$invoice_id = self::invoice_for_order( (int) $order->order_id, (bool) Settings::get( 'auto_invoice' ) );
		if ( ! $invoice_id || is_wp_error( $invoice_id ) ) { return $mail; }
		// Unguessable private directory per mail (the attachment keeps its readable file name). The core
		// deletes the attachment after wp_mail(); the directory (and the file, should sending abort) is
		// removed at shutdown at the latest.
		$dir = \PassCaptain\TempFiles::private_dir();
		if ( ! $dir ) { return $mail; }
		$file = $dir . '/' . self::filename( $invoice_id, 0 );
		self::$temp_files[] = array( $file, $dir );
		if ( 1 === count( self::$temp_files ) ) { register_shutdown_function( array( __CLASS__, 'cleanup_temp_files' ) ); }
		if ( \PassCaptain\TempFiles::put( $file, self::render( $invoice_id ) ) ) {
			$mail['attachments'] = array_merge( (array) ( $mail['attachments'] ?? array() ), array( $file ) );
		} else {
			self::cleanup_temp_files();
		}
		return $mail;
	}

	/** @var array<int,array{0:string,1:string}> Temporary attachment files and their directories. */
	private static $temp_files = array();

	/** Removes temporary invoice attachments and their directories (idempotent). */
	public static function cleanup_temp_files() {
		// A626: kept for mail queue plugins until the cleanup sweep (Mail\TempFiles), unless the TTL is 0.
		\PassCaptain\Mail\TempFiles::release( array_column( self::$temp_files, 0 ), array_column( self::$temp_files, 1 ) );
		self::$temp_files = array();
	}



	/**
	 * SET-PC-42: receipt and payment part of the Swiss QR-bill at the bottom of the page (A6 landscape,
	 * 210 × 105 mm; receipt 62 mm, payment part 148 mm; Swiss QR Code 46 mm with the Swiss cross 7 mm).
	 *
	 * @param array $data SwissQrBill::for_invoice().
	 */
	private static function qr_bill( PdfWriter $pdf, array $data ) {
		$mm = PdfWriter::MM;
		$top = static function ( $from_top_mm ) use ( $mm ) { return ( 105 - $from_top_mm ) * $mm; };
		$pdf->line( 0, 105 * $mm, 595.28, 105 * $mm, 0.0 );
		$pdf->line( 62 * $mm, 0, 62 * $mm, 105 * $mm, 0.0 );
		$pdf->text( 5 * $mm, $top( 3 ), 7, __( 'Vor der Einzahlung abzutrennen', 'pass-captain' ) );
		$creditor = array( \PassCaptain\Payments\SwissQrBill::format_iban( $data['iban'] ) );
		$creditor[] = (string) $data['creditor']['name'];
		$street = trim( ( $data['creditor']['street'] ?? '' ) . ' ' . ( $data['creditor']['building'] ?? '' ) );
		if ( '' !== $street ) { $creditor[] = $street; }
		$creditor[] = trim( $data['creditor']['postcode'] . ' ' . $data['creditor']['town'] );
		$debtor = array();
		if ( $data['debtor'] ) {
			$debtor[] = (string) $data['debtor']['name'];
			$dstreet = trim( ( $data['debtor']['street'] ?? '' ) . ' ' . ( $data['debtor']['building'] ?? '' ) );
			if ( '' !== $dstreet ) { $debtor[] = $dstreet; }
			$debtor[] = trim( $data['debtor']['postcode'] . ' ' . $data['debtor']['town'] );
		}
		$reference = '' !== $data['reference'] ? \PassCaptain\Payments\SwissQrBill::format_reference( $data['reference_type'], $data['reference'] ) : '';
		$amount = \PassCaptain\Payments\SwissQrBill::format_amount( $data['amount_minor'], $data['currency'] );
		$block = static function ( $x, $y, $width, $heading, array $lines, $head_size, $size ) use ( $pdf ) {
			if ( ! $lines ) { return $y; }
			$pdf->text( $x, $y, $head_size, $heading, true );
			$y -= $size + 1;
			foreach ( $lines as $line ) {
				foreach ( PdfWriter::wrap( $line, $size, $width ) as $part ) {
					$pdf->text( $x, $y, $size, $part );
					$y -= $size + 1;
				}
			}
			return $y - $size * 0.9;
		};
		$corners = static function ( $x, $y, $w, $h ) use ( $pdf, $mm ) {
			$c = 3 * $mm;
			foreach ( array( array( $x, $y + $h, 1, -1 ), array( $x + $w, $y + $h, -1, -1 ), array( $x, $y, 1, 1 ), array( $x + $w, $y, -1, 1 ) ) as $p ) {
				$pdf->line( $p[0], $p[1], $p[0] + $p[2] * $c, $p[1], 0.0 );
				$pdf->line( $p[0], $p[1], $p[0], $p[1] + $p[3] * $c, 0.0 );
			}
		};
		// Receipt.
		$x = 5 * $mm;
		$pdf->text( $x, $top( 10 ), 11, __( 'Empfangsschein', 'pass-captain' ), true );
		$y = $block( $x, $top( 17 ), 52 * $mm, __( 'Konto / Zahlbar an', 'pass-captain' ), $creditor, 6, 8 );
		$y = $block( $x, $y, 52 * $mm, __( 'Referenz', 'pass-captain' ), '' !== $reference ? array( $reference ) : array(), 6, 8 );
		if ( $debtor ) {
			$block( $x, $y, 52 * $mm, __( 'Zahlbar durch', 'pass-captain' ), $debtor, 6, 8 );
		} else {
			$pdf->text( $x, $y, 6, __( 'Zahlbar durch (Name/Adresse)', 'pass-captain' ), true );
			$corners( $x, $y - 2 * $mm - 20 * $mm, 52 * $mm, 20 * $mm );
		}
		$pdf->text( $x, $top( 70 ), 6, __( 'Währung', 'pass-captain' ), true );
		$pdf->text( $x + 15 * $mm, $top( 70 ), 6, __( 'Betrag', 'pass-captain' ), true );
		$pdf->text( $x, $top( 74 ), 8, $data['currency'] );
		$pdf->text( $x + 15 * $mm, $top( 74 ), 8, $amount );
		$pdf->text( 57 * $mm, $top( 86 ), 6, __( 'Annahmestelle', 'pass-captain' ), true, 'right' );
		// Payment part.
		$x = 67 * $mm;
		$pdf->text( $x, $top( 10 ), 11, __( 'Zahlteil', 'pass-captain' ), true );
		$matrix = \PassCaptain\QrCode::matrix( $data['payload'] );
		if ( $matrix ) {
			$size = 46 * $mm;
			$qx = $x;
			$qy = $top( 17 + 46 );
			$pdf->qr_matrix( $qx, $qy, $size, $matrix, 0 );
			$cross = 7 * $mm;
			$cx = $qx + $size / 2;
			$cy = $qy + $size / 2;
			$border = $cross / 14;
			$pdf->rect( $cx - $cross / 2, $cy - $cross / 2, $cross, $cross, true, 1.0 );
			$pdf->rect( $cx - $cross / 2 + $border, $cy - $cross / 2 + $border, $cross - 2 * $border, $cross - 2 * $border, true, 0.0 );
			$arm = $cross * 0.2;
			$len = $cross * 0.6;
			$pdf->rect( $cx - $arm / 2, $cy - $len / 2, $arm, $len, true, 1.0 );
			$pdf->rect( $cx - $len / 2, $cy - $arm / 2, $len, $arm, true, 1.0 );
		}
		$pdf->text( $x, $top( 70 ), 8, __( 'Währung', 'pass-captain' ), true );
		$pdf->text( $x + 15 * $mm, $top( 70 ), 8, __( 'Betrag', 'pass-captain' ), true );
		$pdf->text( $x, $top( 75 ), 10, $data['currency'] );
		$pdf->text( $x + 15 * $mm, $top( 75 ), 10, $amount );
		$x = 118 * $mm;
		$width = 87 * $mm;
		$y = $block( $x, $top( 7 ), $width, __( 'Konto / Zahlbar an', 'pass-captain' ), $creditor, 8, 10 );
		$y = $block( $x, $y, $width, __( 'Referenz', 'pass-captain' ), '' !== $reference ? array( $reference ) : array(), 8, 10 );
		$y = $block( $x, $y, $width, __( 'Zusätzliche Informationen', 'pass-captain' ), '' !== $data['message'] ? array( $data['message'] ) : array(), 8, 10 );
		if ( $debtor ) {
			$block( $x, $y, $width, __( 'Zahlbar durch', 'pass-captain' ), $debtor, 8, 10 );
		} else {
			$pdf->text( $x, $y, 8, __( 'Zahlbar durch (Name/Adresse)', 'pass-captain' ), true );
			$corners( $x, $y - 2 * $mm - 25 * $mm, 65 * $mm, 25 * $mm );
		}
	}

	/**
	 * Section "Zahlungen" (vouchers as payment, remaining amount paid, notes) below the invoice totals; see
	 * Invoices::payment_summary(). Breaks the page when needed and returns the y position below it.
	 */
	private static function payments( PdfWriter $pdf, $y, $invoice, array $snapshot, &$page, callable $footer ) {
		$summary = Invoices::payment_summary( $invoice, $snapshot );
		if ( ! $summary['rows'] && ! $summary['notes'] ) { return $y; }
		$notes = array();
		foreach ( $summary['notes'] as $note ) { $notes = array_merge( $notes, PdfWriter::wrap( $note, 9, 495 ) ); }
		if ( $y - 40 - 15 * count( $summary['rows'] ) - 12 * count( $notes ) < 70 ) {
			$footer( $pdf, sprintf( /* translators: %d: page number */ __( 'Seite %d', 'pass-captain' ), $page++ ) );
			$pdf->add_page( 595.28, 841.89 );
			$y = 820;
		}
		$y -= 28;
		$pdf->text( 50, $y, 10, __( 'Zahlungen', 'pass-captain' ), true );
		$pdf->line( 50, $y - 5, 545, $y - 5 );
		$y -= 18;
		foreach ( $summary['rows'] as $row ) {
			$pdf->text( 50, $y, 10, $row[0], $row[2] );
			$pdf->text( 545, $y, 10, ( $row[1] < 0 ? '-' : '' ) . self::money( abs( (int) $row[1] ), $invoice->currency ), $row[2], 'right' );
			$y -= 15;
		}
		foreach ( $notes as $part ) {
			$pdf->text( 50, $y, 9, $part );
			$y -= 12;
		}
		return $y;
	}
}
