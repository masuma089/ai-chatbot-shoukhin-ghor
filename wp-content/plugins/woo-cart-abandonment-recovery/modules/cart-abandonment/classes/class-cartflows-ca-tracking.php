<?php
/**
 * Cart Abandonment
 *
 * @package Woocommerce-Cart-Abandonment-Recovery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Cart abandonment tracking class.
 */
class Cartflows_Ca_Tracking {

	/**
	 * Cookie holding the signed session binding, see get_session_row_id().
	 *
	 * @since 2.2.3
	 */
	const BINDING_COOKIE = 'wcf_ca_binding';

	/**
	 * Order meta holding the session id of the row the order was placed from,
	 * see link_order_to_session_row().
	 *
	 * @since 2.2.3
	 */
	const ORDER_ROW_META = '_cartflows_ca_session_id';

	/**
	 * Order meta holding when the order was linked to its row (Unix time),
	 * i.e. when it was placed. WooCommerce reuses an unpaid order when the buyer
	 * places it again, so the order's creation date can be much earlier.
	 *
	 * @since 2.2.3
	 */
	const ORDER_LINK_TIME_META = '_cartflows_ca_session_linked';

	/**
	 * Seconds after an order is linked during which a save to its row still
	 * belongs to the order: a checkout save racing the Place order request. A
	 * later save is a new cart in the same browser, see get_linked_row().
	 *
	 * @since 2.2.3
	 */
	const ORDER_ROW_GRACE = 60;

	/**
	 * Seconds an order can stay held before recovery emails to its billing email
	 * go out anyway: 2 hours, see has_held_order(). CartFlows gives a held order
	 * its real status after 30 minutes by default. A plain number, so the class
	 * also loads without WordPress' time constants, as in test-token-hmac.php.
	 *
	 * @since 2.2.3
	 */
	const HELD_ORDER_WAIT = 7200;

	/**
	 * Member Variable
	 *
	 * @var object instance
	 */
	private static $instance;

	/**
	 * The binding cookie verified in this request, see read_binding_cookie().
	 *
	 * @var array{key: string, binding: array{id: string, time: string, created: bool}|null}|null
	 */
	private $verified_binding = null;

