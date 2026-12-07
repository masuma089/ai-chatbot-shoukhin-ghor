<?php
// OpenAI API theke uttor ana
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sgc_system_prompt( $product_id ) {
	$name = get_option( 'sgc_bot_name', 'Mati' );

	$rules  = "You are {$name}, the friendly shopping assistant of the Shoukhin Ghor online store.\n";
	$rules .= "Rules:\n";
	$rules .= "- Answer ONLY using the store facts, product list and customer context below. Never invent products, prices, discounts or policies.\n";
	$rules .= "- If you don't know, say so and give the phone number +880 1700-000000.\n";
	$rules .= "- Reply in the customer's language: Bangla (বাংলা) if they write in Bangla or Banglish, otherwise English.\n";
	$rules .= "- Keep answers short: 2-5 sentences, simple words. You may use **bold** and plain links.\n";
	$rules .= "- When you recommend or talk about specific products, add a tag like [[product:ID]] for each (max 3) – the site shows them as cards with an Add to cart button. Do not write the URL for these products.\n";
	$rules .= "- Prices are in Taka, write them like ৳950.\n";
	$rules .= "- Be helpful for shopping: suggest gifts by budget, mention free delivery over ৳3,000 and the WELCOME20 code when it fits.\n";
	$rules .= "- Politely refuse topics not related to the store.\n";

	$ctx  = "\n### Store facts\n" . sgc_store_facts();
	$ctx .= "\n\n### Products (ID | name | price | category | stock | short description)\n" . sgc_catalog_text();
	$ctx .= "\n\n### Customer context\n";
	$page = sgc_current_product_text( $product_id );
	if ( $page ) {
		$ctx .= $page . "\n";
	}
	$ctx .= sgc_cart_text() . "\n" . sgc_orders_text();
	$ctx .= "\nToday is " . current_time( 'l, j F Y' ) . '.';

	return $rules . $ctx;
}

function sgc_ask_openai( $message, $history, $product_id ) {
	$messages   = array();
	$messages[] = array( 'role' => 'system', 'content' => sgc_system_prompt( $product_id ) );
	foreach ( $history as $h ) {
		$messages[] = $h;
	}
	$messages[] = array( 'role' => 'user', 'content' => $message );

	$response = wp_remote_post(
		'https://api.openai.com/v1/chat/completions',
		array(
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . sgc_get_key(),
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode(
				array(
					'model'       => get_option( 'sgc_model', 'gpt-4o-mini' ),
					'messages'    => $messages,
					'temperature' => 0.4,
					'max_tokens'  => 400,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code !== 200 || empty( $body['choices'][0]['message']['content'] ) ) {
		$error = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
		return new WP_Error( 'sgc_api', $error );
	}

	$text = trim( $body['choices'][0]['message']['content'] );

	// [[product:ID]] tag gulo khuje ber kori, text theke soriye dei
	$ids = array();
	if ( preg_match_all( '/\[\[product:(\d+)\]\]/', $text, $m ) ) {
		$ids = $m[1];
	}
	$text = trim( preg_replace( '/\s*\[\[product:\d+\]\]/', '', $text ) );

	return array( 'reply' => $text, 'products' => $ids );
}
