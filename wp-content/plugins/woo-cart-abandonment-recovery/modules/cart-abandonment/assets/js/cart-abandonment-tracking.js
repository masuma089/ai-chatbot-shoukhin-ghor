( function ( $ ) {
	let timer;
	let saving = false;
	let pendingSave = false;
	// Fingerprint of the last state the server accepted, so unchanged saves are skipped.
	let lastSavedState = '';
	// When that state was saved. An unchanged state is sent again once this is
	// older than SAVE_REFRESH_MS, so the row's time still follows the shopper's
	// activity as it did before unchanged saves were skipped.
	let lastSavedAt = 0;
	const SAVE_REFRESH_MS = 60000;
	// Bumped whenever lastSavedState is reset, so a save already in flight
	// doesn't mark its state as saved afterwards.
	let saveGeneration = 0;
	// Set once the shopper clicks "No thanks", and cleared again if the opt-out fails.
	let trackingStopped = false;
	// The opt-out waits for a save in flight, which could otherwise insert the
	// row after the opt-out has deleted it.
	let optOutAfterSave = false;
	// Set from the click until the opt-out fails, so a second click doesn't send
	// another; after a confirmed opt-out it stays set.
	let optOutPending = false;
	// The checkout form on classic and block checkout.
	const CHECKOUT_SCOPES = [
		'form.checkout',
		'form.woocommerce-checkout',
		'.wc-block-checkout',
	];
	// Order summaries whose text shows the cart's items and totals.
	const ORDER_SUMMARY =
		'.woocommerce-checkout-review-order-table, .wp-block-woocommerce-checkout-order-summary-block, .wc-block-checkout__sidebar';
	// Fields left out of the fingerprint: they never reach the save, and some
	// hold card or password data or change by themselves (CAPTCHA tokens).
	const FINGERPRINT_EXCLUDED = [
		'[type="password"]',
		'[type="button"]',
		'[type="submit"]',
		'[name*="password"]',
		'[autocomplete^="cc-"]',
		'.payment_box :input',
		'.wc-block-components-radio-control-accordion-content :input',
		'[name="g-recaptcha-response"]',
		'[name="h-captcha-response"]',
		'[name="cf-turnstile-response"]',
		// The note checkbox only shows or hides the note, which is in data.
		'.wc-block-checkout__add-note input',
	].join( ', ' );
	const wcf_cart_abandonment = {
		init() {
			$( document ).ready( function () {
				wcf_cart_abandonment._add_gdpr_message_section();
				wcf_cart_abandonment._register_events();
			} );

			// The fields and key events listened to before, anywhere on the page,
			// since some checkouts place fields outside the checkout form, plus
			// `input` (paste and autofill) and the block checkout fields below.
			// Events that change nothing (arrow keys, unrelated fields) are skipped
			// by the fingerprint check before a save is sent. Checkboxes and radios
			// that change the cart (order bumps, shipping methods) are left out;
			// the cart update events below save those.
			const checkoutFields =
				'input.input-text, textarea.input-text, select';

			// Block checkout inputs have no input-text class. Only the customer
			// fields in the main column are listened to: the sidebar coupon field,
			// radios and checkboxes such as terms carry nothing the save sends.
			// The "Add a note" checkbox is included, since unticking it clears the
			// note. Cart changes from shipping, coupons or quantities are saved by
			// _watchBlockCart.
			const blockFields =
				'.wc-block-checkout__main input:not([type="radio"]):not([type="checkbox"]), .wc-block-checkout__main textarea, .wc-block-checkout__use-address-for-billing input, .wc-block-checkout__add-note input[type="checkbox"]';

			$( document ).on(
				'keyup keypress change input',
				'#email, #billing-phone, #billing_email, #billing_phone, #shipping-phone, #shipping_phone, #gdpr_phone_consent, ' +
					checkoutFields +
					', ' +
					blockFields,
				this._getCheckoutData
			);

			// CartFlows updates the cart for order bumps and product options
			// without updated_checkout, so listen for its own event as well.
			$( document.body ).on(
				'updated_checkout cartflows_update_checkout',
				function () {
					// Without an order summary to read, a cart change can't be told
					// apart from no change, so every cart update is saved as before.
					if (
						! wcf_ca_vars._is_block_based_checkout &&
						! $( ORDER_SUMMARY ).length
					) {
						wcf_cart_abandonment._resetSavedState();
					}
					wcf_cart_abandonment._getCheckoutData();
				}
			);

			// Placing an order clears the saved cart. If the payment then fails
			// the shopper stays here, so save the cart again even though nothing
			// on the page has changed.
			$( document.body ).on( 'checkout_error', function () {
				wcf_cart_abandonment._resetSavedState();
				wcf_cart_abandonment._getCheckoutData();
			} );

			// Script optimizers can delay wp.data past DOM ready. _getCheckoutData
			// also retries, for a script that runs after the page has loaded.
			$( window ).on( 'load', function () {
				wcf_cart_abandonment._watchBlockCart();
			} );

			$( function () {
				wcf_cart_abandonment._watchBlockCart();
				setTimeout( function () {
					wcf_cart_abandonment._getCheckoutData();
				}, 800 );
			} );
		},

		/**
		 * Reads the block checkout cart from the wc/store/cart data store.
		 *
		 * @return {string|null} The cart's totals, items and coupons, or null on
		 *                       classic checkout or before the store has loaded.
		 */
		_readBlockCart() {
			return wcf_cart_abandonment._serializeBlockCart(
				wcf_cart_abandonment._getBlockCartData()
			);
		},

		/**
		 * Returns wp.data on block checkout once it has loaded.
		 *
		 * @return {Object|null} wp.data, or null.
		 */
		_getBlockData() {
			const wpData = window.wp && window.wp.data;
			if (
				! wcf_ca_vars._is_block_based_checkout ||
				! wpData ||
				'function' !== typeof wpData.select ||
				'function' !== typeof wpData.subscribe
			) {
				return null;
			}
			return wpData;
		},

		/**
		 * Reads a selector from a block checkout data store.
		 *
		 * @param {string} storeName Store name.
		 * @param {string} selector  Selector name.
		 * @return {*} The selector's result, or null if unavailable.
		 */
		_selectBlockStore( storeName, selector ) {
			const wpData = wcf_cart_abandonment._getBlockData();
			if ( ! wpData ) {
				return null;
			}
			try {
				const store = wpData.select( storeName );
				return store && 'function' === typeof store[ selector ]
					? store[ selector ]()
					: null;
			} catch ( e ) {
				return null;
			}
		},

		/**
		 * @return {Object|null} The block checkout cart, or null.
		 */
		_getBlockCartData() {
			return (
				wcf_cart_abandonment._selectBlockStore(
					'wc/store/cart',
					'getCartData'
				) || null
			);
		},

		/**
		 * @param {Object|null} cart Block checkout cart.
		 * @return {string|null} The cart's totals, items and coupons, or null.
		 */
		_serializeBlockCart( cart ) {
			if ( ! cart ) {
				return null;
			}
			return JSON.stringify( [
				cart.totals,
				( cart.items || [] ).map( ( item ) => [ item.key, item.quantity ] ),
				( cart.coupons || [] ).map( ( coupon ) => coupon.code ),
			] );
		},

		/**
		 * Saves when the block checkout cart changes (items, coupons, shipping
		 * or totals). Block checkout never fires updated_checkout, so these
		 * changes would otherwise not be saved.
		 */
		_watchBlockCart() {
			const wpData = wcf_cart_abandonment._getBlockData();
			if ( wcf_cart_abandonment._watchingBlockCart || ! wpData ) {
				return;
			}
			wcf_cart_abandonment._watchingBlockCart = true;

			// The cart as loaded is covered by the initial save.
			let lastCartData = wcf_cart_abandonment._getBlockCartData();
			let lastCart = wcf_cart_abandonment._serializeBlockCart( lastCartData );
			let hadError = !! wcf_cart_abandonment._selectBlockStore(
				'wc/store/checkout',
				'hasError'
			);
			wpData.subscribe( function () {
				// Placing an order clears the saved cart. Block checkout has no
				// checkout_error event, so a failed payment is read from its store.
				const hasError = !! wcf_cart_abandonment._selectBlockStore(
					'wc/store/checkout',
					'hasError'
				);
				if ( hasError && ! hadError ) {
					hadError = hasError;
					wcf_cart_abandonment._resetSavedState();
					wcf_cart_abandonment._getCheckoutData();
					return;
				}
				hadError = hasError;

				// This runs on every store update, so only serialize the cart
				// when the store returns a new cart object.
				const cartData = wcf_cart_abandonment._getBlockCartData();
				if ( ! cartData || cartData === lastCartData ) {
					return;
				}
				lastCartData = cartData;
				const current =
					wcf_cart_abandonment._serializeBlockCart( cartData );
				if ( current === lastCart ) {
					return;
				}
				lastCart = current;
				wcf_cart_abandonment._getCheckoutData();
			} );
		},

		/**
		 * Forgets the last saved state, so the next save is sent even if
		 * nothing on the page changed.
		 */
		_resetSavedState() {
			lastSavedState = '';
			lastSavedAt = 0;
			saveGeneration++;
		},

		/**
		 * Registers event handlers for cart abandonment tracking.
		 * Currently, it attaches a click handler to the "No Thanks" button in the GDPR message block.
		 * Additional event listeners can be added here for other tracking interactions as needed.
		 */
		_register_events() {
			// Click event on no thanks button to dismiss the GDPR notice.
			$( '#wcf_ca_gdpr_no_thanks' ).on( 'click', function () {
				wcf_cart_abandonment._set_cookie();
			} );
		},

		/**
		 * Adds the GDPR message section to the checkout page if GDPR tracking messaging is enabled and the message
		 * block does not already exist.
		 *
		 * Depending on whether the checkout is block-based or not, this function appends the GDPR message with
		 * a "No Thanks" link near the appropriate input field. This message allows users to opt out of cart
		 * abandonment tracking as per GDPR requirements.
		 */
		_add_gdpr_message_section() {
			if (
				wcf_ca_vars._show_gdpr_message &&
				! $( '#wcf_cf_gdpr_message_block' ).length
			) {
				const target = wcf_ca_vars._is_block_based_checkout
					? $( '#email' ).parent()
					: $( '#billing_email' );
				target.after(
					"<span id='wcf_cf_gdpr_message_block'> <span style='font-size: xx-small'> " +
						wcf_ca_vars._gdpr_message +
						" <a style='cursor: pointer' id='wcf_ca_gdpr_no_thanks'> " +
						wcf_ca_vars._gdpr_nothanks_msg +
						' </a></span></span>'
				);
			}
		},

		_set_cookie() {
			if ( optOutPending ) {
				return;
			}
			optOutPending = true;

			// No new save starts from now on, so none can recreate the row the
			// opt-out deletes.
			trackingStopped = true;
			clearTimeout( timer );
			pendingSave = false;

			if ( saving ) {
				optOutAfterSave = true;
				return;
			}

			wcf_cart_abandonment._send_opt_out();
		},

		_send_opt_out() {
			const data = {
				wcf_ca_skip_track_data: true,
				action: 'cartflows_skip_cart_tracking_gdpr',
				security: wcf_ca_vars._gdpr_nonce,
			};

			// If the opt-out isn't confirmed, tracking carries on as before. It may
			// still have deleted the row, so the current state is sent again.
			const resumeTracking = function () {
				optOutPending = false;
				trackingStopped = false;
				wcf_cart_abandonment._resetSavedState();
				wcf_cart_abandonment._getCheckoutData();
			};

			jQuery
				.ajax( {
					url: wcf_ca_vars.ajaxurl,
					type: 'POST',
					data,
					// A stalled request must not keep tracking stopped for long.
					timeout: 10000,
				} )
				.done( function ( response ) {
					if ( ! response || ! response.success ) {
						resumeTracking();
						return;
					}
					$( '#wcf_cf_gdpr_message_block' )
						.empty()
						.append(
							"<span style='font-size: xx-small'>" +
								wcf_ca_vars._gdpr_after_no_thanks_msg +
								'</span>'
						)
						.delay( 5000 )
						.fadeOut();
				} )
				.fail( resumeTracking );
		},

		_validate_email( value ) {
			let valid = true;
			if ( value.indexOf( '@' ) === -1 ) {
				valid = false;
			} else {
				const parts = value.split( '@' );
				const domain = parts[ 1 ];
				if ( domain.indexOf( '.' ) === -1 ) {
					valid = false;
				} else {
					const domainParts = domain.split( '.' );
					const ext = domainParts[ 1 ];
					if ( ext.length > 14 || ext.length < 2 ) {
						valid = false;
					}
				}
			}
			return valid;
		},

		/**
		 * Builds a fingerprint of everything a save sends or the server reads,
		 * so a save can be skipped when nothing has changed since the last one.
		 *
		 * Reads the checkout fields directly rather than only the posted data,
		 * since other scripts may add fields to the request. The order summary
		 * and the block cart store cover cart changes, which the server reads
		 * from the session.
		 *
		 * @param {Object} data Data posted by the save.
		 * @return {string} Fingerprint.
		 */
		_getStateFingerprint( data ) {
			const fields = [];
			$( CHECKOUT_SCOPES.join( ', ' ) )
				.find( ':input' )
				.not( FINGERPRINT_EXCLUDED )
				.each( function () {
					const key = this.name || this.id;
					if ( ! key ) {
						return;
					}
					const value =
						'checkbox' === this.type || 'radio' === this.type
							? this.checked
							: $( this ).val();
					fields.push( [ key, value ] );
				} );

			// Read each summary once, not again through a summary inside it.
			const summaries = $( ORDER_SUMMARY );
			const summaryText = summaries
				.filter( function () {
					return ! $( this ).parent().closest( summaries ).length;
				} )
				.text();

			return JSON.stringify( [
				data,
				fields,
				summaryText,
				wcf_cart_abandonment._readBlockCart(),
			] );
		},

		_getCheckoutData() {
			if ( trackingStopped ) {
				return;
			}
			wcf_cart_abandonment._watchBlockCart();

			const wcf_email = wcf_ca_vars._is_block_based_checkout
				? jQuery( '#email' ).val()
				: jQuery( '#billing_email' ).val();

			if ( typeof wcf_email === 'undefined' ) {
				return;
			}

			/* eslint-disable no-mixed-spaces-and-tabs */
			let wcf_phone = wcf_ca_vars._is_block_based_checkout
				? jQuery( '#billing-phone' ).val() || jQuery( '#shipping-phone' ).val() // prettier-ignore
				: jQuery( '#billing_phone' ).val() || jQuery( '#shipping_phone' ).val(); // prettier-ignore

			const atposition = wcf_email.indexOf( '@' );
			const dotposition = wcf_email.lastIndexOf( '.' );

			if ( typeof wcf_phone === 'undefined' || wcf_phone === null ) {
				// If phone number field does not exist on the Checkout form
				wcf_phone = '';
			}

			clearTimeout( timer );

			if (
				! (
					atposition < 1 ||
					dotposition < atposition + 2 ||
					dotposition + 2 >= wcf_email.length
				) ||
				wcf_phone.length >= 1
			) {
				const fieldIds = {
					billing_first_name: 'billing-first_name',
					billing_last_name: 'billing-last_name',
					billing_city: 'billing-city',
					billing_company: 'billing-company',
					billing_country: 'billing-country',
					billing_address_1: 'billing-address_1',
					billing_address_2: 'billing-address_2',
					billing_state: 'billing-state',
					billing_postcode: 'billing-postcode',
					shipping_first_name: 'shipping-first_name',
					shipping_last_name: 'shipping-last_name',
					shipping_company: 'shipping-company',
					shipping_country: 'shipping-country',
					shipping_address_1: 'shipping-address_1',
					shipping_address_2: 'shipping-address_2',
					shipping_city: 'shipping-city',
					shipping_state: 'shipping-state',
					shipping_postcode: 'shipping-postcode',
					gdpr_phone_consent: 'gdpr_phone_consent:checked',
				};

				const fieldMapping = {
					billing_first_name: 'wcf_name',
					billing_last_name: 'wcf_surname',
					billing_city: 'wcf_city',
					billing_country: 'wcf_country',
				};

				const data = {
					action: 'cartflows_save_cart_abandonment_data',
					wcf_email,
					wcf_phone,
					security: wcf_ca_vars._nonce,
					wcf_post_id: wcf_ca_vars._post_id,
				};

				Object.keys( fieldIds ).forEach( ( defaultKey ) => {
					// The consent checkbox's value is always "on", so it is read
					// through :checked on every checkout to send it only when ticked.
					const checkoutFieldId =
						wcf_ca_vars._is_block_based_checkout ||
						'gdpr_phone_consent' === defaultKey
							? fieldIds[ defaultKey ]
							: defaultKey;

					const fieldElement = jQuery( '#' + checkoutFieldId );
					const dataKey = fieldMapping[ defaultKey ]
						? fieldMapping[ defaultKey ]
						: `wcf_${ defaultKey }`;

					data[ dataKey ] = fieldElement.length
						? fieldElement.val()
						: null;
				} );
				// The block order note textarea has no id, so read it directly.
				// Unticking "Add a note" removes it and clears the note.
				if ( wcf_ca_vars._is_block_based_checkout ) {
					const orderNote = $(
						'.wc-block-checkout__add-note textarea'
					);
					data.wcf_order_comments = orderNote.length
						? orderNote.val()
						: '';
				} else {
					const orderNote = $( '#order_comments' );
					data.wcf_order_comments = orderNote.length
						? orderNote.val()
						: null;
				}

				// Check if the checkbox is checked for using the same address for billing
				if (
					$(
						'.wc-block-checkout__use-address-for-billing input[type="checkbox"]'
					).prop( 'checked' )
				) {
					const billingAndShippingFields = [
						[ 'wcf_name', 'wcf_shipping_first_name' ],
						[ 'wcf_surname', 'wcf_shipping_last_name' ],
						[ 'wcf_billing_state', 'wcf_shipping_state' ],
						[ 'wcf_billing_address_1', 'wcf_shipping_address_1' ],
						[ 'wcf_billing_address_2', 'wcf_shipping_address_2' ],
						[ 'wcf_city', 'wcf_shipping_city' ],
						[ 'wcf_country', 'wcf_shipping_country' ],
						[ 'wcf_billing_postcode', 'wcf_shipping_postcode' ],
					];

					billingAndShippingFields.forEach(
						( [ billingField, shippingField ] ) => {
							if ( ! data[ billingField ] ) {
								data[ billingField ] = data[ shippingField ];
							}
						}
					);
				}

				timer = setTimeout( function () {
					if (
						wcf_cart_abandonment._validate_email( data.wcf_email )
					) {
						// Two saves in flight could both insert a row before either is
						// bound to the session, so a change made meanwhile is sent once
						// this save finishes, with the fields as they are then.
						if ( saving ) {
							pendingSave = true;
							return;
						}

						const state =
							wcf_cart_abandonment._getStateFingerprint( data );
						if (
							state === lastSavedState &&
							Date.now() - lastSavedAt < SAVE_REFRESH_MS
						) {
							return;
						}

						saving = true;
						const generation = saveGeneration;
						jQuery
							.ajax( {
								url: wcf_ca_vars.ajaxurl, //Ajaxurl coming from localized script and contains the link to wp-admin/admin-ajax.php file that handles AJAX requests on Wordpress
								type: 'POST',
								data,
								// A stalled request must not hold back the saves after it.
								timeout: 10000,
							} )
							.done( function ( response ) {
								if ( generation !== saveGeneration ) {
									// Made stale by a reset while in flight.
									return;
								}
								// Only a confirmed save counts. Anything else (a failed
								// write, a save the server skipped after an order)
								// leaves the row unknown, so the next save is sent.
								if (
									response &&
									response.success &&
									! (
										response.data && response.data.skipped
									)
								) {
									lastSavedState = state;
									lastSavedAt = Date.now();
								} else {
									wcf_cart_abandonment._resetSavedState();
								}
							} )
							.fail( function () {
								// A timed-out request may still have been saved, so the
								// saved state is unknown and the next save must be sent.
								wcf_cart_abandonment._resetSavedState();
							} )
							.always( function () {
								saving = false;
								if ( optOutAfterSave ) {
									optOutAfterSave = false;
									wcf_cart_abandonment._send_opt_out();
									return;
								}
								if ( pendingSave ) {
									pendingSave = false;
									wcf_cart_abandonment._getCheckoutData();
								}
							} );
					}
				}, 500 );
			} else {
				//console.log("Not a valid e-mail or phone address");
			}
		},
	};

	wcf_cart_abandonment.init();
} )( jQuery );
