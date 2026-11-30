<?php
/**
 * Signed offline verification packages per occurrence.
 *
 * Change tracking without core hooks: wpcap_offline_entries keeps a snapshot of every ticket hash
 * of an occurrence with a fingerprint (status, ticket type, attendee name if shipped). refresh()
 * compares the live tickets with the snapshot and stamps changed rows with a new occurrence version;
 * hashes that disappeared (ticket moved/reissued) and tickets that are no longer admissible become
 * "revoked". A delta (since=cursor) therefore contains every change incl. revocations.
 *
 * Cursor: "<epoch>.<version>" – epoch is random per occurrence snapshot, so a cursor of a reset or
 * foreign snapshot falls back to a full package.
 *
 * The signed document is the exact JSON string in `payload`; the Ed25519 signature (base64) covers
 * its UTF-8 bytes. Devices must verify before parsing and use only the signed fields.
 *
 * Formats (request parameter `format`, default 1 for existing clients):
 *  - v1: `tickets` = [{h: sha256 hex, s: status, t: ticket type, n?: attendee name}, ...].
 *  - v2 (compact, ~40 % of v1): `hash_prefix` = 32, `rows` = [[ticket type, status digit, the
 *    concatenated first 32 hex digits of every ticket hash of that type and status], ...] with status
 *    digits 0 revoked, 1 valid, 2 checked_in (revoked rows carry type 0); attendee names (opt-in per
 *    event) in `names` = {hash prefix: name}; prefixes of replaced codes (A543) also in `replaced`. 128 bit of the hash identify a ticket as safely as the
 *    full hash for this purpose (a forged code would need a 128-bit preimage).
 * Both formats carry per ticket type max_entries and valid_days (local entry counters of the PWA) and
 * the day cutoff hour of the occurrence, the rights of the device's user (permissions: undo, check_out)
 * and the offline check-out rules (checkout: staff_area_ids, reentry_after_checkout, max_reentries).
 * Modules may add signed fields (`wpcap_offline_package_extra`), e.g. `pass_used` for N-of-M passes.
 */
namespace PassCaptain\OfflineScanner;

