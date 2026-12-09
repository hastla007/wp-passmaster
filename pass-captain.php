<?php
/**
 * Plugin Name: Pass Captain
 * Plugin URI: https://github.com/hastla007/wp-passmaster
 * Description: Eigenständige Event-, Ticket- und Passverwaltung für WordPress.
 * Version: 1.7.0
 * Requires at least: 7.0
 * Requires PHP: 8.5
 * Author: hastla007
 * Author URI: https://github.com/hastla007
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * WC requires at least: 11.2.2
 * WC tested up to: 11.3
 * Text Domain: pass-captain
 * Domain Path: /languages
 *
 * @package PassCaptain
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/*
 * A511: own PHP/WordPress version guard before the autoloader. Below the minimum the plugin does not
 * load (no fatal error that takes the site down) and shows an admin notice instead. Keep this block
 * parseable by old PHP versions (no 8.x syntax) and the values equal to the header above.
 */
if ( ! function_exists( 'wpcap_requirements_error' ) ) {
	/** Returns why this site cannot run the plugin ('' when it can). */
	function wpcap_requirements_error() {
		global $wp_version;
		if ( version_compare( PHP_VERSION, '8.5', '<' ) ) {
			/* translators: 1: required PHP version, 2: installed PHP version */
			return sprintf( __( 'Pass Captain benötigt PHP %1$s oder neuer (installiert: %2$s) und wurde nicht geladen. Bitte PHP beim Hosting aktualisieren.', 'pass-captain' ), '8.5', PHP_VERSION );
		}
		if ( isset( $wp_version ) && version_compare( (string) $wp_version, '7.0', '<' ) ) {
			/* translators: 1: required WordPress version, 2: installed WordPress version */
			return sprintf( __( 'Pass Captain benötigt WordPress %1$s oder neuer (installiert: %2$s) und wurde nicht geladen. Bitte WordPress aktualisieren.', 'pass-captain' ), '7.0', (string) $wp_version );
		}
		return '';
	}
}
if ( '' !== wpcap_requirements_error() ) {
	$wpcap_requirements_notice = function () {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( wpcap_requirements_error() ) . '</p></div>';
		}
	};
	add_action( 'admin_notices', $wpcap_requirements_notice );
	add_action( 'network_admin_notices', $wpcap_requirements_notice );
	return;
}

/*
 * Up to 1.4 the plugin was called "WP Pass Captain" and was installed as "wp-pass-captain/wp-pass-captain.php"
 * (legacy-slug; WordPress.org does not allow "WP" in plugin names). If that copy is still active, this copy takes
 * over its activation – on a multisite network including the network activation – without running the
 * deactivation or uninstall routine of the old copy, so data, settings and schedules stay as they are. Both
 * copies use the same tables, options and hooks. src/LegacySlug.php finishes the takeover on the next admin
 * request (wpcap_legacy_takeover) and keeps old REST/admin URLs working.
 */
