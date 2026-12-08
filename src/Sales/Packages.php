<?php
/**
 * Packages / combo tickets (owner decision 30.11.2026, schema 3.18.6).
 *
 * A package is a ticket type of kind "package" (Sales\Addons::PACKAGE) with a list of components in
 * wpcap_ticket_types.components (JSON [{ticket_type_id, quantity}]): ticket types and add-on products of
 * the same event (also of other dates of it), each with a quantity per package. Being a ticket type, a
 * package is sold through every existing channel (online checkout, box office, REST, WooCommerce product
 * link, comps) with its own price (gross package price), sales window, max_per_order, visibility and
 * optional capacity of its own.
 *
 * Checkout (Orders::create()): a package line of N packages is expanded into
 *  - the package line itself (quantity N, amount 0): it holds the package's own capacity and shows the
 *    package in the order, but gets no ticket and uses no seats (like an add-on product);
 *  - one line per component (quantity N × component quantity) with the component's own ticket type: it
 *    uses the component's capacity and the seats of its date, gets real tickets (ticket components) and
 *    its own VAT rate. All lines are checked and reserved in the one order transaction under the row
 *    locks: one component sold out = nothing is reserved (all or nothing).
 *  The package price is allocated to the components proportionally to their list prices
 *  (allocate(): largest remainder in minor units, whole units first); every component line carries
 *  its share with the VAT rate of its own type, so invoices and receipts list one line per component
 *  and the VAT per rate is that of the parts (Rechtsprüfung: allocation method, see docs/OPERATIONS.md).
 *  The package is marked in the line snapshot of its lines (line_package()).
 *
 * Rules: a ticket type may be sold in one order on its own and as a component of one or more packages
 * (packages follow-up 1, schema 3.18.7): each gets an order line of its own, tickets name their line
 * (wpcap_tickets.item_id) and discounts, refunds, invoices and exchanges work per line (OrderLines). Before
 * that the checkout refused such an order (409 package_component_conflict; no longer emitted, the reason
 * stays in the closed list of Api\Actions). Per-ticket service fees apply to the ticket components like to
 * single tickets; refunds stay ticket based (each ticket refunds its own line's share; the last tickets
 * refund the rest of the order, add-on components included).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Sales;

use PassCaptain\Log;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Packages {
	/** Most components per package. */
	const MAX_COMPONENTS = 10;

	/** Most units of one component per package. */
	const MAX_QUANTITY = 20;

	/** Whether wpcap_ticket_types has the components column (schema 3.18.6). */
	public static function ready() {
		return Addons::ready() && Log::has_column( 'wpcap_ticket_types', 'components' );
	}

	/** Whether a ticket type row is a package. */
	public static function is_package( $type ) {
		return Addons::PACKAGE === Addons::kind( $type );
	}

	/**
	 * Components of a package row (or a stored JSON string), in stored order.
	 *
	 * @param object|string|array $type Ticket type row, its components JSON or a decoded list.
	 * @return array<int,int> ticket_type_id => quantity per package.
	 */
	public static function components( $type ) {
		$raw = is_object( $type ) ? ( $type->components ?? '' ) : $type;
		$list = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $entry ) {
			$id = is_array( $entry ) ? absint( $entry['ticket_type_id'] ?? 0 ) : 0;
			$qty = is_array( $entry ) ? absint( $entry['quantity'] ?? 0 ) : 0;
			if ( $id && $qty ) { $out[ $id ] = ( $out[ $id ] ?? 0 ) + $qty; }
		}
		return $out;
	}

	/** Stored JSON of components (ticket_type_id => quantity). */
	public static function encode( array $components ) {
		$list = array();
		foreach ( $components as $id => $qty ) { $list[] = array( 'ticket_type_id' => (int) $id, 'quantity' => (int) $qty ); }
		return (string) wp_json_encode( $list );
	}

	/**
	 * Validates the components of a package from the admin form (ticket_type_id => quantity; empty or 0
	 * quantities are left out): types of the same event and currency, kind ticket or add-on (no nested
	 * packages), at least one ticket, at most MAX_COMPONENTS components of 1..MAX_QUANTITY units.
	 *
	 * @param mixed  $raw      Submitted map.
	 * @param int    $event_id Event of the package's date.
	 * @param string $currency Package currency.
	 * @param int    $self_id  The package's own id (0 for a new one).
	 * @return array|\WP_Error ticket_type_id => quantity.
	 */
	public static function validate( $raw, $event_id, $currency, $self_id = 0 ) {
		$components = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $qty ) {
			$id = absint( $id );
			$qty = is_scalar( $qty ) && preg_match( '/^\d{1,3}$/', trim( (string) $qty ) ) ? (int) $qty : -1;
			if ( ! $id || 0 === $qty ) { continue; }
			if ( $qty < 0 || $qty > self::MAX_QUANTITY ) {
				/* translators: %d: most units of one component per package */
				return new \WP_Error( 'wpcap_package_quantity', sprintf( __( 'Die Anzahl je Bestandteil muss zwischen 0 und %d liegen.', 'pass-captain' ), self::MAX_QUANTITY ), array( 'status' => 400, 'field' => 'package_components' ) );
			}
			$components[ $id ] = $qty;
		}
		if ( ! $components ) {
			return new \WP_Error( 'wpcap_package_empty', __( 'Ein Paket braucht mindestens einen Bestandteil (Anzahl größer als 0).', 'pass-captain' ), array( 'status' => 400, 'field' => 'package_components' ) );
		}
		if ( count( $components ) > self::MAX_COMPONENTS ) {
			/* translators: %d: most components per package */
			return new \WP_Error( 'wpcap_package_components', sprintf( __( 'Ein Paket kann höchstens %d Bestandteile haben.', 'pass-captain' ), self::MAX_COMPONENTS ), array( 'status' => 400, 'field' => 'package_components' ) );
		}
		global $wpdb;
		$ids = array_keys( $components );
		$rows = (array) $wpdb->get_results( 'SELECT tt.ticket_type_id,tt.kind,tt.currency,o.event_id FROM ' . $wpdb->prefix . 'wpcap_ticket_types tt INNER JOIN ' . $wpdb->prefix . 'wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		$tickets = 0;
		$found = array();
		foreach ( $rows as $row ) {
			$found[ (int) $row->ticket_type_id ] = true;
			$bad = (int) $row->ticket_type_id === (int) $self_id || (int) $row->event_id !== (int) $event_id || self::is_package( $row ) || strtoupper( (string) $row->currency ) !== strtoupper( (string) $currency );
			if ( $bad ) {
				return new \WP_Error( 'wpcap_package_component_type', __( 'Bestandteile eines Pakets müssen Ticketarten oder Zusatzprodukte desselben Events in derselben Währung sein (keine Pakete).', 'pass-captain' ), array( 'status' => 400, 'field' => 'package_components' ) );
			}
			if ( Addons::admits( $row ) ) { ++$tickets; }
		}
		if ( count( $found ) !== count( $components ) ) {
			return new \WP_Error( 'wpcap_package_component_type', __( 'Bestandteile eines Pakets müssen Ticketarten oder Zusatzprodukte desselben Events in derselben Währung sein (keine Pakete).', 'pass-captain' ), array( 'status' => 400, 'field' => 'package_components' ) );
		}
		if ( ! $tickets ) {
			return new \WP_Error( 'wpcap_package_no_ticket', __( 'Ein Paket muss mindestens ein Ticket (Einlass) enthalten.', 'pass-captain' ), array( 'status' => 400, 'field' => 'package_components' ) );
		}
		return $components;
	}

	/**
	 * Expands package lines of a checkout (before the transaction; rows are read again under lock,
	 * check_locked()). Package lines stay with their quantity; each component is added with quantity ×
	 * component quantity. Since packages follow-up 1 a ticket type may be ordered on its own and as a
	 * component (or as a component of two packages) in one order: the returned lines are the units per
	 * type (capacity, holds, limits), $own the units bought on their own (one order line each; every
	 * package adds one order line per component, Orders::create()).
	 *
	 * @param array<int,int> $lines ticket_type_id => quantity.
	 * @param int            $cap   Highest quantity per line.
	 * @return array|\WP_Error [lines, packages, own]; packages: package id => {quantity, components, raw};
	 *                         own: ticket_type_id => quantity ordered on its own (packages included).
	 */
	public static function expand( array $lines, $cap ) {
		if ( ! $lines || ! self::ready() ) { return array( $lines, array(), $lines ); }
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_type_id,components FROM %i WHERE kind=%s AND ticket_type_id IN (' . implode( ',', array_map( 'intval', array_keys( $lines ) ) ) . ') ORDER BY ticket_type_id', $wpdb->prefix . 'wpcap_ticket_types', Addons::PACKAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		if ( ! $rows ) { return array( $lines, array(), $lines ); }
		$packages = array();
		$out = $lines;
		foreach ( $rows as $row ) {
			$package_id = (int) $row->ticket_type_id;
			$quantity = (int) $lines[ $package_id ];
			$components = self::components( $row );
			if ( ! $components ) { return self::invalid(); }
			foreach ( $components as $component_id => $per_package ) {
				$units = $quantity * $per_package;
				// The units of one type together stay within the per-line safety cap.
				if ( $units > $cap || ( $out[ $component_id ] ?? 0 ) + $units > $cap ) { return self::invalid(); }
				$out[ $component_id ] = ( $out[ $component_id ] ?? 0 ) + $units;
			}
			$packages[ $package_id ] = array( 'quantity' => $quantity, 'components' => $components, 'raw' => (string) $row->components );
		}
		return array( $out, $packages, $lines );
	}

	/** Component type id => package id. */
	public static function component_map( array $packages ) {
		$map = array();
		foreach ( $packages as $package_id => $package ) {
			foreach ( array_keys( $package['components'] ) as $component_id ) { $map[ (int) $component_id ] = (int) $package_id; }
		}
		return $map;
	}

	/**
	 * Checks the expanded packages against the rows locked in the order transaction: still a package
	 * with the same components, components no packages, same currency.
	 *
	 * @param array    $packages See expand().
	 * @param object[] $types    Locked rows (ticket_type_id => row).
	 * @return string '' or a checkout error code.
	 */
	public static function check_locked( array $packages, array $types ) {
		foreach ( $packages as $package_id => $package ) {
			$row = $types[ $package_id ] ?? null;
			if ( ! $row || ! self::is_package( $row ) || (string) ( $row->components ?? '' ) !== (string) $package['raw'] ) { return 'ticket_type_unavailable'; }
			foreach ( array_keys( $package['components'] ) as $component_id ) {
				$component = $types[ $component_id ] ?? null;
				if ( ! $component || self::is_package( $component ) ) { return 'ticket_type_unavailable'; }
				if ( (string) $component->currency !== (string) $row->currency ) { return 'mixed_currency'; }
			}
		}
		return '';
	}

	/**
	 * Allocates an amount to component lines proportionally to their list prices (largest remainder in
	 * minor units). Each line gets whole minor units per unit first, so its unit price stays exact where
	 * possible; a remainder smaller than every line's units goes to the line with the fewest units.
	 * Without list prices the amount is split by units.
	 *
	 * @param int            $total  Amount (minor units).
	 * @param array<int,int> $units  Key => units of the line.
	 * @param array<int,int> $prices Key => list price per unit (minor units).
	 * @return array<int,int> Key => share; the shares add up to $total.
	 */
	public static function allocate( $total, array $units, array $prices ) {
		$total = max( 0, (int) $total );
		$weights = array();
		foreach ( $units as $key => $count ) { $weights[ $key ] = max( 0, (int) $count ) * max( 0, (int) ( $prices[ $key ] ?? 0 ) ); }
		if ( array_sum( $weights ) <= 0 ) {
			foreach ( $units as $key => $count ) { $weights[ $key ] = max( 0, (int) $count ); }
		}
		$sum = array_sum( $weights );
		$parts = array_fill_keys( array_keys( $units ), 0 );
		if ( $sum <= 0 || ! $total ) { return $parts; }
		$rest = array();
		$given = 0;
		foreach ( $units as $key => $count ) {
			$count = max( 1, (int) $count );
			$numerator = $total * $weights[ $key ];
			$parts[ $key ] = intdiv( $numerator, $sum * $count ) * $count;
			$rest[ $key ] = $numerator - $parts[ $key ] * $sum;
			$given += $parts[ $key ];
		}
		$left = $total - $given;
		$keys = array_keys( $units );
		$position = array_flip( $keys );
		usort( $keys, static function ( $a, $b ) use ( $rest, $position ) { return $rest[ $b ] <=> $rest[ $a ] ?: $position[ $a ] <=> $position[ $b ]; } );
		foreach ( $keys as $key ) {
			$count = max( 1, (int) $units[ $key ] );
			if ( $left >= $count ) {
				$parts[ $key ] += $count;
				$left -= $count;
			}
		}
		if ( $left > 0 ) {
			$fewest = array_key_first( $units );
			foreach ( array_keys( $units ) as $key ) {
				if ( (int) $units[ $key ] < (int) $units[ $fewest ] ) { $fewest = $key; }
			}
			$parts[ $fewest ] += $left;
		}
		return $parts;
	}

	/**
	 * Package mark of an order line (line snapshot): for a component line {package_id, name, per_package};
	 * for the package line itself {components, unit_minor}. Null for other lines.
	 *
	 * @param object $line Order item row (line_snapshot).
	 */
	public static function line_package( $line ) {
		$snapshot = is_object( $line ) && isset( $line->line_snapshot ) ? json_decode( (string) $line->line_snapshot, true ) : null;
		return is_array( $snapshot ) && is_array( $snapshot['package'] ?? null ) ? $snapshot['package'] : null;
	}

	/**
	 * Components of package rows with their names, for display and REST (one query).
	 *
	 * @param object[] $types Ticket type rows (any kinds).
	 * @return array package id => list of {ticket_type_id, name, kind, quantity}.
	 */
	public static function describe( array $types ) {
		$wanted = array();
		$need = array();
		foreach ( $types as $type ) {
			if ( ! is_object( $type ) || ! self::is_package( $type ) ) { continue; }
			$wanted[ (int) $type->ticket_type_id ] = self::components( $type );
			foreach ( array_keys( $wanted[ (int) $type->ticket_type_id ] ) as $id ) { $need[ $id ] = $id; }
		}
		if ( ! $wanted ) { return array(); }
		$rows = array();
		if ( $need ) {
			global $wpdb;
			foreach ( (array) $wpdb->get_results( 'SELECT ticket_type_id,name' . Addons::column_sql( '' ) . ' FROM ' . $wpdb->prefix . 'wpcap_ticket_types WHERE ticket_type_id IN (' . implode( ',', array_map( 'intval', $need ) ) . ')' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list and literal column.
				$rows[ (int) $row->ticket_type_id ] = $row;
			}
		}
		$out = array();
		foreach ( $wanted as $package_id => $components ) {
			$out[ $package_id ] = array();
			foreach ( $components as $id => $qty ) {
				if ( ! isset( $rows[ $id ] ) ) { continue; }
				$out[ $package_id ][] = array( 'ticket_type_id' => (int) $id, 'name' => (string) $rows[ $id ]->name, 'kind' => Addons::kind( $rows[ $id ] ), 'quantity' => (int) $qty );
			}
		}
		return $out;
	}

	/**
	 * Buyer-facing contents of a package: "enthält 1 × Tagesticket Samstag, 1 × Parkplatz".
	 *
	 * @param array $components List of describe().
	 */
	public static function contents_label( array $components ) {
		$parts = array();
		foreach ( $components as $component ) { $parts[] = sprintf( '%d × %s', (int) $component['quantity'], (string) $component['name'] ); }
		/* translators: %s: list of the package components, e.g. "1 × Tagesticket, 1 × Parkplatz" */
		return $parts ? sprintf( __( 'enthält %s', 'pass-captain' ), implode( ', ', $parts ) ) : '';
	}

	/** Buyer-facing label of a package order line. */
	public static function line_label( $name ) {
		/* translators: %s: name of the package, e.g. "Festival-Kombi" */
		return sprintf( __( '%s (Paket)', 'pass-captain' ), (string) $name );
	}

	/** Buyer-facing label of a component line of a package. */
	public static function part_label( $name, $package_name ) {
		/* translators: 1: ticket type or add-on product, 2: package name */
		return sprintf( __( '%1$s (im Paket „%2$s“)', 'pass-captain' ), (string) $name, (string) $package_name );
	}

	/**
	 * Package availability: the lowest of its own remaining units and, per component, remaining units
	 * divided by the component quantity; 0 when a component is not on sale (inactive type, date not
	 * scheduled). Null when nothing is limited.
	 *
	 * @param object          $type      Package row.
	 * @param int|null        $own       Own remaining units (capacity of the package type, seats are none).
	 * @param array           $available Component id => remaining (int|null).
	 * @param array<int,bool> $on_sale   Component id => whether it can be sold.
	 * @return int|null
	 */
	public static function availability( $type, $own, array $available, array $on_sale ) {
		$components = self::components( $type );
		if ( ! $components ) { return 0; }
		$left = null === $own ? null : max( 0, (int) $own );
		foreach ( $components as $id => $qty ) {
			if ( empty( $on_sale[ $id ] ) ) { return 0; }
			if ( ! array_key_exists( $id, $available ) || null === $available[ $id ] ) { continue; }
			$fits = intdiv( max( 0, (int) $available[ $id ] ), max( 1, (int) $qty ) );
			$left = null === $left ? $fits : min( $left, $fits );
		}
		return $left;
	}

	/**
	 * Package types among the given ticket type ids (one query; none before schema 3.18.6).
	 *
	 * @param int[] $type_ids Ticket type ids.
	 * @return int[]
	 */
	public static function ids( array $type_ids ) {
		$type_ids = array_values( array_filter( array_map( 'absint', $type_ids ) ) );
		if ( ! $type_ids || ! self::ready() ) { return array(); }
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT ticket_type_id FROM %i WHERE kind=%s AND ticket_type_id IN (' . implode( ',', $type_ids ) . ')', $wpdb->prefix . 'wpcap_ticket_types', Addons::PACKAGE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
	}

	/**
	 * Attendee data of packages (follow-up 3): a package line itself gets no ticket, so attendee data
	 * belongs to its ticket components (each component unit is a real ticket of the component's own type,
	 * validated like a single ticket of that type). For each package row: its ticket components (add-on
	 * components get no ticket and no attendee data) with the units per package, the attendee name mode,
	 * whether the name is required and the active participant field definitions (no answers). Two queries
	 * for all packages.
	 *
	 * @param object[] $types Ticket type rows (any kinds; only packages are used).
	 * @return array package id => list of {ticket_type_id, name, quantity, attendee_name, name_required, fields}.
	 */
	public static function attendee_components( array $types ) {
		$wanted = array();
		$need = array();
		foreach ( $types as $type ) {
			if ( ! is_object( $type ) || ! self::is_package( $type ) ) { continue; }
			$wanted[ (int) $type->ticket_type_id ] = self::components( $type );
			foreach ( array_keys( $wanted[ (int) $type->ticket_type_id ] ) as $id ) { $need[ $id ] = (int) $id; }
		}
		if ( ! $need ) { return array(); }
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $need ) );
		$rows = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id IN ($in)" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list; SELECT *: the attendee name columns depend on the schema.
			if ( Addons::admits( $row ) ) { $rows[ (int) $row->ticket_type_id ] = $row; }
		}
		$fields = array();
		if ( $rows ) {
			foreach ( (array) $wpdb->get_results( 'SELECT ' . \PassCaptain\ParticipantFields::columns() . " FROM {$wpdb->prefix}wpcap_participant_fields WHERE ticket_type_id IN (" . implode( ',', array_keys( $rows ) ) . ") AND status='active' ORDER BY position,field_id", ARRAY_A ) as $field ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list, column list from literals.
				$fields[ (int) $field['ticket_type_id'] ][] = \PassCaptain\ParticipantFields::public_definition( $field );
			}
		}
		$out = array();
		foreach ( $wanted as $package_id => $components ) {
			$out[ $package_id ] = array();
			foreach ( $components as $id => $qty ) {
				$row = $rows[ $id ] ?? null;
				if ( ! $row ) { continue; }
				$mode = \PassCaptain\Orders::attendee_name_mode( $row->attendee_name ?? '' );
				$out[ $package_id ][] = array(
					'ticket_type_id' => (int) $id,
					'name' => (string) $row->name,
					'quantity' => (int) $qty,
					'attendee_name' => $mode,
					'name_required' => 'required' === $mode || \PassCaptain\ParticipantFields::name_required( (int) $id, $row ),
					'fields' => $fields[ (int) $id ] ?? array(),
				);
			}
		}
		return $out;
	}

	/**
	 * Expands package quantities into the quantities of their ticket components for attendee data
	 * (WooCommerce attendee step): package id => N becomes component id => N × units per package; add-on
	 * components and the package line itself need no attendee data and are left out, other types stay.
	 * A component that is also ordered on its own (or in a second package) adds up (packages follow-up 1).
	 *
	 * @param array<int,int> $quantities ticket_type_id => quantity.
	 * @return array<int,int>
	 */
	public static function attendee_quantities( array $quantities ) {
		$packages = self::ids( array_keys( $quantities ) );
		if ( ! $packages ) { return $quantities; }
		global $wpdb;
		$out = array_diff_key( $quantities, array_flip( $packages ) );
		$rows = (array) $wpdb->get_results( 'SELECT ticket_type_id,kind,components FROM ' . $wpdb->prefix . 'wpcap_ticket_types WHERE ticket_type_id IN (' . implode( ',', $packages ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		foreach ( self::attendee_components( $rows ) as $package_id => $components ) {
			foreach ( $components as $component ) {
				$out[ $component['ticket_type_id'] ] = ( $out[ $component['ticket_type_id'] ] ?? 0 ) + (int) $quantities[ $package_id ] * (int) $component['quantity'];
			}
		}
		return $out;
	}

	/**
	 * Whether a submitted attendee entry carries data (name, e-mail, a non-empty answer or "same as
	 * buyer"). Empty placeholder entries lose nothing when they are left out.
	 *
	 * @param mixed $entry Submitted entry.
	 */
	public static function entry_has_data( $entry ) {
		if ( ! is_array( $entry ) ) { return false; }
		foreach ( array( 'name', 'email' ) as $key ) {
			if ( is_scalar( $entry[ $key ] ?? null ) && '' !== trim( (string) $entry[ $key ] ) ) { return true; }
		}
		if ( ! empty( $entry['same_as_buyer'] ) ) { return true; }
		foreach ( is_array( $entry['answers'] ?? null ) ? $entry['answers'] : array() as $value ) {
			$filled = is_array( $value )
				? (bool) array_filter( $value, static function ( $v ) { return is_scalar( $v ) && '' !== trim( (string) $v ); } )
				: ( is_scalar( $value ) && '' !== trim( (string) $value ) );
			if ( $filled ) { return true; }
		}
		return false;
	}

	private static function invalid() {
		return new \WP_Error( 'wpcap_invalid_item', __( 'Eine Ticketposition ist ungültig.', 'pass-captain' ), array( 'status' => 400, 'reason' => 'package_invalid' ) );
	}

}
