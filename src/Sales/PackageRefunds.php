<?php
/**
 * Refund of whole packages in one step (packages follow-up (2), schema 3.18.8).
 *
 * One refund gives back N whole packages of an order:
 *  - the tickets of the ticket components (per component the first open tickets of its type,
 *    N × units per package), revoked and released like every ticket refund;
 *  - the units of the add-on components and of the package line itself, stored on the refund as
 *    `wpcap_refunds.line_units` (ticket_type_id => units of lines without tickets).
 * The amount is the share of all these lines (tickets as before, add-on components with their
 * allocated line value, the package line carries none), so the add-on share no longer waits for the
 * last ticket or a separate "Betrag erstatten". The credit note splits the refund onto the lines by
 * the same units (Invoices::refund_line_parts()), and the booking takes the add-on and package units
 * out of their lines (refunded_quantity) in the statement that completes the refund.
 *
 * A package is refundable as a whole while every component still has enough open units: tickets that
 * are refundable and not bound by a pending refund, add-on units not refunded or bound. A package
 * with a ticket refunded on its own is no longer whole; the rest goes back per ticket or amount, as
 * before.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Sales;

use PassCaptain\Orders;
use PassCaptain\Refunds;
use PassCaptain\ServiceFee;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class PackageRefunds {

	/** Whether whole-package refunds can be stored (package schema and wpcap_refunds.line_units). */
	public static function ready() {
		return Packages::ready() && Refunds::lines_ready();
	}

	/**
	 * Refund state of the packages of an order.
	 *
	 * @param int   $order_id       Order.
	 * @param int[] $reserved_ids   Tickets bound by pending or running refunds.
	 * @param array $reserved_units ticket_type_id => units bound by pending or running refunds.
	 * @return array|null Package id => {package_id, name, quantity, open, components: type id =>
	 *                    {per_package, admits, tickets (open ticket ids), units (open units)}}; null when a read failed.
	 */
	public static function state( $order_id, array $reserved_ids = array(), array $reserved_units = array() ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$order_id = absint( $order_id );
		if ( ! $order_id || ! Packages::ready() ) { return array(); }
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT item_id,ticket_type_id,quantity,refunded_quantity,line_snapshot' . ( ServiceFee::ready() ? ',fee_kind' : '' ) . ' FROM %i WHERE order_id=%d ORDER BY item_id', $p . 'wpcap_order_items', $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal column list.
		if ( self::db_failed() ) { return null; }
		$packages = array();
		$parts = array();
		$left = array();
		foreach ( (array) $items as $item ) {
			if ( '' !== (string) ( $item->fee_kind ?? '' ) ) { continue; }
			$mark = Packages::line_package( $item );
			if ( ! is_array( $mark ) ) { continue; }
			$type = (int) $item->ticket_type_id;
			$open = max( 0, (int) $item->quantity - (int) $item->refunded_quantity );
			if ( isset( $mark['components'] ) ) {
				$packages[ $type ] = array(
					'quantity' => ( $packages[ $type ]['quantity'] ?? 0 ) + (int) $item->quantity,
					'left' => ( $packages[ $type ]['left'] ?? 0 ) + $open,
				);
			} elseif ( ! empty( $mark['package_id'] ) && (int) ( $mark['per_package'] ?? 0 ) > 0 ) {
				$parts[ (int) $mark['package_id'] ][ $type ] = (int) $mark['per_package'];
				$left[ $type ] = ( $left[ $type ] ?? 0 ) + $open;
			}
		}
		if ( ! $packages ) { return array(); }
		$ids = array_keys( $packages );
		foreach ( $parts as $components ) { $ids = array_merge( $ids, array_keys( $components ) ); }
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$rows = array();
		foreach ( (array) $wpdb->get_results( 'SELECT ticket_type_id,name' . Addons::column_sql( '' ) . " FROM {$p}wpcap_ticket_types WHERE ticket_type_id IN (" . implode( ',', $ids ) . ')' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list and literal column.
			$rows[ (int) $row->ticket_type_id ] = $row;
		}
		if ( self::db_failed() ) { return null; }
		$tickets = Orders::refundable_tickets( $order_id, $failed );
		if ( $failed ) { return null; }
		$reserved = array_flip( array_map( 'intval', $reserved_ids ) );
		$open_tickets = array();
		foreach ( (array) $tickets as $ticket ) {
			if ( isset( $reserved[ (int) $ticket->ticket_id ] ) ) { continue; }
			$open_tickets[ (int) $ticket->ticket_type_id ][] = (int) $ticket->ticket_id;
		}
		$out = array();
		foreach ( $packages as $package_id => $package ) {
			$open = max( 0, $package['left'] - (int) ( $reserved_units[ $package_id ] ?? 0 ) );
			$components = array();
			foreach ( $parts[ $package_id ] ?? array() as $type => $per_package ) {
				$admits = isset( $rows[ $type ] ) ? Addons::admits( $rows[ $type ] ) : true;
				$type_tickets = $admits ? ( $open_tickets[ $type ] ?? array() ) : array();
				sort( $type_tickets );
				$units = $admits ? count( $type_tickets ) : max( 0, ( $left[ $type ] ?? 0 ) - (int) ( $reserved_units[ $type ] ?? 0 ) );
				$open = min( $open, intdiv( $units, $per_package ) );
				$components[ $type ] = array( 'per_package' => $per_package, 'admits' => $admits, 'tickets' => $type_tickets, 'units' => $units );
			}
			// A package line without any component line is no package this refund can take apart.
			if ( ! $components ) { $open = 0; }
			$out[ $package_id ] = array(
				'package_id' => (int) $package_id,
				'name' => isset( $rows[ $package_id ] ) ? (string) $rows[ $package_id ]->name : '',
				'quantity' => (int) $package['quantity'],
				'open' => (int) $open,
				'components' => $components,
			);
		}
		return $out;
	}

	/**
	 * Tickets and line units of a refund of $count whole packages (call under the order lock).
	 *
	 * @param int   $order_id       Order.
	 * @param int   $package_id     Ticket type id of the package.
	 * @param int   $count          Packages to refund (≥ 1).
	 * @param int[] $reserved_ids   Tickets bound by pending or running refunds.
	 * @param array $reserved_units ticket_type_id => units bound by pending or running refunds.
	 * @return array|\WP_Error {ticket_ids, line_units}
	 */
	public static function plan( $order_id, $package_id, $count, array $reserved_ids = array(), array $reserved_units = array() ) {
		if ( ! self::ready() ) {
			return new \WP_Error( 'wpcap_refund_package_schema', __( 'Die Datenbank-Aktualisierung für Paket-Erstattungen steht noch aus. Bitte versuche es später erneut.', 'pass-captain' ), array( 'status' => 503, 'retryable' => true ) );
		}
		$state = self::state( $order_id, $reserved_ids, $reserved_units );
		if ( null === $state ) { return new \WP_Error( 'wpcap_db_busy', __( 'Die Erstattung konnte gerade nicht berechnet werden. Bitte erneut versuchen.', 'pass-captain' ), array( 'status' => 503, 'retryable' => true ) ); }
		$package_id = absint( $package_id );
		$count = (int) $count;
		if ( ! isset( $state[ $package_id ] ) ) {
			return new \WP_Error( 'wpcap_refund_package', __( 'Dieses Paket gehört nicht zur Bestellung.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$package = $state[ $package_id ];
		if ( $count < 1 || $count > $package['open'] ) {
			$message = $package['open'] < 1
				? __( 'Von diesem Paket ist keines mehr vollständig offen (Tickets wurden einzeln erstattet oder eine Erstattung läuft). Einzelne Tickets oder einen Betrag kannst du weiterhin erstatten.', 'pass-captain' )
				/* translators: %d: number of packages that can still be refunded as a whole */
				: sprintf( _n( 'Von diesem Paket ist nur noch %d vollständig erstattbar.', 'Von diesem Paket sind nur noch %d vollständig erstattbar.', $package['open'], 'pass-captain' ), $package['open'] );
			return new \WP_Error( 'wpcap_refund_package_open', $message, array( 'status' => 409, 'open' => (int) $package['open'] ) );
		}
		$ticket_ids = array();
		$line_units = array( $package_id => $count );
		foreach ( $package['components'] as $type => $component ) {
			$units = $count * (int) $component['per_package'];
			if ( $component['admits'] ) {
				$ticket_ids = array_merge( $ticket_ids, array_slice( $component['tickets'], 0, $units ) );
			} else {
				$line_units[ (int) $type ] = ( $line_units[ (int) $type ] ?? 0 ) + $units;
			}
		}
		sort( $ticket_ids );
		ksort( $line_units );
		return array( 'ticket_ids' => array_values( array_map( 'intval', $ticket_ids ) ), 'line_units' => $line_units );
	}

	/**
	 * Whether the last query failed.
	 *
	 * @phpstan-impure
	 */
	private static function db_failed() {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}
}
