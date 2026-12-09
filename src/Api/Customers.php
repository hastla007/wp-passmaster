<?php
/**
 * Customer overview for helpdesk plugins (contract 1.23.0, e.g. the "Customer 360" sidebar of Support Captain
 * Pro): the tickets and passes of one customer and their member passes, plus extending a member pass – so the
 * consumer never reads Pass Captain tables.
 *
 * - tickets(): tickets (kind "ticket") and festival/multi-day passes (kind "pass", Passes module) a customer
 *   bought (order buyer) or that were issued to them (attendee e-mail of the ticket or of a ticket
 *   assignment). A customer is an e-mail address (trimmed, case-insensitive) or a WordPress user id: the
 *   account's orders (orders.customer_user_id) plus everything matching the account's e-mail address, the
 *   same two buyer keys as Sales\BuyerLimits. Newest first.
 * - member_passes(): member passes (Memberships) of one e-mail address, the fields of the REST list
 *   GET /member-passes without its cap of the 200 newest passes overall.
 * - extend_member_pass(): later end of a member pass, four-eyes rule as for issuing (Memberships::extend()).
 *
 * Rights: the viewer/actor (default the current user) needs `wpcap_manage_orders`; results only contain
 * tickets of events (and dates) in the viewer's scope (Access, as the admin ticket list) and member passes
 * whose rules are all in scope (as the REST list). Results never contain ticket codes, QR or pass secrets,
 * attendee names or addresses.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Api;

use PassCaptain\Access;
use PassCaptain\Admin\Queries;
use PassCaptain\Memberships;
use PassCaptain\Privacy;
use PassCaptain\Reports\Attendance;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Customers {
	/** Capability of the viewer (as the admin order and ticket screens and the REST member-pass list). */
	const CAP = 'wpcap_manage_orders';

	const TICKET_LIMIT = 20;
	const TICKET_LIMIT_MAX = 100;
	const PASS_LIMIT = 50;
	const PASS_LIMIT_MAX = 200;
	/** Most member passes of one address read before the scope filter (Memberships::list_passes() maximum). */
	const PASS_SCAN_MAX = 1000;

	/** Keys of one entry of tickets()['items'] (contract 1.23.0; only added to in 1.x). */
	const TICKET_KEYS = array( 'ticket_id', 'kind', 'event_id', 'event_title', 'occurrence_id', 'starts_at', 'status', 'order_id', 'checked_in' );

	/** Keys of one entry of member_passes()['items'] and of GET /member-passes. */
	const PASS_KEYS = array( 'pass_id', 'email', 'status', 'valid_from', 'valid_until', 'requested_by', 'approved_by', 'uses', 'rules', 'pending_extension' );

	/**
	 * Tickets and passes of a customer.
	 *
	 * @param int|string $customer E-mail address or WordPress user id.
	 * @param array      $args     limit (default 20, at most 100), viewer (user id, default the current user).
	 * @return array|\WP_Error items, total, truncated; WP_Error wpcap_forbidden (403) or wpcap_invalid_customer (400).
	 */
	public static function tickets( $customer, array $args = array() ) {
		$limit = self::limit( $args['limit'] ?? null, self::TICKET_LIMIT, self::TICKET_LIMIT_MAX );
		$who = self::customer( $customer );
		if ( is_wp_error( $who ) ) { return $who; }
		return self::as_viewer( $args, static function () use ( $who, $limit ) {
			return self::ticket_rows( $who['email'], $who['user_id'], $limit );
		} );
	}

	/**
	 * Member passes of an e-mail address.
	 *
	 * @param string $email E-mail address (trimmed, case-insensitive).
	 * @param array  $args  limit (default 50, at most 200), viewer (user id, default the current user).
	 * @return array|\WP_Error items, total, truncated; WP_Error wpcap_forbidden (403) or wpcap_invalid_customer (400).
	 */
	public static function member_passes( $email, array $args = array() ) {
		$limit = self::limit( $args['limit'] ?? null, self::PASS_LIMIT, self::PASS_LIMIT_MAX );
		$email = self::email( $email );
		if ( '' === $email ) { return self::error( 'wpcap_invalid_customer', __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'pass-captain' ), 400 ); }
		return self::as_viewer( $args, static function () use ( $email, $limit ) {
			$rows = Memberships::list_passes( '', self::PASS_SCAN_MAX, array( 'email' => $email ) );
			$total = count( $rows );
			return array(
				'items' => array_map( array( self::class, 'member_pass_item' ), array_slice( $rows, 0, $limit ) ),
				'total' => $total,
				'truncated' => $total > $limit,
			);
		} );
	}

	/**
	 * Extends a member pass to a later end (Memberships::extend()) as the actor.
	 *
	 * @param int    $pass_id     Pass id.
	 * @param string $valid_until Y-m-d (end of that day, site time zone) or Y-m-d H:i:s (UTC).
	 * @param array  $args        reason (required), actor_id (user id, default the current user).
	 * @return array|\WP_Error pass_id, valid_until (UTC), status (extended|pending_approval|unchanged).
	 */
	public static function extend_member_pass( $pass_id, $valid_until, array $args = array() ) {
		$pass_id = is_numeric( $pass_id ) ? absint( $pass_id ) : 0;
		$actor = array_key_exists( 'actor_id', $args ) ? array( 'viewer' => $args['actor_id'] ) : array();
		return self::as_viewer( $actor, static function () use ( $pass_id, $valid_until, $args ) {
			if ( ! $pass_id || ! Memberships::get( $pass_id ) ) { return self::error( 'wpcap_pass_not_found', __( 'Pass nicht gefunden.', 'pass-captain' ), 404 ); }
			return Memberships::extend( $pass_id, $valid_until, $args['reason'] ?? '' );
		} );
	}

	/**
	 * One member pass as listed by GET /member-passes and member_passes(): no code or token hash.
	 *
	 * @param object $row Row of Memberships::list_passes() (with uses and rules).
	 * @return array<string,mixed>
	 */
	public static function member_pass_item( $row ) {
		$pending = Memberships::has_pending_extension( $row )
			? array( 'valid_until' => (string) $row->extension_until, 'requested_by' => (int) ( $row->extension_requested_by ?? 0 ), 'requested_at' => (string) ( $row->extension_requested_at ?? '' ), 'reason' => (string) ( $row->extension_reason ?? '' ) )
			: null;
		return array(
			'pass_id' => (int) $row->pass_id,
			'email' => (string) $row->member_email,
			'status' => (string) $row->status,
			'valid_from' => (string) $row->valid_from,
			'valid_until' => (string) $row->valid_until,
			'requested_by' => (int) ( $row->requested_by ?? 0 ),
			'approved_by' => (int) ( $row->approved_by ?? 0 ),
			'uses' => (int) ( $row->uses ?? 0 ),
			'rules' => array_map( static function ( $rule ) {
				return array( 'event_id' => (int) $rule->event_id, 'ticket_type_id' => (int) $rule->ticket_type_id, 'uses_total' => (int) $rule->uses_total, 'uses_per_day' => (int) $rule->uses_per_day );
			}, (array) ( $row->rules ?? array() ) ),
			'pending_extension' => $pending,
		);
	}

	/* ------------------------------------------------------------------ Internals */

	/**
	 * Tickets of the customer within the current user's scope, newest first.
	 *
	 * @return array{items: array<int,array<string,mixed>>, total: int, truncated: bool}
	 */
	private static function ticket_rows( $email, $user_id, $limit ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$events = Queries::event_ids_for( self::CAP );
		$dates = null === $events ? array() : Queries::occurrence_ids_for( self::CAP );
		if ( null !== $events && $dates ) {
			// Events in scope or one of the assigned dates (wpcap_occurrence_staff), as the admin ticket list.
			$scope = ' AND (' . ( $events ? 'o.event_id IN (' . implode( ',', array_map( 'absint', $events ) ) . ') OR ' : '' ) . 'o.occurrence_id IN (' . implode( ',', array_map( 'absint', $dates ) ) . '))';
		} else {
			$scope = Queries::scope_sql( $events, 'o.event_id' );
		}
		$scope .= Access::occurrence_scope_sql( 'o' );
		// Buyer (order e-mail or account), holder (ticket e-mail) or recipient of an assignment.
		// An account without e-mail address is matched by its orders only (never by empty columns).
		$parts = array();
		$args = array();
		if ( '' !== $email ) {
			$parts[] = 'ord.customer_email=%s OR t.attendee_email=%s OR t.ticket_id IN (SELECT ta.ticket_id FROM %i ta WHERE ta.attendee_email=%s)';
			array_push( $args, $email, $email, $p . 'wpcap_ticket_assignments', $email );
		}
		if ( $user_id ) {
			$parts[] = 'ord.customer_user_id=%d';
			$args[] = (int) $user_id;
		}
		$match = '(' . implode( ' OR ', $parts ) . ')';
		$from = "FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_orders ord ON ord.order_id=t.order_id INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id INNER JOIN {$p}wpcap_events e ON e.event_id=o.event_id";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from $wpdb->prefix, integer scope lists, values as placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $from WHERE $match$scope", $args ) );
		$rows = $total ? (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.ticket_id,t.ticket_type_id,t.status,t.refunded,t.order_id,o.occurrence_id,o.event_id,o.starts_at,e.name AS event_name," . Attendance::admitted_condition_sql() . " AS admitted $from WHERE $match$scope ORDER BY t.ticket_id DESC LIMIT %d", array_merge( $args, array( (int) $limit ) ) ) ) : array();
		// phpcs:enable
		$passes = Attendance::pass_type_ids();
		$pass_entries = self::pass_entries( $rows, $passes );
		$items = array();
		foreach ( $rows as $row ) {
			$is_pass = in_array( (int) $row->ticket_type_id, $passes, true );
			$starts = (string) $row->starts_at;
			if ( $is_pass ) {
				// A pass admits to its included dates: the first of them, not the sales anchor.
				$linked = \PassCaptain\Passes\Definitions::linked_occurrences( (int) $row->ticket_type_id );
				$starts = $linked ? (string) $linked[0]->starts_at : $starts;
			}
			$items[] = array(
				'ticket_id' => (int) $row->ticket_id,
				'kind' => $is_pass ? 'pass' : 'ticket',
				'event_id' => (int) $row->event_id,
				'event_title' => (string) $row->event_name,
				'occurrence_id' => $is_pass ? null : (int) $row->occurrence_id,
				'starts_at' => self::iso( $starts ),
				'status' => (int) $row->refunded ? 'refunded' : (string) $row->status,
				'order_id' => (int) $row->order_id ? (int) $row->order_id : null,
				'checked_in' => (bool) (int) $row->admitted || isset( $pass_entries[ (int) $row->ticket_id ] ),
			);
		}
		return array( 'items' => $items, 'total' => $total, 'truncated' => $total > count( $items ) );
	}

	/**
	 * Pass tickets of the page with an admission at any included date (Admission entries, not undone).
	 *
	 * @param object[] $rows   Ticket rows.
	 * @param int[]    $passes Pass ticket type ids.
	 * @return array<int,true> ticket id => true.
	 */
	private static function pass_entries( array $rows, array $passes ) {
		global $wpdb;
		$ids = array();
		foreach ( $rows as $row ) {
			if ( in_array( (int) $row->ticket_type_id, $passes, true ) ) { $ids[] = (int) $row->ticket_id; }
		}
		if ( ! $ids || ! Privacy::has_table( 'wpcap_admission_entries' ) ) { return array(); }
		$found = $wpdb->get_col( "SELECT DISTINCT ticket_id FROM {$wpdb->prefix}wpcap_admission_entries WHERE ticket_id IN (" . implode( ',', $ids ) . ") AND direction='in' AND undone=0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		return array_fill_keys( array_map( 'intval', (array) $found ), true );
	}

	/**
	 * Customer key: e-mail address, or the account of a user id with its e-mail address.
	 *
	 * @return array{email: string, user_id: int}|\WP_Error
	 */
	private static function customer( $customer ) {
		$invalid = self::error( 'wpcap_invalid_customer', __( 'Bitte eine gültige E-Mail-Adresse oder Benutzer-ID angeben.', 'pass-captain' ), 400 );
		if ( is_int( $customer ) || ( is_string( $customer ) && ctype_digit( trim( $customer ) ) ) ) {
			$user_id = absint( is_string( $customer ) ? trim( $customer ) : $customer );
			$user = $user_id ? get_userdata( $user_id ) : false;
			if ( ! $user ) { return $invalid; }
			return array( 'email' => self::email( (string) ( $user->user_email ?? '' ) ), 'user_id' => $user_id );
		}
		$email = is_string( $customer ) ? self::email( $customer ) : '';
		return '' === $email ? $invalid : array( 'email' => $email, 'user_id' => 0 );
	}

	/** Trimmed, lower-case e-mail address, '' when invalid. */
	private static function email( $value ) {
		$email = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return '' !== $email && is_email( $email ) && sanitize_email( $email ) === $email ? $email : '';
	}

	/** Limit argument: the default when missing or not a positive integer, larger values capped at $max. */
	private static function limit( $value, $fallback, $max ) {
		return is_numeric( $value ) && (int) $value >= 1 ? min( (int) $max, (int) $value ) : (int) $fallback;
	}

	/**
	 * Runs $body as the viewer (args['viewer'], default the current user) after the capability check; the current
	 * user is restored afterwards. Unknown or unauthorised viewers get wpcap_forbidden.
	 *
	 * @return mixed|\WP_Error
	 */
	private static function as_viewer( array $args, callable $body ) {
		$previous = (int) get_current_user_id();
		$viewer = array_key_exists( 'viewer', $args ) ? ( is_numeric( $args['viewer'] ) ? (int) $args['viewer'] : 0 ) : $previous;
		$forbidden = self::error( 'wpcap_forbidden', __( 'Keine Berechtigung für diese Abfrage.', 'pass-captain' ), 403 );
		if ( $viewer <= 0 ) { return $forbidden; }
		if ( $viewer !== $previous && ! get_userdata( $viewer ) ) { return $forbidden; }
		if ( ! ( $viewer === $previous ? current_user_can( self::CAP ) : user_can( $viewer, self::CAP ) ) ) { return $forbidden; }
		$switched = $viewer !== $previous;
		if ( $switched ) { wp_set_current_user( $viewer ); }
		try {
			return $body();
		} finally {
			if ( $switched ) { wp_set_current_user( $previous ); }
		}
	}

	/** UTC datetime (Y-m-d H:i:s) as ISO 8601 with "Z", or null. */
	private static function iso( $utc ) {
		$utc = (string) $utc;
		if ( '' === $utc || 0 === strpos( $utc, '0000' ) ) { return null; }
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	private static function error( $code, $message, $status ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