$wpcap_self     = plugin_basename( __FILE__ );
$wpcap_takeover = array(); // Old copies that WordPress still loads in this request (see PassCaptain\LegacyCopy).
if ( function_exists( 'get_option' ) ) {
	$wpcap_is_legacy = static function ( $basename ) use ( $wpcap_self ) {
		return is_string( $basename ) && $basename !== $wpcap_self && 'wp-pass-captain.php' === basename( $basename );
	};
	$wpcap_active = (array) get_option( 'active_plugins', array() );
	$wpcap_kept   = array_values(
		array_filter(
			$wpcap_active,
			static function ( $p ) use ( $wpcap_is_legacy ) {
				return ! $wpcap_is_legacy( $p );
			}
		)
	);
	if ( count( $wpcap_kept ) !== count( $wpcap_active ) ) {
		$wpcap_takeover = array_values( array_diff( $wpcap_active, $wpcap_kept ) );
		if ( ! in_array( $wpcap_self, $wpcap_kept, true ) ) {
			$wpcap_kept[] = $wpcap_self;
			sort( $wpcap_kept );
		}
		update_option( 'active_plugins', $wpcap_kept );
		// Taking over while this copy is being activated: activate_plugin() appends it again after loading it. A
		// second entry would make the next deactivation fail ("Could not deactivate"), so keep only one.
		add_filter(
			'pre_update_option_active_plugins',
			static function ( $value ) {
				return is_array( $value ) ? array_values( array_unique( $value ) ) : $value;
			}
		);
	}
	if ( is_multisite() ) {
		$wpcap_network = (array) get_site_option( 'active_sitewide_plugins', array() );
		$wpcap_changed = false;
		foreach ( array_keys( $wpcap_network ) as $wpcap_plugin ) {
			if ( $wpcap_is_legacy( $wpcap_plugin ) ) {
				// Network-activated old copy: this copy becomes network-activated in its place.
				$wpcap_network[ $wpcap_self ] = $wpcap_network[ $wpcap_self ] ?? $wpcap_network[ $wpcap_plugin ];
				unset( $wpcap_network[ $wpcap_plugin ] );
				$wpcap_takeover[] = $wpcap_plugin;
				$wpcap_changed = true;
			}
		}
		if ( $wpcap_changed ) {
			update_site_option( 'active_sitewide_plugins', $wpcap_network );
		}
	}
	/*
	 * Deleting the old copy runs its uninstall.php, which reads wpcap_settings['delete_data_on_uninstall'] on every
	 * site of a network. Since 1.5 the opt-in lives in wpcap_uninstall_policy (Settings::migrate_uninstall_policy()
	 * resets the old key to 0 per site), so the old copy finds nothing to act on even where this guard is not loaded
	 * (e.g. network admin while this copy is only active on some sites). The guard stays as a second line; the
	 * schedules the old uninstall.php clears are re-created by Plugin::run() on the next request.
	 */
	add_action(
		'pre_uninstall_plugin',
		static function ( $plugin ) use ( $wpcap_is_legacy ) {
			if ( ! $wpcap_is_legacy( $plugin ) ) { return; }
			add_filter(
				'option_wpcap_settings',
				static function ( $settings ) {
					if ( is_array( $settings ) ) { $settings['delete_data_on_uninstall'] = 0; }
					return $settings;
				}
			);
		}
	);
	// Re-activating the old copy next to this one would load both (constant warnings, duplicate hooks): the
	// plugin list offers no "Activate" link for it, and an activation request is refused before it is loaded.
	$wpcap_legacy_links = static function ( $actions, $plugin_file ) use ( $wpcap_is_legacy ) {
		if ( ! $wpcap_is_legacy( $plugin_file ) || ! is_array( $actions ) ) { return $actions; }
		unset( $actions['activate'], $actions['network_activate'] );
		$actions['wpcap_legacy'] = esc_html__( 'Ersetzt durch „Pass Captain“ – bitte löschen', 'pass-captain' );
		return $actions;
	};
	add_filter( 'plugin_action_links', $wpcap_legacy_links, 10, 2 );
	add_filter( 'network_admin_plugin_action_links', $wpcap_legacy_links, 10, 2 );
	add_action(
		'check_admin_referer',
		static function ( $action, $result = false ) use ( $wpcap_is_legacy ) {
			if ( ! $result || ! is_string( $action ) ) { return; }
			$plugins = array();
			if ( 0 === strpos( $action, 'activate-plugin_' ) ) {
				$plugins[] = substr( $action, strlen( 'activate-plugin_' ) );
			} elseif ( 'bulk-plugins' === $action ) {
				// Only the bulk action "activate-selected" (deleting or deactivating the old copy stays possible).
				// phpcs:disable WordPress.Security.NonceVerification -- the nonce was just verified (check_admin_referer).
				$bulk = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
				if ( ( '' === $bulk || '-1' === $bulk ) && isset( $_REQUEST['action2'] ) ) {
					$bulk = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
				}
				if ( 'activate-selected' === $bulk ) {
					$plugins = isset( $_POST['checked'] ) && is_array( $_POST['checked'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['checked'] ) ) : array();
				}
				// phpcs:enable WordPress.Security.NonceVerification
			}
			foreach ( $plugins as $plugin ) {
				if ( $wpcap_is_legacy( $plugin ) ) {
					wp_die(
						esc_html__( 'Die alte Kopie „WP Pass Captain“ kann nicht aktiviert werden: „Pass Captain“ hat sie ersetzt und nutzt dieselben Daten. Die alte Kopie kann gefahrlos gelöscht werden.', 'pass-captain' ),
						esc_html__( 'Aktivierung abgelehnt', 'pass-captain' ),
						array( 'response' => 409, 'back_link' => true )
					);
				}
			}
		},
		1,
		2
	);
	if ( $wpcap_takeover ) {
		update_option( 'wpcap_legacy_takeover', 1, false ); // LegacySlug::watch_legacy_copy() re-schedules events.
	}
	unset( $wpcap_legacy_links, $wpcap_is_legacy, $wpcap_active, $wpcap_kept, $wpcap_network, $wpcap_changed, $wpcap_plugin );
}
unset( $wpcap_self );
// The old copy was already loaded in this request: it serves this request, this copy takes over from the next one.
if ( defined( 'WPCAP_VERSION' ) ) {
	unset( $wpcap_takeover );
	return;
}

