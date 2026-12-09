<?php
/**
 * SMS notifications with explicit opt-in: phone field + consent text in the checkout, consent record
 * (order, number, purpose, text version, source, timestamp), opt-out list (inbound STOP/START),
 * provider adapters (Twilio, generic HTTP), signature-validated delivery status and inbound
 * callbacks for both, segment counting, cost per message, monthly budget with warning and hard stop,
 * cost report in the admin; messages for reminders, reschedules and cancellations – only for
 * consenting buyers.
 */
namespace PassCaptain\Modules;

use PassCaptain\Admin\Forms;
use PassCaptain\Reminders\Placeholders;
use PassCaptain\Settings;
use PassCaptain\Sms\Costs;
use PassCaptain\Sms\HttpProvider;
use PassCaptain\Sms\Service;
use PassCaptain\Sms\TwilioProvider;
use PassCaptain\Sms\Verification;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Sms {
	/** SET-PC-27: settings page of the module (wpcap_manage_settings; administrators always). */
	const CAP = \PassCaptain\SettingsAccess::CAP;
	const PAGE = 'wpcap-sms';

	public static function register() {
		add_filter( 'wpcap_checkout_payload_keys', array( __CLASS__, 'payload_keys' ) );
		add_action( 'wpcap_checkout_form_fields', array( __CLASS__, 'render_checkout_fields' ), 20, 2 );
		add_action( 'wpcap_order_creating', array( __CLASS__, 'store_consent' ), 10, 4 );
		add_filter( 'wpcap_checkout_error_messages', array( __CLASS__, 'error_messages' ) );
		// Priority 5: before core revokes the tickets (OccurrenceCancellation runs at 10).
		add_action( 'wpcap_occurrence_cancelled', array( __CLASS__, 'occurrence_cancelled' ), 5, 1 );
		add_action( 'wpcap_occurrence_rescheduled', array( __CLASS__, 'occurrence_rescheduled' ), 10, 3 );
		add_action( 'wpcap_process_messages', array( Service::class, 'process_due' ), 20, 0 );
		add_filter( 'wpcap_sms_skip_reason', array( __CLASS__, 'skip_reason' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Priority 5 + prepended: runs before the core eraser anonymises the buyer e-mail.
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ), 5 );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ), 5 );
		// Consent ends with the order: no further messages after cancellation, refund or revocation.
		add_action( 'wpcap_order_cancelled', array( Service::class, 'retire' ), 20, 1 );
		add_action( 'wpcap_ticket_revoked', array( __CLASS__, 'ticket_revoked' ), 20, 2 );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_twiml' ), 10, 4 );
	}

	public static function schema( $prefix, $charset ) {
		return array(
			"CREATE TABLE {$prefix}wpcap_sms_consents (
				consent_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint(20) unsigned NOT NULL,
				phone varchar(20) NOT NULL DEFAULT '',
				purpose varchar(32) NOT NULL,
				text_version char(16) NOT NULL,
				consented_at datetime NOT NULL,
				withdrawn_at datetime NULL,
				retired_at datetime NULL,
				verification varchar(20) NOT NULL DEFAULT 'legacy',
				verified_at datetime NULL,
				source varchar(32) NOT NULL DEFAULT 'checkout',
				withdrawn_source varchar(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (consent_id),
				UNIQUE KEY order_purpose (order_id,purpose),
				KEY phone (phone,consented_at)
			) ENGINE=InnoDB $charset;",
			"CREATE TABLE {$prefix}wpcap_sms_verifications (
				verification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_hash char(64) NOT NULL,
				phone varchar(20) NOT NULL,
				code_hash char(64) NOT NULL DEFAULT '',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				sends smallint(5) unsigned NOT NULL DEFAULT 0,
				expires_at datetime NOT NULL,
				last_sent_at datetime NOT NULL,
				verified_at datetime NULL,
				used_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (verification_id),
				UNIQUE KEY token_hash (token_hash),
				KEY created_at (created_at)
			) ENGINE=InnoDB $charset;",
			"CREATE TABLE {$prefix}wpcap_sms_messages (
				message_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				dedupe_key char(64) NOT NULL,
				consent_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				occurrence_id bigint(20) unsigned NOT NULL DEFAULT 0,
				purpose varchar(32) NOT NULL,
				body text NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'queued',
				provider varchar(32) NOT NULL DEFAULT '',
				provider_ref varchar(64) NOT NULL DEFAULT '',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				send_at datetime NOT NULL,
				locked_at datetime NULL,
				last_error varchar(190) NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				segments smallint(5) unsigned NOT NULL DEFAULT 0,
				encoding varchar(8) NOT NULL DEFAULT '',
				country varchar(8) NOT NULL DEFAULT '',
				cost decimal(12,5) NULL,
				cost_currency char(3) NOT NULL DEFAULT '',
				cost_source varchar(16) NOT NULL DEFAULT '',
				sent_at datetime NULL,
				status_at datetime NULL,
				PRIMARY KEY  (message_id),
				UNIQUE KEY dedupe_key (dedupe_key),
				KEY due (status,send_at),
				KEY provider_ref (provider,provider_ref),
				KEY order_id (order_id),
				KEY sent_at (sent_at)
			) ENGINE=InnoDB $charset;",
			"CREATE TABLE {$prefix}wpcap_sms_optouts (
				phone_hash char(64) NOT NULL,
				source varchar(32) NOT NULL DEFAULT '',
				opted_out_at datetime NOT NULL,
				PRIMARY KEY  (phone_hash)
			) ENGINE=InnoDB $charset;",
		);
	}

	public static function settings_defaults() {
		return array(
			'sms' => array(
				'provider' => '',
				// PRIV-16: the opt-in needs the number confirmed with an SMS code (default on).
				'verify_phone' => 1,
				'consent_text' => __( 'Ja, ich möchte Erinnerungen und Informationen zu Terminänderungen und Absagen dieser Bestellung per SMS erhalten. Die Einwilligung kann jederzeit widerrufen werden.', 'pass-captain' ),
				'default_country_code' => '+49',
				// Only numbers of these countries (and, for AT/DE/CH, only mobile ranges) are accepted.
				'allowed_prefixes' => '+43,+49,+41',
				'twilio_from' => '',
				'http_endpoint' => '',
				'http_auth_header' => 'Authorization',
				'http_content_type' => 'json',
				'http_body_template' => HttpProvider::DEFAULT_TEMPLATE,
				/* translators: Keep the placeholders {event}, {date}, {time} unchanged. */
				'cancel_body' => __( 'Abgesagt: {event} am {date} um {time}. Dein Ticket ist ungültig; Infos zur Erstattung per E-Mail.', 'pass-captain' ),
				// phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- translators note listing placeholders, not code.
				/* translators: Keep the placeholders {event}, {date}, {time}, {timezone}, {old_date}, {refund_note} unchanged. */
				'reschedule_body' => __( 'Neuer Termin: {event} findet am {date} um {time} ({timezone}) statt (bisher {old_date}). Dein Ticket bleibt gültig.{refund_note}', 'pass-captain' ),
				'http_signature_header' => 'X-Signature',
				// Replay protection of the HTTP callbacks (A366): signed Unix timestamp, optionally required.
				'http_timestamp_header' => 'X-Timestamp',
				'http_require_timestamp' => 0,
				// Costs: accounting currency, price per segment by destination prefix, fallback price.
				'currency' => 'EUR',
				'prices' => '',
				'price_default' => '',
				// Monthly budget in the currency ('' or 0 = no limit), warning threshold in percent, hard stop.
				'budget_monthly' => '',
				'budget_warn_percent' => 80,
				'budget_hard_stop' => 1,
			),
			// Scalar secrets so that constants/env vars (WPCAP_TWILIO_AUTH_TOKEN …) work; the values are kept in the encrypted store (Secrets).
			'twilio_account_sid' => '',
			'twilio_auth_token' => '',
			'sms_http_secret' => '',
			'sms_http_webhook_secret' => '',
		);
	}

	/** Settings register entries of this module (SET-PC-01, SettingsSchema). */
	public static function settings_schema() {
		return array(
			'sms' => array( 'type' => 'group', 'label' => __( 'SMS', 'pass-captain' ), 'help' => __( 'SMS-Anbieter, Einwilligungstext, erlaubte Vorwahlen, Nachrichtentexte und Kostenbudget.', 'pass-captain' ), 'page' => 'wpcap-sms', 'sanitize' => array( __CLASS__, 'sanitize_settings' ), 'fields' => array( 'http_endpoint' => array( 'type' => 'url', 'label' => __( 'Endpunkt (HTTPS)', 'pass-captain' ) ), 'default_country_code' => array( 'type' => 'text', 'label' => __( 'Standard-Ländervorwahl', 'pass-captain' ) ), 'budget_warn_percent' => array( 'type' => 'int', 'min' => 1, 'max' => 100, 'label' => __( 'Warnung ab (Prozent)', 'pass-captain' ) ), 'http_content_type' => array( 'type' => 'choice', 'options' => array( 'json' => 'JSON', 'form' => 'Form' ), 'label' => __( 'SMS', 'pass-captain' ) ) ) ),
			'twilio_account_sid' => array( 'type' => 'text', 'sanitize' => array( __CLASS__, 'sanitize_account_sid' ), 'label' => __( 'Twilio Account SID', 'pass-captain' ), 'help' => __( 'Kennung des Twilio-Kontos (kein Geheimnis; der Auth Token wird verschlüsselt gespeichert).', 'pass-captain' ), 'page' => 'wpcap-sms' ),
			'twilio_auth_token' => array( 'type' => 'secret', 'label' => __( 'Twilio Auth Token', 'pass-captain' ), 'help' => __( 'Zugangsschlüssel des Twilio-Kontos; wird verschlüsselt gespeichert.', 'pass-captain' ), 'page' => 'wpcap-sms' ),
			'sms_http_secret' => array( 'type' => 'secret', 'label' => __( 'Zugangsdaten des SMS-Gateways', 'pass-captain' ), 'help' => __( 'Zugangsdaten für den HTTP-SMS-Anbieter; werden verschlüsselt gespeichert.', 'pass-captain' ), 'page' => 'wpcap-sms' ),
			'sms_http_webhook_secret' => array( 'type' => 'secret', 'label' => __( 'Signaturschlüssel der Zustellberichte', 'pass-captain' ), 'help' => __( 'Prüft die Signatur eingehender Zustellberichte des HTTP-SMS-Anbieters.', 'pass-captain' ), 'page' => 'wpcap-sms' ),
		);
	}

	public static function admin_pages() {
		return array( array( self::PAGE, __( 'SMS', 'pass-captain' ), self::CAP, array( __CLASS__, 'render_admin' ) ) );
	}

	public static function admin_handlers() {
		return array(
			'wpcap_sms_save' => array( __CLASS__, 'handle_save' ),
			'wpcap_sms_release_held' => array( __CLASS__, 'handle_release_held' ),
		);
	}

	public static function register_routes() {
		register_rest_route( 'pass-captain/v1', '/sms/twilio/status', array(
			'methods' => 'POST',
			'callback' => array( Service::class, 'twilio_status' ),
			// Authenticity: X-Twilio-Signature is validated in the callback.
			'permission_callback' => '__return_true',
		) );
		// Number verification for the checkout opt-in (PRIV-16). Public like the checkout itself; protected by
		// same-origin check, rate limits per number/address/site, attempt limit and the verification token.
		register_rest_route( 'pass-captain/v1', '/sms/verify/request', array(
			'methods' => 'POST',
			'callback' => array( Verification::class, 'rest_request' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'pass-captain/v1', '/sms/verify/confirm', array(
			'methods' => 'POST',
			'callback' => array( Verification::class, 'rest_confirm' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'pass-captain/v1', '/sms/twilio/inbound', array(
			'methods' => 'POST',
			'callback' => array( Service::class, 'twilio_inbound' ),
			// Authenticity: X-Twilio-Signature is validated in the callback.
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'pass-captain/v1', '/sms/http/status', array(
			'methods' => 'POST',
			'callback' => array( Service::class, 'http_status' ),
			// Authenticity: HMAC-SHA256 body signature (sms_http_webhook_secret) is validated in the callback.
			'permission_callback' => '__return_true',
		) );
		register_rest_route( 'pass-captain/v1', '/sms/http/inbound', array(
			'methods' => 'POST',
			'callback' => array( Service::class, 'http_inbound' ),
			// Authenticity: HMAC-SHA256 body signature (sms_http_webhook_secret) is validated in the callback.
			'permission_callback' => '__return_true',
		) );
	}

	/** Twilio expects TwiML from the inbound webhook: answer with an empty <Response/> (no auto-reply). */
	public static function serve_twiml( $served, $result = null, $request = null, $server = null ) {
		if ( $served || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || '/pass-captain/v1/sms/twilio/inbound' !== $request->get_route() ) { return $served; }
		if ( is_object( $result ) && method_exists( $result, 'get_status' ) && $result->get_status() >= 400 ) { return $served; }
		if ( ! headers_sent() ) { header( 'Content-Type: text/xml; charset=utf-8' ); }
		echo '<?xml version="1.0" encoding="UTF-8"?><Response></Response>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant TwiML.
		return true;
	}

	/** Retires the consent when an order has no valid tickets left (refund, revocation, cancellation). */
	public static function ticket_revoked( $ticket_id, $reason = '' ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$order_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM %i WHERE ticket_id=%d', $p . 'wpcap_tickets', absint( $ticket_id ) ) );
		if ( ! $order_id || ! $wpdb->get_var( $wpdb->prepare( 'SELECT consent_id FROM %i WHERE order_id=%d AND retired_at IS NULL AND withdrawn_at IS NULL', $p . 'wpcap_sms_consents', $order_id ) ) ) { return false; }
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND status IN ('valid','checked_in')", $p . 'wpcap_tickets', $order_id ) );
		return $left ? false : Service::retire( $order_id );
	}

	/* ------------------------------------------------------------------ Checkout */

	public static function payload_keys( $keys ) {
		return array_merge( (array) $keys, array( 'sms_phone', 'sms_consent', 'sms_verification' ) );
	}

	public static function error_messages( $messages ) {
		$messages['sms_phone_not_allowed'] = __( 'SMS-Benachrichtigungen sind nur für Mobilnummern aus den unterstützten Ländern möglich. Bitte deaktiviere die SMS-Benachrichtigung oder nutze eine andere Nummer.', 'pass-captain' );
		$messages['sms_rate_limited'] = __( 'Für diese Mobilnummer wurden zu viele SMS-Anmeldungen erstellt. Bitte versuche es später erneut oder bestelle ohne SMS-Benachrichtigung.', 'pass-captain' );
		$messages['sms_verification_required'] = __( 'Bitte bestätige deine Mobilnummer mit dem per SMS gesendeten Code oder deaktiviere die SMS-Benachrichtigung.', 'pass-captain' );
		$messages['sms_opted_out'] = __( 'Für diese Mobilnummer wurden SMS mit STOP abbestellt. Antworte START auf eine unserer SMS, um sie wieder zu erhalten, oder bestelle ohne SMS-Benachrichtigung.', 'pass-captain' );
		$messages['sms_phone_invalid'] = __( 'Bitte gib eine gültige Mobilnummer an (z. B. +49 151 23456789) oder deaktiviere die SMS-Benachrichtigung.', 'pass-captain' );
		return $messages;
	}

	public static function render_checkout_fields( $event = null, $types = null ) {
		if ( ! Service::enabled() || '' === Service::consent_text() ) { return; }
		static $enqueued = false;
		if ( ! $enqueued && function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'wpcap-sms-checkout', WPCAP_URL . 'assets/sms/checkout-sms.js', array(), WPCAP_VERSION, true );
			wp_localize_script( 'wpcap-sms-checkout', 'WPCAP_SMS', self::checkout_config() );
			$enqueued = true;
		}
		$id = 'wpcap-sms-' . ( is_object( $event ) ? (int) $event->occurrence_id : 0 );
		// A504: the same date can appear in several listings of one page – ids must stay unique.
		for ( $base = $id, $n = 2; ! \PassCaptain\Frontend\EventCard::claim_anchor( $id ); ++$n ) { $id = $base . '-' . $n; }
		echo '<fieldset class="wpcap-sms"><legend>' . esc_html__( 'SMS-Benachrichtigung (optional)', 'pass-captain' ) . '</legend>';
		echo '<label for="' . esc_attr( $id ) . '-consent" class="wpcap-terms"><input type="checkbox" id="' . esc_attr( $id ) . '-consent" name="sms_consent" value="1"> ' . esc_html( Service::consent_text() ) . '</label>';
		echo '<label for="' . esc_attr( $id ) . '-phone">' . esc_html__( 'Mobilnummer', 'pass-captain' ) . ' <input type="tel" id="' . esc_attr( $id ) . '-phone" name="sms_phone" autocomplete="tel" inputmode="tel" maxlength="20"></label>';
		if ( Verification::required() ) {
			// PRIV-16: the number is confirmed with a code before the order (assets/sms/checkout-sms.js).
			echo '<div class="wpcap-sms-verify" hidden><p class="description">' . esc_html__( 'Wir senden dir einen 6-stelligen Code per SMS, um die Nummer zu bestätigen. Erst danach erhältst du SMS-Benachrichtigungen.', 'pass-captain' ) . '</p>';
			echo '<button type="button" class="wpcap-sms-send">' . esc_html__( 'Code per SMS senden', 'pass-captain' ) . '</button> ';
			echo '<label for="' . esc_attr( $id ) . '-code">' . esc_html__( 'Bestätigungscode', 'pass-captain' ) . ' <input type="text" id="' . esc_attr( $id ) . '-code" name="sms_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" size="8"></label> ';
			echo '<button type="button" class="wpcap-sms-confirm">' . esc_html__( 'Code bestätigen', 'pass-captain' ) . '</button>';
			echo '<input type="hidden" name="sms_verification" value=""><p class="wpcap-sms-status" role="status" aria-live="polite"></p></div>';
		}
		echo '</fieldset>';
	}

	/** Script configuration of the checkout opt-in (WPCAP_SMS). */
	public static function checkout_config() {
		return array(
			'phoneRequired' => __( 'Bitte gib für SMS-Benachrichtigungen eine Mobilnummer an.', 'pass-captain' ),
			'verify' => Verification::required(),
			'requestUrl' => rest_url( 'pass-captain/v1/sms/verify/request' ),
			'confirmUrl' => rest_url( 'pass-captain/v1/sms/verify/confirm' ),
			'strings' => array(
				'sending' => __( 'Code wird gesendet …', 'pass-captain' ),
				/* translators: %s: masked phone number */
				'sent' => __( 'Code an %s gesendet. Bitte gib ihn ein.', 'pass-captain' ),
				'checking' => __( 'Code wird geprüft …', 'pass-captain' ),
				'verified' => __( 'Mobilnummer bestätigt.', 'pass-captain' ),
				'codeRequired' => __( 'Bitte gib den 6-stelligen Code ein.', 'pass-captain' ),
				'verifyRequired' => __( 'Bitte bestätige deine Mobilnummer mit dem per SMS gesendeten Code oder deaktiviere die SMS-Benachrichtigung.', 'pass-captain' ),
				'failed' => __( 'Das hat nicht geklappt. Bitte versuche es erneut.', 'pass-captain' ),
			),
		);
	}

	/**
	 * wpcap_order_creating: store consent; a number without consent is discarded. With code
	 * verification on (PRIV-16) the payload must carry a verified token for exactly this number.
	 */
	public static function store_consent( $order_id, $selected = array(), $payload = array(), $internal = array() ) {
		if ( ! \PassCaptain\Http::accepted( $payload['sms_consent'] ?? null ) || ! empty( $internal['external'] ) || ! Service::enabled() ) { return; }
		$phone = Service::normalize_phone( is_scalar( $payload['sms_phone'] ?? null ) ? $payload['sms_phone'] : '' );
		if ( '' === $phone ) { throw new \RuntimeException( 'sms_phone_invalid' ); }
		if ( ! Service::number_allowed( $phone ) ) { throw new \RuntimeException( 'sms_phone_not_allowed' ); }
		// The number sent STOP: a ticked checkbox does not override the opt-out (START does).
		if ( Service::is_opted_out( $phone ) ) { throw new \RuntimeException( 'sms_opted_out' ); }
		// Abuse protection: third-party numbers and cost pumping (in addition to the code verification).
		if ( Service::recent_consents_for_number( $phone ) >= (int) apply_filters( 'wpcap_sms_number_daily_limit', 3 ) ) { throw new \RuntimeException( 'sms_rate_limited' ); }
		$verified_at = null;
		if ( Verification::required() ) {
			$token = is_scalar( $payload['sms_verification'] ?? null ) ? (string) $payload['sms_verification'] : '';
			$verified_at = Verification::consume( $token, $phone, $order_id );
			if ( null === $verified_at ) { throw new \RuntimeException( 'sms_verification_required' ); }
		}
		if ( ! \PassCaptain\RateLimit::allow( 'sms_consent|' . \PassCaptain\RateLimit::client(), (int) apply_filters( 'wpcap_sms_ip_hourly_limit', 10 ), HOUR_IN_SECONDS ) ) { throw new \RuntimeException( 'sms_rate_limited' ); }
		Service::record_consent( $order_id, $phone, null, null === $verified_at ? Service::UNVERIFIED : Service::VERIFIED, $verified_at );
		if ( null !== $verified_at ) {
			// Proof of the confirmed number next to the consent record (consented_at/verified_at in the table).
			\PassCaptain\Audit::record( 'sms_consent_verified', 'order', absint( $order_id ), array( 'method' => 'sms_code', 'verified_at' => $verified_at, 'text_version' => Service::consent_version() ) );
		}
	}

	/** Human readable verification state of a consent row (admin, privacy export). */
	public static function verification_label( $consent ) {
		$state = (string) ( $consent->verification ?? Service::LEGACY );
		if ( Service::VERIFIED === $state ) {
			/* translators: %s: UTC time */
			return sprintf( __( 'per SMS-Code bestätigt (%s UTC)', 'pass-captain' ), (string) ( $consent->verified_at ?? '' ) );
		}
		return Service::LEGACY === $state ? __( 'unverifiziert (Altbestand)', 'pass-captain' ) : __( 'unverifiziert (ohne Code erfasst)', 'pass-captain' );
	}

	/* ------------------------------------------------------------------ Change messages */

	/** Orders with valid tickets for an occurrence. */
	private static function orders_for_occurrence( $occurrence_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT t.order_id FROM %i t INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i c ON c.order_id=t.order_id AND c.withdrawn_at IS NULL WHERE tt.occurrence_id=%d AND t.status='valid' AND t.refunded=0", $p . 'wpcap_tickets', $p . 'wpcap_ticket_types', $p . 'wpcap_sms_consents', absint( $occurrence_id ) ) ) );
	}

	private static function occurrence( $occurrence_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT o.*,e.name AS event_name FROM %i o INNER JOIN %i e ON e.event_id=o.event_id WHERE o.occurrence_id=%d', $p . 'wpcap_occurrences', $p . 'wpcap_events', absint( $occurrence_id ) ) );
	}

	public static function occurrence_cancelled( $occurrence_id ) {
		$occ = self::occurrence( $occurrence_id );
		$s = (array) Settings::get( 'sms' );
		if ( ! $occ || '' === trim( (string) ( $s['cancel_body'] ?? '' ) ) ) { return 0; }
		$body = Placeholders::render( $s['cancel_body'], Placeholders::occurrence_vars( $occ ) );
		$count = 0;
		foreach ( self::orders_for_occurrence( $occurrence_id ) as $order_id ) {
			if ( true === Service::enqueue( 'sms|cancel|' . (int) $occurrence_id . '|' . $order_id, $order_id, $occurrence_id, 'cancellation', $body ) ) { ++$count; }
		}
		return $count;
	}

	public static function occurrence_rescheduled( $occurrence_id, $old_starts_at = '', $new_starts_at = '' ) {
		$occ = self::occurrence( $occurrence_id );
		$s = (array) Settings::get( 'sms' );
		if ( ! $occ || $old_starts_at === $new_starts_at || '' === trim( (string) ( $s['reschedule_body'] ?? '' ) ) ) { return 0; }
		$vars = Placeholders::occurrence_vars( $occ );
		$old = (object) array( 'starts_at' => $old_starts_at, 'timezone' => $occ->timezone, 'location' => '', 'event_name' => '', 'occurrence_id' => $occ->occurrence_id );
		$old_vars = Placeholders::occurrence_vars( $old );
		$vars['old_date'] = $old_vars['date'] . ' ' . $old_vars['time'];
		// Refund request in the order portal with deadline (RescheduleRefunds); '' when switched off.
		$vars['refund_note'] = \PassCaptain\RescheduleRefunds::sms_note( (string) $occ->starts_at, (string) $occ->timezone );
		$body = Placeholders::render( $s['reschedule_body'], $vars );
		$count = 0;
		foreach ( self::orders_for_occurrence( $occurrence_id ) as $order_id ) {
			if ( true === Service::enqueue( 'sms|reschedule|' . (int) $occurrence_id . '|' . $new_starts_at . '|' . $order_id, $order_id, $occurrence_id, 'reschedule', $body ) ) { ++$count; }
		}
		return $count;
	}

	/** Reminders are dropped at send time when tickets or the occurrence are no longer valid. */
	public static function skip_reason( $reason, $row = null ) {
		if ( '' !== $reason || ! is_object( $row ) || 'reminder' !== $row->purpose ) { return $reason; }
		global $wpdb;
		$p = $wpdb->prefix;
		$valid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i t INNER JOIN %i tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN %i o ON o.occurrence_id=tt.occurrence_id WHERE t.order_id=%d AND tt.occurrence_id=%d AND t.status='valid' AND t.refunded=0 AND o.status='scheduled' AND o.starts_at>%s", $p . 'wpcap_tickets', $p . 'wpcap_ticket_types', $p . 'wpcap_occurrences', (int) $row->order_id, (int) $row->occurrence_id, \PassCaptain\Clock::mysql() ) );
		return $valid ? '' : 'not_valid_anymore';
	}

	/* ------------------------------------------------------------------ Privacy */

	/** Listed first (WordPress runs erasers in array order), so it sees the original buyer e-mail. */
	public static function register_eraser( $erasers ) {
		return array_merge( array( 'wpcap-sms' => array( 'eraser_friendly_name' => __( 'Pass Captain SMS-Einwilligungen', 'pass-captain' ), 'callback' => array( __CLASS__, 'erase' ) ) ), (array) $erasers );
	}

	public static function register_exporter( $exporters ) {
		$exporters['wpcap-sms'] = array( 'exporter_friendly_name' => __( 'Pass Captain SMS-Einwilligungen', 'pass-captain' ), 'callback' => array( __CLASS__, 'export' ) );
		return $exporters;
	}

	/** Consents per exporter/eraser page (A196: one person may have thousands of orders). */
	const PRIVACY_PAGE = 100;

	/**
	 * Consents of orders bought with this e-mail. Also matches orders the core eraser already
	 * anonymised (deterministic replacement deleted+{sha256(email|order_id)[0..24]}@invalid.example),
	 * so the result does not depend on the eraser order.
	 *
	 * @param string $email   E-mail address.
	 * @param int    $offset  Rows to skip.
	 * @param bool   $pending Only consents that still hold a number or are not withdrawn (eraser).
	 */
	private static function consents_for_email( $email, $offset = 0, $pending = false ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$email = sanitize_email( $email );
		if ( '' === $email ) { return array(); }
		$open = $pending ? " AND (c.withdrawn_at IS NULL OR c.phone<>'')" : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $open is a literal.
		return $wpdb->get_results( $wpdb->prepare( "SELECT c.* FROM %i c INNER JOIN %i o ON o.order_id=c.order_id WHERE (o.customer_email=%s OR o.customer_email=CONCAT('deleted+',LEFT(SHA2(CONCAT(%s,'|',o.order_id),256),24),'@invalid.example'))$open ORDER BY c.consent_id LIMIT %d OFFSET %d", $p . 'wpcap_sms_consents', $p . 'wpcap_orders', $email, $email, self::PRIVACY_PAGE, max( 0, (int) $offset ) ) );
	}

	/** Eraser: withdraws up to PRIVACY_PAGE open consents per page (withdrawn ones drop out of the selection). */
	public static function erase( $email, $page = 1 ) {
		$removed = 0;
		global $wpdb;
		$open = self::consents_for_email( $email, 0, true );
		$orders = array_values( array_unique( array_map( static function ( $c ) { return (int) $c->order_id; }, $open ) ) );
		foreach ( $orders as $order_id ) {
			if ( Service::withdraw( $order_id, 'privacy_erasure' ) ) { ++$removed; }
		}
		// Message texts and provider errors of the person's orders (queued ones were skipped by the
		// withdrawal), also of consents withdrawn earlier. One statement; rows already emptied drop out.
		$p = $wpdb->prefix;
		$email = sanitize_email( $email );
		if ( '' !== $email ) {
			$removed += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i m INNER JOIN %i o ON o.order_id=m.order_id SET m.body='',m.last_error=NULL WHERE (o.customer_email=%s OR o.customer_email=CONCAT('deleted+',LEFT(SHA2(CONCAT(%s,'|',o.order_id),256),24),'@invalid.example')) AND m.status<>'sending' AND (m.body<>'' OR m.last_error IS NOT NULL)", $p . 'wpcap_sms_messages', $p . 'wpcap_orders', $email, $email ) );
		}
		// A page that changed nothing ends the run (no endless loop on rows the update cannot change).
		return array( 'items_removed' => $removed > 0, 'items_retained' => false, 'messages' => array(), 'done' => count( $open ) < self::PRIVACY_PAGE || ! $removed );
	}

	/** Exporter: PRIVACY_PAGE consents per page. */
	public static function export( $email, $page = 1 ) {
		$data = array();
		$rows = self::consents_for_email( $email, ( max( 1, absint( $page ) ) - 1 ) * self::PRIVACY_PAGE );
		foreach ( $rows as $c ) {
			$data[] = array( 'group_id' => 'wpcap-sms', 'group_label' => __( 'Pass Captain SMS-Einwilligungen', 'pass-captain' ), 'item_id' => 'sms-consent-' . (int) $c->consent_id, 'data' => array(
				array( 'name' => __( 'Mobilnummer', 'pass-captain' ), 'value' => '' !== $c->phone ? $c->phone : __( '(gelöscht)', 'pass-captain' ) ),
				array( 'name' => __( 'Zweck', 'pass-captain' ), 'value' => $c->purpose ),
				array( 'name' => __( 'Version des Einwilligungstexts', 'pass-captain' ), 'value' => $c->text_version ),
				array( 'name' => __( 'Eingewilligt (UTC)', 'pass-captain' ), 'value' => $c->consented_at ),
				array( 'name' => __( 'Bestätigung der Nummer', 'pass-captain' ), 'value' => self::verification_label( $c ) ),
				array( 'name' => __( 'Widerrufen / beendet (UTC)', 'pass-captain' ), 'value' => (string) ( $c->withdrawn_at ?? '' ) . ' / ' . (string) ( $c->retired_at ?? '' ) ),
				array( 'name' => __( 'Quelle der Einwilligung', 'pass-captain' ), 'value' => (string) ( $c->source ?? '' ) ),
				array( 'name' => __( 'Widerrufen durch', 'pass-captain' ), 'value' => (string) ( $c->withdrawn_source ?? '' ) ),
			) );
			global $wpdb;
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT message_id,purpose,status,body,send_at FROM %i WHERE consent_id=%d ORDER BY message_id LIMIT 200', $wpdb->prefix . 'wpcap_sms_messages', (int) $c->consent_id ) ) as $m ) {
				$data[] = array( 'group_id' => 'wpcap-sms', 'group_label' => __( 'Pass Captain SMS-Einwilligungen', 'pass-captain' ), 'item_id' => 'sms-message-' . (int) $m->message_id, 'data' => array(
					array( 'name' => __( 'SMS: Zweck und Status', 'pass-captain' ), 'value' => $m->purpose . ' / ' . $m->status ),
					array( 'name' => __( 'SMS: Versandzeit (UTC)', 'pass-captain' ), 'value' => (string) $m->send_at ),
					array( 'name' => __( 'SMS: Text', 'pass-captain' ), 'value' => '' !== (string) $m->body ? (string) $m->body : __( '(gelöscht)', 'pass-captain' ) ),
				) );
			}
		}
		return array( 'data' => $data, 'done' => count( $rows ) < self::PRIVACY_PAGE );
	}

	/* ------------------------------------------------------------------ Admin */

	public static function save( array $in ) {
		if ( ! \PassCaptain\SettingsAccess::can_manage() ) { return Forms::forbidden(); }
		$endpoint = trim( (string) ( $in['http_endpoint'] ?? '' ) );
		if ( '' !== $endpoint && 0 !== stripos( $endpoint, 'https://' ) ) {
			return Forms::error( 'wpcap_sms_endpoint', __( 'Der SMS-Endpunkt muss HTTPS verwenden.', 'pass-captain' ) );
		}
		if ( '' !== $endpoint ) {
			$valid = \PassCaptain\OutboundHttp::validate_url( $endpoint, array( 'context' => 'sms_http' ) );
			if ( is_wp_error( $valid ) ) { return Forms::error( 'wpcap_sms_endpoint', $valid->get_error_message() ); }
		}
		$prefix = trim( (string) ( $in['default_country_code'] ?? '' ) );
		$values = array(
			'provider' => Forms::choice( $in, 'provider', array_merge( array( '' ), array_keys( Service::providers() ) ), '' ),
			// The form posts a hidden 0 before the checkbox; a save without the key keeps the current value.
			'verify_phone' => array_key_exists( 'verify_phone', $in ) ? ( Forms::flag( $in, 'verify_phone' ) ? 1 : 0 ) : ( Verification::required() ? 1 : 0 ),
			'consent_text' => Forms::textarea( $in, 'consent_text', 1000 ),
			'default_country_code' => preg_match( '/^\+[1-9]\d{0,3}$/', $prefix ) ? $prefix : '',
			'allowed_prefixes' => implode( ',', array_filter( preg_split( '/[\s,;]+/', (string) ( $in['allowed_prefixes'] ?? '' ) ), static function ( $v ) { return 1 === preg_match( '/^\+[1-9]\d{0,3}$/', $v ); } ) ),
			'twilio_from' => preg_replace( '/[^A-Za-z0-9+ ]/', '', Forms::text( $in, 'twilio_from', 34 ) ),
			'http_endpoint' => esc_url_raw( $endpoint ),
			'http_auth_header' => preg_replace( '/[^A-Za-z0-9\-]/', '', Forms::text( $in, 'http_auth_header', 64 ) ),
			'http_content_type' => is_scalar( $in['http_content_type'] ?? null ) && '' !== (string) $in['http_content_type'] ? (string) $in['http_content_type'] : 'json',
			'http_body_template' => mb_substr( is_scalar( $in['http_body_template'] ?? null ) ? trim( (string) $in['http_body_template'] ) : '', 0, 2000 ),
			'cancel_body' => Forms::textarea( $in, 'cancel_body', 640 ),
			'reschedule_body' => Forms::textarea( $in, 'reschedule_body', 640 ),
			'http_signature_header' => preg_replace( '/[^A-Za-z0-9\-]/', '', Forms::text( $in, 'http_signature_header', 64 ) ) ?: 'X-Signature',
			'http_timestamp_header' => preg_replace( '/[^A-Za-z0-9\-]/', '', Forms::text( $in, 'http_timestamp_header', 64 ) ) ?: 'X-Timestamp',
			'http_require_timestamp' => Forms::flag( $in, 'http_require_timestamp' ) ? 1 : 0,
			'currency' => preg_match( '/^[A-Za-z]{3}$/', trim( (string) ( $in['currency'] ?? '' ) ) ) ? strtoupper( trim( (string) $in['currency'] ) ) : \PassCaptain\Localization::default_currency(), // SET-PC-08
			'prices' => Costs::sanitize_prices( is_scalar( $in['prices'] ?? null ) ? (string) $in['prices'] : '' ),
			'price_default' => self::amount_input( $in, 'price_default' ),
			'budget_monthly' => self::amount_input( $in, 'budget_monthly' ),
			'budget_warn_percent' => $in['budget_warn_percent'] ?? 80,
			'budget_hard_stop' => Forms::flag( $in, 'budget_hard_stop' ) ? 1 : 0,
		);
		$values = \PassCaptain\SettingsSchema::check_group( 'sms', $values ); // SET-PC-01: reported, not clamped.
		if ( is_wp_error( $values ) ) { return $values; }
		$update = array( 'sms' => $values );
		foreach ( array( 'twilio_auth_token', 'sms_http_secret', 'sms_http_webhook_secret' ) as $secret ) {
			if ( Forms::flag( $in, $secret . '__clear' ) ) {
				$update[ $secret ] = '';
			} elseif ( is_scalar( $in[ $secret ] ?? null ) && '' !== trim( (string) $in[ $secret ] ) ) {
				// SET-PC-P4-06: kept byte for byte; control characters or excess length are an error, nothing is saved.
				$checked = \PassCaptain\SettingsSchema::check_secret( $secret, $in[ $secret ] );
				if ( is_wp_error( $checked ) ) { return $checked; }
				$update[ $secret ] = $checked;
			}
		}
		if ( isset( $in['twilio_account_sid'] ) ) {
			$sid = self::sanitize_account_sid( $in['twilio_account_sid'] ); // SET-PC-P1-03: same check as import and WP-CLI.
			if ( is_wp_error( $sid ) ) { return $sid; }
			$update['twilio_account_sid'] = $sid;
		}
		// SET-PC-27/-30: secrets only by administrators, nothing that is locked in the network defaults.
		$allowed = \PassCaptain\SettingsAccess::check( $update );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		Settings::update( $update );
		return array( 'saved' => array_keys( $update ) );
	}

	/**
	 * Normalises the sub-values of the setting "sms" exactly as the form does (SET-PC-P4-05): the form, the
	 * import, WP-CLI and country presets all pass SettingsSchema::check_group(), which calls this. Only the
	 * submitted keys are touched; a non-public or non-HTTPS endpoint is an error.
	 *
	 * @param mixed $values  Sub-values (after the register's field checks).
	 * @param mixed $current Stored value (unused).
	 * @return array|\WP_Error
	 */
	public static function sanitize_settings( $values, $current = null ) {
		unset( $current );
		if ( ! is_array( $values ) ) { return array(); }
		$out = $values;
		$has = static function ( $key ) use ( $values ) { return array_key_exists( $key, $values ); };
		$prefix = static function ( $value ) { return 1 === preg_match( '/^\+[1-9]\d{0,3}$/', (string) $value ); };
		$header = static function ( $key, $fallback = '' ) use ( $values ) {
			$name = preg_replace( '/[^A-Za-z0-9\-]/', '', Forms::text( $values, $key, 64 ) ); // Also drops CR/LF (header injection).
			return '' !== $name ? $name : $fallback;
		};
		if ( $has( 'provider' ) ) { $out['provider'] = Forms::choice( $values, 'provider', array_merge( array( '' ), array_keys( Service::providers() ) ), '' ); }
		foreach ( array( 'verify_phone', 'http_require_timestamp', 'budget_hard_stop' ) as $flag ) {
			if ( $has( $flag ) ) { $out[ $flag ] = Forms::flag( $values, $flag ) ? 1 : 0; }
		}
		if ( $has( 'consent_text' ) ) { $out['consent_text'] = Forms::textarea( $values, 'consent_text', 1000 ); }
		if ( $has( 'default_country_code' ) ) {
			$code = is_scalar( $values['default_country_code'] ) ? trim( (string) $values['default_country_code'] ) : '';
			$out['default_country_code'] = $prefix( $code ) ? $code : '';
		}
		if ( $has( 'allowed_prefixes' ) ) {
			$out['allowed_prefixes'] = implode( ',', array_filter( preg_split( '/[\s,;]+/', is_scalar( $values['allowed_prefixes'] ) ? (string) $values['allowed_prefixes'] : '' ), $prefix ) );
		}
		if ( $has( 'twilio_from' ) ) { $out['twilio_from'] = preg_replace( '/[^A-Za-z0-9+ ]/', '', Forms::text( $values, 'twilio_from', 34 ) ); }
		if ( $has( 'http_endpoint' ) ) {
			$endpoint = is_scalar( $values['http_endpoint'] ) ? trim( (string) $values['http_endpoint'] ) : '';
			if ( '' !== $endpoint && 0 !== stripos( $endpoint, 'https://' ) ) {
				return new \WP_Error( 'wpcap_sms_endpoint', __( 'Der SMS-Endpunkt muss HTTPS verwenden.', 'pass-captain' ) );
			}
			if ( '' !== $endpoint ) {
				$valid = \PassCaptain\OutboundHttp::validate_url( $endpoint, array( 'context' => 'sms_http' ) );
				if ( is_wp_error( $valid ) ) { return new \WP_Error( 'wpcap_sms_endpoint', $valid->get_error_message() ); }
			}
			$out['http_endpoint'] = esc_url_raw( $endpoint );
		}
		if ( $has( 'http_auth_header' ) ) { $out['http_auth_header'] = $header( 'http_auth_header' ); }
		if ( $has( 'http_signature_header' ) ) { $out['http_signature_header'] = $header( 'http_signature_header', 'X-Signature' ); }
		if ( $has( 'http_timestamp_header' ) ) { $out['http_timestamp_header'] = $header( 'http_timestamp_header', 'X-Timestamp' ); }
		if ( $has( 'http_body_template' ) ) { $out['http_body_template'] = mb_substr( is_scalar( $values['http_body_template'] ) ? trim( (string) $values['http_body_template'] ) : '', 0, 2000 ); }
		foreach ( array( 'cancel_body', 'reschedule_body' ) as $body ) {
			if ( $has( $body ) ) { $out[ $body ] = Forms::textarea( $values, $body, 640 ); }
		}
		if ( $has( 'currency' ) ) {
			$currency = is_scalar( $values['currency'] ) ? trim( (string) $values['currency'] ) : '';
			$out['currency'] = preg_match( '/^[A-Za-z]{3}$/', $currency ) ? strtoupper( $currency ) : \PassCaptain\Localization::default_currency();
		}
		if ( $has( 'prices' ) ) { $out['prices'] = Costs::sanitize_prices( is_scalar( $values['prices'] ) ? (string) $values['prices'] : '' ); }
		foreach ( array( 'price_default', 'budget_monthly' ) as $amount ) {
			if ( $has( $amount ) ) { $out[ $amount ] = self::amount_input( $values, $amount ); }
		}
		return $out;
	}

	/**
	 * Twilio Account SID: "AC" and 32 hex digits, or empty. Sanitizer of the SMS page and of the register
	 * (import, WP-CLI, SET-PC-P1-03).
	 *
	 * @return string|\WP_Error
	 */
	public static function sanitize_account_sid( $value ) {
		$sid = preg_replace( '/\s+/', '', is_scalar( $value ) ? (string) $value : '' );
		if ( '' !== $sid && ! preg_match( '/^AC[0-9a-fA-F]{32}$/', $sid ) ) {
			return Forms::error( 'wpcap_sms_twilio_sid', __( 'Die Twilio Account SID beginnt mit AC und hat danach 32 Hexadezimalzeichen.', 'pass-captain' ) );
		}
		return $sid;
	}

	/** Non-negative decimal amount from a form field ('' when empty or invalid). */
	private static function amount_input( array $in, $key ) {
		$amount = Costs::parse_amount( is_scalar( $in[ $key ] ?? null ) ? (string) $in[ $key ] : '' );
		return null === $amount ? '' : rtrim( rtrim( Costs::format( $amount ), '0' ), '.' );
	}

	/** Releases messages held by the budget stop. */
	public static function release_held() {
		if ( ! \PassCaptain\SettingsAccess::can_manage() ) { return Forms::forbidden(); }
		$released = Service::release_held();
		if ( $released ) { \PassCaptain\Audit::record( 'sms_held_released', 'sms', 0, array( 'messages' => $released ) ); }
		return array( 'released' => $released );
	}

	public static function handle_release_held() {
		Forms::verify( 'wpcap_sms_release_held' );
		Forms::finish( self::release_held(), __( 'Zurückgehaltene SMS wurden freigegeben.', 'pass-captain' ), Forms::page_url( self::PAGE ) );
	}

	public static function handle_save() {
		Forms::verify( 'wpcap_sms_save' );
		Forms::finish( self::save( Forms::post() ), __( 'Einstellungen gespeichert.', 'pass-captain' ), Forms::page_url( self::PAGE ) );
	}

	public static function render_admin() {
		if ( ! \PassCaptain\SettingsAccess::can_manage() ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		global $wpdb;
		$s = (array) Settings::get( 'sms' );
		$row = static function ( $label, $html, $desc = '' ) {
			// The first control with an id gets a real <label for> (screen readers, click target).
			$label = preg_match( '/\sid="(wpcap-sms-[a-z0-9_-]+)"/', $html, $m ) ? '<label for="' . esc_attr( $m[1] ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label );
			echo '<tr><th scope="row">' . $label . '</th><td>' . $html . ( '' !== $desc ? '<p class="description">' . esc_html( $desc ) . '</p>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is built from escaped parts below.
		};
		$text = static function ( $name, $value, $type = 'text' ) {
			return '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" id="wpcap-sms-' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( (string) $value ) . '"' . ( 'password' === $type ? ' autocomplete="new-password"' : '' ) . '>';
		};
		$area = static function ( $name, $value ) {
			return '<textarea name="' . esc_attr( $name ) . '" id="wpcap-sms-' . esc_attr( $name ) . '" class="large-text" rows="3">' . esc_textarea( (string) $value ) . '</textarea>';
		};
		$secret = static function ( $key ) {
			ob_start();
			\PassCaptain\Secrets::render_field( $key, 'wpcap-sms-' . $key );
			return ob_get_clean();
		};
		$providers = array( '' => __( 'Deaktiviert', 'pass-captain' ) );
		foreach ( Service::providers() as $id => $provider ) { $providers[ $id ] = $provider->title() . ( $provider->is_configured() ? '' : ' ' . __( '(nicht konfiguriert)', 'pass-captain' ) ); }
		echo '<div class="wrap wpcap-admin"><h1>' . esc_html__( 'SMS-Benachrichtigungen', 'pass-captain' ) . '</h1>';
		Forms::render_notices();
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Kostenhinweis:', 'pass-captain' ) . '</strong> ' . esc_html__( 'Jede SMS wird vom Anbieter je Segment berechnet: 160 GSM-Zeichen bzw. 70 Unicode-Zeichen (z. B. Emojis) in einer SMS, bei längeren Texten 153 bzw. 67 Zeichen je Teil. Erinnerungen, Verschiebungen und Absagen erzeugen pro einwilligender Bestellung je eine SMS. Hinterlege unten die Preise deines Anbieters und ein Monatsbudget.', 'pass-captain' ) . '</p></div>';
		self::render_budget_notice();
		echo '<p>' . esc_html__( 'SMS werden nur an Käufer:innen gesendet, die im Checkout ausdrücklich eingewilligt haben (Nummer, Zweck, Textversion und Zeitpunkt werden gespeichert, bei bestätigter Nummer auch der Zeitpunkt der Code-Bestätigung).', 'pass-captain' ) . '</p>';
		Forms::open_form( 'wpcap_sms_save' );
		echo '<table class="form-table"><tbody>';
		ob_start(); Forms::select( 'provider', $providers, (string) ( $s['provider'] ?? '' ), 'wpcap-sms-provider' ); $row( __( 'Anbieter', 'pass-captain' ), ob_get_clean() );
		$row( __( 'Nummer per Code bestätigen', 'pass-captain' ), '<input type="hidden" name="verify_phone" value="0"><input type="checkbox" name="verify_phone" id="wpcap-sms-verify_phone" value="1"' . ( Verification::required() ? ' checked' : '' ) . '>', __( 'Empfohlen. Vor der Bestellung wird ein 6-stelliger Code per SMS an die Nummer gesendet (10 Minuten gültig, höchstens 5 Versuche); erst nach Eingabe des Codes gilt die Einwilligung als bestätigt. Unbestätigte Nummern erhalten nur den Code. Jeder Code ist eine kostenpflichtige SMS: je Nummer höchstens 3 Codes pro Stunde und 5 pro Tag, je IP 5 pro Stunde, insgesamt 500 pro Tag (Filter wpcap_sms_otp_limits). Ausgeschaltet gelten neue Einwilligungen ohne Code als „unverifiziert“ und erhalten SMS wie bisher; vorhandene Einwilligungen bleiben als „unverifiziert (Altbestand)“ gültig.', 'pass-captain' ) );
		$row( __( 'Einwilligungstext im Checkout', 'pass-captain' ), $area( 'consent_text', $s['consent_text'] ?? '' ), sprintf( /* translators: %s: version */ __( 'Aktuelle Textversion: %s – Änderungen erzeugen eine neue Version.', 'pass-captain' ), Service::consent_version() ) );
		$row( __( 'Standard-Ländervorwahl', 'pass-captain' ), $text( 'default_country_code', $s['default_country_code'] ?? '' ), __( 'Für Nummern mit führender 0, z. B. +49.', 'pass-captain' ) );
		$row( __( 'Erlaubte Ländervorwahlen', 'pass-captain' ), $text( 'allowed_prefixes', $s['allowed_prefixes'] ?? '+43,+49,+41' ), __( 'Kommagetrennt. Für +43, +49 und +41 werden nur Mobilfunkbereiche akzeptiert (keine Premium-/Sonderrufnummern). Je Nummer höchstens 3 Einwilligungen pro Tag, je IP 10 pro Stunde.', 'pass-captain' ) );
		$row( __( 'Text bei Absage', 'pass-captain' ), $area( 'cancel_body', $s['cancel_body'] ?? '' ), self::segment_hint( $s['cancel_body'] ?? '' ) );
		$row( __( 'Text bei Verschiebung', 'pass-captain' ), $area( 'reschedule_body', $s['reschedule_body'] ?? '' ), self::segment_hint( $s['reschedule_body'] ?? '' ) . ' ' . __( 'Platzhalter: ', 'pass-captain' ) . implode( ' ', array_keys( Placeholders::available() ) ) );
		echo '</tbody></table><h2>' . esc_html__( 'Kosten und Budget', 'pass-captain' ) . '</h2><table class="form-table"><tbody>';
		$row( __( 'Währung', 'pass-captain' ), $text( 'currency', $s['currency'] ?? 'EUR' ), __( 'ISO-Code, z. B. EUR. Vom Anbieter gemeldete Preise in anderer Währung werden nur über den Filter wpcap_sms_convert_price umgerechnet, sonst gilt der hinterlegte Preis.', 'pass-captain' ) );
		$row( __( 'Preis je Segment und Land', 'pass-captain' ), '<textarea name="prices" id="wpcap-sms-prices" class="large-text code" rows="4">' . esc_textarea( (string) ( $s['prices'] ?? '' ) ) . '</textarea>', __( 'Eine Zeile je Ländervorwahl, z. B. „+49 0.075“. Die längste passende Vorwahl gilt.', 'pass-captain' ) );
		$row( __( 'Standardpreis je Segment', 'pass-captain' ), $text( 'price_default', $s['price_default'] ?? '' ), __( 'Für Ziele ohne eigenen Preis. Leer: Kosten unbekannt (zählen nicht zum Budget).', 'pass-captain' ) );
		$row( __( 'Monatsbudget', 'pass-captain' ), $text( 'budget_monthly', $s['budget_monthly'] ?? '' ), __( 'Kalendermonat (UTC). Leer oder 0: kein Limit.', 'pass-captain' ) );
		$row( __( 'Warnung ab (Prozent)', 'pass-captain' ), '<input type="number" min="1" max="100" name="budget_warn_percent" id="wpcap-sms-budget_warn_percent" value="' . esc_attr( (string) (int) ( $s['budget_warn_percent'] ?? 80 ) ) . '">', __( 'Einmal pro Monat: Eintrag im Protokoll und E-Mail an die Administrationsadresse.', 'pass-captain' ) );
		$row( __( 'Harte Grenze', 'pass-captain' ), '<label><input type="checkbox" name="budget_hard_stop" value="1"' . ( ! empty( $s['budget_hard_stop'] ?? 1 ) ? ' checked' : '' ) . '> ' . esc_html__( 'SMS zurückhalten, die das Monatsbudget überschreiten würden', 'pass-captain' ) . '</label>', __( 'Zurückgehaltene SMS können nach einer Budgeterhöhung freigegeben werden; nach 7 Tagen verfallen sie.', 'pass-captain' ) );
		echo '</tbody></table><h2>Twilio</h2><table class="form-table"><tbody>';
		$row( __( 'Account SID', 'pass-captain' ), $text( 'twilio_account_sid', Settings::get( 'twilio_account_sid' ) ), __( 'Alternativ Konstante WPCAP_TWILIO_ACCOUNT_SID.', 'pass-captain' ) );
		$row( __( 'Auth Token', 'pass-captain' ), $secret( 'twilio_auth_token' ) );
		$row( __( 'Absender (Nummer, Name oder Messaging Service SID)', 'pass-captain' ), $text( 'twilio_from', $s['twilio_from'] ?? '' ) );
		$row( __( 'Eingehende SMS (Abmeldung mit STOP)', 'pass-captain' ), '<code>' . esc_html( TwilioProvider::inbound_url() ) . '</code>', __( 'Bei der Twilio-Nummer als Webhook für „A message comes in“ eintragen; STOP, STOPP oder ABMELDEN widerruft alle Einwilligungen der Nummer und sperrt sie für neue Einwilligungen, START hebt die Sperre auf.', 'pass-captain' ) );
		$row( __( 'Status-Callback', 'pass-captain' ), '<code>' . esc_html( TwilioProvider::status_callback_url() ) . '</code>', __( 'Wird automatisch pro Nachricht übergeben; Signatur (X-Twilio-Signature) wird geprüft.', 'pass-captain' ) );
		echo '</tbody></table><h2>' . esc_html__( 'Generischer HTTP-Anbieter', 'pass-captain' ) . '</h2><table class="form-table"><tbody>';
		$row( __( 'Endpunkt (HTTPS)', 'pass-captain' ), $text( 'http_endpoint', $s['http_endpoint'] ?? '', 'url' ) );
		$row( __( 'Auth-Header-Name', 'pass-captain' ), $text( 'http_auth_header', $s['http_auth_header'] ?? '' ) );
		$row( __( 'Auth-Header-Wert', 'pass-captain' ), $secret( 'sms_http_secret' ) );
		ob_start(); Forms::select( 'http_content_type', array( 'json' => 'application/json', 'form' => 'application/x-www-form-urlencoded' ), (string) ( $s['http_content_type'] ?? 'json' ), 'wpcap-sms-http_content_type' ); $row( __( 'Content-Type', 'pass-captain' ), ob_get_clean() );
		$row( __( 'Body-Vorlage', 'pass-captain' ), $area( 'http_body_template', $s['http_body_template'] ?? '' ), /* translators: Keep the placeholders {to}, {body}, {reference} unchanged. */ __( 'Platzhalter {to}, {body}, {reference} werden passend zum Content-Type maskiert. Antwortet der Dienst mit price, currency oder segments, werden diese Werte übernommen.', 'pass-captain' ) );
		$row( __( 'Signaturschlüssel für Rückmeldungen', 'pass-captain' ), $secret( 'sms_http_webhook_secret' ), __( 'HMAC-SHA256 über den Rohinhalt der Anfrage (hex oder Base64, optional mit „sha256=“). Ohne Schlüssel werden Rückmeldungen abgelehnt.', 'pass-captain' ) );
		$row( __( 'Signatur-Header', 'pass-captain' ), $text( 'http_signature_header', $s['http_signature_header'] ?? 'X-Signature' ) );
		$row( __( 'Zeitstempel-Header', 'pass-captain' ), $text( 'http_timestamp_header', $s['http_timestamp_header'] ?? 'X-Timestamp' ), __( 'Schutz gegen wiederholte Rückmeldungen: Sendet der Dienst hier einen Unix-Zeitstempel (Sekunden), wird „Zeitstempel.Rohinhalt“ signiert und die Rückmeldung nur bis 5 Minuten Abweichung angenommen. Jede Rückmeldung wird nur einmal verarbeitet.', 'pass-captain' ) );
		$row( __( 'Zeitstempel verlangen', 'pass-captain' ), '<label><input type="checkbox" name="http_require_timestamp" value="1"' . ( ! empty( $s['http_require_timestamp'] ) ? ' checked' : '' ) . '> ' . esc_html__( 'Rückmeldungen ohne signierten Zeitstempel ablehnen', 'pass-captain' ) . '</label>', __( 'Empfohlen, sobald der Dienst den Zeitstempel sendet.', 'pass-captain' ) );
		$row( __( 'Status-Callback', 'pass-captain' ), '<code>' . esc_html( HttpProvider::status_callback_url() ) . '</code>', __( 'Felder: reference (oder id), status (delivered, undelivered, failed, sent), optional error_code, price, currency.', 'pass-captain' ) );
		$row( __( 'Eingehende SMS (Abmeldung mit STOP)', 'pass-captain' ), '<code>' . esc_html( HttpProvider::inbound_url() ) . '</code>', __( 'Felder: from, text. STOP meldet die Nummer ab, START wieder an.', 'pass-captain' ) );
		echo '</tbody></table>';
		submit_button( __( 'Speichern', 'pass-captain' ) );
		echo '</form>';
		$consents = $wpdb->get_results( $wpdb->prepare( "SELECT verification,COUNT(*) AS n FROM %i WHERE withdrawn_at IS NULL AND retired_at IS NULL AND phone<>'' GROUP BY verification ORDER BY verification", $wpdb->prefix . 'wpcap_sms_consents' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $consents ) {
			echo '<h2>' . esc_html__( 'Aktive Einwilligungen', 'pass-captain' ) . '</h2><ul>';
			foreach ( $consents as $c ) {
				$label = Service::VERIFIED === $c->verification ? __( 'per SMS-Code bestätigt', 'pass-captain' ) : self::verification_label( $c );
				echo '<li>' . esc_html( $label . ': ' . (int) $c->n ) . '</li>';
			}
			echo '</ul>';
		}
		$stats = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) AS n FROM %i GROUP BY status', $wpdb->prefix . 'wpcap_sms_messages' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $stats ) {
			echo '<h2>' . esc_html__( 'Versandstatus', 'pass-captain' ) . '</h2><ul>';
			foreach ( $stats as $stat ) { echo '<li>' . esc_html( $stat->status . ': ' . (int) $stat->n ) . '</li>'; }
			echo '</ul>';
		}
		self::render_cost_report();
		echo '</div>';
	}

	/** Segment hint for a template (placeholders count as written). */
	private static function segment_hint( $text ) {
		$seg = \PassCaptain\Sms\Segments::count( (string) $text );
		/* translators: 1: number of segments, 2: encoding (GSM-7 or UCS-2), 3: characters */
		return sprintf( _n( 'Vorlage: %1$d Segment, %2$s, %3$d Zeichen (ohne Ersetzung der Platzhalter).', 'Vorlage: %1$d Segmente, %2$s, %3$d Zeichen (ohne Ersetzung der Platzhalter).', (int) $seg['segments'], 'pass-captain' ), $seg['segments'], 'gsm7' === $seg['encoding'] ? 'GSM-7' : 'UCS-2', $seg['units'] );
	}

	private static function money( $amount, $currency ) {
		return number_format_i18n( (float) $amount, 2 ) . ' ' . $currency;
	}

	/** Budget status and held messages (warning above the threshold). */
	public static function render_budget_notice() {
		if ( ! Service::ready() ) { return; }
		$st = Costs::status();
		$held = Service::held_count();
		if ( $st['budget'] > 0 ) {
			$class = $st['exhausted'] ? 'notice-error' : ( $st['warning'] ? 'notice-warning' : 'notice-info' );
			/* translators: 1: month, 2: spent, 3: budget, 4: percent */
			$text = sprintf( __( 'SMS-Budget %1$s: %2$s von %3$s verbraucht (%4$d %%).', 'pass-captain' ), $st['month'], self::money( $st['spent'], $st['currency'] ), self::money( $st['budget'], $st['currency'] ), $st['percent'] );
			echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
		}
		if ( $held ) {
			echo '<div class="notice notice-error inline"><p>';
			/* translators: %d: number of messages */
			echo esc_html( sprintf( _n( '%d SMS wird wegen des Monatsbudgets zurückgehalten.', '%d SMS werden wegen des Monatsbudgets zurückgehalten.', $held, 'pass-captain' ), $held ) ) . '</p>';
			Forms::open_form( 'wpcap_sms_release_held' );
			submit_button( __( 'Zurückgehaltene SMS freigeben', 'pass-captain' ), 'secondary', 'submit', false );
			echo '</form><p class="description">' . esc_html__( 'Erhöhe vorher das Budget oder deaktiviere die harte Grenze, sonst werden sie erneut zurückgehalten.', 'pass-captain' ) . ' ';
			$oldest = Service::oldest_held_at();
			if ( '' !== $oldest ) {
				/* translators: 1: number of days, 2: date and time */
				echo esc_html( sprintf( __( 'Nicht freigegebene SMS verfallen nach %1$d Tagen; die älteste am %2$s.', 'pass-captain' ), Service::HELD_DAYS, wp_date( \PassCaptain\Frontend\Format::datetime_format(), strtotime( $oldest . ' UTC' ) + Service::HELD_DAYS * DAY_IN_SECONDS ) ) ) . ' ';
			}
			echo '<a href="' . esc_url( \PassCaptain\Admin\OperationsPage::url() . '#wpcap-queue-sms' ) . '">' . esc_html__( 'Einzeln prüfen unter Betrieb → Warteschlangen', 'pass-captain' ) . '</a></p></div>';
		}
	}

	/** Cost report: last 12 months and the current month by country and purpose. */
	public static function render_cost_report() {
		if ( ! Service::ready() ) { return; }
		$rows = Costs::report( 12 );
		echo '<h2>' . esc_html__( 'Kostenbericht', 'pass-captain' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Noch keine versendeten SMS.', 'pass-captain' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Monat (UTC)', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'SMS', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Segmente', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Kosten', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'davon vom Anbieter gemeldet', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'ohne Preis', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( (string) $r->month ) . '</td><td>' . esc_html( (string) (int) $r->messages ) . '</td><td>' . esc_html( (string) (int) $r->segments ) . '</td><td>' . esc_html( self::money( $r->cost, (string) $r->currency ) ) . '</td><td>' . esc_html( self::money( $r->provider_cost, (string) $r->currency ) ) . '</td><td>' . esc_html( (string) (int) $r->unpriced ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$breakdown = Costs::breakdown();
		if ( $breakdown ) {
			echo '<h3>' . esc_html__( 'Aktueller Monat nach Zielland und Anlass', 'pass-captain' ) . '</h3>';
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Ländervorwahl', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Anlass', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'SMS', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Segmente', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Kosten', 'pass-captain' ) . '</th></tr></thead><tbody>';
			foreach ( $breakdown as $r ) {
				echo '<tr><td>' . esc_html( '' !== (string) $r->country ? (string) $r->country : '–' ) . '</td><td>' . esc_html( (string) $r->purpose ) . '</td><td>' . esc_html( (string) (int) $r->messages ) . '</td><td>' . esc_html( (string) (int) $r->segments ) . '</td><td>' . esc_html( self::money( $r->cost, (string) $r->currency ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}
}
