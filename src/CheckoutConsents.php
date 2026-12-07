<?php
/**
 * Additional consent checkboxes in the checkout (SET-PC-17).
 *
 * The setting `checkout_consents` (register: Rechtsprüfung) holds up to MAX consents, keyed by a stable
 * identifier (`[a-z][a-z0-9_]{0,39}`): label (plain text, at most MAX_LABEL characters, the text of the
 * default language), translations per locale, required flag, position, event selection (empty = every event)
 * and active flag. Default: no consent – the checkout stays exactly as before.
 *
 * The boxes are never pre-ticked. They appear in the own checkout (event card, only for consents of that
 * event) and in the WooCommerce checkout (classic and block, only with Pass tickets of a selected event in
 * the cart). A required consent is checked on the server: own checkout in Orders::create() (public checkout
 * only – box office, guest lists, waitlist offers and trusted adapters are not asked, like the age
 * confirmation of SET-PC-18), WooCommerce in its checkout validation (classic) or Store API update (block).
 *
 * Proof: one consent model (E-17/N03) – every ticked consent is appended to `wpcap_consent_log` per order:
 * ticket_id 0, field_id 0, field_key `checkout_consent:<key>`, the exact label shown in
 * `wpcap_consent_texts` (field_id 0, purpose `checkout_consent:<key>`; version = SHA-256 of label and
 * purpose, a changed text is a new version), the language, the time (UTC), the source (checkout,
 * woocommerce), the buyer as keyed e-mail hash, the IP address only as keyed hash, the note `required` or
 * `optional`. No schema change. Unticked optional consents leave no row.
 *
 * Visible in the order detail (admin), in the privacy export (own exporter) and removed from the person by
 * the eraser (anonymise instead of delete, like the marketing opt-in) and by the retention run once the
 * order retention (retention_order_years) has passed. No public read function (PC-4b is not decided).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class CheckoutConsents {
	/** Setting key. */
	const SETTING = 'checkout_consents';
	/** Most consents in the setting. */
	const MAX = 20;
	/** Longest label: wpcap_consent_texts.label is varchar(190). */
	const MAX_LABEL = 190;
	/** Prefix of field_key (log) and purpose (text) of a consent. */
	const PREFIX = 'checkout_consent:';
	/** Form field name prefix of the own checkout box (followed by the key). */
	const FIELD_PREFIX = 'checkout_consent_';
	/** Payload key of the own checkout: key => text version shown, ticked boxes only. */
	const PAYLOAD = 'checkout_consents';
	/** Classic WooCommerce checkout: ticked boxes (key => 1) and text versions shown (key => version). */
	const WOO_FIELD = 'wpcap_checkout_consents';
	const WOO_VERSION_FIELD = 'wpcap_checkout_consents_version';
	/** WooCommerce order meta with the ticked consents (items key => version, locale, at, ip, user). */
	const WOO_META = '_wpcap_checkout_consents';
	/** Rows per retention batch. */
	const BATCH = 500;

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_action( 'wpcap_admin_order_detail', array( __CLASS__, 'render_admin_section' ), 21, 1 );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( Privacy\Retention::HOOK, array( __CLASS__, 'on_retention' ), 26 );
	}

	/* ------------------------------------------------------------------ Setting */

	/** Empty consent entry (defaults of the sub-values). */
	private static function blank() {
		return array( 'label' => '', 'translations' => array(), 'required' => 0, 'position' => 0, 'events' => array(), 'active' => 1 );
	}

	/** Whether $key is a valid identifier (letters, digits, underscore; starts with a letter). */
	public static function valid_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $key );
	}

	/**
	 * Stored consents in the canonical form, sorted by position and key; anything malformed is left out
	 * (reading never fails).
	 *
	 * @param array|null $stored Stored value (null = the setting).
	 * @return array<string, array{label:string,translations:array<string,string>,required:int,position:int,events:int[],active:int}>
	 */
	public static function all( $stored = null ) {
		$stored = null === $stored ? Settings::get( self::SETTING, array() ) : $stored;
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key => $row ) {
			if ( ! self::valid_key( (string) $key ) || ! is_array( $row ) ) { continue; }
			$label = self::clean_label( $row['label'] ?? '' );
			if ( '' === $label ) { continue; }
			$translations = array();
			foreach ( (array) ( $row['translations'] ?? array() ) as $locale => $text ) {
				$locale = Mail\Mailer::normalize_locale( (string) $locale );
				$text = self::clean_label( $text );
				if ( '' !== $locale && '' !== $text ) { $translations[ $locale ] = $text; }
			}
			ksort( $translations );
			$events = array_values( array_unique( array_filter( array_map( 'absint', is_array( $row['events'] ?? null ) ? $row['events'] : array() ) ) ) );
			sort( $events );
			$out[ (string) $key ] = array(
				'label' => $label,
				'translations' => $translations,
				'required' => empty( $row['required'] ) ? 0 : 1,
				'position' => (int) ( $row['position'] ?? 0 ),
				'events' => $events,
				'active' => array_key_exists( 'active', $row ) && empty( $row['active'] ) ? 0 : 1,
			);
		}
		uksort( $out, static function ( $a, $b ) use ( $out ) { return $out[ $a ]['position'] <=> $out[ $b ]['position'] ?: strcmp( $a, $b ); } );
		return $out;
	}

	/** Plain one-line text (no markup, no line breaks). */
	private static function clean_label( $text ) {
		return is_scalar( $text ) ? trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) ) : '';
	}

	/**
	 * Settings register / settings screen: checks the table rows (form: list of rows with key, label,
	 * required, position, events as text "12, 15", active, translations[locale]) or the canonical map
	 * (import, WP-CLI) and returns the canonical map. Every invalid row is reported, nothing is dropped
	 * silently; rows without key and label (empty form rows) are ignored.
	 *
	 * @param mixed $value Submitted value.
	 * @return array|\WP_Error
	 */
	public static function sanitize( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'wpcap_checkout_consents', __( '„Zusätzliche Einwilligungen im Checkout“ erwartet eine Liste von Werten.', 'pass-captain' ) );
		}
		$errors = array();
		$out = array();
		$pending = array(); // Rows with a label but no key: get the next free key at the end.
		$n = 0;
		foreach ( $value as $index => $row ) {
			if ( ! is_array( $row ) ) { continue; }
			++$n;
			$key = is_scalar( $row['key'] ?? null ) ? strtolower( trim( (string) $row['key'] ) ) : ( is_string( $index ) ? strtolower( trim( $index ) ) : '' );
			$raw_label = is_scalar( $row['label'] ?? null ) ? (string) $row['label'] : '';
			$label = self::clean_label( $raw_label );
			if ( '' === $key && '' === $label ) { continue; }
			/* translators: %d: row number */
			$name = sprintf( __( 'Einwilligung %d', 'pass-captain' ), $n );
			if ( '' !== $key && ! self::valid_key( $key ) ) {
				/* translators: %s: row name */
				$errors[] = sprintf( __( '%s: Die Kennung darf nur Kleinbuchstaben, Ziffern und Unterstriche enthalten, muss mit einem Buchstaben beginnen und höchstens 40 Zeichen lang sein.', 'pass-captain' ), $name );
				continue;
			}
			if ( '' === $label ) {
				/* translators: %s: row name or identifier */
				$errors[] = sprintf( __( '%s: Bitte einen Text eingeben.', 'pass-captain' ), '' !== $key ? $key : $name );
				continue;
			}
			$too_long = mb_strlen( $label ) > self::MAX_LABEL;
			$translations = array();
			$raw_translations = $row['translations'] ?? array();
			foreach ( is_array( $raw_translations ) ? $raw_translations : array() as $locale => $text ) {
				$locale = Mail\Mailer::normalize_locale( (string) $locale );
				$text = self::clean_label( $text );
				if ( '' === $locale || '' === $text ) { continue; }
				if ( mb_strlen( $text ) > self::MAX_LABEL ) { $too_long = true; }
				$translations[ $locale ] = $text;
			}
			if ( $too_long ) {
				/* translators: 1: row name or identifier, 2: maximum number of characters */
				$errors[] = sprintf( __( '%1$s: Ein Text ist länger als %2$d Zeichen.', 'pass-captain' ), '' !== $key ? $key : $name, self::MAX_LABEL );
				continue;
			}
			$events = self::parse_events( $row['events'] ?? array() );
			if ( is_wp_error( $events ) ) {
				$errors[] = ( '' !== $key ? $key : $name ) . ': ' . $events->get_error_message();
				continue;
			}
			$position = $row['position'] ?? 0;
			if ( '' !== $position && null !== $position && ( ! is_scalar( $position ) || ! preg_match( '/^\s*-?\d{1,4}\s*$/', (string) $position ) ) ) {
				/* translators: %s: row name or identifier */
				$errors[] = sprintf( __( '%s: Die Reihenfolge muss eine ganze Zahl sein.', 'pass-captain' ), '' !== $key ? $key : $name );
				continue;
			}
			$entry = array(
				'label' => $label,
				'translations' => $translations,
				'required' => Http::accepted( $row['required'] ?? 0 ) ? 1 : 0,
				'position' => (int) $position,
				'events' => $events,
				'active' => ! array_key_exists( 'active', $row ) || Http::accepted( $row['active'] ) ? 1 : 0,
			);
			if ( '' === $key ) { $pending[] = $entry; continue; }
			if ( isset( $out[ $key ] ) ) {
				/* translators: %s: identifier */
				$errors[] = sprintf( __( 'Die Kennung „%s“ ist doppelt vergeben.', 'pass-captain' ), $key );
				continue;
			}
			$out[ $key ] = $entry;
		}
		foreach ( $pending as $entry ) {
			$i = 1;
			while ( isset( $out[ 'consent_' . $i ] ) ) { ++$i; }
			$out[ 'consent_' . $i ] = $entry;
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of consents */
			$errors[] = sprintf( __( 'Höchstens %d zusätzliche Einwilligungen sind möglich.', 'pass-captain' ), self::MAX );
		}
		if ( $errors ) { return new \WP_Error( 'wpcap_checkout_consents', implode( ' ', $errors ), array( 'messages' => $errors ) ); }
		return self::all( $out );
	}

	/**
	 * Event selection: list of ids or text "12, 15"; every id must be an existing event.
	 *
	 * @return int[]|\WP_Error
	 */
	private static function parse_events( $raw ) {
		$parts = is_array( $raw ) ? $raw : ( is_scalar( $raw ) ? preg_split( '/[\s,;]+/', (string) $raw ) : array() );
		$ids = array();
		foreach ( (array) $parts as $part ) {
			if ( ! is_scalar( $part ) || '' === trim( (string) $part ) ) { continue; }
			if ( ! preg_match( '/^\d{1,18}$/', trim( (string) $part ) ) ) {
				return new \WP_Error( 'wpcap_checkout_consents_events', __( 'Events bitte als Event-IDs angeben, durch Komma getrennt.', 'pass-captain' ) );
			}
			$ids[] = (int) trim( (string) $part );
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) { return array(); }
		global $wpdb;
		$found = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT event_id FROM %i WHERE event_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'wpcap_events' ), $ids ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholder list.
		$missing = array_diff( $ids, $found );
		if ( $missing ) {
			/* translators: %s: list of event ids */
			return new \WP_Error( 'wpcap_checkout_consents_events', sprintf( __( 'Diese Events gibt es nicht: %s.', 'pass-captain' ), implode( ', ', $missing ) ) );
		}
		sort( $ids );
		return $ids;
	}

	/* ------------------------------------------------------------------ Offer */

	/** Whether the consent tables exist (deferred upgrade: feature off). */
	public static function ready() {
		return Consents::ready();
	}

	/**
	 * Active consents that apply to the events (empty event selection = every event).
	 *
	 * @param int[] $event_ids Events of the checkout lines.
	 * @return array<string, array> key => consent (see all()).
	 */
	public static function for_events( array $event_ids ) {
		$event_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );
		$out = array();
		if ( ! $event_ids ) { return $out; }
		foreach ( self::all() as $key => $consent ) {
			if ( ! $consent['active'] ) { continue; }
			if ( $consent['events'] && ! array_intersect( $consent['events'], $event_ids ) ) { continue; }
			$out[ $key ] = $consent;
		}
		return $out;
	}

	/** Events of ticket types (ids). */
	public static function events_of_types( array $type_ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $type_ids ) ) ) );
		if ( ! $ids ) { return array(); }
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT o.event_id FROM %i tt INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'wpcap_ticket_types', $wpdb->prefix . 'wpcap_occurrences' ), $ids ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholder list.
	}

	/** Events of the lines of an order. */
	public static function events_of_order( $order_id ) {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT o.event_id FROM %i oi INNER JOIN %i tt ON tt.ticket_type_id=oi.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE oi.order_id=%d', $wpdb->prefix . 'wpcap_order_items', $wpdb->prefix . 'wpcap_ticket_types', $wpdb->prefix . 'wpcap_occurrences', absint( $order_id ) ) ) );
	}

	/**
	 * Label for a buyer locale: the translation of that locale, else of its language (en_GB → en_US is not
	 * guessed, only the exact locale), else the text of the default language.
	 */
	public static function label( array $consent, $locale = null ) {
		$locale = Mail\Mailer::normalize_locale( (string) ( null === $locale ? Mail\Mailer::current_locale() : $locale ) );
		if ( '' !== $locale && isset( $consent['translations'][ $locale ] ) ) { return (string) $consent['translations'][ $locale ]; }
		return (string) $consent['label'];
	}

	/** Purpose stored with the text (part of the text version). */
	public static function purpose( $key ) {
		return self::PREFIX . $key;
	}

	/**
	 * Text row of a consent for $locale (created on first use, Consents::ensure_text()).
	 *
	 * @return array{text_id:int,text_version:string,label:string}
	 */
	public static function text_row( $key, array $consent, $locale = null ) {
		$label = Text::cut( self::label( $consent, $locale ), self::MAX_LABEL );
		return Consents::ensure_text( (object) array( 'field_id' => 0, 'label' => $label, 'purpose' => self::purpose( $key ) ) ) + array( 'label' => $label );
	}

	/**
	 * Boxes to show for the events: key, label, text version, required.
	 *
	 * @param int[]       $event_ids Events.
	 * @param string|null $locale    Buyer locale (null = current).
	 * @return array<int, array{key:string,label:string,version:string,required:bool}>
	 */
	public static function offers( array $event_ids, $locale = null ) {
		if ( ! self::ready() ) { return array(); }
		$out = array();
		foreach ( self::for_events( $event_ids ) as $key => $consent ) {
			$row = self::text_row( $key, $consent, $locale );
			$out[] = array( 'key' => (string) $key, 'label' => $row['label'], 'version' => $row['text_version'], 'required' => (bool) $consent['required'] );
		}
		return $out;
	}

	/**
	 * Boxes of the own checkout (event card), '' without consents for the event. Never pre-ticked; a
	 * required box carries `required` (the browser and checkout.js ask for it, the server checks it).
	 *
	 * @param string $form_id  Unique id of the checkout form (ids of the boxes).
	 * @param int    $event_id Event of the card.
	 * @param string $locale   Locale of the legal texts of the form ('' = current).
	 */
	public static function checkout_html( $form_id, $event_id, $locale = '' ) {
		$offers = self::offers( array( (int) $event_id ), '' !== (string) $locale ? (string) $locale : null );
		if ( ! $offers ) { return ''; }
		$base = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $form_id ) . '-consent-';
		$html = '';
		foreach ( $offers as $offer ) {
			$id = $base . $offer['key'];
			$html .= '<div class="wpcap-field wpcap-checkout-consent" data-consent="' . esc_attr( $offer['key'] ) . '">'
				. '<input id="' . esc_attr( $id ) . '" type="checkbox" name="' . esc_attr( self::FIELD_PREFIX . $offer['key'] ) . '" value="1" data-consent-key="' . esc_attr( $offer['key'] ) . '" data-consent-version="' . esc_attr( $offer['version'] ) . '"' . ( $offer['required'] ? ' required' : '' ) . '>'
				. '<label for="' . esc_attr( $id ) . '">' . esc_html( $offer['label'] ) . ( $offer['required'] ? ' <abbr class="required" title="' . esc_attr__( 'erforderlich', 'pass-captain' ) . '">*</abbr>' : '' ) . '</label></div>';
		}
		return $html;
	}

	/**
	 * Ticked boxes of a submission: key => shown version ('' when unknown). Accepts key => version,
	 * key => true/1 and a list of keys.
	 *
	 * @return array<string,string>
	 */
	public static function ticked( $raw ) {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $value ) {
			if ( is_int( $key ) && is_string( $value ) && self::valid_key( $value ) ) { $out[ $value ] = ''; continue; }
			if ( ! self::valid_key( (string) $key ) ) { continue; }
			if ( is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{64}$/', strtolower( trim( $value ) ) ) ) { $out[ (string) $key ] = strtolower( trim( $value ) ); continue; }
			if ( Http::accepted( $value ) ) { $out[ (string) $key ] = ''; }
		}
		return $out;
	}

	/**
	 * First required consent of the events that is not ticked, as error (null = all given).
	 *
	 * @param int[]                $event_ids Events of the checkout lines.
	 * @param array<string,string> $ticked    ticked().
	 * @param string|null          $locale    Buyer locale (label in the message).
	 */
	public static function missing( array $event_ids, array $ticked, $locale = null ) {
		foreach ( self::for_events( $event_ids ) as $key => $consent ) {
			if ( ! $consent['required'] || array_key_exists( $key, $ticked ) ) { continue; }
			return new \WP_Error(
				'wpcap_consent_required',
				/* translators: %s: consent text */
				sprintf( __( 'Bitte bestätige: „%s“', 'pass-captain' ), self::label( $consent, $locale ) ),
				array( 'status' => 400, 'field' => self::FIELD_PREFIX . $key, 'consent' => (string) $key )
			);
		}
		return null;
	}

	/**
	 * Server check of the own checkout (Orders::create(), public checkout only).
	 *
	 * @param array       $payload  Checkout payload (checkout_consents).
	 * @param int[]       $type_ids Ticket types of the lines.
	 * @param string|null $locale   Locale of the legal texts.
	 * @return \WP_Error|null
	 */
	public static function check_checkout( array $payload, array $type_ids, $locale = null ) {
		if ( ! self::ready() || ! self::all() ) { return null; }
		return self::missing( self::events_of_types( $type_ids ), self::ticked( $payload[ self::PAYLOAD ] ?? array() ), $locale );
	}

	/* ------------------------------------------------------------------ Proof */

	/**
	 * Records the ticked consents of a new order (Orders::create(), after the commit). Own checkout: payload
	 * checkout_consents, public checkout only. WooCommerce: the trusted option checkout_consents of the
	 * adapter (store_woo()). Only consents that apply to the events of the order are recorded.
	 *
	 * @return int Rows recorded.
	 */
	public static function record_checkout( $order_id, $email, array $payload, array $internal, $locale, array $channel ) {
		if ( ! self::ready() ) { return 0; }
		$order_id = absint( $order_id );
		if ( ! empty( $channel['external'] ) ) {
			$woo = $internal['checkout_consents'] ?? null;
			if ( 'woocommerce' !== ( $internal['source'] ?? '' ) || ! is_array( $woo ) ) { return 0; }
			$ticked = self::ticked( $woo['items'] ?? array() );
			$ctx = array( 'locale' => (string) ( $woo['locale'] ?? $locale ), 'ip_hash' => (string) ( $woo['ip'] ?? '' ), 'user_id' => absint( $woo['user'] ?? 0 ), 'at' => (string) ( $woo['at'] ?? '' ) );
			$source = 'woocommerce';
		} else {
			if ( ! empty( $channel['comp'] ) || '' !== (string) ( $channel['namespace'] ?? '' ) || ! empty( $internal['source'] ) ) { return 0; }
			$ticked = self::ticked( $payload[ self::PAYLOAD ] ?? array() );
			$ctx = array( 'locale' => (string) $locale, 'ip_hash' => Consents::ip_hash( Orders::client_ip() ), 'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
			$source = 'checkout';
		}
		if ( ! $ticked ) { return 0; }
		$applies = self::for_events( self::events_of_order( $order_id ) );
		$configured = self::all();
		$count = 0;
		foreach ( $ticked as $key => $shown ) {
			// A consent that applies to the events of this order; a consent switched off or removed since the
			// form was shown only with a known text version of it. A consent of other events is not recorded
			// here (e.g. the other seller order of a split WooCommerce order).
			$consent = $applies[ $key ] ?? null;
			if ( null === $consent ) {
				$gone = ! isset( $configured[ $key ] ) || ! $configured[ $key ]['active'];
				if ( ! $gone || '' === $shown || null === self::known_text( $key, $shown ) ) { continue; }
			}
			$count += (int) (bool) self::grant( $order_id, $email, (string) $key, $consent, $source, $ctx + array( 'shown_version' => $shown ) );
		}
		return $count;
	}

	/** Text row (text_id, text_version) of a known version of the consent's text, null without. */
	private static function known_text( $key, $version ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT text_id,text_version FROM %i WHERE field_id=0 AND text_version=%s AND purpose=%s', $wpdb->prefix . 'wpcap_consent_texts', (string) $version, self::purpose( (string) $key ) ) );
		return $row ? array( 'text_id' => (int) $row->text_id, 'text_version' => (string) $row->text_version ) : null;
	}

	/**
	 * Appends the proof row of one consent of an order.
	 *
	 * @param array|null $consent Current consent (null: only a known shown version is recorded).
	 * @param array      $ctx     locale, shown_version, ip_hash, user_id, at.
	 * @return int Log id, 0 when nothing was recorded.
	 */
	private static function grant( $order_id, $email, $key, $consent, $source, array $ctx ) {
		global $wpdb;
		$locale = Mail\Mailer::normalize_locale( (string) ( $ctx['locale'] ?? '' ) );
		$text = '' !== (string) ( $ctx['shown_version'] ?? '' ) ? self::known_text( $key, (string) $ctx['shown_version'] ) : null;
		if ( null === $text ) {
			if ( null === $consent ) { return 0; }
			$text = self::text_row( $key, $consent, '' !== $locale ? $locale : null );
		}
		$required = is_array( $consent ) ? ! empty( $consent['required'] ) : ! empty( self::all()[ $key ]['required'] );
		$at = (string) ( $ctx['at'] ?? '' );
		$ok = $wpdb->insert( $wpdb->prefix . 'wpcap_consent_log', array(
			'ticket_id' => 0,
			'order_id' => absint( $order_id ),
			'field_id' => 0,
			'field_key' => substr( self::PREFIX . $key, 0, 64 ),
			'text_id' => (int) $text['text_id'],
			'text_version' => (string) $text['text_version'],
			'action' => Consents::GRANTED,
			'source' => substr( sanitize_key( (string) $source ), 0, 24 ),
			'locale' => substr( $locale, 0, 20 ),
			'subject_hash' => Consents::subject_hash( (string) $email ),
			'ip_hash' => (string) ( $ctx['ip_hash'] ?? '' ),
			'actor_user_id' => absint( $ctx['user_id'] ?? 0 ),
			'note' => $required ? 'required' : 'optional',
			'created_at' => 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) ? $at : Clock::mysql(),
		) );
		if ( ! $ok ) { return 0; }
		$log_id = (int) $wpdb->insert_id;
		Audit::record( 'checkout_consent_granted', 'order', absint( $order_id ), array( 'consent' => (string) $key, 'source' => (string) $source, 'text_version' => substr( (string) $text['text_version'], 0, 16 ) ) );
		return $log_id;
	}

	/**
	 * Proof rows of an order: key, label, text version, action, source, locale, time, required.
	 *
	 * @return object[]
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		if ( ! self::ready() ) { return array(); }
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.*,COALESCE(ct.label,'') AS label FROM %i l LEFT JOIN %i ct ON ct.text_id=l.text_id WHERE l.order_id=%d AND l.ticket_id=0 AND l.field_id=0 AND l.field_key LIKE %s ORDER BY l.log_id", $wpdb->prefix . 'wpcap_consent_log', $wpdb->prefix . 'wpcap_consent_texts', absint( $order_id ), $wpdb->esc_like( self::PREFIX ) . '%' ) );
	}

	/** Identifier of a log row (field_key without the prefix). */
	public static function key_of( $row ) {
		return substr( (string) ( $row->field_key ?? '' ), strlen( self::PREFIX ) );
	}

	/* ------------------------------------------------------------------ WooCommerce */

	/**
	 * Boxes of the WooCommerce checkout for the ticket types in the cart or order (type_id => quantity).
	 *
	 * @return array<int, array{key:string,label:string,version:string,required:bool}>
	 */
	public static function woo_offers( array $quantities ) {
		if ( ! $quantities ) { return array(); }
		return self::offers( self::events_of_types( array_keys( $quantities ) ), Mail\Mailer::current_locale() );
	}

	/**
	 * Required consent of the WooCommerce checkout that is not ticked (error) or null.
	 *
	 * @param array $quantities type_id => quantity.
	 * @param mixed $ticked     Ticked boxes (ticked()).
	 */
	public static function woo_missing( array $quantities, $ticked ) {
		if ( ! $quantities || ! self::ready() || ! self::all() ) { return null; }
		return self::missing( self::events_of_types( array_keys( $quantities ) ), self::ticked( $ticked ), Mail\Mailer::current_locale() );
	}

	/**
	 * Stores the ticked consents on the WooCommerce order (passed to the Pass order by the adapter). Only
	 * consents offered for the order's tickets are kept.
	 *
	 * @param object $wc_order   WooCommerce order.
	 * @param mixed  $ticked     Ticked boxes (key => version, key => 1).
	 * @param array  $quantities type_id => quantity of the order.
	 */
	public static function store_woo( $wc_order, $ticked, array $quantities ) {
		if ( ! is_object( $wc_order ) || ! method_exists( $wc_order, 'update_meta_data' ) ) { return; }
		$offered = array();
		foreach ( self::woo_offers( $quantities ) as $offer ) { $offered[ $offer['key'] ] = $offer['version']; }
		$items = array();
		foreach ( self::ticked( $ticked ) as $key => $version ) {
			if ( isset( $offered[ $key ] ) ) { $items[ $key ] = '' !== $version ? $version : $offered[ $key ]; }
		}
		if ( ! $items ) {
			$wc_order->delete_meta_data( self::WOO_META );
			return;
		}
		$wc_order->update_meta_data( self::WOO_META, array(
			'items' => $items,
			'locale' => Mail\Mailer::normalize_locale( Mail\Mailer::current_locale() ),
			'at' => Clock::mysql(),
			'ip' => Consents::ip_hash( Orders::client_ip() ),
			'user' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		) );
	}

	/** Consents stored on a WooCommerce order (store_woo()), null without. */
	public static function woo_consents( $wc_order ) {
		$meta = is_object( $wc_order ) && method_exists( $wc_order, 'get_meta' ) ? $wc_order->get_meta( self::WOO_META, true ) : null;
		return is_array( $meta ) ? $meta : null;
	}

	/**
	 * Ticked boxes of the classic WooCommerce checkout POST: key => shown version.
	 *
	 * @return array<string,string>
	 */
	public static function woo_posted() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce.
		$ticked = isset( $_POST[ self::WOO_FIELD ] ) && is_array( $_POST[ self::WOO_FIELD ] ) ? wp_unslash( $_POST[ self::WOO_FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to keys and versions below.
		$versions = isset( $_POST[ self::WOO_VERSION_FIELD ] ) && is_array( $_POST[ self::WOO_VERSION_FIELD ] ) ? wp_unslash( $_POST[ self::WOO_VERSION_FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below.
		// phpcs:enable
		$out = array();
		foreach ( (array) $ticked as $key => $value ) {
			if ( ! self::valid_key( (string) $key ) || ! Http::accepted( is_scalar( $value ) ? (string) $value : '' ) ) { continue; }
			$version = is_string( $versions[ $key ] ?? null ) ? strtolower( trim( $versions[ $key ] ) ) : '';
			$out[ (string) $key ] = 1 === preg_match( '/^[0-9a-f]{64}$/', $version ) ? $version : '';
		}
		return $out;
	}

	/** Boxes of the classic WooCommerce checkout (before the place-order button). */
	public static function woo_classic_html( array $quantities ) {
		$html = '';
		foreach ( self::woo_offers( $quantities ) as $offer ) {
			$id = 'wpcap-checkout-consent-' . $offer['key'];
			$html .= '<p class="form-row wpcap-checkout-consent' . ( $offer['required'] ? ' validate-required' : '' ) . '" id="' . esc_attr( $id ) . '_field"><input type="hidden" name="' . esc_attr( self::WOO_VERSION_FIELD . '[' . $offer['key'] . ']' ) . '" value="' . esc_attr( $offer['version'] ) . '">'
				. '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" for="' . esc_attr( $id ) . '"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::WOO_FIELD . '[' . $offer['key'] . ']' ) . '" value="1"' . ( $offer['required'] ? ' required' : '' ) . '> <span>' . esc_html( $offer['label'] ) . '</span>' . ( $offer['required'] ? ' <abbr class="required" title="' . esc_attr__( 'erforderlich', 'pass-captain' ) . '">*</abbr>' : '' ) . '</label></p>';
		}
		return $html;
	}

	/* ------------------------------------------------------------------ Admin */

	/** Order detail (admin): the consents given in the checkout with text, version, time and source. */
	public static function render_admin_section( $order ) {
		if ( ! is_object( $order ) ) { return; }
		$rows = self::for_order( (int) ( $order->order_id ?? 0 ) );
		if ( ! $rows ) { return; }
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		echo '<h2 id="wpcap-checkout-consents">' . esc_html__( 'Einwilligungen im Checkout', 'pass-captain' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Einwilligung', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Pflicht', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Zeitpunkt', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Quelle', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Sprache', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Textversion', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><strong>' . esc_html( (string) $row->label ) . '</strong><br><code>' . esc_html( self::key_of( $row ) ) . '</code></td>';
			echo '<td>' . esc_html( 'required' === (string) $row->note ? __( 'ja', 'pass-captain' ) : __( 'nein', 'pass-captain' ) ) . '</td>';
			echo '<td>' . esc_html( Admin\Forms::datetime( (string) $row->created_at, $tz ) ) . '</td>';
			echo '<td>' . esc_html( Consents::source_label( (string) $row->source ) ) . '</td>';
			echo '<td>' . esc_html( (string) $row->locale ) . '</td>';
			echo '<td><code title="' . esc_attr( (string) $row->text_version ) . '">' . esc_html( substr( (string) $row->text_version, 0, 12 ) ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}

	/* ------------------------------------------------------------------ Privacy */

	public static function register_exporter( $exporters ) {
		$exporters['pass-captain-checkout-consents'] = array( 'exporter_friendly_name' => __( 'Pass Captain Einwilligungen im Checkout', 'pass-captain' ), 'callback' => array( __CLASS__, 'export' ) );
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['pass-captain-checkout-consents'] = array( 'eraser_friendly_name' => __( 'Pass Captain Einwilligungen im Checkout', 'pass-captain' ), 'callback' => array( __CLASS__, 'erase' ) );
		return $erasers;
	}

	/** Personal data exporter: every consent of the address with text, version, language, source, time and order. */
	public static function export( $email_address, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- exporter callback signature; one page holds every row of the address.
		global $wpdb;
		$hash = Consents::subject_hash( sanitize_email( (string) $email_address ) );
		if ( '' === $hash || ! self::ready() ) { return array( 'data' => array(), 'done' => true ); }
		$p = $wpdb->prefix;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.*,o.public_id AS order_public_id,COALESCE(ct.label,'') AS label FROM %i l LEFT JOIN %i ct ON ct.text_id=l.text_id LEFT JOIN %i o ON o.order_id=l.order_id WHERE l.ticket_id=0 AND l.field_id=0 AND l.field_key LIKE %s AND l.subject_hash=%s ORDER BY l.log_id", $p . 'wpcap_consent_log', $p . 'wpcap_consent_texts', $p . 'wpcap_orders', $wpdb->esc_like( self::PREFIX ) . '%', $hash ) );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id' => 'pass-captain-checkout-consents',
				'group_label' => __( 'Pass Captain Einwilligungen im Checkout', 'pass-captain' ),
				'item_id' => 'checkout-consent-' . (int) $row->log_id,
				'data' => array(
					array( 'name' => __( 'Einwilligungstext', 'pass-captain' ), 'value' => (string) $row->label ),
					array( 'name' => __( 'Kennung', 'pass-captain' ), 'value' => self::key_of( $row ) ),
					array( 'name' => __( 'Aktion', 'pass-captain' ), 'value' => Consents::GRANTED === $row->action ? __( 'erteilt', 'pass-captain' ) : __( 'widerrufen', 'pass-captain' ) ),
					array( 'name' => __( 'Zeitpunkt (UTC)', 'pass-captain' ), 'value' => (string) $row->created_at ),
					array( 'name' => __( 'Textversion', 'pass-captain' ), 'value' => (string) $row->text_version ),
					array( 'name' => __( 'Sprache', 'pass-captain' ), 'value' => (string) $row->locale ),
					array( 'name' => __( 'Quelle', 'pass-captain' ), 'value' => Consents::source_label( (string) $row->source ) ),
					array( 'name' => __( 'Bestellung', 'pass-captain' ), 'value' => (string) ( $row->order_public_id ?? '' ) ),
				),
			);
		}
		return array( 'data' => $data, 'done' => true );
	}

	/**
	 * Personal data eraser: removes the person reference (e-mail hash, IP hash) from every row of the
	 * address; the minimal proof (order, text version, time, source) stays without it (E-17).
	 */
	public static function erase( $email_address, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- eraser callback signature; one statement covers every row.
		global $wpdb;
		$hash = Consents::subject_hash( sanitize_email( (string) $email_address ) );
		if ( '' === $hash || ! self::ready() ) { return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ); }
		$removed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject_hash='',ip_hash='' WHERE ticket_id=0 AND field_id=0 AND field_key LIKE %s AND subject_hash=%s", $wpdb->prefix . 'wpcap_consent_log', $wpdb->esc_like( self::PREFIX ) . '%', $hash ) );
		return array( 'items_removed' => $removed, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/** Retention hook (action callbacks return nothing); see retention(). */
	public static function on_retention() {
		self::retention();
	}

	/**
	 * Retention: rows older than the statutory order retention (retention_order_years, the period of the
	 * buyer data in orders) lose the person reference.
	 *
	 * @param int|null $now UNIX time (tests).
	 * @return int Rows anonymised.
	 */
	public static function retention( $now = null ) {
		global $wpdb;
		$years = Privacy\Retention::order_years();
		if ( $years < 1 || ! self::ready() ) { return 0; }
		$cutoff = Privacy\Retention::order_cutoff( is_numeric( $now ) ? (int) $now : Clock::now(), $years );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject_hash='',ip_hash='' WHERE ticket_id=0 AND field_id=0 AND field_key LIKE %s AND (subject_hash<>'' OR ip_hash<>'') AND created_at<%s LIMIT %d", $wpdb->prefix . 'wpcap_consent_log', $wpdb->esc_like( self::PREFIX ) . '%', $cutoff, self::BATCH ) );
	}
}
