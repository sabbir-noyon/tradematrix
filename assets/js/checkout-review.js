/* Preserve an offered quote during native checkout review refreshes. */
( function () {
	'use strict';

	const channel = window.tradeMatrixCheckoutReview?.channel;
	const referenceHeader = 'X-TradeMatrix-Review-Reference';
	const isReference = ( value ) => typeof value === 'string' && /^[A-Za-z0-9_-]{43}$/.test( value );

	function sameOriginUrl( target ) {
		if ( typeof target !== 'string' || ! target ) {
			return null;
		}
		try {
			const url = new URL( target, window.location.href );
			return url.origin === window.location.origin ? url : null;
		} catch {
			return null;
		}
	}

	if ( channel === 'classic' && window.jQuery?.ajaxPrefilter ) {
		window.jQuery.ajaxPrefilter( function ( options, originalSettings, xhr ) {
			const url = sameOriginUrl( options.url );
			if ( url?.searchParams.get( 'wc-ajax' ) !== 'update_order_review' ) {
				return;
			}
			const reference = document.querySelector(
				'form.checkout table.woocommerce-checkout-review-order-table input[name="tmx_review_quote"]'
			)?.value;
			if ( isReference( reference ) ) {
				xhr.setRequestHeader( referenceHeader, reference );
			}
		} );
	}

	if ( channel === 'blocks' && window.wp?.apiFetch?.use ) {
		let offeredReference = null;
		let pendingReview = Promise.resolve();
		let capacityNotice = null;
		function showCapacity( exhausted ) {
			if ( ! exhausted ) {
				capacityNotice?.remove();
				capacityNotice = null;
				return;
			}
			const checkout = document.querySelector( '.wp-block-woocommerce-checkout' );
			if ( checkout && ! capacityNotice ) {
				capacityNotice = document.createElement( 'p' );
				capacityNotice.setAttribute( 'role', 'status' );
				capacityNotice.textContent = window.tradeMatrixCheckoutReview.capacityMessage;
				checkout.prepend( capacityNotice );
			}
		}
		const mutations = new Set( [
			'add-item', 'remove-item', 'update-item', 'update-customer',
			'select-shipping-rate', 'apply-coupon', 'remove-coupon',
		] );

		window.wp.apiFetch.use( function ( options, next ) {
			const url = sameOriginUrl( options.url ?? options.path );
			const path = url?.searchParams.get( 'rest_route' ) ?? url?.pathname ?? '';
			const route = /(?:^|\/)wc\/store\/v1\/cart(?:\/([a-z-]+))?\/?$/.exec( path );
			const method = ( options.method ?? 'GET' ).toUpperCase();
			const isReview = route && ( route[1] ? method === 'POST' && mutations.has( route[1] ) : method === 'GET' );
			if ( ! isReview ) {
				return next( options );
			}

			const review = pendingReview.then( async function () {
				const headers = new Headers( options.headers );
				headers.set( 'X-TradeMatrix-Review', 'blocks' );
				headers.delete( referenceHeader );
				if ( offeredReference ) {
					headers.set( referenceHeader, offeredReference );
				}
				const result = await next( { ...options, headers: Object.fromEntries( headers ) } );
				// Woo's native Blocks transport preserves response headers for its nonces.
				// Read a clone so the calling Woo middleware can still consume the body.
				let body = result;
				if ( options.parse === false && typeof result?.clone === 'function' ) {
					try {
						body = await result.clone().json();
					} catch {
						body = null;
					}
				}
				const reference = body?.extensions?.tradematrix?.review_quote;
				offeredReference = isReference( reference ) ? reference : null;
				showCapacity( body?.extensions?.tradematrix?.review_status === 'capacity_exhausted' );
				return result;
			} );
			// A failed native request cannot prevent later review requests from running.
			pendingReview = review.catch( () => {} );
			return review;
		} );
	}
} )();