define( 'WPCAP_VERSION', '1.7.0' );
/*
 * Version of the extension contract for add-ons (docs/EXTENSIONS.md, "Versionen der Erweiterungspunkte"):
 * major = an extension point was removed or changed incompatibly, minor = extension points were added.
 * 1.0.0 = plugin 1.4.0, 1.1.0 = plugin 1.5.0, 1.2.0 = plugin 1.6.0 (Api\Invoices service_date/service_period), 1.3.0 = plugin 1.6.0 plus the read facade (PassCaptain\Api\ReadFacade), 1.4.0 = plugin 1.7.0 plus the voucher reconciliation (Integrations\Vouchers\Reconciliation), connector read service, audit entry and opt-in functions (PASS-E17-01) and the public action functions (Api\Actions, PC-7); the never used workflow provider contract was removed in the same version (PC-7); 1.5.0 = plugin 1.7.0 plus the connector read additions (location, holder changes, wpcap_get_ticket_ids(), wpcap_get_event_catalog(); C9); 1.6.0 = plugin 1.7.0 plus the actions wpcap_reissue_ticket(), wpcap_undo_checkin(), wpcap_check_in_code() (Api\Actions 1.1.0), wpcap_get_payment_instructions(), wpcap_get_order_limits() and order_reference in wpcap_get_order_state() (P6-06); 1.7.0 = plugin 1.7.0 plus the settings action wp_pass_captain_settings_saved_v1, the field attribute 'storage' => 'external' and the tab of add-on sections (SET-PC-07), the marketing consent functions wpcap_has_marketing_consent(), wpcap_withdraw_marketing_consent() and the action wpcap_marketing_consent_changed, Api\Actions 1.2.0 (wpcap_revoke_ticket() release_capacity, retry_after) and the filter wpcap_connector_audit_limit. From 1.7.0 on every new hook, argument or attribute raises the minor version.
 * 1.8.0 = plugin 1.7.0 plus the settings review fixes: filter wpcap_financial_retention_minimum, register attribute max_length, fields of type secret always stored encrypted (SET-PC-P1..P6).
 * 1.9.0 = plugin 1.7.0 plus the reversal document of invoice corrections (Api\Invoices type correction_reversal, status reversed, reversal_number/reversed_at, P2-05).
 * 1.10.0 = plugin 1.7.0 plus the account tickets of PASS-FE-04 (shortcode wpcap_my_tickets, filter wpcap_account_tickets_endpoint, no-store context account_tickets) and the self-service rules for attendee name and e-mail.
 * 1.11.0 = plugin 1.7.0 plus the Pro review round 3 behaviour (access codes on trusted channels, attendee field data in wpcap_create_order errors, permanent outside_entry_window after the window, retry_after on help-code 429, informational min_age).
 * 1.12.0 = plugin 1.7.0 plus the owner decisions of 30.11. (cancellation fee and self-cancellation REST, packages with public REST contract 1.4, offline contract 1.2 with passes, cash-register lock and Swiss QR-bill hooks, settings capability and network defaults, service refund and ticket CSV hooks)
 * 1.13.0 = plugin 1.7.0 plus permanent not_valid_today/daily_limit_reached without a later valid day and Actions::SCAN_RESULTS_MAY_BE_FINAL
 * 1.14.0 = plugin 1.7.0 plus add-on settings administrator-only by default, order reason package_component_conflict (actions 1.3.0), package components in the event catalogue, add-on invoice links in the account ticket list (Api\Invoices::for_account_user())
 * 1.15.0 = plugin 1.7.0 plus webhook order field order_type (E18-3), report data noshow_fees, swiss_qr with payable in Api\Invoices::get(), service dates on correction/reversal lines (PASS-INV-15); package attendee entries rejected (reason package_attendee), {field:} print placeholders follow wpcap_pii_can_view_answer, .ics on transfer/assignment/exchange, box office rows kind/contents
 * 1.16.0 = plugin 1.7.0 plus single outbound guard OutboundHttp (validate_url(), fetch(), pin_entries(), is_local_ip(), policy keys allow_local/no_exceptions/max_timeout; Security\OutboundHttp deprecated; wpcap_outbound_http_exceptions not applied to admin-configured targets) (N03); WooCommerce time slots: ServiceSlotPicker, ServiceSlotOrders, Store API product data extensions.wpcap.service_slots, REST order item meta _wpcap_service_slot_id (wpcap_service_slot_invalid, wpcap_service_slot_locked), participant fields for slot lines (FE17-W1 to W3)
 * 1.17.0 = plugin 1.7.0 plus owner decisions 07.12.2026: no-show fees outside organizer settlement revenue (totals.noshow_fees), settlement service period (service_period, line service dates), partner API /reports noshow_fees, /orders order_type, /settlements service_period and noshow_fees, network report noshow_fees, connector contract 1.3.0 (order_type); package tickets exchange only within their ticket type (wpcap_exchange_package, package_line_conflict), WooCommerce package tax split by components, admission_ticket_count (actions 1.4.0)
 * 1.18.0 = plugin 1.7.0 plus packages: ticket type on its own and in a package in one order (schema 3.18.7 wpcap_tickets.item_id, package_id in wpcap_get_order_items(), package_component_conflict no longer raised), whole-package refunds (schema 3.18.8 wpcap_refunds.line_units, webhook refund.packages), webhook admission_ticket_count (order.paid/order.cancelled/refund.reversed 1.2, order.refunded 1.3), seat choice per seated package component (seats in wpcap_create_order(), seven seat_* order reasons, components[].seated; actions 1.5.0, public 1.5); purchase tracking event on the return page
 * 1.19.0 = plugin 1.7.0 plus fiscal shift closing retry, fiscal profile templates (filter wp_pass_captain_fiscal_profile_templates_v1, REST GET /fiscal/profile-templates), cash rounding and denominations per currency, invoice layout (layout key in wpcap invoice data), additional checkout consents (public 1.6: POST /checkout checkout_consents, wpcap_consent_required; Store API extensions.wpcap.checkout_consents).
 * 1.20.0 = plugin 1.7.0 plus consent state read functions wpcap_get_order_consent_state() / wpcap_get_ticket_consent_state() (PC-4b, status only, no contact data); withdrawal of checkout consents in portal and admin
 * 1.21.0 = plugin 1.7.0 plus small-business note required outside DE/AT (SET-PC-25), empty withdrawal default on new installs, billing-address threshold per currency (filter wpcap_billing_required_threshold receives the per-currency value), organizer snapshot per order
 * 1.22.0 = plugin 1.7.0 plus one consent log for both consent field kinds (E-17, schema 3.18.9): wpcap_consent_granted/wpcap_consent_withdrawn also for fields of type consent with the consent record as second argument, connector contract 1.4.0 (consent_granted, consent_withdrawn)
 * 1.23.0 = plugin 1.7.0 plus customer overview for helpdesk plugins (schema 3.18.10): wpcap_get_customer_tickets(), wpcap_get_member_passes(), wpcap_extend_member_pass() (four-eyes rule as for issuing, approve/reject also decide a pending extension), action wpcap_member_pass_extended, GET /member-passes parameter email and field pending_extension; additive only.
 */
