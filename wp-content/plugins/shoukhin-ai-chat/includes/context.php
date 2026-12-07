<?php
// Bot ke ja ja jana dorkar - store er tottho, product list, cart, order
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// store er fixed tottho (delivery, payment, return ...)
function sgc_store_facts() {
	$home = home_url( '/' );
	$f    = array();
	$f[]  = 'Store: Shoukhin Ghor – handmade home & garden decor from Bangladeshi artisans (clay, jute, cane, bamboo, brass, nakshi kantha). Founder: Masuma Shikder.';
	$f[]  = 'Shop address: House 27, Road 8, Dhanmondi, Dhaka 1205. Open every day 10am–8pm. Phone/WhatsApp: +880 1700-000000. Email: hello@shoukhinghor.com.';
	$f[]  = 'Delivery inside Dhaka: ৳80, 1–2 days. Outside Dhaka: ৳150 by courier, 3–5 days. Free delivery on orders over ৳3,000. Free pick-up from the Dhanmondi store.';
	$f[]  = 'Payment: Cash on Delivery, or bKash / Nagad Send Money to 01700-000000 with the Order ID as reference (order ships after payment is confirmed by SMS). No card payment.';
	$f[]  = 'Coupons: WELCOME20 = 20% off the first order (minimum ৳500, once per customer). CART10 = 10% off orders of ৳5,000 or more. Type the code on the cart or checkout page.';
	$f[]  = 'Returns: if an item arrives broken or wrong, message us within 7 days with a photo – we replace it or refund by bKash. Small differences in colour/shape are normal for handmade items.';
	$f[]  = 'Live plants (snake plant) are delivered inside Dhaka only.';
	$f[]  = 'Track an order: log in at ' . $home . 'my-account/orders/ – or give us the Order ID by phone.';
	$f[]  = 'Useful links: shop ' . $home . 'shop/ , cart ' . $home . 'cart/ , contact ' . $home . 'contact/ , delivery & returns ' . $home . 'refund_returns/';
	return implode( "\n", $f );
}

// shob product - (cache kore rakhi 10 min, product save hole muche jabe)
function sgc_get_products() {
	$list = get_transient( 'sgc_products' );
	if ( is_array( $list ) ) {
		return $list;
	}
	$list     = array();
	$products = wc_get_products(
		array(
			'status' => 'publish',
			'limit'  => 60,
		)
	);
	foreach ( $products as $p ) {
		$cats = array();
		foreach ( $p->get_category_ids() as $cid ) {
			$term = get_term( $cid, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) && $term->slug !== 'all-products' ) {
				$cats[] = $term->name;
			}
		}
		$list[] = array(
			'id'      => $p->get_id(),
			'name'    => $p->get_name(),
			'price'   => (float) $p->get_price(),
			'regular' => (float) $p->get_regular_price(),
			'sale'    => $p->is_on_sale(),
			'stock'   => $p->is_in_stock() ? ( $p->get_stock_quantity() !== null ? $p->get_stock_quantity() . ' in stock' : 'in stock' ) : 'out of stock',
			'cats'    => $cats,
			'short'   => wp_strip_all_tags( $p->get_short_description() ),
			'long'    => wp_strip_all_tags( $p->get_description() ),
			'url'     => get_permalink( $p->get_id() ),
		);
	}
	set_transient( 'sgc_products', $list, 10 * MINUTE_IN_SECONDS );
	return $list;
}

// product edit/order hole cache muche dei
add_action( 'woocommerce_update_product', 'sgc_clear_cache' );
add_action( 'woocommerce_reduce_order_stock', 'sgc_clear_cache' );
function sgc_clear_cache() {
	delete_transient( 'sgc_products' );
}

// product list ke text banai (AI er jonno)
function sgc_catalog_text() {
	$lines = array();
	foreach ( sgc_get_products() as $p ) {
		$price = sgc_money( $p['price'] );
		if ( $p['sale'] ) {
			$price .= ' (on sale, regular ' . sgc_money( $p['regular'] ) . ')';
		}
		$lines[] = 'ID ' . $p['id'] . ' | ' . $p['name'] . ' | ' . $price . ' | ' . implode( ', ', $p['cats'] ) . ' | ' . $p['stock'] . ' | ' . $p['short'];
	}
	return implode( "\n", $lines );
}

// ekhon je product dekhche tar puro tottho
function sgc_current_product_text( $product_id ) {
	if ( ! $product_id ) {
		return '';
	}
	foreach ( sgc_get_products() as $p ) {
		if ( $p['id'] === $product_id ) {
			return 'The customer is now looking at this product page: ID ' . $p['id'] . ' – ' . $p['name'] . ', ' . sgc_money( $p['price'] ) . ', ' . $p['stock'] . '. Details: ' . $p['long'];
		}
	}
	return '';
}

// customer er cart e ki ache
function sgc_cart_text() {
	if ( function_exists( 'wc_load_cart' ) && ! WC()->cart ) {
		wc_load_cart();
	}
	if ( ! WC()->cart || WC()->cart->is_empty() ) {
		return 'Cart: empty.';
	}
	$items = array();
	foreach ( WC()->cart->get_cart() as $line ) {
		$items[] = $line['quantity'] . ' x ' . $line['data']->get_name();
	}
	$subtotal = (float) WC()->cart->get_subtotal();
	$text     = 'Cart: ' . implode( ', ', $items ) . '. Subtotal ' . sgc_money( $subtotal ) . '.';
	if ( $subtotal < 3000 ) {
		$text .= ' Needs ' . sgc_money( 3000 - $subtotal ) . ' more for free delivery.';
	} else {
		$text .= ' Qualifies for free delivery.';
	}
	return $text;
}

// login kora thakle tar shesh 3 ta order
function sgc_orders_text() {
	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return 'Customer is not logged in, so their orders are not visible.';
	}
	$orders = wc_get_orders(
		array(
			'customer_id' => $user_id,
			'limit'       => 3,
			'orderby'     => 'date',
			'order'       => 'DESC',
		)
	);
	if ( empty( $orders ) ) {
		return 'Customer is logged in but has no orders yet.';
	}
	$lines = array();
	foreach ( $orders as $o ) {
		$lines[] = 'Order #' . $o->get_id() . ' placed ' . $o->get_date_created()->date( 'j M Y' ) . ', status: ' . wc_get_order_status_name( $o->get_status() ) . ', total ' . sgc_money( $o->get_total() ) . ', payment: ' . $o->get_payment_method_title();
	}
	return "Customer's latest orders:\n" . implode( "\n", $lines );
}
