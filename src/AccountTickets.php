<?php
/**
 * PASS-FE-04: the buyer's Pass Captain orders and tickets in the WordPress account.
 *
 * - WooCommerce active: own "Mein Konto" endpoint "Tickets" (slug filter wpcap_account_tickets_endpoint).
 * - Any page: shortcode [wpcap_my_tickets].
 *
 * Only orders of the logged-in account are listed: native orders with orders.customer_user_id of the user,
 * and the Pass Captain orders of WooCommerce orders whose customer is the user (OrderAdapter::core_order_ids()
 * checks that the core order belongs to the WooCommerce order). Never matched by e-mail address alone.
 *
 * Owner decision E-19 (25.11.2026): the account grants no portal access – the e-mailed link stays the only
 * key. So the list carries no portal link or token; it offers the existing link request instead
 * (OrderLinkRequest::account_form_html(): fresh links by mail to the order address, rate limited, same
 * neutral answer as the public form).
 *
 * Owner decision 07.12.2026: the add-on links of an order's invoice (wp_pass_captain_invoice_links_v1, e.g. the
 * e-invoice XML) are shown here, with location "account_tickets", audience "customer" and user_id instead of an
 * access token; the add-on checks the account with Api\Invoices::for_account_user().
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release. The shortcode and the
 * filter wpcap_account_tickets_endpoint are documented in docs/HOOKS.md.
 */
final class AccountTickets {
	const SHORTCODE = 'wpcap_my_tickets';
	/** Default slug of the WooCommerce account endpoint. */
	const ENDPOINT = 'tickets';
	/** Option with the endpoint slug the rewrite rules were last flushed for. */
	const FLUSH_OPTION = 'wpcap_account_endpoint_rules';
	/** Most recent orders listed. */
	const MAX_ORDERS = 20;

