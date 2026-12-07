<?php
/*
Plugin Name: Shoukhin Store Tweaks
Description: Small store fixes for Shoukhin Ghor (Bangladeshi checkout placeholders).
Author: Masuma Shikder
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// checkout e american udahoron er bodole bangladeshi udahoron
add_filter( 'cartflows_instant_checkout_field_placeholders', 'shoukhin_checkout_placeholders' );

function shoukhin_checkout_placeholders( $fields ) {
	$fields['email']      = 'you@example.com';
	$fields['first_name'] = 'Nusrat';
	$fields['last_name']  = 'Jahan';
	$fields['phone']      = '01XXXXXXXXX';
	return $fields;
}
