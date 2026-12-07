<?php
/**
 * Public reads around ordering for add-ons (extension contract 1.6.0, P6-06): the payment instruction text
 * of an order with manual payment and the order limits of the checkout; since P6-06b also the lines of an
 * order and the checkout options. Successors of the internal calls
 * Payments\Registry::get( 'manual' )->create_payment( … )['instructions'], Orders::max_lines(),
 * Orders::max_line_quantity(), Orders::get() (lines, hold) and Settings::get( 'enabled_providers' /
 * 'manual_hold_hours' ).
 *
 * Like the read facade (ReadFacade): pure reads without capability checks – a PHP API for plugins on the
 * same site, the caller decides who may see what it shows. Nothing is written: no payment attempt, no
 * payment record, no audit entry. The instruction text is the seller's text (setting manual_instructions,
 * may name the seller's bank account), never data of the buyer.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Api;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class OrderInfo {
	/**
	 * Payment instruction text of an order with manual payment (bank transfer), as the manual gateway
	 * hands it to the buyer: the setting manual_instructions, else the default text.
	 *
	 * @param int|string $order Order ID or public order ID (32 hex characters).
	 * @return string|null Null when the order is unknown or does not use manual payment.
	 */
	public static function payment_instructions( $order ) {
		global $wpdb;
		$p = $wpdb->prefix;
		if ( is_int( $order ) || ( is_string( $order ) && ctype_digit( $order ) ) ) {
			$provider = $wpdb->get_var( $wpdb->prepare( 'SELECT payment_provider FROM %i WHERE order_id=%d', $p . 'wpcap_orders', (int) $order ) );
		} else {
			$public = is_string( $order ) ? strtolower( $order ) : '';
			$provider = preg_match( '/^[a-f0-9]{32}$/', $public ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT payment_provider FROM %i WHERE public_id=%s', $p . 'wpcap_orders', $public ) ) : null;
		}
		return 'manual' === (string) $provider ? \PassCaptain\Payments\ManualGateway::instructions() : null;
	}

	/**
	 * Limits of one order in the checkout: lines (distinct ticket types, filter wpcap_max_lines, 1–100,
	 * default 10) and the quantity of one line (setting max_line_quantity, default 100, filter
	 * wpcap_max_line_quantity). With ticket type IDs also per type: max_per_order (the checkout refuses more
	 * with wpcap_checkout_failed, reason quantity_limit) and max_quantity (the smaller of both limits).
	 * Unknown IDs are left out.
	 *
	 * @param int[] $ticket_type_ids Optional ticket type IDs (at most 100).
	 * @return array{max_lines: int, max_line_quantity: int, ticket_types?: array<int, array{max_per_order: int, max_quantity: int}>}
	 */
	public static function limits( array $ticket_type_ids = array() ) {
		$out = array(
			'max_lines' => \PassCaptain\Orders::max_lines(),
			'max_line_quantity' => \PassCaptain\Orders::max_line_quantity(),
		);
		$ids = array_slice( array_values( array_unique( array_filter( array_map( static fn( $id ) => is_numeric( $id ) ? (int) $id : 0, $ticket_type_ids ), static fn( $id ) => $id > 0 ) ) ), 0, 100 );
		if ( ! $ids ) { return $out; }
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ticket_type_id,max_per_order FROM %i WHERE ticket_type_id IN ($placeholders) ORDER BY ticket_type_id", array_merge( array( $wpdb->prefix . 'wpcap_ticket_types' ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- generated IN placeholders.
		$out['ticket_types'] = array();
		foreach ( (array) $rows as $row ) {
			$max = max( 0, (int) $row->max_per_order );
			$out['ticket_types'][ (int) $row->ticket_type_id ] = array( 'max_per_order' => $max, 'max_quantity' => min( $max, $out['max_line_quantity'] ) );
		}
		return $out;
	}

	/**
	 * Lines of an order without personal data or names: per ticket line the ticket type with its date and
	 * event, quantity and amounts (minor units); service fee lines only as their sum. The end of the active
	 * hold (bank transfer or checkout reservation) as UTC timestamp, null when none is active.
	 *
	 * @param int|string $order Order ID or public order ID (32 hex characters).
	 * @return array{order_id: string, currency: string, items: list<array{ticket_type_id: int, occurrence_id: int, event_id: int, quantity: int, refunded_quantity: int, unit_price_minor: int, line_total_minor: int, discount_minor: int, tax_minor: int, package_id: int}>, ticket_count: int, admission_ticket_count: int, service_fee_minor: int, hold_expires_at: string|null}|null
	 *         Null when the order is unknown. ticket_count is the sum of the line quantities (package lines and
	 *         add-on products included); admission_ticket_count only counts lines with admission (kind ticket).
	 *         One item per order line: a ticket type may appear twice, on its own and as a package component
	 *         (packages follow-up 1); package_id names the package of a component line (0 otherwise).
	 */
	public static function items( $order ) {
		global $wpdb;
		$p = $wpdb->prefix;
		if ( is_int( $order ) || ( is_string( $order ) && ctype_digit( $order ) ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT order_id,public_id,currency FROM %i WHERE order_id=%d', $p . 'wpcap_orders', (int) $order ) );
		} else {
			$public = is_string( $order ) ? strtolower( $order ) : '';
			$row = preg_match( '/^[a-f0-9]{32}$/', $public ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT order_id,public_id,currency FROM %i WHERE public_id=%s', $p . 'wpcap_orders', $public ) ) : null;
		}
		if ( ! $row ) { return null; }
		$lines = $wpdb->get_results( $wpdb->prepare( 'SELECT oi.ticket_type_id,oi.quantity,oi.refunded_quantity,oi.unit_price_minor,oi.line_total_minor,oi.discount_minor,oi.tax_minor,oi.line_snapshot,tt.occurrence_id,o.event_id' . \PassCaptain\Sales\Addons::column_sql( 'tt' ) . ' FROM %i oi LEFT JOIN %i tt ON tt.ticket_type_id=oi.ticket_type_id LEFT JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE oi.order_id=%d ORDER BY oi.item_id', $p . 'wpcap_order_items', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', (int) $row->order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Addons::column_sql() returns a literal column list.
		$items = array();
		$fee = 0;
		$count = 0;
		$admission = 0;
		foreach ( (array) $lines as $line ) {
			if ( (int) $line->quantity < 1 ) {
				// A425: a service fee line (quantity 0, no admission).
				$fee += (int) $line->line_total_minor;
				continue;
			}
			$count += (int) $line->quantity;
			// Package lines and add-on products are no admission (their tickets are the component lines).
			if ( \PassCaptain\Sales\Addons::admits( $line ) ) { $admission += (int) $line->quantity; }
			$items[] = array(
				'ticket_type_id' => (int) $line->ticket_type_id,
				'occurrence_id' => (int) $line->occurrence_id,
				'event_id' => (int) $line->event_id,
				'quantity' => (int) $line->quantity,
				'refunded_quantity' => (int) $line->refunded_quantity,
				'unit_price_minor' => (int) $line->unit_price_minor,
				'line_total_minor' => (int) $line->line_total_minor,
				'discount_minor' => (int) $line->discount_minor,
				'tax_minor' => (int) $line->tax_minor,
				'package_id' => (int) ( \PassCaptain\Sales\Packages::line_package( $line )['package_id'] ?? 0 ),
			);
		}
		$hold = \PassCaptain\Orders::hold_end( (int) $row->order_id );
		return array(
			'order_id' => (string) $row->public_id,
			'currency' => (string) $row->currency,
			'items' => $items,
			'ticket_count' => $count,
			'admission_ticket_count' => $admission,
			'service_fee_minor' => $fee,
			'hold_expires_at' => $hold ? gmdate( 'Y-m-d\TH:i:s\Z', $hold ) : null,
		);
	}

	/**
	 * Checkout options without secrets: the payment providers a buyer can choose now (enabled and set up for
	 * the currency; id and title only), the providers wpcap_create_order() accepts, the holds and the legal
	 * text version a consent refers to.
	 *
	 * @param array $args currency (ISO 4217, default: setting default_currency), locale (legal texts; default: site language).
	 * @return array{currency: string, providers: list<array{id: string, title: string}>, order_providers: list<string>, hold_minutes: int, manual_hold_hours: int, manual_cutoff_hours: int, require_terms: bool, terms_version: string, locale: string}
	 */
	public static function checkout_options( array $args = array() ) {
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', is_string( $args['currency'] ?? null ) ? $args['currency'] : '' ) );
		if ( 3 !== strlen( $currency ) ) {
			$currency = strtoupper( (string) \PassCaptain\Settings::get( 'default_currency' ) );
			$currency = 3 === strlen( $currency ) ? $currency : 'EUR';
		}
		$locale = \PassCaptain\Mail\Mailer::normalize_locale( is_string( $args['locale'] ?? null ) ? $args['locale'] : '' );
		if ( '' === $locale ) { $locale = \PassCaptain\Mail\Mailer::current_locale(); }
		$type_ids = array_slice( array_values( array_filter( array_map( 'absint', (array) ( $args['ticket_type_ids'] ?? array() ) ) ) ), 0, 100 );
		// min_age is informational (highest minimum age of the given types, whatever the setting says); a
		// confirmation is only asked for (and its text only given) with min_age_checkbox on and min_age > 0.
		$min_age = $type_ids ? (int) \PassCaptain\AdmissionChecks::max_min_age( $type_ids ) : 0;
		$confirm = $min_age > 0 && (bool) \PassCaptain\Settings::get( 'min_age_checkbox' );
		$providers = array();
		foreach ( \PassCaptain\Payments\Registry::enabled( $currency ) as $id => $gateway ) {
			$providers[] = array( 'id' => (string) $id, 'title' => wp_strip_all_tags( (string) $gateway->title() ) );
		}
		// What wpcap_create_order() accepts now: manual only when the buyer can pay it (enabled, bank account or text).
		$order_providers = in_array( 'manual', array_column( $providers, 'id' ), true ) ? array( 'manual', 'free' ) : array( 'free' );
		return array(
			'currency' => $currency,
			'providers' => $providers,
			'order_providers' => $order_providers,
			'hold_minutes' => max( 1, (int) \PassCaptain\Settings::get( 'hold_minutes' ) ),
			'manual_hold_hours' => max( 0, (int) \PassCaptain\Settings::get( 'manual_hold_hours' ) ),
			'manual_cutoff_hours' => max( 0, (int) \PassCaptain\Settings::get( 'manual_cutoff_hours' ) ),
			'require_terms' => (bool) \PassCaptain\Settings::get( 'require_terms' ),
			'terms_version' => (string) \PassCaptain\Settings::terms_version( $locale ),
			'locale' => $locale,
			'age_confirmation' => $confirm,
			'min_age' => $min_age,
			'age_confirmation_text' => $confirm ? \PassCaptain\Mail\Mailer::with_locale( $locale, static fn() => \PassCaptain\Settings::min_age_notice( $min_age, $locale ) ) : null,
		);
	}
}