define( 'WPCAP_CONTRACT_VERSION', '1.23.0' );
define( 'WPCAP_FILE', __FILE__ );
define( 'WPCAP_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPCAP_URL', plugin_dir_url( __FILE__ ) );

$wpcap_autoload = WPCAP_PATH . 'vendor/autoload.php';
if ( is_readable( $wpcap_autoload ) ) {
	require_once $wpcap_autoload;
} else {
	spl_autoload_register(
		static function ( $class ) {
			// A103: the namespace-prefixed QR libraries are committed in vendor-prefixed/ (Strauss).
			foreach ( array( 'PassCaptain\\Vendor\\BaconQrCode\\' => 'vendor-prefixed/bacon/bacon-qr-code/src/', 'PassCaptain\\Vendor\\DASPRiD\\Enum\\' => 'vendor-prefixed/dasprid/enum/src/' ) as $ns => $dir ) {
				if ( 0 === strpos( $class, $ns ) ) {
					$file = WPCAP_PATH . $dir . str_replace( '\\', '/', substr( $class, strlen( $ns ) ) ) . '.php';
					if ( is_readable( $file ) ) { require_once $file; }
					return;
				}
			}
			$prefix = 'PassCaptain\\';
			if ( 0 !== strpos( $class, $prefix ) ) { return; }
			$file = WPCAP_PATH . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) { require_once $file; }
		}
	);
}

require_once WPCAP_PATH . 'src/functions.php'; // Global wrappers of the public add-on API (wpcap_get_invoice() …).

// This copy loaded first and took over: the old copy is still loaded later in this request. Its second bootstrap
// is made harmless (no "Constant already defined" warnings; Plugin::run() is idempotent).
if ( $wpcap_takeover ) {
	PassCaptain\LegacyCopy::neutralize( $wpcap_takeover );
}
unset( $wpcap_takeover );

add_action( 'before_woocommerce_init', array( PassCaptain\Integrations\WooCommerce\OrderAdapter::class, 'declare_compatibility' ) );

register_activation_hook( WPCAP_FILE, array( PassCaptain\Plugin::class, 'activate' ) );
register_deactivation_hook( WPCAP_FILE, array( PassCaptain\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		// A382: the catalogue is not loaded eagerly any more. languages/ is the just-in-time fallback path; a language
		// pack from translate.wordpress.org in WP_LANG_DIR/plugins still wins when installed.
		PassCaptain\Localization::register_textdomain();
		PassCaptain\TicketPage::register();
		PassCaptain\Plugin::instance()->run();
	}
);
