<?php
/**
 * Refund description of the webhooks order.refunded and refund.reversed (A675): a refund per order,
 * per order line and per ticket (kind tickets | amount | full). Public ticket ids only – no ticket
 * codes, no personal data. Formerly part of the workflow events (Workflow\Events, removed with PC-7).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Webhooks;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class RefundObject {
	/**
	 * Refund per order, line and ticket. kind: tickets (these tickets were refunded) or amount (an
	 * amount without tickets). A package refund (Sales\PackageRefunds) also lists the add-on and package lines
	 * it refunded in `lines` and the packages in `packages` ([{ticket_type_id, quantity}], else []).
	 *
	 * @return array|null refund_id, order_id, kind, amount_minor, currency, source, status, ticket_ids (public), lines, packages.
	 */
	public static function refund( $refund_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT r.refund_id,r.order_id,r.amount_minor,r.currency,r.ticket_ids,r.status,r.source" . \PassCaptain\Sales\PackageRefunds::column() . ",o.public_id FROM %i r INNER JOIN %i o ON o.order_id=r.order_id WHERE r.refund_id=%d", $p . 'wpcap_refunds', $p . 'wpcap_orders', absint( $refund_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- PackageRefunds::column() is a literal column.
		if ( ! $r ) { return null; }
		$ids = array_values( array_filter( array_map( 'absint', (array) json_decode( (string) $r->ticket_ids, true ) ) ) );
		list( $public, $lines ) = self::ticket_lines( (int) $r->order_id, $ids );
		// Package refund (package follow-up 2): the add-on and package lines it refunded, and the packages.
		$units = \PassCaptain\Sales\PackageRefunds::decode( $r );
		foreach ( $units['lines'] as $unit ) { $lines[] = array( 'line_id' => $unit['item_id'], 'ticket_type_id' => $unit['ticket_type_id'], 'quantity' => $unit['quantity'] ); }
		$packages = array();
		foreach ( $units['packages'] as $package_id => $count ) { $packages[] = array( 'ticket_type_id' => (int) $package_id, 'quantity' => (int) $count ); }
		return array(
			'refund_id' => (int) $r->refund_id,
			'order_id' => (string) $r->public_id,
			'kind' => $ids ? 'tickets' : 'amount',
			'amount_minor' => (int) $r->amount_minor,
			'currency' => (string) $r->currency,
			'source' => sanitize_key( (string) $r->source ),
			'status' => sanitize_key( (string) $r->status ),
			'ticket_ids' => $public,
			'lines' => $lines,
			'packages' => $packages,
		);
	}

	/** Full refund outside the native flow (Orders::mark_refunded()): every line and ticket of the order. */
	public static function full_refund( $order_id, $reason = '' ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$o = $wpdb->get_row( $wpdb->prepare( "SELECT order_id,public_id,currency FROM %i WHERE order_id=%d", $p . 'wpcap_orders', absint( $order_id ) ) );
		if ( ! $o ) { return null; }
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM %i WHERE order_id=%d ORDER BY ticket_id", $p . 'wpcap_tickets', (int) $o->order_id ) ) );
		list( $public ) = self::ticket_lines( (int) $o->order_id, $ids );
		$lines = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT item_id,ticket_type_id,quantity FROM %i WHERE order_id=%d ORDER BY item_id", $p . 'wpcap_order_items', (int) $o->order_id ) ) as $line ) {
			$lines[] = array( 'line_id' => (int) $line->item_id, 'ticket_type_id' => (int) $line->ticket_type_id, 'quantity' => (int) $line->quantity );
		}
		return array( 'refund_id' => null, 'order_id' => (string) $o->public_id, 'kind' => 'full', 'amount_minor' => null, 'currency' => (string) $o->currency, 'source' => sanitize_key( (string) $reason ), 'status' => 'completed', 'ticket_ids' => $public, 'lines' => $lines );
	}

	/**
	 * Public ids of tickets and their grouping per order line: [public ids, lines]. Each ticket counts for
	 * its own line (OrderLines::for_tickets(); packages follow-up 1: a ticket type may have several lines,
	 * so two entries may name the same ticket_type_id); line_id 0 when the order has no line of its type.
	 */
	private static function ticket_lines( $order_id, array $ticket_ids ) {
		global $wpdb;
		if ( ! $ticket_ids ) { return array( array(), array() ); }
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_id,public_id,ticket_type_id FROM ' . $wpdb->prefix . 'wpcap_tickets WHERE order_id=%d AND ticket_id IN (' . implode( ',', array_map( 'absint', $ticket_ids ) ) . ') ORDER BY ticket_id', $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		$line_of = \PassCaptain\OrderLines::for_tickets( $order_id, $ticket_ids );
		$public = array();
		$per_line = array();
		foreach ( (array) $rows as $row ) {
			$public[] = (string) $row->public_id;
			$key = (int) ( $line_of[ (int) $row->ticket_id ] ?? 0 ) . '|' . (int) $row->ticket_type_id;
			$per_line[ $key ] = ( $per_line[ $key ] ?? 0 ) + 1;
		}
		$lines = array();
		foreach ( $per_line as $key => $quantity ) {
			list( $line_id, $type_id ) = array_map( 'intval', explode( '|', $key ) );
			$lines[] = array( 'line_id' => $line_id, 'ticket_type_id' => $type_id, 'quantity' => $quantity );
		}
		return array( $public, $lines );
	}
}