	public static function register() {
		static $done = false;
		if ( $done ) { return; }
		$done = true;
		if ( function_exists( 'add_shortcode' ) ) { add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_shortcode' ) ); }
		if ( ! class_exists( '\\WooCommerce' ) ) { return; }
		// WooCommerce adds rewrite endpoints and is_wc_endpoint_url() for every query var of this filter.
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_items' ) );
		// The slug is read on init, after add-ons had the chance to filter it (WooCommerce adds its endpoints on init, 10).
		add_action( 'init', array( __CLASS__, 'register_endpoint_hooks' ), 1 );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
	}

	/** init (priority 1): content and title of the endpoint under its (filtered) slug. */
	public static function register_endpoint_hooks() {
		add_action( 'woocommerce_account_' . self::endpoint() . '_endpoint', array( __CLASS__, 'render_endpoint' ) );
		add_filter( 'woocommerce_endpoint_' . self::endpoint() . '_title', array( __CLASS__, 'endpoint_title' ) );
	}

	/** Slug of the account endpoint (filter wpcap_account_tickets_endpoint, default "tickets"). */
	public static function endpoint() {
		/**
		 * Slug of the WooCommerce "Mein Konto" endpoint with the buyer's tickets.
		 *
		 * @param string $slug Default "tickets".
		 */
		$slug = sanitize_title( (string) apply_filters( 'wpcap_account_tickets_endpoint', self::ENDPOINT ) );
		return '' !== $slug ? $slug : self::ENDPOINT;
	}

	/**
	 * Filter woocommerce_get_query_vars: adds the endpoint.
	 *
	 * @param mixed $vars Query vars (endpoint key => slug).
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars = is_array( $vars ) ? $vars : array();
		$vars[ self::endpoint() ] = self::endpoint();
		return $vars;
	}

	/**
	 * Filter woocommerce_account_menu_items: "Tickets" after "Bestellungen" (or before "Abmelden").
	 *
	 * @param mixed $items Endpoint => label.
	 * @return array
	 */
	public static function menu_items( $items ) {
		$items = is_array( $items ) ? $items : array();
		$entry = array( self::endpoint() => self::title() );
		$keys = array_keys( $items );
		$at = array_search( 'orders', $keys, true );
		$at = false !== $at ? $at + 1 : array_search( 'customer-logout', $keys, true );
		if ( false === $at ) { return $items + $entry; }
		return array_slice( $items, 0, (int) $at, true ) + $entry + array_slice( $items, (int) $at, null, true );
	}

	/** Menu label and page title. */
	public static function title() {
		return __( 'Tickets', 'pass-captain' );
	}

	/** Filter woocommerce_endpoint_{slug}_title (WooCommerce's title is replaced). */
	public static function endpoint_title() {
		return self::title();
	}

	/** Flushes the rewrite rules once after the endpoint slug changed (init, priority 99). */
	public static function maybe_flush() {
		if ( (string) get_option( self::FLUSH_OPTION, '' ) === self::endpoint() ) { return; }
		update_option( self::FLUSH_OPTION, self::endpoint(), false );
		if ( function_exists( 'flush_rewrite_rules' ) ) { flush_rewrite_rules( false ); }
	}

	/** Action woocommerce_account_{slug}_endpoint. */
	public static function render_endpoint() {
		PageCache::no_store( 'account_tickets' );
		echo self::html( get_current_user_id(), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
	}

	/** Shortcode [wpcap_my_tickets] (no attributes). */
	public static function render_shortcode() {
		$user_id = function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ? 0 : (int) get_current_user_id();
		if ( $user_id ) { PageCache::no_store( 'account_tickets' ); }
		return self::html( $user_id, true );
	}

	/**
	 * Orders of an account that are listed (newest first): native orders of the user and the core orders of
	 * the user's WooCommerce orders. Expired and failed checkouts are left out.
	 *
	 * @param int $user_id WordPress user.
	 * @return object[] order_id, public_id, customer_email, status, payment_status, created_at, view_url.
	 */
	public static function orders_for_user( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id ) { return array(); }
		$p = $wpdb->prefix;
		$view_urls = array();
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT order_id FROM %i WHERE customer_user_id=%d ORDER BY order_id DESC LIMIT %d', $p . 'wpcap_orders', $user_id, self::MAX_ORDERS ) ) );
		foreach ( self::woo_orders( $user_id ) as $wc_order ) {
			foreach ( Integrations\WooCommerce\OrderAdapter::core_order_ids( $wc_order ) as $core_id ) {
				$ids[] = (int) $core_id;
				$view_urls[ (int) $core_id ] = method_exists( $wc_order, 'get_view_order_url' ) ? (string) $wc_order->get_view_order_url() : '';
			}
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) { return array(); }
		$states = OrderLinkRequest::PAYMENT_STATES;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, values as placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT order_id,public_id,customer_email,status,payment_status,created_at FROM {$p}wpcap_orders WHERE order_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND status<>'expired' AND payment_status IN (" . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ') ORDER BY order_id DESC LIMIT %d',
			array_merge( $ids, $states, array( self::MAX_ORDERS ) )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $row ) { $row->view_url = $view_urls[ (int) $row->order_id ] ?? ''; }
		return $rows;
	}

	/**
	 * WooCommerce orders whose customer is the user (checked on every order, not only by the query).
	 *
	 * @return \WC_Order[]
	 */
	private static function woo_orders( $user_id ) {
		if ( ! class_exists( '\\WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) { return array(); }
		$orders = wc_get_orders( array( 'customer_id' => $user_id, 'limit' => self::MAX_ORDERS, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ) );
		return array_values( array_filter( is_array( $orders ) ? $orders : array(), static function ( $order ) use ( $user_id ) {
			return $order instanceof \WC_Order && (int) $order->get_customer_id() === (int) $user_id;
		} ) );
	}

	/**
	 * Tickets of the listed orders in one query.
	 *
	 * @param int[] $order_ids Core orders.
	 * @return array<int, object[]> order_id => tickets (status, transfer_count, ticket_name, event_name, starts_at, timezone).
	 */
	private static function tickets( array $order_ids ) {
		global $wpdb;
		$order_ids = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
		if ( ! $order_ids ) { return array(); }
		$p = $wpdb->prefix;
		$out = array();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix, ids as placeholders.
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT t.order_id,t.status,t.transfer_count,tt.name AS ticket_name,e.name AS event_name,o.starts_at,o.timezone FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id INNER JOIN {$p}wpcap_events e ON e.event_id=o.event_id WHERE t.order_id IN (" . implode( ',', array_fill( 0, count( $order_ids ), '%d' ) ) . ') ORDER BY t.order_id,t.ticket_id',
			$order_ids
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $row ) { $out[ (int) $row->order_id ][] = $row; }
		return $out;
	}

	/** Invoice of a core order (0 without one). */
	private static function invoice_id( $order_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE order_id=%d ORDER BY invoice_id LIMIT 1', $wpdb->prefix . 'wpcap_invoices', absint( $order_id ) ) );
	}

	/**
	 * Whether a core order is listed in the account of a user (same rules as the list: own native orders and the
	 * core orders of the user's WooCommerce orders).
	 */
	public static function user_has_order( $user_id, $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) { return false; }
		foreach ( self::orders_for_user( $user_id ) as $order ) {
			if ( (int) $order->order_id === $order_id ) { return true; }
		}
		return false;
	}

	/**
	 * The list for an account ('' never: guests get a sign-in hint).
	 *
	 * @param int  $user_id Logged-in user (0 = guest).
	 * @param bool $heading With its own heading (shortcode; the account endpoint has the page title).
	 */
	public static function html( $user_id, $heading = true ) {
		$user_id = absint( $user_id );
		$html = '<section class="wpcap-account-tickets">' . ( $heading ? '<h2>' . esc_html__( 'Deine Tickets', 'pass-captain' ) . '</h2>' : '' );
		$request = '<a href="' . esc_url( OrderLinkRequest::url() ) . '">' . esc_html__( 'Links zu deinen Bestellungen per E-Mail anfordern', 'pass-captain' ) . '</a>';
		if ( ! $user_id ) {
			$login = function_exists( 'wp_login_url' ) ? wp_login_url( function_exists( 'get_permalink' ) ? (string) get_permalink() : '' ) : '';
			$html .= '<p>' . esc_html__( 'Melde dich an, um die Tickets aus deinem Konto zu sehen.', 'pass-captain' ) . ( '' !== $login ? ' <a href="' . esc_url( $login ) . '">' . esc_html__( 'Anmelden', 'pass-captain' ) . '</a>' : '' ) . '</p>';
			return $html . '<p>' . esc_html__( 'Ohne Konto bestellt?', 'pass-captain' ) . ' ' . $request . '</p></section>';
		}
		$orders = self::orders_for_user( $user_id );
		if ( ! $orders ) {
			return $html . '<p>' . esc_html__( 'In deinem Konto sind noch keine Tickets. Tickets aus Bestellungen ohne Anmeldung erreichst du über den Link in deiner Bestellbestätigung.', 'pass-captain' ) . '</p><p>' . $request . '</p></section>';
		}
		$tickets = self::tickets( array_map( static function ( $order ) { return (int) $order->order_id; }, $orders ) );
		$addresses = array();
		foreach ( $orders as $order ) {
			$reference = Frontend\Format::order_reference( (string) $order->public_id );
			$state = Admin\Forms::status_label( (string) $order->status, 'order' ) . ( $order->status !== $order->payment_status ? ' · ' . Admin\Forms::status_label( (string) $order->payment_status, 'order' ) : '' );
			/* translators: %s: short order number */
			$html .= '<article class="wpcap-account-order"><h3>' . esc_html( sprintf( __( 'Bestellung %s', 'pass-captain' ), $reference ) ) . '</h3>';
			/* translators: %s: order date */
			$html .= '<p class="wpcap-account-order-meta">' . esc_html( sprintf( __( 'Bestellt am %s', 'pass-captain' ), Frontend\Format::site_datetime( (string) $order->created_at ) ) . ' · ' . $state ) . '</p>';
			$rows = $tickets[ (int) $order->order_id ] ?? array();
			if ( $rows ) {
				$html .= '<table class="wpcap-account-order-tickets"><thead><tr><th scope="col">' . esc_html__( 'Ticket', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Termin', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Status', 'pass-captain' ) . '</th></tr></thead><tbody>';
				foreach ( $rows as $ticket ) {
					$status = Admin\Forms::status_label( (string) $ticket->status, 'ticket' );
					if ( 'valid' === $ticket->status && (int) $ticket->transfer_count > 0 ) { $status = __( 'An eine andere Person übertragen', 'pass-captain' ); }
					$html .= '<tr><td>' . esc_html( $ticket->event_name . ' — ' . $ticket->ticket_name ) . '</td><td>' . esc_html( Frontend\Format::local( (string) $ticket->starts_at, (string) $ticket->timezone ) ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
				}
				$html .= '</tbody></table>';
			} else {
				$html .= '<p>' . esc_html__( 'Die Tickets werden nach bestätigter Zahlung ausgestellt und per E-Mail gesendet.', 'pass-captain' ) . '</p>';
			}
			$invoice_id = self::invoice_id( (int) $order->order_id );
			if ( $invoice_id ) {
				$links = Api\Invoices::links_html( $invoice_id, 'invoice', array( 'audience' => 'customer', 'location' => 'account_tickets', 'order_id' => (int) $order->order_id, 'order_public_id' => (string) $order->public_id, 'access_token' => '', 'user_id' => $user_id ) );
				if ( '' !== $links ) { $html .= '<p class="wpcap-account-invoice-links">' . $links . '</p>'; }
			}
			if ( '' !== (string) $order->view_url ) {
				$html .= '<p><a href="' . esc_url( (string) $order->view_url ) . '">' . esc_html__( 'Bestelldetails ansehen', 'pass-captain' ) . '</a></p>';
			}
			$html .= '</article>';
			$addresses[ strtolower( (string) $order->customer_email ) ] = true;
		}
		// E-19: the order portal only through the mailed link – one request button per order address.
		foreach ( array_keys( $addresses ) as $email ) {
			$form = OrderLinkRequest::account_form_html( (string) $email );
			if ( '' === $form ) { continue; }
			/* translators: %s: e-mail address of the orders */
			$html .= ( count( $addresses ) > 1 ? '<p class="wpcap-account-address"><strong>' . esc_html( sprintf( __( 'Bestellungen mit der Adresse %s', 'pass-captain' ), (string) $email ) ) . '</strong></p>' : '' ) . $form;
		}
		return $html . '</section>';
	}
}
