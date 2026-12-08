<?php
/**
 * Refund of whole packages in one step (package follow-up 2, schema 3.18.8).
 *
 * A package (Sales\Packages) is sold as a package line (no amount, no ticket), one line per ticket
 * component (real tickets) and one line per add-on component (no tickets). Refunds are ticket based, so
 * before this class a single package of several could only be refunded with the shares of its tickets;
 * the share of its add-on components went back only with the last tickets of the order or as an amount.
 *
 * A package refund (Refunds::request() / Refunds::preview() with the option `packages`:
 * package ticket type id => number of packages) resolves the packages into
 *  - the tickets of the ticket components (per package the component quantity; unused tickets first,
 *    then the lowest ticket id; tickets moved to another date by an exchange count for their component),
 *  - units of the lines without tickets: the add-on components (per package the component quantity) and
 *    the package line itself (one unit per package).
 * The tickets are refunded like any ticket refund; the units are stored with the refund
 * (`wpcap_refunds.line_units`, JSON {packages: {id: n}, lines: [{item_id, ticket_type_id, quantity}]}).
 * Their value (line after discount ÷ quantity × units, same cash scaling as tickets) is added to the
 * refund amount with the VAT of their lines; credit notes, reports and settlements weight these lines
 * accordingly (Invoices::refund_line_parts(), credit_note_split()). When the booking completes, the units
 * count as refunded on their lines (`wpcap_order_items.refunded_quantity`), so the capacity of the add-on
 * products and of the package is released and a package is never refunded twice. A refund of the last
 * open tickets still refunds the rest of the order (unchanged rule).
 *
 * Amount-only refunds ("Betrag erstatten") are not attributed to lines: an add-on share refunded that way
 * earlier is not known here; the amount of a package refund is capped by the order's remaining amount.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Sales;

use PassCaptain\Log;
use PassCaptain\OrderLines;
use PassCaptain\Orders;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class PackageRefunds {
	/** Most packages of one type in one refund request. */
	const MAX_PER_REQUEST = 500;

	/** Refund statuses whose units count as given back (booked; a reversed refund keeps them, like its tickets). */
	const BOOKED = array( 'completed', 'reversed' );

	/** Refund statuses whose units are reserved (not yet booked). */
	const OPEN = array( 'pending_approval', 'approved', 'processing' );

	/** Whether wpcap_refunds.line_units exists (schema 3.18.8) and packages are known. */
	public static function ready() {
		return Packages::ready() && Log::has_column( 'wpcap_refunds', 'line_units' );
	}

	/** SELECT column of the units (",r.line_units"), '' before schema 3.18.8. */
	public static function column( $alias = 'r' ) {
		$alias = preg_replace( '/[^a-z_]/', '', (string) $alias );
		return Log::has_column( 'wpcap_refunds', 'line_units' ) ? ',' . ( '' !== $alias ? $alias . '.' : '' ) . 'line_units' : '';
	}

	/**
	 * Units of a refund row (array or object): {packages: package id => count, lines: [{item_id,
	 * ticket_type_id, quantity}]}; empty lists for refunds without units.
	 *
	 * @param array|object|string|null $refund Refund row or the stored JSON.
	 * @return array{packages: array<int,int>, lines: array<int, array{item_id: int, ticket_type_id: int, quantity: int}>}
	 */
	public static function decode( $refund ) {
		if ( is_object( $refund ) ) { $refund = (array) $refund; }
		$raw = is_array( $refund ) ? ( $refund['line_units'] ?? null ) : $refund;
		$data = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$out = array( 'packages' => array(), 'lines' => array() );
		if ( ! is_array( $data ) ) { return $out; }
		foreach ( is_array( $data['packages'] ?? null ) ? $data['packages'] : array() as $id => $count ) {
			if ( absint( $id ) && absint( $count ) ) { $out['packages'][ absint( $id ) ] = absint( $count ); }
		}
		foreach ( is_array( $data['lines'] ?? null ) ? $data['lines'] : array() as $line ) {
			if ( ! is_array( $line ) || ! absint( $line['item_id'] ?? 0 ) || ! absint( $line['quantity'] ?? 0 ) ) { continue; }
			$out['lines'][] = array( 'item_id' => absint( $line['item_id'] ), 'ticket_type_id' => absint( $line['ticket_type_id'] ?? 0 ), 'quantity' => absint( $line['quantity'] ) );
		}
		return $out;
	}

	/** Stored JSON of a plan (plan()); '' without units. */
	public static function encode( array $plan ) {
		$lines = array();
		foreach ( (array) ( $plan['lines'] ?? array() ) as $line ) {
			$lines[] = array( 'item_id' => (int) $line['item_id'], 'ticket_type_id' => (int) $line['ticket_type_id'], 'quantity' => (int) $line['quantity'] );
		}
		if ( ! $lines ) { return ''; }
		$packages = array();
		foreach ( (array) ( $plan['packages'] ?? array() ) as $id => $count ) { $packages[ (string) (int) $id ] = (int) $count; }
		return (string) wp_json_encode( array( 'packages' => (object) $packages, 'lines' => $lines ) );
	}

	/** Item id => units of a decoded refund (decode()). */
	public static function units( $refund ) {
		$out = array();
		foreach ( self::decode( $refund )['lines'] as $line ) { $out[ $line['item_id'] ] = ( $out[ $line['item_id'] ] ?? 0 ) + $line['quantity']; }
		return $out;
	}

	/**
	 * Units of the order's lines bound by its refunds in the given statuses (item id => units).
	 *
	 * @param string[] $statuses          Refund statuses.
	 * @param int      $exclude_refund_id Refund left out.
	 * @return array<int,int>|null Null when the read failed.
	 */
	public static function bound_units( $order_id, array $statuses, $exclude_refund_id = 0 ) {
		if ( ! self::ready() ) { return array(); }
		global $wpdb;
		$statuses = array_values( array_map( static function ( $s ) { return preg_replace( '/[^a-z_]/', '', (string) $s ); }, $statuses ) );
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT line_units FROM %i WHERE order_id=%d AND refund_id<>%d AND line_units IS NOT NULL AND line_units<>\'\' AND status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')', array_merge( array( $wpdb->prefix . 'wpcap_refunds', absint( $order_id ), absint( $exclude_refund_id ) ), $statuses ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders.
		if ( '' !== (string) $wpdb->last_error ) { return null; }
		$out = array();
		foreach ( (array) $rows as $json ) {
			foreach ( self::units( (string) $json ) as $item_id => $units ) { $out[ $item_id ] = ( $out[ $item_id ] ?? 0 ) + $units; }
		}
		return $out;
	}

	/**
	 * Lines of an order with their ticket type and package mark, in item order.
	 *
	 * @return object[]|null item_id => row (item_id, ticket_type_id, quantity, refunded_quantity, kind, name,
	 *                       price_minor, occurrence_id, mark); null when the read failed.
	 */
	private static function lines( $order_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT oi.item_id,oi.ticket_type_id,oi.quantity,oi.refunded_quantity,oi.line_snapshot,tt.name,tt.price_minor,tt.occurrence_id' . Addons::column_sql( 'tt' ) . ' FROM %i oi LEFT JOIN %i tt ON tt.ticket_type_id=oi.ticket_type_id WHERE oi.order_id=%d ORDER BY oi.item_id', $wpdb->prefix . 'wpcap_order_items', $wpdb->prefix . 'wpcap_ticket_types', absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Addons::column_sql() is a literal column.
		if ( '' !== (string) $wpdb->last_error ) { return null; }
		$out = array();
		foreach ( (array) $rows as $row ) {
			$row->mark = Packages::line_package( $row );
			unset( $row->line_snapshot );
			$out[ (int) $row->item_id ] = $row;
		}
		return $out;
	}

	/**
	 * Packages of an order and how many of them can still be refunded as a whole (admin refund form).
	 *
	 * @param object $order        Order row.
	 * @param int[]  $reserved_ids Tickets of refunds that are pending or running.
	 * @return array[] package ticket type id => {package_id, name, quantity, refunded, pending, refundable}.
	 */
	public static function overview( $order, array $reserved_ids = array() ) {
		if ( ! self::ready() || ! is_object( $order ) ) { return array(); }
		$lines = self::lines( (int) $order->order_id );
		$open = self::bound_units( (int) $order->order_id, self::OPEN );
		if ( null === $lines || null === $open ) { return array(); }
		$out = array();
		foreach ( $lines as $line ) {
			if ( ! Packages::is_package( $line ) || ! isset( $line->mark['components'] ) ) { continue; }
			$id = (int) $line->ticket_type_id;
			$entry = $out[ $id ] ?? array( 'package_id' => $id, 'name' => (string) $line->name, 'quantity' => 0, 'refunded' => 0, 'pending' => 0, 'refundable' => 0 );
			$entry['quantity'] += (int) $line->quantity;
			$entry['refunded'] += (int) $line->refunded_quantity;
			$entry['pending'] += (int) ( $open[ (int) $line->item_id ] ?? 0 );
			$out[ $id ] = $entry;
		}
		foreach ( $out as $id => $entry ) {
			$left = max( 0, $entry['quantity'] - $entry['refunded'] - $entry['pending'] );
			// The largest number whose tickets are still open (one query per step; packages per order are few).
			for ( $n = $left; $n > 0; --$n ) {
				if ( ! is_wp_error( self::plan( $order, array( $id => $n ), $reserved_ids ) ) ) { break; }
			}
			$out[ $id ]['refundable'] = $n;
		}
		return $out;
	}

	/**
	 * Resolves whole packages into tickets and line units (call under the order row lock for a request).
	 *
	 * @param object         $order        Order row.
	 * @param array          $packages     Package ticket type id => number of packages.
	 * @param int[]          $reserved_ids Tickets of refunds that are pending or running (not available).
	 * @return array|\WP_Error {ticket_ids: int[], lines: [{item_id, ticket_type_id, quantity}], packages: id => n}
	 */
	public static function plan( $order, array $packages, array $reserved_ids = array() ) {
		if ( ! self::ready() ) {
			return new \WP_Error( 'wpcap_refund_packages_unavailable', __( 'Paket-Erstattungen sind erst nach dem Datenbank-Update verfügbar.', 'pass-captain' ), array( 'status' => 409 ) );
		}
		$wanted = array();
		foreach ( $packages as $id => $count ) {
			$count = is_scalar( $count ) && preg_match( '/^\d{1,4}$/', trim( (string) $count ) ) ? (int) $count : -1;
			if ( ! absint( $id ) || $count < 0 || $count > self::MAX_PER_REQUEST ) { return self::invalid(); }
			if ( $count > 0 ) { $wanted[ absint( $id ) ] = $count; }
		}
		if ( ! $wanted ) { return self::invalid(); }
		ksort( $wanted );
		$order_id = (int) $order->order_id;
		$lines = self::lines( $order_id );
		$open_units = self::bound_units( $order_id, self::OPEN );
		$tickets = Orders::refundable_tickets( $order_id, $failed );
		if ( null === $lines || null === $open_units || $failed ) {
			return \PassCaptain\Errors::busy( __( 'Die Erstattung konnte gerade nicht berechnet werden. Bitte erneut versuchen.', 'pass-captain' ) );
		}
		$reserved = array_flip( array_map( 'intval', $reserved_ids ) );
		$open_ids = array();
		foreach ( (array) $tickets as $ticket ) {
			if ( ! isset( $reserved[ (int) $ticket->ticket_id ] ) ) { $open_ids[] = (int) $ticket->ticket_id; }
		}
		// Open tickets per order line (packages follow-up 1: a type may be on its own and in packages in one
		// order; only the tickets of this package's lines count).
		$free = array(); // item id => open ticket ids.
		foreach ( OrderLines::for_tickets( $order_id, $open_ids ) as $ticket_id => $item_id ) {
			if ( $item_id ) { $free[ (int) $item_id ][] = (int) $ticket_id; }
		}
		$used = $open_ids ? array_flip( Orders::used_ticket_ids( $open_ids ) ) : array();
		foreach ( $free as $item_id => $ids ) {
			// Unused tickets first, then in ticket order.
			usort( $ids, static function ( $a, $b ) use ( $used ) { return ( isset( $used[ $a ] ) <=> isset( $used[ $b ] ) ) ?: $a <=> $b; } );
			$free[ $item_id ] = $ids;
		}
		$left = array(); // item id => units still refundable.
		foreach ( $lines as $item_id => $line ) {
			$left[ $item_id ] = max( 0, (int) $line->quantity - (int) $line->refunded_quantity - (int) ( $open_units[ $item_id ] ?? 0 ) );
		}
		$plan = array( 'ticket_ids' => array(), 'lines' => array(), 'packages' => $wanted );
		foreach ( $wanted as $package_id => $count ) {
			$package_lines = array_filter( $lines, static function ( $line ) use ( $package_id ) { return (int) $line->ticket_type_id === $package_id && Packages::is_package( $line ) && isset( $line->mark['components'] ); } );
			if ( ! $package_lines ) {
				return new \WP_Error( 'wpcap_refund_package_unknown', __( 'Dieses Paket gehört nicht zur Bestellung.', 'pass-captain' ), array( 'status' => 400, 'package_id' => $package_id ) );
			}
			$taken = self::take( $package_lines, $left, $count );
			if ( null === $taken ) {
				return new \WP_Error( 'wpcap_refund_package_count', __( 'So viele Pakete sind in dieser Bestellung nicht mehr offen (bereits erstattet oder eine Erstattung läuft).', 'pass-captain' ), array( 'status' => 409, 'package_id' => $package_id ) );
			}
			$plan['lines'] = array_merge( $plan['lines'], $taken );
			$components = array();
			foreach ( (array) reset( $package_lines )->mark['components'] as $component_id => $per_package ) {
				if ( absint( $component_id ) && absint( $per_package ) ) { $components[ absint( $component_id ) ] = absint( $per_package ); }
			}
			$members = array_filter( $lines, static function ( $line ) use ( $package_id ) { return (int) ( $line->mark['package_id'] ?? 0 ) === $package_id; } );
			foreach ( $components as $component_id => $per_package ) {
				$need = $count * $per_package;
				$component_lines = array_filter( $members, static function ( $line ) use ( $component_id ) { return (int) $line->ticket_type_id === $component_id; } );
				$component = $component_lines ? reset( $component_lines ) : null;
				if ( $component && ! Addons::admits( $component ) ) {
					$taken = self::take( $component_lines, $left, $need );
					if ( null === $taken ) {
						return new \WP_Error( 'wpcap_refund_package_count', __( 'So viele Pakete sind in dieser Bestellung nicht mehr offen (bereits erstattet oder eine Erstattung läuft).', 'pass-captain' ), array( 'status' => 409, 'package_id' => $package_id ) );
					}
					$plan['lines'] = array_merge( $plan['lines'], $taken );
					continue;
				}
				// Tickets of the component's lines in this package, then of its lines moved to another date of the
				// same ticket type (exchange keeps the package mark on the new line).
				$sources = array_keys( $component_lines );
				foreach ( $members as $item_id => $line ) {
					if ( ! isset( $components[ (int) $line->ticket_type_id ] ) && Addons::admits( $line ) && ( ! $component || self::same_type( $component, $line ) ) ) { $sources[] = (int) $item_id; }
				}
				$picked = array();
				foreach ( array_unique( $sources ) as $item_id ) {
					$missing = $need - count( $picked );
					if ( $missing > 0 && ! empty( $free[ $item_id ] ) ) { $picked = array_merge( $picked, array_splice( $free[ $item_id ], 0, $missing ) ); }
				}
				if ( count( $picked ) < $need ) {
					return new \WP_Error( 'wpcap_refund_package_tickets', __( 'Für ein ganzes Paket fehlen offene Tickets (einzeln erstattet, widerrufen oder in Erstattung). Bitte die übrigen Tickets einzeln erstatten.', 'pass-captain' ), array( 'status' => 409, 'package_id' => $package_id, 'ticket_type_id' => $component_id ) );
				}
				$plan['ticket_ids'] = array_merge( $plan['ticket_ids'], $picked );
			}
		}
		sort( $plan['ticket_ids'] );
		return $plan;
	}

	/**
	 * Takes units from lines (item order) as far as they are left; null when there are not enough.
	 *
	 * @param object[]       $lines Lines (item id => row).
	 * @param array<int,int> $left  Item id => units left (reduced by the units taken).
	 * @param int            $units Units to take.
	 */
	private static function take( array $lines, array &$left, $units ) {
		$units = (int) $units;
		$available = 0;
		foreach ( array_keys( $lines ) as $item_id ) { $available += (int) ( $left[ $item_id ] ?? 0 ); }
		if ( $available < $units ) { return null; }
		$out = array();
		foreach ( $lines as $item_id => $line ) {
			if ( $units <= 0 ) { break; }
			$key   = (int) $item_id;
			$share = min( $units, (int) ( $left[ $key ] ?? 0 ) );
			if ( $share < 1 ) { continue; }
			$out[]        = array( 'item_id' => $key, 'ticket_type_id' => (int) $line->ticket_type_id, 'quantity' => $share );
			$left[ $key ] = (int) ( $left[ $key ] ?? 0 ) - $share;
			$units       -= $share;
		}
		return $out;
	}

	/** Same ticket type on another date (exchange of a package ticket): same name (case-insensitive) and list price. */
	private static function same_type( $a, $b ) {
		$norm = static function ( $name ) { return mb_strtolower( trim( (string) $name ) ); };
		return $norm( $a->name ) === $norm( $b->name ) && (int) $a->price_minor === (int) $b->price_minor;
	}

	/**
	 * Execution check under the order lock: the units of the refund are still on their lines (not taken by
	 * a refund booked or running since the request).
	 *
	 * @return string|null '' when fine, a message when not, null when a read failed.
	 */
	public static function conflict( array $refund ) {
		$units = self::units( $refund );
		if ( ! $units ) { return ''; }
		global $wpdb;
		$order_id = (int) $refund['order_id'];
		$running = self::bound_units( $order_id, array( 'processing' ), (int) $refund['refund_id'] );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT item_id,quantity,refunded_quantity FROM %i WHERE order_id=%d AND item_id IN (' . implode( ',', array_map( 'intval', array_keys( $units ) ) ) . ') FOR UPDATE', $wpdb->prefix . 'wpcap_order_items', $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		if ( null === $running || '' !== (string) $wpdb->last_error ) { return null; }
		$found = array();
		foreach ( (array) $rows as $row ) { $found[ (int) $row->item_id ] = $row; }
		foreach ( $units as $item_id => $count ) {
			$row = $found[ $item_id ] ?? null;
			if ( ! $row || (int) $row->refunded_quantity + (int) ( $running[ $item_id ] ?? 0 ) + $count > (int) $row->quantity ) {
				return __( 'Mindestens ein Paket wurde inzwischen bereits erstattet; die Erstattung wurde nicht ausgeführt.', 'pass-captain' );
			}
		}
		return '';
	}

	/**
	 * Books the units of a refund on their lines (refunded_quantity) inside the booking transaction of
	 * Refunds::finish_locally(). Idempotent: each line is raised to the units of all booked refunds of the
	 * order plus this one (never lowered), so a repeat after a lost connection books nothing twice.
	 *
	 * @param array $refund Refund row (refund_id, order_id, line_units).
	 * @return array|false ticket_type_id => units released now; false on a database error.
	 */
	public static function book( array $refund ) {
		$units = self::units( $refund );
		if ( ! $units ) { return array(); }
		global $wpdb;
		$p = $wpdb->prefix;
		$order_id = (int) $refund['order_id'];
		$booked = self::bound_units( $order_id, self::BOOKED, (int) $refund['refund_id'] );
		if ( null === $booked ) { return false; }
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT item_id,ticket_type_id,quantity,refunded_quantity FROM %i WHERE order_id=%d AND item_id IN (' . implode( ',', array_map( 'intval', array_keys( $units ) ) ) . ') ORDER BY item_id FOR UPDATE', $p . 'wpcap_order_items', $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		if ( '' !== (string) $wpdb->last_error ) { return false; }
		$released = array();
		foreach ( (array) $rows as $row ) {
			$item_id = (int) $row->item_id;
			$target = min( (int) $row->quantity, (int) ( $booked[ $item_id ] ?? 0 ) + (int) $units[ $item_id ] );
			if ( $target <= (int) $row->refunded_quantity ) { continue; }
			$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET refunded_quantity=%d WHERE item_id=%d AND refunded_quantity<%d', $p . 'wpcap_order_items', $target, $item_id, $target ) );
			if ( false === $changed ) { return false; }
			$released[ (int) $row->ticket_type_id ] = ( $released[ (int) $row->ticket_type_id ] ?? 0 ) + $target - (int) $row->refunded_quantity;
		}
		return $released;
	}

	/**
	 * Value of line units for a refund: [gross after discount, VAT, gross after discount] in minor units
	 * (floats are rounded by the caller, like the ticket shares of Refunds).
	 *
	 * @param object[]       $items Order lines with item_id, quantity, line_total_minor, tax_minor (item order).
	 * @param int[]          $after Gross after discount per line index (Reports\Data::allocate_discount()).
	 * @param array<int,int> $units Item id => units.
	 * @return float[] [gross before discount, VAT, gross after discount]
	 */
	public static function shares( array $items, array $after, array $units ) {
		$gross = 0.0;
		$tax = 0.0;
		$base = 0.0;
		if ( ! $units ) { return array( $gross, $tax, $base ); }
		foreach ( array_values( $items ) as $i => $item ) {
			$count = (int) ( $units[ (int) ( $item->item_id ?? 0 ) ] ?? 0 );
			if ( $count < 1 ) { continue; }
			$q = max( 1, (int) $item->quantity );
			$gross += (int) $item->line_total_minor * $count / $q;
			$tax += (int) $item->tax_minor * $count / $q;
			$base += (int) ( $after[ $i ] ?? 0 ) * $count / $q;
		}
		return array( $gross, $tax, $base );
	}

	private static function invalid() {
		return new \WP_Error( 'wpcap_refund_packages', __( 'Bitte die Anzahl der zu erstattenden Pakete angeben (ganze Zahl größer als 0).', 'pass-captain' ), array( 'status' => 400 ) );
	}
}
