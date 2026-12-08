<?php
/**
 * Consent records for participant fields marked as consent (A116).
 *
 * A participant field with `consent=1` (type checkbox, purpose required) is a consent. Every grant
 * and every withdrawal is appended to `wpcap_consent_log` (never updated, except the anonymisation
 * on privacy erasure and retention); the current state of a ticket's consent is the action of its
 * latest log row. Each record names the exact consent text shown (`wpcap_consent_texts`: label +
 * purpose, version = SHA-256 of both), the locale, the time, the source (checkout, woocommerce,
 * box_office, api, portal, ticket_page, admin, …) and a pseudonymous person reference (keyed hash of
 * the e-mail address). The IP address is only kept as keyed hash for the buyer's own checkout, never in
 * clear.
 *
 * Grants collected in a checkout travel with the attendee data of the order (`consent` entry, see
 * annotate()) and are recorded when the tickets are issued, with the time of the checkout. Hooks
 * `wpcap_consent_granted` / `wpcap_consent_withdrawn` fire after the data is committed.
 *
 * One consent model (N03, decision E-17 of 25.11.2026): this log is the only store of consents of
 * participant fields, for both field kinds:
 * - checkbox fields with `consent=1` (label + purpose, version = SHA-256 of both), and
 * - fields of type `consent` (RECORD_TYPE: own consent text + version label; text version = SHA-256 of
 *   version label and text; label, text and version label are kept in `wpcap_consent_texts`).
 * E-mail addresses are only kept as keyed hash, rows are only appended (withdrawals, holder changes and
 * erasures append a `withdrawn` row), erasure and retention anonymise instead of deleting. The former
 * store of the second kind (`wpcap_consents`, Sales\Consents) is migrated by migrate_legacy_records()
 * (schema 3.18.9); Sales\Consents keeps its public methods as wrappers over this log (legacy record
 * shape, see records_from_rows()). A holder change ends every consent bound to the ticket
 * (end_for_ticket()); grants and withdrawals of both kinds fire wpcap_consent_granted /
 * wpcap_consent_withdrawn (webhooks consent.*, connector events consent_*).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Consents {
	const GRANTED = 'granted';
	const WITHDRAWN = 'withdrawn';
	/** Sources a consent record can name (unknown channel sources are kept as sanitized key). */
	const SOURCES = array( 'checkout', 'woocommerce', 'box_office', 'api', 'portal', 'ticket_page', 'admin', 'exchange', 'transfer', 'holder_change', 'privacy_erasure', 'attendee_link' );
	/** Field type with own consent text and version label (formerly stored by Sales\Consents; logged here since E-17). */
	const RECORD_TYPE = 'consent';
	/** Columns of a consent field row (both kinds). */
	const FIELD_COLUMNS = 'field_id,ticket_type_id,field_key,label,purpose,required,status,field_type,consent_text,consent_version';
	/** Batch size of the legacy migration, the erasure and the retention. */
	const BATCH = 500;

	/** Log IDs of checkout grants recorded inside the issuance transaction; hooks fire after commit. */
	private static $pending = array();

	public static function register() {
		add_action( 'wpcap_admin_order_detail', array( __CLASS__, 'render_admin_section' ), 20, 2 );
	}

	/** Schema 3.9.5 present (older schema during a deferred upgrade: feature off). Only true is cached. */
	public static function ready() {
		static $ready = array();
		global $wpdb;
		$key = (string) $wpdb->prefix;
		if ( empty( $ready[ $key ] ) ) {
			$ready[ $key ] = null !== $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->prefix}wpcap_participant_fields LIKE 'consent'" ) && null !== $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->prefix}wpcap_consent_log LIKE 'log_id'" );
		}
		return $ready[ $key ];
	}

	/**
	 * Schema 3.18.9 present: consent texts keep the text and version label of fields of type consent,
	 * so that kind is logged here (during a deferred upgrade it is still written to `wpcap_consents`
	 * and moved over by the upgrade). Only true is cached.
	 */
	public static function unified_ready() {
		static $ready = array();
		global $wpdb;
		$key = (string) $wpdb->prefix;
		if ( empty( $ready[ $key ] ) ) {
			$ready[ $key ] = self::ready() && null !== $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->prefix}wpcap_consent_texts LIKE 'body'" );
		}
		return $ready[ $key ];
	}

	/* ------------------------------------------------------------------ Texts and fields */

	/** Version of a consent text: SHA-256 of the exact label and purpose shown. */
	public static function text_version( $label, $purpose ) {
		return hash( 'sha256', (string) $label . "\n" . (string) $purpose );
	}

	/** Version of the text of a field of type consent: SHA-256 of version label and consent text (as Sales\Consents::text_hash()). */
	public static function record_text_version( $text, $version_label ) {
		return hash( 'sha256', (string) $version_label . "\n" . (string) $text );
	}

	/** Whether a field row is of type consent (own text and version label). */
	public static function is_record_field( $field ) {
		return self::RECORD_TYPE === (string) ( $field->field_type ?? '' );
	}

	/**
	 * Text row (text_id, text_version) of the field's current text; a changed text creates a new
	 * version, an unchanged one reuses the existing row. Checkbox consents: label and purpose; fields of
	 * type consent: label, consent text and version label.
	 *
	 * @param object $field Participant field row (field_id, label, purpose[, field_type, consent_text, consent_version]).
	 * @return array{text_id:int,text_version:string}
	 */
	public static function ensure_text( $field ) {
		if ( self::is_record_field( $field ) ) {
			$text = (string) ( $field->consent_text ?? '' );
			$label = (string) ( $field->consent_version ?? '' );
			return self::ensure_text_row( (int) $field->field_id, self::record_text_version( $text, $label ), (string) $field->label, '', $text, $label );
		}
		return self::ensure_text_row( (int) $field->field_id, self::text_version( $field->label, $field->purpose ), (string) $field->label, (string) $field->purpose );
	}

	/**
	 * Text row of one version (created on first use, reused afterwards).
	 *
	 * @return array{text_id:int,text_version:string}
	 */
	private static function ensure_text_row( $field_id, $version, $label, $purpose, $body = '', $version_label = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'wpcap_consent_texts';
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT text_id FROM %i WHERE field_id=%d AND text_version=%s', $table, (int) $field_id, $version ) );
		if ( ! $id ) {
			if ( self::unified_ready() ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (field_id,text_version,label,purpose,body,version_label,created_at) VALUES (%d,%s,%s,%s,%s,%s,%s)', $table, (int) $field_id, $version, mb_substr( (string) $label, 0, 190 ), mb_substr( (string) $purpose, 0, 190 ), (string) $body, mb_substr( (string) $version_label, 0, 32 ), Clock::mysql() ) );
			} else {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (field_id,text_version,label,purpose,created_at) VALUES (%d,%s,%s,%s,%s)', $table, (int) $field_id, $version, mb_substr( (string) $label, 0, 190 ), mb_substr( (string) $purpose, 0, 190 ), Clock::mysql() ) );
			}
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT text_id FROM %i WHERE field_id=%d AND text_version=%s', $table, (int) $field_id, $version ) );
		}
		return array( 'text_id' => $id, 'text_version' => $version );
	}

	/**
	 * Consent field rows by field_id (any status) for the given IDs.
	 *
	 * @param bool $records Include fields of type consent (logged since schema 3.18.9); the checkout
	 *                      annotation (annotate()) only handles checkbox consents.
	 */
	private static function fields_by_id( array $field_ids, $records = false ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $field_ids ) ) ) );
		if ( ! $ids || ! self::ready() ) { return array(); }
		$kinds = $records && self::unified_ready() ? "(consent=1 OR field_type='consent')" : "consent=1 AND field_type<>'consent'";
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT ' . self::FIELD_COLUMNS . " FROM {$wpdb->prefix}wpcap_participant_fields WHERE $kinds AND field_id IN (" . implode( ',', $ids ) . ')' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list, column list and kind condition are literals.
			$out[ (int) $row->field_id ] = $row;
		}
		return $out;
	}

	/** Active checkbox consent fields of a ticket type (self-service cards; fields of type consent: record_fields_for_type()). */
	public static function fields_for_type( $ticket_type_id ) {
		global $wpdb;
		if ( ! self::ready() ) { return array(); }
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT field_id,ticket_type_id,field_key,label,purpose,required,status,field_type FROM {$wpdb->prefix}wpcap_participant_fields WHERE ticket_type_id=%d AND consent=1 AND field_type<>%s AND status='active' ORDER BY position,field_id", absint( $ticket_type_id ), self::RECORD_TYPE ) );
	}

	/** Active fields of type consent of a ticket type (field_id => row). */
	public static function record_fields_for_type( $ticket_type_id ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::FIELD_COLUMNS . " FROM {$wpdb->prefix}wpcap_participant_fields WHERE ticket_type_id=%d AND field_type=%s AND status='active' ORDER BY position,field_id", absint( $ticket_type_id ), self::RECORD_TYPE ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- column list from a constant.
			$out[ (int) $row->field_id ] = $row;
		}
		return $out;
	}

	/** Whether consents were recorded for a field (log, or not yet migrated records of `wpcap_consents`). */
	public static function field_has_records( $field_id ) {
		global $wpdb;
		$field_id = absint( $field_id );
		if ( self::ready() && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE field_id=%d', $wpdb->prefix . 'wpcap_consent_log', $field_id ) ) ) { return true; }
		return Privacy::has_table( 'wpcap_consents' ) && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE field_id=%d', $wpdb->prefix . 'wpcap_consents', $field_id ) ) > 0;
	}

	/** Source label stored with a record: channel sources of Orders::create() mapped to consent sources. */
	public static function source_for_channel( $channel ) {
		$channel = sanitize_key( (string) $channel );
		$map = array( '' => 'checkout', 'native' => 'checkout', 'pos' => 'box_office', 'partner' => 'api' );
		$source = $map[ $channel ] ?? $channel;
		return '' !== $source ? substr( $source, 0, 24 ) : 'checkout';
	}

	/** Keyed hash of an e-mail address (pseudonymous person reference; '' for none/placeholders). */
	public static function subject_hash( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || ! is_email( $email ) || Privacy::is_placeholder_email( $email ) ) { return ''; }
		return hash_hmac( 'sha256', $email, 'wpcap-consent|' . wp_salt( 'auth' ) );
	}

	/** Keyed hash of the client IP (same approach as the checkout rate limit, own key); never the IP itself. */
	public static function ip_hash( $ip ) {
		$ip = trim( (string) $ip );
		return '' === $ip ? '' : hash_hmac( 'sha256', $ip, 'wpcap-consent-ip|' . wp_salt( 'nonce' ) );
	}

	/* ------------------------------------------------------------------ Checkout */

	/**
	 * Adds the consent proof to validated attendee entries (Orders::validate_attendees() output):
	 * for every ticked consent field the text version shown, plus time, source, locale and IP hash.
	 * Stored with the order's attendee data and recorded at issuance (record_checkout()).
	 */
	public static function annotate( array $attendees, $source, $locale, $ip_hash = '' ) {
		$ids = array();
		foreach ( $attendees as $attendee ) { $ids = array_merge( $ids, array_keys( (array) ( $attendee['answers'] ?? array() ) ) ); }
		$fields = self::fields_by_id( $ids );
		if ( ! $fields ) { return $attendees; }
		$now = Clock::mysql();
		foreach ( $attendees as $index => $attendee ) {
			$texts = array();
			foreach ( (array) ( $attendee['answers'] ?? array() ) as $field_id => $value ) {
				if ( isset( $fields[ (int) $field_id ] ) && '1' === (string) $value ) {
					$texts[ (int) $field_id ] = self::ensure_text( $fields[ (int) $field_id ] )['text_id'];
				}
			}
			if ( $texts ) {
				$attendees[ $index ]['consent'] = array( 'at' => $now, 'source' => self::source_for_channel( $source ), 'locale' => substr( (string) $locale, 0, 20 ), 'ip' => (string) $ip_hash, 'user' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0, 'texts' => $texts );
			}
		}
		return $attendees;
	}

	/**
	 * Records the checkout grants of one issued ticket (inside the issuance transaction: plain
	 * inserts only, hooks are queued for flush_pending()).
	 */
	public static function record_checkout( $ticket_id, $order, array $attendee ) {
		global $wpdb;
		$proof = is_array( $attendee['consent'] ?? null ) ? $attendee['consent'] : array();
		$texts = is_array( $proof['texts'] ?? null ) ? $proof['texts'] : array();
		if ( ! $texts ) { return; }
		$fields = self::fields_by_id( array_keys( $texts ) );
		$email = is_email( (string) ( $attendee['email'] ?? '' ) ) ? (string) $attendee['email'] : (string) $order->customer_email;
		foreach ( $texts as $field_id => $text_id ) {
			$field = $fields[ (int) $field_id ] ?? null;
			if ( ! $field ) { continue; }
			$version = (string) $wpdb->get_var( $wpdb->prepare( "SELECT text_version FROM {$wpdb->prefix}wpcap_consent_texts WHERE text_id=%d", absint( $text_id ) ) );
			$log_id = self::insert( array(
				'ticket_id' => (int) $ticket_id,
				'order_id' => (int) $order->order_id,
				'field_id' => (int) $field->field_id,
				'field_key' => (string) $field->field_key,
				'text_id' => absint( $text_id ),
				'text_version' => $version,
				'action' => self::GRANTED,
				'source' => sanitize_key( (string) ( $proof['source'] ?? 'checkout' ) ),
				'locale' => (string) ( $proof['locale'] ?? '' ),
				'subject_hash' => self::subject_hash( $email ),
				'ip_hash' => (string) ( $proof['ip'] ?? '' ),
				'actor_user_id' => absint( $proof['user'] ?? 0 ),
				'created_at' => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $proof['at'] ?? '' ) ) ? (string) $proof['at'] : Clock::mysql(),
			) );
			if ( $log_id ) { self::$pending[] = $log_id; }
		}
	}

	/**
	 * Records a grant of a field of type consent given with the ticket (checkout, box office: answer "1"
	 * when the ticket is issued, at the time of the order). Plain insert (inside the issuance
	 * transaction); unless $queue is false the hook fires with flush_pending(). An already granted
	 * consent is kept (returns its grant log ID).
	 *
	 * @param object $field Field row of type consent (field_id, field_key, label, consent_text, consent_version).
	 * @return int Log ID of the grant (0 on failure).
	 */
	public static function record_grant( $ticket_id, $order_id, $field, $email, $source, $granted_at, $queue = true ) {
		$current = self::states( array( $ticket_id ) )[ absint( $ticket_id ) ][ (int) $field->field_id ] ?? null;
		if ( $current && self::GRANTED === $current->action ) { return (int) $current->log_id; }
		$text = self::ensure_text( $field );
		$log_id = self::insert( array(
			'ticket_id' => absint( $ticket_id ),
			'order_id' => absint( $order_id ),
			'field_id' => (int) $field->field_id,
			'field_key' => (string) ( $field->field_key ?? '' ),
			'text_id' => (int) $text['text_id'],
			'text_version' => (string) $text['text_version'],
			'action' => self::GRANTED,
			'source' => (string) $source,
			'subject_hash' => self::subject_hash( $email ),
			'actor_user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'created_at' => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $granted_at ) ? (string) $granted_at : Clock::mysql(),
		) );
		if ( $log_id && $queue ) { self::$pending[] = $log_id; }
		return $log_id;
	}

	/** Forgets queued grants of an issuance that was rolled back (their log rows do not exist). */
	public static function discard_pending() {
		self::$pending = array();
	}

	/** Fires the hooks of checkout grants of an order once its issuance is committed. */
	public static function flush_pending( $order_id ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'absint', self::$pending ) ) );
		self::$pending = array();
		if ( ! $ids ) { return; }
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_consent_log WHERE order_id=%d AND log_id IN (" . implode( ',', $ids ) . ') ORDER BY log_id', absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		foreach ( (array) $rows as $row ) { self::fire( $row ); }
	}

	/* ------------------------------------------------------------------ Log */

	/** Appends a log row; returns the log ID (0 on failure). */
	private static function insert( array $row ) {
		global $wpdb;
		$row = array_merge( array( 'order_id' => 0, 'text_id' => 0, 'text_version' => '', 'locale' => '', 'subject_hash' => '', 'ip_hash' => '', 'actor_user_id' => 0, 'note' => '', 'created_at' => Clock::mysql() ), $row );
		$row['source'] = substr( sanitize_key( (string) $row['source'] ), 0, 24 );
		$row['locale'] = substr( (string) $row['locale'], 0, 20 );
		$row['field_key'] = substr( (string) $row['field_key'], 0, 64 );
		$row['note'] = mb_substr( (string) $row['note'], 0, 190 );
		$ok = $wpdb->insert( $wpdb->prefix . 'wpcap_consent_log', $row );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * SELECT part of the text details of a log row `l` joined with `ct` (texts) and `f` (fields): label,
	 * purpose (fields of type consent: their consent text), version_label, field_type.
	 */
	private static function text_columns() {
		$body = self::unified_ready() ? 'ct.body' : "''";
		$label = self::unified_ready() ? "COALESCE(ct.version_label,'')" : "''";
		return "COALESCE(ct.label,f.label,l.field_key) AS label,COALESCE(NULLIF($body,''),ct.purpose,f.purpose,'') AS purpose,$label AS version_label,COALESCE(f.field_type,'') AS field_type";
	}

	/** Log rows of the tickets, oldest first, with field and text details. */
	public static function history( array $ticket_ids ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ticket_ids ) ) ) );
		if ( ! $ids || ! self::ready() ) { return array(); }
		return (array) $wpdb->get_results( 'SELECT l.*,' . self::text_columns() . " FROM {$p}wpcap_consent_log l LEFT JOIN {$p}wpcap_consent_texts ct ON ct.text_id=l.text_id LEFT JOIN {$p}wpcap_participant_fields f ON f.field_id=l.field_id WHERE l.ticket_id IN (" . implode( ',', $ids ) . ') ORDER BY l.log_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list, literal columns.
	}

	/**
	 * Current state per ticket and field, derived from the log: latest row wins.
	 *
	 * @return array<int,array<int,object>> ticket_id => field_id => latest log row.
	 */
	public static function states( array $ticket_ids ) {
		$out = array();
		foreach ( self::history( $ticket_ids ) as $row ) { $out[ (int) $row->ticket_id ][ (int) $row->field_id ] = $row; }
		return $out;
	}

	/** Whether the ticket's consent for the field is currently granted. */
	public static function is_granted( $ticket_id, $field_id ) {
		$state = self::states( array( $ticket_id ) )[ (int) $ticket_id ][ (int) $field_id ] ?? null;
		return $state && self::GRANTED === $state->action;
	}

	/**
	 * Log rows as consent records (the shape of the former `wpcap_consents` rows, Sales\Consents): one
	 * record per grant, closed by the next withdrawal of the same ticket and field. consent_id is the
	 * log ID of the grant; the e-mail address is not stored (subject_email ''; subject_hash instead).
	 *
	 * @param object[] $rows Log rows with text details (history()), oldest first.
	 * @return object[]
	 */
	public static function records_from_rows( array $rows ) {
		$records = array();
		$open = array();
		foreach ( $rows as $row ) {
			$key = (int) $row->ticket_id . ':' . (int) $row->field_id;
			if ( self::GRANTED === $row->action ) {
				$records[ (int) $row->log_id ] = (object) array(
					'consent_id' => (int) $row->log_id,
					'ticket_id' => (int) $row->ticket_id,
					'order_id' => (int) $row->order_id,
					'field_id' => (int) $row->field_id,
					'field_key' => (string) $row->field_key,
					'subject_email' => '',
					'subject_hash' => (string) $row->subject_hash,
					'consent_label' => (string) ( $row->label ?? '' ),
					'consent_text' => (string) ( $row->purpose ?? '' ),
					'text_version' => '' !== (string) ( $row->version_label ?? '' ) ? (string) $row->version_label : (string) $row->text_version,
					'text_hash' => (string) $row->text_version,
					'source' => (string) $row->source,
					'granted_at' => (string) $row->created_at,
					'withdrawn_at' => null,
					'withdrawn_source' => '',
				);
				$open[ $key ] = (int) $row->log_id;
			} elseif ( isset( $open[ $key ] ) ) {
				$records[ $open[ $key ] ]->withdrawn_at = (string) $row->created_at;
				$records[ $open[ $key ] ]->withdrawn_source = (string) $row->source;
				unset( $open[ $key ] );
			}
		}
		return array_values( $records );
	}

	/**
	 * Consent records of an order (records_from_rows()).
	 *
	 * @param bool $records_only Only fields of type consent (the former Sales\Consents records).
	 * @return object[]
	 */
	public static function records_for_order( $order_id, $records_only = true ) {
		global $wpdb;
		$p = $wpdb->prefix;
		if ( ! self::ready() ) { return array(); }
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.*,' . self::text_columns() . " FROM {$p}wpcap_consent_log l LEFT JOIN {$p}wpcap_consent_texts ct ON ct.text_id=l.text_id LEFT JOIN {$p}wpcap_participant_fields f ON f.field_id=l.field_id WHERE l.order_id=%d AND l.ticket_id>0 ORDER BY l.log_id", absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- literal columns.
		if ( $records_only ) { $rows = array_values( array_filter( $rows, static function ( $r ) { return self::RECORD_TYPE === (string) $r->field_type; } ) ); }
		return self::records_from_rows( $rows );
	}

	/** One consent record by the log ID of its grant (records_from_rows()), or null. */
	public static function record( $log_id ) {
		global $wpdb;
		if ( ! self::ready() ) { return null; }
		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT ticket_id,field_id FROM {$wpdb->prefix}wpcap_consent_log WHERE log_id=%d AND action=%s AND ticket_id>0", absint( $log_id ), self::GRANTED ) );
		if ( ! $grant ) { return null; }
		$rows = array_values( array_filter( self::history( array( (int) $grant->ticket_id ) ), static function ( $r ) use ( $grant ) { return (int) $r->field_id === (int) $grant->field_id; } ) );
		foreach ( self::records_from_rows( $rows ) as $record ) {
			if ( (int) $record->consent_id === absint( $log_id ) ) { return $record; }
		}
		return null;
	}

	/** Ticket row with order and the current holder's e-mail. */
	private static function ticket( $ticket_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		return $wpdb->get_row( $wpdb->prepare( "SELECT t.ticket_id,t.public_id,t.order_id,t.ticket_type_id,t.status,t.attendee_email,ta.attendee_email AS assigned_email,o.customer_email,o.locale FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_orders o ON o.order_id=t.order_id LEFT JOIN {$p}wpcap_ticket_assignments ta ON ta.ticket_id=t.ticket_id WHERE t.ticket_id=%d", absint( $ticket_id ) ) );
	}

	/** E-mail of the person the ticket's consents belong to (attendee, else buyer). */
	private static function holder_email( $ticket ) {
		foreach ( array( $ticket->assigned_email ?? '', $ticket->attendee_email ?? '', $ticket->customer_email ?? '' ) as $email ) {
			if ( '' !== (string) $email ) { return (string) $email; }
		}
		return '';
	}

	/**
	 * Grants a consent for a ticket (self-service re-grant; fields of type consent: the holder through
	 * the consent link or the order portal). Appends a log row unless already granted.
	 *
	 * @param array $ctx locale, ip_hash, note.
	 * @return array|\WP_Error Log row as array.
	 */
	public static function grant( $ticket_id, $field_id, $source, array $ctx = array() ) {
		$ticket = self::ticket( $ticket_id );
		$field = self::fields_by_id( array( $field_id ), true )[ absint( $field_id ) ] ?? null;
		if ( ! $ticket || ! $field || (int) $field->ticket_type_id !== (int) $ticket->ticket_type_id ) {
			return new \WP_Error( 'wpcap_consent_invalid', __( 'Diese Einwilligung gibt es für dieses Ticket nicht.', 'pass-captain' ), array( 'status' => 404 ) );
		}
		if ( 'active' !== $field->status || ! in_array( $ticket->status, array( 'valid', 'checked_in' ), true ) ) {
			return new \WP_Error( 'wpcap_consent_closed', __( 'Diese Einwilligung kann für dieses Ticket nicht mehr erteilt werden.', 'pass-captain' ), array( 'status' => 409 ) );
		}
		return self::append( $ticket, $field, self::GRANTED, $source, $ctx );
	}

	/**
	 * Withdraws a consent (self-service, admin, transfer, holder change, erasure). Appends a log row if
	 * it is currently granted and removes the ticked answer.
	 *
	 * @param array $ctx locale, ip_hash, note.
	 * @return array|\WP_Error Log row as array.
	 */
	public static function withdraw( $ticket_id, $field_id, $source, array $ctx = array() ) {
		$ticket = self::ticket( $ticket_id );
		$field = self::fields_by_id( array( $field_id ), true )[ absint( $field_id ) ] ?? null;
		if ( ! $ticket || ! $field || (int) $field->ticket_type_id !== (int) $ticket->ticket_type_id ) {
			return new \WP_Error( 'wpcap_consent_invalid', __( 'Diese Einwilligung gibt es für dieses Ticket nicht.', 'pass-captain' ), array( 'status' => 404 ) );
		}
		return self::append( $ticket, $field, self::WITHDRAWN, $source, $ctx );
	}

	/** Appends a state change if it changes the state (atomic check in the INSERT … SELECT). */
	private static function append( $ticket, $field, $action, $source, array $ctx ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$text = self::ensure_text( $field );
		$subject = self::subject_hash( self::holder_email( $ticket ) );
		if ( self::WITHDRAWN === $action ) {
			// A withdrawal refers to the grant: its text version and its person (after a transfer the
			// ticket already names the new holder).
			$current = self::states( array( (int) $ticket->ticket_id ) )[ (int) $ticket->ticket_id ][ (int) $field->field_id ] ?? null;
			if ( $current && self::GRANTED === $current->action ) {
				$text = array( 'text_id' => (int) $current->text_id, 'text_version' => (string) $current->text_version );
				$subject = (string) $current->subject_hash;
			}
		}
		$now = Clock::mysql();
		$condition = self::GRANTED === $action ? "COALESCE(( SELECT x.action FROM {$p}wpcap_consent_log x WHERE x.ticket_id=%d AND x.field_id=%d ORDER BY x.log_id DESC LIMIT 1 ),'')<>'granted'" : "( SELECT x.action FROM {$p}wpcap_consent_log x WHERE x.ticket_id=%d AND x.field_id=%d ORDER BY x.log_id DESC LIMIT 1 )='granted'";
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$p}wpcap_consent_log (ticket_id,order_id,field_id,field_key,text_id,text_version,action,source,locale,subject_hash,ip_hash,actor_user_id,note,created_at) SELECT %d,%d,%d,%s,%d,%s,%s,%s,%s,%s,%s,%d,%s,%s FROM DUAL WHERE $condition", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- static condition.
			(int) $ticket->ticket_id, (int) $ticket->order_id, (int) $field->field_id, (string) $field->field_key, (int) $text['text_id'], (string) $text['text_version'], $action,
			substr( sanitize_key( (string) $source ), 0, 24 ), substr( (string) ( $ctx['locale'] ?? $ticket->locale ), 0, 20 ),
			$subject, (string) ( $ctx['ip_hash'] ?? '' ), function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			mb_substr( sanitize_text_field( (string) ( $ctx['note'] ?? '' ) ), 0, 190 ), $now,
			(int) $ticket->ticket_id, (int) $field->field_id
		) );
		if ( 1 !== (int) $inserted ) {
			return self::GRANTED === $action
				? new \WP_Error( 'wpcap_consent_unchanged', __( 'Diese Einwilligung ist bereits erteilt.', 'pass-captain' ), array( 'status' => 409 ) )
				: new \WP_Error( 'wpcap_consent_unchanged', __( 'Diese Einwilligung ist nicht erteilt und kann daher nicht widerrufen werden.', 'pass-captain' ), array( 'status' => 409 ) );
		}
		$log_id = (int) $wpdb->insert_id;
		// The answer mirrors the state, so attendee lists and exports show the current consent.
		if ( self::GRANTED === $action ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$p}wpcap_participant_answers (ticket_id,field_id,answer,created_at,updated_at) VALUES (%d,%d,'1',%s,%s) ON DUPLICATE KEY UPDATE answer='1',updated_at=VALUES(updated_at)", (int) $ticket->ticket_id, (int) $field->field_id, $now, $now ) );
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_participant_answers WHERE ticket_id=%d AND field_id=%d", (int) $ticket->ticket_id, (int) $field->field_id ) );
		}
		Audit::record( self::GRANTED === $action ? 'consent_granted' : 'consent_withdrawn', 'ticket', (int) $ticket->ticket_id, array( 'order_id' => (int) $ticket->order_id, 'field_key' => (string) $field->field_key, 'source' => sanitize_key( (string) $source ), 'log_id' => $log_id ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_consent_log WHERE log_id=%d", $log_id ) );
		self::fire( $row, array_key_exists( 'email', $ctx ) ? $ctx['email'] : false );
		return (array) $row;
	}

	/**
	 * Ends every granted consent of a ticket, of both field kinds (transfer, holder change, erasure;
	 * decision E-17: a holder change ends all consents bound to the ticket). Appends a withdrawal per
	 * consent; returns the count.
	 *
	 * @param string|null|false $previous_email E-mail of the person whose consents end, for the hook
	 *                                          (false: the ticket's current holder; null: none).
	 */
	public static function end_for_ticket( $ticket_id, $source, $previous_email = false ) {
		$count = 0;
		$ctx = false === $previous_email ? array() : array( 'email' => null === $previous_email ? null : Privacy::public_email( $previous_email ) );
		foreach ( self::states( array( $ticket_id ) )[ absint( $ticket_id ) ] ?? array() as $field_id => $row ) {
			if ( self::GRANTED === $row->action && ! is_wp_error( self::withdraw( $ticket_id, $field_id, $source, $ctx ) ) ) { ++$count; }
		}
		return $count;
	}

	/** E-mail of the ticket's current holder (attendee, else buyer); '' if unknown. */
	public static function holder_email_of( $ticket_id ) {
		$ticket = self::ticket( $ticket_id );
		return $ticket ? self::holder_email( $ticket ) : '';
	}

	/**
	 * Carries the granted consents of an exchanged ticket over to its replacement (same field key on
	 * the target type, both field kinds). Plain inserts: runs inside the exchange transaction; no hooks
	 * (no new consent).
	 */
	public static function carry_over( $old_ticket_id, $new_ticket_id, $target_type_id ) {
		$targets = array();
		foreach ( self::fields_for_type( $target_type_id ) as $field ) { $targets[ $field->field_key ] = $field; }
		if ( self::unified_ready() ) {
			foreach ( self::record_fields_for_type( $target_type_id ) as $field ) { $targets[ $field->field_key ] = $field; }
		}
		$new = self::ticket( $new_ticket_id );
		if ( ! $targets || ! $new ) { return 0; }
		$count = 0;
		foreach ( self::states( array( $old_ticket_id ) )[ absint( $old_ticket_id ) ] ?? array() as $row ) {
			$target = $targets[ $row->field_key ] ?? null;
			// Only into a field of the same kind (a checkbox consent never becomes a consent record and vice versa).
			if ( self::GRANTED !== $row->action || ! $target || self::is_record_field( $target ) !== ( self::RECORD_TYPE === (string) $row->field_type ) ) { continue; }
			$count += self::insert( array( 'ticket_id' => (int) $new_ticket_id, 'order_id' => (int) $new->order_id, 'field_id' => (int) $target->field_id, 'field_key' => (string) $row->field_key, 'text_id' => (int) $row->text_id, 'text_version' => (string) $row->text_version, 'action' => self::GRANTED, 'source' => 'exchange', 'locale' => (string) $row->locale, 'subject_hash' => (string) $row->subject_hash, 'note' => 'log:' . (int) $row->log_id ) ) ? 1 : 0;
		}
		return $count;
	}

	/**
	 * Fires wpcap_consent_granted / wpcap_consent_withdrawn for a log row: ( array $record, object
	 * $consent ). $consent is the consent record (records_from_rows() shape, deprecated second argument
	 * for listeners of the former Sales\Consents signature; subject_email = the record's e-mail).
	 *
	 * @param string|null|false $email E-mail for the record (false: the ticket's current holder).
	 */
	private static function fire( $row, $email = false ) {
		global $wpdb;
		if ( ! $row ) { return; }
		$ticket = self::ticket( (int) $row->ticket_id );
		$text = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE text_id=%d', $wpdb->prefix . 'wpcap_consent_texts', (int) $row->text_id ) );
		$field_type = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT field_type FROM %i WHERE field_id=%d', $wpdb->prefix . 'wpcap_participant_fields', (int) $row->field_id ) );
		$record = array(
			'log_id' => (int) $row->log_id,
			'ticket_id' => (int) $row->ticket_id,
			'ticket_public_id' => $ticket ? (string) $ticket->public_id : '',
			'order_id' => (int) $row->order_id,
			'field_id' => (int) $row->field_id,
			'field_key' => (string) $row->field_key,
			'field_type' => self::RECORD_TYPE === $field_type ? self::RECORD_TYPE : 'checkbox',
			'text_version' => (string) $row->text_version,
			'version_label' => (string) ( $text->version_label ?? '' ),
			'source' => (string) $row->source,
			'locale' => (string) $row->locale,
			'created_at' => (string) $row->created_at,
			'email' => false !== $email ? $email : ( $ticket ? Privacy::public_email( self::holder_email( $ticket ) ) : null ),
		);
		$detail = (object) ( (array) $row + array(
			'label' => (string) ( $text->label ?? $row->field_key ),
			'purpose' => '' !== (string) ( $text->body ?? '' ) ? (string) $text->body : (string) ( $text->purpose ?? '' ),
			'version_label' => (string) ( $text->version_label ?? '' ),
			'field_type' => $field_type,
		) );
		if ( self::GRANTED === $row->action ) {
			$consent = self::records_from_rows( array( $detail ) )[0];
		} else {
			// The record of the grant this withdrawal closes (the latest grant of the ticket and field before it).
			$grant = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id=%d AND field_id=%d AND action=%s AND log_id<%d ORDER BY log_id DESC LIMIT 1', $wpdb->prefix . 'wpcap_consent_log', (int) $row->ticket_id, (int) $row->field_id, self::GRANTED, (int) $row->log_id ) );
			$grant_detail = $grant ? (object) ( (array) $grant + array_diff_key( (array) $detail, (array) $row ) ) : $detail;
			$consent = $grant ? self::records_from_rows( array( $grant_detail, $detail ) )[0] : (object) array( 'consent_id' => 0 );
		}
		$consent->subject_email = is_string( $record['email'] ) ? $record['email'] : '';
		if ( self::GRANTED === $row->action ) {
			/** A consent was granted (after commit). $record: see docs/HOOKS.md. */
			do_action( 'wpcap_consent_granted', $record, $consent );
		} else {
			/** A consent was withdrawn or ended (after commit). $record: see docs/HOOKS.md. */
			do_action( 'wpcap_consent_withdrawn', $record, $consent );
		}
	}

	/* ------------------------------------------------------------------ Privacy */

	/**
	 * Privacy export rows of one ticket's consent history ([] without records).
	 *
	 * @param string      $exclude_subject Leave out the records of this person (A651: the current holder of a passed-on ticket).
	 * @param string|null $records_of      Fields of type consent: only the records of this person (Art. 15(4)
	 *                                     GDPR: a buyer's export does not contain the attendee's consent declarations).
	 */
	public static function export_value( $ticket_id, $exclude_subject = '', $records_of = null ) {
		$items = array();
		$exclude = '' === (string) $exclude_subject ? '' : self::subject_hash( $exclude_subject );
		$own = null === $records_of ? null : self::subject_hash( (string) $records_of );
		foreach ( self::history( array( $ticket_id ) ) as $row ) {
			if ( '' !== $exclude && hash_equals( $exclude, (string) ( $row->subject_hash ?? '' ) ) ) { continue; }
			if ( null !== $own && self::RECORD_TYPE === (string) $row->field_type && ( '' === $own || ! hash_equals( $own, (string) $row->subject_hash ) ) ) { continue; }
			$item = array( 'field' => (string) $row->field_key, 'text' => (string) $row->label, 'purpose' => (string) $row->purpose, 'text_version' => (string) $row->text_version, 'action' => (string) $row->action, 'source' => (string) $row->source, 'locale' => (string) $row->locale, 'time_utc' => (string) $row->created_at );
			if ( '' !== (string) $row->version_label ) { $item['version'] = (string) $row->version_label; }
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Privacy erasure: ends granted consents and removes the person reference (e-mail hash, IP hash,
	 * note) from all records of the tickets. The minimal proof (field, text version, action, source,
	 * time) stays; see docs/BETREIBERPFLICHTEN.md.
	 *
	 * @param string|null $subject_email The person whose data is erased. Given: records of fields of type
	 *                                   consent that name another person stay untouched (a buyer's erasure
	 *                                   does not end or anonymise the attendee's own declaration; it is
	 *                                   anonymised with that person's request or by the retention).
	 */
	public static function anonymize_tickets( array $ticket_ids, $subject_email = null ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ticket_ids ) ) ) );
		if ( ! $ids || ! self::ready() ) { return 0; }
		$own = null === $subject_email ? null : self::subject_hash( (string) $subject_email );
		foreach ( $ids as $id ) {
			foreach ( self::states( array( $id ) )[ $id ] ?? array() as $field_id => $row ) {
				if ( self::GRANTED !== $row->action || self::foreign_record( $row, $own ) ) { continue; }
				self::withdraw( $id, $field_id, 'privacy_erasure', array( 'email' => null ) );
			}
		}
		$keep = '';
		if ( null !== $own ) {
			$keep = $wpdb->prepare( " AND NOT (subject_hash<>'' AND subject_hash<>%s AND field_id IN (SELECT field_id FROM %i WHERE field_type=%s))", $own, $wpdb->prefix . 'wpcap_participant_fields', self::RECORD_TYPE );
		}
		return (int) $wpdb->query( "UPDATE {$wpdb->prefix}wpcap_consent_log SET subject_hash='',ip_hash='',note='' WHERE ticket_id IN (" . implode( ',', $ids ) . ") AND (subject_hash<>'' OR ip_hash<>'' OR note<>'')" . $keep ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer list, prepared condition.
	}

	/** Whether a log row is a record of a field of type consent naming another person than $own (null: no person given). */
	private static function foreign_record( $row, $own ) {
		return null !== $own && self::RECORD_TYPE === (string) $row->field_type && '' !== (string) $row->subject_hash && ( '' === $own || ! hash_equals( $own, (string) $row->subject_hash ) );
	}

	/**
	 * Consent records (records_from_rows()) of tickets whose person reference is the keyed hash of
	 * $email (privacy export by person, both field kinds).
	 *
	 * @return object[]
	 */
	public static function records_of_subject( $email ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$hash = self::subject_hash( $email );
		if ( '' === $hash || ! self::ready() ) { return array(); }
		$pairs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT ticket_id,field_id FROM {$p}wpcap_consent_log WHERE subject_hash=%s AND ticket_id>0", $hash ) );
		if ( ! $pairs ) { return array(); }
		$keys = array();
		foreach ( $pairs as $pair ) { $keys[ (int) $pair->ticket_id . ':' . (int) $pair->field_id ] = true; }
		$rows = array_values( array_filter( self::history( array_map( static function ( $x ) { return (int) $x->ticket_id; }, $pairs ) ), static function ( $r ) use ( $keys ) { return isset( $keys[ (int) $r->ticket_id . ':' . (int) $r->field_id ] ); } ) );
		return array_values( array_filter( self::records_from_rows( $rows ), static function ( $r ) use ( $hash ) { return hash_equals( $hash, (string) $r->subject_hash ); } ) );
	}

	/**
	 * Privacy erasure by person: ends the person's granted consents (withdrawal `privacy_erasure`) and
	 * removes the person reference from the person's log rows (both field kinds, ticket-bound rows;
	 * marketing consents: MarketingConsent::erase()). Batched; returns [anonymised rows, done].
	 *
	 * @return array{0:int,1:bool}
	 */
	public static function erase_subject( $email ) {
		global $wpdb;
		$hash = self::subject_hash( $email );
		if ( '' === $hash || ! self::ready() ) { return array( 0, true ); }
		$table = $wpdb->prefix . 'wpcap_consent_log';
		$tickets = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT ticket_id FROM %i WHERE subject_hash=%s AND ticket_id>0 LIMIT %d', $table, $hash, self::BATCH ) ) );
		foreach ( self::states( $tickets ) as $ticket_id => $fields ) {
			foreach ( $fields as $field_id => $row ) {
				if ( self::GRANTED === $row->action && hash_equals( $hash, (string) $row->subject_hash ) ) {
					self::withdraw( $ticket_id, $field_id, 'privacy_erasure', array( 'email' => null ) );
				}
			}
		}
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject_hash='',ip_hash='',note='' WHERE subject_hash=%s AND ticket_id>0 LIMIT %d", $table, $hash, self::BATCH ) );
		return array( $changed, $changed < self::BATCH );
	}

	/**
	 * Retention of fields of type consent (formerly deleted with the participant answers): after the end
	 * of the occurrence plus the field's retention days (or the global attendee retention) their log rows
	 * lose the person reference; the proof stays (E-17: anonymise instead of delete). Checkbox consents
	 * keep their log (docs/BETREIBERPFLICHTEN.md, section 5.3).
	 *
	 * @param int|null $now UNIX time (tests).
	 * @return int Anonymised rows.
	 */
	public static function anonymize_expired_records( $now = null ) {
		global $wpdb;
		$p = $wpdb->prefix;
		if ( ! self::ready() ) { return 0; }
		$now_sql = gmdate( 'Y-m-d H:i:s', is_numeric( $now ) ? (int) $now : Clock::now() );
		$global = Privacy\Retention::attendee_days(); // 0 = per-field periods.
		$default_days = (int) Privacy\Retention::default_attendee_days();
		$done = 0;
		for ( $round = 0; $round < 20; $round++ ) {
			// End of the occurrence: Occurrence::end_sql() (A606).
			$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT l.log_id FROM %i l INNER JOIN %i f ON f.field_id=l.field_id INNER JOIN %i t ON t.ticket_id=l.ticket_id INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE f.field_type=%s AND (l.subject_hash<>'' OR l.ip_hash<>'' OR l.note<>'') AND DATE_ADD(" . Occurrence::end_sql( 'o' ) . ', INTERVAL IF(%d>0, %d, COALESCE(f.retention_days, %d)) DAY)<%s LIMIT %d', $p . 'wpcap_consent_log', $p . 'wpcap_participant_fields', $p . 'wpcap_tickets', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', self::RECORD_TYPE, $global, $global, $default_days, $now_sql, self::BATCH ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Occurrence::end_sql() returns a static SQL expression (sanitized alias, integer duration).
			if ( ! $ids ) { break; }
			$done += (int) $wpdb->query( "UPDATE {$p}wpcap_consent_log SET subject_hash='',ip_hash='',note='' WHERE log_id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
			if ( count( $ids ) < self::BATCH ) { break; }
		}
		return $done;
	}

	/* ------------------------------------------------------------------ Migration (schema 3.18.9) */

	/**
	 * E-17: moves the records of fields of type consent from `wpcap_consents` (Sales\Consents, e-mail in
	 * clear, withdrawal kept on the record) into this log. Per record, in one transaction: the text
	 * (label, consent text, version label; text version = the record's text hash), a `granted` row with
	 * the grant time and source and, if withdrawn, a `withdrawn` row with the withdrawal time and source
	 * (`holder_changed` becomes `holder_change`); the e-mail becomes the keyed hash, then the record is
	 * deleted from `wpcap_consents`. Idempotent: a moved record no longer exists, a failed one is rolled
	 * back and tried again with the next upgrade.
	 *
	 * @return int Moved records.
	 */
	public static function migrate_legacy_records() {
		global $wpdb;
		if ( ! self::unified_ready() || ! Privacy::has_table( 'wpcap_consents' ) ) { return 0; }
		$p = $wpdb->prefix;
		$moved = 0;
		for ( $round = 0; $round < 10000; $round++ ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.*,COALESCE(f.field_key,'') AS field_key FROM %i c LEFT JOIN %i f ON f.field_id=c.field_id ORDER BY c.consent_id LIMIT %d", $p . 'wpcap_consents', $p . 'wpcap_participant_fields', self::BATCH ) );
			if ( ! $rows ) { break; }
			foreach ( $rows as $record ) {
				if ( ! self::migrate_legacy_record( $record ) ) { return $moved; } // Retried with the next upgrade.
				++$moved;
			}
			if ( count( $rows ) < self::BATCH ) { break; }
		}
		if ( $moved ) { Audit::record( 'consents_migrated', 'system', 0, array( 'records' => $moved ) ); }
		return $moved;
	}

	/** Moves one `wpcap_consents` record (migrate_legacy_records()); false when it was rolled back. */
	private static function migrate_legacy_record( $record ) {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$hash = '' !== (string) $record->text_hash ? (string) $record->text_hash : self::record_text_version( (string) $record->consent_text, (string) $record->text_version );
		$text = self::ensure_text_row( (int) $record->field_id, $hash, (string) $record->consent_label, '', (string) $record->consent_text, (string) $record->text_version );
		$base = array(
			'ticket_id' => (int) $record->ticket_id,
			'order_id' => (int) $record->order_id,
			'field_id' => (int) $record->field_id,
			'field_key' => (string) $record->field_key,
			'text_id' => (int) $text['text_id'],
			'text_version' => $hash,
			'subject_hash' => self::subject_hash( (string) $record->subject_email ),
			'note' => 'legacy:' . (int) $record->consent_id,
		);
		$ok = $text['text_id'] && self::insert( $base + array( 'action' => self::GRANTED, 'source' => '' !== (string) $record->source ? (string) $record->source : 'checkout', 'created_at' => (string) $record->granted_at ) );
		if ( $ok && null !== $record->withdrawn_at ) {
			$source = 'holder_changed' === (string) $record->withdrawn_source ? 'holder_change' : (string) $record->withdrawn_source;
			$ok = (bool) self::insert( $base + array( 'action' => self::WITHDRAWN, 'source' => '' !== $source ? $source : 'portal', 'created_at' => (string) $record->withdrawn_at ) );
		}
		$ok = $ok && 1 === (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE consent_id=%d', $wpdb->prefix . 'wpcap_consents', (int) $record->consent_id ) );
		if ( $ok && false !== $wpdb->query( 'COMMIT' ) ) { return true; }
		$wpdb->query( 'ROLLBACK' );
		return false;
	}

	/* ------------------------------------------------------------------ Self-service */

	/** Nonce action of the self-service form (bound to the order or ticket the link opens). */
	public static function nonce_action( $scope ) {
		return 'wpcap_consent_' . sanitize_key( (string) $scope );
	}

	/**
	 * Handles a self-service grant/withdrawal posted from the order portal or ticket page. The caller
	 * has verified the access link; $tickets are the tickets that link may manage (public_id => row
	 * with ticket_id). Nonce field: `_wpcap_consent_nonce`.
	 *
	 * @return string|\WP_Error 'granted' or 'withdrawn'.
	 */
	public static function handle_self_service( array $tickets, array $post, $scope, $source ) {
		$nonce = sanitize_text_field( (string) ( $post['_wpcap_consent_nonce'] ?? '' ) );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $scope ) ) ) {
			return new \WP_Error( 'wpcap_consent_nonce', __( 'Die Sitzung ist abgelaufen. Bitte lade die Seite neu und versuche es erneut.', 'pass-captain' ), array( 'status' => 403 ) );
		}
		$op = sanitize_key( (string) ( $post['wpcap_consent_op'] ?? '' ) );
		$ticket = $tickets[ sanitize_text_field( (string) ( $post['wpcap_consent_ticket'] ?? '' ) ) ] ?? null;
		if ( ! $ticket || ! in_array( $op, array( 'grant', 'withdraw' ), true ) ) {
			return new \WP_Error( 'wpcap_consent_invalid', __( 'Diese Einwilligung gibt es für dieses Ticket nicht.', 'pass-captain' ), array( 'status' => 404 ) );
		}
		$key = sanitize_key( (string) ( $post['wpcap_consent_field'] ?? '' ) );
		$field_id = 0;
		foreach ( self::fields_for_type( (int) $ticket->ticket_type_id ) as $field ) {
			if ( $field->field_key === $key ) { $field_id = (int) $field->field_id; }
		}
		// Withdrawal also works for fields deactivated meanwhile (checkbox consents; records have their own forms).
		if ( ! $field_id && 'withdraw' === $op ) {
			foreach ( self::states( array( (int) $ticket->ticket_id ) )[ (int) $ticket->ticket_id ] ?? array() as $row ) {
				if ( $row->field_key === $key && self::RECORD_TYPE !== (string) $row->field_type ) { $field_id = (int) $row->field_id; }
			}
		}
		$ctx = array( 'ip_hash' => self::ip_hash( Orders::client_ip() ) );
		$result = 'grant' === $op ? self::grant( (int) $ticket->ticket_id, $field_id, $source, $ctx ) : self::withdraw( (int) $ticket->ticket_id, $field_id, $source, $ctx );
		return is_wp_error( $result ) ? $result : ( 'grant' === $op ? 'granted' : 'withdrawn' );
	}

	/** Notice text for the result flag after a self-service redirect ('' for none). */
	public static function result_notice( $flag ) {
		$flag = sanitize_key( (string) $flag );
		if ( 'withdrawn' === $flag ) { return __( 'Deine Einwilligung wurde widerrufen. Der Widerruf gilt ab jetzt.', 'pass-captain' ); }
		if ( 'withdrawn_required' === $flag ) { return __( 'Dein Widerruf wurde festgehalten. Diese Einwilligung ist Teil deiner Bestellung; deine Bestellung und deine Tickets bleiben bestehen.', 'pass-captain' ); }
		if ( 'granted' === $flag ) { return __( 'Deine Einwilligung wurde gespeichert. Du kannst sie hier jederzeit widerrufen.', 'pass-captain' ); }
		if ( 'error' === $flag ) { return __( 'Die Einwilligung konnte nicht geändert werden. Bitte lade die Seite neu und versuche es erneut.', 'pass-captain' ); }
		return '';
	}

	/**
	 * Self-service card: consent fields of the tickets with state and a grant/withdraw button
	 * (plain POST forms, nonce-protected; '' when no ticket has a consent field or record).
	 *
	 * @param object[] $tickets Rows with ticket_id, public_id, ticket_type_id, status, title.
	 * @param string   $scope   Nonce scope (order or ticket public ID).
	 * @param string   $notice  Result notice.
	 */
	public static function self_service_html( array $tickets, $scope, $notice = '' ) {
		return self::section_html( self::self_service_cards( $tickets, $scope ), $notice );
	}

	/**
	 * Consent card of the order portal (N03): one section for both field kinds – the checkbox consents
	 * of the order's own tickets and the records of fields of type `consent` (Sales\Consents::portal_items(),
	 * with their own grant/withdraw forms and result notice). '' without any consent.
	 *
	 * @param object   $order   Order row (access verified by the caller).
	 * @param object[] $tickets Tickets whose checkbox consents the buyer manages (see self_service_html()).
	 * @param string   $notice  Result notice of a checkbox-consent change.
	 */
	public static function portal_html( $order, array $tickets, $notice = '' ) {
		$cards = self::self_service_cards( $tickets, (string) $order->public_id );
		$records = class_exists( Sales\Consents::class ) ? Sales\Consents::portal_items( $order, false ) : '';
		// SET-PC-17: consents of the checkout (order level) with their state and withdrawal (owner decision 08.12.2026).
		$checkout = CheckoutConsents::portal_items( $order );
		return self::section_html( $checkout . $records . $cards, $notice );
	}

	/** Section wrapper of the consent card ('' without cards). */
	private static function section_html( $cards, $notice ) {
		if ( '' === $cards ) { return ''; }
		$html = '<section class="card" id="wpcap-consents" aria-labelledby="wpcap-consents-title"><h2 id="wpcap-consents-title">' . esc_html__( 'Einwilligungen', 'pass-captain' ) . '</h2>';
		$html .= '<p class="muted"><small>' . esc_html__( 'Du kannst jede Einwilligung jederzeit mit Wirkung für die Zukunft widerrufen. Was bis dahin auf ihrer Grundlage geschehen ist, bleibt rechtmäßig.', 'pass-captain' ) . '</small></p>';
		if ( '' !== $notice ) { $html .= '<p role="status"><strong>' . esc_html( $notice ) . '</strong></p>'; }
		return $html . $cards . '</section>';
	}

	/** Cards of the checkbox consents of the tickets ('' when no ticket has a consent field or record). */
	private static function self_service_cards( array $tickets, $scope ) {
		$states = self::states( array_map( static function ( $t ) { return (int) $t->ticket_id; }, $tickets ) );
		$nonce = wp_create_nonce( self::nonce_action( $scope ) );
		$cards = '';
		foreach ( $tickets as $ticket ) {
			$fields = array();
			foreach ( self::fields_for_type( (int) $ticket->ticket_type_id ) as $field ) { $fields[ (int) $field->field_id ] = $field; }
			foreach ( $states[ (int) $ticket->ticket_id ] ?? array() as $field_id => $row ) {
				if ( self::RECORD_TYPE === (string) $row->field_type ) { continue; } // Records of fields of type consent: Sales\Consents::portal_items().
				if ( ! isset( $fields[ $field_id ] ) && self::GRANTED === $row->action ) { $fields[ $field_id ] = (object) array( 'field_id' => $field_id, 'field_key' => $row->field_key, 'label' => $row->label, 'purpose' => $row->purpose, 'inactive' => true ); }
			}
			if ( ! $fields ) { continue; }
			$open = in_array( (string) $ticket->status, array( 'valid', 'checked_in' ), true );
			$cards .= '<h3>' . esc_html( (string) ( $ticket->title ?? '' ) ) . '</h3><ul class="wpcap-consents">';
			foreach ( $fields as $field_id => $field ) {
				$row = $states[ (int) $ticket->ticket_id ][ $field_id ] ?? null;
				$granted = $row && self::GRANTED === $row->action;
				if ( $granted ) {
					/* translators: %s: date and time */
					$state = sprintf( __( 'Erteilt am %s', 'pass-captain' ), Frontend\Format::site_datetime( $row->created_at ) );
				} elseif ( $row ) {
					/* translators: %s: date and time */
					$state = sprintf( __( 'Widerrufen am %s', 'pass-captain' ), Frontend\Format::site_datetime( $row->created_at ) );
				} else {
					$state = __( 'Nicht erteilt', 'pass-captain' );
				}
				$cards .= '<li><strong>' . esc_html( (string) $field->label ) . '</strong>';
				if ( '' !== (string) $field->purpose ) { $cards .= '<br><small>' . esc_html( (string) $field->purpose ) . '</small>'; }
				$cards .= '<br><span class="status">' . esc_html( $state ) . '</span>';
				$op = $granted ? 'withdraw' : ( $open && empty( $field->inactive ) ? 'grant' : '' );
				if ( '' !== $op ) {
					$cards .= '<form method="post" class="wpcap-consent-form"><input type="hidden" name="_wpcap_consent_nonce" value="' . esc_attr( $nonce ) . '"><input type="hidden" name="wpcap_consent_op" value="' . esc_attr( $op ) . '"><input type="hidden" name="wpcap_consent_ticket" value="' . esc_attr( (string) $ticket->public_id ) . '"><input type="hidden" name="wpcap_consent_field" value="' . esc_attr( (string) $field->field_key ) . '">';
					$cards .= '<button type="submit"' . ( 'withdraw' === $op ? ' class="danger"' : '' ) . '>' . esc_html( 'withdraw' === $op ? __( 'Einwilligung widerrufen', 'pass-captain' ) : __( 'Einwilligung erteilen', 'pass-captain' ) ) . '</button></form>';
				}
				$cards .= '</li>';
			}
			$cards .= '</ul>';
		}
		return $cards;
	}

	/* ------------------------------------------------------------------ Admin */

	/** Short text version shown to staff: the version label of a field of type consent, else the start of the hash. */
	private static function version_display( $row ) {
		return '' !== (string) ( $row->version_label ?? '' ) ? (string) $row->version_label : substr( (string) $row->text_version, 0, 12 );
	}

	/** Order detail (admin): consent state and history per ticket (both field kinds), withdrawal form. */
	public static function render_admin_section( $order, $tickets = array() ) {
		$ids = array_map( static function ( $t ) { return (int) $t->ticket_id; }, (array) $tickets );
		$history = self::history( $ids );
		if ( ! $history ) { return; }
		$by_ticket = array();
		foreach ( $history as $row ) { $by_ticket[ (int) $row->ticket_id ][ (int) $row->field_id ][] = $row; }
		$public = array();
		foreach ( (array) $tickets as $t ) { $public[ (int) $t->ticket_id ] = (string) $t->public_id; }
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		echo '<h2 id="wpcap-consents">' . esc_html__( 'Einwilligungen', 'pass-captain' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Ticket', 'pass-captain' ) . '</th><th>' . esc_html__( 'Einwilligung', 'pass-captain' ) . '</th><th>' . esc_html__( 'Stand', 'pass-captain' ) . '</th><th>' . esc_html__( 'Verlauf', 'pass-captain' ) . '</th><th>' . esc_html__( 'Aktion', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $by_ticket as $ticket_id => $fields ) {
			foreach ( $fields as $field_id => $rows ) {
				$last = end( $rows );
				$granted = self::GRANTED === $last->action;
				echo '<tr><td><code>' . esc_html( $public[ $ticket_id ] ?? (string) $ticket_id ) . '</code></td>';
				echo '<td><strong>' . esc_html( (string) $last->label ) . '</strong>' . ( '' !== (string) $last->purpose ? '<br><span class="description">' . esc_html( (string) $last->purpose ) . '</span>' : '' ) . '</td>';
				echo '<td>' . esc_html( $granted ? __( 'Erteilt', 'pass-captain' ) : __( 'Widerrufen', 'pass-captain' ) ) . '</td><td><ul style="margin:0">';
				foreach ( $rows as $row ) {
					$label = self::GRANTED === $row->action ? __( 'erteilt', 'pass-captain' ) : __( 'widerrufen', 'pass-captain' );
					$note = (string) $row->note;
					/* translators: 1: date and time, 2: granted/withdrawn, 3: source, 4: short text version */
					echo '<li>' . esc_html( sprintf( __( '%1$s: %2$s (Quelle: %3$s, Textversion %4$s)', 'pass-captain' ), Admin\Forms::datetime( $row->created_at, $tz ), $label, self::source_label( $row->source ), self::version_display( $row ) ) ) . ( '' !== $note && 0 !== strpos( $note, 'log:' ) && 0 !== strpos( $note, 'legacy:' ) ? ' – ' . esc_html( $note ) : '' ) . '</li>';
				}
				echo '</ul></td><td>';
				if ( $granted ) {
					Admin\Forms::open_form( 'wpcap_consent_withdraw', 'wpcap_consent_withdraw_' . (int) $order->order_id );
					Admin\Forms::hidden( 'order_id', (int) $order->order_id );
					Admin\Forms::hidden( 'ticket_id', (int) $ticket_id );
					Admin\Forms::hidden( 'field_id', (int) $field_id );
					echo '<label class="screen-reader-text" for="wpcap-cw-' . (int) $last->log_id . '">' . esc_html__( 'Notiz zum Widerruf', 'pass-captain' ) . '</label><input id="wpcap-cw-' . (int) $last->log_id . '" type="text" name="note" maxlength="190" placeholder="' . esc_attr__( 'z. B. per E-Mail vom 3. 5.', 'pass-captain' ) . '"> ';
					echo '<button class="button" type="submit">' . esc_html__( 'Widerruf erfassen', 'pass-captain' ) . '</button></form>';
				} else {
					echo '—';
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/** Readable source label. */
	public static function source_label( $source ) {
		$labels = array(
			'checkout' => __( 'Checkout', 'pass-captain' ),
			'woocommerce' => __( 'WooCommerce-Checkout', 'pass-captain' ),
			'box_office' => __( 'Abendkasse', 'pass-captain' ),
			'api' => __( 'API', 'pass-captain' ),
			'portal' => __( 'Bestellübersicht', 'pass-captain' ),
			'ticket_page' => __( 'Ticketseite', 'pass-captain' ),
			'admin' => __( 'Verwaltung', 'pass-captain' ),
			'exchange' => __( 'Ticketumtausch', 'pass-captain' ),
			'transfer' => __( 'Ticketübertragung', 'pass-captain' ),
			'holder_change' => __( 'Inhaberwechsel', 'pass-captain' ),
			'holder_changed' => __( 'Inhaberwechsel', 'pass-captain' ), // Former Sales\Consents records.
			'attendee_link' => __( 'Einwilligungslink', 'pass-captain' ),
			'privacy_erasure' => __( 'Datenlöschung', 'pass-captain' ),
			'workflow_unsubscribe' => __( 'Abmeldung über Workflow Captain', 'pass-captain' ), // Marketing opt-in (MarketingConsent).
		);
		return $labels[ (string) $source ] ?? (string) $source;
	}

	/**
	 * Admin withdrawal (e.g. received by e-mail or phone). `consent_id` (the log ID of a grant, former
	 * record forms) is accepted as well as ticket_id + field_id.
	 *
	 * @return array|\WP_Error
	 */
	public static function admin_withdraw( array $in ) {
		$order_id = Admin\Forms::int( $in, 'order_id' );
		if ( ! Admin\Queries::can_access_order( $order_id, Admin\OrdersPage::CAP ) ) { return Admin\Forms::forbidden( __( 'Keine Berechtigung für diese Bestellung.', 'pass-captain' ) ); }
		$ticket_id = Admin\Forms::int( $in, 'ticket_id' );
		$field_id = Admin\Forms::int( $in, 'field_id' );
		$consent_id = Admin\Forms::int( $in, 'consent_id' );
		if ( $consent_id ) {
			$record = self::record( $consent_id );
			if ( ! $record || (int) $record->order_id !== $order_id ) { return Admin\Forms::error( 'wpcap_consent_invalid', __( 'Diese Einwilligung gibt es für dieses Ticket nicht.', 'pass-captain' ), 404 ); }
			if ( null !== $record->withdrawn_at ) { return Admin\Forms::error( 'wpcap_consent_unchanged', __( 'Diese Einwilligung ist nicht erteilt und kann daher nicht widerrufen werden.', 'pass-captain' ), 409 ); }
			$ticket_id = (int) $record->ticket_id;
			$field_id = (int) $record->field_id;
		}
		$ticket = self::ticket( $ticket_id );
		if ( ! $ticket || (int) $ticket->order_id !== $order_id ) { return Admin\Forms::error( 'wpcap_consent_invalid', __( 'Diese Einwilligung gibt es für dieses Ticket nicht.', 'pass-captain' ), 404 ); }
		$result = self::withdraw( (int) $ticket->ticket_id, $field_id, 'admin', array( 'note' => Admin\Forms::text( $in, 'note' ) ) );
		return is_wp_error( $result ) ? $result : array( 'order_id' => $order_id );
	}

	public static function handle_admin_withdraw() {
		$in = Admin\Forms::post();
		$order_id = Admin\Forms::int( $in, 'order_id' );
		Admin\Forms::verify( 'wpcap_consent_withdraw_' . $order_id );
		Admin\Forms::finish( self::admin_withdraw( $in ), __( 'Widerruf erfasst.', 'pass-captain' ), Admin\OrdersPage::order_url( $order_id ) . '#wpcap-consents' );
	}

	/**
	 * CSV rows (header first) of all consent records of an event (both field kinds), with the current
	 * state per ticket and field. Writes an audit entry.
	 *
	 * @return array|\WP_Error
	 */
	public static function export_rows( $event_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$event_id = absint( $event_id );
		if ( ! $event_id || ! Access::can_access_event( $event_id, Admin\OrdersPage::CAP ) ) {
			return new \WP_Error( 'wpcap_forbidden', __( 'Keine Berechtigung für dieses Event.', 'pass-captain' ), array( 'status' => 403 ) );
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*,t.public_id AS ticket_public_id,t.status AS ticket_status,ord.public_id AS order_public_id,tt.name AS ticket_name,o.starts_at,' . self::text_columns() . " FROM {$p}wpcap_consent_log l INNER JOIN {$p}wpcap_tickets t ON t.ticket_id=l.ticket_id INNER JOIN {$p}wpcap_orders ord ON ord.order_id=t.order_id INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id LEFT JOIN {$p}wpcap_consent_texts ct ON ct.text_id=l.text_id LEFT JOIN {$p}wpcap_participant_fields f ON f.field_id=l.field_id WHERE o.event_id=%d ORDER BY l.ticket_id,l.field_id,l.log_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- literal columns.
			$event_id
		) );
		$latest = array();
		foreach ( $rows as $row ) { $latest[ (int) $row->ticket_id . ':' . (int) $row->field_id ] = (int) $row->log_id; }
		$out = array( array( __( 'Zeitpunkt (UTC)', 'pass-captain' ), __( 'Bestellung', 'pass-captain' ), __( 'Ticket', 'pass-captain' ), __( 'Ticketstatus', 'pass-captain' ), __( 'Termin (UTC)', 'pass-captain' ), __( 'Ticketart', 'pass-captain' ), __( 'Feld', 'pass-captain' ), __( 'Einwilligungstext', 'pass-captain' ), __( 'Zweck', 'pass-captain' ), __( 'Textversion', 'pass-captain' ), __( 'Aktion', 'pass-captain' ), __( 'Quelle', 'pass-captain' ), __( 'Sprache', 'pass-captain' ), __( 'Personenbezug (Hash)', 'pass-captain' ), __( 'Aktueller Stand', 'pass-captain' ) ) );
		foreach ( $rows as $row ) {
			$is_latest = $latest[ (int) $row->ticket_id . ':' . (int) $row->field_id ] === (int) $row->log_id;
			// Fields of type consent: text = label, purpose = consent text, version = version label (as before E-17).
			$version = '' !== (string) $row->version_label ? (string) $row->version_label : (string) $row->text_version;
			$out[] = array( (string) $row->created_at, (string) $row->order_public_id, (string) $row->ticket_public_id, (string) $row->ticket_status, (string) $row->starts_at, (string) $row->ticket_name, (string) $row->field_key, (string) $row->label, (string) $row->purpose, $version, (string) $row->action, (string) $row->source, (string) $row->locale, '' !== (string) $row->subject_hash ? substr( (string) $row->subject_hash, 0, 16 ) : '', $is_latest ? (string) $row->action : '' );
		}
		Audit::record( 'consents_exported', 'event', $event_id, array( 'rows' => count( $rows ) ) );
		return $out;
	}

	public static function handle_export() {
		Admin\Forms::verify( 'wpcap_export_consents' );
		$event_id = absint( Admin\Forms::query_arg( 'event_id' ) );
		$rows = self::export_rows( $event_id );
		if ( is_wp_error( $rows ) ) { wp_die( esc_html( $rows->get_error_message() ), '', array( 'response' => 403 ) ); }
		Reports\Scope::send_download( Reports\Scope::csv( $rows ), 'einwilligungen-' . $event_id . '.csv', 'text/csv; charset=utf-8' );
	}

	/** Admin URL of the consent CSV export of an event (nonce included). */
	public static function export_url( $event_id ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'wpcap_export_consents', 'event_id' => absint( $event_id ) ), admin_url( 'admin-post.php' ) ), 'wpcap_export_consents' );
	}
}
