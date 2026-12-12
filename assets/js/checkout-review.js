/* Carry references through native review refreshes and Blocks submission. */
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
		let pendingRequests = 0;
		let hadAffectedReview = false;
		let clearSubmission = () => {};
		let takeSubmission = () => null;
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
		const routePath = ( url ) => url?.searchParams.get( 'rest_route' ) ?? url?.pathname ?? '';
		const methodOf = ( request ) => typeof request?.method === 'string' ? request.method.toUpperCase() : 'GET';

		function isCartReview( path, method ) {
			const route = /^\/wc\/store\/v1\/cart(?:\/([a-z-]+))?\/?$/.exec( path );
			return route && ( route[1] ? method === 'POST' && mutations.has( route[1] ) : method === 'GET' );
		}

		function withReviewHeaders( source ) {
			const headers = new Headers( source );
			headers.set( 'X-TradeMatrix-Review', 'blocks' );
			headers.delete( referenceHeader );
			if ( offeredReference ) {
				headers.set( referenceHeader, offeredReference );
			}
			return Object.fromEntries( headers );
		}

		window.wp.apiFetch.use( function ( options, next ) {
			const requestUrl = sameOriginUrl( options.url ?? options.path );
			const path = routePath( requestUrl )
				.replace( /^.*(?=\/wc\/store\/v1\/)/, '' );
			const method = methodOf( options );
			if ( method === 'POST' && requestUrl && options.url === undefined && options.path === '/wc/store/v1/checkout' ) {
				const reference = takeSubmission( options.data );
				if ( reference || options.data?.extensions?.tradematrix ) {
					const extensions = { ...options.data.extensions };
					delete extensions.tradematrix;
					if ( reference ) {
						extensions.tradematrix = { review_quote: reference };
					}
					return next( {
						...options,
						data: { ...options.data, extensions },
					} );
				}
				return next( options );
			}
			const requests = options.data?.requests;
			const isReviewBatch = method === 'POST' && /^\/wc\/store\/v1\/batch\/?$/.test( path ) &&
				Array.isArray( requests ) && requests.length > 0 && requests.every( ( request ) =>
					typeof request?.path === 'string' && isCartReview( request.path.split( '?' )[ 0 ], methodOf( request ) )
				);
			if ( ! isReviewBatch && ! isCartReview( path, method ) ) {
				return next( options );
			}

			pendingRequests++;
			clearSubmission();
			const review = pendingReview.then( async function () {
				let requestOptions;
				if ( isReviewBatch ) {
					// Only the final cart state can offer a review. The outer request carries no intent.
					const last = requests[ requests.length - 1 ];
					requestOptions = {
						...options,
						data: { ...options.data, requests: [ ...requests.slice( 0, -1 ), { ...last, headers: withReviewHeaders( last.headers ) } ] },
					};
				} else {
					requestOptions = { ...options, headers: withReviewHeaders( options.headers ) };
				}
				const result = await next( requestOptions );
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
				if ( isReviewBatch ) {
					const response = body?.responses?.[ requests.length - 1 ];
					body = Number.isInteger( response?.status ) && response.status >= 200 && response.status < 300
						? response.body : null;
				}
				const reference = body?.extensions?.tradematrix?.review_quote;
				offeredReference = isReference( reference ) ? reference : null;
				const exhausted = body?.extensions?.tradematrix?.review_status === 'capacity_exhausted';
				hadAffectedReview ||= offeredReference !== null || exhausted;
				showCapacity( exhausted );
				return result;
			} ).catch( ( error ) => {
				offeredReference = null;
				throw error;
			} ).finally( () => {
				pendingRequests--;
			} );
			// A failed native request cannot prevent later review requests from running.
			pendingReview = review.catch( () => {} );
			return review;
		} );

		const { data, element, i18n, plugins } = window.wp;
		const { blocksCheckout, blocksCheckoutEvents, wcBlocksData, wcTypes } = window.wc ?? {};
		const OrderMeta = blocksCheckout?.ExperimentalOrderMeta;
		const { cartStore, checkoutStore } = wcBlocksData ?? {};
		const validate = blocksCheckoutEvents?.checkoutEvents?.onCheckoutValidation;
		if ( ! OrderMeta || ! cartStore || ! checkoutStore || ! validate || ! wcTypes?.responseTypes?.ERROR ||
			! data?.subscribe || ! element?.useLayoutEffect || ! plugins?.registerPlugin || ! i18n?.__ ) {
			return;
		}

		const { createElement, useLayoutEffect, useRef } = element;
		const { __, sprintf } = i18n;
		const namespace = 'tradematrix';
		let presented = null;
		let published = null;
		let validated = null;
		const setExtensionData = data.dispatch( checkoutStore ).setExtensionData;
		clearSubmission = function () {
			validated = null;
			if ( published !== null ) {
				published = null;
				setExtensionData( namespace, {}, true );
			}
		};

		takeSubmission = function ( payload ) {
			const review = validated;
			validated = null;
			if ( review !== null && review === presented && data.select( checkoutStore ).isProcessing() && matchesLiveReview() &&
				typeof payload?.expected_total === 'string' && payload.expected_total === review.minor ) {
				return review.reference;
			}
			return null;
		};

		function payable( totals ) {
			const { total_price: minor, currency_code: code, currency_minor_unit: precision } = totals ?? {};
			if ( typeof minor !== 'string' || ! /^\d+$/.test( minor ) ||
				typeof code !== 'string' || ! /^[A-Z]{3}$/.test( code ) || ! [ 0, 2, 3 ].includes( precision ) ) {
				return null;
			}
			const padded = minor.padStart( precision + 1, '0' );
			const amount = precision === 0 ? padded : padded.slice( 0, -precision ) + '.' + padded.slice( -precision );
			return code + ' ' + amount;
		}

		function matchesLiveReview() {
			const cart = data.select( cartStore );
			return presented?.node.isConnected && presented.reference === offeredReference &&
				presented.reference === cart.getCartData()?.extensions?.tradematrix?.review_quote &&
				presented.amount === payable( cart.getCartTotals() ) && pendingRequests === 0 &&
				! cart.isCartDataStale() && ! cart.hasPendingItemsOperations() &&
				! cart.isCustomerDataUpdating() && ! cart.isShippingRateBeingSelected() &&
				! cart.isApplyingCoupon() && ! cart.isRemovingCoupon();
		}

		function syncSubmission() {
			if ( ! matchesLiveReview() ) {
				clearSubmission();
				return;
			}
			if ( published !== presented.reference ) {
				published = presented.reference;
				setExtensionData( namespace, { review_quote: published }, true );
			}
		}

		function RenderedReview( { extensions, cart, context } ) {
			const node = useRef( null );
			const reference = extensions?.tradematrix?.review_quote;
			const amount = payable( cart?.cartTotals );
			const ready = context === 'woocommerce/checkout' && isReference( reference ) && amount &&
				! cart.cartIsLoading && ! cart.isLoadingRates && ! cart.hasPendingItemsOperations;

			useLayoutEffect( () => {
				if ( ! ready || ! node.current?.isConnected ) {
					return;
				}
				const review = { reference, amount, minor: cart.cartTotals.total_price, node: node.current };
				presented = review;
				// Native checkout captures extension data before its validation event.
				// Publish only a committed review so that the Place Order action can carry it.
				syncSubmission();
				return () => {
					if ( presented === review ) {
						presented = null;
						clearSubmission();
					}
				};
			}, [ reference, amount, ready ] );

			return ready ? createElement( 'p', { ref: node },
				sprintf( __( 'Reviewed total %s. Place your order to confirm this review.', 'tradematrix' ), amount )
			) : null;
		}

		data.subscribe( syncSubmission, cartStore );
		data.subscribe( () => {
			const checkout = data.select( checkoutStore );
			if ( ! checkout.isBeforeProcessing() && ! checkout.isProcessing() ) {
				validated = null;
			}
		}, checkoutStore );
		validate( () => {
			if ( matchesLiveReview() && published === presented.reference ) {
				validated = presented;
				return true;
			}
			clearSubmission();
			if ( hadAffectedReview ) {
				return {
					type: wcTypes.responseTypes.ERROR,
					errorMessage: __( 'Wait for the checkout review to update, then review the total and place your order again.', 'tradematrix' ),
				};
			}
			return true;
		} );
		plugins.registerPlugin( 'tradematrix-checkout-review', {
			scope: 'woocommerce-checkout',
			render: () => createElement( OrderMeta, null, createElement( RenderedReview ) ),
		} );
	}
} )();
