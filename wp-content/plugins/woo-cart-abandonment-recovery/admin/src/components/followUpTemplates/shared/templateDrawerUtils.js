import { useCallback, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useLiveAnnouncement } from '@Components/common/fieldA11y';

const isEmptyStringOrArray = ( val ) =>
	( typeof val === 'string' && val.trim() === '' ) ||
	( Array.isArray( val ) && val.length === 0 );

// Fields that put a full-width control (a text box, a select, or a box and its button) under
// its title. The wrapper spaces a title and its control 20px apart from the lg breakpoint up,
// which suits a control beside the title but is a wide gap above one underneath it.
const STACKED_INPUT_TYPES = [
	'text',
	'subject_field',
	'email',
	'textarea',
	'textarea_dropdown',
	'test_email',
	'test_message',
	'product-search',
	'coupon-search',
	'dynamic-select',
	'multi-select',
];

/**
 * Extra classes for a field's card in a template drawer.
 *
 * Field titles are 14px medium here, a step down from the settings pages, to suit the narrower
 * panel.
 *
 * @param {string} type Field type from the field definition.
 * @return {string} Classes to add to the card.
 */
export const getFieldCardClass = ( type ) =>
	[
		'[&_label]:text-sm [&_label_*]:text-sm [&_label]:font-medium',
		STACKED_INPUT_TYPES.includes( type ) && 'lg:[&>div>div]:gap-2',
	]
		.filter( Boolean )
		.join( ' ' );

/**
 * A field definition as the template drawers show it.
 *
 * The definitions come from PHP (and, for SMS and WhatsApp, from the Pro plugin), so the small
 * copy fixes that only suit the drawers are applied here instead.
 *
 * @param {string} field Field key.
 * @param {Object} data  Field definition.
 * @return {Object} The definition, with a placeholder or help text added where one was missing.
 */
export const getDrawerFieldData = ( field, data ) => {
	// Placeholders follow the subject's wording: "Enter the …".
	if ( field === 'template_name' && ! data.placeholder ) {
		return {
			...data,
			placeholder: __(
				'Enter the template name',
				'woo-cart-abandonment-recovery'
			),
		};
	}

	if ( field === 'admin_email_copy_address' && ! data.placeholder ) {
		return {
			...data,
			placeholder: __(
				'Enter the email address',
				'woo-cart-abandonment-recovery'
			),
		};
	}

	// The subject's one-line instruction reads better inside the box than above it.
	if ( field === 'email_subject' && ! data.placeholder ) {
		return {
			...data,
			desc: '',
			placeholder: data.desc
				? data.desc.replace( /\.$/, '' )
				: __(
					'Enter the email subject',
					'woo-cart-abandonment-recovery'
				),
		};
	}

	// The only field in its row with neither help text nor a one-line control to line up with.
	if ( field === 'coupon_expiry' && ! data.desc ) {
		return {
			...data,
			desc: __(
				'How long the coupon stays valid after it is created.',
				'woo-cart-abandonment-recovery'
			),
		};
	}

	return data;
};

/**
 * Shorten a template name for the drawer title.
 *
 * @param {string} text      Text to shorten.
 * @param {number} maxLength Longest length kept before the ellipsis.
 * @return {string} The text, cut with an ellipsis when it is longer than `maxLength`.
 */
export const truncateText = ( text, maxLength = 60 ) =>
	text.length > maxLength ? text.slice( 0, maxLength ) + '...' : text;

/**
 * Whether the form differs from what was last loaded or saved.
 *
 * @param {Object} current Current form state.
 * @param {Object} saved   State it started from, or was last saved as.
 * @return {boolean} True when there are unsaved changes.
 */
export const isFormDirty = ( current, saved ) =>
	JSON.stringify( current ) !== JSON.stringify( saved );

/**
 * Validation message for a template's rule engine, or null when it is off or complete.
 *
 * @param {string|boolean} enabled Value of the enable toggle.
 * @param {Array|string}   rules   Rule groups, or their JSON.
 * @return {string|null} Message to show, or null when valid.
 */
export const getRuleEngineError = ( enabled, rules ) => {
	if ( ! enabled || enabled === '0' ) {
		return null;
	}

	let groups = rules || [];
	if ( typeof groups === 'string' ) {
		try {
			groups = JSON.parse( groups );
		} catch ( e ) {
			return __(
				'Invalid JSON in rule engine',
				'woo-cart-abandonment-recovery'
			);
		}
	}

	const hasIncompleteRule = groups.some(
		( group ) =>
			group.rules &&
			group.rules.some(
				( rule ) =>
					isEmptyStringOrArray( rule.condition ) ||
					isEmptyStringOrArray( rule.value ) ||
					isEmptyStringOrArray( rule.operator )
			)
	);

	if ( groups.length === 0 || hasIncompleteRule ) {
		return __(
			'Missing fields in rule: condition, operator, or value.',
			'woo-cart-abandonment-recovery'
		);
	}

	return null;
};

/**
 * Move focus to the first field that failed validation, so a keyboard or screen reader user
 * lands on the problem instead of staying on the Save button.
 *
 * @param {Object} errors Validation messages keyed by field name.
 */
