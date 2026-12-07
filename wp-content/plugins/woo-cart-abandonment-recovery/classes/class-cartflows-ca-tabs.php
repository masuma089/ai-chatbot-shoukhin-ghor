<?php
/**
 * Settings.
 *
 * @package Woocommerce-Cart-Abandonment-Recovery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Cartflows_Ca_Utils.
 */
class Cartflows_Ca_Tabs {
	/**
	 * Class instance.
	 *
	 * @access private
	 * @var Class $instance instance.
	 */
	private static $instance;

	/**
	 * Nonce action for the "Reschedule" button on the legacy report details page.
	 *
	 * @since 2.2.3
	 * @var string
	 */
	const RESCHEDULE_EMAILS_NONCE = 'wcf_ca_reschedule_emails';

	/**
	 * Cartflows_Ca_Settings constructor.
	 */
	public function __construct() {

		// Adding menu to view cart abandonment report.
		add_action( 'admin_menu', [ $this, 'abandoned_cart_tracking_menu' ], 999 );
	}

	/**
	 * Initiator
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Add submenu to admin menu.
	 *
	 * @since 1.1.5
	 */
	public function abandoned_cart_tracking_menu(): void {

		$capability = current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';

		add_submenu_page(
			'woocommerce',
			__( 'Cart Abandonment', 'woo-cart-abandonment-recovery' ),
			__( 'Cart Abandonment', 'woo-cart-abandonment-recovery' ),
			$capability,
			WCF_CA_PAGE_NAME,
			[ $this, 'render_abandoned_cart_tracking' ]
		);
	}

	/**
	 * Render table view for cart abandonment tracking.
	 *
	 * @since 1.1.5
	 */
	public function render_abandoned_cart_tracking(): void {

		// Use new UI decision function.
		if ( wcf_ca()->should_use_new_ui() ) {
			include_once CARTFLOWS_CA_DIR . 'admin/views/settings-app.php';
			return;
		}

		// Delete and unsubscribe change data, so both need the reports table nonce that the row action
		// links and the bulk action form carry. process_bulk_action() checks it, and the unsubscribe
		// branch also checks it before its own update.
		$wcf_list_table = Cartflows_Ca_Order_Table::get_instance();

		if ( 'delete' === $wcf_list_table->current_action() ) {

			$ids = [];
			if ( isset( $_REQUEST['id'] ) && is_array( $_REQUEST['id'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$ids = array_map( 'intval', $_REQUEST['id'] ); //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			$deleted_row_count = empty( $ids ) ? 1 : count( $ids );

			$wcf_list_table->process_bulk_action();
			/* translators: %d count */
			$message = '<div class="notice notice-success is-dismissible" id="message"><p>' . sprintf( __( 'Items deleted: %d', 'woo-cart-abandonment-recovery' ), $deleted_row_count ) . '</p></div>';
			set_transient( 'wcf_ca_show_message', $message, 5 );
			if ( isset( $_SERVER['HTTP_REFERER'] ) ) {
				wp_safe_redirect( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) );
				exit;
			}
		} elseif ( 'unsubscribe' === $wcf_list_table->current_action() ) {

			if ( $this->is_valid_reports_table_nonce() ) {
				global $wpdb;
				$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
				$id                     = filter_input( INPUT_GET, 'id', FILTER_SANITIZE_NUMBER_INT );

				$wpdb->update(
					$cart_abandonment_table,
					[ 'unsubscribed' => true ],
					[ 'id' => $id ]
				); // db call ok; no-cache ok.
				$wcf_list_table->process_bulk_action();
				$message = '<div class="notice notice-success is-dismissible" id="message"><p>' . sprintf( __( 'User(s) unsubscribed successfully!', 'woo-cart-abandonment-recovery' ) ) . '</p></div>';
			} else {
				// No valid nonce: the request didn't come from the Unsubscribe link or bulk action, so nothing changes.
				$message = $this->get_expired_link_notice();
			}
			set_transient( 'wcf_ca_show_message', $message, 5 );
			if ( isset( $_SERVER['HTTP_REFERER'] ) ) {
				wp_safe_redirect( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) );
				exit;
			}
		}
		?>

		<?php
		include_once CARTFLOWS_CART_ABANDONMENT_TRACKING_DIR . 'includes/cartflows-cart-abandonment-tabs.php';
		?>
		<?php
	}

	/**
	 * Reschedules a cart's follow-up emails from the legacy report details page.
	 *
	 * The Reschedule button carries a nonce. Without a valid one the request
	 * didn't come from that button, so nothing is scheduled and an error notice
	 * is shown instead.
	 *
	 * @since 2.2.3
	 *
	 * @param string $session_id Cart session ID.
	 * @return bool True when the emails were rescheduled.
	 */
	public function reschedule_report_emails( $session_id ): bool {
		if ( empty( $session_id ) ) {
			return false;
		}

		$nonce = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( '_wpnonce', 'GET' );

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::RESCHEDULE_EMAILS_NONCE ) ) {
			set_transient( 'wcf_ca_show_message', $this->get_expired_link_notice(), 5 );
			return false;
		}

