// Example usage:
// <CouponSearchField
//   title="..."
//   description="..."
//   name="manual_coupon_id"
//   value={value}
//   handleChange={handleChange}
// />
// Single select: value is the selected coupon ID (or empty).
// Only coupons that can still be used are returned by the server. A saved coupon that comes back
// missing from a successful lookup is shown as unavailable; a failed request is not.

import FieldWrapper from '@Components/common/FieldWrapper';
import { Badge, SearchBox } from '@bsf/force-ui';
import { CheckIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	useFieldA11y,
	useLiveAnnouncement,
	FieldError,
} from '@Components/common/fieldA11y';

const { ajax_url: ajaxUrl, search_coupons_nonce: searchCouponsNonce } =
	window.cart_abandonment_admin || {};

const SEARCH_DEBOUNCE_MS = 300;

const requestCoupons = async ( params ) => {
	const formData = new FormData();
	formData.append( 'action', 'wcar_search_coupons' );
	formData.append( 'security', searchCouponsNonce || '' );
	Object.entries( params ).forEach( ( [ key, val ] ) =>
		formData.append( key, val )
	);

	const response = await fetch( ajaxUrl, {
		method: 'POST',
		body: formData,
	} );
	const result = await response.json();

	// Throw on a failed request (e.g. an expired nonce), so it isn't mistaken for "no coupons".
	if ( ! result.success ) {
		throw new Error( result.data?.message || 'Coupon request failed' );
	}

	return result.data.map( ( item ) => ( {
		id: String( item.value ),
		code: item.label,
		desc: item.desc || '',
	} ) );
};

const getCouponLabel = ( coupon ) =>
	coupon.desc ? `${ coupon.code } · ${ coupon.desc }` : coupon.code;