export const focusFirstInvalid = ( errors ) => {
	const panel = document.querySelector( '[role="dialog"][aria-modal="true"]' );
	if ( ! panel ) {
		return;
	}

	for ( const key of Object.keys( errors ) ) {
		if ( key === 'email_body' && window.tinymce?.get( key ) ) {
			window.tinymce.get( key ).focus();
			return;
		}

		const control = panel.querySelector( `[name="${ key }"]` );
		if ( control && control.type !== 'hidden' ) {
			control.focus();
			return;
		}
	}
};

const isToggleOn = ( value ) => !! value && value !== '0';

// "Create Coupon Code" and "Use Manual Coupon" are alternatives: turning one on turns the other off.
const EXCLUSIVE_COUPON_TOGGLES = {
	override_global_coupon: 'use_manual_coupon',
	use_manual_coupon: 'override_global_coupon',
};

/**
 * Next form state after a field change, keeping the two coupon toggles mutually exclusive.
 *
 * @param {Object} prev  Current form state.
 * @param {string} name  Changed field.
 * @param {*}      value New value.
 * @return {Object} Next form state.
 */
export const applyFieldChange = ( prev, name, value ) => {
	const next = { ...prev, [ name ]: value };
	const other = EXCLUSIVE_COUPON_TOGGLES[ name ];

	if ( other && isToggleOn( value ) ) {
		next[ other ] = false;
	}

	return next;
};

/**
 * Screen-reader message for when turning on one coupon option turns the other off.
 *
 * @param {Object} prev  Form state before the change.
 * @param {string} name  Changed field.
 * @param {*}      value New value.
 * @return {string} Message, or an empty string when nothing else changed.
 */
export const getCouponSwitchAnnouncement = ( prev, name, value ) => {
	const other = EXCLUSIVE_COUPON_TOGGLES[ name ];
	if ( ! other || ! isToggleOn( value ) || ! isToggleOn( prev[ other ] ) ) {
		return '';
	}

	return 'override_global_coupon' === other
		? __(
			'Create Coupon Code turned off. Only one coupon option can be on.',
			'woo-cart-abandonment-recovery'
		)
		: __(
			'Use Manual Coupon turned off. Only one coupon option can be on.',
			'woo-cart-abandonment-recovery'
		);
};

/**
 * Form state for a template drawer, with the coupon toggle rules applied on every change.
 *
 * Each change is applied to the latest state (kept in a ref, as the drawer only changes the
 * form through changeField), so two changes in one batch each see the one before, and the
 * screen-reader message describes what actually changed.
 *
 * @param {Object|Function} initialState Initial form state, or a function returning it.
 * @return {Object} { formState, changeField( name, value ), couponAnnouncement }.
 */
export const useTemplateFormState = ( initialState ) => {
	const [ formState, setFormState ] = useState( initialState );
	const latestState = useRef( formState );
	const [ couponAnnouncement, announce ] = useLiveAnnouncement();

	const changeField = useCallback(
		( name, value ) => {
			const prev = latestState.current;
			const couponSwitch = getCouponSwitchAnnouncement( prev, name, value );

			latestState.current = applyFieldChange( prev, name, value );
			setFormState( latestState.current );

			if ( couponSwitch ) {
				announce( couponSwitch );
			}
		},
		[ announce ]
	);

	return { formState, changeField, couponAnnouncement };
};

/**
 * Errors after a field change: clears the changed field's error, and the manual coupon's
 * error once the manual coupon is turned off (directly, or by turning on "Create Coupon Code").
 *
 * @param {Object} errors Current validation messages keyed by field name.
 * @param {string} name   Changed field.
 * @param {*}      value  New value.
 * @return {Object} Same object when nothing changed, otherwise the updated errors.
 */
export const clearFieldErrors = ( errors, name, value ) => {
	const keys = [ name ];
	const manualCouponOff =
		( name === 'use_manual_coupon' && ! isToggleOn( value ) ) ||
		( name === 'override_global_coupon' && isToggleOn( value ) );
	if ( manualCouponOff ) {
		keys.push( 'manual_coupon_id' );
	}

	if ( ! keys.some( ( key ) => errors[ key ] ) ) {
		return errors;
	}

	const next = { ...errors };
	keys.forEach( ( key ) => {
		next[ key ] = null;
	} );
	return next;
};

/**
 * Validation message for the manual coupon, or null when it is off or a coupon is selected.
 *
 * @param {Object} formState Form state.
 * @return {string|null} Message to show, or null when valid.
 */
export const getManualCouponError = ( formState ) => {
	if (
		! isToggleOn( formState.use_manual_coupon ) ||
		parseInt( formState.manual_coupon_id, 10 ) > 0
	) {
		return null;
	}

	return __(
		'Select a coupon to use as the manual coupon.',
		'woo-cart-abandonment-recovery'
	);
};

/**
 * Add the manual coupon fields to a template save request.
 *
 * @param {FormData} formData  Request body.
 * @param {Object}   formState Form state.
 */
export const appendManualCouponFields = ( formData, formState ) => {
	formData.append(
		'wcf_use_manual_coupon',
		isToggleOn( formState.use_manual_coupon ) ? '1' : ''
	);
	formData.append( 'wcf_manual_coupon_id', formState.manual_coupon_id || '' );
};

/**
 * Field error from a rejected save, when the server names the field (e.g. the manual coupon).
 *
 * @param {Object} response Save response.
 * @return {Object|null} `{ field: message }`, or null when the error isn't tied to a field.
 */
export const getServerFieldErrors = ( response ) => {
	const field = response?.data?.field;
	const message = response?.data?.message;

	return field && message ? { [ field ]: message } : null;
};
