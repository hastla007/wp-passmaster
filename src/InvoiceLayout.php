<?php
/**
 * Invoice layout and mandatory data (SET-PC-14).
 *
 * Setting `invoice_layout` (register: Rechtsprüfung), one group:
 *   logo          media id of a JPEG/PNG (0 = none), top right on invoice, correction and reversal document;
 *   footer        free text at the bottom (e.g. bank, management, register court), every PDF page;
 *   payment_days  payment term in days (0 = none): due date = invoice date + days;
 *   payment_note  payment note below the totals with the placeholders {due_date}, {days} and
 *                 {invoice_number}; '' = with a payment term the built-in sentence, else nothing;
 *   seller_ids    freely named seller identifiers (label/value pairs, e.g. "Handelsregister" / "HRB 1234"),
 *                 printed in the seller block below VAT ID and tax number;
 *   language      language of new invoices: '' = the language of the person viewing (former behaviour),
 *                 'order' = the language of the order, or a fixed locale;
 *   translations  locale => footer / payment_note in that language.
 * Every value empty (the default) = the former invoice, byte for byte.
 *
 * Old invoices stay unchanged: the layout is frozen into the invoice snapshot at issue (`layout`, only when
 * something is set), and the documents are rendered from that snapshot. Corrections and reversal documents
 * of an invoice use the layout of their invoice (without the payment note). Logo, footer and seller
 * identifiers of the setting describe the platform as seller: invoices of the agent model (seller =
 * organizer, docs/SALES-MODELS.md) only take its language and payment term.
 *
 * Own layout per organizer (column `invoice_layout` of wpcap_partners, same fields, empty = none): an
 * invoice issued in the organizer's name (agent model) takes the organizer's layout as a whole instead of
 * the setting, logo, footer and seller identifiers included (no field-by-field fallback: the global logo,
 * footer and identifiers belong to the platform). Organizers of the own_name model are not the seller, so
 * their layout is not used. Frozen at issue like the setting.
 *
 * The logo is stored as a media library reference (no copy): replacing the image file in the media library
 * changes it on documents already issued, so the admin screens ask to upload a new image instead (logo_hint()).
 *
 * The values are decided by the operator (legal review per country); the core prescribes none of them.
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class InvoiceLayout {
	const SETTING = 'invoice_layout';
	/** Longest footer and payment note. */
	const MAX_FOOTER = 1000;
	const MAX_NOTE = 500;
	/** Seller identifiers: most pairs, longest label and value. */
	const MAX_IDS = 10;
	const MAX_ID_LABEL = 60;
	const MAX_ID_VALUE = 120;
	/** Longest payment term (days). */
	const MAX_DAYS = 365;
	/** Lines of the footer on a PDF page. */
	const PDF_FOOTER_LINES = 3;

	/** Defaults: nothing set (former invoice). */
	public static function defaults() {
		return array( 'logo' => 0, 'footer' => '', 'payment_days' => 0, 'payment_note' => '', 'seller_ids' => array(), 'language' => '', 'translations' => array() );
	}

	/** Stored layout in the canonical form (anything malformed is left out; reading never fails). */
	public static function get( $stored = null ) {
		$stored = null === $stored ? Settings::get( self::SETTING, array() ) : $stored;
		$stored = is_array( $stored ) ? $stored : array();
		$out = self::defaults();
		$out['logo'] = absint( $stored['logo'] ?? 0 );
		$out['footer'] = self::text( $stored['footer'] ?? '', self::MAX_FOOTER );
		$out['payment_days'] = max( 0, min( self::MAX_DAYS, (int) ( is_scalar( $stored['payment_days'] ?? null ) ? $stored['payment_days'] : 0 ) ) );
		$out['payment_note'] = self::text( $stored['payment_note'] ?? '', self::MAX_NOTE );
		foreach ( (array) ( $stored['seller_ids'] ?? array() ) as $pair ) {
			if ( ! is_array( $pair ) ) { continue; }
			$label = self::line( $pair['label'] ?? '', self::MAX_ID_LABEL );
			$value = self::line( $pair['value'] ?? '', self::MAX_ID_VALUE );
			if ( '' !== $label && '' !== $value && count( $out['seller_ids'] ) < self::MAX_IDS ) { $out['seller_ids'][] = array( 'label' => $label, 'value' => $value ); }
		}
		$language = is_scalar( $stored['language'] ?? null ) ? (string) $stored['language'] : '';
		$out['language'] = 'order' === $language ? 'order' : Mail\Mailer::normalize_locale( $language );
		foreach ( (array) ( $stored['translations'] ?? array() ) as $locale => $texts ) {
			$locale = Mail\Mailer::normalize_locale( (string) $locale );
			if ( '' === $locale || ! is_array( $texts ) ) { continue; }
			$entry = array_filter( array( 'footer' => self::text( $texts['footer'] ?? '', self::MAX_FOOTER ), 'payment_note' => self::text( $texts['payment_note'] ?? '', self::MAX_NOTE ) ), static function ( $text ) { return '' !== $text; } );
			if ( $entry ) { $out['translations'][ $locale ] = $entry; }
		}
		ksort( $out['translations'] );
		return $out;
	}

	/** Multi-line plain text (trimmed, at most $max characters). */
	private static function text( $value, $max ) {
		if ( ! is_scalar( $value ) ) { return ''; }
		$text = trim( str_replace( array( "\r\n", "\r" ), "\n", wp_strip_all_tags( (string) $value ) ) );
		return Text::cut( $text, $max );
	}

	/** One-line plain text. */
	private static function line( $value, $max ) {
		return is_scalar( $value ) ? Text::cut( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) ), $max ) : '';
	}

	/**
	 * Settings register / settings screen: checks the submitted group (form: seller_ids rows with label and
	 * value, translations[locale][footer|payment_note]) and returns the canonical form. Reports instead of
	 * correcting: a logo that is no readable JPEG/PNG, a payment term outside 0–365 days, texts that are too
	 * long, half-filled identifier rows, an unknown language.
	 *
	 * @param mixed      $value   Submitted value.
	 * @param array|null $current Stored layout the value replaces (null = the setting).
	 * @return array|\WP_Error
	 */
	public static function sanitize( $value, $current = null ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'wpcap_invoice_layout', __( '„Rechnungslayout“ erwartet eine Liste von Werten.', 'pass-captain' ) );
		}
		$errors = array();
		// Missing keys keep the current layout (the setting, or an organizer's layout passed by the caller).
		$base = is_array( $current ) ? self::get( $current ) : self::get();
		$value = array_merge( $base, $value );
		$logo = is_scalar( $value['logo'] ) ? trim( (string) $value['logo'] ) : '';
		if ( '' !== $logo && ( ! preg_match( '/^\d{1,18}$/', $logo ) || ( (int) $logo > 0 && ! Printing\Templates::logo( (int) $logo ) ) ) ) {
			$errors[] = __( 'Rechnungslogo: Bitte die ID eines JPEG- oder PNG-Bildes aus der Mediathek angeben.', 'pass-captain' );
		}
		$days = is_scalar( $value['payment_days'] ) ? trim( (string) $value['payment_days'] ) : '';
		if ( '' !== $days && ( ! preg_match( '/^\d{1,3}$/', $days ) || (int) $days > self::MAX_DAYS ) ) {
			/* translators: %d: maximum number of days */
			$errors[] = sprintf( __( 'Zahlungsziel: Bitte eine Zahl von 0 bis %d Tagen angeben.', 'pass-captain' ), self::MAX_DAYS );
		}
		$texts = array( array( $value['footer'], self::MAX_FOOTER, __( 'Fußzeile', 'pass-captain' ) ), array( $value['payment_note'], self::MAX_NOTE, __( 'Zahlungshinweis', 'pass-captain' ) ) );
		foreach ( is_array( $value['translations'] ) ? $value['translations'] : array() as $locale => $per ) {
			if ( ! is_array( $per ) ) { continue; }
			if ( '' === Mail\Mailer::normalize_locale( (string) $locale ) && array_filter( array_map( 'strval', array_filter( $per, 'is_scalar' ) ), static function ( $t ) { return '' !== trim( $t ); } ) ) {
				/* translators: %s: locale code */
				$errors[] = sprintf( __( 'Unbekannte Sprache „%s“.', 'pass-captain' ), (string) $locale );
				continue;
			}
			$texts[] = array( $per['footer'] ?? '', self::MAX_FOOTER, __( 'Fußzeile', 'pass-captain' ) . ' (' . $locale . ')' );
			$texts[] = array( $per['payment_note'] ?? '', self::MAX_NOTE, __( 'Zahlungshinweis', 'pass-captain' ) . ' (' . $locale . ')' );
		}
		foreach ( $texts as $text ) {
			if ( is_scalar( $text[0] ) && mb_strlen( trim( (string) $text[0] ) ) > $text[1] ) {
				/* translators: 1: field name, 2: maximum number of characters */
				$errors[] = sprintf( __( '%1$s: höchstens %2$d Zeichen.', 'pass-captain' ), $text[2], $text[1] );
			}
		}
		$pairs = 0;
		foreach ( is_array( $value['seller_ids'] ) ? $value['seller_ids'] : array() as $pair ) {
			if ( ! is_array( $pair ) ) { continue; }
			$label = is_scalar( $pair['label'] ?? null ) ? trim( (string) $pair['label'] ) : '';
			$id_value = is_scalar( $pair['value'] ?? null ) ? trim( (string) $pair['value'] ) : '';
			if ( '' === $label && '' === $id_value ) { continue; }
			++$pairs;
			if ( '' === $label || '' === $id_value ) {
				$errors[] = __( 'Verkäufer-Kennungen: Bitte jeweils Bezeichnung und Wert angeben.', 'pass-captain' );
			} elseif ( mb_strlen( $label ) > self::MAX_ID_LABEL || mb_strlen( $id_value ) > self::MAX_ID_VALUE ) {
				/* translators: 1: maximum characters of the label, 2: maximum characters of the value */
				$errors[] = sprintf( __( 'Verkäufer-Kennungen: Bezeichnung höchstens %1$d, Wert höchstens %2$d Zeichen.', 'pass-captain' ), self::MAX_ID_LABEL, self::MAX_ID_VALUE );
			}
		}
		if ( $pairs > self::MAX_IDS ) {
			/* translators: %d: maximum number of identifiers */
			$errors[] = sprintf( __( 'Verkäufer-Kennungen: höchstens %d Einträge.', 'pass-captain' ), self::MAX_IDS );
		}
		$language = is_scalar( $value['language'] ) ? trim( (string) $value['language'] ) : '';
		// One of the choices of the setting (languages of the legal texts); the stored language stays valid.
		if ( '' !== $language && ! array_key_exists( $language, self::language_options() ) && $base['language'] !== $language ) {
			/* translators: %s: locale code */
			$errors[] = sprintf( __( 'Sprache der Rechnung: Unbekannte Sprache „%s“.', 'pass-captain' ), $language );
		}
		if ( $errors ) { return new \WP_Error( 'wpcap_invoice_layout', implode( ' ', array_unique( $errors ) ), array( 'messages' => array_values( array_unique( $errors ) ) ) ); }
		return self::get( $value );
	}

	/** Whether anything is set (otherwise the invoice is the former one). */
	public static function active( array $layout ) {
		return $layout['logo'] || '' !== $layout['footer'] || $layout['payment_days'] || '' !== $layout['payment_note'] || $layout['seller_ids'] || '' !== $layout['language'] || $layout['translations'];
	}

	/** Language choices of the setting: '' (viewer), 'order', the legal locales. */
	public static function language_options() {
		$options = array( '' => __( 'Sprache der Person, die die Rechnung ansieht (bisheriges Verhalten)', 'pass-captain' ), 'order' => __( 'Sprache der Bestellung', 'pass-captain' ) );
		foreach ( Settings::legal_locales() as $locale ) { $options[ $locale ] = $locale; }
		return $options;
	}

	/**
	 * Layout frozen into a new invoice (Invoices::issue_for_order()), null while nothing is set.
	 *
	 * @param object $order     Order row (locale).
	 * @param string $model     Sales model of the invoice (agent: language and payment term only).
	 * @param string $issued_at Issue time (UTC, Y-m-d H:i:s).
	 * @param array|null $layout Layout (null = the setting).
	 * @param bool       $seller_owned The layout belongs to the seller of the invoice (an organizer's own layout
	 *                                 in the agent model): logo, footer and identifiers are kept.
	 * @return array|null locale, logo, footer, payment_days, due_date, payment_note, seller_ids.
	 */
	public static function for_invoice( $order, $model, $issued_at, $layout = null, $seller_owned = false ) {
		$layout = null === $layout ? self::get() : self::get( $layout );
		if ( ! self::active( $layout ) ) { return null; }
		$locale = 'order' === $layout['language'] ? Mail\Mailer::normalize_locale( (string) ( is_object( $order ) ? ( $order->locale ?? '' ) : '' ) ) : $layout['language'];
		$texts = '' !== $locale && isset( $layout['translations'][ $locale ] ) ? $layout['translations'][ $locale ] : array();
		$platform = $seller_owned || Partners\SalesModel::AGENT !== (string) $model;
		$due = '';
		if ( $layout['payment_days'] > 0 ) {
			// Invoice date in the site timezone plus the term (calendar days).
			$issued = strtotime( (string) $issued_at . ' UTC' );
			$day = false === $issued ? '' : (string) wp_date( 'Y-m-d', $issued, Frontend\Format::site_timezone() );
			$due = '' !== $day ? gmdate( 'Y-m-d', (int) strtotime( $day . ' 12:00:00 UTC' ) + $layout['payment_days'] * DAY_IN_SECONDS ) : '';
		}
		return array(
			'locale' => $locale,
			'logo' => $platform ? $layout['logo'] : 0,
			'footer' => $platform ? (string) ( $texts['footer'] ?? $layout['footer'] ) : '',
			'payment_days' => $layout['payment_days'],
			'due_date' => $due,
			'payment_note' => (string) ( $texts['payment_note'] ?? $layout['payment_note'] ),
			'seller_ids' => $platform ? $layout['seller_ids'] : array(),
		);
	}

	/**
	 * Layout frozen into a new invoice for its seller context (Partners\SalesModel::order_context()): the own
	 * layout of the organizer when the invoice is issued in its name (agent model) and it has one, else the
	 * setting (for_invoice()). Null while nothing applies.
	 *
	 * @param object $order     Order row (locale).
	 * @param array  $context   Seller context (model, partner row under `partner` in the agent model).
	 * @param string $issued_at Issue time (UTC, Y-m-d H:i:s).
	 * @return array|null
	 */
	public static function for_issue( $order, array $context, $issued_at ) {
		$model = (string) ( $context['model'] ?? '' );
		$own = Partners\SalesModel::AGENT === $model ? self::of_partner( $context['partner'] ?? null ) : null;
		return null !== $own ? self::for_invoice( $order, $model, $issued_at, $own, true ) : self::for_invoice( $order, $model, $issued_at );
	}

	/**
	 * Own layout of an organizer (canonical form), null without one (column empty, missing or all fields
	 * empty).
	 *
	 * @param object|null $partner Partner row.
	 * @return array|null
	 */
	public static function of_partner( $partner ) {
		$raw = is_object( $partner ) && isset( $partner->invoice_layout ) ? (string) $partner->invoice_layout : '';
		$stored = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $stored ) ) { return null; }
		$layout = self::get( $stored );
		return self::active( $layout ) ? $layout : null;
	}

	/**
	 * Value of the organizer column from a submitted layout (Partners\Repository::save()): '' when nothing is
	 * set (the organizer has no own layout), else the canonical form as JSON; refused like the setting.
	 *
	 * @param mixed       $value   Submitted layout (form group or canonical form); null or '' = none.
	 * @param object|null $partner Stored partner row (missing keys keep its layout).
	 * @return string|\WP_Error
	 */
	public static function partner_value( $value, $partner = null ) {
		if ( null === $value || '' === $value ) { return ''; }
		$clean = self::sanitize( $value, self::of_partner( $partner ) ?? self::defaults() );
		if ( is_wp_error( $clean ) ) {
			return new \WP_Error( $clean->get_error_code(), $clean->get_error_message(), array_merge( (array) $clean->get_error_data(), array( 'status' => 400 ) ) );
		}
		return self::active( $clean ) ? (string) wp_json_encode( $clean ) : '';
	}

	/** Note at the logo field: the logo is a media library reference, frozen as such (C5). */
	public static function logo_hint() {
		return __( 'Für ein neues Logo lade das Bild neu hoch und trage die neue ID ein. Ersetze das Bild nicht in der Mediathek: Belege speichern nur die ID, sonst ändern sich auch bereits ausgestellte Rechnungen.', 'pass-captain' );
	}

	/**
	 * Layout of an issued document (snapshot key `layout`); the empty layout for invoices issued before
	 * SET-PC-14 or without one.
	 *
	 * @return array{locale:string,logo:int,footer:string,payment_days:int,due_date:string,payment_note:string,seller_ids:array}
	 */
	public static function of( array $snapshot ) {
		$stored = is_array( $snapshot['layout'] ?? null ) ? $snapshot['layout'] : array();
		$ids = array();
		foreach ( (array) ( $stored['seller_ids'] ?? array() ) as $pair ) {
			if ( is_array( $pair ) && '' !== (string) ( $pair['label'] ?? '' ) && '' !== (string) ( $pair['value'] ?? '' ) ) { $ids[] = array( 'label' => (string) $pair['label'], 'value' => (string) $pair['value'] ); }
		}
		$due = (string) ( $stored['due_date'] ?? '' );
		return array(
			'locale' => Mail\Mailer::normalize_locale( (string) ( $stored['locale'] ?? '' ) ),
			'logo' => absint( $stored['logo'] ?? 0 ),
			'footer' => (string) ( $stored['footer'] ?? '' ),
			'payment_days' => absint( $stored['payment_days'] ?? 0 ),
			'due_date' => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ? $due : '',
			'payment_note' => (string) ( $stored['payment_note'] ?? '' ),
			'seller_ids' => $ids,
		);
	}

	/** Runs $callback in the language of the document (layout locale), else in the current language. */
	public static function in_locale( array $layout, callable $callback ) {
		return '' !== (string) ( $layout['locale'] ?? '' ) ? Mail\Mailer::with_locale( (string) $layout['locale'], $callback ) : $callback();
	}

	/** Seller identifier lines ("Label: value") of a document layout. */
	public static function seller_id_lines( array $layout ) {
		$lines = array();
		foreach ( (array) ( $layout['seller_ids'] ?? array() ) as $pair ) { $lines[] = $pair['label'] . ': ' . $pair['value']; }
		return $lines;
	}

	/** Due date in the document date format ('' without payment term). */
	public static function due_date_text( array $layout ) {
		if ( '' === (string) ( $layout['due_date'] ?? '' ) ) { return ''; }
		return wp_date( Frontend\Format::date_format(), (int) strtotime( $layout['due_date'] . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Payment line of an invoice: the payment note with its placeholders, else with a payment term the
	 * built-in sentence; '' when neither is set.
	 */
	public static function payment_text( array $layout, $invoice_number ) {
		$note = trim( (string) ( $layout['payment_note'] ?? '' ) );
		$due = self::due_date_text( $layout );
		$days = (int) ( $layout['payment_days'] ?? 0 );
		if ( '' === $note ) {
			if ( $days < 1 || '' === $due ) { return ''; }
			/* translators: 1: number of days, 2: due date */
			return sprintf( _n( 'Zahlungsziel: %1$d Tag, fällig am %2$s.', 'Zahlungsziel: %1$d Tage, fällig am %2$s.', $days, 'pass-captain' ), $days, $due );
		}
		return strtr( $note, array( '{due_date}' => $due, '{days}' => (string) $days, '{invoice_number}' => (string) $invoice_number ) );
	}

	/** Footer lines of a document layout. */
	public static function footer_lines( array $layout ) {
		$footer = trim( (string) ( $layout['footer'] ?? '' ) );
		return '' === $footer ? array() : array_values( array_filter( array_map( 'trim', explode( "\n", $footer ) ), static function ( $line ) { return '' !== $line; } ) );
	}

	/** URL of the logo for the HTML view ('' without logo or file). */
	public static function logo_url( array $layout ) {
		$id = absint( $layout['logo'] ?? 0 );
		if ( ! $id || ! function_exists( 'wp_get_attachment_url' ) ) { return ''; }
		$url = wp_get_attachment_url( $id );
		return is_string( $url ) ? $url : '';
	}

	/* ------------------------------------------------------------------ Preview */

	/**
	 * Sample invoice for the preview in the settings (nothing is stored): invoice row, lines and snapshot
	 * with the layout of the current settings. With an organizer of the agent model: an invoice in its name
	 * with its own layout, else what the setting gives in the agent model (other organizers: the platform
	 * invoice, as issued).
	 *
	 * @param object|null $partner Partner row (null = platform invoice).
	 * @return array{invoice:object,lines:object[],snapshot:array}
	 */
	public static function preview_data( $partner = null ) {
		$currency = Localization::default_currency();
		$now = Clock::mysql();
		$order = (object) array( 'locale' => Mail\Mailer::normalize_locale( Mail\Mailer::current_locale() ) );
		$platform = Invoices::seller();
		if ( is_object( $partner ) && Partners\SalesModel::AGENT === Partners\SalesModel::model_of( $partner ) ) {
			$model = Partners\SalesModel::AGENT;
			$layout = self::for_issue( $order, array( 'model' => $model, 'partner' => $partner ), $now );
			$sides = array( 'seller' => Partners\SalesModel::organizer_seller( $partner ), 'sales_model' => $model, 'partner_id' => (int) $partner->partner_id, 'agent' => array( 'name' => $platform['name'], 'address' => $platform['address'], 'vat_id' => $platform['vat_id'] ) );
		} else {
			$layout = self::for_invoice( $order, Partners\SalesModel::OWN_NAME, $now );
			$sides = array( 'seller' => $platform, 'sales_model' => Partners\SalesModel::OWN_NAME );
		}
		$snapshot = array(
			'email' => 'kunde@example.com',
			'currency' => $currency,
		) + $sides + array(
			'payments' => array(),
			'company' => __( 'Beispiel GmbH', 'pass-captain' ),
			'name' => __( 'Max Mustermann', 'pass-captain' ),
			'street' => __( 'Musterstraße 1', 'pass-captain' ),
			'postcode' => '12345',
			'city' => __( 'Musterstadt', 'pass-captain' ),
		);
		if ( $layout ) { $snapshot['layout'] = $layout; }
		$invoice = (object) array( 'invoice_id' => 0, 'order_id' => 0, 'invoice_number' => __( 'VORSCHAU', 'pass-captain' ), 'currency' => $currency, 'subtotal_minor' => 5000, 'tax_minor' => 798, 'total_minor' => 5000, 'buyer_snapshot' => '', 'issued_at' => $now, 'status' => 'issued' );
		$lines = array(
			(object) array( 'invoice_line_id' => 1, 'description' => __( 'Beispielkonzert – Stehplatz', 'pass-captain' ), 'quantity' => 2, 'unit_minor' => 2500, 'discount_minor' => 0, 'tax_rate' => 19, 'tax_minor' => 798, 'total_minor' => 5000 ),
		);
		return array( 'invoice' => $invoice, 'lines' => $lines, 'snapshot' => $snapshot );
	}

	/** Admin preview: admin-post.php?action=wpcap_invoice_layout_preview&format=html|pdf&_wpnonce=… */
	public static function handle_preview() {
		$partner_id = isset( $_GET['partner_id'] ) ? absint( wp_unslash( $_GET['partner_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce (checked next) is bound to it.
		$allowed = $partner_id ? current_user_can( Partners\AdminPage::CAP ) : SettingsAccess::can_manage();
		if ( ! $allowed ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		check_admin_referer( self::preview_nonce( $partner_id ) );
		$partner = $partner_id ? Partners\Repository::get( $partner_id ) : null;
		if ( $partner_id && ! $partner ) { wp_die( esc_html__( 'Veranstalter nicht gefunden.', 'pass-captain' ), 404 ); }
		$data = self::preview_data( $partner );
		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( (string) $_GET['format'] ) ) : 'html'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
		if ( 'pdf' === $format ) {
			Reports\Scope::send_download( Printing\InvoicePdf::render_document( $data['invoice'], $data['lines'], array(), $data['snapshot'] ), 'rechnung-vorschau.pdf', 'application/pdf' );
			return;
		}
		Security\PrivatePage::send( true );
		echo Invoices::render_document( $data['invoice'], $data['lines'], array(), $data['snapshot'], array(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_document().
		Http::end();
	}

	/** Preview URL (with nonce); with an organizer id the preview of an invoice in its name. */
	public static function preview_url( $format = 'html', $partner_id = 0 ) {
		$args = array( 'action' => 'wpcap_invoice_layout_preview', 'format' => 'pdf' === $format ? 'pdf' : 'html' );
		if ( $partner_id ) { $args['partner_id'] = absint( $partner_id ); }
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::preview_nonce( absint( $partner_id ) ) );
	}

	/** Nonce action of the preview (bound to the organizer). */
	private static function preview_nonce( $partner_id ) {
		return 'wpcap_invoice_layout_preview' . ( $partner_id ? '_' . $partner_id : '' );
	}
}
