<?php
/**
 * Offline scanner packages with passes. Packages are built per occurrence; a pass ticket is shipped
 * in the package of every linked occurrence (and not in the package of an anchor occurrence that
 * is not linked). Its shipped status reflects the pass rules for that occurrence: "checked_in"
 * (used) after an entry there in entry mode "once", or when the N-of-M limit is used up by other
 * occurrences; otherwise "valid". The ticket type descriptor carries policy "pass" and
 * multi = re-entry allowed.
 *
 * Offline "N of M" (decision 30.11.2026): the device enforces the limit strictly by its own state.
 * The descriptor of an N-of-M pass carries max_occurrences (N) and occurrence_ids (the included
 * dates); the package carries `pass_used` = {hash prefix: [other included dates the server knows an
 * entry for]} (package_extra()). The app counts these dates plus the included dates this device
 * admitted the ticket at (its own scan log) and refuses the scan at N ("pass_limit_reached"). Entries on
 * other devices that were not synced yet are unknown to both: such an over-use is refused by the server
 * at sync and recorded as open admission conflict "pass_limit_reached" (conflict_result()), like every
 * other offline conflict. A change of the used dates changes the snapshot fingerprint, so deltas carry it.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Passes;

use PassCaptain\Admission\Areas;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Offline {
	/** Filter callback for `wpcap_offline_live_tickets`. */
	public static function live_tickets( $live, $occurrence_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$occurrence_id = absint( $occurrence_id );
		$live = (array) $live;
		foreach ( $live as $i => $row ) {
			$config = Definitions::get( (int) $row->ticket_type_id );
			if ( $config && ! in_array( $occurrence_id, $config->occurrence_ids, true ) ) { unset( $live[ $i ] ); }
		}
		$pass_ids = Definitions::pass_ids_for_occurrence( $occurrence_id );
		if ( ! $pass_ids ) { return array_values( $live ); }
		$foreign = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_type_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id IN (" . implode( ',', $pass_ids ) . ') AND occurrence_id<>%d', $occurrence_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		if ( $foreign ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT t.ticket_id,t.token_hash,t.status,t.ticket_type_id,ta.attendee_name,o.status AS occurrence_status,e.status AS event_status FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=%d INNER JOIN {$p}wpcap_events e ON e.event_id=o.event_id LEFT JOIN {$p}wpcap_ticket_assignments ta ON ta.ticket_id=t.ticket_id WHERE t.ticket_type_id IN (" . implode( ',', $foreign ) . ") AND t.token_hash<>''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				$occurrence_id
			) );
			foreach ( (array) $rows as $row ) { $live[] = $row; }
		}
		// Shipped status per pass rules at this occurrence (batched).
		$ids = array();
		foreach ( $live as $row ) {
			if ( in_array( (int) $row->ticket_type_id, $pass_ids, true ) && 'valid' === $row->status ) { $ids[] = (int) $row->ticket_id; }
		}
		if ( ! $ids ) { return array_values( $live ); }
		$here = array();
		$distinct = array();
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$in = implode( ',', $chunk );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ticket_id,COUNT(*) AS n FROM {$p}wpcap_admission_entries WHERE ticket_id IN ($in) AND occurrence_id=%d AND direction='in' AND undone=0 GROUP BY ticket_id", $occurrence_id ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				$here[ (int) $row->ticket_id ] = (int) $row->n;
			}
			foreach ( (array) $wpdb->get_results( "SELECT ticket_id,occurrence_id FROM {$p}wpcap_admission_entries WHERE ticket_id IN ($in) AND direction='in' AND undone=0 GROUP BY ticket_id,occurrence_id" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				$distinct[ (int) $row->ticket_id ][] = (int) $row->occurrence_id;
			}
		}
		foreach ( $live as $row ) {
			if ( ! in_array( (int) $row->ticket_id, $ids, true ) ) { continue; }
			$config = Definitions::get( (int) $row->ticket_type_id );
			$entered_here = ( $here[ (int) $row->ticket_id ] ?? 0 ) > 0;
			$used = count( array_intersect( $distinct[ (int) $row->ticket_id ] ?? array(), $config->occurrence_ids ) );
			if ( ( 'once' === $config->entry_mode && $entered_here ) || ( $config->max_occurrences > 0 && ! $entered_here && $used >= $config->max_occurrences ) ) {
				$row->status = 'checked_in';
			}
			if ( $config->max_occurrences > 0 ) {
				// Part of the snapshot fingerprint (Package::refresh()): a new entry elsewhere yields a delta row.
				$others = self::other_dates( $distinct[ (int) $row->ticket_id ] ?? array(), $config->occurrence_ids, $occurrence_id );
				if ( $others ) { $row->offline_extra = 'u:' . implode( ',', $others ); }
			}
		}
		return array_values( $live );
	}

	/** Included dates other than $occurrence_id with an entry (sorted, unique). @return int[] */
	private static function other_dates( array $entered, array $included, $occurrence_id ) {
		$others = array_values( array_unique( array_map( 'intval', array_diff( array_intersect( array_map( 'intval', $entered ), array_map( 'intval', $included ) ), array( (int) $occurrence_id ) ) ) ) );
		sort( $others, SORT_NUMERIC );
		return $others;
	}

	/**
	 * Filter callback for `wpcap_offline_package_extra`: `pass_used` = {32-hex hash prefix: [included
	 * dates other than this occurrence with an entry]} for the shipped tickets of N-of-M passes (only
	 * tickets with at least one such date).
	 *
	 * @param array  $extra      Additional payload fields.
	 * @param object $occurrence Occurrence of the package.
	 * @param array  $tickets    Shipped (not revoked) rows: hash, ticket_id, ticket_type_id.
	 */
	public static function package_extra( $extra, $occurrence, $tickets ) {
		global $wpdb;
		$extra = (array) $extra;
		$occurrence_id = (int) ( $occurrence->occurrence_id ?? 0 );
		$limited = array();
		foreach ( Definitions::pass_ids_for_occurrence( $occurrence_id ) as $type_id ) {
			$config = Definitions::get( $type_id );
			if ( $config && $config->max_occurrences > 0 ) { $limited[ $type_id ] = $config; }
		}
		if ( ! $limited ) { return $extra; }
		$by_ticket = array();
		foreach ( (array) $tickets as $ticket ) {
			if ( isset( $limited[ (int) ( $ticket['ticket_type_id'] ?? 0 ) ] ) && ! empty( $ticket['ticket_id'] ) ) { $by_ticket[ (int) $ticket['ticket_id'] ] = $ticket; }
		}
		if ( ! $by_ticket ) { return $extra; }
		$entered = array();
		foreach ( array_chunk( array_keys( $by_ticket ), 1000 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( "SELECT ticket_id,occurrence_id FROM {$wpdb->prefix}wpcap_admission_entries WHERE ticket_id IN (" . implode( ',', array_map( 'intval', $chunk ) ) . ") AND direction='in' AND undone=0 GROUP BY ticket_id,occurrence_id" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
				$entered[ (int) $row->ticket_id ][] = (int) $row->occurrence_id;
			}
		}
		$used = array();
		foreach ( $by_ticket as $ticket_id => $ticket ) {
			$others = self::other_dates( $entered[ $ticket_id ] ?? array(), $limited[ (int) $ticket['ticket_type_id'] ]->occurrence_ids, $occurrence_id );
			if ( $others ) { $used[ substr( strtolower( (string) $ticket['hash'] ), 0, 32 ) ] = $others; }
		}
		if ( $used ) { $extra['pass_used'] = $used; }
		return $extra;
	}

	/**
	 * Filter callback for `wpcap_offline_conflict_result`: an offline admission the server refuses at
	 * sync because an N-of-M pass is used up ("entry_limit_reached" of evaluate()) is recorded as
	 * "pass_limit_reached" – an over-use, not a double admission.
	 */
	public static function conflict_result( $result, $ticket_id, $occurrence_id ) {
		if ( 'entry_limit_reached' !== $result ) { return $result; }
		global $wpdb;
		$type_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_type_id FROM {$wpdb->prefix}wpcap_tickets WHERE ticket_id=%d", absint( $ticket_id ) ) );
		$config = Definitions::get( $type_id );
		if ( ! $config || $config->max_occurrences < 1 || Admission::entries_at( absint( $ticket_id ), absint( $occurrence_id ) ) > 0 ) { return $result; }
		return 'pass_limit_reached';
	}

	/** Filter callback for `wpcap_offline_package_types`. */
	public static function package_types( $types, $occurrence ) {
		global $wpdb;
		$types = (array) $types;
		$occurrence_id = (int) $occurrence->occurrence_id;
		$event_id = (int) $occurrence->event_id;
		$listed = array();
		foreach ( $types as $i => $type ) {
			$config = Definitions::get( (int) $type['id'] );
			$listed[ (int) $type['id'] ] = true;
			if ( ! $config ) { continue; }
			if ( ! in_array( $occurrence_id, $config->occurrence_ids, true ) ) { unset( $types[ $i ] ); continue; }
			$types[ $i ] = self::descriptor( (int) $type['id'], (string) $type['name'], $config, $event_id );
		}
		foreach ( Definitions::pass_ids_for_occurrence( $occurrence_id ) as $type_id ) {
			if ( isset( $listed[ $type_id ] ) ) { continue; }
			$name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}wpcap_ticket_types WHERE ticket_type_id=%d", $type_id ) );
			$types[] = self::descriptor( $type_id, $name, Definitions::get( $type_id ), $event_id );
		}
		return array_values( $types );
	}

	private static function descriptor( $type_id, $name, $config, $event_id ) {
		$areas = Admission::allowed_areas( Areas::type_area_ids( $type_id ), array( 'ticket_type_id' => $type_id, 'event_id' => $event_id ) );
		$descriptor = array( 'id' => $type_id, 'name' => $name, 'areas' => array_values( array_map( 'intval', $areas ) ), 'policy' => 'pass', 'multi' => 'reentry' === $config->entry_mode, 'pass' => true );
		if ( $config->max_occurrences > 0 ) {
			// Offline N of M (device-side check, see class doc).
			$descriptor['max_occurrences'] = (int) $config->max_occurrences;
			$descriptor['occurrence_ids'] = array_values( array_map( 'intval', $config->occurrence_ids ) );
		}
		return $descriptor;
	}
}
