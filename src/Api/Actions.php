<?php
/**
 * Public write actions for suite plugins (PC-7; successor of the workflow commands A676): resend the
 * ticket mail, revoke a ticket, cancel an event, reschedule a date, confirm an allowed attendance; since
 * contract actions 1.1.0 (P6-06) also reissue a ticket, undo a check-in and admit a scanned code, and
 * (P6-06b) create an order on behalf of a buyer and cancel an unpaid order; since actions 1.2.0 a revocation may
 * release the seat, and refused scans and temporary failures name retry_after. Plain PHP functions on the
 * same site (wpcap_resend_ticket_mail() …, src/functions.php) – no queue, no envelope, no provider contract. Workflow Captain calls them from its own runs.
 *
 * - Capability: the current user, or the user named in $args['user_id'] (then the action runs as that
 *   user, the current user is restored afterwards). The event-scoped access of the underlying admin
 *   service (Access) applies as well. create_order and cancel_order also accept $args['api_request']: a
 *   REST request whose developer API key Auth::request_can() authorised (not for a read scope); the action
 *   then runs as the key owner and only for the key's event.
 * - Service: the regular core flows with their checks, notifications, hooks and audit entries.
 *   Payment confirmation, refund and direct ticket issuance have no action (an order is created through
 *   the regular checkout service Orders::create(), a free order issues its tickets there); ticket codes are
 *   never returned (a reissue creates a new code, an admission by code takes one, neither echoes it).
 * - Idempotency (optional): $args['idempotency_key'] (8–64 characters [A-Za-z0-9._:-]). The same key
 *   with the same action and arguments returns the stored result (`replayed` = true) without running
 *   again; the same key with other arguments is a conflict. Temporary failures (5xx) do not use the
 *   key up. Stored in {prefix}wpcap_workflow_commands (historical table name, schema 3.10.27).
 *   create_order requires the key and uses the order's own idempotency instead (Orders::create(), key
 *   namespace per caller, fingerprint of the whole order in request_fingerprint): committed with the order.
 * - Audit: every call that passed the argument check (`api_action`: action, object, user, hash of the
 *   key, result code) – no personal data. Results never contain ticket codes, help codes or
 *   personal data.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Api;

use PassCaptain\Audit;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Actions {
	const VERSION = '1.5.0'; // 1.5.0: create_order seats + seat_* order reasons, package_id in get_order_items (contract 1.18.0). 1.4.0: admission_ticket_count in create_order (contract 1.17.0). 1.3.0: order reason package_component_conflict (contract 1.14.0). 1.1.0: reissue_ticket, undo_checkin, check_in_code (P6-06), create_order, cancel_order (P6-06b). 1.2.0: revoke_ticket release_capacity / capacity_released, retry_after.

	/** Seconds of retry_after where the core knows no better moment: busy database (503), full area, person inside. */
	const RETRY_AFTER_UNAVAILABLE = 30;
	const RETRY_AFTER_AREA_FULL   = 30;
	const RETRY_AFTER_INSIDE      = 60;

	/** Idempotency table (created as wpcap_workflow_commands by schema 3.10.27; name kept). */
	const TABLE = 'wpcap_workflow_commands';

	/** Action => capability. */
	const ACTIONS = array(
		'resend_ticket_mail'    => 'wpcap_manage_orders',
		'revoke_ticket'         => 'wpcap_manage_orders',
		'cancel_event'          => 'wpcap_manage_events',
		'reschedule_occurrence' => 'wpcap_manage_events',
		'confirm_attendance'    => 'wpcap_checkin',
		'reissue_ticket'        => 'wpcap_manage_orders',
		'undo_checkin'          => 'wpcap_checkin',
		'check_in_code'         => 'wpcap_checkin',
		'create_order'          => 'wpcap_manage_orders',
		'cancel_order'          => 'wpcap_manage_orders',
	);

	/**
	 * Payment providers of create_order(): manual (bank transfer; reserved for the bank transfer hold, the
	 * buyer gets the order mail with the payment instructions) and free (an order of free tickets only, issued
	 * at once). Online providers need the buyer's browser (hosted payment page, return URL) and are not offered.
	 */
	const ORDER_PROVIDERS = array( 'manual', 'free' );

	/**
	 * Fixed list of `data.reason` values of create_order() refusals (contract actions 1.1.0): reason => kind.
	 * rejected = wpcap_action_order_rejected (409: availability, sales state, limits – the order cannot be booked
	 * like this now), invalid = wpcap_action_order_invalid (400: the input must change). A checkout reason that is
	 * not listed becomes not_allowed (409) or invalid (400), so the list stays closed; new values only come with a
	 * new minor version of the contract `actions`.
	 */
	const ORDER_REASONS = array(
		'ticket_type_unavailable' => 'rejected',
		'occurrence_unavailable'  => 'rejected',
		'sales_closed'            => 'rejected',
		'sold_out'                => 'rejected',
		'occurrence_sold_out'     => 'rejected',
		'quantity_limit'          => 'rejected',
		'buyer_limit'             => 'rejected',
		'mixed_currency'          => 'rejected',
		'campaign_invalid'        => 'rejected',
		'campaign_redeem_failed'  => 'rejected',
		'addon_requires_ticket'   => 'rejected',
		'addon_limit'             => 'rejected',
		// Since packages follow-up 1 (schema 3.18.7) the core no longer emits it (a type may be ordered on its own
		// and in packages in one order); it stays in the closed list for add-ons and older cores.
		'package_component_conflict' => 'rejected',
		// Seat map (seats of the order or of package components; packages follow-up 4): the chosen seat is
		// taken or no matching seat is free (rejected); the selection does not fit the order (invalid).
		'seat_unavailable'        => 'rejected',
		'seat_sold_out'           => 'rejected',
		'small_business_vat'      => 'rejected',
		'manual_hold_limit'       => 'rejected',
		'manual_event_hold_limit' => 'rejected',
		'not_allowed'             => 'rejected',
		'invalid_checkout'        => 'invalid',
		'invalid_item'            => 'invalid',
		'email_too_long'          => 'invalid',
		'invalid_data'            => 'invalid',
		'terms_required'          => 'invalid',
		'terms_outdated'          => 'invalid',
		'age_required'            => 'invalid',
		'billing_required'        => 'invalid',
		'billing_invalid'         => 'invalid',
		'attendees_invalid'       => 'invalid',
		'attendee_field_required' => 'invalid',
		'attendee_field_invalid'  => 'invalid',
		'provider_unavailable'    => 'invalid',
		'seat_selection_invalid'  => 'invalid',
		'seat_quantity_mismatch'  => 'invalid',
		'seat_zone_mismatch'      => 'invalid',
		'seat_companion_only'     => 'invalid',
		'seat_package_type'       => 'invalid',
		'invalid'                 => 'invalid',
	);

	/**
	 * Key namespaces of core channels: $args['legacy_idempotency'] may not name them (an add-on only looks up
	 * the orders it created itself through Orders::create()).
	 */
	const RESERVED_NAMESPACES = array( 'admin', 'api', 'comp', 'form_captain', 'guestlist', 'pos', 'service_supplement', 'service_waitlist', 'voucher', 'waitlist', 'woocommerce' );

	/** Checkout error codes (without wpcap_) whose action reason has another name. */
	const ORDER_REASON_ALIASES = array(
		'terms_changed'             => 'terms_outdated',
		'age_confirmation_required' => 'age_required',
	);

	/** Keys the order of create_order() may have (the buyer's input of the checkout). */
	const ORDER_FIELDS = array( 'email', 'items', 'payment_provider', 'attendees', 'billing', 'accept_terms', 'terms_version', 'confirm_age', 'campaign_codes', 'locale', 'buyer_locale', 'buyer_name', 'seats' );

	/**
	 * Fixed list of refused scan results of check_in_code() (contract actions 1.1.0): final = this ticket
	 * will not be admitted like this, later = the same scan may succeed later (entry window, next valid
	 * day, after a check-out, when the area has room). Other refusals of the scan service are not_valid.
	 */
	const SCAN_RESULTS = array(
		'already_checked_in'   => 'final',
		'entry_limit_reached'  => 'final',
		'revoked'              => 'final',
		'replaced'             => 'final',
		'cancelled_event'      => 'final',
		'out_of_window'        => 'final',
		'wrong_area'           => 'final',
		'not_valid'            => 'final',
		'outside_entry_window' => 'later',
		'not_valid_today'      => 'later',
		'daily_limit_reached'  => 'later',
		'already_inside'       => 'later',
		'area_full'            => 'later',
	);

	/**
	 * "later" results of SCAN_RESULTS that become permanent (retry_later false, retry_after null) when the core knows
	 * no later chance: outside_entry_window once the window has closed, not_valid_today and daily_limit_reached when
	 * no later valid day follows (contract 1.13.0).
	 */
	const SCAN_RESULTS_MAY_BE_FINAL = array( 'outside_entry_window', 'not_valid_today', 'daily_limit_reached' );

	/** Options every action understands in $args (besides its own). */
	const COMMON_ARGS = array( 'user_id', 'idempotency_key' );

	/** Internal id of the object of the running action when the body only learns it (audit; check_in_code). */
	private static $object_id = 0;

	/** Methods an attendance confirmation may name (what the organiser verified). */
	const ATTENDANCE_METHODS = array( 'manual', 'list', 'session', 'online' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function ready() {
		return \PassCaptain\Privacy::has_table( self::TABLE );
	}

	public static function schema( $prefix, $charset ) {
		return "CREATE TABLE {$prefix}" . self::TABLE . " (
				command_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				idempotency_key varchar(64) NOT NULL,
				command varchar(40) NOT NULL,
				args_hash char(64) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'running',
				result longtext NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				finished_at datetime NULL,
				PRIMARY KEY  (command_id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY created_at (created_at)
			) ENGINE=InnoDB $charset;";
	}

	/* ------------------------------------------------------------------ The actions */

	/**
	 * Sends the ticket mail of an order again (default: the stored codes, nothing becomes invalid;
	 * transferred tickets keep theirs).
	 *
	 * @param int|string $order Order id or public order id (32 hex characters).
	 * @param array      $args  new_codes (bool, default false: keep the codes), user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, order_id (public), status: sent, codes: kept|new}
	 */
	public static function resend_ticket_mail( $order, array $args = array() ) {
		global $wpdb;
		$check = self::check_args( $args, array( 'new_codes' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		$order_id = self::order_id( $order );
		$new_codes = ! empty( $args['new_codes'] );
		return self::run( 'resend_ticket_mail', $order_id, array( 'order_id' => $order_id, 'new_codes' => $new_codes ), $args, static function () use ( $wpdb, $order_id, $new_codes ) {
			if ( ! $order_id ) { return self::not_found(); }
			if ( ! \PassCaptain\Admin\Queries::can_access_order( $order_id, 'wpcap_manage_orders' ) ) {
				return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Bestellung.', 'pass-captain' ), 403 );
			}
			$sent = \PassCaptain\Orders::resend_tickets( $order_id, array( 'skip_transferred' => true ) + ( $new_codes ? array() : array( 'keep_codes' => true ) ) );
			if ( is_wp_error( $sent ) ) { return self::service( $sent ); }
			$public = (string) $wpdb->get_var( $wpdb->prepare( "SELECT public_id FROM {$wpdb->prefix}wpcap_orders WHERE order_id=%d", $order_id ) );
			return array( 'order_id' => $public, 'status' => 'sent', 'codes' => $new_codes ? 'new' : 'kept' );
		} );
	}

	/**
	 * Revokes a ticket through the admin service (without refund). By default the seat stays sold; with
	 * $args['release_capacity'] = true the unit goes back on sale like the admin option "Kontingent freigeben"
	 * (CapacityRelease: once per ticket, waitlists and allocation holds are told).
	 *
	 * @param int|string $ticket Ticket id or public ticket id.
	 * @param string     $reason Reason (required, stored in the audit log and passed to wpcap_ticket_revoked).
	 * @param array      $args   release_capacity (bool, default false), user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, ticket_id (public), status: revoked, capacity_released}
	 */
	public static function revoke_ticket( $ticket, $reason, array $args = array() ) {
		$check = self::check_args( $args, array( 'release_capacity' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		if ( isset( $args['release_capacity'] ) && ! is_bool( $args['release_capacity'] ) ) { return self::invalid( 'release_capacity' ); }
		$release = ! empty( $args['release_capacity'] );
		$reason = self::text( $reason );
		if ( '' === $reason ) { return self::invalid( 'reason' ); }
		$row = self::ticket( $ticket );
		$ticket_id = $row ? (int) $row->ticket_id : 0;
		// The flag enters the idempotency hash only when set, so keys stored before actions 1.2.0 still replay.
		$normal = array( 'ticket_id' => $ticket_id, 'reason' => $reason ) + ( $release ? array( 'release_capacity' => true ) : array() );
		return self::run( 'revoke_ticket', $ticket_id, $normal, $args, static function () use ( $row, $reason, $release ) {
			if ( ! $row ) { return self::not_found(); }
			$r = self::service( \PassCaptain\Admin\TicketsPage::revoke_ticket( array( 'ticket_id' => (int) $row->ticket_id, 'reason' => $reason, 'release_capacity' => $release ? '1' : '' ) ) );
			return is_wp_error( $r ) ? $r : array( 'ticket_id' => (string) $row->public_id, 'status' => 'revoked', 'capacity_released' => ! empty( $r['capacity_released'] ) );
		} );
	}

	/**
	 * Cancels an event through the regular cancellation (including the configured automatic refund
	 * auto_refund_cancelled); an event that is already cancelled continues its unfinished run.
	 *
	 * @param int    $event_id Event id.
	 * @param string $reason   Reason (required).
	 * @param array  $args     user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, event_id, status: cancelled, run_status, complete}
	 */
	public static function cancel_event( $event_id, $reason, array $args = array() ) {
		$check = self::check_args( $args );
		if ( is_wp_error( $check ) ) { return $check; }
		$event_id = is_numeric( $event_id ) ? absint( $event_id ) : 0;
		$reason = self::text( $reason );
		if ( ! $event_id ) { return self::invalid( 'event_id' ); }
		if ( '' === $reason ) { return self::invalid( 'reason' ); }
		return self::run( 'cancel_event', $event_id, array( 'event_id' => $event_id, 'reason' => $reason ), $args, static function () use ( $event_id, $reason ) {
			$r = self::service( \PassCaptain\Admin\EventsPage::cancel_event( array( 'event_id' => $event_id, 'reason' => $reason, 'confirm' => '1' ) ) );
			if ( is_wp_error( $r ) ) { return $r; }
			return array( 'event_id' => $event_id, 'status' => 'cancelled', 'run_status' => sanitize_key( (string) ( $r['status'] ?? '' ) ), 'complete' => ! empty( $r['complete'] ) );
		} );
	}

	/**
	 * Moves a date through the regular occurrence form (revision, notification, sales windows; end
	 * and doors move along when $ends_at is null).
	 *
	 * @param int         $occurrence_id Occurrence id.
	 * @param string      $starts_at     New start, ISO 8601 with time zone (e.g. 2027-05-01T19:30:00Z).
	 * @param string|null $ends_at       New end (ISO 8601) or null to keep the duration.
	 * @param array       $args          user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, occurrence_id, status: rescheduled, starts_at (UTC, ISO 8601)}
	 */
	public static function reschedule_occurrence( $occurrence_id, $starts_at, $ends_at = null, array $args = array() ) {
		$check = self::check_args( $args );
		if ( is_wp_error( $check ) ) { return $check; }
		$occurrence_id = is_numeric( $occurrence_id ) ? absint( $occurrence_id ) : 0;
		if ( ! $occurrence_id ) { return self::invalid( 'occurrence_id' ); }
		$starts_at = is_scalar( $starts_at ) ? trim( (string) $starts_at ) : '';
		$ends_at = null === $ends_at || '' === $ends_at ? null : ( is_scalar( $ends_at ) ? trim( (string) $ends_at ) : '' );
		$iso = '/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(\.\d+)?(Z|[+-]\d\d:?\d\d)$/';
		$start = preg_match( $iso, $starts_at ) ? strtotime( $starts_at ) : false;
		$end = null === $ends_at ? null : ( preg_match( $iso, $ends_at ) ? strtotime( $ends_at ) : false );
		if ( ! $start || false === $end ) {
			return self::error( 'wpcap_action_invalid', __( 'Beginn und Ende brauchen ISO 8601 mit Zeitzone (z. B. 2027-05-01T19:30:00Z).', 'pass-captain' ), 400, array( 'arg' => ! $start ? 'starts_at' : 'ends_at' ) );
		}
		return self::run( 'reschedule_occurrence', $occurrence_id, array( 'occurrence_id' => $occurrence_id, 'starts_at' => $start, 'ends_at' => $end ), $args, static function () use ( $occurrence_id, $start, $end ) {
			return self::reschedule( $occurrence_id, $start, $end );
		} );
	}

	/**
	 * An allowed attendance confirmation without a scan (the organiser verified participation, e.g. a
	 * session list): only for paid, not refunded, valid tickets of a date that has begun and is not
	 * cancelled. Fires wpcap_attendance_confirmed (review contract: experience_completed, method
	 * confirmed); a second confirmation of the same ticket changes nothing there.
	 *
	 * @param int|string $ticket Ticket id or public ticket id.
	 * @param string     $method manual, list, session or online.
	 * @param array      $args   user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, ticket_id (public), status: confirmed, method}
	 */
	public static function confirm_attendance( $ticket, $method = 'manual', array $args = array() ) {
		$check = self::check_args( $args );
		if ( is_wp_error( $check ) ) { return $check; }
		$method = is_scalar( $method ) ? (string) $method : '';
		if ( ! in_array( $method, self::ATTENDANCE_METHODS, true ) ) {
			return self::error( 'wpcap_action_invalid', __( 'Unbekannte Art der Teilnahmebestätigung.', 'pass-captain' ), 400, array( 'arg' => 'method' ) );
		}
		$row = self::ticket( $ticket );
		$ticket_id = $row ? (int) $row->ticket_id : 0;
		return self::run( 'confirm_attendance', $ticket_id, array( 'ticket_id' => $ticket_id, 'method' => $method ), $args, static function () use ( $row, $method ) {
			return self::confirm( $row, $method );
		} );
	}

	/**
	 * Reissues a valid ticket of a paid order through the core service of "Neu ausstellen" (new code, the
	 * old code and its QR codes stop working) and, like the admin action, mails the new ticket to its
	 * holder unless $args['send_mail'] is false.
	 *
	 * @param int|string $ticket Ticket id or public ticket id.
	 * @param array      $args   send_mail (bool, default true), reason (string, audit), user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, ticket_id (public), status: reissued, mailed}
	 */
	public static function reissue_ticket( $ticket, array $args = array() ) {
		$check = self::check_args( $args, array( 'send_mail', 'reason' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		if ( isset( $args['send_mail'] ) && ! is_bool( $args['send_mail'] ) ) { return self::invalid( 'send_mail' ); }
		if ( isset( $args['reason'] ) && ! is_scalar( $args['reason'] ) ) { return self::invalid( 'reason' ); }
		$send_mail = $args['send_mail'] ?? true;
		$reason = self::text( $args['reason'] ?? '' );
		$row = self::ticket( $ticket );
		$ticket_id = $row ? (int) $row->ticket_id : 0;
		return self::run( 'reissue_ticket', $ticket_id, array( 'ticket_id' => $ticket_id, 'send_mail' => $send_mail, 'reason' => $reason ), $args, static function () use ( $row, $send_mail, $reason ) {
			if ( ! $row ) { return self::not_found(); }
			$occurrence_id = self::occurrence_of( (int) $row->ticket_id );
			if ( ! $occurrence_id || ! \PassCaptain\Access::can_access_occurrence( $occurrence_id, 'wpcap_manage_orders' ) ) {
				return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für dieses Event.', 'pass-captain' ), 403 );
			}
			$r = self::service( \PassCaptain\Orders::reissue_ticket( (int) $row->ticket_id, array( 'reason' => $reason, 'notify' => $send_mail ) ) );
			if ( is_wp_error( $r ) ) { return $r; }
			// The service names the recipient (an e-mail address): never part of the result.
			return array( 'ticket_id' => (string) $row->public_id, 'status' => 'reissued', 'mailed' => ! empty( $r['mailed'] ) );
		} );
	}

	/**
	 * Takes back the latest admission of a ticket – the same service as the scanners' "Rückgängig": a
	 * single-entry ticket becomes valid again (admin "Check-in zurücknehmen"), a ticket with a repeatable
	 * admission policy loses its latest entry (Admission\Engine::undo_last()); the policy decides. The
	 * undo rules apply as well: capability wpcap_undo_checkin, undo window and roles, area binding,
	 * refunded tickets and closed orders are refused.
	 *
	 * @param int|string $ticket Ticket id or public ticket id.
	 * @param array      $args   reason (string, required), occurrence_id (expected date), area_id (entrance
	 *                           area of the caller), user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, ticket_id (public), status: undone, ticket_status, remaining_entries, admitted}
	 */
	public static function undo_checkin( $ticket, array $args = array() ) {
		$check = self::check_args( $args, array( 'reason', 'occurrence_id', 'area_id' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		$reason = self::text( $args['reason'] ?? '' );
		if ( '' === $reason ) { return self::invalid( 'reason' ); }
		$occurrence_id = self::optional_id( $args, 'occurrence_id' );
		$area_id = self::optional_id( $args, 'area_id' );
		if ( false === $occurrence_id ) { return self::invalid( 'occurrence_id' ); }
		if ( false === $area_id ) { return self::invalid( 'area_id' ); }
		$row = self::ticket( $ticket );
		$ticket_id = $row ? (int) $row->ticket_id : 0;
		$key = (string) ( $args['idempotency_key'] ?? '' );
		return self::run( 'undo_checkin', $ticket_id, array( 'ticket_id' => $ticket_id, 'reason' => $reason, 'occurrence_id' => $occurrence_id, 'area_id' => $area_id ), $args, static function () use ( $row, $reason, $occurrence_id, $area_id, $key ) {
			return self::undo( $row, $reason, $occurrence_id, $area_id, $key );
		} );
	}

	/**
	 * Admits a scanned ticket code for a third-party scanner through the regular check-in
	 * (Checkin::perform(), source "api"): every rule of a scan applies (event scope of wpcap_checkin,
	 * occurrence, area, admission policy, area capacity, rate limit of help codes). The code is never
	 * echoed, stored in clear or written to the audit log.
	 *
	 * @param string $code Scanned code (QR content, ticket link or help code).
	 * @param array  $args event_id (int, required: the event the scanner admits to), occurrence_id, area_id,
	 *                     user_id, idempotency_key.
	 * @return array|\WP_Error {action, replayed, ticket_id (public), ticket_type_id, event_id, occurrence_id, event, ticket,
	 *                        starts_at, status: checked_in|already|refused, result, retry_later, retry_after, reentry, message}
	 */
	public static function check_in_code( $code, array $args = array() ) {
		$check = self::check_args( $args, array( 'event_id', 'occurrence_id', 'area_id' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		$code = is_string( $code ) ? trim( $code ) : '';
		if ( '' === $code || strlen( $code ) > 2048 ) { return self::invalid( 'code' ); }
		$event_id = self::optional_id( $args, 'event_id' );
		$occurrence_id = self::optional_id( $args, 'occurrence_id' );
		$area_id = self::optional_id( $args, 'area_id' );
		if ( ! $event_id ) { return self::invalid( 'event_id' ); }
		if ( false === $occurrence_id ) { return self::invalid( 'occurrence_id' ); }
		if ( false === $area_id ) { return self::invalid( 'area_id' ); }
		$key = (string) ( $args['idempotency_key'] ?? '' );
		// Only the hash of the code enters the idempotency record.
		$normal = array( 'code' => hash( 'sha256', $code ), 'event_id' => $event_id, 'occurrence_id' => $occurrence_id, 'area_id' => $area_id );
		return self::run( 'check_in_code', 0, $normal, $args, static function () use ( $code, $event_id, $occurrence_id, $area_id, $key ) {
			return self::admit( $code, $event_id, $occurrence_id, $area_id, $key );
		} );
	}

	/**
	 * Creates an order on behalf of a buyer through the regular checkout service (Orders::create(), channel
	 * "api"): the same checks as the checkout – ticket lines, max_lines, max_line_quantity, max_per_order,
	 * sales windows, capacity, buyer limits, required attendee fields, terms (require_terms), the minimum age
	 * confirmation and the billing data the amount needs. Payment: manual (bank transfer hold of
	 * manual_hold_hours, capped at the start; refused within manual_cutoff_hours) or free (free tickets only,
	 * issued at once). The buyer receives the order mail as after the checkout. No service fee (own online
	 * checkout only), no waiting room (public checkout only).
	 *
	 * Idempotency: $args['idempotency_key'] is required. It is the order's own key (namespace per caller):
	 * the same key with the same order returns that order (`replayed` = true), the same key with another
	 * order is wpcap_action_idempotency_conflict (409). A refused order (sold out …) uses up nothing.
	 *
	 * @param array $order Buyer input: email, items (list of {ticket_type_id, quantity}), payment_provider
	 *                     (manual|free, default manual), attendees, billing, accept_terms, terms_version,
	 *                     confirm_age, campaign_codes, locale, buyer_locale, buyer_name, seats (optional seat
	 *                     choice: {"<ticket_type_id>": [seat_id, …]} or [{ticket_type_id, seat_id}, …]; for a
	 *                     package the ticket_type_id of its seated component; seated types without seats get
	 *                     the best free seats).
	 * Migration: $args['legacy_idempotency'] = array( 'namespace' => …, 'key' => … ) names the key under which the
	 * add-on created the order earlier with Orders::create() itself (key_namespace + idempotency_key). Such an
	 * order is looked up first (read only) and returned as a replay after the scope check; another order under
	 * that key is a conflict.
	 *
	 * @param array $args  idempotency_key (required), user_id or api_request, legacy_idempotency.
	 * @return array|\WP_Error {action, replayed, order_id (public), order_reference, status, payment_status,
	 *                        currency, subtotal_minor, discount_minor, service_fee_minor, total_minor,
	 *                        ticket_count, admission_ticket_count, hold_expires_at, payment_instructions}
	 */
	public static function create_order( array $order, array $args = array() ) {
		$check = self::check_args( $args, array( 'api_request', 'legacy_idempotency' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		if ( ! isset( $args['idempotency_key'] ) ) { return self::key_error(); }
		$legacy = self::legacy_key( $args );
		if ( false === $legacy ) { return self::invalid( 'legacy_idempotency' ); }
		$key = self::api_key( $args, 'create_order' );
		if ( is_wp_error( $key ) ) { return $key; }
		foreach ( array_keys( $order ) as $field ) {
			if ( ! in_array( (string) $field, self::ORDER_FIELDS, true ) ) { return self::invalid( sanitize_key( (string) $field ) ); }
		}
		$provider = $order['payment_provider'] ?? 'manual';
		if ( ! is_string( $provider ) || ! in_array( $provider, self::ORDER_PROVIDERS, true ) ) { return self::invalid( 'payment_provider' ); }
		if ( ! is_array( $order['items'] ?? null ) || ! $order['items'] ) { return self::invalid( 'items' ); }
		// Optional seat choice (same shape as the checkout payload `seats`): needs the seating module.
		if ( isset( $order['seats'] ) && ( ! is_array( $order['seats'] ) || ( $order['seats'] && ! \PassCaptain\Seating\PackageSeats::enabled() ) ) ) { return self::invalid( 'seats' ); }
		$type_ids = array();
		foreach ( $order['items'] as $line ) {
			$type_id = is_array( $line ) ? \PassCaptain\Http::positive_int( $line['ticket_type_id'] ?? 0 ) : 0;
			if ( $type_id ) { $type_ids[ $type_id ] = $type_id; }
		}
		$payload = array_diff_key( $order, array( 'payment_provider' => true ) );
		$fingerprint = self::order_fingerprint( $payload, $provider );
		$payload['idempotency_key'] = (string) $args['idempotency_key'];
		return self::run( 'create_order', 0, array( 'fingerprint' => $fingerprint ), $args, static function () use ( $payload, $provider, $type_ids, $fingerprint, $key, $legacy ) {
			$earlier = $legacy ? self::legacy_order( $legacy, $payload, $provider, $fingerprint, $key ) : null;
			return null !== $earlier ? $earlier : self::place( $payload, $provider, array_values( $type_ids ), $fingerprint, $key );
		}, array( 'key' => $key, 'own_idempotency' => true ) );
	}

	/**
	 * Cancels an unpaid order (payment pending or hold expired) through the regular cancellation
	 * (Orders::cancel_order(): reservations released, capacity back on sale, audit order_cancelled, action
	 * wpcap_order_cancelled). A paid (or refunded) order is refused with wpcap_action_order_paid (409): its
	 * money goes back through a refund. An order that is already cancelled is a success.
	 *
	 * @param int|string $order Order id or public order id.
	 * @param array      $args  reason (string, required), user_id or api_request, idempotency_key.
	 * @return array|\WP_Error {action, replayed, order_id (public), status: cancelled, payment_status, previous_payment_status}
	 */
	public static function cancel_order( $order, array $args = array() ) {
		$check = self::check_args( $args, array( 'reason', 'api_request' ) );
		if ( is_wp_error( $check ) ) { return $check; }
		if ( isset( $args['reason'] ) && ! is_scalar( $args['reason'] ) ) { return self::invalid( 'reason' ); }
		$reason = self::text( $args['reason'] ?? '' );
		if ( '' === $reason ) { return self::invalid( 'reason' ); }
		$key = self::api_key( $args, 'cancel_order' );
		if ( is_wp_error( $key ) ) { return $key; }
		$order_id = self::order_id( $order );
		$normal = array( 'order_id' => $order_id, 'reason' => $reason, 'api_key_id' => $key ? (int) $key['api_key_id'] : 0 );
		return self::run( 'cancel_order', $order_id, $normal, $args, static function () use ( $order_id, $reason, $key ) {
			return self::cancel( $order_id, $reason, $key );
		}, array( 'key' => $key ) );
	}

	/* ------------------------------------------------------------------ Runner */

	private static function error( $code, $message, $status, array $data = array() ) {
		return new \WP_Error( $code, $message, array( 'status' => (int) $status ) + $data );
	}

	private static function invalid( $arg ) {
		return self::error( 'wpcap_action_invalid', __( 'Ein Argument der Aktion ist ungültig.', 'pass-captain' ), 400, array( 'arg' => $arg ) );
	}

	private static function not_found() {
		return self::error( 'wpcap_action_not_found', __( 'Das Objekt der Aktion wurde nicht gefunden.', 'pass-captain' ), 404 );
	}

	/** Admin form errors carry the HTTP status as data; a temporary failure (503) also says when to retry. */
	private static function service( $result ) {
		if ( ! is_wp_error( $result ) ) { return $result; }
		$data = (array) $result->get_error_data();
		$status = (int) ( $data['status'] ?? 409 );
		return self::error( $result->get_error_code(), $result->get_error_message(), $status, 503 === $status ? array( 'retryable' => true, 'retry_after' => self::RETRY_AFTER_UNAVAILABLE ) : array() );
	}

	/** Optional positive id in $args: 0 when absent, false when invalid. */
	private static function optional_id( array $args, $name ) {
		if ( ! isset( $args[ $name ] ) || 0 === $args[ $name ] || '' === $args[ $name ] ) { return 0; }
		$value = $args[ $name ];
		return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ? (int) $value : false;
	}

	/** Occurrence of a ticket's ticket type (0 when unknown). */
	private static function occurrence_of( $ticket_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT tt.occurrence_id FROM %i t INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id WHERE t.ticket_id=%d', $wpdb->prefix . 'wpcap_tickets', $wpdb->prefix . 'wpcap_ticket_types', (int) $ticket_id ) );
	}

	private static function text( $value ) {
		return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, 255 ) : '';
	}

	/** Unknown keys in $args are refused (never ignored); user_id and idempotency_key are checked here. */
	private static function check_args( array $args, array $own = array() ) {
		foreach ( array_keys( $args ) as $key ) {
			if ( ! in_array( (string) $key, array_merge( self::COMMON_ARGS, $own ), true ) ) { return self::invalid( sanitize_key( (string) $key ) ); }
		}
		if ( isset( $args['user_id'] ) && ( ! is_numeric( $args['user_id'] ) || (int) $args['user_id'] < 1 ) ) { return self::invalid( 'user_id' ); }
		if ( isset( $args['idempotency_key'] ) && ( ! is_string( $args['idempotency_key'] ) || ! preg_match( '/^[A-Za-z0-9._:-]{8,64}$/', $args['idempotency_key'] ) ) ) {
			return self::key_error();
		}
		if ( isset( $args['api_request'] ) && isset( $args['user_id'] ) ) { return self::invalid( 'user_id' ); }
		return true;
	}

	private static function key_error() {
		return self::error( 'wpcap_action_idempotency_key', __( 'Der Idempotency-Key muss 8–64 Zeichen aus A–Z, a–z, 0–9, Punkt, Unterstrich, Doppelpunkt oder Bindestrich haben.', 'pass-captain' ), 400, array( 'arg' => 'idempotency_key' ) );
	}

	/**
	 * Developer API key of $args['api_request'] (null without one): the request must have passed
	 * Auth::request_can() for a write scope; a key authorised for a read scope (*.read) or a request without
	 * an authorised key is refused (403).
	 *
	 * @return array|null|\WP_Error {api_key_id, user_id, event_id, scopes, scope}
	 */
	private static function api_key( array $args, $action ) {
		if ( ! isset( $args['api_request'] ) ) { return null; }
		if ( ! $args['api_request'] instanceof \WP_REST_Request ) { return self::invalid( 'api_request' ); }
		$key = Auth::key_for( $args['api_request'] );
		if ( ! is_array( $key ) || empty( $key['user_id'] ) || empty( $key['event_id'] ) || \PassCaptain\DeveloperKeys::is_read_scope( (string) ( $key['scope'] ?? '' ) ) ) {
			self::audit( $action, 0, (int) get_current_user_id(), (string) ( $args['idempotency_key'] ?? '' ), 'forbidden' );
			return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Aktion.', 'pass-captain' ), 403 );
		}
		return $key;
	}

	/** Order id of an order id or a public order id (0 when unknown). */
	private static function order_id( $order ) {
		global $wpdb;
		if ( is_int( $order ) || ( is_string( $order ) && ctype_digit( $order ) ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$wpdb->prefix}wpcap_orders WHERE order_id=%d", (int) $order ) );
		}
		$public = is_string( $order ) ? strtolower( $order ) : '';
		return preg_match( '/^[a-f0-9]{32}$/', $public ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$wpdb->prefix}wpcap_orders WHERE public_id=%s", $public ) ) : 0;
	}

	/** Ticket row (ticket_id, public_id, status, refunded) of a ticket id or public ticket id; null when unknown. */
	private static function ticket( $ticket ) {
		global $wpdb;
		$sql = "SELECT ticket_id,public_id,order_id,status,refunded FROM {$wpdb->prefix}wpcap_tickets WHERE ";
		if ( is_int( $ticket ) || ( is_string( $ticket ) && ctype_digit( $ticket ) ) ) {
			return $wpdb->get_row( $wpdb->prepare( $sql . 'ticket_id=%d', (int) $ticket ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed fragment.
		}
		$public = is_string( $ticket ) ? strtolower( $ticket ) : '';
		return preg_match( '/^[a-f0-9]{32}$/', $public ) ? $wpdb->get_row( $wpdb->prepare( $sql . 'public_id=%s', $public ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed fragment.
	}

	private static function audit( $action, $object_id, $user_id, $key, $result, $api_key_id = 0 ) {
		Audit::record( 'api_action', 'api', (int) $object_id, array( 'action' => $action, 'user_id' => (int) $user_id, 'key' => '' === (string) $key ? '' : substr( hash( 'sha256', (string) $key ), 0, 16 ), 'result' => $result ) + ( $api_key_id ? array( 'developer_key_id' => (int) $api_key_id ) : array() ) );
	}

	/**
	 * Capability, user switch, idempotency, audit around one action.
	 *
	 * @param string   $action    Key of ACTIONS.
	 * @param int      $object_id Internal id of the object (audit; 0 when unknown).
	 * @param array    $normal    Normalised arguments (idempotency hash).
	 * @param array    $args      Caller options (user_id, idempotency_key).
	 * @param callable $body      The action; array result or WP_Error.
	 * @param array    $options   key: authorised developer API key (api_key()) – the action runs as its owner
	 *                            instead of the capability check, the body checks the key's event;
	 *                            own_idempotency: the body handles the idempotency key itself (create_order).
	 */
	private static function run( $action, $object_id, array $normal, array $args, callable $body, array $options = array() ) {
		global $wpdb;
		$capability = self::ACTIONS[ $action ];
		$previous = (int) get_current_user_id();
		$api_key = is_array( $options['key'] ?? null ) ? $options['key'] : null;
		$api_key_id = $api_key ? (int) $api_key['api_key_id'] : 0;
		$user_id = $api_key ? (int) $api_key['user_id'] : ( isset( $args['user_id'] ) ? (int) $args['user_id'] : $previous );
		$key = (string) ( $args['idempotency_key'] ?? '' );
		if ( $user_id !== $previous && ! get_userdata( $user_id ) ) {
			return $api_key ? self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Aktion.', 'pass-captain' ), 403 ) : self::invalid( 'user_id' );
		}
		// A key acts as its owner; request_can() already checked the owner's right for the key's event.
		$allowed = $api_key || ( $user_id === $previous ? current_user_can( $capability ) : user_can( $user_id, $capability ) );
		if ( ! $allowed ) {
			self::audit( $action, $object_id, $user_id, $key, 'forbidden', $api_key_id );
			return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Aktion.', 'pass-captain' ), 403 );
		}
		$t = self::table();
		$own = ! empty( $options['own_idempotency'] );
		if ( '' !== $key && ! $own ) {
			if ( ! self::ready() ) {
				return self::error( 'wpcap_action_unavailable', __( 'Die Aktion konnte gerade nicht ausgeführt werden. Bitte erneut versuchen.', 'pass-captain' ), 503, array( 'retryable' => true, 'retry_after' => self::RETRY_AFTER_UNAVAILABLE ) );
			}
			ksort( $normal );
			$hash = hash( 'sha256', $action . '|' . wp_json_encode( $normal ) );
			$inserted = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (idempotency_key,command,args_hash,status,user_id,created_at) VALUES (%s,%s,%s,'running',%d,%s)", $key, $action, $hash, $user_id, \PassCaptain\Clock::mysql() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
			if ( 1 !== $inserted ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE idempotency_key=%s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
				if ( ! $row ) {
					return self::error( 'wpcap_action_unavailable', __( 'Die Aktion konnte gerade nicht ausgeführt werden. Bitte erneut versuchen.', 'pass-captain' ), 503, array( 'retryable' => true, 'retry_after' => self::RETRY_AFTER_UNAVAILABLE ) );
				}
				if ( $row->command !== $action || ! hash_equals( (string) $row->args_hash, $hash ) ) {
					return self::error( 'wpcap_action_idempotency_conflict', __( 'Dieser Idempotency-Key wurde bereits für eine andere Aktion verwendet.', 'pass-captain' ), 409 );
				}
				if ( 'running' === $row->status ) {
					return self::error( 'wpcap_action_in_progress', __( 'Diese Aktion wird gerade ausgeführt.', 'pass-captain' ), 409, array( 'retryable' => true ) );
				}
				$stored = json_decode( (string) $row->result, true );
				if ( 'failed' === $row->status ) {
					return self::error( (string) ( $stored['code'] ?? 'wpcap_action_failed' ), (string) ( $stored['message'] ?? '' ), (int) ( $stored['status'] ?? 409 ), array( 'replayed' => true ) );
				}
				return array( 'action' => $action, 'replayed' => true ) + ( is_array( $stored ) ? $stored : array() );
			}
		}
		$switched = $user_id !== $previous;
		if ( $switched ) { wp_set_current_user( $user_id ); }
		self::$object_id = (int) $object_id;
		try {
			$result = $body();
		} catch ( \Throwable $e ) {
			$result = self::error( 'wpcap_action_failed', __( 'Die Aktion ist fehlgeschlagen.', 'pass-captain' ), 500 );
		} finally {
			if ( $switched ) { wp_set_current_user( $previous ); }
			// A body that only learns its object (check_in_code: the ticket of a code) names it here.
			$object_id = self::$object_id;
			self::$object_id = 0;
		}
		if ( is_wp_error( $result ) ) {
			$status = (int) ( ( (array) $result->get_error_data() )['status'] ?? 409 );
			if ( '' !== $key && ! $own ) {
				if ( $status >= 500 ) {
					// Temporary: the key is not used up, the caller may retry it.
					$wpdb->delete( $t, array( 'idempotency_key' => $key ) );
				} else {
					$wpdb->update( $t, array( 'status' => 'failed', 'result' => wp_json_encode( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'status' => $status ) ), 'finished_at' => \PassCaptain\Clock::mysql() ), array( 'idempotency_key' => $key ) );
				}
			}
			self::audit( $action, $object_id, $user_id, $key, sanitize_key( $result->get_error_code() ), $api_key_id );
			return $result;
		}
		if ( '' !== $key && ! $own ) {
			$wpdb->update( $t, array( 'status' => 'done', 'result' => wp_json_encode( $result ), 'finished_at' => \PassCaptain\Clock::mysql() ), array( 'idempotency_key' => $key ) );
		}
		$replayed = $own && ! empty( $result['replayed'] );
		self::audit( $action, $object_id, $user_id, $key, $replayed ? 'replayed' : 'ok', $api_key_id );
		return array( 'action' => $action, 'replayed' => $replayed ) + $result;
	}

	/* ------------------------------------------------------------------ Action bodies */

	private static function reschedule( $occurrence_id, $start, $end ) {
		$occ = \PassCaptain\Admin\Queries::occurrence( $occurrence_id );
		if ( ! $occ ) { return self::not_found(); }
		$local = static function ( $ts ) use ( $occ ) { return \PassCaptain\Admin\Forms::utc_to_local( gmdate( 'Y-m-d H:i:s', $ts ), $occ->timezone ); };
		$shift = $start - strtotime( $occ->starts_at . ' UTC' );
		$in = array(
			'occurrence_id' => (int) $occ->occurrence_id,
			'timezone' => (string) $occ->timezone,
			'starts_at' => $local( $start ),
			'ends_at' => null === $end ? ( empty( $occ->ends_at ) ? '' : $local( strtotime( $occ->ends_at . ' UTC' ) + $shift ) ) : $local( $end ),
			'location' => (string) $occ->location,
			'capacity' => (int) $occ->capacity,
			'doors_open_at' => empty( $occ->doors_open_at ) ? '' : $local( strtotime( $occ->doors_open_at . ' UTC' ) + $shift ),
		);
		$r = self::service( \PassCaptain\Admin\EventsPage::save_occurrence( $in ) );
		if ( is_wp_error( $r ) ) { return $r; }
		$now = \PassCaptain\Admin\Queries::occurrence( $occurrence_id );
		return array( 'occurrence_id' => (int) $occurrence_id, 'status' => 'rescheduled', 'starts_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $now->starts_at . ' UTC' ) ) );
	}

	private static function confirm( $ticket, $method ) {
		global $wpdb;
		if ( ! $ticket ) { return self::not_found(); }
		$p = $wpdb->prefix;
		$ctx = $wpdb->get_row( $wpdb->prepare( 'SELECT o.occurrence_id,o.starts_at,o.status AS occurrence_status,ord.payment_status FROM %i t INNER JOIN %i ord ON ord.order_id=t.order_id INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE t.ticket_id=%d', $p . 'wpcap_tickets', $p . 'wpcap_orders', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', (int) $ticket->ticket_id ) );
		if ( ! $ctx ) { return self::not_found(); }
		if ( ! \PassCaptain\Access::can_access_occurrence( (int) $ctx->occurrence_id, 'wpcap_checkin' ) ) {
			return self::error( 'wpcap_action_forbidden', __( 'Für dieses Event ist kein Einlasszugriff zugewiesen.', 'pass-captain' ), 403 );
		}
		if ( 'paid' !== $ctx->payment_status || (int) $ticket->refunded || ! in_array( (string) $ticket->status, array( 'valid', 'checked_in' ), true ) || 'cancelled' === $ctx->occurrence_status ) {
			return self::error( 'wpcap_action_attendance_not_allowed', __( 'Für dieses Ticket kann keine Teilnahme bestätigt werden.', 'pass-captain' ), 409 );
		}
		if ( strtotime( $ctx->starts_at . ' UTC' ) > \PassCaptain\Clock::now() ) {
			return self::error( 'wpcap_action_attendance_too_early', __( 'Eine Teilnahme kann erst ab Beginn des Termins bestätigt werden.', 'pass-captain' ), 409 );
		}
		Audit::record( 'attendance_confirmed', 'ticket', (int) $ticket->ticket_id, array( 'method' => $method, 'source' => 'api' ) );
		/** An allowed attendance confirmation (not a scan), after the audit entry; context: method, source (api). */
		do_action( 'wpcap_attendance_confirmed', (int) $ticket->ticket_id, array( 'method' => $method, 'source' => 'api' ) );
		return array( 'ticket_id' => (string) $ticket->public_id, 'status' => 'confirmed', 'method' => $method );
	}

	private static function undo( $ticket, $reason, $occurrence_id, $area_id, $key ) {
		global $wpdb;
		if ( ! $ticket ) { return self::not_found(); }
		$p = $wpdb->prefix;
		$ctx = $wpdb->get_row( $wpdb->prepare( 'SELECT t.ticket_type_id,tt.occurrence_id,o.event_id FROM %i t INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE t.ticket_id=%d', $p . 'wpcap_tickets', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', (int) $ticket->ticket_id ) );
		if ( ! $ctx ) { return self::not_found(); }
		if ( ! \PassCaptain\Access::can_access_occurrence( (int) $ctx->occurrence_id, 'wpcap_checkin' ) ) {
			return self::error( 'wpcap_action_forbidden', __( 'Für dieses Event ist kein Einlasszugriff zugewiesen.', 'pass-captain' ), 403 );
		}
		if ( $occurrence_id ) {
			// The expected date: the ticket's own, or the date of its latest admission (passes valid for other dates).
			$entered = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM %i WHERE ticket_id=%d AND direction='in' AND undone=0 ORDER BY entry_id DESC LIMIT 1", $p . 'wpcap_admission_entries', (int) $ticket->ticket_id ) );
			if ( $occurrence_id !== (int) $ctx->occurrence_id && $occurrence_id !== $entered ) { return self::wrong_event(); }
		}
		$found = array( 'ticket_id' => (int) $ticket->ticket_id, 'public_id' => (string) $ticket->public_id, 'event_id' => (int) $ctx->event_id, 'occurrence_id' => (int) $ctx->occurrence_id, 'ticket_type_id' => (int) $ctx->ticket_type_id );
		$context = array( 'source' => 'api', 'area_id' => $area_id ) + ( '' !== $key ? array( 'idempotency_key' => 'api-undo|' . $key ) : array() );
		$r = \PassCaptain\ScannerDesk::undo_ticket( $found, $reason, $context );
		if ( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'wpcap_undo_capability', 'wpcap_undo_forbidden' ), true ) ) {
			// The undo rules (capability wpcap_undo_checkin, undo window and roles), not the date access.
			return self::error( 'wpcap_action_undo_forbidden', $r->get_error_message(), 403, array( 'reason' => 'wpcap_undo_capability' === $r->get_error_code() ? 'capability' : 'undo_rules' ) );
		}
		if ( is_wp_error( $r ) ) { return self::service( $r ); }
		$status = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE ticket_id=%d', $p . 'wpcap_tickets', (int) $ticket->ticket_id ) );
		$remaining = isset( $r['remaining_entries'] ) ? (int) $r['remaining_entries'] : \PassCaptain\Admission\Engine::entry_count( (int) $ticket->ticket_id );
		// ticket_status is the stored status (repeatable policies keep "valid"); admitted tells whether the
		// ticket still counts as admitted (single entry: checked_in, repeatable: entries remain).
		return array( 'ticket_id' => (string) $ticket->public_id, 'status' => 'undone', 'ticket_status' => sanitize_key( $status ), 'remaining_entries' => $remaining, 'admitted' => 'checked_in' === $status || $remaining > 0 );
	}

	private static function wrong_event() {
		return self::error( 'wpcap_action_wrong_event', __( 'Das Ticket gehört zu einem anderen Event oder Termin.', 'pass-captain' ), 409 );
	}

	/** Admission of a scanned code (check_in_code): resolve, check event, date and access, then the regular scan. */
	private static function admit( $code, $event_id, $occurrence_id, $area_id, $key ) {
		$scope = array_filter( array( 'event_ids' => array( $event_id ), 'occurrence_id' => $occurrence_id, 'area_id' => $area_id ) );
		$found = \PassCaptain\Checkin::lookup( $code, null, false, $scope );
		if ( is_wp_error( $found ) ) {
			$data = (array) $found->get_error_data();
			$status = (int) ( $data['status'] ?? 404 );
			if ( 429 === $status ) { return self::error( 'wpcap_action_rate_limited', $found->get_error_message(), 429, array( 'retryable' => true ) + self::retry_after_of( $data ) ); }
			if ( $status >= 500 ) { return self::unavailable(); }
			// A replaced code (reissue, transfer …) or a superseded QR code of a ticket of this event is a scan
			// result ("show the newest ticket"); everything else is "not found", without details.
			$replaced = in_array( (string) ( $data['result'] ?? '' ), array( 'replaced', 'revoked' ), true ) ? (int) ( $data['ticket_id'] ?? 0 ) : 0;
			$ticket = $replaced && $event_id === (int) ( $data['event_id'] ?? 0 ) ? \PassCaptain\Checkin::lookup( '', null, false, array( 'ticket_ref' => $replaced ) ) : null;
			if ( ! is_array( $ticket ) || ! \PassCaptain\Access::can_access_occurrence( (int) $ticket['occurrence_id'], 'wpcap_checkin' ) ) { return self::not_found(); }
			self::$object_id = $replaced;
			return self::scan_result( $ticket, 'replaced', $found->get_error_message() );
		}
		self::$object_id = (int) $found['ticket_id'];
		if ( $event_id !== (int) $found['event_id'] || ( $occurrence_id && $occurrence_id !== (int) $found['occurrence_id'] ) ) { return self::wrong_event(); }
		if ( ! \PassCaptain\Access::can_access_occurrence( (int) $found['occurrence_id'], 'wpcap_checkin' ) ) {
			return self::error( 'wpcap_action_forbidden', __( 'Für dieses Event ist kein Einlasszugriff zugewiesen.', 'pass-captain' ), 403 );
		}
		$context = array( 'source' => 'api' ) + $scope + ( '' !== $key ? array( 'idempotency_key' => 'api-checkin|' . $key ) : array() );
		// A help code was resolved (and counted against its rate limit) by the lookup above: admit the resolved
		// ticket instead of resolving the help code a second time; the audit keeps "via help_code".
		$r = empty( $found['help_code'] )
			? \PassCaptain\Checkin::perform( $code, $context )
			: \PassCaptain\Checkin::perform_ticket( (int) $found['ticket_id'], $context + array( 'ticket_ref_via' => 'help_code' ) );
		if ( ! is_wp_error( $r ) ) {
			return self::scan_result( $found, 'checked_in', __( 'Eingecheckt', 'pass-captain' ), ! empty( $r['reentry'] ) );
		}
		$data = (array) $r->get_error_data();
		$status = (int) ( $data['status'] ?? 409 );
		if ( 429 === $status ) { return self::error( 'wpcap_action_rate_limited', $r->get_error_message(), 429, array( 'retryable' => true ) + self::retry_after_of( $data ) ); }
		if ( $status >= 500 ) { return self::unavailable(); }
		if ( 404 === $status ) { return self::not_found(); }
		if ( 403 === $status ) { return self::error( 'wpcap_action_forbidden', __( 'Für dieses Event ist kein Einlasszugriff zugewiesen.', 'pass-captain' ), 403 ); }
		// A refused scan is an answer, not a failure: result code of the fixed list, message for the scanner.
		$result = sanitize_key( (string) ( $data['result'] ?? '' ) );
		if ( 'wrong_occurrence' === $result ) { return self::wrong_event(); }
		return self::scan_result( $found, isset( self::SCAN_RESULTS[ $result ] ) ? $result : 'not_valid', $r->get_error_message() );
	}

	/**
	 * Result of check_in_code() for a known ticket: no personal data (no holder name, even where the
	 * scanner setting shows it), no code.
	 *
	 * @param array  $found   Ticket as Checkin::lookup() returns it.
	 * @param string $result  checked_in or a key of SCAN_RESULTS.
	 * @param string $message Translated text for the scanner.
	 * @param bool   $reentry Admission after a check-out.
	 */
	private static function scan_result( array $found, $result, $message, $reentry = false ) {
		$ok = 'checked_in' === $result;
		$later = ! $ok && 'later' === self::SCAN_RESULTS[ $result ];
		$retry_after = $later ? self::retry_after( $result, $found ) : null;
		// No later chance known (window closed, no later valid day): a permanent refusal, not "retry later".
		if ( null === $retry_after && in_array( $result, self::SCAN_RESULTS_MAY_BE_FINAL, true ) ) { $later = false; }
		return array(
			'ticket_id' => (string) $found['public_id'],
			'ticket_type_id' => (int) $found['ticket_type_id'],
			'event_id' => (int) $found['event_id'],
			'occurrence_id' => (int) $found['occurrence_id'],
			'event' => (string) $found['event_name'],
			'ticket' => (string) $found['ticket_name'],
			'starts_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $found['starts_at'] . ' UTC' ) ),
			'status' => $ok ? 'checked_in' : ( 'already_checked_in' === $result ? 'already' : 'refused' ),
			'result' => $result,
			'retry_later' => $later,
			'retry_after' => $retry_after,
			'reentry' => $ok && (bool) $reentry,
			'message' => wp_strip_all_tags( (string) $message ),
		);
	}

	/** retry_after (seconds until the limiter window resets) of a rate-limit error, when the core knows it. */
	private static function retry_after_of( array $data ) {
		$seconds = (int) ( $data['retry_after'] ?? 0 );
		return $seconds > 0 ? array( 'retry_after' => $seconds ) : array();
	}

	private static function unavailable() {
		return self::error( 'wpcap_action_unavailable', __( 'Die Aktion konnte gerade nicht ausgeführt werden. Bitte erneut versuchen.', 'pass-captain' ), 503, array( 'retryable' => true, 'retry_after' => self::RETRY_AFTER_UNAVAILABLE ) );
	}

	/**
	 * Seconds until the same scan may succeed (retry_after of a retry_later result), null when the core does not
	 * know: outside_entry_window until the entry opens (entry_opens(); null once the window has closed);
	 * not_valid_today until the next valid day starts; daily_limit_reached until the next admission day starts (midnight in the date's time zone, shifted by admission_day_cutoff_hour);
	 * area_full and already_inside a short default. Days start at the day cutoff like the check itself (Engine).
	 */
	private static function retry_after( $result, array $found ) {
		if ( 'area_full' === $result ) { return self::RETRY_AFTER_AREA_FULL; }
		if ( 'already_inside' === $result ) { return self::RETRY_AFTER_INSIDE; }
		$now = \PassCaptain\Checkin::now();
		if ( 'outside_entry_window' === $result ) {
			$at = self::entry_opens( $found, $now );
		} elseif ( in_array( $result, array( 'not_valid_today', 'daily_limit_reached' ), true ) ) {
			$at = self::next_day_start( $found, $now, 'daily_limit_reached' === $result );
		} else {
			return null;
		}
		return null !== $at && $at > $now ? (int) ( $at - $now ) : null;
	}

	/**
	 * Earliest timestamp from $now on at which the entry window admits (doors-open time, opening of the policy's or
	 * the default window, the policy's daily hours day_from/day_until); null when the window has closed by then.
	 */
	private static function entry_opens( array $found, $now ) {
		$bounds = array( (int) $now );
		$doors = \PassCaptain\DoorsOpen::for_occurrence( (int) $found['occurrence_id'] );
		if ( null !== $doors ) { $bounds[] = (int) strtotime( $doors . ' UTC' ); }
		$start = (int) strtotime( $found['starts_at'] . ' UTC' );
		$end = empty( $found['ends_at'] ) ? $start : max( $start, (int) strtotime( $found['ends_at'] . ' UTC' ) );
		$tz = \PassCaptain\Admission\Engine::timezone( (string) ( $found['timezone'] ?? '' ) );
		$close = null;
		$policy = \PassCaptain\Admission\Policies::for_type( (int) $found['ticket_type_id'] );
		if ( $policy ) {
			if ( null !== $policy['opens_before_minutes'] ) { $bounds[] = $start - (int) $policy['opens_before_minutes'] * 60; }
			if ( null !== $policy['closes_after_minutes'] ) { $close = $end + (int) $policy['closes_after_minutes'] * 60; }
		} elseif ( \PassCaptain\Settings::get( 'default_entry_window' ) ) {
			$bounds[] = $start - max( 0, (int) \PassCaptain\Settings::get( 'entry_opens_before_minutes' ) ) * 60;
			// Without an end the default window lasts until the end of the local start day (Engine::default_window_block()).
			$last = empty( $found['ends_at'] ) ? ( new \DateTimeImmutable( '@' . $start ) )->setTimezone( $tz )->setTime( 23, 59, 59 )->getTimestamp() : $end;
			$close = $last + max( 0, (int) \PassCaptain\Settings::get( 'entry_closes_after_minutes' ) ) * 60;
		}
		$at = max( $bounds );
		if ( $policy && ( $policy['day_from'] || $policy['day_until'] ) ) {
			$local = ( new \DateTimeImmutable( '@' . $at ) )->setTimezone( $tz );
			if ( $policy['day_until'] && $local->format( 'H:i' ) >= $policy['day_until'] ) { $local = $local->modify( '+1 day' )->setTime( 0, 0 ); }
			if ( $policy['day_from'] && $local->format( 'H:i' ) < $policy['day_from'] ) {
				list( $hour, $minute ) = array_map( 'intval', explode( ':', (string) $policy['day_from'] ) );
				$local = $local->setTime( $hour, $minute );
			}
			$at = $local->getTimestamp();
		}
		return null !== $close && $at > $close ? null : $at;
	}

	/**
	 * Start of the next admission day after today on which the ticket is valid (policy days, or the legacy day rules
	 * of the date); without a day list the next day when $any_day, else null.
	 */
	private static function next_day_start( array $found, $now, $any_day ) {
		global $wpdb;
		$policy = \PassCaptain\Admission\Policies::for_type( (int) $found['ticket_type_id'] );
		if ( $policy ) {
			$days = \PassCaptain\Admission\Policies::valid_days( $policy, $found );
		} else {
			$days = $wpdb->get_col( $wpdb->prepare( 'SELECT service_date FROM %i WHERE occurrence_id=%d ORDER BY service_date', $wpdb->prefix . 'wpcap_occurrence_days', (int) $found['occurrence_id'] ) );
			$days = $days ? array_map( 'strval', $days ) : null;
		}
		$timezone = (string) ( $found['timezone'] ?? '' );
		$tz = \PassCaptain\Admission\Engine::timezone( $timezone );
		$today = \PassCaptain\Admission\Engine::service_date( $now, $timezone, $found );
		if ( null === $days ) {
			if ( ! $any_day ) { return null; }
			$next = gmdate( 'Y-m-d', (int) strtotime( $today . ' +1 day UTC' ) );
		} else {
			$later = array_values( array_filter( array_map( 'strval', (array) $days ), static function ( $day ) use ( $today ) { return $day > $today; } ) );
			if ( ! $later ) { return null; }
			sort( $later );
			$next = $later[0];
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $next, $tz );
		return $day ? $day->setTime( \PassCaptain\Admission\Engine::day_cutoff_hour( $found ), 0 )->getTimestamp() : null;
	}

	/**
	 * Fingerprint of an order of create_order(): provider, e-mail, ticket lines (type => summed quantity) and
	 * codes as Orders::request_fingerprint(), plus every other field of the order (attendees, billing,
	 * consents, language, buyer name). Stored with the order (request_fingerprint) and compared on a replay.
	 */
	private static function order_fingerprint( array $payload, $provider ) {
		$rest = array_diff_key( $payload, array_flip( array( 'email', 'items', 'campaign_codes', 'idempotency_key' ) ) );
		$sort = static function ( $value ) use ( &$sort ) {
			if ( ! is_array( $value ) ) { return $value; }
			if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) { ksort( $value ); }
			return array_map( $sort, $value );
		};
		return hash( 'sha256', 'create_order|1|' . \PassCaptain\Orders::request_fingerprint( $payload, $provider ) . '|' . wp_json_encode( $sort( $rest ) ) );
	}

	/**
	 * $args['legacy_idempotency'] checked: null without it, false when invalid, else {namespace, key}. The namespace
	 * is [a-z0-9_]{1,32} and no core channel, the key 1–191 visible ASCII characters.
	 */
	private static function legacy_key( array $args ) {
		if ( ! isset( $args['legacy_idempotency'] ) ) { return null; }
		$legacy = $args['legacy_idempotency'];
		if ( ! is_array( $legacy ) || 2 !== count( $legacy ) || ! isset( $legacy['namespace'], $legacy['key'] ) ) { return false; }
		$namespace = $legacy['namespace'];
		$key = $legacy['key'];
		if ( ! is_string( $namespace ) || ! preg_match( '/^[a-z0-9_]{1,32}$/', $namespace ) || in_array( $namespace, self::RESERVED_NAMESPACES, true ) || preg_match( '/^partner\d*$/', $namespace ) ) { return false; }
		if ( ! is_string( $key ) || ! preg_match( '/^[\x21-\x7E]{1,191}$/', $key ) ) { return false; }
		return array( 'namespace' => $namespace, 'key' => $key );
	}

	/**
	 * Order the add-on created earlier under its own key namespace (legacy_idempotency), as a replay; null when
	 * there is none. Found like Orders::create() finds it: keyed hash of the key per namespace. The order must lie
	 * in the caller's scope (key: only the key's event, and a key "k<id>:…" only of this key; user: order rights);
	 * its stored fingerprint (Orders::request_fingerprint() of the add-on, or the one of this action) must match.
	 */
	private static function legacy_order( array $legacy, array $payload, $provider, $fingerprint, $key ) {
		global $wpdb;
		$hash = hash_hmac( 'sha256', \PassCaptain\Text::cut( sanitize_text_field( $legacy['key'] ), 191 ), 'wpcap-channel-' . $legacy['namespace'] );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT order_id,request_fingerprint FROM %i WHERE idempotency_key=%s', $wpdb->prefix . 'wpcap_orders', $hash ) );
		if ( '' !== $wpdb->last_error ) { return self::unavailable(); }
		if ( ! $row ) { return null; }
		$order_id = (int) $row->order_id;
		self::$object_id = $order_id;
		if ( $key ) {
			$events = array_values( array_unique( array_map( 'intval', \PassCaptain\Admin\Queries::order_event_ids( $order_id ) ) ) );
			$allowed = array( (int) $key['event_id'] ) === $events && ( ! preg_match( '/^k(\d+):/', $legacy['key'], $m ) || (int) $m[1] === (int) $key['api_key_id'] );
		} else {
			$allowed = \PassCaptain\Admin\Queries::can_access_order( $order_id, 'wpcap_manage_orders' );
		}
		if ( ! $allowed ) {
			return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Bestellung.', 'pass-captain' ), 403 );
		}
		$stored = (string) ( $row->request_fingerprint ?? '' );
		$accepted = array( $fingerprint, \PassCaptain\Orders::request_fingerprint( $payload, $provider ), \PassCaptain\Orders::request_fingerprint( $payload, 'manual' ) );
		if ( '' !== $stored && ! in_array( $stored, $accepted, true ) ) {
			return self::error( 'wpcap_action_idempotency_conflict', __( 'Dieser Idempotency-Key wurde bereits für eine andere Bestellung verwendet.', 'pass-captain' ), 409 );
		}
		$out = self::order_result( $order_id );
		return null === $out ? self::unavailable() : array( 'replayed' => true ) + $out;
	}

	/** Body of create_order(): access to the ordered dates, provider and hold, then Orders::create(). */
	private static function place( array $payload, $provider, array $type_ids, $fingerprint, $key ) {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, max( 1, count( $type_ids ) ), '%d' ) );
		if ( $type_ids ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT tt.occurrence_id,o.event_id FROM %i tt INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id IN ($placeholders)", array_merge( array( $wpdb->prefix . 'wpcap_ticket_types', $wpdb->prefix . 'wpcap_occurrences' ), $type_ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- generated IN placeholders.
			foreach ( (array) $rows as $row ) {
				// A key sells only for its event; a user needs order rights for every ordered date. Unknown
				// ticket types are refused by Orders::create() (ticket_type_unavailable).
				$allowed = $key ? (int) $row->event_id === (int) $key['event_id'] : \PassCaptain\Access::can_access_occurrence( (int) $row->occurrence_id, 'wpcap_manage_orders' );
				if ( ! $allowed ) { return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für dieses Event.', 'pass-captain' ), 403 ); }
			}
		}
		$internal = array(
			// Own idempotency namespace per caller (API key or users), never shared with the public checkout.
			'key_namespace' => $key ? 'api-key-' . (int) $key['api_key_id'] : 'api',
			'source' => 'api',
			'payment_provider' => 'manual',
			// Staff and API keys have their own limits; the anonymous checkout throttle is for browsers.
			'skip_rate_limit' => true,
			'request_fingerprint' => $fingerprint,
		);
		if ( 'free' === $provider ) {
			// Free ticket types only (an order made free by a discount code runs with manual); Orders::create()
			// refuses it as well as soon as anything is to pay (time-dependent price).
			$priced = $type_ids ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE price_minor>0 AND ticket_type_id IN ($placeholders)", array_merge( array( $wpdb->prefix . 'wpcap_ticket_types' ), $type_ids ) ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- generated IN placeholders.
			if ( $priced ) {
				return self::error( 'wpcap_action_provider_unavailable', __( 'Diese Zahlungsart ist nicht verfügbar.', 'pass-captain' ), 400, array( 'arg' => 'payment_provider', 'reason' => 'not_free' ) );
			}
			$internal['free_only'] = true;
		} else {
			$gateway = \PassCaptain\Payments\Registry::get( 'manual' );
			if ( ! $gateway || ! in_array( 'manual', (array) \PassCaptain\Settings::get( 'enabled_providers' ), true ) || ! $gateway->is_available( '' ) ) {
				return self::error( 'wpcap_action_provider_unavailable', __( 'Diese Zahlungsart ist nicht verfügbar.', 'pass-captain' ), 400, array( 'arg' => 'payment_provider' ) );
			}
			$hold = \PassCaptain\Orders::manual_hold_minutes( $type_ids );
			if ( null === $hold ) {
				return self::error( 'wpcap_action_manual_too_late', __( 'Eine Zahlung per Überweisung ist so kurz vor Beginn nicht mehr möglich. Bitte wähle eine andere Zahlungsart.', 'pass-captain' ), 409, array( 'arg' => 'payment_provider' ) );
			}
			$internal['hold_minutes'] = (int) $hold;
		}
		// The minimum age confirmation of the own online checkout (Orders::create() asks it only there).
		$min_age = \PassCaptain\AdmissionChecks::confirmation_age( $type_ids );
		if ( $min_age > 0 && ! \PassCaptain\Http::accepted( $payload['confirm_age'] ?? null ) ) {
			/* translators: %d: minimum age in years */
			return self::error( 'wpcap_action_order_invalid', sprintf( __( 'Bitte bestätige, dass alle Ticketinhaber mindestens %d Jahre alt sind.', 'pass-captain' ), $min_age ), 400, array( 'reason' => 'age_required', 'min_age' => $min_age ) );
		}
		$result = \PassCaptain\Orders::create( $payload, $internal );
		if ( is_wp_error( $result ) ) { return self::order_error( $result ); }
		$order_id = (int) $result['order_id'];
		self::$object_id = $order_id;
		$replayed = ! empty( $result['reused'] );
		if ( $replayed ) {
			$stored = (string) ( $result['request_fingerprint'] ?? '' );
			if ( '' !== $stored && ! hash_equals( $stored, $fingerprint ) ) {
				return self::error( 'wpcap_action_idempotency_conflict', __( 'Dieser Idempotency-Key wurde bereits für eine andere Bestellung verwendet.', 'pass-captain' ), 409 );
			}
		} else {
			// New reservation: purge adapters may refresh the cached event pages (as after the checkout).
			\PassCaptain\Frontend\Availability::changed( $type_ids, 'reserved' );
			// SET-PC-40: payment rules per event, amount and billing country, as the checkout applies them.
			if ( 'manual' === $provider && 'pending' === ( $result['payment_status'] ?? '' ) && ! \PassCaptain\Payments\Rules::allows( 'manual', \PassCaptain\Payments\Rules::order_context( $order_id ) ) ) {
				\PassCaptain\Orders::cancel_order( $order_id, 'provider_not_allowed', array( 'pending' ) );
				return self::error( 'wpcap_action_provider_unavailable', __( 'Diese Zahlungsart ist nicht verfügbar.', 'pass-captain' ), 400, array( 'arg' => 'payment_provider', 'reason' => 'payment_rule' ) );
			}
		}
		$out = self::order_result( $order_id );
		return null === $out ? self::unavailable() : array( 'replayed' => $replayed ) + $out;
	}

	/**
	 * Error of Orders::create() as an action error: a refusal of the order (sold out, max_per_order, sales
	 * closed …) is wpcap_action_order_rejected (409), invalid input wpcap_action_order_invalid (400), both with
	 * a `reason` of the closed list ORDER_REASONS and the translated message of the checkout; a busy database
	 * is wpcap_action_unavailable (503, retryable).
	 */
	private static function order_error( \WP_Error $error ) {
		$data = (array) $error->get_error_data();
		$status = (int) ( $data['status'] ?? 409 );
		if ( $status >= 500 ) {
			return self::error( 'wpcap_action_unavailable', __( 'Die Aktion konnte gerade nicht ausgeführt werden. Bitte erneut versuchen.', 'pass-captain' ), 503, array( 'retryable' => true, 'retry_after' => max( 1, (int) ( $data['retry_after'] ?? 2 ) ) ) );
		}
		$code = $error->get_error_code();
		$raw = 'wpcap_checkout_failed' === $code ? (string) ( $data['reason'] ?? '' ) : (string) preg_replace( '/^wpcap_/', '', (string) $code );
		if ( 'wpcap_invalid_checkout' === $code && 'email_too_long' === ( $data['reason'] ?? '' ) ) { $raw = 'email_too_long'; }
		$raw = self::ORDER_REASON_ALIASES[ $raw ] ?? sanitize_key( $raw );
		// The list is closed: an unknown reason (module, add-on veto …) becomes the catch-all of its kind.
		$reason = isset( self::ORDER_REASONS[ $raw ] ) ? $raw : ( 409 === $status ? 'not_allowed' : 'invalid' );
		$extra = array_intersect_key( $data, array_flip( array( 'field', 'min_age', 'terms_version' ) ) );
		// Attendee data: the checkout names the field (field_key, "__name"/"__email" for the built-in ones), the
		// ticket type, the n-th ticket of that type (position) and the entry of the sent attendee list (index,
		// only when one was sent), so the caller can mark the exact field.
		if ( in_array( $reason, array( 'attendees_invalid', 'attendee_field_required', 'attendee_field_invalid' ), true ) ) {
			$extra += array_intersect_key( $data, array_flip( array( 'field_key', 'index', 'ticket_type_id', 'position' ) ) );
		}
		if ( 'rejected' === self::ORDER_REASONS[ $reason ] ) {
			return self::error( 'wpcap_action_order_rejected', $error->get_error_message(), 409, array( 'reason' => $reason ) + $extra );
		}
		return self::error( 'wpcap_action_order_invalid', $error->get_error_message(), 400, array( 'reason' => $reason ) + $extra );
	}

	/** Result of create_order() from the stored order: state, amounts, hold and payment instructions; no personal data. */
	private static function order_result( $order_id ) {
		$state = ReadFacade::order( (int) $order_id );
		$items = OrderInfo::items( (int) $order_id );
		if ( ! $state || ! $items ) { return null; }
		$pending = 'pending' === $state['payment_status'];
		return array(
			'order_id' => $state['public_id'],
			'order_reference' => $state['order_reference'],
			'status' => $state['status'],
			'payment_status' => $state['payment_status'],
			'currency' => $state['currency'],
			'subtotal_minor' => $state['subtotal_minor'],
			'discount_minor' => $state['discount_minor'],
			'service_fee_minor' => $items['service_fee_minor'],
			'total_minor' => $state['total_minor'],
			'ticket_count' => $items['ticket_count'],
			// Tickets with admission: without package lines and add-on products (ticket_count counts them).
			'admission_ticket_count' => $items['admission_ticket_count'],
			// Always present: the end of the reservation while the payment is open, else null (free, paid, cancelled).
			'hold_expires_at' => $pending ? $items['hold_expires_at'] : null,
			'payment_instructions' => $pending ? OrderInfo::payment_instructions( (int) $order_id ) : null,
		);
	}

	/** Body of cancel_order(). */
	private static function cancel( $order_id, $reason, $key ) {
		global $wpdb;
		if ( ! $order_id ) { return self::not_found(); }
		if ( $key ) {
			$events = \PassCaptain\Admin\Queries::order_event_ids( $order_id );
			$allowed = $events && array( (int) $key['event_id'] ) === array_values( array_unique( array_map( 'intval', $events ) ) );
		} else {
			$allowed = \PassCaptain\Admin\Queries::can_access_order( $order_id, 'wpcap_manage_orders' );
		}
		if ( ! $allowed ) {
			return self::error( 'wpcap_action_forbidden', __( 'Keine Berechtigung für diese Bestellung.', 'pass-captain' ), 403 );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT public_id,status,payment_status FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_orders', (int) $order_id ) );
		if ( ! $row ) { return self::not_found(); }
		$paid = static function ( $payment_status ) {
			return self::error( 'wpcap_action_order_paid', __( 'Nur unbezahlte Bestellungen können storniert werden; eine bezahlte Bestellung wird über eine Erstattung storniert.', 'pass-captain' ), 409, array( 'payment_status' => sanitize_key( (string) $payment_status ) ) );
		};
		if ( 'cancelled' !== (string) $row->status ) {
			if ( ! in_array( (string) $row->payment_status, array( 'pending', 'expired' ), true ) ) { return $paid( $row->payment_status ); }
			$r = \PassCaptain\Orders::cancel_order( (int) $order_id, $reason, true );
			if ( is_wp_error( $r ) ) {
				if ( 'wpcap_order_paid_state' === $r->get_error_code() ) { return $paid( (string) ( $r->get_error_data()['payment_status'] ?? '' ) ); }
				return self::service( $r );
			}
		}
		$now = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payment_status FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_orders', (int) $order_id ) );
		return array( 'order_id' => (string) $row->public_id, 'status' => 'cancelled', 'payment_status' => sanitize_key( $now ), 'previous_payment_status' => sanitize_key( (string) $row->payment_status ) );
	}
}
