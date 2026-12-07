<?php
/*
Plugin Name: Shoukhin AI Chat
Description: Context-aware AI shopping assistant ("Mati") for the Shoukhin Ghor store. Uses the OpenAI API, and a built-in demo mode when no API key is set.
Version: 1.0
Author: Masuma Shikder
Text Domain: shoukhin-ai-chat
*/

// sorasori file open korle bondho
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SGC_URL', plugin_dir_url( __FILE__ ) );
define( 'SGC_VER', '1.2' );

require_once dirname( __FILE__ ) . '/includes/settings.php';
require_once dirname( __FILE__ ) . '/includes/context.php';
require_once dirname( __FILE__ ) . '/includes/demo.php';
require_once dirname( __FILE__ ) . '/includes/api.php';


/* ------------------------------------------------------------------
   1. Frontend e chat box load kora
------------------------------------------------------------------ */
add_action( 'wp_enqueue_scripts', 'sgc_load_files' );

function sgc_load_files() {
	if ( get_option( 'sgc_enabled', 'yes' ) !== 'yes' ) {
		return;
	}

	wp_enqueue_style( 'sgc-chat', SGC_URL . 'assets/chat.css', array(), SGC_VER );
	wp_enqueue_script( 'sgc-chat', SGC_URL . 'assets/chat.js', array(), SGC_VER, true );

	// ekhon kon product page e achi? (context er jonno)
	$product_id   = 0;
	$product_name = '';
	if ( function_exists( 'is_product' ) && is_product() ) {
		$product_id   = get_the_ID();
		$product_name = get_the_title( $product_id );
	}

	// js e data pathano
	wp_localize_script(
		'sgc-chat',
		'sgcData',
		array(
			'askUrl'      => esc_url_raw( rest_url( 'sgchat/v1/ask' ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'botName'     => get_option( 'sgc_bot_name', 'Mati' ),
			'welcome'     => get_option( 'sgc_welcome', sgc_default_welcome() ),
			'productId'   => $product_id,
			'productName' => $product_name,
			'mode'        => sgc_get_key() ? 'ai' : 'demo',
			'chips'       => array(
				'Gift ideas under ৳1,000',
				'Delivery charge?',
				'How can I pay?',
				'Where is my order?',
				'ডেলিভারি কত দিনে হয়?',
			),
		)
	);
}

// chat box er html footer e boshano
add_action( 'wp_footer', 'sgc_print_box' );

function sgc_print_box() {
	if ( get_option( 'sgc_enabled', 'yes' ) !== 'yes' ) {
		return;
	}
	$name = esc_html( get_option( 'sgc_bot_name', 'Mati' ) );
	?>
	<div id="sgc-nudge" class="sgc-nudge" style="display:none">
		<span id="sgc-nudge-text"></span>
		<button type="button" class="sgc-nudge-close" onclick="sgcCloseNudge(event)" aria-label="Close">&times;</button>
	</div>

	<button type="button" id="sgc-launcher" class="sgc-launcher" onclick="sgcToggle()" aria-label="Chat with <?php echo $name; ?>">
		<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
		<span class="sgc-launcher-text">Ask <?php echo $name; ?></span>
	</button>

	<div id="sgc-box" class="sgc-box" role="dialog" aria-label="<?php echo $name; ?> chat" style="display:none">
		<div class="sgc-head">
			<div class="sgc-avatar">M</div>
			<div class="sgc-head-text">
				<strong><?php echo $name; ?></strong>
				<span id="sgc-status">Shoukhin Ghor shopping assistant</span>
			</div>
			<button type="button" class="sgc-icon-btn" onclick="sgcClear()" title="New chat">&#8635;</button>
			<button type="button" class="sgc-icon-btn" onclick="sgcToggle()" title="Close">&times;</button>
		</div>

		<div id="sgc-messages" class="sgc-messages" aria-live="polite"></div>

		<div id="sgc-chips" class="sgc-chips"></div>

		<form class="sgc-form" onsubmit="return sgcSend(event)">
			<input type="text" id="sgc-input" maxlength="500" autocomplete="off" placeholder="Type your question… (English / বাংলা)">
			<button type="submit" id="sgc-send">Send</button>
		</form>
		<div class="sgc-foot" id="sgc-foot"></div>
	</div>
	<?php
}


/* ------------------------------------------------------------------
   2. REST API: /wp-json/sgchat/v1/ask
------------------------------------------------------------------ */
add_action( 'rest_api_init', 'sgc_register_route' );

function sgc_register_route() {
	register_rest_route(
		'sgchat/v1',
		'/ask',
		array(
			'methods'             => 'POST',
			'callback'            => 'sgc_answer',
			'permission_callback' => '__return_true',
		)
	);
}

function sgc_answer( $request ) {
	// spam thekanor jonno: ek IP theke 10 minute e 30 tar beshi prosno na
	$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : 'x';
	$limit = 'sgc_rate_' . md5( $ip );
	$count = (int) get_transient( $limit );
	if ( $count >= 30 ) {
		return array(
			'reply'    => 'You are sending messages too fast. Please wait a few minutes and try again.',
			'products' => array(),
			'mode'     => 'limit',
		);
	}
	set_transient( $limit, $count + 1, 10 * MINUTE_IN_SECONDS );

	// user er message
	$message = sanitize_textarea_field( (string) $request->get_param( 'message' ) );
	$message = mb_substr( trim( $message ), 0, 500 );
	if ( $message === '' ) {
		return array( 'reply' => 'Please type a question.', 'products' => array(), 'mode' => 'empty' );
	}

	// ager kotha (history) - shudhu last 8 ta
	$history = array();
	$raw     = $request->get_param( 'history' );
	if ( is_array( $raw ) ) {
		$raw = array_slice( $raw, -8 );
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) || empty( $item['text'] ) ) {
				continue;
			}
			$role      = ( isset( $item['role'] ) && $item['role'] === 'bot' ) ? 'assistant' : 'user';
			$history[] = array(
				'role'    => $role,
				'content' => mb_substr( sanitize_textarea_field( $item['text'] ), 0, 600 ),
			);
		}
	}

	$product_id = absint( $request->get_param( 'productId' ) );

	// ai mode na demo mode?
	$mode   = 'demo';
	$result = null;
	if ( sgc_get_key() ) {
		$result = sgc_ask_openai( $message, $history, $product_id );
		if ( is_wp_error( $result ) ) {
			// api kaj na korle demo diye uttor dibo
			$result = null;
			$mode   = 'demo-fallback';
		} else {
			$mode = 'ai';
		}
	}
	if ( $result === null ) {
		$result = sgc_demo_reply( $message, $product_id );
	}

	sgc_save_log( $message, $mode );

	return array(
		'reply'    => $result['reply'],
		'products' => sgc_product_cards( $result['products'] ),
		'mode'     => $mode,
	);
}

