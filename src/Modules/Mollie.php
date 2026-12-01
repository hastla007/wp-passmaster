<?php
/**
 * Mollie payments: registers the gateway (wpcap_payment_gateways), the optional payment method
 * selector in the checkout (only enabled methods Mollie offers for amount/currency), the buyer's
 * return handler (?wpcap_mollie_return=1) and the settings page. The webhook uses the generic
 * payment route /pass-captain/v1/payments/mollie/webhook.
 */
namespace PassCaptain\Modules;

use PassCaptain\Admin\Forms;
use PassCaptain\Mollie\MollieGateway;
use PassCaptain\Payments\Webhooks;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Mollie {
	/** SET-PC-27: settings page of the module (wpcap_manage_settings; administrators always). */
	const CAP = \PassCaptain\SettingsAccess::CAP;
	const PAGE = 'wpcap-mollie';

	/**
	 * Methods offered in the settings (Mollie ids). Pay-later methods that need order lines, a billing
	 * address and a separate capture (MollieGateway::CAPTURE_METHODS: Klarna, Riverty, Billie) are not
	 * offered (A351): the plugin sends neither, and an authorization would never become a payment.
	 */
	const KNOWN_METHODS = array( 'applepay', 'bancontact', 'banktransfer', 'belfius', 'blik', 'creditcard', 'eps', 'giftcard', 'ideal', 'kbc', 'mybank', 'paypal', 'paysafecard', 'przelewy24', 'satispay', 'trustly', 'twint' );

	public static function register() {
		add_filter( 'wpcap_payment_gateways', array( __CLASS__, 'add_gateway' ) );
		add_filter( 'wpcap_checkout_payload_keys', array( __CLASS__, 'payload_keys' ) );
		add_action( 'wpcap_checkout_form_fields', array( __CLASS__, 'render_checkout_fields' ), 30, 2 );
		add_action( 'wpcap_order_creating', array( __CLASS__, 'store_method' ), 10, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_return' ) );
		add_action( MollieGateway::REFRESH_HOOK, array( MollieGateway::class, 'refresh_methods' ), 10, 2 );
		add_filter( 'wpcap_payment_settings_url', array( __CLASS__, 'settings_url' ), 10, 2 );
	}

	/** wpcap_payment_settings_url: the payments tab of the settings links to this page. */
	public static function settings_url( $url, $provider_id ) {
		return 'mollie' === $provider_id ? Forms::page_url( self::PAGE ) : $url;
	}

	public static function schema( $prefix, $charset ) {
		return array(
			"CREATE TABLE {$prefix}wpcap_mollie_choices (
				order_id bigint(20) unsigned NOT NULL,
				method varchar(32) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (order_id)
			) ENGINE=InnoDB $charset;",
			"CREATE TABLE {$prefix}wpcap_mollie_payments (
				payment_id varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (payment_id),
				KEY order_id (order_id)
			) ENGINE=InnoDB $charset;",
		);
	}

	public static function settings_defaults() {
		return array(
			'mollie' => array( 'methods' => array(), 'billing_country' => '' ),
			'mollie_api_key' => '',
		);
	}

	/** Settings register entries of this module (SET-PC-01, SettingsSchema). */
	public static function settings_schema() {
		return array(
			'mollie' => array( 'type' => 'group', 'label' => __( 'Mollie', 'pass-captain' ), 'help' => __( 'Angebotene Zahlungsmethoden und das Land für die Rechnungsadresse bei Mollie.', 'pass-captain' ), 'page' => 'wpcap-settings' ),
			'mollie_api_key' => array( 'type' => 'secret', 'label' => __( 'Mollie API-Schlüssel', 'pass-captain' ), 'help' => __( 'Live- oder Test-Schlüssel aus dem Mollie-Dashboard; wird verschlüsselt gespeichert.', 'pass-captain' ), 'page' => 'wpcap-settings' ),
		);
	}

	public static function admin_pages() {
		return array( array( self::PAGE, __( 'Mollie', 'pass-captain' ), self::CAP, array( __CLASS__, 'render_admin' ) ) );
	}

	public static function admin_handlers() {
		return array( 'wpcap_mollie_save' => array( __CLASS__, 'handle_save' ) );
	}

	public static function add_gateway( $gateways ) {
		$gateways[] = new MollieGateway();
		return $gateways;
	}

	public static function payload_keys( $keys ) {
		return array_merge( (array) $keys, array( 'mollie_method' ) );
	}

	/** wpcap_order_creating: remember the buyer's method for Mollie orders (validated against the enabled list). */
	public static function store_method( $order_id, $selected = array(), $payload = array(), $internal = array() ) {
		global $wpdb;
		if ( 'mollie' !== ( $internal['payment_provider'] ?? '' ) ) { return; }
		$method = sanitize_key( is_scalar( $payload['mollie_method'] ?? null ) ? $payload['mollie_method'] : '' );
		if ( '' === $method || ! in_array( $method, MollieGateway::config()['methods'], true ) ) { return; }
		$wpdb->query( $wpdb->prepare( 'REPLACE INTO %i (order_id,method,created_at) VALUES (%d,%s,%s)', $wpdb->prefix . 'wpcap_mollie_choices', absint( $order_id ), $method, \PassCaptain\Clock::mysql() ) );
	}

	public static function chosen_method( $order_id ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT method FROM %i WHERE order_id=%d', $wpdb->prefix . 'wpcap_mollie_choices', absint( $order_id ) ) );
	}

	public static function render_checkout_fields( $event = null, $types = null ) {
		if ( ! is_array( $types ) || ! $types ) { return; }
		$enabled = (array) Settings::get( 'enabled_providers' );
		$currency = (string) $types[0]->currency;
		$gateway = new MollieGateway();
		if ( ! in_array( 'mollie', $enabled, true ) || ! $gateway->is_available( $currency ) ) { return; }
		// The cheapest paid ticket as reference amount; the final amount is checked again on payment.
		$min = 0;
		foreach ( $types as $type ) {
			// The event page already computed the effective price (base_price_minor = stored price);
			// running the price filter again would cost queries and re-apply a percentage rule.
			$price = isset( $type->base_price_minor ) ? (int) $type->price_minor : \PassCaptain\Orders::unit_price( $type );
			if ( $price > 0 && ( ! $min || $price < $min ) ) { $min = $price; }
		}
		$methods = $min ? MollieGateway::selectable_methods( $min, $currency ) : array();
		if ( count( $methods ) < 2 ) { return; }
		if ( function_exists( 'wp_enqueue_script' ) ) { wp_enqueue_script( 'wpcap-mollie-checkout', WPCAP_URL . 'assets/mollie/checkout-mollie.js', array(), WPCAP_VERSION, true ); }
		$id = 'wpcap-mollie-' . ( is_object( $event ) ? (int) $event->occurrence_id : 0 );
		echo '<fieldset class="wpcap-providers wpcap-mollie-methods" hidden><legend>' . esc_html__( 'Zahlungsmethode bei Mollie', 'pass-captain' ) . '</legend>';
		echo '<label><input type="radio" name="mollie_method" value="" checked> ' . esc_html__( 'Auf der Zahlungsseite wählen', 'pass-captain' ) . '</label>';
		foreach ( $methods as $method => $label ) {
			echo '<label for="' . esc_attr( $id . '-' . $method ) . '"><input type="radio" id="' . esc_attr( $id . '-' . $method ) . '" name="mollie_method" value="' . esc_attr( $method ) . '"> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset>';
	}

	/** Buyer returns from Mollie: confirm a paid payment right away (same event id as the webhook). */
	public static function maybe_handle_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- redirect from Mollie; state is fetched from the API.
		if ( empty( $_GET['wpcap_mollie_return'] ) ) { return; }
		$public_id = sanitize_text_field( wp_unslash( (string) ( $_GET['order'] ?? '' ) ) );
		// phpcs:enable
		$state = self::handle_return( $public_id );
		nocache_headers();
		wp_safe_redirect( MollieGateway::return_url( $state, $public_id, \PassCaptain\Payments\ReturnNotice::current_base() ) );
		\PassCaptain\Http::end();
	}

	/** @return string success|pending|failed|cancel */
	public static function handle_return( $public_id ) {
		global $wpdb;
		$order = $wpdb->get_row( $wpdb->prepare( "SELECT order_id,payment_status,provider_reference FROM %i WHERE public_id=%s AND payment_provider='mollie'", $wpdb->prefix . 'wpcap_orders', sanitize_text_field( (string) $public_id ) ) );
		if ( ! $order ) { return 'failed'; }
		if ( 'paid' === $order->payment_status ) { return 'success'; }
		if ( 0 !== strpos( (string) $order->provider_reference, 'tr_' ) ) { return 'pending'; }
		$payment = MollieGateway::get_payment( $order->provider_reference );
		if ( is_wp_error( $payment ) ) { return 'pending'; }
		$status = (string) ( $payment['status'] ?? '' );
		if ( 'paid' === $status ) {
			$event = MollieGateway::normalize( $payment );
			if ( $event['order_public_id'] === $public_id ) {
				$result = Webhooks::process( 'mollie', $event );
				return in_array( $result, array( 'paid', 'duplicate' ), true ) ? 'success' : 'pending';
			}
			return 'pending';
		}
		if ( 'canceled' === $status ) { return 'cancel'; }
		if ( 'authorized' === $status || ( in_array( $status, array( 'open', 'pending' ), true ) && in_array( (string) ( $payment['method'] ?? '' ), MollieGateway::DELAYED_METHODS, true ) ) ) {
			// Klarna/Riverty authorization (captured now) or bank transfer / direct debit (hold kept until the
			// money can arrive, QA-6): the same normalized event and event id as the webhook.
			$event = MollieGateway::normalize( $payment );
			if ( $event['order_public_id'] === $public_id ) { Webhooks::process( 'mollie', $event ); }
		} elseif ( 'pending' === $status ) {
			$full = \PassCaptain\Orders::get( (int) $order->order_id );
			if ( $full && 'pending' === $full->payment_status ) { Webhooks::extend_for_delayed_payment( $full, 'mollie' ); }
		}
		return in_array( $status, array( 'failed', 'expired' ), true ) ? 'failed' : 'pending';
	}

	/* ------------------------------------------------------------------ Admin */

	public static function save( array $in ) {
		if ( ! \PassCaptain\SettingsAccess::can_manage() ) { return Forms::forbidden(); }
		$methods = array_values( array_intersect( self::KNOWN_METHODS, array_map( 'sanitize_key', (array) ( $in['methods'] ?? array() ) ) ) );
		$country = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $in['billing_country'] ?? '' ) ) );
		$update = array( 'mollie' => array( 'methods' => $methods, 'billing_country' => 2 === strlen( $country ) ? $country : '' ) );
		if ( Forms::flag( $in, 'mollie_api_key__clear' ) ) {
			$update['mollie_api_key'] = '';
		} elseif ( '' !== trim( (string) ( $in['mollie_api_key'] ?? '' ) ) ) {
			$key = \PassCaptain\SettingsSchema::check_secret( 'mollie_api_key', $in['mollie_api_key'] ); // SET-PC-P4-06: never altered silently.
			if ( is_wp_error( $key ) ) { return $key; }
			if ( ! preg_match( '/^(test|live)_[A-Za-z0-9]{20,}$/', $key ) ) {
				return Forms::error( 'wpcap_mollie_key', __( 'Der Mollie-API-Schlüssel muss mit test_ oder live_ beginnen.', 'pass-captain' ) );
			}
			$update['mollie_api_key'] = $key;
		}
		// SET-PC-27/-30: the API key only by administrators, nothing that is locked in the network defaults.
		$allowed = \PassCaptain\SettingsAccess::check( $update );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		Settings::update( $update );
		return array( 'saved' => array_keys( $update ) );
	}

	public static function handle_save() {
		Forms::verify( 'wpcap_mollie_save' );
		Forms::finish( self::save( Forms::post() ), __( 'Einstellungen gespeichert.', 'pass-captain' ), Forms::page_url( self::PAGE ) );
	}

	public static function render_admin() {
		if ( ! \PassCaptain\SettingsAccess::can_manage() ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		$c = MollieGateway::config();
		echo '<div class="wrap wpcap-admin"><h1>Mollie</h1>';
		// A299: no own menu entry; the page is part of Einstellungen → Zahlungsarten.
		echo '<p><a href="' . esc_url( Forms::page_url( \PassCaptain\Admin\SettingsPage::SLUG, array( 'tab' => 'payments' ) ) ) . '">' . esc_html__( '← Einstellungen → Zahlungsarten', 'pass-captain' ) . '</a></p>';
		Forms::render_notices();
		echo '<p>' . esc_html__( 'Webhook-URL (wird pro Zahlung automatisch übergeben):', 'pass-captain' ) . ' <code>' . esc_html( MollieGateway::webhook_url() ) . '</code></p>';
		echo '<p>' . esc_html__( 'Aktiviere „Mollie“ zusätzlich unter Einstellungen → Zahlungsarten.', 'pass-captain' ) . ' <a href="' . esc_url( Forms::page_url( \PassCaptain\Admin\SettingsPage::SLUG, array( 'tab' => 'payments' ) ) ) . '">' . esc_html__( 'Zu den Zahlungsarten', 'pass-captain' ) . '</a></p>';
		Forms::open_form( 'wpcap_mollie_save' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="wpcap-mollie-key">' . esc_html__( 'API-Schlüssel', 'pass-captain' ) . '</label></th><td>';
		if ( '' !== Settings::override_source( 'mollie_api_key' ) ) {
			echo '<strong>' . esc_html__( 'Gesetzt über WPCAP_MOLLIE_API_KEY.', 'pass-captain' ) . '</strong>';
		} else {
			\PassCaptain\Secrets::render_field( 'mollie_api_key', 'wpcap-mollie-key' );
		}
		echo '<p class="description">' . esc_html__( 'Format: test_… oder live_…', 'pass-captain' ) . ' ' . esc_html__( 'Empfohlen: Konstante WPCAP_MOLLIE_API_KEY in wp-config.php.', 'pass-captain' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Zahlungsmethoden', 'pass-captain' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Zahlungsmethoden', 'pass-captain' ) . '</legend>';
		foreach ( self::KNOWN_METHODS as $method ) {
			echo '<label style="display:inline-block;min-width:11rem"><input type="checkbox" name="methods[]" value="' . esc_attr( $method ) . '"' . checked( in_array( $method, $c['methods'], true ), true, false ) . '> ' . esc_html( $method ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'Leer = alle in deinem Mollie-Profil aktiven Methoden. Angezeigt werden nur Methoden, die Mollie für Betrag, Währung und Land anbietet (Abfrage wird eine Stunde zwischengespeichert).', 'pass-captain' ) . '</p></fieldset></td></tr>';
		echo '<tr><th scope="row"><label for="wpcap-mollie-country">' . esc_html__( 'Rechnungsland für die Methodenauswahl', 'pass-captain' ) . '</label></th><td><input type="text" id="wpcap-mollie-country" name="billing_country" maxlength="2" size="3" value="' . esc_attr( $c['billing_country'] ) . '"> <span class="description">' . esc_html__( 'ISO-Code, z. B. DE, NL, BE (optional).', 'pass-captain' ) . '</span></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Speichern', 'pass-captain' ) );
		echo '</form></div>';
	}
}
