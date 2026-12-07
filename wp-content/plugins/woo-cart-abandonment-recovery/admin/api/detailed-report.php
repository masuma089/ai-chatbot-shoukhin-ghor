<?php
/**
 * Detailed Report API.
 *
 * @package Woocommerce-Cart-Abandonment-Recovery
 */

namespace WCAR\Admin\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class DetailedReport.
 */
class DetailedReport extends ApiBase {
	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = '/admin/detailed-report/';

	/**
	 * Instance of the class.
	 *
	 * @var DetailedReport
	 */
	private static $instance;

	/**
	 * Initiator.
	 *
	 * @return DetailedReport
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register API routes.
	 */
	public function register_routes(): void {
			register_rest_route(
				$this->get_api_namespace(),
				$this->rest_base,
				[
					[
						'methods'             => \WP_REST_Server::CREATABLE,
						'callback'            => [ $this, 'get_details' ],
						'permission_callback' => [ $this, 'get_permissions_check' ],
					],
				]
			);
	}

	/**
	 * Check permissions.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function get_permissions_check( $request ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error( 'woo_cart_abandonment_recovery_rest_cannot_view', __( 'Sorry, you don\'t have the access to perform this action.', 'woo-cart-abandonment-recovery' ), [ 'status' => rest_authorization_required_code() ] );
		}
		return true;
	}

	/**
	 * Get detailed report data.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_details( $request ) {
		global $wpdb;
		$id    = isset( $request['id'] ) ? absint( $request['id'] ) : 0;
		$table = $wpdb->prefix . CARTFLOWS_CA_CART_ABANDONMENT_TABLE;

		$details = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $details ) {
			return rest_ensure_response( [] );
		}

		$user_details     = maybe_unserialize( $details->other_fields );
		$scheduled_emails = wcf_ca()->helper->fetch_scheduled_emails( $details->session_id );
		$token_data       = [ 'wcf_session_id' => $details->session_id ];
		$checkout_link    = wcf_ca()->helper->get_checkout_url( $details->checkout_id, $token_data );
		$order_details    = $this->prepare_order_details( $details->cart_contents, $details->cart_total );

		$details->order_status = $this->get_status_label( $details->order_status );

		$response = [
			'details'          => $details,
			'user_details'     => $user_details,
			'scheduled_emails' => $scheduled_emails,
			'order_details'    => $order_details,
			'checkout_link'    => $checkout_link,
		];

		$response = apply_filters( 'wcar_detailed_report_data', $response, $details );

		return rest_ensure_response( $response );
	}

	/**
	 * Format order status label.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	private function get_status_label( $status ) {
		switch ( $status ) {
			case WCF_CART_ABANDONED_ORDER:
				return 'Abandoned';
			case WCF_CART_COMPLETED_ORDER:
				return 'Successful';
			case WCF_CART_LOST_ORDER:
			case WCF_CART_FAILED_ORDER:
				return 'Failed';
			case WCF_CART_BLACKLISTED_ORDER:
				return 'Blacklisted';
			default:
				return 'Normal';
		}
	}

	/**
	 * Prepare order details from cart contents.
	 *
	 * Processes the serialized cart contents and cart total to extract detailed information
	 * about each item in the cart, including product name, quantity, price, subtotal, and image URL.
	 * Also calculates summary values such as discount, tax (others), shipping, and total cart value.
	 *
	 * @param string $cart_contents Serialized cart contents.
	 * @param float  $cart_total    Cart total.
	 * @return array {
	 *     @type array $items   List of cart items with details. Each item's `meta` holds its
	 *                          add-on options / custom data as `{ key, value }` plain-text pairs.
	 *     @type array $summary Summary of cart totals (discount, others, shipping, cartTotal).
	 * }
	 */
	private function prepare_order_details( $cart_contents, $cart_total ) {
		$cart_items = maybe_unserialize( $cart_contents );
		$items      = [];
		$total      = 0;
		$discount   = 0;
		$tax        = 0;

		if ( is_array( $cart_items ) ) {
			foreach ( $cart_items as $cart_item ) {
				if ( isset( $cart_item['product_id'], $cart_item['quantity'], $cart_item['line_total'], $cart_item['line_subtotal'] ) ) {
					$id           = 0 !== $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
					$product      = wc_get_product( $id );
					$product_name = $product ? $product->get_formatted_name() : '';
					$image_url    = get_the_post_thumbnail_url( $id );
					$image_url    = ! empty( $image_url ) ? $image_url : get_the_post_thumbnail_url( $cart_item['product_id'] );
					if ( empty( $image_url ) ) {
						$image_url = CARTFLOWS_CA_URL . 'admin/assets/images/image-placeholder.png';
					}

					$discount += $cart_item['line_subtotal'] - $cart_item['line_total'];
					$total    += $cart_item['line_subtotal'];
					$tax      += $cart_item['line_tax'];

					$items[] = [
						'name'     => $product_name,
						'quantity' => $cart_item['quantity'],
						'price'    => $this->format_price( $cart_item['line_total'] ),
						'subtotal' => $this->format_price( $cart_item['line_total'] ),
						'imageUrl' => $image_url,
						'meta'     => $this->get_item_meta( $cart_item, $product ),
					];
				}
			}
		}

		$summary = [
			'discount'  => $this->format_price( $discount ),
			'others'    => $this->format_price( $tax ),
			'shipping'  => $this->format_price( $discount + $cart_total - $total - $tax ),
			'cartTotal' => $this->format_price( $cart_total ),
		];

		return [
			'items'   => $items,
			'summary' => $summary,
		];
	}

