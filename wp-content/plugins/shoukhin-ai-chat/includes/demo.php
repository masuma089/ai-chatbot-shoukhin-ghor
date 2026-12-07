<?php
// Demo mode: API key chara keyword mili-ye uttor deoa
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// message e kono word ache kina
function sgc_has( $text, $words ) {
	foreach ( $words as $w ) {
		if ( mb_strpos( $text, $w ) !== false ) {
			return true;
		}
	}
	return false;
}

// bangla te likhle bangla uttor, na hole english
function sgc_t( $is_bn, $bn, $en ) {
	return $is_bn ? $bn : $en;
}

function sgc_demo_reply( $message, $product_id ) {
	$text  = mb_strtolower( $message );
	// bangla shongkha -> english shongkha
	$text  = strtr( $text, array( '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9' ) );
	// ৳ chinho-o bangla unicode block e pore, tai shudhu bangla okkhor (অ-ৎ) dekhi
	$is_bn = preg_match( '/[\x{0985}-\x{09CE}]/u', $message ) ||sgc_has( $text, array( 'koto', 'ache', 'kivabe', 'kothay', 'dam ', 'chai' ) );
	$home  = home_url( '/' );

	// 1. salam / hi
	$short = count( preg_split( '/\s+/', trim( $text ) ) ) <= 3;
	if ( $short && sgc_has( $text, array( 'hi', 'hello', 'hey', 'salam', 'assalamu', 'হাই', 'হ্যালো', 'সালাম', 'আসসালামু' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, 'আসসালামু আলাইকুম! আমি মাটি 🌿 পণ্য, দাম, ডেলিভারি, পেমেন্ট বা আপনার অর্ডার নিয়ে যেকোনো প্রশ্ন করুন।', 'Hello! I\'m Mati 🌿 Ask me about products, prices, delivery, payment or your order.' ),
			'products' => array(),
		);
	}

	// 2. order kothay
	if ( sgc_has( $text, array( 'my order', 'track', 'order status', 'where is my', 'অর্ডার', 'order kothay' ) ) ) {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			$orders = wc_get_orders( array( 'customer_id' => $user_id, 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC' ) );
			if ( $orders ) {
				$o = $orders[0];
				$s = wc_get_order_status_name( $o->get_status() );
				return array(
					'reply'    => sgc_t( $is_bn, "আপনার শেষ অর্ডার **#{$o->get_id()}** এখন **{$s}** অবস্থায় আছে (মোট " . sgc_money( $o->get_total() ) . ")। বিস্তারিত: {$home}my-account/orders/", "Your latest order **#{$o->get_id()}** is **{$s}** (total " . sgc_money( $o->get_total() ) . "). Details: {$home}my-account/orders/" ),
					'products' => array(),
				);
			}
			return array( 'reply' => sgc_t( $is_bn, 'আপনার অ্যাকাউন্টে এখনো কোনো অর্ডার নেই।', 'You don\'t have any orders yet.' ), 'products' => array() );
		}
		return array(
			'reply'    => sgc_t( $is_bn, "অর্ডারের অবস্থা দেখতে লগইন করুন: {$home}my-account/orders/ – অথবা অর্ডার নম্বরসহ +880 1700-000000 নম্বরে ফোন করুন।", "Please log in to see your order status: {$home}my-account/orders/ – or call +880 1700-000000 with your Order ID." ),
			'products' => array(),
		);
	}

	// 3. delivery
	if ( sgc_has( $text, array( 'deliver', 'shipping', 'courier', 'charge', 'how long', 'ডেলিভারি', 'ডেলিভারী', 'কত দিন', 'কতদিন', 'চার্জ', 'কুরিয়ার' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, "ঢাকার ভেতরে ডেলিভারি চার্জ **৳80**, ১–২ দিনে পৌঁছায়। ঢাকার বাইরে **৳150**, ৩–৫ দিন লাগে। **৳3,000-এর বেশি** অর্ডারে ডেলিভারি একদম ফ্রি! চাইলে ধানমন্ডির দোকান থেকে নিজেও নিতে পারেন।", "Inside Dhaka delivery is **৳80** (1–2 days). Outside Dhaka it is **৳150** by courier (3–5 days). Orders over **৳3,000** get **free delivery**. You can also pick up free from our Dhanmondi store." ),
			'products' => array(),
		);
	}

	// 4. payment
	if ( sgc_has( $text, array( 'pay', 'bkash', 'nagad', 'cash', 'card', 'পেমেন্ট', 'বিকাশ', 'নগদ', 'টাকা দিব', 'ক্যাশ' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, "দুইভাবে পেমেন্ট করা যায়: **ক্যাশ অন ডেলিভারি** (পণ্য হাতে পেয়ে টাকা দিন), অথবা **বিকাশ / নগদ** – 01700-000000 নম্বরে Send Money করে রেফারেন্সে অর্ডার নম্বর লিখুন। এখন কার্ড পেমেন্ট নেই।", "You can pay by **Cash on Delivery**, or by **bKash / Nagad** – Send Money to 01700-000000 with your Order ID as reference. Card payment is not available yet." ),
			'products' => array(),
		);
	}

	// 5. return
	if ( sgc_has( $text, array( 'return', 'refund', 'broken', 'damage', 'exchange', 'ফেরত', 'রিটার্ন', 'ভাঙা', 'বদল' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, "পণ্য ভাঙা বা ভুল এলে **৭ দিনের মধ্যে** ছবিসহ আমাদের জানান – আমরা বদলে দেব অথবা বিকাশে টাকা ফেরত দেব। হাতে বানানো জিনিসে রং বা আকারে সামান্য পার্থক্য স্বাভাবিক।", "If an item arrives broken or wrong, message us **within 7 days** with a photo – we will replace it or refund you by bKash. Small differences in colour or shape are normal for handmade items." ),
			'products' => array(),
		);
	}

	// 6. coupon / offer
	if ( sgc_has( $text, array( 'coupon', 'discount', 'offer', 'promo', 'code', 'sale', 'কুপন', 'ছাড়', 'অফার', 'ডিসকাউন্ট' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, "প্রথম অর্ডারে **WELCOME20** কোড দিলে ২০% ছাড় (কমপক্ষে ৳500)। আর ৳5,000 বা বেশি কিনলে **CART10** দিয়ে ১০% ছাড়। নিচে এখন যেগুলোতে সেল চলছে:", "Use **WELCOME20** for 20% off your first order (min ৳500), and **CART10** for 10% off orders of ৳5,000+. These items are on sale right now:" ),
			'products' => sgc_pick_products( array( 'sale' => true ), 3 ),
		);
	}

	// 7. thikana / contact
	if ( sgc_has( $text, array( 'address', 'contact', 'phone', 'location', 'where are you', 'store', 'shop open', 'ঠিকানা', 'যোগাযোগ', 'ফোন', 'দোকান কোথায়', 'কোথায়' ) ) ) {
		return array(
			'reply'    => sgc_t( $is_bn, "আমাদের দোকান: বাড়ি ২৭, রোড ৮, ধানমন্ডি, ঢাকা ১২০৫। প্রতিদিন সকাল ১০টা – রাত ৮টা খোলা। ফোন / হোয়াটসঅ্যাপ: +880 1700-000000।", "Our store: House 27, Road 8, Dhanmondi, Dhaka 1205 – open every day 10am–8pm. Phone / WhatsApp: +880 1700-000000, email hello@shoukhinghor.com." ),
			'products' => array(),
		);
	}

	// 8. ei product (product page e "this" / "eta" likhle)
	if ( $product_id && sgc_has( $text, array( 'this', 'it ', 'size', 'stock', 'এটা', 'এটার', 'এইটা', 'eta', 'ki ', 'কি ' ) ) ) {
		foreach ( sgc_get_products() as $p ) {
			if ( $p['id'] === $product_id ) {
				return array(
					'reply'    => sgc_t( $is_bn, "**{$p['name']}** – দাম " . sgc_money( $p['price'] ) . "। স্টক: {$p['stock']}। " . $p['short'], "**{$p['name']}** costs " . sgc_money( $p['price'] ) . " ({$p['stock']}). " . $p['long'] ),
					'products' => array( $p['id'] ),
				);
			}
		}
	}

	// 9. product khoja (keyword + budget)
	$found = sgc_search_products( $text );
	if ( $found ) {
		return array(
			'reply'    => sgc_t( $is_bn, 'আপনার জন্য এগুলো মানাতে পারে 👇 কার্ডে ক্লিক করে বিস্তারিত দেখুন বা সরাসরি কার্টে যোগ করুন।', 'Here are some pieces you might like 👇 Tap a card for details or add it straight to your cart.' ),
			'products' => $found,
		);
	}

	// 10. bujhte parini
	return array(
		'reply'    => sgc_t( $is_bn, "দুঃখিত, প্রশ্নটা ঠিক বুঝতে পারিনি 🙏 পণ্যের নাম (যেমন ল্যাম্প, ফুলদানি, কুশন), বাজেট, ডেলিভারি বা পেমেন্ট নিয়ে জিজ্ঞেস করুন। অথবা ফোন করুন +880 1700-000000।", "Sorry, I didn't quite get that 🙏 Try asking about a product (lamp, vase, cushion…), a budget like \"gift under ৳1,000\", delivery or payment – or call +880 1700-000000." ),
		'products' => array(),
	);
}

// keyword ar budget diye product khoja
function sgc_search_products( $text ) {
	// product er dhoron => message e ki ki word thakte pare
	$groups = array(
		'lamp'       => array( 'lamp', 'light', 'বাতি', 'ল্যাম্প', 'লাইট', 'আলো' ),
		'vase'       => array( 'vase', 'flower', 'ফুলদানি', 'ফুল' ),
		'plant'      => array( 'plant', 'green', 'গাছ' ),
		'planter'    => array( 'planter', 'pot', 'টব' ),
		'cushion'    => array( 'cushion', 'pillow', 'kantha', 'কুশন', 'বালিশ', 'কাঁথা', 'নকশি' ),
		'mat'        => array( 'mat', 'table', 'dining', 'ম্যাট', 'টেবিল' ),
		'bowl'       => array( 'bowl', 'kitchen', 'বাটি' ),
		'jute'       => array( 'jute', 'macram', 'hanger', 'hanging', 'পাট', 'ঝুলন্ত' ),
		'bamboo'     => array( 'bamboo', 'বাঁশ' ),
		'cane'       => array( 'cane', 'basket', 'বেত', 'ঝুড়ি' ),
		'brass'      => array( 'brass', 'kansa', 'metal', 'পিতল', 'কাঁসা' ),
		'clay'       => array( 'clay', 'mati', 'মাটি' ),
		'terracotta' => array( 'terracotta', 'পোড়ামাটি' ),
		'rattan'     => array( 'rattan', 'বেতের' ),
		'stoneware'  => array( 'ceramic', 'stoneware', 'সিরামিক' ),
	);
	$garden = sgc_has( $text, array( 'garden', 'balcony', 'outdoor', 'বাগান', 'বারান্দা', 'ছাদ' ) );
	$gift   = sgc_has( $text, array( 'gift', 'present', 'উপহার', 'গিফট' ) );

	// budget: "under 1000", "1000 er moddhe", "১০০০ টাকার মধ্যে"
	$max = 0;
	if ( preg_match( '/(\d[\d,]{2,})/', $text, $m ) && sgc_has( $text, array( 'under', 'below', 'less', 'within', 'budget', 'max', 'moddhe', 'মধ্যে', 'নিচে', 'কমে', 'ভেতরে' ) ) ) {
		$max = (int) str_replace( ',', '', $m[1] );
	}

	$scores = array();
	foreach ( sgc_get_products() as $p ) {
		if ( $max && $p['price'] > $max ) {
			continue;
		}
		$name  = mb_strtolower( $p['name'] . ' ' . $p['short'] );
		$score = 0;
		foreach ( $groups as $key => $words ) {
			if ( mb_strpos( $name, $key ) !== false && sgc_has( $text, $words ) ) {
				$score += 2;
			}
		}
		if ( $garden && in_array( 'Garden Decor', $p['cats'], true ) ) {
			$score += 1;
		}
		// budget / gift hole shob product e ektu score dei, jate list ase
		if ( ( $max || $gift ) && $score === 0 ) {
			$score = 0.5;
		}
		if ( $gift && in_array( 'Most Popular', $p['cats'], true ) ) {
			$score += 0.5;
		}
		if ( $score > 0 ) {
			$scores[ $p['id'] ] = $score;
		}
	}
	arsort( $scores );
	return array_slice( array_keys( $scores ), 0, 3 );
}

// sale product gulo
function sgc_pick_products( $filter, $limit ) {
	$ids = array();
	foreach ( sgc_get_products() as $p ) {
		if ( ! empty( $filter['sale'] ) && ! $p['sale'] ) {
			continue;
		}
		$ids[] = $p['id'];
	}
	return array_slice( $ids, 0, $limit );
}
