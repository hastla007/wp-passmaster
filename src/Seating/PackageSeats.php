<?php
/**
 * Packages with seat map components (packages follow-up 4, pk4).
 *
 * A package (Sales\Packages) itself never gets a seat: its line holds no ticket. Its ticket components are
 * ordinary order lines of their own ticket types, so a component whose type is mapped to zones of the seat
 * map of its date needs one seat per ticket – chosen in the checkout like a single ticket of that type
 * (payload `seats`, keyed by the component's ticket_type_id) or assigned automatically on trusted channels
 * (box office, WooCommerce, API without `seats`). Holds, sale, ticket assignment, release on cancellation,
 * expiry, refund and revocation and the late-payment recovery are those of single seated tickets
 * (Reservations), because they work per order and ticket type.
 *
 * This class answers which components of packages are seated (event card: one seat picker per date with
 * seated components, public REST, box office hint) and keeps package types themselves off the seat map.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Seating;

use PassCaptain\Sales\Packages;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class PackageSeats {
	/** Whether the seating module is active. */
	public static function enabled() {
		return class_exists( \PassCaptain\Modules\Seating::class ) && in_array( \PassCaptain\Modules\Seating::class, \PassCaptain\Modules::classes(), true );
	}

	/**
	 * Ticket types (of the given ids) that need a seat: mapped to zones/categories of the seat map linked to
	 * their own date. One query.
	 *
	 * @param int[] $type_ids Ticket type ids.
	 * @return array<int,int> ticket_type_id => occurrence_id.
	 */
	public static function seated_types( array $type_ids ) {
		$type_ids = array_values( array_unique( array_filter( array_map( 'absint', $type_ids ) ) ) );
		if ( ! $type_ids || ! self::enabled() ) { return array(); }
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- replacements passed as one array.
			'SELECT DISTINCT tz.ticket_type_id,tz.occurrence_id FROM %i tz INNER JOIN %i l ON l.occurrence_id=tz.occurrence_id INNER JOIN %i tt ON tt.ticket_type_id=tz.ticket_type_id AND tt.occurrence_id=tz.occurrence_id WHERE tz.ticket_type_id IN (' . implode( ',', array_fill( 0, count( $type_ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- generated placeholders.
			array_merge( array( Layouts::table( 'type_zones' ), Layouts::table( 'links' ), $wpdb->prefix . 'wpcap_ticket_types' ), $type_ids )
		) );
		$out = array();
		foreach ( $rows as $row ) { $out[ (int) $row->ticket_type_id ] = (int) $row->occurrence_id; }
		return $out;
	}

	/**
	 * Seated ticket components of the packages among $types (other kinds are ignored).
	 *
	 * @param object[] $types Ticket type rows (with components, or the event card's package_components).
	 * @return array<int,array<int,array{ticket_type_id:int,occurrence_id:int,quantity:int}>> package id => seated components.
	 */
	public static function seated_components( array $types ) {
		$wanted = array();
		$need = array();
		foreach ( $types as $type ) {
			if ( ! is_object( $type ) || ! Packages::is_package( $type ) ) { continue; }
			$components = Packages::components( $type );
			// Event card rows carry the described list (package_components) instead of the stored JSON.
			if ( ! $components && is_array( $type->package_components ?? null ) ) {
				foreach ( $type->package_components as $component ) { $components[ (int) ( $component['ticket_type_id'] ?? 0 ) ] = (int) ( $component['quantity'] ?? 0 ); }
			}
			$wanted[ (int) $type->ticket_type_id ] = $components;
			foreach ( array_keys( $wanted[ (int) $type->ticket_type_id ] ) as $id ) { $need[] = (int) $id; }
		}
		$seated = $need ? self::seated_types( $need ) : array();
		if ( ! $seated ) { return array(); }
		$out = array();
		foreach ( $wanted as $package_id => $components ) {
			foreach ( $components as $id => $quantity ) {
				if ( isset( $seated[ $id ] ) ) { $out[ $package_id ][] = array( 'ticket_type_id' => (int) $id, 'occurrence_id' => $seated[ $id ], 'quantity' => (int) $quantity ); }
			}
		}
		return $out;
	}

	/**
	 * Marks seated components in the component lists of Packages::describe() (public REST `components`,
	 * event catalog): `seated` = true when a seat is chosen per ticket of this component (checkout/API
	 * `seats`, keyed by the component's ticket_type_id). Other entries stay unchanged (no key), so the
	 * lists of packages without a seat map keep their shape. One query for all lists.
	 *
	 * @param array $components_of package id => list of {ticket_type_id, …}.
	 * @return array Same lists, seated entries with `seated` = true.
	 */
	public static function annotate( array $components_of ) {
		$ids = array();
		foreach ( $components_of as $list ) {
			foreach ( (array) $list as $component ) { $ids[] = (int) ( $component['ticket_type_id'] ?? 0 ); }
		}
		$seated = $ids ? self::seated_types( $ids ) : array();
		foreach ( $components_of as $package_id => $list ) {
			foreach ( (array) $list as $i => $component ) {
				if ( isset( $seated[ (int) ( $component['ticket_type_id'] ?? 0 ) ] ) ) { $components_of[ $package_id ][ $i ]['seated'] = true; }
			}
		}
		return $components_of;
	}
}