use PassCaptain\Admission\Areas;
use PassCaptain\Admission\Engine;
use PassCaptain\Admission\Policies;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Package {
	const FORMAT = 'wpcap-offline-package';
	const VERSION = 1;
	/**
	 * Minor version of the offline contract (docs/CONTRACTS.md, Contracts::versions() "offline" =
	 * VERSION.CONTRACT_MINOR). Counts additive fields without changing the package format `v`.
	 * 1: ticket_types[].own_policy/max_entries/valid_days, day_cutoff_hour, permissions, checkout and the
	 * offline check-out upload (/app/scan/sync with direction "out").
	 * 2: additional module fields (`wpcap_offline_package_extra`): `pass_used` and, for N-of-M passes,
	 * ticket_types[].max_occurrences/occurrence_ids (offline "N aus M", decision 30.11.2026).
	 */
	const CONTRACT_MINOR = 2;
	/** Newest supported format version (compact rows); clients ask for it with format=2. */
	const VERSION_COMPACT = 2;
	/** Hex digits of the ticket hash shipped in the compact format. */
	const HASH_PREFIX = 32;
	/** Status digits of the compact format. */
	const STATUS_DIGITS = array( 'revoked' => 0, 'valid' => 1, 'checked_in' => 2 );

	/** Ticket statuses shipped as admissible/used; everything else is "revoked". */
	const SHIPPED = array( 'valid', 'checked_in' );

	/** Minimum seconds between two snapshot refreshes of one occurrence (filterable). */
	private static function refresh_interval() {
		return max( 0, (int) apply_filters( 'wpcap_offline_refresh_interval', 10 ) );
	}

	private static function state( $occurrence_id, $lock = false ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_offline_state WHERE occurrence_id=%d" . ( $lock ? ' FOR UPDATE' : '' ), absint( $occurrence_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Effective status of a ticket in the package. */
	private static function effective_status( $row ) {
		if ( 'cancelled' === $row->occurrence_status || 'cancelled' === $row->event_status ) { return 'revoked'; }
		return in_array( $row->status, self::SHIPPED, true ) ? $row->status : 'revoked';
	}

	/**
	 * Brings the snapshot of an occurrence up to date.
	 *
	 * @param bool $with_names Whether attendee names are part of the fingerprint (shipped).
	 * @return object State row (epoch, version).
	 */
	public static function refresh( $occurrence_id, $with_names, $force = false ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$occurrence_id = absint( $occurrence_id );
		$state = self::state( $occurrence_id );
		$now = \PassCaptain\Clock::real();
		if ( $state && ! $force && $state->refreshed_at && strtotime( $state->refreshed_at . ' UTC' ) > $now - self::refresh_interval() ) { return $state; }
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (occurrence_id,epoch,version) VALUES (%d,%s,0)', $p . 'wpcap_offline_state', $occurrence_id, bin2hex( random_bytes( 8 ) ) ) );
		$wpdb->query( 'START TRANSACTION' );
		$state = self::state( $occurrence_id, true );
		// A443: a parallel request may have refreshed while this one waited for the row lock – check
		// the throttle again under the lock instead of rebuilding the snapshot right after it.
		if ( $state && ! $force && $state->refreshed_at && strtotime( $state->refreshed_at . ' UTC' ) > $now - self::refresh_interval() ) {
			$wpdb->query( 'COMMIT' );
			return $state;
		}
		$version = (int) $state->version + 1;
		$live = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.ticket_id,t.token_hash,t.status,t.ticket_type_id,ta.attendee_name,o.status AS occurrence_status,e.status AS event_status FROM %i t INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id INNER JOIN %i e ON e.event_id=o.event_id LEFT JOIN %i ta ON ta.ticket_id=t.ticket_id WHERE tt.occurrence_id=%d AND t.token_hash<>''", $p . 'wpcap_tickets', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', $p . 'wpcap_events', $p . 'wpcap_ticket_assignments',
			$occurrence_id
		) );
		/**
		 * [Passes] Live ticket rows of the occurrence's snapshot (ticket_id, token_hash, status,
		 * ticket_type_id, attendee_name, occurrence_status, event_status). Modules may add tickets
		 * valid here whose ticket type belongs to another occurrence (multi-date passes) or drop rows.
		 */
		$live = (array) apply_filters( 'wpcap_offline_live_tickets', $live, $occurrence_id );
		$known = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT token_hash,fingerprint,status FROM %i WHERE occurrence_id=%d', $p . 'wpcap_offline_entries', $occurrence_id ) ) as $row ) {
			$known[ $row->token_hash ] = $row;
		}
		$changed = array();
		$seen = array();
		foreach ( $live as $row ) {
			$hash = strtolower( (string) $row->token_hash );
			if ( isset( $seen[ $hash ] ) ) { continue; }
			$seen[ $hash ] = true;
			$status = self::effective_status( $row );
			$name = $with_names ? mb_substr( (string) $row->attendee_name, 0, 190 ) : '';
			// Modules may add state of their own to the fingerprint (`offline_extra`, e.g. the dates an
			// N-of-M pass was used elsewhere), so a change yields a delta row; rows without it keep theirs.
			$extra = isset( $row->offline_extra ) && '' !== (string) $row->offline_extra ? '|' . (string) $row->offline_extra : '';
			$fingerprint = md5( $status . '|' . (int) $row->ticket_type_id . '|' . $name . $extra );
			if ( isset( $known[ $hash ] ) && $known[ $hash ]->fingerprint === $fingerprint ) { continue; }
			// A hash first seen as not admissible is not interesting for devices that never had it.
			if ( ! isset( $known[ $hash ] ) && 'revoked' === $status ) { continue; }
			$changed[] = $wpdb->prepare( '(%d,%s,%d,%d,%s,%s,%s,%d)', $occurrence_id, $hash, (int) $row->ticket_id, (int) $row->ticket_type_id, $status, $name, $fingerprint, $version );
		}
		foreach ( $known as $hash => $row ) {
			if ( ! isset( $seen[ $hash ] ) && 'revoked' !== $row->status ) {
				$changed[] = $wpdb->prepare( '(%d,%s,0,0,%s,%s,%s,%d)', $occurrence_id, $hash, 'revoked', '', md5( 'gone' ), $version );
			}
		}
		foreach ( array_chunk( $changed, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$p}wpcap_offline_entries (occurrence_id,token_hash,ticket_id,ticket_type_id,status,attendee_name,fingerprint,version) VALUES " . implode( ',', $chunk ) . ' ON DUPLICATE KEY UPDATE ticket_id=IF(VALUES(ticket_id)>0,VALUES(ticket_id),ticket_id),ticket_type_id=IF(VALUES(ticket_type_id)>0,VALUES(ticket_type_id),ticket_type_id),status=VALUES(status),attendee_name=VALUES(attendee_name),fingerprint=VALUES(fingerprint),version=VALUES(version)' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- rows prepared above.
		}
		$wpdb->update( "{$p}wpcap_offline_state", array( 'version' => $changed ? $version : (int) $state->version, 'refreshed_at' => gmdate( 'Y-m-d H:i:s', $now ) ), array( 'occurrence_id' => $occurrence_id ) );
		$wpdb->query( 'COMMIT' );
		return self::state( $occurrence_id );
	}

	/** Parses "<epoch>.<version>"; null when not usable for this snapshot. */
	private static function parse_cursor( $since, $state ) {
		if ( ! is_string( $since ) || ! preg_match( '/^([a-f0-9]{16})\.(\d{1,10})$/', $since, $m ) ) { return null; }
		if ( $m[1] !== $state->epoch || (int) $m[2] > (int) $state->version ) { return null; }
		return (int) $m[2];
	}

	/**
	 * Builds and signs the package of an occurrence for a device (caller enforces opt-in/assignment).
	 *
	 * @param object      $device     Device row.
	 * @param object      $occurrence Occurrence row with event_name, event_status.
	 * @param string|null $since      Cursor of the device's current package.
	 * @param int         $format     Payload format version (1 or 2, see class doc).
	 * @return array Response body: alg, key_id, payload (signed JSON string), signature, kind, cursor, expires_at.
	 */
	public static function build( $device, $occurrence, $since = null, $format = self::VERSION ) {
		$format = self::VERSION_COMPACT === (int) $format ? self::VERSION_COMPACT : self::VERSION;
		global $wpdb;
		$p = $wpdb->prefix;
		$event_id = (int) $occurrence->event_id;
		$rules = Rules::get( $event_id );
		$names = Rules::attendee_names( $rules );
		$state = self::refresh( (int) $occurrence->occurrence_id, $names );
		$from = null === $since || '' === $since ? null : self::parse_cursor( (string) $since, $state );
		$kind = null === $from ? 'full' : 'delta';
		if ( 'full' === $kind ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT token_hash,ticket_id,status,ticket_type_id,attendee_name FROM %i WHERE occurrence_id=%d AND status IN ('valid','checked_in') ORDER BY token_hash", $p . 'wpcap_offline_entries', (int) $occurrence->occurrence_id ) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT token_hash,ticket_id,status,ticket_type_id,attendee_name,fingerprint FROM %i WHERE occurrence_id=%d AND version>%d ORDER BY token_hash', $p . 'wpcap_offline_entries', (int) $occurrence->occurrence_id, $from ) );
		}
		$shipped = array();
		$tickets = array();
		$compact = array();
		$shipped_names = array();
		$replaced = '';
		foreach ( $rows as $row ) {
			$revoked = 'revoked' === $row->status;
			$name = $names && ! $revoked ? (string) $row->attendee_name : '';
			if ( ! $revoked ) { $shipped[] = array( 'hash' => (string) $row->token_hash, 'ticket_id' => (int) $row->ticket_id, 'ticket_type_id' => (int) $row->ticket_type_id ); }
			if ( self::VERSION_COMPACT === $format ) {
				$prefix = substr( strtolower( (string) $row->token_hash ), 0, self::HASH_PREFIX );
				$group = ( $revoked ? 0 : (int) $row->ticket_type_id ) . ':' . ( self::STATUS_DIGITS[ $row->status ] ?? 0 );
				$compact[ $group ] = ( $compact[ $group ] ?? '' ) . $prefix;
				// A543: replaced codes (no ticket has the hash any more) are listed separately as well.
				if ( $revoked && md5( 'gone' ) === (string) ( $row->fingerprint ?? '' ) ) { $replaced .= $prefix; }
				if ( '' !== $name ) { $shipped_names[ $prefix ] = $name; }
				continue;
			}
			$entry = array( 'h' => $row->token_hash, 's' => $row->status );
			// A543: a hash that no ticket has any more was replaced by a new code (transfer, reissue …).
			if ( $revoked && md5( 'gone' ) === (string) ( $row->fingerprint ?? '' ) ) { $entry['r'] = 'replaced'; }
			if ( ! $revoked ) { $entry['t'] = (int) $row->ticket_type_id; }
			if ( '' !== $name ) { $entry['n'] = $name; }
			$tickets[] = $entry;
		}
		$count = self::VERSION_COMPACT === $format ? count( $rows ) : count( $tickets );
		$types = array();
		$found = array( 'occurrence_id' => (int) $occurrence->occurrence_id, 'event_id' => $event_id, 'starts_at' => (string) $occurrence->starts_at, 'ends_at' => $occurrence->ends_at ? (string) $occurrence->ends_at : '', 'timezone' => (string) $occurrence->timezone );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT ticket_type_id,name FROM %i WHERE occurrence_id=%d ORDER BY ticket_type_id', $p . 'wpcap_ticket_types', (int) $occurrence->occurrence_id ) ) as $type ) {
			$policy = Policies::for_type( (int) $type->ticket_type_id );
			$checks = \PassCaptain\AdmissionChecks::for_type( (int) $type->ticket_type_id );
			$types[] = array(
				'id' => (int) $type->ticket_type_id,
				'name' => (string) $type->name,
				'areas' => Areas::type_area_ids( (int) $type->ticket_type_id ),
				'policy' => $policy ? $policy['policy'] : 'single',
				'multi' => $policy && 'single' !== $policy['policy'],
				// The type has its own admission rule: re-entry after check-out (setting
				// reentry_after_checkout) only applies to types without one (Checkin::reentry_block()).
				'own_policy' => (bool) $policy,
				// Local entry counters of the PWA (daily: once per valid day, multi_entry/reentry: max).
				'max_entries' => $policy ? (int) $policy['max_entries'] : 1,
				'valid_days' => $policy ? Policies::valid_days( $policy, $found ) : null,
				// A094: ID/age check of the ticket type, shown with the scan result.
				'id_check' => $checks['id_check'],
				'min_age' => $checks['min_age'],
				'hint' => \PassCaptain\AdmissionChecks::staff_hint( $checks ),
			);
		}
		// [Passes] Ticket type descriptors of the package (id, name, areas, policy, multi); modules add
		// types of tickets they ship via `wpcap_offline_live_tickets`.
		$types = array_values( (array) apply_filters( 'wpcap_offline_package_types', $types, $occurrence ) );
		$areas = array_map( static function ( $a ) { return array( 'id' => (int) $a->area_id, 'name' => (string) $a->name ); }, Areas::for_event( $event_id ) );
		$area_id = \PassCaptain\Mobile\Devices::area_id( $device );
		$issued = \PassCaptain\Clock::real();
		$expires = $issued + $rules['max_offline_hours'] * HOUR_IN_SECONDS;
		$cursor = $state->epoch . '.' . (int) $state->version;
		$kid = Keys::active_id();
		$payload = array(
			'format' => self::FORMAT,
			'v' => $format,
			'kind' => $kind,
			'site' => home_url( '/' ),
			'device_id' => (string) $device->public_id,
			'key_id' => $kid,
			'event' => array( 'id' => $event_id, 'name' => (string) $occurrence->event_name ),
			'occurrence' => array( 'id' => (int) $occurrence->occurrence_id, 'starts_at' => gmdate( 'c', strtotime( $occurrence->starts_at . ' UTC' ) ), 'ends_at' => $occurrence->ends_at ? gmdate( 'c', strtotime( $occurrence->ends_at . ' UTC' ) ) : null, 'timezone' => (string) $occurrence->timezone, 'status' => (string) $occurrence->status, 'doors_open_at' => self::iso( \PassCaptain\DoorsOpen::for_occurrence( (int) $occurrence->occurrence_id ) ) ),
			'issued_at' => gmdate( 'c', $issued ),
			'expires_at' => gmdate( 'c', $expires ),
			'since' => 'delta' === $kind ? (string) $since : null,
			'cursor' => $cursor,
			'rules' => array( 'max_offline_hours' => $rules['max_offline_hours'], 'duplicate_policy' => $rules['duplicate_policy'], 'attendee_names' => $names ),
			'device_area_id' => $area_id ?: null,
			'day_cutoff_hour' => Engine::day_cutoff_hour( $found ),
			'hash' => 'sha256',
			'ticket_types' => $types,
			'areas' => $areas,
			// What the device's user may do offline (the app hides undo and check-out without the right).
			'permissions' => self::permissions(),
			// Offline check-out (same rules as Checkin::check_out()): the user's area binding
			// (empty = all areas) and the re-entry rule for ticket types without own admission rule.
			'checkout' => self::checkout_rules( $event_id ),
		);
		if ( self::VERSION_COMPACT === $format ) {
			$payload['hash_prefix'] = self::HASH_PREFIX;
			$payload['rows'] = array();
			foreach ( $compact as $group => $hashes ) {
				list( $type_id, $digit ) = array_map( 'intval', explode( ':', $group ) );
				$payload['rows'][] = array( $type_id, $digit, $hashes );
			}
			if ( $shipped_names ) { $payload['names'] = $shipped_names; }
			if ( '' !== $replaced ) { $payload['replaced'] = $replaced; }
		} else {
			$payload['tickets'] = $tickets;
		}
		/**
		 * Additional signed fields of an offline package (e.g. `pass_used` of the Passes module: dates an
		 * N-of-M pass was used elsewhere). Only new keys are taken; core fields cannot be replaced.
		 *
		 * @param array  $extra      Additional fields (key => JSON-serialisable value).
		 * @param object $occurrence Occurrence row of the package.
		 * @param array  $tickets    Shipped (not revoked) rows of this package: hash, ticket_id, ticket_type_id.
		 */
		$extra = apply_filters( 'wpcap_offline_package_extra', array(), $occurrence, $shipped );
		foreach ( is_array( $extra ) ? $extra : array() as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && ! array_key_exists( $key, $payload ) ) { $payload[ $key ] = $value; }
		}
		$json = (string) wp_json_encode( $payload );
		$signed = Keys::sign( $json, $expires );
		if ( $signed['key_id'] !== $kid ) {
			// Key changed between reading the id and signing (concurrent rotation): sign again consistently.
			$payload['key_id'] = $signed['key_id'];
			$json = (string) wp_json_encode( $payload );
			$signed = Keys::sign( $json, $expires );
		}
		return array(
			'alg' => 'Ed25519',
			'key_id' => $signed['key_id'],
			'payload' => $json,
			'signature' => $signed['signature'],
			'kind' => $kind,
			'cursor' => $cursor,
			'count' => $count,
			'format' => $format,
			'expires_at' => gmdate( 'c', $expires ),
		);
	}

	/**
	 * Rights of the current (device) user shipped with the package: undo (capability
	 * wpcap_undo_checkin) and check_out (role rule checkout_roles, Checkin::checkout_allowed()).
	 *
	 * @return array{undo: bool, check_out: bool}
	 */
	public static function permissions() {
		return array( 'undo' => current_user_can( \PassCaptain\Capabilities::UNDO_CHECKIN ), 'check_out' => \PassCaptain\Checkin::checkout_allowed() );
	}

	/**
	 * Check-out rules of an event for the current (device) user: staff_area_ids are the areas the user
	 * is assigned to (empty = unrestricted, always empty for administrators; Areas::check() rule 2),
	 * reentry_after_checkout/max_reentries the re-entry setting for ticket types without own rule.
	 *
	 * @return array{staff_area_ids: int[], reentry_after_checkout: bool, max_reentries: int}
	 */
	public static function checkout_rules( $event_id ) {
		$staff = current_user_can( 'manage_options' ) ? array() : Areas::user_area_ids( get_current_user_id(), (int) $event_id );
		return array(
			'staff_area_ids' => array_values( array_map( 'intval', $staff ) ),
			'reentry_after_checkout' => (bool) \PassCaptain\Security\Policy::get( 'reentry_after_checkout' ),
			'max_reentries' => max( 0, (int) \PassCaptain\Security\Policy::get( 'max_reentries' ) ),
		);
	}

	/** UTC datetime to ISO 8601, null stays null. */
	private static function iso( $utc ) {
		return null === $utc ? null : gmdate( 'c', strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Verifies a package response (server-side helper, used by tests and diagnostics).
	 *
	 * @return array|null Decoded payload when the signature is valid for a published key.
	 */
	public static function verify( array $response ) {
		$public = Keys::public_key( (string) ( $response['key_id'] ?? '' ) );
		$signature = base64_decode( (string) ( $response['signature'] ?? '' ), true );
		if ( ! $public || false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) { return null; }
		if ( ! sodium_crypto_sign_verify_detached( $signature, (string) ( $response['payload'] ?? '' ), $public ) ) { return null; }
		$payload = json_decode( (string) $response['payload'], true );
		return is_array( $payload ) && self::FORMAT === ( $payload['format'] ?? '' ) && ( $payload['key_id'] ?? '' ) === $response['key_id'] ? $payload : null;
	}
}