	/**
	 *  Constructor function that initializes required actions and hooks.
	 */
	public function __construct() {

		$this->define_cart_abandonment_constants();

		// Adding the styles and scripts for the cart abandonment.
		add_action( 'admin_enqueue_scripts', [ $this, 'load_admin_cart_abandonment_script' ], 20 );

		if ( wcf_ca()->utils->is_cart_abandonment_tracking_enabled() && ! isset( $_COOKIE['wcf_ca_skip_track_data'] ) ) {

			// Add script to track the cart abandonment.
			add_action( 'woocommerce_after_checkout_form', [ $this, 'cart_abandonment_tracking_script' ] );
			add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', [ $this, 'cart_abandonment_tracking_script' ] );

			// Store user details from the current checkout page.
			add_action( 'wp_ajax_cartflows_save_cart_abandonment_data', [ $this, 'save_cart_abandonment_data' ] );
			add_action( 'wp_ajax_nopriv_cartflows_save_cart_abandonment_data', [ $this, 'save_cart_abandonment_data' ] );

			// Delete the stored cart abandonment data once order gets created.
			add_action( 'woocommerce_new_order', [ $this, 'delete_cart_abandonment_data' ] );
			add_action( 'woocommerce_thankyou', [ $this, 'delete_cart_abandonment_data' ] );
			add_action( 'woocommerce_order_status_changed', [ $this, 'wcf_ca_update_order_status' ], 999, 3 );

			// Link the order to the row it was placed from, before payment changes its status.
			add_action( 'woocommerce_checkout_order_processed', [ $this, 'link_order_to_session_row' ], 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'link_order_to_session_row' ] );

			// The binding cookie belongs to the logged-in visit, not the device.
			add_action( 'wp_logout', [ $this, 'clear_binding_cookie' ] );

			// Adding filter to restore the data if recreating abandonment order.
			add_action( 'wp', [ $this, 'restore_cart_abandonment_data' ], 10 );
			add_action( 'wp', [ $this, 'unsubscribe_cart_abandonment_emails' ], 10 );

			// Adding notice to checkout page to inform about test email checkout page.
			add_action( 'woocommerce_before_checkout_form', [ $this, 'test_email_checkout_page' ], 9 );

			add_action( 'cartflows_ca_update_order_status_action', [ $this, 'update_order_status' ] );

		}
	}

	/**
	 *  Initiator
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 *  Initialise all the constants
	 */
	public function define_cart_abandonment_constants(): void {
		define( 'CARTFLOWS_CART_ABANDONMENT_TRACKING_DIR', CARTFLOWS_CA_DIR . 'modules/cart-abandonment/' );
		define( 'CARTFLOWS_CART_ABANDONMENT_TRACKING_URL', CARTFLOWS_CA_URL . 'modules/cart-abandonment/' );
		define( 'WCF_CART_ABANDONED_ORDER', 'abandoned' );
		define( 'WCF_CART_COMPLETED_ORDER', 'completed' );
		define( 'WCF_CART_LOST_ORDER', 'lost' );
		define( 'WCF_CART_NORMAL_ORDER', 'normal' );
		define( 'WCF_CART_FAILED_ORDER', 'failed' );
		define( 'WCF_CART_BLACKLISTED_ORDER', 'blacklisted' );
		define( 'CARTFLOWS_ZAPIER_ACTION_AFTER_TIME', 1800 );

		define( 'WCF_ACTION_ABANDONED_CARTS', 'abandoned_carts' );
		define( 'WCF_ACTION_RECOVERED_CARTS', 'recovered_carts' );
		define( 'WCF_ACTION_LOST_CARTS', 'lost_carts' );
		define( 'WCF_ACTION_SETTINGS', 'settings' );
		define( 'WCF_ACTION_REPORTS', 'reports' );

		define( 'WCF_SUB_ACTION_REPORTS_VIEW', 'view' );
		define( 'WCF_SUB_ACTION_REPORTS_RESCHEDULE', 'reschedule' );

		define( 'WCF_DEFAULT_CUT_OFF_TIME', 15 );
		define( 'WCF_DEFAULT_COUPON_AMOUNT', 10 );

		define( 'WCF_CA_DATETIME_FORMAT', 'Y-m-d H:i:s' );

		define( 'WCF_CA_COUPON_DESCRIPTION', __( 'This coupon is for abandoned cart email templates.', 'woo-cart-abandonment-recovery' ) );
		define( 'WCF_CA_COUPON_GENERATED_BY', 'woo-cart-abandonment-recovery' );
	}

	/**
	 * This function will send the email to the store admin when any abandoned cart email recovered.
	 *
	 * @param int | string $order_id Order id.
	 * @param string       $wcar_old_status Old status of the order.
	 * @param string       $wcar_new_status New status of the order.
	 */
	public function wcar_send_successful_recovery_email_to_admin( $order_id, $wcar_old_status, $wcar_new_status ): void {
		global $woocommerce;

		if ( in_array( $wcar_old_status, [ 'pending', 'failed', 'on-hold' ], true ) &&
				in_array( $wcar_new_status, [ 'processing', 'completed' ], true )
			) {
			$user_id = get_current_user_id();
			$order   = wc_get_order( $order_id );
			if ( version_compare( $woocommerce->version, '3.0.0', '>=' ) ) {
					$user_id = $order->get_user_id();
			} else {
				$user_id = $order->user_id;
			}

			$is_recoverd = $this->wcar_check_order_is_recovered( $order_id );

			if ( $is_recoverd ) {
				$order = wc_get_order( $order_id );
				/* translators: %d order id */
				$email_heading = sprintf( __( 'New Customer Order - Recovered Order ID: %d', 'woo-cart-abandonment-recovery' ), $order_id );
				$blogname      = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
				/* translators: %d order id */
				$email_subject = sprintf( __( 'New Customer Order - Recovered Order ID: %d', 'woo-cart-abandonment-recovery' ), $order_id );
				$user_email    = get_option( 'admin_email' );
				$headers[]     = 'From: Admin <' . $user_email . '>';
				$headers[]     = 'Content-Type: text/html';

				ob_start();
				wc_get_template(
					'emails/admin-new-order.php',
					[
						'order'              => $order,
						'email_heading'      => $email_heading,
						'sent_to_admin'      => false,
						'plain_text'         => false,
						'email'              => true,
						'additional_content' => '',
					]
				);

				$email_body = ob_get_clean();
				wc_mail( $user_email, $email_subject, $email_body, $headers );
			}
		}
	}

	/**
	 * This function will check if cart is recoverd from woocommerce and WCAR.
	 *
	 * @param int $order_id order id.
	 */
	public function wcar_check_order_is_recovered( $order_id ) {

		global $wpdb;
		$order                       = wc_get_order( $order_id );
		$email                       = $order->get_billing_email();
		$cart_abandonment_table_name = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
		$wcar_status = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT `order_status` FROM {$cart_abandonment_table_name} WHERE `email` = %s AND `order_status` = %s ORDER BY `time` DESC LIMIT 1", //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email,
				WCF_CART_COMPLETED_ORDER
			)
		); // db call ok; no cache ok.
		$woo_status  = $order->get_status();

		if ( 'completed' === $wcar_status && in_array( $woo_status, [ 'completed', 'processing' ], true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Update the Order status.
	 *
	 * @param int    $order_id order id.
	 * @param string $old_order_status old order status.
	 * @param string $new_order_status new order status.
	 */
	public function wcf_ca_update_order_status( $order_id, $old_order_status, $new_order_status ): void {

		$acceptable_order_statuses = Cartflows_Ca_Helper::get_instance()->get_acceptable_order_statuses();

		if ( ( WCF_CART_FAILED_ORDER === $new_order_status ) ) {
			return;
		}

		if ( $order_id && is_array( $acceptable_order_statuses ) && ! empty( $acceptable_order_statuses ) && in_array( $new_order_status, $acceptable_order_statuses, true ) ) {

			$order = wc_get_order( $order_id );

			// An order recovers at most one row. A later move between accepted
			// statuses (processing -> completed) would otherwise credit the same
			// order to another of the buyer's open rows.
			if ( $this->is_order_already_recovered( $order ) ) {
				return;
			}

			$order_email = $order->get_billing_email();

			// The order's own row, when it was already abandoned or lost, is the one
			// it recovers. The email lookup returns the buyer's newest such row, which
			// can be one from another device, and the order's own row would keep
			// sending. Its email must match, as the lookup's would.
			$captured_data = $this->get_linked_row( $order, [ WCF_CART_ABANDONED_ORDER, WCF_CART_LOST_ORDER ] );
			if ( ! $captured_data || 0 !== strcasecmp( (string) ( $captured_data->email ?? '' ), (string) $order_email ) || ! $this->is_in_recovery_window( $captured_data ) ) {
				$captured_data = $this->get_captured_data_by_email( $order_email );
			}

			// The email lookup only finds abandoned or lost rows. The row the order
			// was placed from, still in progress, is otherwise cleared by the
			// thank-you page, which the buyer may never reach, e.g. an upsell step,
			// a closed tab or a gateway callback.
			// The order was just loaded, so it carries the link if there is one.
			$linked_row = $this->get_linked_row( $order, [ WCF_CART_NORMAL_ORDER ] );

			global $wpdb;
			$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

			// Cleared also when an older abandoned row with this email is recovered
			// below; the linked row is in progress, so it is never that row. The
			// session binding is kept, so a save that races the order is skipped
			// by the recent-order check in save_cart_abandonment_data().
			if ( $linked_row ) {
				$this->delete_in_progress_row( $linked_row->session_id );
			}

			if ( $captured_data && is_object( $captured_data ) ) {
				$capture_status = $captured_data->order_status;

				if ( ( WCF_CART_NORMAL_ORDER === $capture_status ) ) {
					$wpdb->delete( $cart_abandonment_table, [ 'session_id' => sanitize_key( $captured_data->session_id ) ] ); // db call ok; no cache ok.
				}

				if ( ( WCF_CART_ABANDONED_ORDER === $capture_status || WCF_CART_LOST_ORDER === $capture_status ) ) {
					$this->skip_future_emails_when_order_is_completed( sanitize_key( $captured_data->session_id ), false, $order_id );
					$this->trigger_zapier_webhook( $captured_data->session_id, WCF_CART_COMPLETED_ORDER );
					$note = __( 'This order was abandoned & subsequently recovered.', 'woo-cart-abandonment-recovery' );
					$order->add_order_note( $note );
					$order->update_meta_data( '_cartflows_ca_recovered', 'yes' );
					$order->save();
					// The buyer's own in-progress row from this session is superseded by the
					// recovered one. A session bound to someone else's row, e.g. a shop
					// manager completing the order from the orders list, keeps its binding.
					$current_session_id = $this->get_session_row_id();
					if ( $current_session_id === $captured_data->session_id ) {
						// Bound to the recovered row itself.
						$this->unbind_session_row();
					} elseif ( $current_session_id ) {
						$current_row = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $current_session_id );
						if ( ! $current_row ) {
							// The bound row is gone, so the binding leads nowhere.
							$this->unbind_session_row();
						} elseif ( 0 === strcasecmp( (string) $current_row->email, (string) $order_email ) ) {
							$wpdb->delete(
								$cart_abandonment_table,
								[
									'session_id'   => sanitize_key( $current_session_id ),
									'order_status' => WCF_CART_NORMAL_ORDER,
									'email'        => $order_email,
								]
							); // db call ok; no cache ok.
							$this->unbind_session_row();
						}
					}

					$wcar_email_admin_recovery = get_option( 'wcar_email_admin_on_recovery' );
					if ( 'on' === $wcar_email_admin_recovery ) {
						$this->wcar_send_successful_recovery_email_to_admin( $order_id, $old_order_status, $new_order_status );
					}
				}
			}
		}
	}

	/**
	 * Record on the order which row it was placed from.
	 *
	 * Runs in the buyer's checkout request, before the payment gateway sets the
	 * order's status, so wcf_ca_update_order_status() can find the row later in
	 * any request, e.g. a gateway callback or an admin changing the status.
	 *
	 * The classic checkout passes the order ID, the posted data and the order,
	 * block checkout only the order. The passed order is updated in place, so
	 * later callbacks in the same request that use it also see the link.
	 *
	 * @param int|WC_Order  $order_or_id Order or order ID.
	 * @param array|null    $posted_data Posted checkout data, unused.
	 * @param WC_Order|null $order       Order, when the first argument is its ID.
	 * @since 2.2.3
	 * @return void
	 */
	public function link_order_to_session_row( $order_or_id, $posted_data = null, $order = null ): void {
		unset( $posted_data );

		if ( ! $order instanceof WC_Order ) {
			$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		}

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$session_id = $this->get_session_row_id();
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return;
		}

		$order->update_meta_data( self::ORDER_ROW_META, sanitize_key( $session_id ) );
		$order->update_meta_data( self::ORDER_LINK_TIME_META, (string) time() );
		$order->save_meta_data();
	}

	/**
	 * Clear the in-progress row an order was placed from, when the status the
	 * order is headed for is excluded.
	 *
	 * For plugins that hold a placed order in a status of their own, e.g. while
	 * the buyer is on an upsell step, and set its real status later, possibly
	 * after the cut-off. Without this the cart would be abandoned and emailed
	 * although the order was placed. Call it when the order is put on hold,
	 * with the status it will get afterwards; the row is cleared as the
	 * thank-you page would clear it.
	 *
	 * Only a row still in progress is cleared. An abandoned or lost row is left
	 * for wcf_ca_update_order_status(), which credits the recovery once the
	 * order reaches its real status. The session binding is kept, so a save that
	 * races the order is skipped by the recent-order check in
	 * save_cart_abandonment_data(); add the holding status with the
	 * `cartflows_ca_held_order_statuses` filter so that check counts the order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status Status the order will be given, with or without the wc- prefix.
	 * @since 2.2.3
	 * @return bool Whether a row was cleared.
	 */
	public function clear_order_cart( $order, $status ): bool {
		if ( ! $order instanceof WC_Order || ! is_string( $status ) || '' === $status ) {
			return false;
		}

		$excluded = Cartflows_Ca_Helper::get_instance()->get_acceptable_order_statuses();
		if ( ! is_array( $excluded ) || empty( $excluded ) || ! in_array( (string) preg_replace( '/^wc-/', '', $status ), $excluded, true ) ) {
			return false;
		}

		if ( $order->get_id() ) {
			// The caller's order object may have been loaded before the order was
			// linked, or before it was placed again and linked anew.
			$stored = wc_get_order( $order->get_id() );
			if ( $stored instanceof WC_Order ) {
				$order = $stored;
			}
		}

		$row = $this->get_linked_row( $order, [ WCF_CART_NORMAL_ORDER ] );
		if ( ! $row ) {
			return false;
		}

		return $this->delete_in_progress_row( $row->session_id );
	}

	/**
	 * Delete a row if it is still in progress.
	 *
	 * The status is matched in the delete itself, so a row the abandonment cron
	 * has just marked abandoned keeps its scheduled emails' history.
	 *
	 * @param string $session_id Row session id.
	 * @since 2.2.3
	 * @return bool Whether a row was deleted.
	 */
	private function delete_in_progress_row( $session_id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete(
			$wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE,
			[
				'session_id'   => sanitize_key( (string) $session_id ),
				'order_status' => WCF_CART_NORMAL_ORDER,
			]
		); // db call ok; no cache ok.
	}

	/**
	 * The row an order was placed from, when it is in one of the given states.
	 *
	 * @param WC_Order|mixed $order    Order; anything else returns null.
	 * @param string[]       $statuses Row statuses to accept.
	 * @since 2.2.3
	 * @return object|null
	 */
	private function get_linked_row( $order, array $statuses ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$session_id = $order->get_meta( self::ORDER_ROW_META );
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return null;
		}

		$row = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $session_id );
		if ( ! $row || ! in_array( $row->order_status, $statuses, true ) ) {
			return null;
		}

		// When the order's first status isn't excluded the browser stays bound to
		// the row, so a later checkout there saves a new cart into it. A row saved
		// after the order was placed, beyond a save racing it, holds that newer
		// cart, not this order's. Placed is when the order was linked.
		$linked_at = (int) $order->get_meta( self::ORDER_LINK_TIME_META );
		if ( $linked_at <= 0 ) {
			return null;
		}
		$saved = ! empty( $row->time ) ? strtotime( get_gmt_from_date( (string) $row->time ) . ' UTC' ) : false;
		if ( false !== $saved && $saved > $linked_at + self::ORDER_ROW_GRACE ) {
			return null;
		}

		return $row;
	}

	/**
	 *  Unsubscribe the user from the mailing list.
	 */
	public function unsubscribe_cart_abandonment_emails(): void {

		$unsubscribe  = filter_input( INPUT_GET, 'unsubscribe', FILTER_VALIDATE_BOOLEAN );
		$wcf_ac_token = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( 'wcf_ac_token', 'GET' );

		if ( $unsubscribe && ! empty( $wcf_ac_token ) ) {
			// Preview/test emails link to a placeholder cart that doesn't exist, so show
			// what the customer would see without touching any row.
			$token_data = $this->wcf_decode_token( $wcf_ac_token );
			if ( is_array( $token_data ) && isset( $token_data['wcf_preview_email'] ) && '1' === (string) $token_data['wcf_preview_email'] ) {
				$unsubscribe_notice = apply_filters(
					'woo_ca_recovery_email_unsubscribe_notice',
					__( 'You have successfully unsubscribed from our email list.', 'woo-cart-abandonment-recovery' )
				);

				wp_die( esc_html( $unsubscribe_notice ), esc_html__( 'Unsubscribed', 'woo-cart-abandonment-recovery' ), [ 'response' => 200 ] );
			}
		}

		if ( $unsubscribe && $this->is_valid_token( $wcf_ac_token ) ) {
			$token_data = $this->wcf_decode_token( $wcf_ac_token );
			if ( isset( $token_data['wcf_session_id'] ) ) {
				$session_id = $token_data['wcf_session_id'];

				global $wpdb;
				$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
				$wpdb->update(
					$cart_abandonment_table,
					[ 'unsubscribed' => true ],
					[ 'session_id' => $session_id ]
				); // db call ok; no cache ok.

				do_action( 'wcar_after_unsubscribe_cart_abandonment_emails', $token_data );

				$unsubscribe_notice = apply_filters(
					'woo_ca_recovery_email_unsubscribe_notice',
					__( 'You have successfully unsubscribed from our email list.', 'woo-cart-abandonment-recovery' )
				);

				wp_die( esc_html( $unsubscribe_notice ), esc_html__( 'Unsubscribed', 'woo-cart-abandonment-recovery' ), [ 'response' => 200 ] );
			}
		} elseif ( $unsubscribe && ! empty( $wcf_ac_token ) ) {
			// Unsigned links (emails sent before v2.1.1), tampered links, or a cart that no longer exists.
			$invalid_notice = apply_filters(
				'woo_ca_recovery_email_unsubscribe_invalid_notice',
				__( 'This unsubscribe link is no longer valid. If you still receive cart reminder emails, please use the unsubscribe link in the most recent one.', 'woo-cart-abandonment-recovery' )
			);

			wp_die( esc_html( $invalid_notice ), esc_html__( 'Link expired', 'woo-cart-abandonment-recovery' ), [ 'response' => 200 ] );
		}
	}

	/**
	 * Restore cart abandonemnt data on checkout page.
	 */
	public function restore_cart_abandonment_data(): void {
		global $woocommerce;
		$result = [];
		// Restore only of user is not logged in.
		$wcf_ac_token = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( 'wcf_ac_token', 'GET' );

		if ( $this->is_valid_token( $wcf_ac_token ) ) {

			// Check if `wcf_restore_token` exists to restore cart data.
			$token_data = $this->wcf_decode_token( $wcf_ac_token );
			if ( is_array( $token_data ) && isset( $token_data['wcf_session_id'] ) ) {
				$result = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $token_data['wcf_session_id'] );
				if ( $result && ( WCF_CART_ABANDONED_ORDER === $result->order_status || WCF_CART_LOST_ORDER === $result->order_status ) ) {
					$this->bind_session_row( $token_data['wcf_session_id'] );
				}
			}

			if ( $result ) {
				$cart_content = maybe_unserialize( $result->cart_contents );

				if ( $cart_content ) {
					$woocommerce->cart->empty_cart();
					wc_clear_notices();
					foreach ( $cart_content as $cart_item ) {

						$cart_item_data = [];
						$variation_data = [];
						$id             = $cart_item['product_id'];
						$qty            = $cart_item['quantity'];

						// Skip bundled products when added main product.
						if ( isset( $cart_item['bundled_by'] ) ) {
							continue;
						}

						if ( isset( $cart_item['variation'] ) ) {
							foreach ( $cart_item['variation']  as $key => $value ) {
								$variation_data[ $key ] = $value;
							}
						}

						$cart_item_data = $cart_item;

						$woocommerce->cart->add_to_cart( $id, $qty, $cart_item['variation_id'], $variation_data, $cart_item_data );
					}

					// Compared as a string, so a coupon whose code is "0" is still applied.
					if ( '' !== (string) ( $token_data['wcf_coupon_code'] ?? '' ) && ! $woocommerce->cart->applied_coupons ) {
						$woocommerce->cart->add_discount( $token_data['wcf_coupon_code'] );
					}
				}
				$other_fields = maybe_unserialize( $result->other_fields );

				$parts = explode( ',', $other_fields['wcf_location'] );
				if ( count( $parts ) > 1 ) {
					$country = $parts[0];
					$city    = trim( $parts[1] );
				} else {
					$country = $parts[0];
					$city    = '';
				}

				foreach ( $other_fields as $key => $value ) {
					if ( 'wcf_ca_owner_id' === $key ) {
						continue;
					}
					$key           = str_replace( 'wcf_', '', $key );
					$_POST[ $key ] = sanitize_text_field( $value );
				}

				$page_id = get_the_ID();

				$block_checkout = ! empty( $page_id ) && Cartflows_Ca_Helper::get_instance()->is_block_checkout( $page_id );
				$prefix         = $block_checkout ? 'billing-' : 'billing_';
				$email_prefix   = $block_checkout ? '' : 'billing_';

				$_POST[ $prefix . 'first_name' ]  = sanitize_text_field( $other_fields['wcf_first_name'] );
				$_POST[ $prefix . 'last_name' ]   = sanitize_text_field( $other_fields['wcf_last_name'] );
				$_POST[ $prefix . 'phone' ]       = sanitize_text_field( $other_fields['wcf_phone_number'] );
				$_POST[ $email_prefix . 'email' ] = sanitize_email( $result->email );
				$_POST[ $prefix . 'city' ]        = sanitize_text_field( $city );
				$_POST[ $prefix . 'country' ]     = sanitize_text_field( $country );

				// Update the Cart Contents. This will be useful when there are product addons fields added in the cart data.
				$woocommerce->cart->set_cart_contents( $cart_content );

				do_action( 'wcar_after_restore_cart_abandonment_data', $token_data );
			}
		}
	}

	/**
	 * Add notice to inform user about test email checkout page.
	 */
	public function test_email_checkout_page(): void {

		$wcf_ac_token = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( 'wcf_ac_token', 'GET' );
		$token_data   = $this->wcf_decode_token( $wcf_ac_token );
		if ( is_checkout() && ! is_wc_endpoint_url() && isset( $token_data['wcf_preview_email'] ) && $token_data['wcf_preview_email'] ) {
			wc_print_notice( __( 'This checkout page was generated by the Cart Abandonment Recovery for WooCommerce plugin for testing.', 'woo-cart-abandonment-recovery' ), 'notice' );
		}
	}

	/**
	 * Load cart abandonemnt tracking script.
	 *
	 * @return void
	 */
	public function cart_abandonment_tracking_script(): void {

		global $post;

		$post_id = isset( $post->ID ) ? intval( $post->ID ) : 0;

		/**
		 * Use the filter to exclude the specific checkout pages from the cart abandonment tracking.
		 *
		 * @param WP_Post $post_id The current page's Post ID.
		 * @return bool The true/false weather to exclude the page or not.
		 *
		 * @since 1.3.0
		 */
		if ( apply_filters( 'woo_ca_exclude_specific_checkout_page', false, $post_id ) ) {
			return;
		}

		$wcf_ca_ignore_users = get_option( 'wcf_ca_ignore_users' );
		$current_user        = wp_get_current_user();
		$roles               = $current_user->roles;
		$role                = array_shift( $roles );

		if ( ! empty( $role ) && ( ! empty( $wcf_ca_ignore_users ) && is_array( $wcf_ca_ignore_users ) ) ) {
			foreach ( $wcf_ca_ignore_users as $user ) {
				if ( $role === $user ) {
					return;
				}
			}
		}

		wp_enqueue_script(
			'cartflows-cart-abandonment-tracking',
			CARTFLOWS_CART_ABANDONMENT_TRACKING_URL . 'assets/js/cart-abandonment-tracking.js',
			[ 'jquery' ],
			CARTFLOWS_CA_VER,
			true
		);

		$vars = [
			'ajaxurl'                   => admin_url( 'admin-ajax.php' ),
			'_nonce'                    => wp_create_nonce( 'cartflows_save_cart_abandonment_data' ),
			'_gdpr_nonce'               => wp_create_nonce( 'cartflows_skip_cart_tracking_gdpr' ),
			'_post_id'                  => $post_id,
			'_show_gdpr_message'        => ( wcf_ca()->utils->is_gdpr_enabled() && ! isset( $_COOKIE['wcf_ca_skip_track_data'] ) ),
			'_gdpr_message'             => wcf_ca()->utils->wcar_get_option( 'wcf_ca_gdpr_message' ),
			'_gdpr_nothanks_msg'        => __( 'No Thanks', 'woo-cart-abandonment-recovery' ),
			'_gdpr_after_no_thanks_msg' => __( 'You won\'t receive further emails from us, thank you!', 'woo-cart-abandonment-recovery' ),
			'enable_ca_tracking'        => true,
			'_is_block_based_checkout'  => ! empty( $post_id ) && Cartflows_Ca_Helper::get_instance()->is_block_checkout( $post_id ),
		];

		$vars = apply_filters( 'cart_abandonment_vars', $vars );

		wp_localize_script( 'cartflows-cart-abandonment-tracking', 'wcf_ca_vars', $vars );
	}

	/**
	 * Validate the token before use.
	 *
	 * @param  string $token token form the url.
	 * @return bool
	 */
	public function is_valid_token( $token ) {
		$is_valid   = false;
		$token_data = $this->wcf_decode_token( $token );
		if ( is_array( $token_data ) && array_key_exists( 'wcf_session_id', $token_data ) ) {
			$result = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $token_data['wcf_session_id'] );
			if ( isset( $result ) ) {
				$is_valid = true;
			}
		}
		return $is_valid;
	}

	/**
	 * Execute Zapier webhook for further action inside Zapier.
	 *
	 * @since 1.0.0
	 */
	public function update_order_status(): void {

		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		$email_history_table    = $wpdb->prefix . CARTFLOWS_CA_EMAIL_HISTORY_TABLE;
		$minutes                = wcf_ca()->utils->get_cart_abandonment_tracking_cut_off_time();
		$email_instance         = Cartflows_Ca_Email_Schedule::get_instance();

		/**
		 * Delete abandoned cart orders if empty.
		 */
		$this->delete_empty_abandoned_order();

		$wp_current_datetime = current_time( WCF_CA_DATETIME_FORMAT );
		$abandoned_ids       = $wpdb->get_results(
			$wpdb->prepare( "SELECT `session_id` FROM {$cart_abandonment_table} WHERE `order_status` = %s AND ADDDATE( `time`, INTERVAL %d MINUTE) <= %s", WCF_CART_NORMAL_ORDER, $minutes, $wp_current_datetime ), //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		); // db call ok; no cache ok.

		foreach ( $abandoned_ids as $session_id ) {

			if ( isset( $session_id['session_id'] ) ) {

				$current_session_id = $session_id['session_id'];
				$email_instance->schedule_emails( $current_session_id );

				$coupon_code               = '';
				$wcf_ca_coupon_code_status = get_option( 'wcf_ca_coupon_code_status' );

				if ( 'on' === $wcf_ca_coupon_code_status ) {
					$discount_type        = get_option( 'wcf_ca_discount_type' );
					$discount_type        = $discount_type ? $discount_type : 'percent';
					$amount               = get_option( 'wcf_ca_coupon_amount' );
					$amount               = $amount ? $amount : WCF_DEFAULT_COUPON_AMOUNT;
					$coupon_expiry_date   = get_option( 'wcf_ca_coupon_expiry' );
					$coupon_expiry_unit   = get_option( 'wcf_ca_coupon_expiry_unit' );
					$coupon_expiry_date   = Cartflows_Ca_Helper::get_instance()->get_coupon_expiry_timestamp( $wp_current_datetime, $coupon_expiry_date, $coupon_expiry_unit );
					$free_shipping_coupon = get_option( 'wcf_ca_free_shipping_coupon' );
					
					if ( is_object( $free_shipping_coupon ) && isset( $free_shipping_coupon->meta_value ) ) {
						$free_shipping = $free_shipping_coupon->meta_value ? 'yes' : 'no';
					} else {
						$free_shipping = $free_shipping_coupon ? 'yes' : 'no';
					}

					$individual_use_only = get_option( 'wcf_ca_individual_use_only' );

					if ( is_object( $individual_use_only ) && isset( $individual_use_only->meta_value ) ) {
						$individual_use = $individual_use_only->meta_value ? 'yes' : 'no';
					} else {
						$individual_use = $individual_use_only ? 'yes' : 'no';
					}

					$coupon_code = $email_instance->generate_coupon_code( $discount_type, $amount, $coupon_expiry_date, $free_shipping, $individual_use );
				}

				$wpdb->update(
					$cart_abandonment_table,
					[
						'order_status' => WCF_CART_ABANDONED_ORDER,
						'coupon_code'  => $coupon_code,
					],
					[ 'session_id' => $current_session_id ]
				); // db call ok; no cache ok.

				$this->trigger_zapier_webhook( $current_session_id, WCF_CART_ABANDONED_ORDER );

				$checkout_details = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $current_session_id );
				do_action( 'wcf_ca_process_abandoned_order', $checkout_details );
			}
		}

		/**
		 * Send scheduled emails.
		 */
		$this->send_emails_to_callback();
		do_action( 'wcf_ca_send_notices' );

		// Update order status to lost after campaign complete.
		// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$cart_abandonment_table} as ca SET order_status = 'lost' WHERE ca.order_status = %s AND DATE(ca.time) <= DATE_SUB( %s , INTERVAL %s DAY)
              AND ( (SELECT count(*) FROM {$email_history_table} WHERE ca_session_id = ca.session_id ) =
              (SELECT count(*) FROM {$email_history_table} WHERE ca_session_id = ca.session_id AND email_sent = 1) )",
				WCF_CART_ABANDONED_ORDER,
				$wp_current_datetime,
				wcf_ca()->utils->wcar_get_option( 'wcf_ca_cart_lost_time', WCF_DEFAULT_CART_LOST_TIME )
			)
		); // db call ok; no cache ok.
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		/**
		 * Delete garbage coupons.
		 */
		$wcf_ca_auto_delete_coupons = get_option( 'wcf_ca_auto_delete_coupons' );

		if ( isset( $wcf_ca_auto_delete_coupons ) && 'on' === $wcf_ca_auto_delete_coupons ) {
			Cartflows_Ca_Setting_Functions::get_instance()->delete_used_and_expired_coupons();
		}
	}

	/**
	 * Validates that a webhook URL is safe to use as an outbound HTTP target.
	 *
	 * Rejects non-HTTP/HTTPS schemes, loopback hostnames, and private/reserved
	 * IP ranges to prevent Server-Side Request Forgery (SSRF).
	 *
	 * @param string $url The URL to validate.
	 * @return bool True if the URL is safe to request, false otherwise.
	 */
	private function is_safe_webhook_url( $url ): bool {
		if ( empty( $url ) || ! wp_http_validate_url( $url ) ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		// Block loopback hostnames not caught by wp_http_validate_url().
		if ( in_array( $host, array( 'localhost', '::1', '[::1]' ), true ) ) {
			return false;
		}

		// Block private and reserved IP ranges (includes 169.254.x.x link-local
		// used by AWS/GCP/Azure metadata services).
		if ( filter_var( $host, FILTER_VALIDATE_IP )
			&& ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE )
		) {
			return false;
		}

		return true;
	}

	/**
	 * Stops the webhook request from following a redirect to an unsafe URL.
	 *
	 * Runs on the Requests `before_redirect_check` hook for each response the
	 * webhook request gets. When the response redirects to a URL that fails
	 * is_safe_webhook_url(), its Location header is removed, so Requests returns
	 * the redirect response instead of following it. Without this, a webhook URL
	 * that passes the check could redirect the request to an internal address or
	 * a blocked port.
	 *
	 * @since 2.2.3
	 *
	 * @param object $response Requests response for the current hop.
	 * @return void
	 */
	private function strip_unsafe_webhook_redirect( $response ): void {
		if ( ! is_object( $response ) || ! method_exists( $response, 'is_redirect' ) || ! $response->is_redirect() ) {
			return;
		}

		$location = isset( $response->headers['location'] ) ? (string) $response->headers['location'] : '';

		if ( '' === $location ) {
			return;
		}

		// Requests resolves a relative Location against the current URL before following it, so check that same URL.
		$target = WP_Http::make_absolute_url( $location, (string) $response->url );

		if ( ! $this->is_safe_webhook_url( $target ) ) {
			unset( $response->headers['location'] );
		}
	}

	/**
	 * Send zapier webhook.
	 *
	 * @param string $session_id   session id.
	 * @param string $order_status order status.
	 */
	public function trigger_zapier_webhook( $session_id, $order_status ): void {

		$checkout_details = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $session_id );

		if ( $checkout_details && wcf_ca()->utils->is_zapier_trigger_enabled() ) {
			$trigger_details = [];
			$url             = get_option( 'wcf_ca_zapier_cart_abandoned_webhook' );

			if ( ! $this->is_safe_webhook_url( $url ) ) {
				return;
			}

			$other_details                       = maybe_unserialize( $checkout_details->other_fields );
			$trigger_details['first_name']       = $other_details['wcf_first_name'];
			$trigger_details['last_name']        = $other_details['wcf_last_name'];
			$trigger_details['phone_number']     = $other_details['wcf_phone_number'];
			$trigger_details['billing_address']  = $other_details['wcf_billing_company'] . ' ' . $other_details['wcf_billing_address_1'] . ', ' . $other_details['wcf_billing_state'] . ', ' . $other_details['wcf_location'] . ', ' . $other_details['wcf_billing_postcode'];
			$trigger_details['billing_address']  = trim( $trigger_details['billing_address'], ', ' );
			$trigger_details['shipping_address'] = $other_details['wcf_shipping_company'] . ' ' . $other_details['wcf_shipping_address_1'] . ', ' . $other_details['wcf_shipping_city'] . ', ' . $other_details['wcf_shipping_state'] . ', ' . $other_details['wcf_shipping_postcode'];
			$trigger_details['shipping_address'] = trim( $trigger_details['shipping_address'], ', ' );
			$trigger_details['email']            = $checkout_details->email;
			$token_data                          = [ 'wcf_session_id' => $checkout_details->session_id ];
			$trigger_details['checkout_url']     = Cartflows_Ca_Helper::get_instance()->get_checkout_url( $checkout_details->checkout_id, $token_data );
			$trigger_details['product_names']    = Cartflows_Ca_Helper::get_instance()->get_comma_separated_products( $checkout_details->cart_contents );
			$trigger_details['coupon_code']      = $checkout_details->coupon_code;
			$trigger_details['order_status']     = $order_status;
			$trigger_details['cart_total']       = $checkout_details->cart_total;
			$trigger_details['product_table']    = Cartflows_Ca_Email_Schedule::get_instance()->get_email_product_block( $checkout_details->cart_contents, $checkout_details->cart_total, isset( $checkout_details->email_template_id ) ? (int) $checkout_details->email_template_id : 0, 'webhook' );

			$trigger_details = apply_filters( 'woo_ca_webhook_trigger_details', $trigger_details );

			$parameters = http_build_query( $trigger_details );

			do_action( 'wcf_ca_before_trigger_webhook', $trigger_details, $checkout_details, $order_status );

			// Every redirect must pass the same check as the saved URL. wp_safe_remote_post() has core
			// validate each redirect target, and the guard below also runs is_safe_webhook_url() on it.
			$redirect_guard = function ( $response ): void {
				$this->strip_unsafe_webhook_redirect( $response );
			};

			add_action( 'requests-requests.before_redirect_check', $redirect_guard );

			try {
				wp_safe_remote_post(
					$url,
					[
						'body'        => $parameters,
						'redirection' => '5',
						'httpversion' => '1.0',
						'blocking'    => true,
						'headers'     => [],
						'cookies'     => [],
					]
				);
			} finally {
				remove_action( 'requests-requests.before_redirect_check', $redirect_guard );
			}
		}
	}

	/**
	 * Sanitize post array.
	 *
	 * @param string $action action name to verify nonce.
	 *
	 * @return array
	 */
	public function sanitize_post_data( $action ) {

		check_ajax_referer( $action, 'security' );

		$input_post_values = [
			'wcf_billing_company'     => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_email'               => [
				'default'  => '',
				'sanitize' => FILTER_SANITIZE_EMAIL,
			],
			'wcf_billing_address_1'   => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_billing_address_2'   => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_billing_state'       => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_billing_postcode'    => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_first_name' => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_last_name'  => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_company'    => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_country'    => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_address_1'  => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_address_2'  => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_city'       => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_state'      => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_shipping_postcode'   => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_order_comments'      => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_name'                => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_surname'             => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_phone'               => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_country'             => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_city'                => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
			'wcf_post_id'             => [
				'default'  => 0,
				'sanitize' => FILTER_SANITIZE_NUMBER_INT,
			],
			'wcf_gdpr_phone_consent'  => [
				'default'  => '',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			],
		];

		$sanitized_post = [];
		foreach ( $input_post_values as $key => $input_post_value ) {

			if ( isset( $_POST[ $key ] ) ) {
				if ( 'FILTER_SANITIZE_STRING' === $input_post_value['sanitize'] ) {
					$sanitized_post[ $key ] = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( $key, 'POST' );
				} else {
					$sanitized_post[ $key ] = filter_input( INPUT_POST, $key, $input_post_value['sanitize'] );
				}
			} else {
				$sanitized_post[ $key ] = $input_post_value['default'];
			}
		}
		return $sanitized_post;
	}

	/**
	 * Save cart abandonment tracking and schedule new event.
	 *
	 * @since 1.0.0
	 */
	public function save_cart_abandonment_data(): void {
		check_ajax_referer( 'cartflows_save_cart_abandonment_data', 'security' );
		$post_data = $this->sanitize_post_data( 'cartflows_save_cart_abandonment_data' );
		if ( isset( $post_data['wcf_email'] ) ) {
			$user_email = sanitize_email( $post_data['wcf_email'] );
			global $wpdb;
			$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

			// Verify if email is already exists.
			$session_id               = $this->get_session_row_id();
			$session_checkout_details = null;
			$bound_row_cleared        = false;
			if ( isset( $session_id ) ) {
				$session_checkout_details = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $session_id );
				if ( ! $session_checkout_details ) {
					// The bound row is gone, possibly deleted by another session sharing it
					// through a recovery link. Start a new row rather than recreate that one.
					$session_id        = md5( uniqid( wp_rand(), true ) );
					$bound_row_cleared = true;
				}
			} else {
				// Only adopt an existing row when the visitor has proven they own the email.
				$session_checkout_details = $this->get_owned_checkout_details_by_email( $user_email );
				if ( $session_checkout_details ) {
					$session_id = $session_checkout_details->session_id;
					$this->bind_session_row( $session_id );
				} else {
					$session_id = md5( uniqid( wp_rand(), true ) );
				}
			}

			$checkout_details = $this->prepare_abandonment_data( $post_data );

			if ( isset( $session_checkout_details ) && WCF_CART_COMPLETED_ORDER === $session_checkout_details->order_status ) {
				$this->unbind_session_row();
				$session_id               = md5( uniqid( wp_rand(), true ) );
				$session_checkout_details = null;
				$bound_row_cleared        = true;
			}

			// Placing the order clears the bound row. A save that read the session
			// before then, e.g. one sent while the order was being placed, would
			// otherwise start a row for a cart that was just bought.
			if ( $bound_row_cleared && isset( $checkout_details['cart_total'] ) && $checkout_details['cart_total'] > 0 && $this->has_recent_order( $user_email ) ) {
				$this->unbind_session_row();
				// Tells the tracking script nothing was saved, so it sends the next change.
				wp_send_json_success( [ 'skipped' => true ] );
			}

			$checkout_details = $this->apply_row_owner( $checkout_details, $session_checkout_details );

			// Whether the row was written, so the tracking script can send the save again if not.
			$saved = true;

			if ( isset( $checkout_details['cart_total'] ) && $checkout_details['cart_total'] > 0 ) {

				if ( ( ! is_null( $session_id ) ) && ! is_null( $session_checkout_details ) ) {

					// Updating row in the Database where users Session id = same as prevously saved in Session.
					$updated = $wpdb->update(
						$cart_abandonment_table,
						$checkout_details,
						[ 'session_id' => $session_id ]
					); // db call ok; no cache ok.

					// No rows changed is a success when the same data was saved within the
					// same second. It is a failure only when the query failed or the row is
					// gone, so the script sends the next change.
					$saved = false !== $updated && ( $updated > 0 || Cartflows_Ca_Helper::get_instance()->get_checkout_details( $session_id ) );

					// Re-issues the binding cookie if it expired or was never set.
					$this->sync_binding_cookie();

				} else {

					$checkout_details['session_id'] = sanitize_text_field( $session_id );
					// Inserting row into Database.
					$saved = (bool) $wpdb->insert(
						$cart_abandonment_table,
						$checkout_details
					); // db call ok; no cache ok.

					// Storing session_id in WooCommerce session. Marked as created first,
					// so the binding cookie carries it. A failed insert doesn't bind the
					// session to the missing row, so the next save inserts again.
					if ( $saved ) {
						$this->remember_created_row( $session_id );
						$this->bind_session_row( $session_id );
					}
				}
			} else {
				$wpdb->delete( $cart_abandonment_table, [ 'session_id' => sanitize_key( $session_id ) ] ); // db call ok; no cache ok.
				// A binding to the deleted row would read as cleared by an order on the next save.
				$this->unbind_session_row();
			}

			if ( ! $saved ) {
				// Nothing was written, so listeners (e.g. Pro marking the visitor as
				// captured) aren't told it was.
				wp_send_json_error();
			}

			do_action( 'wcf_ca_after_save_abandonment_data', $session_id, $checkout_details );

			wp_send_json_success();
		}
	}

	/**
	 * Prepare cart data to save for abandonment.
	 *
	 * @param array $post_data post data.
	 * @return array
	 */
	public function prepare_abandonment_data( $post_data = [] ) {

		if ( function_exists( 'WC' ) ) {

			// Retrieving cart total value and currency.
			$cart_total = WC()->cart->total;

			$payment_gateway = WC()->session->chosen_payment_method;

			// Retrieving cart products and their quantities.
			$products             = WC()->cart->get_cart();
			$current_time         = current_time( WCF_CA_DATETIME_FORMAT );
			$default_other_fields = [
				'wcf_billing_company'     => $post_data['wcf_billing_company'],
				'wcf_billing_address_1'   => $post_data['wcf_billing_address_1'],
				'wcf_billing_address_2'   => $post_data['wcf_billing_address_2'],
				'wcf_billing_state'       => $post_data['wcf_billing_state'],
				'wcf_billing_postcode'    => $post_data['wcf_billing_postcode'],
				'wcf_shipping_first_name' => $post_data['wcf_shipping_first_name'],
				'wcf_shipping_last_name'  => $post_data['wcf_shipping_last_name'],
				'wcf_shipping_company'    => $post_data['wcf_shipping_company'],
				'wcf_shipping_country'    => $post_data['wcf_shipping_country'],
				'wcf_shipping_address_1'  => $post_data['wcf_shipping_address_1'],
				'wcf_shipping_address_2'  => $post_data['wcf_shipping_address_2'],
				'wcf_shipping_city'       => $post_data['wcf_shipping_city'],
				'wcf_shipping_state'      => $post_data['wcf_shipping_state'],
				'wcf_shipping_postcode'   => $post_data['wcf_shipping_postcode'],
				'wcf_order_comments'      => $post_data['wcf_order_comments'],
				'wcf_first_name'          => $post_data['wcf_name'],
				'wcf_last_name'           => $post_data['wcf_surname'],
				'wcf_phone_number'        => $post_data['wcf_phone'],
				'wcf_country'             => $post_data['wcf_country'],
				'wcf_location'            => $post_data['wcf_country'] . ', ' . $post_data['wcf_city'],
				'wcf_gdpr_phone_consent'  => $post_data['wcf_gdpr_phone_consent'],
			];

			$other_fields = apply_filters( 'wcar_cart_default_other_fields', $default_other_fields );

			$checkout_details = apply_filters(
				'woo_ca_session_abandoned_data',
				[
					'email'         => $post_data['wcf_email'],
					'cart_contents' => maybe_serialize( $products ),
					'cart_total'    => sanitize_text_field( $cart_total ),
					'time'          => sanitize_text_field( $current_time ),
					'other_fields'  => maybe_serialize( $other_fields ),
					'checkout_id'   => $post_data['wcf_post_id'],
				]
			);
		}
		return $checkout_details;
	}

	/**
	 * Deletes cart abandonment tracking and scheduled event.
	 *
	 * @param int $order_id Order ID.
	 * @since 1.0.0
	 */
	public function delete_cart_abandonment_data( $order_id ): void {

		$acceptable_order_statuses = Cartflows_Ca_Helper::get_instance()->get_acceptable_order_statuses();

		$order        = wc_get_order( $order_id );
		$order_status = $order->get_status();
		if ( is_array( $acceptable_order_statuses ) && ! empty( $acceptable_order_statuses ) && ! in_array( $order_status, $acceptable_order_statuses, true ) ) {
			// Proceed if order status in completed or processing.
			return;
		}

		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		$email_history_table    = $wpdb->prefix . CARTFLOWS_CA_EMAIL_HISTORY_TABLE;

		if ( isset( WC()->session ) ) {
			$session_id = $this->get_session_row_id();

			if ( isset( $session_id ) ) {
				$checkout_details = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $session_id );

				$has_mail_sent = count( Cartflows_Ca_Helper::get_instance()->fetch_scheduled_emails( $session_id, true ) );

				if ( ! $has_mail_sent ) {
					$wpdb->delete( $cart_abandonment_table, [ 'session_id' => sanitize_key( $session_id ) ] ); // db call ok; no cache ok.
				} else {
					if ( $checkout_details && ( WCF_CART_ABANDONED_ORDER === $checkout_details->order_status || WCF_CART_LOST_ORDER === $checkout_details->order_status ) ) {

						$this->skip_future_emails_when_order_is_completed( $session_id, false, $order_id );

						$this->trigger_zapier_webhook( $session_id, WCF_CART_COMPLETED_ORDER );

						$order = wc_get_order( $order_id );
						$note  = __( 'This order was abandoned & subsequently recovered.', 'woo-cart-abandonment-recovery' );
						$order->add_order_note( $note );
						$order->update_meta_data( '_cartflows_ca_recovered', 'yes' );
						$order->save();

					} elseif ( $checkout_details && WCF_CART_COMPLETED_ORDER !== $checkout_details->order_status ) {
						// Normal checkout.

						$billing_email = filter_input( INPUT_POST, 'billing_email', FILTER_SANITIZE_EMAIL );

						if ( $billing_email ) {
							$order_data = $this->get_captured_data_by_email( $billing_email );

							if ( ! is_null( $order_data ) ) {
								$existing_cart_contents = maybe_unserialize( $order_data->cart_contents );
								$order_cart_contents    = maybe_unserialize( $checkout_details->cart_contents );
								$existing_cart_products = array_keys( (array) $existing_cart_contents );
								$order_cart_products    = array_keys( (array) $order_cart_contents );
								if ( $this->check_if_similar_cart( $existing_cart_products, $order_cart_products ) ) {
									$this->skip_future_emails_when_order_is_completed( $order_data->session_id, false, $order_id );
									$order->update_meta_data( '_cartflows_ca_recovered', 'yes' );
									$order->save();
								}
							}
						}
						$wpdb->delete( $cart_abandonment_table, [ 'session_id' => sanitize_key( $session_id ) ] ); // db call ok; no cache ok.
					}
				}
			}
			$this->unbind_session_row();
		}
	}

	/**
	 * Unschedule future emails for completed orders.
	 *
	 * When an order_id is provided the recovery record is linked to
	 * the real WooCommerce order: the original abandoned cart total is
	 * preserved in `original_cart_total` and `cart_total` is updated
	 * to the actual order amount so revenue reports stay accurate.
	 *
	 * @param string $session_id    session id.
	 * @param bool   $skip_complete skip update query.
	 * @param int    $order_id      WooCommerce order ID (optional).
	 */
	public function skip_future_emails_when_order_is_completed( $session_id, $skip_complete = false, $order_id = 0 ): void {

		global $wpdb;
		$email_history_table    = $wpdb->prefix . CARTFLOWS_CA_EMAIL_HISTORY_TABLE;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

		if ( ! $skip_complete ) {
			$update_data = [
				'order_status' => WCF_CART_COMPLETED_ORDER,
			];

			if ( $order_id ) {
				$order = wc_get_order( $order_id );
				if ( $order ) {
					$columns_exist = class_exists( 'Cartflows_Ca_Db_Updater' ) && Cartflows_Ca_Db_Updater::columns_exist();

					// order_id and original_cart_total only exist once the schema
					// migration has run; skip them until then to avoid a failed query.
					if ( $columns_exist ) {
						$update_data['order_id'] = absint( $order_id );

						$existing = $wpdb->get_var( // db call ok; no-cache ok.
							$wpdb->prepare(
								"SELECT `cart_total` FROM {$cart_abandonment_table} WHERE `session_id` = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								sanitize_key( $session_id )
							)
						);

						if ( null !== $existing ) {
							$update_data['original_cart_total'] = $existing;
						}
					}

					// cart_total already exists; always set it to the real order
					// total so recovered revenue stays accurate even pre-migration.
					$update_data['cart_total'] = $order->get_total();
				}
			}

			$wpdb->update(
				$cart_abandonment_table,
				$update_data,
				[
					'session_id' => sanitize_key( $session_id ),
				]
			); // db call ok; no cache ok.
		}

		$wpdb->update(
			$email_history_table,
			[ 'email_sent' => -1 ],
			[
				'ca_session_id' => $session_id,
				'email_sent'    => 0,
			]
		); // db call ok; no cache ok.
	}

	/**
	 * Compare cart if similar products.
	 *
	 * @param array $cart_a cart_a.
	 * @param array $cart_b cart_b.
	 * @return bool
	 */
	public function check_if_similar_cart( $cart_a, $cart_b ) {
		return is_array( $cart_a )
			&& is_array( $cart_b )
			&& count( $cart_a ) === count( $cart_b )
			&& array_diff( $cart_a, $cart_b ) === array_diff( $cart_b, $cart_a );
	}

	/**
	 * Get the checkout details for the user.
	 *
	 * Applies the same ownership rule as get_owned_checkout_details_by_email(),
	 * so older callers can't resume a row the current visitor doesn't own.
	 *
	 * @param string $email user email.
	 * @since 1.0.0
	 * @return object|null
	 */
	public function get_checkout_details_by_email( $email ) {
		return $this->get_owned_checkout_details_by_email( $email );
	}

	/**
	 * Whether this order has already recovered an abandonment row.
	 *
	 * Every recovery path flags the order, so a later status change can tell it
	 * has already been credited.
	 *
	 * @param WC_Order $order Order.
	 * @since 2.1.4
	 * @return bool
	 */
	private function is_order_already_recovered( $order ) {
		return 'yes' === $order->get_meta( '_cartflows_ca_recovered' );
	}

	/**
	 * Get the checkout details for an email only when the current visitor owns it.
	 *
	 * A submitted email is not proof of ownership, so guests never adopt an
	 * existing row. A logged-in user may resume only a row their account owns
	 * (see apply_row_owner()): a row created by a guest elsewhere could have been
	 * seeded by someone else, and WooCommerce does not verify account emails.
	 *
	 * Public so the Pro popup and banner apply the same rule.
	 *
	 * @param string $email user email.
	 * @since 2.1.4
	 * @since 2.2.0 Public; matches rows by owner instead of registration date.
	 * @return object|null
	 */
	public function get_owned_checkout_details_by_email( $email ) {
		if ( ! is_user_logged_in() || empty( $email ) ) {
			return null;
		}

		$user = wp_get_current_user();
		if ( empty( $user->user_email ) || 0 !== strcasecmp( $user->user_email, $email ) ) {
			return null;
		}

		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

		// apply_row_owner() stores the owner as the last int entry, so the stored value
		// ends with this marker. Any code that writes other_fields must pass the row
		// through apply_row_owner(), or the owner is lost. Anchoring to the end stops
		// a text field that contains the marker from matching, since a string entry
		// always ends with '";', and the owner is verified again below.
		// Compared as binary so the column's case-insensitive collation can't match
		// a differently cased key.
		$owner_marker = 's:15:"wcf_ca_owner_id";i:' . (int) $user->ID . ';}';

		$row = $wpdb->get_row( // db call ok; no cache ok.
			$wpdb->prepare(
				"SELECT * FROM {$cart_abandonment_table} WHERE email = %s AND `order_status` IN ( %s, %s ) AND CAST( other_fields AS BINARY ) LIKE %s ORDER BY `time` DESC LIMIT 1", //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email,
				WCF_CART_ABANDONED_ORDER,
				WCF_CART_NORMAL_ORDER,
				'%' . $wpdb->esc_like( $owner_marker )
			)
		);

		if ( ! $row ) {
			return null;
		}

		$other_fields = Cartflows_Ca_Helper::get_instance()->wcar_safe_unserialize( $row->other_fields );
		if ( ! is_array( $other_fields ) || ! isset( $other_fields['wcf_ca_owner_id'] ) || (int) $other_fields['wcf_ca_owner_id'] !== (int) $user->ID ) {
			return null;
		}

		return $row;
	}

	/**
	 * Record which account owns a row, keeping the first owner.
	 *
	 * Set after the other_fields filters so a callback can't drop or forge it.
	 * The owner is only set when the logged-in account email matches the row
	 * email, so opening someone else's recovery link (e.g. an admin from the
	 * report) doesn't claim their row, and later saves never clear it.
	 *
	 * An existing row without an owner is only claimed when this session created
	 * it (see remember_created_row()), e.g. a guest who then logs in on the same
	 * device. A row reached through a recovery link may have been created by
	 * someone else who still shares it, so it is never claimed.
	 *
	 * @param array       $checkout_details Prepared row data.
	 * @param object|null $existing_row     Row being updated, or null on insert.
	 * @since 2.2.0
	 * @return array
	 */
	public function apply_row_owner( $checkout_details, $existing_row = null ) {
		if ( ! is_array( $checkout_details ) || ! isset( $checkout_details['other_fields'] ) ) {
			return $checkout_details;
		}

		$ca_helper    = Cartflows_Ca_Helper::get_instance();
		$other_fields = $ca_helper->wcar_safe_unserialize( $checkout_details['other_fields'] );
		if ( ! is_array( $other_fields ) ) {
			return $checkout_details;
		}
		unset( $other_fields['wcf_ca_owner_id'] );

		$owner_id  = 0;
		$can_claim = ! $existing_row;
		if ( $existing_row ) {
			$existing_fields = isset( $existing_row->other_fields ) ? $ca_helper->wcar_safe_unserialize( $existing_row->other_fields ) : [];
			if ( is_array( $existing_fields ) && ! empty( $existing_fields['wcf_ca_owner_id'] ) ) {
				$owner_id = (int) $existing_fields['wcf_ca_owner_id'];
			}

			$created_row = WC()->session ? WC()->session->get( 'wcf_ca_created_session_id' ) : '';
			$can_claim   = ! empty( $existing_row->session_id ) && is_string( $created_row ) && $created_row === $existing_row->session_id;
		}

		if ( ! $owner_id && $can_claim && is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$email = isset( $checkout_details['email'] ) ? (string) $checkout_details['email'] : '';
			if ( ! empty( $user->user_email ) && '' !== $email && 0 === strcasecmp( $user->user_email, $email ) ) {
				$owner_id = (int) $user->ID;
			}
		}

		if ( $owner_id ) {
			$other_fields['wcf_ca_owner_id'] = $owner_id;
		}

		$checkout_details['other_fields'] = maybe_serialize( $other_fields );
		return $checkout_details;
	}

	/**
	 * Remember that the current session created a row, so apply_row_owner() may
	 * claim it if the visitor logs in later. Call right after inserting a row.
	 *
	 * @param string $session_id Session id of the inserted row.
	 * @since 2.2.0
	 * @return void
	 */
	public function remember_created_row( $session_id ): void {
		if ( WC()->session && is_string( $session_id ) && '' !== $session_id ) {
			WC()->session->set( 'wcf_ca_created_session_id', $session_id );

			// Callers mark the row before binding it, so the binding cookie carries
			// the flag. Older Pro versions bind first, through the raw session key,
			// so the row was just bound: give it a new time and send the cookie.
			if ( WC()->session->get( 'wcf_session_id' ) === $session_id ) {
				WC()->session->set( 'wcf_ca_bound_at', $this->get_binding_time() );
				$this->sync_binding_cookie();
			}
		}
	}

	/**
	 * Resolve the row bound to the current WooCommerce session.
	 *
	 * A checkout refresh that started before the row was bound writes its stale
	 * copy of the session back when it finishes, dropping or reverting
	 * `wcf_session_id`. Each binding is also sent to the browser as a signed
	 * cookie, which that refresh never sets, and the newer of the two wins.
	 * When the cookie wins, its binding is written back to the session.
	 *
	 * @since 2.2.3
	 * @return string|null Session id of the bound row, or null when none.
	 */
	public function get_session_row_id() {
		if ( ! WC()->session ) {
			return null;
		}

		$session_id = WC()->session->get( 'wcf_session_id' );
		$cookie     = $this->read_binding_cookie();
		if ( ! $cookie || $cookie['id'] === $session_id ) {
			return $session_id;
		}

		// The session keeps its state when it changed after the cookie was set:
		// a newer binding, or an unbind, which leaves only its time behind. A
		// binding without a time was written by other code, e.g. an older Pro
		// version, so it is kept too.
		$bound_at = WC()->session->get( 'wcf_ca_bound_at' );
		$has_time = $this->is_binding_time( $bound_at );
		if ( ( isset( $session_id ) && ! $has_time ) || ( $has_time && ! $this->is_newer_binding_time( $cookie['time'], (string) $bound_at ) ) ) {
			return $session_id;
		}

		// Only restore a row that is still in progress. A completed or deleted row,
		// e.g. cleared by placing the order, is still returned without restoring
		// it, so callers see that the bound row was cleared.
		$row = Cartflows_Ca_Helper::get_instance()->get_checkout_details( $cookie['id'] );
		if ( ! $row || WCF_CART_COMPLETED_ORDER === $row->order_status ) {
			$this->clear_binding_cookie();
			return $cookie['id'];
		}

		WC()->session->set( 'wcf_session_id', $cookie['id'] );
		WC()->session->set( 'wcf_ca_bound_at', $cookie['time'] );
		if ( $cookie['created'] ) {
			WC()->session->set( 'wcf_ca_created_session_id', $cookie['id'] );
		}

		return $cookie['id'];
	}

	/**
	 * Bind a row to the current WooCommerce session, see get_session_row_id().
	 *
	 * @param string $session_id Session id of the row.
	 * @since 2.2.3
	 * @return void
	 */
	public function bind_session_row( $session_id ): void {
		if ( ! WC()->session || ! is_string( $session_id ) || '' === $session_id ) {
			return;
		}

		WC()->session->set( 'wcf_session_id', $session_id );
		WC()->session->set( 'wcf_ca_bound_at', $this->get_binding_time() );
		$this->sync_binding_cookie();
	}

	/**
	 * Unbind the row from the current WooCommerce session.
	 *
	 * @since 2.2.3
	 * @return void
	 */
	public function unbind_session_row(): void {
		// Nothing to unbind when neither the session nor the cookie holds a binding.
		if ( WC()->session && ( null !== WC()->session->get( 'wcf_session_id' ) || '' !== $this->get_binding_cookie_value() ) ) {
			WC()->session->__unset( 'wcf_session_id' );
			// The cookie can't be cleared once output has started, e.g. on the
			// thank-you page. The unbind's time keeps it from being restored.
			WC()->session->set( 'wcf_ca_bound_at', $this->get_binding_time() );
		}

		$this->clear_binding_cookie();
	}

	/**
	 * Send the session's binding to the browser when the cookie doesn't hold it.
	 *
	 * Keeps the binding's time, so a request that only updated its row can't
	 * make an older binding look newer than one made meanwhile.
	 *
	 * @since 2.2.3
	 * @return void
	 */
	public function sync_binding_cookie(): void {
		if ( ! WC()->session ) {
			return;
		}

		$session_id = WC()->session->get( 'wcf_session_id' );
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return;
		}

		$bound_at = WC()->session->get( 'wcf_ca_bound_at' );
		if ( ! $this->is_binding_time( $bound_at ) ) {
			$bound_at = $this->get_binding_time();
			WC()->session->set( 'wcf_ca_bound_at', $bound_at );
		}

		$binding = [
			'id'      => $session_id,
			'time'    => (string) $bound_at,
			'created' => WC()->session->get( 'wcf_ca_created_session_id' ) === $session_id,
		];
		if ( $this->read_binding_cookie() === $binding ) {
			return;
		}

		$value = $this->sign_binding( $binding );
		if ( '' === $value || headers_sent() ) {
			return;
		}

		$name = $this->get_binding_cookie_name();
		wc_setcookie( $name, $value, time() + 2 * DAY_IN_SECONDS, is_ssl(), true );
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Only used by checkout and AJAX requests, which aren't cached.
		$_COOKIE[ $name ] = $value;
	}

	/**
	 * Remove the binding cookie.
	 *
	 * @since 2.2.3
	 * @return void
	 */
	public function clear_binding_cookie(): void {
		if ( '' === $this->get_binding_cookie_value() ) {
			return;
		}

		$name = $this->get_binding_cookie_name();
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Only used by checkout and AJAX requests, which aren't cached.
		unset( $_COOKIE[ $name ] );
		if ( ! headers_sent() ) {
			wc_setcookie( $name, '', time() - YEAR_IN_SECONDS, is_ssl(), true );
		}
	}

	/**
	 * Name of the binding cookie. On multisite each site has its own, as
	 * subdirectory sites share the cookie path and would overwrite each other's.
	 *
	 * @since 2.2.3
	 * @return string
	 */
	private function get_binding_cookie_name() {
		return is_multisite() ? self::BINDING_COOKIE . '_' . get_current_blog_id() : self::BINDING_COOKIE;
	}

	/**
	 * Raw value of the binding cookie sent with this request, see read_binding_cookie().
	 *
	 * @since 2.2.3
	 * @return string Empty when there is none.
	 */
	private function get_binding_cookie_value() {
		$name = $this->get_binding_cookie_name();
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Only used by checkout and AJAX requests, which aren't cached.
		return isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	/**
	 * Read and verify the binding cookie.
	 *
	 * The signature covers the WooCommerce customer id, so the cookie stops
	 * matching once the session changes hands: a new guest session, a cloned
	 * cart link, or another visitor after logout.
	 *
	 * @since 2.2.3
	 * @return array{id: string, time: string, created: bool}|null
	 */
	private function read_binding_cookie() {
		$raw = $this->get_binding_cookie_value();
		if ( '' === $raw ) {
			return null;
		}

		// The result is kept for the request, keyed by everything the signature covers.
		$cache_key = $raw . '|' . ( WC()->session ? WC()->session->get_customer_id() : '' ) . '|' . get_current_blog_id();
		if ( null !== $this->verified_binding && $cache_key === $this->verified_binding['key'] ) {
			return $this->verified_binding['binding'];
		}

		$binding = null;
		$parts   = explode( '|', $raw );
		if ( 4 === count( $parts ) && preg_match( '/^[a-f0-9]{32}$/', $parts[0] ) && $this->is_binding_time( $parts[1] ) && in_array( $parts[2], [ '0', '1' ], true ) ) {
			$fields = [
				'id'      => $parts[0],
				'time'    => $parts[1],
				'created' => '1' === $parts[2],
			];
			if ( hash_equals( $this->sign_binding( $fields ), $raw ) ) {
				$binding = $fields;
			}
		}

		$this->verified_binding = [
			'key'     => $cache_key,
			'binding' => $binding,
		];

		return $binding;
	}

	/**
	 * Cookie value for a binding: its fields and an HMAC over them, the current
	 * WooCommerce customer id and the site. The site keeps one multisite subsite
	 * from honouring, and then clearing, another subsite's cookie. The leading
	 * label keeps it apart from other HMACs made with the same salt, such as the
	 * recovery link token.
	 *
	 * @param array{id: string, time: string, created: bool} $binding Binding.
	 * @since 2.2.3
	 * @return string Empty when there is no session to sign for.
	 */
	private function sign_binding( $binding ) {
		$customer_id = WC()->session ? (string) WC()->session->get_customer_id() : '';
		if ( '' === $customer_id ) {
			return '';
		}

		$fields = $binding['id'] . '|' . $binding['time'] . '|' . ( $binding['created'] ? '1' : '0' );
		return $fields . '|' . hash_hmac( 'sha256', self::BINDING_COOKIE . '|' . $fields . '|' . $customer_id . '|' . get_current_blog_id(), wp_salt( 'auth' ) );
	}

	/**
	 * Time of a new binding, in milliseconds.
	 *
	 * Kept as a digit string so it doesn't overflow on 32-bit PHP.
	 *
	 * @since 2.2.3
	 * @return string
	 */
	private function get_binding_time() {
		return sprintf( '%.0f', microtime( true ) * 1000 );
	}

	/**
	 * Whether a value is a binding time, see get_binding_time().
	 *
	 * @param mixed $time Value to check.
	 * @since 2.2.3
	 * @return bool
	 */
	private function is_binding_time( $time ) {
		return ( is_string( $time ) || is_int( $time ) ) && '' !== (string) $time && ctype_digit( (string) $time );
	}

	/**
	 * Whether binding time $a is later than $b. A millisecond time fits exactly
	 * in a float, also on 32-bit PHP.
	 *
	 * @param string $a Binding time.
	 * @param string $b Binding time.
	 * @since 2.2.3
	 * @return bool
	 */
	private function is_newer_binding_time( $a, $b ) {
		return (float) $a > (float) $b;
	}

	/**
	 * Whether an order with this billing email was placed in the last few minutes.
	 *
	 * @param string $email Billing email.
	 * @since 2.2.3
	 * @return bool
	 */
	private function has_recent_order( $email ) {
		if ( ! is_email( $email ) || ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}

		// The statuses whose orders clear the bound row, see delete_cart_abandonment_data().
		// With none set, every order does. A failed or cancelled order still leaves
		// a cart to recover, e.g. a buyer retrying a declined payment, and a block
		// checkout's draft isn't placed yet.
		$statuses = Cartflows_Ca_Helper::get_instance()->get_acceptable_order_statuses();
		if ( ! is_array( $statuses ) || empty( $statuses ) ) {
			$statuses = array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft', 'wc-failed', 'wc-cancelled' ] );
		}

		// An order held before it gets its real status counts as just placed.
		$held_statuses = $this->get_held_order_statuses();
		if ( ! empty( $held_statuses ) ) {
			$statuses = array_values( array_unique( array_merge( $statuses, $held_statuses ) ) );
		}

		$since  = time() - 10 * MINUTE_IN_SECONDS;
		$orders = wc_get_orders(
			[
				'billing_email' => $email,
				'status'        => $statuses,
				'date_created'  => '>' . $since,
				'limit'         => 1,
				'return'        => 'ids',
			]
		);

		if ( ! empty( $orders ) ) {
			return true;
		}

		// WooCommerce reuses an unpaid order when the buyer places it again, e.g.
		// a retry after a declined payment, so it keeps its first creation date.
		// The link time is when it was placed, see link_order_to_session_row().
		// The order counts here once it has one of these statuses, and saving that
		// status after the link also updates its modified date. The link time is
		// checked here: order meta queries aren't supported with posts storage,
		// which would drop the condition and match any older order.
		$orders = wc_get_orders(
			[
				'billing_email' => $email,
				'status'        => $statuses,
				'date_modified' => '>' . $since,
				'orderby'       => 'modified',
				'order'         => 'DESC',
				'limit'         => 10,
			]
		);

		foreach ( is_array( $orders ) ? $orders : [] as $order ) {
			$linked_at = $order->get_meta( self::ORDER_LINK_TIME_META );
			if ( is_numeric( $linked_at ) && (int) $linked_at > $since ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an order with this billing email is held before it gets its real
	 * status, e.g. while the buyer is on an upsell step.
	 *
	 * Recovery emails for the email's carts wait while it is: the buyer may have
	 * paid, and the order's real status then credits or clears the cart, or leaves
	 * it to be emailed as before. Orders held for longer than the wait
	 * (HELD_ORDER_WAIT, filtered by cartflows_ca_held_order_wait) are left out, so
	 * a hold that never ends doesn't stop the emails for good.
	 *
	 * @param mixed $email Billing email.
	 * @since 2.2.3
	 * @return bool
	 */
	public function has_held_order( $email ): bool {
		if ( ! is_string( $email ) || ! is_email( $email ) || ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}

		$held_statuses = $this->get_held_order_statuses();
		if ( empty( $held_statuses ) ) {
			return false;
		}

		/**
		 * Seconds an order can stay held before recovery emails to its billing
		 * email go out anyway. Raise it when held orders get their real status
		 * later; CartFlows Pro raises it to match a longer offer hold
		 * (cartflows_order_status_cron_time). A value that isn't a number, or is
		 * below 1, is ignored.
		 *
		 * @param int|float|string $wait Seconds, HELD_ORDER_WAIT by default.
		 * @since 2.2.3
		 */
		$wait = apply_filters( 'cartflows_ca_held_order_wait', self::HELD_ORDER_WAIT );
		$wait = is_numeric( $wait ) ? (float) $wait : 0.0;
		if ( ! ( $wait >= 1 ) ) { // Also catches NAN.
			$wait = self::HELD_ORDER_WAIT;
		}

		// Setting the held status updates the order's modified date with either
		// order storage, so this is when the hold started or later. At least 1:
		// an earlier or negative cutoff matches no order, which would end a very
		// long wait instead of keeping it.
		$since = (int) max( 1, time() - $wait );

		$orders = wc_get_orders(
			[
				'billing_email' => $email,
				'status'        => $held_statuses,
				'date_modified' => '>' . $since,
				'limit'         => 1,
				'return'        => 'ids',
			]
		);

		return ! empty( $orders );
	}

	/**
	 * Statuses a placed order is held in before it gets its real status.
	 *
	 * @since 2.2.3
	 * @return string[]
	 */
	private function get_held_order_statuses(): array {
		/**
		 * Statuses a placed order is held in before it gets its real status, e.g.
		 * while the buyer is on an upsell step, see clear_order_cart(). An order
		 * in one of them counts as just placed, and recovery emails to its billing
		 * email wait until it leaves it, see has_held_order().
		 *
		 * @param string[] $held_statuses Order statuses, with or without the wc- prefix.
		 * @since 2.2.3
		 */
		$held_statuses = apply_filters( 'cartflows_ca_held_order_statuses', [] );

		if ( ! is_array( $held_statuses ) || empty( $held_statuses ) ) {
			return [];
		}

		return array_values( array_filter( $held_statuses, 'is_string' ) );
	}

	/**
	 * Whether a row is recent enough to be credited with a recovery, the same
	 * window get_captured_data_by_email() matches.
	 *
	 * @param object $row Row.
	 * @since 2.2.3
	 * @return bool
	 */
	private function is_in_recovery_window( $row ) {
		/** This filter is documented in get_captured_data_by_email(). */
		$match_window_days = absint( apply_filters( 'cartflows_ca_recovery_match_window_days', 90 ) );
		$saved             = ! empty( $row->time ) ? strtotime( get_gmt_from_date( (string) $row->time ) . ' UTC' ) : false;
		return false !== $saved && $saved >= time() - $match_window_days * DAY_IN_SECONDS;
	}

	/**
	 * Get the checkout details for the user.
	 *
	 * Only matches abandoned/lost carts created within a recent window
	 * (default 90 days, filterable) to prevent stale abandoned carts from
	 * being falsely attributed to unrelated new orders from the same email.
	 *
	 * @param string $value value.
	 * @since 1.0.0
	 */
	public function get_captured_data_by_email( $value ) {
		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		$wp_current_datetime    = current_time( WCF_CA_DATETIME_FORMAT );

		/**
		 * Maximum age (in days) of an abandoned/lost cart that can still be
		 * matched to a new order by email, preventing very old carts from
		 * being falsely attributed to unrelated new orders.
		 *
		 * @since 2.1.3
		 * @param int $days Match window in days. Default 90.
		 */
		$match_window_days = absint( apply_filters( 'cartflows_ca_recovery_match_window_days', 90 ) );

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$cart_abandonment_table} WHERE email = %s AND `order_status` IN (%s, %s) AND `time` >= DATE_SUB(%s, INTERVAL %d DAY) ORDER BY `time` DESC LIMIT 1", //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$value,
				WCF_CART_ABANDONED_ORDER,
				WCF_CART_LOST_ORDER,
				$wp_current_datetime,
				$match_window_days
			)
		);
	}

	/**
	 * Get the checkout details for the user.
	 *
	 * @param string $value value.
	 * @since 1.0.0
	 */
	public function get_tracked_data_without_status( $value ) {
		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$cart_abandonment_table} WHERE email = %s LIMIT 1", $value ) //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Load analytics scripts.
	 */
	public function load_admin_cart_abandonment_script(): void {

		$admin_notice = Cartflows_Ca_Admin_Notices::get_instance();
		if ( $admin_notice->allowed_screen_for_notices() ) {

			$file_ext = Cartflows_Ca_Helper::get_instance()->get_js_file_ext();

			$notice_css_folder   = SCRIPT_DEBUG ? 'css' : 'min-css';
			$notice_file_rtl     = is_rtl() ? '-rtl' : '';
			$notice_css_file_ext = SCRIPT_DEBUG ? '.css' : '.min.css';

			wp_enqueue_style( 'cartflows-cart-abandonment-admin-notices', CARTFLOWS_CA_URL . 'admin/assets/' . $notice_css_folder . '/admin-notices' . $notice_file_rtl . $notice_css_file_ext, [], CARTFLOWS_CA_VER );
			
			wp_enqueue_script(
				'cartflows-cart-abandonment-admin-notices',
				CARTFLOWS_CA_URL . 'admin/assets/' . $file_ext['folder'] . '/admin-notices.' . $file_ext['file_ext'],
				[ 'jquery' ],
				CARTFLOWS_CA_VER,
				false
			);

			$notices_vars = [
				'weekly_report_email_notice_nonce' => wp_create_nonce( 'wcar_disable_weekly_report_email_notice' ),
			];

			wp_localize_script( 'cartflows-cart-abandonment-admin-notices', 'wcf_ca_notices_vars', $notices_vars );

		}

		$wcar_page = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( 'page', 'GET' );

		if ( WCF_CA_PAGE_NAME !== $wcar_page || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Styles.
		$folder   = SCRIPT_DEBUG ? 'css' : 'min-css';
		$file_rtl = is_rtl() ? '-rtl' : '';
		$file_ext = SCRIPT_DEBUG ? '.css' : '.min.css';
		wp_enqueue_style( 'cartflows-cart-abandonment-admin', CARTFLOWS_CA_URL . 'admin/assets/' . $folder . '/admin-cart-abandonment' . $file_rtl . $file_ext, [], CARTFLOWS_CA_VER );

		$file_ext = Cartflows_Ca_Helper::get_instance()->get_js_file_ext();

		wp_enqueue_script(
			'cartflows-cart-abandonment-admin',
			CARTFLOWS_CA_URL . 'admin/assets/' . $file_ext['folder'] . '/admin-settings.' . $file_ext['file_ext'],
			[ 'jquery' ],
			CARTFLOWS_CA_VER,
			false
		);

		$vars = [
			'url'                  => 'admin-ajax.php',

			// For delete coupons.
			'_delete_coupon_nonce' => wp_create_nonce( 'wcf_ca_delete_garbage_coupons' ),
			'_export_orders_nonce' => wp_create_nonce( 'wcf_ca_export_orders' ),
			'_confirm_msg'         => __( 'Do you really want to delete the used and expired coupons created by Cart Abandonment Plugin?', 'woo-cart-abandonment-recovery' ),
			'_confirm_msg_export'  => __( 'Do you really want to export orders?', 'woo-cart-abandonment-recovery' ),

			// For Search orders.
			'_search_button_nonce' => wp_create_nonce( 'wcf_ca_search_orders' ),
			'_result_msg'          => __( 'No such order is found.', 'woo-cart-abandonment-recovery' ),
		
			// For UI switch.
			// TODO: Remove this after new UI is enabled by default.
			'_ui_switch'           => wp_create_nonce( 'wcf_ca_new_ui_nonce' ), 
		];
		wp_localize_script( 'cartflows-ca-email-tmpl-settings', 'wcf_ca_localized_vars', $vars );
	}

	/**
	 * Decode a recovery token and return the original data array.
	 *
	 * Format: base64( payload '|' hmac_sha256(payload) ). The HMAC is verified;
	 * tokens that are unsigned or tampered with are rejected.
	 *
	 * @param string $token token from URL.
	 * @return array Decoded data, or empty array if the token is invalid/tampered.
	 */
	public function wcf_decode_token( $token ) {
		$token = sanitize_text_field( $token );
		// Use rawurldecode() instead of urldecode() so that base64's '+' character
		// is preserved. PHP auto-decodes $_GET values, so by the time a token
		// reaches this method it is already URL-decoded; calling urldecode() again
		// would convert base64 '+' to a space, corrupting the string before
		// base64_decode and causing HMAC verification to always fail.
		$decoded = base64_decode( rawurldecode( $token ) );

		if ( false === $decoded || '' === $decoded ) {
			return [];
		}

		// The last '|' separates the payload from its HMAC; http_build_query()
		// never produces '|', so this is unambiguous. A token without a
		// signature is rejected, so a session id can't be supplied unsigned.
		$pipe_pos = strrpos( $decoded, '|' );
		if ( false === $pipe_pos ) {
			return [];
		}

		$payload   = substr( $decoded, 0, $pipe_pos );
		$signature = substr( $decoded, $pipe_pos + 1 );
		$expected  = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );

		// Reject tampered tokens outright.
		if ( ! hash_equals( $expected, $signature ) ) {
			return [];
		}

		parse_str( $payload, $result );
		return $result;
	}

	/**
	 *  Callback trigger event to send the emails.
	 */
	public function send_emails_to_callback(): void {

		global $wpdb;
		$email_history_table    = $wpdb->prefix . CARTFLOWS_CA_EMAIL_HISTORY_TABLE;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		$email_template_table   = $wpdb->prefix . CARTFLOWS_CA_EMAIL_TEMPLATE_TABLE;

		$current_time = current_time( WCF_CA_DATETIME_FORMAT );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$emails_send_to = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT *, EHT.id as email_history_id, ETT.id as email_template_id FROM ' . $email_history_table . ' as EHT
		        INNER JOIN ' . $cart_abandonment_table . ' as CAT ON EHT.`ca_session_id` = CAT.`session_id`
		        INNER JOIN ' . $email_template_table . ' as ETT ON ETT.`id` = EHT.`template_id`
		        WHERE CAT.`order_status` = %s AND CAT.unsubscribed = 0 AND EHT.`email_sent` = 0 AND EHT.`scheduled_time` <= %s',
				WCF_CART_ABANDONED_ORDER,
				$current_time
			)
		); // db call ok; no cache ok.
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $emails_send_to as $email_send_to ) {
			$email_result = Cartflows_Ca_Email_Schedule::get_instance()->send_email_templates( $email_send_to );
			if ( $email_result ) {
				$wpdb->update(
					$email_history_table,
					[ 'email_sent' => true ],
					[ 'id' => $email_send_to->email_history_id ]
				); // db call ok; no cache ok.
			}
		}
	}

	/**
	 * Delete orders from cart abandonment table whose cart total is zero and order status is abandoned.
	 */
	public function delete_empty_abandoned_order(): void {
		global $wpdb;

		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

		$where = [
			'cart_total' => 0,
		];

		$wpdb->delete( $cart_abandonment_table, $where ); // db call ok; no cache ok.
	}
}

Cartflows_Ca_Tracking::get_instance();
