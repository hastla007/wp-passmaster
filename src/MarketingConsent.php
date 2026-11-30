<?php
/**
 * Marketing opt-in at purchase (owner decision 30.11.2026, answer to suite decision F-13/S11).
 *
 * With the setting `marketing_optin` the own checkout (event card) and the WooCommerce checkout (classic and
 * block) show an optional checkbox that is never pre-ticked. Without the opt-in Pass Captain contacts the buyer
 * only about the purchase (transactional); Pass Captain itself sends no marketing mail – Workflow Captain asks
 * for the consent (Integrations\WorkflowCaptain\Consent) and sends the unsubscribe link (S11).
 *
 * Proof: one consent model (E-17/N03). Grants and withdrawals are appended to `wpcap_consent_log` like the
 * consents of participant fields, but per person instead of per ticket: ticket_id 0, field_id 0, field_key
 * `marketing` (FIELD_KEY). Each row names the order (grant), the exact label shown (`wpcap_consent_texts`,
 * field_id 0, purpose PURPOSE; version = SHA-256 of label and purpose), the language, the time (UTC), the
 * source (checkout, woocommerce, portal, api, workflow_unsubscribe, privacy_erasure, …) and the person as keyed
 * hash of the e-mail address (Consents::subject_hash()); the IP address only as keyed hash. The current state
 * of an e-mail address is the action of its latest row: granted and not withdrawn since. No schema change.
 *
 * Privacy: own exporter and eraser (the eraser records a withdrawal, then removes the person reference from
 * all rows: anonymise instead of delete, E-17); retention: once a withdrawal is older than the statutory order
 * retention (Retention::order_years()), the rows of that person lose their reference as well.
 *
 * Public API (contract 1.6.0): wpcap_has_marketing_consent(), wpcap_withdraw_marketing_consent() and the action
 * wpcap_marketing_consent_changed( $email_hash, $granted, $context ) (docs/EXTENSIONS.md, docs/HOOKS.md).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): use the functions of src/functions.php.
 */