	/**
	 * Get a cart item's custom data (add-on options, hidden variation attributes, etc.).
	 *
	 * Mirrors WooCommerce's wc_get_formatted_cart_item_data() so the result matches what the
	 * old report showed under "Product Custom Data", but returns plain-text pairs instead of HTML.
	 *
	 * @param array            $cart_item Stored cart item.
	 * @param \WC_Product|null $product   Product loaded for this item.
	 * @return array List of [ 'key' => string, 'value' => string ].
	 */
	private function get_item_meta( $cart_item, $product ) {
		global $wp_current_filter;

		// Add-on callbacks expect the storefront (e.g. WC()->cart), which a REST request doesn't
		// load. Discard anything they print, such as PHP warnings when display_errors is on,
		// so it can't corrupt the JSON response.
		$buffer_level = ob_get_level();
		$filter_depth = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : 0;

		// Flushed on every write and emptied while this runs, so output is dropped even if a
		// callback closes this buffer or leaves one open above it that can't be removed.
		$discard = true;
		ob_start(
			static function ( $output ) use ( &$discard ) {
				return $discard ? '' : $output;
			},
			1
		);

		try {
			// The stored product object can be stale (e.g. its product-type plugin was deactivated).
			if ( ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof \WC_Product ) {
				$cart_item['data'] = $product instanceof \WC_Product ? $product : null;
			}

			$item_data = [];

			// The report's product name (get_formatted_name()) already lists every attribute the
			// variation sets, so only "Any …" attributes picked by the customer are added here.
			$name_attributes = $product instanceof \WC_Product && $product->is_type( 'variation' ) ? $product->get_variation_attributes() : [];

			// Variation values are shown only if they are not found in the title, as WooCommerce does.
			if ( $cart_item['data'] instanceof \WC_Product && $cart_item['data']->is_type( 'variation' ) && isset( $cart_item['variation'] ) && is_array( $cart_item['variation'] ) ) {
				foreach ( $cart_item['variation'] as $name => $value ) {
					// Skip only when the name shows the same value; a variation edited since may now show another.
					if ( isset( $name_attributes[ $name ] ) && '' !== (string) $name_attributes[ $name ] && $this->is_same_attribute_value( $name_attributes[ $name ], $value ) ) {
						continue;
					}

					$taxonomy = wc_attribute_taxonomy_name( str_replace( 'attribute_pa_', '', urldecode( $name ) ) );

					if ( taxonomy_exists( $taxonomy ) ) {
						$term = get_term_by( 'slug', $value, $taxonomy );
						if ( ! is_wp_error( $term ) && $term && $term->name ) {
							$value = $term->name;
						}
						$label = wc_attribute_label( $taxonomy );
					} else {
						$value = apply_filters( 'woocommerce_variation_option_name', $value, null, $taxonomy, $cart_item['data'] );
						$label = wc_attribute_label( str_replace( 'attribute_', '', $name ), $cart_item['data'] );
					}

					if ( '' === $value || wc_is_attribute_in_product_name( $value, $cart_item['data']->get_name() ) ) {
						continue;
					}

					$item_data[] = [
						'key'   => $label,
						'value' => $value,
					];
				}
			}

			// Let add-on plugins add their item data, exactly as on the cart/checkout page.
			try {
				$item_data = apply_filters( 'woocommerce_get_item_data', $item_data, $cart_item );
			} catch ( \Throwable $e ) {
				// A throwing add-on drops the add-on rows for this item; the variation rows above still show.
				unset( $e );
			}

			if ( ! is_array( $item_data ) ) {
				return [];
			}

			$meta = [];

			foreach ( $item_data as $data ) {
				if ( ! is_array( $data ) || ! empty( $data['hidden'] ) ) {
					continue;
				}

				$key   = ! empty( $data['key'] ) ? $data['key'] : ( $data['name'] ?? '' );
				$value = ! empty( $data['display'] ) ? $data['display'] : ( $data['value'] ?? '' );

				// A malformed entry (e.g. an array value) has nothing readable to show.
				if ( ! is_scalar( $value ) ) {
					continue;
				}

				$key   = $this->to_plain_text( $key );
				$value = $this->to_plain_text( $value );

				// WooCommerce still lists a key with an empty value ("Key:"), so only fully empty rows are skipped.
				if ( '' === $key && '' === $value ) {
					continue;
				}

				$meta[] = [
					'key'   => $key,
					'value' => $value,
				];
			}

			return $meta;
		} catch ( \Throwable $e ) {
			// A misbehaving add-on must never break the report.
			return [];
		} finally {
			// Also closes any buffer a callback opened and left open.
			try {
				while ( ob_get_level() > $buffer_level ) {
					$flags = (int) ( ob_get_status()['flags'] ?? 0 );

					// A buffer opened without the removable flag can't be closed: empty it if allowed, and stop.
					if ( ! ( $flags & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
						if ( $flags & PHP_OUTPUT_HANDLER_CLEANABLE ) {
							ob_clean();
						}
						break;
					}

					ob_end_clean();
				}
			} catch ( \Throwable $e ) {
				// An add-on's own output handler threw while its buffer was closed.
				unset( $e );
			}

			// Anything still buffered from here on is the response itself, so let it through.
			$discard = false;

			// A callback that threw leaves its filter marked as running; unmark it.
			if ( is_array( $wp_current_filter ) && count( $wp_current_filter ) > $filter_depth ) {
				array_splice( $wp_current_filter, $filter_depth );
			}
		}
	}

	/**
	 * Whether a variation's attribute value and the cart's stored value are the same choice.
	 *
	 * Compared without case or HTML entities, which can differ between the two for a custom attribute.
	 *
	 * @param mixed $a Variation attribute value.
	 * @param mixed $b Cart attribute value.
	 * @return bool
	 */
	private function is_same_attribute_value( $a, $b ) {
		if ( ! is_scalar( $a ) || ! is_scalar( $b ) ) {
			return false;
		}

		$normalise = static function ( $value ) {
			return wc_strtolower( trim( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) );
		};

		return $normalise( $a ) === $normalise( $b );
	}

	/**
	 * Convert an item-data key/value (which may contain HTML or entities) to plain text.
	 *
	 * @param mixed $text Raw value.
	 * @return string
	 */
	private function to_plain_text( $text ) {
		if ( ! is_scalar( $text ) ) {
			return '';
		}

		// Keep line-broken values (e.g. "Red<br>Blue") as separate words once the tags are removed.
		$spaced = preg_replace( '#<br\s*/?>|<hr\b[^>]*>|</?(?:p|div|li|ul|ol|dl|dd|dt|table|thead|tbody|tfoot|tr|th|td|section|blockquote|pre|h[1-6])\b[^>]*>#i', ' ', (string) $text );
		$text   = null !== $spaced ? $spaced : (string) $text;

		// Escape a "<" that doesn't start a tag (e.g. "I <3 you"), as kses does on the cart page,
		// then strip before decoding, so neither it nor an escaped "&lt;" is mistaken for a tag.
		$text = html_entity_decode( wp_strip_all_tags( wp_pre_kses_less_than( $text ) ), ENT_QUOTES, 'UTF-8' );

		$collapsed = preg_replace( '/\s+/u', ' ', $text );

		// preg_replace() returns null on invalid UTF-8; keep the stripped text in that case.
		return trim( null !== $collapsed ? $collapsed : $text );
	}

	/**
	 * Format price string.
	 *
	 * @param float $amount Amount to format.
	 * @return string
	 */
	private function format_price( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ) );
	}
}

DetailedReport::get_instance();
