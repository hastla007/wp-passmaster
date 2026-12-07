<?php
/**
 * Order lines "as paid" (schema 3.8.1).
 *
 * A ticket exchange moves units and money between the lines of a paid order (the live columns
 * quantity / line_total_minor / tax_minor feed capacity and refund maths). Accounting must not see
 * those moves: invoices, reports, settlements, Z reports and affiliate commissions read the values
 * as they were paid. Before the first mutation of a paid line, Exchange\Service stores the paid
 * values in orig_quantity / orig_line_total_minor / orig_tax_minor (NULL = never changed); lines an
 * exchange creates get orig_* = 0 (nothing was paid for them in this order – the money is on the
 * original line, a supplementary order or a refund).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class OrderLines {
	/** Per-request cache of ready(), for the site (table prefix) in $prefix. */
	private static $ready = null;
	private static $prefix = null;

	/**
	 * Whether the 3.8.1 columns (orig_*, discount_minor) exist. Until a deferred upgrade has run, the
	 * live columns are used (no "unknown column" errors in that window).
	 */
	public static function ready() {
		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		if ( null === self::$ready || self::$prefix !== $prefix ) {
			self::$prefix = $prefix;
			$version = (string) get_option( 'wpcap_db_version', '' );
			$version = strtok( $version, '+' );
			self::$ready = false !== $version && '' !== $version && version_compare( $version, '3.8.1', '>=' );
		}
		return self::$ready;
	}

	/** Resets the cache (after an install/upgrade in the same request, tests). */
	public static function flush() {
		self::$ready = null;
	}

	/**
	 * SELECT fragment with the paid values under the usual column names.
	 *
	 * @param string $alias Table alias of wpcap_order_items ('' for none).
	 */
	public static function paid_columns( $alias = 'oi' ) {
		$a = '' !== $alias ? $alias . '.' : '';
		if ( ! self::ready() ) { return "{$a}quantity,{$a}line_total_minor,{$a}tax_minor"; }
		return "COALESCE({$a}orig_quantity,{$a}quantity) AS quantity,COALESCE({$a}orig_line_total_minor,{$a}line_total_minor) AS line_total_minor,COALESCE({$a}orig_tax_minor,{$a}tax_minor) AS tax_minor,{$a}discount_minor";
	}

	/** Expression for one paid column ('quantity', 'line_total_minor', 'tax_minor'). */
	public static function paid( $column, $alias = 'oi' ) {
		$a = '' !== $alias ? $alias . '.' : '';
		if ( ! self::ready() ) { return $a . $column; }
		$orig = 'quantity' === $column ? 'orig_quantity' : 'orig_' . $column;
		return "COALESCE({$a}{$orig},{$a}{$column})";
	}

	/**
	 * Stores the paid values of a line before it is changed (idempotent: the first snapshot wins).
	 * Call inside the caller's transaction, after the line is locked.
	 *
	 * @return bool False on a database error.
	 */
	public static function freeze( $item_id ) {
		global $wpdb;
		if ( ! self::ready() ) { return true; }
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wpcap_order_items SET orig_quantity=COALESCE(orig_quantity,quantity),orig_line_total_minor=COALESCE(orig_line_total_minor,line_total_minor),orig_tax_minor=COALESCE(orig_tax_minor,tax_minor) WHERE item_id=%d", absint( $item_id ) ) );
	}

	/**
	 * Gross per line after the order discount: the discount stored per line at checkout (campaigns
	 * apply to their eligible lines only, schema 3.8.1); for older orders (or lines without it) the
	 * order discount is spread proportionally, the last line taking the remainder.
	 *
	 * @param object[] $lines    Lines with line_total_minor (and discount_minor when available).
	 * @param int      $discount Order discount (orders.discount_minor).
	 * @return int[] Index (0-based, in the given order) => gross after discount.
	 */
	public static function after_discount( array $lines, $discount ) {
		$lines = array_values( $lines );
		$stored = 0;
		$complete = (bool) $lines;
		foreach ( $lines as $line ) {
			if ( ! isset( $line->discount_minor ) || null === $line->discount_minor ) { $complete = false; break; }
			$stored += (int) $line->discount_minor;
		}
		$out = array();
		if ( $complete && $stored === (int) $discount ) {
			foreach ( $lines as $i => $line ) { $out[ $i ] = max( 0, (int) $line->line_total_minor - (int) $line->discount_minor ); }
			return $out;
		}
		$subtotal = array_sum( array_map( static function ( $l ) { return (int) $l->line_total_minor; }, $lines ) );
		$left = (int) $discount;
		$last = count( $lines ) - 1;
		foreach ( $lines as $i => $line ) {
			$share = $i === $last ? $left : ( $subtotal > 0 ? intdiv( (int) $discount * (int) $line->line_total_minor, $subtotal ) : 0 );
			$share = min( (int) $line->line_total_minor, max( 0, $share ) );
			$left -= $share;
			$out[ $i ] = (int) $line->line_total_minor - $share;
		}
		// Rounding remainder the last line could not take (it is smaller than its share): earlier
		// lines with room take it, so the lines always add up to subtotal − discount (A200).
		foreach ( $out as $i => $after ) {
			if ( $left < 1 ) { break; }
			$extra = min( max( 0, $after ), $left );
			$out[ $i ] -= $extra;
			$left -= $extra;
		}
		return $out;
	}

	/*
	 * Order lines per line, not per ticket type (packages follow-up 1, schema 3.18.7): one order may hold
	 * several lines of the same ticket type – bought on its own and as a component of one or more packages
	 * (Sales\Packages). Tickets name their line (wpcap_tickets.item_id); tickets issued before 3.18.7 have
	 * item_id 0 and belong to the first line of their type, as before (one line per type back then).
	 */

	/** Whether wpcap_tickets.item_id exists (schema 3.18.7; not yet during a deferred upgrade). */
	public static function tickets_ready() {
		return Log::has_column( 'wpcap_tickets', 'item_id' );
	}

	/**
	 * Line of a ticket type for tickets without a line of their own (issued before 3.18.7): the first line of
	 * the type that is no service fee line and still has units, else the first one without units.
	 *
	 * @param object[] $lines Lines of one order (item_id, ticket_type_id, quantity, optional fee_kind).
	 * @return array<int,int> ticket_type_id => item_id.
	 */
	public static function legacy_lines( array $lines ) {
		$first = array();
		$with_units = array();
		foreach ( $lines as $line ) {
			if ( ! is_object( $line ) || ServiceFee::is_fee_line( $line ) ) { continue; }
			$type = (int) $line->ticket_type_id;
			$id = (int) $line->item_id;
			if ( ! isset( $first[ $type ] ) || $id < $first[ $type ] ) { $first[ $type ] = $id; }
			if ( (int) $line->quantity > 0 && ( ! isset( $with_units[ $type ] ) || $id < $with_units[ $type ] ) ) { $with_units[ $type ] = $id; }
		}
		return $with_units + $first;
	}

	/**
	 * Order line of each ticket: its own line (schema 3.18.7) when that line belongs to the order and the
	 * ticket type, else the legacy line of its type (legacy_lines()).
	 *
	 * @param object[] $tickets Ticket rows (ticket_id, ticket_type_id, optional item_id).
	 * @param object[] $lines   Lines of the same order (item_id, ticket_type_id, quantity, optional fee_kind).
	 * @return array<int,int> ticket_id => item_id (0 when the order has no line of the ticket's type).
	 */
	public static function resolve( array $tickets, array $lines ) {
		$type_of = array();
		foreach ( $lines as $line ) {
			if ( is_object( $line ) && ! ServiceFee::is_fee_line( $line ) ) { $type_of[ (int) $line->item_id ] = (int) $line->ticket_type_id; }
		}
		$legacy = self::legacy_lines( $lines );
		$out = array();
		foreach ( $tickets as $ticket ) {
			if ( ! is_object( $ticket ) ) { continue; }
			$type = (int) $ticket->ticket_type_id;
			$own = (int) ( $ticket->item_id ?? 0 );
			$out[ (int) $ticket->ticket_id ] = $own && ( $type_of[ $own ] ?? -1 ) === $type ? $own : (int) ( $legacy[ $type ] ?? 0 );
		}
		return $out;
	}

	/**
	 * Lines of the given tickets of one order (one query each for tickets and lines).
	 *
	 * @param int   $order_id   Order.
	 * @param int[] $ticket_ids Tickets (others than the order's are ignored).
	 * @return array<int,int> ticket_id => item_id, see resolve().
	 */
	public static function for_tickets( $order_id, array $ticket_ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ticket_ids ) ) );
		if ( ! $ids || ! absint( $order_id ) ) { return array(); }
		$p = $wpdb->prefix;
		$tickets = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_id,ticket_type_id' . ( self::tickets_ready() ? ',item_id' : '' ) . " FROM {$p}wpcap_tickets WHERE order_id=%d AND ticket_id IN (" . implode( ',', $ids ) . ')', absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list, literal column.
		$lines = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT item_id,ticket_type_id,quantity' . ( ServiceFee::ready() ? ',fee_kind' : '' ) . " FROM {$p}wpcap_order_items WHERE order_id=%d ORDER BY item_id", absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- literal column.
		return self::resolve( $tickets, $lines );
	}

	/**
	 * Order line of one ticket (row with ticket_id, order_id, ticket_type_id and optional item_id); 0 when the
	 * order has no line of its type. With $lock the line row is locked (inside the caller's transaction).
	 */
	public static function of_ticket( $ticket, $lock = false ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$order_id = is_object( $ticket ) ? (int) ( $ticket->order_id ?? 0 ) : 0;
		if ( ! $order_id ) { return 0; }
		$own = isset( $ticket->item_id ) ? (int) $ticket->item_id : 0;
		if ( ! isset( $ticket->item_id ) && ! empty( $ticket->ticket_id ) && self::tickets_ready() ) {
			$own = (int) $wpdb->get_var( $wpdb->prepare( "SELECT item_id FROM {$p}wpcap_tickets WHERE ticket_id=%d", (int) $ticket->ticket_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix.
		}
		$fee = ServiceFee::ready() ? " AND fee_kind=''" : '';
		// Its own line when it is a line of the order and type, else the legacy line of the type.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT item_id FROM {$p}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d$fee ORDER BY item_id=%d DESC,quantity>0 DESC,item_id LIMIT 1" . ( $lock ? ' FOR UPDATE' : '' ), $order_id, (int) $ticket->ticket_type_id, $own ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- literal fragments.
	}

	/**
	 * Splits amounts stored per ticket type (price_snapshot.line_discounts, voucher_lines) over the lines of
	 * that type. A type with one line gives it the whole amount (as before 3.18.7); several lines of one type
	 * first get their own stored discount (discount_minor, when $with_own and present) and share the rest by
	 * their remaining amount (Orders::allocate(), exact to the minor unit). Service fee lines get nothing.
	 *
	 * @param object[] $lines    Order lines (ticket_type_id, line_total_minor, optional fee_kind, discount_minor).
	 * @param int[]    $per_type ticket_type_id => amount.
	 * @param bool     $with_own Whether the lines' own discount_minor is part of the per-type amount.
	 * @return array<int|string,int> Key of $lines => amount; lines of types without an amount are left out.
	 */
	public static function split_per_type( array $lines, array $per_type, $with_own = true ) {
		$groups = array();
		foreach ( $lines as $key => $line ) {
			if ( ! is_object( $line ) || ServiceFee::is_fee_line( $line ) || ! array_key_exists( (int) $line->ticket_type_id, $per_type ) ) { continue; }
			$groups[ (int) $line->ticket_type_id ][] = $key;
		}
		$out = array();
		foreach ( $groups as $type => $keys ) {
			$amount = max( 0, (int) $per_type[ $type ] );
			if ( 1 === count( $keys ) ) {
				$out[ $keys[0] ] = $amount;
				continue;
			}
			$own = array();
			$rest = array();
			foreach ( $keys as $key ) {
				$own[ $key ] = $with_own && isset( $lines[ $key ]->discount_minor ) ? max( 0, (int) $lines[ $key ]->discount_minor ) : 0;
				$rest[ $key ] = max( 0, (int) $lines[ $key ]->line_total_minor - $own[ $key ] );
			}
			if ( array_sum( $own ) > $amount ) {
				$own = array_fill_keys( $keys, 0 );
				foreach ( $keys as $key ) { $rest[ $key ] = max( 0, (int) $lines[ $key ]->line_total_minor ); }
			}
			$shares = Orders::allocate( $rest, $amount - array_sum( $own ) );
			foreach ( $keys as $key ) { $out[ $key ] = $own[ $key ] + (int) $shares[ $key ]; }
		}
		return $out;
	}

	/**
	 * Ticket line of each service fee line (A425): the line named in its snapshot (fee_parent, written since
	 * 3.18.7); without it the n-th per-ticket fee line of a type belongs to the n-th line of that type (fee
	 * lines are written in line order; before 3.18.7 an order had one line per type) and the per-order fee
	 * to the first line of its type.
	 *
	 * @param object[] $lines Order lines in item order (ticket_type_id, fee_kind, optional item_id, line_snapshot).
	 * @return array<int|string,int|string> Key of a fee line => key of its ticket line in $lines.
	 */
	public static function fee_parents( array $lines ) {
		$by_item = array();
		$by_type = array();
		foreach ( $lines as $key => $line ) {
			if ( ! is_object( $line ) || ServiceFee::is_fee_line( $line ) ) { continue; }
			if ( isset( $line->item_id ) ) { $by_item[ (int) $line->item_id ] = $key; }
			$by_type[ (int) $line->ticket_type_id ][] = $key;
		}
		$out = array();
		$seen = array();
		foreach ( $lines as $key => $line ) {
			if ( ! is_object( $line ) || ! ServiceFee::is_fee_line( $line ) ) { continue; }
			$type = (int) $line->ticket_type_id;
			$snapshot = isset( $line->line_snapshot ) ? json_decode( (string) $line->line_snapshot, true ) : null;
			$parent = is_array( $snapshot ) ? (int) ( $snapshot['fee_parent'] ?? 0 ) : 0;
			if ( $parent && isset( $by_item[ $parent ] ) ) {
				$out[ $key ] = $by_item[ $parent ];
			} elseif ( ! empty( $by_type[ $type ] ) ) {
				$n = ServiceFee::KIND_TICKET === (string) $line->fee_kind ? ( $seen[ $type ] ?? 0 ) : 0;
				$out[ $key ] = $by_type[ $type ][ min( $n, count( $by_type[ $type ] ) - 1 ) ];
				if ( ServiceFee::KIND_TICKET === (string) $line->fee_kind ) { $seen[ $type ] = $n + 1; }
			}
		}
		return $out;
	}

	/** Whether a line (paid values) carries nothing: created by an exchange. */
	public static function is_moved_in( $line ) {
		return 0 === (int) $line->quantity && 0 === (int) $line->line_total_minor;
	}
}