final class MarketingConsent {
	/** field_key of the log rows (ticket_id and field_id are 0). */
	const FIELD_KEY = 'marketing';
	/** Purpose stored with the text (part of the text version). */
	const PURPOSE = 'marketing_email';
	/** Longest label: wpcap_consent_texts.label is varchar(190). */
	const MAX_LABEL = 190;
	/** WooCommerce order meta with the opt-in of the WooCommerce checkout (version, locale, time, IP hash, user). */
	const WOO_META = '_wpcap_marketing_optin';
	/** Form field names of the own checkout and the classic WooCommerce checkout. */
	const FIELD = 'marketing_optin';
	const VERSION_FIELD = 'marketing_optin_version';
	/** Rows per retention batch. */
	const BATCH = 500;

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( Privacy\Retention::HOOK, array( __CLASS__, 'on_retention' ), 25 );
		Integrations\WorkflowCaptain\Consent::register();
	}

	/** Whether the checkout offers the opt-in (setting on, consent tables present). */
	public static function enabled() {
		return (bool) Settings::get( 'marketing_optin' ) && Consents::ready();
	}

	/* ------------------------------------------------------------------ Text and version */

	/** Built-in label in the current language. */
	public static function default_text() {
		return __( 'Ja, ich möchte per E-Mail über künftige Veranstaltungen informiert werden. Abmelden ist jederzeit möglich.', 'pass-captain' );
	}

	/**
	 * Label shown to a buyer of $locale: the text of that language (legal_texts, fallback like the legal
	 * texts), else the built-in text in that language. Plain text, at most MAX_LABEL characters.
	 *
	 * @param string|null $locale Buyer locale; null = current locale.
	 */
	public static function text( $locale = null ) {
		$text = trim( wp_strip_all_tags( Settings::legal_text( 'marketing_optin_text', $locale ) ) );
		if ( '' === $text ) {
			$text = null === $locale || '' === (string) $locale ? self::default_text() : (string) Mail\Mailer::with_locale( (string) $locale, array( __CLASS__, 'default_text' ) );
		}
		return Text::cut( $text, self::MAX_LABEL );
	}

	/**
	 * Text row of the label for $locale (created on first use, see Consents::ensure_text()).
	 *
	 * @return array{text_id:int,text_version:string,label:string}
	 */
	public static function text_row( $locale = null ) {
		$label = self::text( $locale );
		return Consents::ensure_text( (object) array( 'field_id' => 0, 'label' => $label, 'purpose' => self::PURPOSE ) ) + array( 'label' => $label );
	}

	/** Version (SHA-256) of the label a buyer of $locale is shown. */
	public static function version( $locale = null ) {
		return Consents::text_version( self::text( $locale ), self::PURPOSE );
	}

	/**
	 * Text row for a record: the version the form showed when it is a known version of this label (a page
	 * rendered before the text changed), else the current text of the locale.
	 */
	private static function record_text( $locale, $shown_version ) {
		global $wpdb;
		$shown_version = is_string( $shown_version ) ? strtolower( trim( $shown_version ) ) : '';
		if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $shown_version ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT text_id,text_version FROM %i WHERE field_id=0 AND text_version=%s', $wpdb->prefix . 'wpcap_consent_texts', $shown_version ) );
			if ( $row ) { return array( 'text_id' => (int) $row->text_id, 'text_version' => (string) $row->text_version ); }
		}
		return self::text_row( $locale );
	}

	/* ------------------------------------------------------------------ Checkout */

	/**
	 * Checkbox of the own checkout (event card), '' when the opt-in is off. Optional, never pre-ticked, with
	 * a visible label; the hidden field names the text version shown.
	 *
	 * @param string $form_id Unique id of the checkout form (ids of the field).
	 * @param string $locale  Locale of the legal texts of the form ('' = current).
	 */
	public static function checkout_html( $form_id, $locale = '' ) {
		if ( ! self::enabled() ) { return ''; }
		$locale = '' !== (string) $locale ? (string) $locale : null;
		$row = self::text_row( $locale );
		$id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $form_id ) . '-marketing';
		return '<div class="wpcap-field wpcap-marketing-optin"><input type="hidden" name="' . esc_attr( self::VERSION_FIELD ) . '" value="' . esc_attr( $row['text_version'] ) . '">'
			. '<input id="' . esc_attr( $id ) . '" type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1">'
			. '<label for="' . esc_attr( $id ) . '">' . esc_html( $row['label'] ) . '</label></div>';
	}

	/**
	 * Records the opt-in of a new order (Orders::create(), after the commit). Own checkout: payload
	 * `marketing_optin` (+ `marketing_optin_version`), only while the opt-in is offered and only for the public
	 * checkout (no box office, guest list, waitlist offer or other channel). WooCommerce: the trusted option
	 * `marketing_optin` of the adapter (array with version, locale, at, ip, user from the WooCommerce order).
	 *
	 * @return int Log id of the grant, 0 when nothing was recorded.
	 */
	public static function record_checkout( $order_id, $email, array $payload, array $internal, $locale, array $channel ) {
		if ( ! Consents::ready() ) { return 0; }
		if ( ! empty( $channel['external'] ) ) {
			$woo = $internal['marketing_optin'] ?? null;
			if ( 'woocommerce' !== ( $internal['source'] ?? '' ) || ! is_array( $woo ) ) { return 0; }
			return self::grant( $email, 'woocommerce', array(
				'order_id' => $order_id,
				'locale' => (string) ( $woo['locale'] ?? $locale ),
				'shown_version' => (string) ( $woo['version'] ?? '' ),
				'ip_hash' => (string) ( $woo['ip'] ?? '' ),
				'user_id' => absint( $woo['user'] ?? 0 ),
				'at' => (string) ( $woo['at'] ?? '' ),
			) );
		}
		if ( ! empty( $channel['comp'] ) || '' !== (string) ( $channel['namespace'] ?? '' ) || ! empty( $internal['source'] ) || ! self::enabled() ) { return 0; }
		if ( ! Http::accepted( $payload[ self::FIELD ] ?? null ) ) { return 0; }
		return self::grant( $email, 'checkout', array(
			'order_id' => $order_id,
			'locale' => (string) $locale,
			'shown_version' => is_string( $payload[ self::VERSION_FIELD ] ?? null ) ? $payload[ self::VERSION_FIELD ] : '',
			'ip_hash' => Consents::ip_hash( Orders::client_ip() ),
			'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		) );
	}

	/**
	 * Opt-in of a WooCommerce checkout, stored on the WooCommerce order and passed to the Pass order by the
	 * adapter. Only when the opt-in is offered and was ticked.
	 *
	 * @param object $wc_order      WooCommerce order.
	 * @param mixed  $ticked        Checkbox value.
	 * @param mixed  $shown_version Text version the checkout showed.
	 */
	public static function store_woo( $wc_order, $ticked, $shown_version = '' ) {
		if ( ! is_object( $wc_order ) || ! method_exists( $wc_order, 'update_meta_data' ) ) { return; }
		if ( ! self::enabled() || ! Http::accepted( $ticked ) ) {
			$wc_order->delete_meta_data( self::WOO_META );
			return;
		}
		$locale = Mail\Mailer::normalize_locale( Mail\Mailer::current_locale() );
		$wc_order->update_meta_data( self::WOO_META, array(
			'version' => is_string( $shown_version ) ? substr( $shown_version, 0, 64 ) : '',
			'locale' => $locale,
			'at' => Clock::mysql(),
			'ip' => Consents::ip_hash( Orders::client_ip() ),
			'user' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		) );
	}

	/** Opt-in stored on a WooCommerce order (store_woo()), null without. */
	public static function woo_optin( $wc_order ) {
		$meta = is_object( $wc_order ) && method_exists( $wc_order, 'get_meta' ) ? $wc_order->get_meta( self::WOO_META, true ) : null;
		return is_array( $meta ) ? $meta : null;
	}

	/** Offer of the WooCommerce checkout block (label and version), null while the opt-in is off. */
	public static function woo_offer() {
		if ( ! self::enabled() ) { return null; }
		$row = self::text_row( Mail\Mailer::current_locale() );
		return array( 'label' => $row['label'], 'version' => $row['text_version'] );
	}

	/* ------------------------------------------------------------------ State */

	/** Latest marketing log row of a person reference (hash), null without. */
	private static function latest( $hash ) {
		global $wpdb;
		if ( '' === (string) $hash ) { return null; }
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id=0 AND field_id=0 AND field_key=%s AND subject_hash=%s ORDER BY log_id DESC LIMIT 1', $wpdb->prefix . 'wpcap_consent_log', self::FIELD_KEY, (string) $hash ) );
	}

	/** Whether the person (keyed e-mail hash) currently consents: latest row is a grant. */
	public static function granted_hash( $hash ) {
		if ( ! Consents::ready() ) { return false; }
		$row = self::latest( $hash );
		return $row && Consents::GRANTED === $row->action;
	}

	/** Whether the e-mail address currently consents to marketing e-mails (given and not withdrawn). */
	public static function has_consent( $email ) {
		$hash = Consents::subject_hash( is_string( $email ) ? $email : '' );
		return '' !== $hash && self::granted_hash( $hash );
	}

	/**
	 * Person references of a WordPress user: the account e-mail plus the e-mail addresses of the user's own
	 * orders and of grants the user gave while logged in (the address entered at checkout may differ).
	 *
	 * @return string[] Keyed e-mail hashes.
	 */
	public static function hashes_for_user( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id || ! Consents::ready() ) { return array(); }
		$hashes = array();
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		if ( $user && ! empty( $user->user_email ) ) { $hashes[] = Consents::subject_hash( (string) $user->user_email ); }
		$p = $wpdb->prefix;
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT l.subject_hash FROM %i l LEFT JOIN %i o ON o.order_id=l.order_id WHERE l.ticket_id=0 AND l.field_id=0 AND l.field_key=%s AND l.action='granted' AND l.subject_hash<>'' AND (l.actor_user_id=%d OR (l.order_id>0 AND o.customer_user_id=%d)) LIMIT 50",
			$p . 'wpcap_consent_log', $p . 'wpcap_orders', self::FIELD_KEY, $user_id, $user_id
		) );
		$hashes = array_merge( $hashes, array_map( 'strval', (array) $rows ) );
		return array_values( array_unique( array_filter( $hashes ) ) );
	}

	/** Whether a WordPress user currently consents (any of hashes_for_user()). */
	public static function has_consent_for_user( $user_id ) {
		foreach ( self::hashes_for_user( $user_id ) as $hash ) {
			if ( self::granted_hash( $hash ) ) { return true; }
		}
		return false;
	}

	/* ------------------------------------------------------------------ Changes */

	/**
	 * Appends a grant for the e-mail address (each opt-in of an order is its own proof row).
	 *
	 * @param array $ctx order_id, locale, shown_version, ip_hash, user_id, at (Y-m-d H:i:s UTC), note.
	 * @return int Log id, 0 for an invalid address.
	 */
	public static function grant( $email, $source, array $ctx = array() ) {
		global $wpdb;
		$hash = Consents::subject_hash( (string) $email );
		if ( '' === $hash || ! Consents::ready() ) { return 0; }
		$locale = Mail\Mailer::normalize_locale( (string) ( $ctx['locale'] ?? '' ) );
		$text = self::record_text( '' !== $locale ? $locale : null, $ctx['shown_version'] ?? '' );
		$at = (string) ( $ctx['at'] ?? '' );
		$ok = $wpdb->insert( $wpdb->prefix . 'wpcap_consent_log', array(
			'ticket_id' => 0,
			'order_id' => absint( $ctx['order_id'] ?? 0 ),
			'field_id' => 0,
			'field_key' => self::FIELD_KEY,
			'text_id' => (int) $text['text_id'],
			'text_version' => (string) $text['text_version'],
			'action' => Consents::GRANTED,
			'source' => substr( sanitize_key( (string) $source ), 0, 24 ),
			'locale' => substr( $locale, 0, 20 ),
			'subject_hash' => $hash,
			'ip_hash' => (string) ( $ctx['ip_hash'] ?? '' ),
			'actor_user_id' => absint( $ctx['user_id'] ?? 0 ),
			'note' => Text::cut( sanitize_text_field( (string) ( $ctx['note'] ?? '' ) ), 190 ),
			'created_at' => 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) ? $at : Clock::mysql(),
		) );
		if ( ! $ok ) { return 0; }
		$log_id = (int) $wpdb->insert_id;
		self::changed( $log_id );
		return $log_id;
	}

	/**
	 * Appends a withdrawal for a person reference if the latest row is a grant (atomic check in the
	 * INSERT … SELECT); the row keeps the text version of that grant.
	 *
	 * @return int Log id, 0 when nothing was withdrawn (not granted).
	 */
	private static function withdraw_hash( $hash, $source, array $ctx = array() ) {
		global $wpdb;
		$current = self::latest( $hash );
		if ( ! $current || Consents::GRANTED !== $current->action ) { return 0; }
		$table = $wpdb->prefix . 'wpcap_consent_log';
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (ticket_id,order_id,field_id,field_key,text_id,text_version,action,source,locale,subject_hash,ip_hash,actor_user_id,note,created_at) SELECT 0,0,0,%s,%d,%s,'withdrawn',%s,%s,%s,%s,%d,%s,%s FROM DUAL WHERE ( SELECT x.action FROM %i x WHERE x.ticket_id=0 AND x.field_id=0 AND x.field_key=%s AND x.subject_hash=%s ORDER BY x.log_id DESC LIMIT 1 )='granted'",
			$table, self::FIELD_KEY, (int) $current->text_id, (string) $current->text_version, substr( sanitize_key( (string) $source ), 0, 24 ), (string) $current->locale, (string) $hash,
			(string) ( $ctx['ip_hash'] ?? '' ), function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0, Text::cut( sanitize_text_field( (string) ( $ctx['note'] ?? '' ) ), 190 ), Clock::mysql(),
			$table, self::FIELD_KEY, (string) $hash
		) );
		if ( 1 !== (int) $inserted ) { return 0; }
		$log_id = (int) $wpdb->insert_id;
		self::changed( $log_id );
		return $log_id;
	}

	/**
	 * Withdraws the marketing consent of an e-mail address (idempotent: true also when there is none).
	 *
	 * @param array $args source (default "api"), note.
	 * @return true|\WP_Error
	 */
	public static function withdraw( $email, array $args = array() ) {
		$email = is_string( $email ) ? trim( $email ) : '';
		$hash = Consents::subject_hash( $email );
		if ( '' === $hash ) {
			return new \WP_Error( 'wpcap_marketing_invalid_email', __( 'Bitte eine gültige E-Mail-Adresse angeben.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		if ( ! Consents::ready() ) { return true; }
		$source = sanitize_key( (string) ( $args['source'] ?? 'api' ) );
		self::withdraw_hash( $hash, '' !== $source ? $source : 'api', array( 'note' => (string) ( $args['note'] ?? '' ) ) );
		return true;
	}

	/**
	 * Withdraws every marketing consent of a WordPress user (hashes_for_user()).
	 *
	 * @return int Number of withdrawn consents.
	 */
	public static function withdraw_for_user( $user_id, $source, array $ctx = array() ) {
		$count = 0;
		foreach ( self::hashes_for_user( $user_id ) as $hash ) {
			if ( self::withdraw_hash( $hash, $source, $ctx ) ) { ++$count; }
		}
		return $count;
	}

	/** Audit entry (person reference shortened, never the address) and action wpcap_marketing_consent_changed. */
	private static function changed( $log_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE log_id=%d', $wpdb->prefix . 'wpcap_consent_log', absint( $log_id ) ) );
		if ( ! $row ) { return; }
		$granted = Consents::GRANTED === $row->action;
		Audit::record( $granted ? 'marketing_consent_granted' : 'marketing_consent_withdrawn', 'marketing_consent', (int) $row->log_id, array( 'order_id' => (int) $row->order_id, 'source' => (string) $row->source, 'subject' => substr( (string) $row->subject_hash, 0, 16 ), 'text_version' => substr( (string) $row->text_version, 0, 16 ) ) );
		$context = array(
			'log_id' => (int) $row->log_id,
			'order_id' => (int) $row->order_id,
			'source' => (string) $row->source,
			'locale' => (string) $row->locale,
			'text_version' => (string) $row->text_version,
			'at' => (string) $row->created_at,
		);
		/** Marketing consent granted or withdrawn (after the change). Arguments: keyed e-mail hash, granted, context. */
		do_action( 'wpcap_marketing_consent_changed', (string) $row->subject_hash, $granted, $context );
	}

	/* ------------------------------------------------------------------ Order portal */

	/** Nonce action of the portal form (bound to the order). */
	private static function nonce_action( $order ) {
		return 'wpcap_marketing_' . sanitize_key( (string) $order->public_id );
	}

	/**
	 * Withdrawal posted from the order portal (access verified by the caller): the buyer's address.
	 *
	 * @return string|\WP_Error 'withdrawn'.
	 */
	public static function handle_portal_post( $order, array $post ) {
		$nonce = sanitize_text_field( (string) ( $post['_wpcap_marketing_nonce'] ?? '' ) );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $order ) ) ) {
			return new \WP_Error( 'wpcap_consent_nonce', __( 'Die Sitzung ist abgelaufen. Bitte lade die Seite neu und versuche es erneut.', 'pass-captain' ), array( 'status' => 403 ) );
		}
		if ( 'withdraw' !== sanitize_key( (string) ( $post['wpcap_marketing_op'] ?? '' ) ) ) {
			return new \WP_Error( 'wpcap_marketing_invalid', __( 'Diese Einwilligung gibt es für diese Bestellung nicht.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$hash = Consents::subject_hash( (string) $order->customer_email );
		if ( '' === $hash ) {
			return new \WP_Error( 'wpcap_marketing_invalid', __( 'Diese Einwilligung gibt es für diese Bestellung nicht.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		self::withdraw_hash( $hash, 'portal', array( 'ip_hash' => Consents::ip_hash( Orders::client_ip() ) ) );
		return 'withdrawn';
	}

	/**
	 * Portal card with the state of the buyer's marketing consent and the button "Werbe-E-Mails abbestellen"
	 * ('' when the address has no marketing record).
	 */
	public static function portal_html( $order, $flag = '' ) {
		if ( ! Consents::ready() ) { return ''; }
		$row = self::latest( Consents::subject_hash( (string) ( $order->customer_email ?? '' ) ) );
		if ( ! $row ) { return ''; }
		$granted = Consents::GRANTED === $row->action;
		$html = '<section class="card" id="wpcap-marketing" aria-labelledby="wpcap-marketing-title"><h2 id="wpcap-marketing-title">' . esc_html__( 'Werbe-E-Mails', 'pass-captain' ) . '</h2>';
		if ( 'withdrawn' === $flag ) {
			$html .= '<p role="status"><strong>' . esc_html__( 'Du erhältst ab jetzt keine Werbe-E-Mails mehr von uns. E-Mails zu deinen Bestellungen bekommst du weiterhin.', 'pass-captain' ) . '</strong></p>';
		} elseif ( 'error' === $flag ) {
			$html .= '<p role="status"><strong>' . esc_html__( 'Die Abmeldung hat nicht geklappt. Bitte lade die Seite neu und versuche es erneut.', 'pass-captain' ) . '</strong></p>';
		}
		if ( $granted ) {
			/* translators: %s: date and time */
			$html .= '<p>' . esc_html( sprintf( __( 'Du hast am %s eingewilligt, per E-Mail über künftige Veranstaltungen informiert zu werden.', 'pass-captain' ), Frontend\Format::site_datetime( $row->created_at ) ) ) . '</p>';
			$html .= '<form method="post" class="wpcap-marketing-form"><input type="hidden" name="_wpcap_marketing_nonce" value="' . esc_attr( wp_create_nonce( self::nonce_action( $order ) ) ) . '"><input type="hidden" name="wpcap_marketing_op" value="withdraw">';
			$html .= '<button type="submit" class="danger">' . esc_html__( 'Werbe-E-Mails abbestellen', 'pass-captain' ) . '</button></form>';
		} else {
			$html .= '<p>' . esc_html__( 'Du erhältst keine Werbe-E-Mails von uns, nur E-Mails zu deinen Bestellungen.', 'pass-captain' ) . '</p>';
		}
		return $html . '</section>';
	}

	/* ------------------------------------------------------------------ Privacy */

	public static function register_exporter( $exporters ) {
		$exporters['pass-captain-marketing'] = array( 'exporter_friendly_name' => __( 'Pass Captain Werbe-Einwilligung', 'pass-captain' ), 'callback' => array( __CLASS__, 'export' ) );
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['pass-captain-marketing'] = array( 'eraser_friendly_name' => __( 'Pass Captain Werbe-Einwilligung', 'pass-captain' ), 'callback' => array( __CLASS__, 'erase' ) );
		return $erasers;
	}

	/** Personal data exporter: every grant and withdrawal of the address with text, version, language, source and time. */
	public static function export( $email_address, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- exporter callback signature; one page holds every row of the address.
		global $wpdb;
		$hash = Consents::subject_hash( sanitize_email( (string) $email_address ) );
		if ( '' === $hash || ! Consents::ready() ) { return array( 'data' => array(), 'done' => true ); }
		$p = $wpdb->prefix;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.*,o.public_id AS order_public_id,COALESCE(ct.label,\'\') AS label FROM %i l LEFT JOIN %i ct ON ct.text_id=l.text_id LEFT JOIN %i o ON o.order_id=l.order_id WHERE l.ticket_id=0 AND l.field_id=0 AND l.field_key=%s AND l.subject_hash=%s ORDER BY l.log_id', $p . 'wpcap_consent_log', $p . 'wpcap_consent_texts', $p . 'wpcap_orders', self::FIELD_KEY, $hash ) );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id' => 'pass-captain-marketing',
				'group_label' => __( 'Pass Captain Werbe-Einwilligung', 'pass-captain' ),
				'item_id' => 'marketing-' . (int) $row->log_id,
				'data' => array(
					array( 'name' => __( 'Aktion', 'pass-captain' ), 'value' => Consents::GRANTED === $row->action ? __( 'erteilt', 'pass-captain' ) : __( 'widerrufen', 'pass-captain' ) ),
					array( 'name' => __( 'Zeitpunkt (UTC)', 'pass-captain' ), 'value' => (string) $row->created_at ),
					array( 'name' => __( 'Einwilligungstext', 'pass-captain' ), 'value' => (string) $row->label ),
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
	 * Personal data eraser: ends a granted consent (source privacy_erasure), then removes the person
	 * reference (e-mail hash, IP hash, note) from every row of the address. The minimal proof (text version,
	 * action, source, time) stays without reference to the person (E-17: anonymise instead of delete).
	 */
	public static function erase( $email_address, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- eraser callback signature; one statement covers every row.
		global $wpdb;
		$hash = Consents::subject_hash( sanitize_email( (string) $email_address ) );
		if ( '' === $hash || ! Consents::ready() ) { return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ); }
		self::withdraw_hash( $hash, 'privacy_erasure' );
		$removed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject_hash='',ip_hash='',note='' WHERE ticket_id=0 AND field_id=0 AND field_key=%s AND subject_hash=%s", $wpdb->prefix . 'wpcap_consent_log', self::FIELD_KEY, $hash ) );
		return array( 'items_removed' => $removed, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/**
	 * Retention (Privacy\Retention::HOOK): a person whose latest marketing row is a withdrawal older than the
	 * statutory order retention (setting retention_order_years, the period of the buyer data in orders) loses
	 * the reference in all rows. Granted consents stay as long as they are in force.
	 *
	 * @param int|null $now UNIX time (tests).
	 * @return int Rows anonymised.
	 */
	/** Retention hook (action callbacks return nothing); see retention(). */
	public static function on_retention() {
		self::retention();
	}

	public static function retention( $now = null ) {
		global $wpdb;
		$years = Privacy\Retention::order_years();
		if ( $years < 1 || ! Consents::ready() ) { return 0; }
		$now = is_numeric( $now ) ? (int) $now : Clock::now();
		$cutoff = Privacy\Retention::order_cutoff( $now, $years );
		$table = $wpdb->prefix . 'wpcap_consent_log';
		$hashes = $wpdb->get_col( $wpdb->prepare(
			"SELECT l.subject_hash FROM %i l WHERE l.ticket_id=0 AND l.field_id=0 AND l.field_key=%s AND l.subject_hash<>'' AND l.action='withdrawn' AND l.created_at<%s AND NOT EXISTS (SELECT 1 FROM %i y WHERE y.ticket_id=0 AND y.field_id=0 AND y.field_key=%s AND y.subject_hash=l.subject_hash AND y.log_id>l.log_id) LIMIT %d",
			$table, self::FIELD_KEY, $cutoff, $table, self::FIELD_KEY, self::BATCH
		) );
		$hashes = array_values( array_unique( array_map( 'strval', (array) $hashes ) ) );
		if ( ! $hashes ) { return 0; }
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject_hash='',ip_hash='',note='' WHERE ticket_id=0 AND field_id=0 AND field_key=%s AND subject_hash IN (" . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')', array_merge( array( $table, self::FIELD_KEY ), $hashes ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholder list.
	}
}