		Cartflows_Ca_Email_Schedule::get_instance()->schedule_emails( $session_id, true );

		return true;
	}

	/**
	 * Checks the reports table nonce sent by the row action links and the bulk action form.
	 *
	 * @since 2.2.3
	 *
	 * @return bool True when the request has a valid nonce.
	 */
	private function is_valid_reports_table_nonce(): bool {
		$nonce = Cartflows_Ca_Helper::get_instance()->sanitize_text_filter( WCF_REPORTS_TABLE_ACTION . '_nonce', 'GET' );

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, WCF_REPORTS_TABLE_ACTION );
	}

	/**
	 * Admin notice shown when a report action link has no valid nonce.
	 *
	 * @since 2.2.3
	 *
	 * @return string Notice HTML.
	 */
	private function get_expired_link_notice(): string {
		return '<div class="notice notice-error is-dismissible" id="message"><p>' . esc_html__( 'This link has expired. Please reload the page and try again.', 'woo-cart-abandonment-recovery' ) . '</p></div>';
	}

	/**
	 * Render Cart abandonment tabs.
	 *
	 * @since 1.1.5
	 */
	public function wcf_display_tabs(): void {

		$helper_class = wcf_ca()->helper;
		$wcar_action  = $helper_class->sanitize_text_filter( 'action', 'GET' );
		$sub_action   = $helper_class->sanitize_text_filter( 'sub_action', 'GET' );

		if ( ! $wcar_action ) {
			$wcar_action            = WCF_ACTION_REPORTS;
			$active_settings        = '';
			$active_reports         = '';
			$active_email_templates = '';
		}

		switch ( $wcar_action ) {
			case WCF_ACTION_SETTINGS:
				$active_settings = 'nav-tab-active';
				break;
			case WCF_ACTION_CARTFLOWS_PROMO:
				$active_cartflows = 'nav-tab-active';
				break;
			case WCF_ACTION_REPORTS:
				$active_reports = 'nav-tab-active';
				break;
			case WCF_ACTION_EMAIL_TEMPLATES:
				$active_email_templates = 'nav-tab-active';
				break;
			default:
				$active_reports = 'nav-tab-active';
				break;
		}
		// phpcs:disable
	 ?>


	<div class="nav-tab-wrapper woo-nav-tab-wrapper">

        <?php
        $url = add_query_arg( [
            'page' => WCF_CA_PAGE_NAME,
            'action' => WCF_ACTION_REPORTS,
        ], admin_url( '/admin.php' ) )
        ?>
        <a href="<?php echo $url; ?>"
           class="nav-tab
        <?php
           if ( isset( $active_reports ) ) {
			echo $active_reports;
           }
           ?>
			">
            <?php _e( 'Report', 'woo-cart-abandonment-recovery' ); ?>
        </a>

			<?php
			$url = add_query_arg( [
                'page' => WCF_CA_PAGE_NAME,
                'action' => WCF_ACTION_EMAIL_TEMPLATES,
			], admin_url( '/admin.php' ) )
        ?>
        <a href="<?php echo $url; ?>"
           class="nav-tab
        <?php
           if ( isset( $active_email_templates ) ) {
			echo $active_email_templates;
           }
           ?>
			">
            <?php _e( 'Follow-Up Emails', 'woo-cart-abandonment-recovery' ); ?>
        </a>

		<?php

		$is_cartflows_active = 'active' === wcf_ca()->helper->get_plugin_status( 'cartflows/cartflows.php' );

		if( ! $is_cartflows_active ) {
			$url = add_query_arg( [
				'page' => WCF_CA_PAGE_NAME,
				'action' => WCF_ACTION_CARTFLOWS_PROMO,
            ], admin_url( '/admin.php' )
			);
		?>
			<a 	
				href="<?php echo $url; ?>"
				class="nav-tab
				<?php
					if ( isset( $active_cartflows ) ) {
					echo $active_cartflows;
                    }
				?>"
			>
				<?php _e( 'CartFlows', 'woo-cart-abandonment-recovery' ); ?>
			</a>
		<?php
		}

			$url = add_query_arg( [
                'page' => WCF_CA_PAGE_NAME,
                'action' => WCF_ACTION_SETTINGS,
			], admin_url( '/admin.php' ) )
           ?>
		<a href="<?php echo $url; ?>"
		   class="nav-tab
			<?php
		  if ( isset( $active_settings ) ) {
                echo $active_settings;
          }
		  ?>
			">
      <?php _e( 'Settings', 'woo-cart-abandonment-recovery' ); ?>
		</a>

	</div>
		<?php
		// phpcs:enable
	}

	/**
	 * Render Cart abandonment settings.
	 *
	 * @since 1.1.5
	 */
	public function wcf_display_settings(): void {
		?>

	<form method="post" action="options.php">
		<?php settings_fields( WCF_CA_SETTINGS_OPTION_GROUP ); ?>
		<?php do_settings_sections( WCF_CA_PAGE_NAME ); ?>
		<?php submit_button(); ?>
	</form>

		<?php
	}

	/**
	 * Render Cart abandonment reports.
	 *
	 * @since 1.1.5
	 */
	public function wcf_display_reports(): void {

		$helper_class = wcf_ca()->helper;
		$filter       = $helper_class->sanitize_text_filter( 'filter', 'GET' );
		$filter_table = $helper_class->sanitize_text_filter( 'filter_table', 'GET' );

		if ( ! $filter ) {
			$filter = 'last_month';
		}
		if ( ! $filter_table ) {
			$filter_table = WCF_CART_ABANDONED_ORDER;
		}

		$from_date   = $helper_class->sanitize_text_filter( 'from_date', 'GET' );
		$to_date     = $helper_class->sanitize_text_filter( 'to_date', 'GET' );
		$export_data = filter_input( INPUT_GET, 'export_data', FILTER_VALIDATE_BOOLEAN );

		switch ( $filter ) {

			case 'yesterday':
				$to_date   = gmdate( 'Y-m-d', strtotime( '-1 days' ) );
				$from_date = $to_date;
				break;
			case 'today':
				$to_date   = gmdate( 'Y-m-d' );
				$from_date = $to_date;
				break;
			case 'last_week':
				$from_date = gmdate( 'Y-m-d', strtotime( '-7 days' ) );
				$to_date   = gmdate( 'Y-m-d' );
				break;
			case 'last_month':
				$from_date = gmdate( 'Y-m-d', strtotime( '-1 months' ) );
				$to_date   = gmdate( 'Y-m-d' );
				break;
			case 'custom':
				$to_date   = $to_date ? $to_date : gmdate( 'Y-m-d' );
				$from_date = $from_date ? $from_date : $to_date;
				break;

		}

		$abandoned_report = $this->get_report_by_type( $from_date, $to_date, WCF_CART_ABANDONED_ORDER );
		$recovered_report = $this->get_report_by_type( $from_date, $to_date, WCF_CART_COMPLETED_ORDER );
		$lost_report      = $this->get_report_by_type( $from_date, $to_date, WCF_CART_LOST_ORDER );

		$wcf_list_table = Cartflows_Ca_Order_Table::get_instance();
		$wcf_list_table->prepare_items( $filter_table, $from_date, $to_date );

		if ( $export_data ) {

			$wpnonce = wcf_ca()->helper->sanitize_text_filter( 'security', 'GET' );

			if ( $wpnonce && wp_verify_nonce( $wpnonce, 'wcf_ca_export_orders' ) && current_user_can( 'manage_woocommerce' ) ) {

				$this->download_send_headers();
				// Here we are downloading the CSV file. Hence no escaping required.
				echo $this->array2csv( $wcf_list_table->items ); //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				die;
			}
		}

		$conversion_rate = 0;
		$total_orders    = $recovered_report['no_of_orders'] + $abandoned_report['no_of_orders'] + $lost_report['no_of_orders'];
		if ( $total_orders ) {
			$conversion_rate = $recovered_report['no_of_orders'] / $total_orders * 100;
		}

		global  $woocommerce;
		$conversion_rate = number_format_i18n( $conversion_rate, 2 );
		$currency_symbol = get_woocommerce_currency_symbol();
		require_once CARTFLOWS_CART_ABANDONMENT_TRACKING_DIR . 'includes/cartflows-cart-abandonment-reports.php';
	}

	/**
	 * Send headers to export orders to csv format.
	 */
	public function download_send_headers(): void {
		$now      = gmdate( 'Y-m-d-H-i-s' );
		$filename = 'woo-cart-abandonment-recovery-export-' . $now . '.csv';

		header( 'Cache-Control: max-age=0, no-cache, must-revalidate, proxy-revalidate' );
		header( "Last-Modified: {$now} GMT" );

		// force download.
		header( 'Content-Type: application/force-download' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Type: application/download' );

		// disposition / encoding on response body.
		header( "Content-Disposition: attachment;filename={$filename}" );
		header( 'Content-Transfer-Encoding: binary' );
	}

	/**
	 * Convert users data to csv format.
	 *
	 * @param array $user_data users data.
	 */
	public function array2csv( array $user_data ) {
		if ( empty( $user_data ) ) {
			return;
		}
		ob_clean();
		ob_start();
		$data_file = fopen( 'php://output', 'w' );
		// Ignoring below rule as we are not working on wp directory and do not require path.
		fputcsv( //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv
			$data_file,
			[
				'First-Name',
				'Last-Name',
				'Email',
				'Phone',
				'Products',
				'Cart-Total in ' . get_woocommerce_currency(),
				'Order-Status',
				'Unsubscribed',
				'Coupon-Code',
				'Date',
			]
		);

		foreach ( $user_data as $data ) {
			$name             = maybe_unserialize( $data['other_fields'] );
			$checkout_details = wcf_ca()->helper->get_checkout_details( $data['session_id'] );
			$cart_data        = wcf_ca()->helper->get_comma_separated_products( $checkout_details->cart_contents );
			fputcsv( //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv
				$data_file,
				array_map(
					// Formula escape runs last, so it also covers the ; that esc_html() adds in &quot; and &#039;.
					static function ( $cell ) {
						return wcf_ca()->helper->escape_csv_value( esc_html( $cell ) );
					},
					[
						$name['wcf_first_name'],
						$name['wcf_last_name'],
						$data['email'],
						$name['wcf_phone_number'],
						$cart_data,
						$data['cart_total'],
						$data['order_status'],
						$data['unsubscribed'] ? 'Yes' : 'No',
						$data['coupon_code'],
						gmdate( 'Y-m-d', strtotime( $data['time'] ) ),
					]
				)
			);

		}
		fclose( $data_file );
		return ob_get_clean();
	}

	/**
	 *  Get Attributable revenue.
	 *  Represents the revenue generated by this campaign.
	 *
	 * @param string $from_date from date.
	 * @param string $to_date to date.
	 * @param string $type abondened|completed.
	 */
	public function get_report_by_type( $from_date, $to_date, $type = WCF_CART_ABANDONED_ORDER ) {
		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;
		$minutes                = wcf_ca()->utils->get_cart_abandonment_tracking_cut_off_time();
		// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT  SUM(`cart_total`) as revenue, count('*') as no_of_orders  FROM {$cart_abandonment_table} WHERE `order_status` = %s AND DATE(`time`) >= %s AND DATE(`time`) <= %s  ", $type, $from_date, $to_date ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Show report details for specific order.
	 */
	public function wcf_display_report_details(): void {

		$sesson_id = wcf_ca()->helper->sanitize_text_filter( 'session_id', 'GET' );

		if ( $sesson_id ) {
			$details          = wcf_ca()->helper->get_checkout_details( $sesson_id );
			$user_details     = (object) maybe_unserialize( $details->other_fields );
			$scheduled_emails = wcf_ca()->helper->fetch_scheduled_emails( $sesson_id );

			require_once CARTFLOWS_CART_ABANDONMENT_TRACKING_DIR . 'includes/cartflows-ca-single-report-details.php';
		}
	}

	/**
	 * Generate the view for admin product cart block.
	 *
	 * @param  string $cart_contents user cart contents details.
	 * @param  float  $cart_total user cart total.
	 * @return string
	 */
	public function get_admin_product_block( $cart_contents, $cart_total ) {

		$cart_items = maybe_unserialize( $cart_contents );

		if ( ! is_array( $cart_items ) || ! count( $cart_items ) ) {
			return;
		}

		$tr       = '';
		$total    = 0;
		$discount = 0;
		$tax      = 0;

		foreach ( $cart_items as $cart_item ) {

			if ( isset( $cart_item['product_id'] ) && isset( $cart_item['quantity'] ) && isset( $cart_item['line_total'] ) && isset( $cart_item['line_subtotal'] ) ) {
				$id        = 0 !== $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
				$discount  = $discount + $cart_item['line_subtotal'] - $cart_item['line_total'];
				$total    += $cart_item['line_subtotal'];
				$tax      += $cart_item['line_tax'];
				$image_url = get_the_post_thumbnail_url( $id );
				$image_url = ! empty( $image_url ) ? $image_url : get_the_post_thumbnail_url( $cart_item['product_id'] );

				$product      = wc_get_product( $id );
				$product_name = $product ? $product->get_formatted_name() : '';

				if ( empty( $image_url ) ) {
					$image_url = CARTFLOWS_CA_URL . 'admin/assets/images/image-placeholder.png';
				}

				$custom_field_data = '';
				$custom_field_data = wp_kses( wc_get_formatted_cart_item_data( $cart_item ), [ 'ul', 'li' ] );

				if ( ! empty( $custom_field_data ) ) {
					$custom_field_data = '<h4>' . __( 'Product Custom Data: ', 'woo-cart-abandonment-recovery' ) . '</h4>' . $custom_field_data;
				}

				$tr .= '<tr  align="center">
                           <td ><img class="demo_img" width="42" height="42" src=" ' . esc_url( $image_url ) . ' "/></td>
						   <td >' . $product_name . '<br> ' . $custom_field_data . '</td>
                           <td > ' . $cart_item['quantity'] . ' </td>
                           <td >' . wc_price( $cart_item['line_total'] ) . '</td>
                           <td  >' . wc_price( $cart_item['line_total'] ) . '</td>
                        </tr> ';
			}
		}

		return '<table align="left" cellspacing="0" class="widefat fixed striped posts">
					<thead>
		                <tr align="center">
		                   <th  >' . __( 'Item', 'woo-cart-abandonment-recovery' ) . '</th>
		                   <th  >' . __( 'Name', 'woo-cart-abandonment-recovery' ) . '</th>
		                   <th  >' . __( 'Quantity', 'woo-cart-abandonment-recovery' ) . '</th>
		                   <th  >' . __( 'Price', 'woo-cart-abandonment-recovery' ) . '</th>
		                   <th  >' . __( 'Line Subtotal', 'woo-cart-abandonment-recovery' ) . '</th>
		                </tr>
	                </thead>
	                <tbody>
	                   ' . $tr . '
	                   	<tr align="center" id="wcf-ca-discount">
							<td  colspan="4" >' . __( 'Discount', 'woo-cart-abandonment-recovery' ) . '</td>
							<td>' . wc_price( $discount ) . '</td>
						</tr>
						<tr align="center" id="wcf-ca-other">
							<td colspan="4" >' . __( 'Other', 'woo-cart-abandonment-recovery' ) . '</td>
							<td>' . wc_price( $tax ) . '</td>
						</tr>

						<tr align="center" id="wcf-ca-shipping">
							<td colspan="4" >' . __( 'Shipping', 'woo-cart-abandonment-recovery' ) . '</td>
							<td>' . wc_price( $discount + $cart_total - $total - $tax ) . '</td>
						</tr>
						<tr align="center" id="wcf-ca-cart-total">
							<td colspan="4" >' . __( 'Cart Total', 'woo-cart-abandonment-recovery' ) . '</td>
							<td>' . wc_price( $cart_total ) . '</td>
						</tr>
	                </tbody>
	        	</table>';
	}

	/**
	 *  Check and show warning message if cart abandonment is disabled.
	 */
	public function wcf_show_warning_ca(): void {
		$settings_url = add_query_arg(
			[
				'page'   => WCF_CA_PAGE_NAME,
				'action' => WCF_ACTION_SETTINGS,
			],
			admin_url( '/admin.php' )
		);

		if ( ! wcf_ca()->utils->is_cart_abandonment_tracking_enabled() ) {
			?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php
					echo wp_kses_post(
						/* translators: %s: html tags */
						sprintf( __( 'Looks like abandonment tracking is disabled! Please enable it from %1$s settings %2$s.', 'woo-cart-abandonment-recovery' ), '<a href=' . esc_url( $settings_url ) . '> <strong>', '</strong></a>' )
					);
				?>
			</p>
		</div>
			<?php
		}
	}

}
Cartflows_Ca_Tabs::get_instance();
