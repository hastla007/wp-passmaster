<?php
/**
 * Public reads around ordering for add-ons (extension contract 1.6.0, P6-06): the payment instruction text
 * of an order with manual payment and the order limits of the checkout. Successors of the internal calls
 * Payments\Registry::get( 'manual' )->create_payment( … )['instructions'], Orders::max_lines() and
 * Orders::max_line_quantity().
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
}
