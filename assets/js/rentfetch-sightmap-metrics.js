/* global window, document, MutationObserver, URL */
(function () {
	'use strict';

	if ( window.rentfetchSightMapMetrics ) {
		return;
	}

	var sdkUrl = 'https://sightmap.com/embed/api.js';
	var sdkPromise;
	var nextId = 0;
	var frames = new WeakMap();
	var lazyAttributes = [ 'data-src', 'data-lazy-src' ];
	var events = [
		'metrics.unitMatches.impression',
		'metrics.unitMatches.change',
		'metrics.unitList.impression',
		'metrics.unitList.change',
		'metrics.filters.change',
		'metrics.unitList.unit.click',
		'metrics.unitMap.unit.click',
		'metrics.unitDetails.outbound.click',
		'metrics.unitDetails.apply.click',
		'metrics.unitDetails.calculate.click',
		'metrics.calculator.impression',
		'metrics.calculator.expense.click',
		'metrics.calculator.apply.click'
	];
	var api = window.rentfetchSightMapMetrics = {
		sdk: 'idle',
		lastEvent: null,
		refresh: function () { scan( document ); },
		setConsent: function ( allowed ) {
			window.rentfetchSightMapMetricsConsent = allowed === true;
			scan( document );
		}
	};

	function mapUrl( value ) {
		try {
			var url = new URL( value, window.location.href );
			return url.protocol === 'https:' && url.hostname === 'sightmap.com' && ! url.port &&
				/^\/embed\/[a-z0-9-]+\/?$/i.test( url.pathname ) ? url : null;
		} catch ( error ) {
			return null;
		}
	}

	function permitted( url ) {
		return window.rentfetchSightMapMetricsConsent !== false &&
			window.navigator.globalPrivacyControl !== true &&
			window.navigator.doNotTrack !== '1' &&
			! url.searchParams.has( 'disable_tracking' );
	}

	function enableApi( url ) {
		url.searchParams.set( 'enable_api', '1' );
		url.searchParams.set( 'origin', window.location.origin );
		return url.href;
	}

	function loadSdk() {
		if ( window.SightMap && typeof window.SightMap.Embed === 'function' ) {
			api.sdk = 'ready';
			return Promise.resolve();
		}
		if ( sdkPromise ) {
			return sdkPromise;
		}
		api.sdk = 'loading';
		sdkPromise = new Promise(function ( resolve, reject ) {
			var script = Array.prototype.find.call( document.scripts, function ( candidate ) {
				return candidate.src === sdkUrl;
			} );
			var owned = ! script;
			if ( owned ) {
				script = document.createElement( 'script' );
				script.src = sdkUrl;
				script.async = true;
			}
			var timeout = window.setTimeout( failed, 10000 );
			function cleanup() {
				window.clearTimeout( timeout );
				script.removeEventListener( 'load', loaded );
				script.removeEventListener( 'error', failed );
			}
			function failed() {
				cleanup();
				api.sdk = 'failed';
				if ( owned ) {
					script.remove();
				}
				reject( new Error( 'SightMap SDK unavailable' ) );
			}
			function loaded() {
				if ( ! window.SightMap || typeof window.SightMap.Embed !== 'function' ) {
					failed();
					return;
				}
				cleanup();
				api.sdk = 'ready';
				resolve();
			}
			script.addEventListener( 'load', loaded );
			script.addEventListener( 'error', failed );
			if ( owned ) {
				( document.head || document.documentElement ).appendChild( script );
			}
		});
		// A failed load stays failed for this page; DOM mutations must not cause retry loops.
		return sdkPromise;
	}

	function uniqueId( frame ) {
		var duplicate = frame.id && Array.prototype.some.call( document.querySelectorAll( '[id]' ), function ( node ) {
			return node !== frame && node.id === frame.id;
		} );
		if ( frame.id && ! duplicate ) {
			return;
		}
		var id;
		do {
			id = 'rentfetch-sightmap-' + ( ++nextId );
		} while ( document.getElementById( id ) );
		frame.id = id;
	}

	function parameters( frame, url, metric, payload ) {
		// SDK versions can supply the event envelope or its data directly.
		var data = payload && typeof payload.data === 'object' && payload.data !== null ? payload.data : ( payload || {} );
		var unit = data.unit || {};
		var plan = unit.floorPlan || {};
		var params = {
			sightmap_id: url.pathname.split( '/' )[2],
			sightmap_event: metric,
			iframe_id: frame.id,
			unit_id: unit.id,
			unit_number: unit.unitNumber,
			floorplan_id: plan.id,
			floorplan_name: plan.name,
			bedrooms: plan.bedroomCount,
			bathrooms: plan.bathroomCount,
			unit_price: unit.price,
			cta_label: data.label || data.applyLabel,
			lease_term: data.leaseTerm
		};
		if ( Array.isArray( data.units ) ) {
			params.unit_count = data.units.length;
		}
		if ( Array.isArray( data.filters ) ) {
			var changed = data.filters.filter(function ( filter ) {
				return JSON.stringify( filter.selectedOptions ) !== JSON.stringify( filter.previousSelectedOptions );
			});
			params.filter_name = changed.map(function ( filter ) { return filter.label || filter.name; }).join( ', ' );
			params.filter_value = changed.map(function ( filter ) {
				return ( filter.selectedOptions || [] ).map(function ( option ) { return option.label; }).join( ', ' );
			}).join( '; ' );
		}
		[ 'property_id', 'property_name' ].forEach(function ( key ) {
			var attribute = 'data-rentfetch-' + key.replace( /_/g, '-' );
			var context = frame.closest( '[' + attribute + ']' );
			if ( context ) {
				params[ key ] = context.getAttribute( attribute );
			}
		});
		Object.keys( params ).forEach(function ( key ) {
			var value = params[ key ];
			if ( typeof value === 'string' && value ) {
				params[ key ] = value.slice( 0, 100 );
			} else if ( typeof value !== 'number' || ! Number.isFinite( value ) ) {
				delete params[ key ];
			}
		});
		// Never forward whole inventory payloads or application URLs/query strings.
		return params;
	}

	function forward( frame, metric, payload ) {
		var url = mapUrl( frame.getAttribute( 'src' ) );
		if ( ! frame.isConnected || ! url || ! permitted( url ) ) {
			return;
		}
		// Retain Engrain's event structure, replacing its namespace and GA4-incompatible periods.
		var eventName = 'sightmap_' + metric.replace( /^metrics\./, '' ).replace( /\./g, '_' );
		var params = parameters( frame, url, metric, payload );
		var method;
		if ( typeof window.gtag === 'function' ) {
			window.gtag( 'event', eventName, params );
			method = 'gtag';
		} else {
			window.dataLayer = window.dataLayer || [];
			if ( ! Array.isArray( window.dataLayer ) ) {
				return;
			}
			window.dataLayer.push( Object.assign( { event: eventName }, params ) );
			method = 'dataLayer';
		}
		api.lastEvent = { event: eventName, parameters: params, method: method };
		if ( window.rentfetchSightMapSettings && window.rentfetchSightMapSettings.debug ) {
			window.console.debug( 'Rent Fetch SightMap:', api.lastEvent );
		}
	}

	function discover( frame ) {
		var url = mapUrl( frame.getAttribute( 'src' ) );
		var deferred = lazyAttributes.some(function ( attribute ) {
			var lazyUrl = mapUrl( frame.getAttribute( attribute ) );
			return lazyUrl && permitted( lazyUrl );
		});
		if ( ! frame.isConnected || ( ! deferred && ( ! url || ! permitted( url ) ) ) ) {
			return;
		}
		uniqueId( frame );
		var state = frames.get( frame );
		if ( ! state ) {
			state = {};
			frames.set( frame, state );
		}
		if ( state.pending ) {
			return;
		}
		state.pending = true;
		loadSdk().then(function () {
			if ( ! frame.isConnected ) {
				return;
			}
			// Prepare lazy URLs only after the SDK is ready, without setting src or loading the map.
			lazyAttributes.forEach(function ( attribute ) {
				var value = frame.getAttribute( attribute );
				var lazyUrl = mapUrl( value );
				if ( lazyUrl && permitted( lazyUrl ) ) {
					var enabled = enableApi( lazyUrl );
					if ( enabled !== value ) {
						frame.setAttribute( attribute, enabled );
					}
				}
			});
			var current = mapUrl( frame.getAttribute( 'src' ) );
			if ( ! current || ! permitted( current ) ) {
				return;
			}
			var source = enableApi( current );
			if ( source !== frame.getAttribute( 'src' ) ) {
				// Existing maps may reload once to enable the API. Subsequent scans are idempotent.
				frame.setAttribute( 'src', source );
			}
			if ( ! state.embed ) {
				state.embed = new window.SightMap.Embed( frame );
				events.forEach(function ( metric ) {
					state.embed.on( metric, function ( payload ) {
						try {
							forward( frame, metric, payload );
						} catch ( error ) {
							// A broken analytics tag must not interrupt other SDK event handlers.
						}
					} );
				});
			}
		}).catch(function () {
			// Analytics failure must never interfere with the map or leasing flow.
		}).then(function () { state.pending = false; });
	}

	function scan( node ) {
		if ( node.nodeType !== 1 && node.nodeType !== 9 ) {
			return;
		}
		if ( node.nodeName === 'IFRAME' ) {
			discover( node );
		} else {
			Array.prototype.forEach.call( node.querySelectorAll( 'iframe' ), discover );
		}
	}

	if ( typeof MutationObserver === 'function' && document.documentElement ) {
		new MutationObserver(function ( records ) {
			records.forEach(function ( record ) {
				if ( record.type === 'attributes' ) {
					scan( record.target );
				} else {
					Array.prototype.forEach.call( record.addedNodes, scan );
				}
			});
		}).observe( document.documentElement, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'src', 'data-src', 'data-lazy-src' ]
		});
	}
	scan( document );
})();