const CouponSearchField = ( {
	title,
	description,
	name,
	value,
	placeholder,
	handleChange,
	error,
	disableStyle = false,
} ) => {
	const inputRef = useRef( null );
	const [ selectedCoupon, setSelectedCoupon ] = useState( null );
	// True when the saved coupon can no longer be used (see get_selectable_coupon() in PHP).
	const [ isUnavailable, setIsUnavailable ] = useState( false );
	// True when the saved coupon couldn't be loaded (e.g. an expired nonce), so the empty field isn't misread.
	const [ loadFailed, setLoadFailed ] = useState( false );
	// True when the last search request failed, so it isn't shown as "No coupons found".
	const [ searchFailed, setSearchFailed ] = useState( false );
	const [ searchTerm, setSearchTerm ] = useState( '' );
	const [ coupons, setCoupons ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const [ open, setOpen ] = useState( false );
	const [ status, setStatus ] = useLiveAnnouncement();

	const selectedId = parseInt( value, 10 ) > 0 ? String( value ) : '';

	let fieldMessage = error || '';
	if ( ! fieldMessage && isUnavailable ) {
		fieldMessage = __(
			'The selected coupon can no longer be used (deleted, unpublished, expired, used up, or a newer coupon has the same code), so no code will be sent. Select another coupon.',
			'woo-cart-abandonment-recovery'
		);
	} else if ( ! fieldMessage && loadFailed ) {
		fieldMessage = __(
			'The selected coupon could not be loaded. Reload the page to see it.',
			'woo-cart-abandonment-recovery'
		);
	}

	const a11y = useFieldA11y( { description, error: fieldMessage } );
	const listboxId = `${ a11y.id }-listbox`;

	// Load the saved coupon so its code shows after a reload.
	useEffect( () => {
		setIsUnavailable( false );
		setLoadFailed( false );
		if ( ! selectedId ) {
			setSelectedCoupon( null );
			return;
		}
		if ( selectedCoupon?.id === selectedId ) {
			return;
		}

		let ignore = false;
		requestCoupons( { coupon_ids: selectedId } )
			.then( ( result ) => {
				if ( ignore ) {
					return;
				}
				setSelectedCoupon( result[ 0 ] || null );
				setIsUnavailable( ! result.length );
			} )
			.catch( ( err ) => {
				console.error( 'Error loading coupon:', err );
				if ( ! ignore ) {
					setLoadFailed( true );
				}
			} );

		return () => {
			ignore = true;
		};
	}, [ selectedId ] );

	useEffect( () => {
		setSearchFailed( false );
		if ( ! searchTerm.trim() ) {
			setCoupons( [] );
			setLoading( false );
			return;
		}

		// Debounced, and a response for an older term is ignored so it can't replace newer results.
		let ignore = false;
		setLoading( true );
		const timer = setTimeout( () => {
			requestCoupons( { term: searchTerm } )
				.then( ( result ) => {
					if ( ignore ) {
						return;
					}
					setCoupons( result );
					setStatus(
						result.length
							? sprintf(
								/* translators: %d: number of coupons found. */
								_n(
									'%d coupon found',
									'%d coupons found',
									result.length,
									'woo-cart-abandonment-recovery'
								),
								result.length
							)
							: __(
								'No coupons found',
								'woo-cart-abandonment-recovery'
							)
					);
				} )
				.catch( ( err ) => {
					console.error( 'Error searching coupons:', err );
					if ( ! ignore ) {
						setCoupons( [] );
						setSearchFailed( true );
						setStatus( getSearchFailedMessage() );
					}
				} )
				.finally( () => ! ignore && setLoading( false ) );
		}, SEARCH_DEBOUNCE_MS );

		return () => {
			ignore = true;
			clearTimeout( timer );
		};
	}, [ searchTerm ] );

	const selectCoupon = ( coupon ) => {
		setSelectedCoupon( coupon );
		setIsUnavailable( false );
		setLoadFailed( false );
		setSearchTerm( '' );
		setOpen( false );
		setStatus(
			sprintf(
				/* translators: %s: coupon code. */
				__( 'Coupon %s selected', 'woo-cart-abandonment-recovery' ),
				coupon.code
			)
		);
		handleChange?.( name, coupon.id );
	};

	const clearCoupon = () => {
		setSelectedCoupon( null );
		setStatus( __( 'Coupon removed', 'woo-cart-abandonment-recovery' ) );
		handleChange?.( name, '' );
		// The remove button unmounts with the badge, so keep focus on the field (after React commits).
		setTimeout( () => inputRef.current?.focus(), 0 );
	};

	const afterControl = ( selectedCoupon || fieldMessage ) && (
		<>
			{ selectedCoupon && (
				<div className="flex flex-wrap gap-2 p-1 -mx-1 -mb-1">
					<Badge
						closable
						onClose={ clearCoupon }
						label={ getCouponLabel( selectedCoupon ) }
						size="md"
						type="pill"
						variant="neutral"
						className="[&_[role=button]]:-m-1.5 [&_[role=button]]:p-1.5 [@media(pointer:coarse)]:[&_[role=button]]:-m-2.5 [@media(pointer:coarse)]:[&_[role=button]]:p-2.5"
					/>
				</div>
			) }
			<FieldError id={ a11y.errorId }>{ fieldMessage }</FieldError>
		</>
	);

	return (
		<FieldWrapper
			type="block"
			title={ title }
			description={ description }
			fieldId={ a11y.id }
			name={ name }
			afterControl={ afterControl || null }
			disableStyle={ disableStyle }
		>
			<SearchBox
				variant="secondary"
				loading={ loading }
				setOpen={ setOpen }
				open={ open }
				size="md"
			>
				<SearchBox.Input
					ref={ inputRef }
					id={ a11y.id }
					name={ name }
					role="combobox"
					aria-autocomplete="list"
					aria-expanded={ open }
					// The list is only rendered while open, so only point at it then.
					aria-controls={ open ? listboxId : undefined }
					placeholder={
						placeholder ||
						__( 'Search coupons…', 'woo-cart-abandonment-recovery' )
					}
					aria-describedby={ a11y.controlProps[ 'aria-describedby' ] }
					aria-invalid={ a11y.controlProps[ 'aria-invalid' ] }
					className="w-full box-border [&_span]:hidden"
					onChange={ ( val ) =>
						setSearchTerm( val && val.target ? val.target.value : val )
					}
					value={ searchTerm }
				/>
				<SearchBox.Portal id={ `wcar-${ name }` }>
					<SearchBox.Content
						className="z-10"
						id={ listboxId }
						role="listbox"
						aria-label={ title }
					>
						<SearchBox.List>
							{ coupons.length ? (
								coupons.map( ( coupon ) => {
									const isSelected = coupon.id === selectedId;
									return (
										<SearchBox.Item
											key={ coupon.id }
											className={
												isSelected
													? 'opacity-70 cursor-not-allowed'
													: undefined
											}
											onClick={ () => {
												if ( ! isSelected ) {
													selectCoupon( coupon );
												}
											} }
										>
											{ getCouponLabel( coupon ) }
											{ isSelected && (
												<>
													<CheckIcon
														className="ml-auto h-4 w-4 shrink-0"
														aria-hidden="true"
													/>
													<span className="sr-only">
														{ __(
															'(selected)',
															'woo-cart-abandonment-recovery'
														) }
													</span>
												</>
											) }
										</SearchBox.Item>
									);
								} )
							) : (
								<SearchBox.Empty>
									{ emptyMessage( searchTerm, searchFailed ) }
								</SearchBox.Empty>
							) }
						</SearchBox.List>
					</SearchBox.Content>
				</SearchBox.Portal>
			</SearchBox>
			<p className="sr-only" role="status">
				{ status }
			</p>
		</FieldWrapper>
	);
};

const getSearchFailedMessage = () =>
	__(
		'Coupons could not be searched. Reload the page and try again.',
		'woo-cart-abandonment-recovery'
	);

const emptyMessage = ( searchTerm, searchFailed ) => {
	if ( searchFailed ) {
		return getSearchFailedMessage();
	}
	return ! searchTerm.trim()
		? __( 'Type to search coupons', 'woo-cart-abandonment-recovery' )
		: __( 'No coupons found', 'woo-cart-abandonment-recovery' );
};

export default CouponSearchField;