// product id theke chat e dekhanor card data
function sgc_product_cards( $ids ) {
	$cards = array();
	$ids   = array_slice( array_unique( array_map( 'absint', (array) $ids ) ), 0, 3 );
	foreach ( $ids as $id ) {
		$p = wc_get_product( $id );
		if ( ! $p || $p->get_status() !== 'publish' ) {
			continue;
		}
		$cards[] = array(
			'id'      => $id,
			'name'    => $p->get_name(),
			'price'   => sgc_money( $p->get_price() ),
			'regular' => $p->is_on_sale() ? sgc_money( $p->get_regular_price() ) : '',
			'image'   => wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ),
			'url'     => get_permalink( $id ),
			'cart'    => $p->is_in_stock() ? add_query_arg( 'add-to-cart', $id, wc_get_cart_url() ) : '',
		);
	}
	return $cards;
}

// 950 -> "৳950"
function sgc_money( $amount ) {
	return '৳' . number_format( (float) $amount );
}

// admin page er jonno shesh 50 ta prosno rakhi
function sgc_save_log( $message, $mode ) {
	$log = get_option( 'sgc_log', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	array_unshift(
		$log,
		array(
			'q'    => $message,
			'mode' => $mode,
			'time' => current_time( 'mysql' ),
		)
	);
	update_option( 'sgc_log', array_slice( $log, 0, 50 ), false );
}
