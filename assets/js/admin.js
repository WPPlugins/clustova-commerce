/**
 * Clustova Commerce — Admin interactions
 *
 * Tiny vanilla JS for live UI: copy-to-clipboard, card hover lift, etc.
 *
 * @package ClustovaCommerce
 */
( function() {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function() {
		// Password show/hide toggle (Ad Platforms tab).
		document.querySelectorAll( '.cc-pass-toggle' ).forEach( function( btn ) {
			btn.addEventListener( 'click', function() {
				var wrap = btn.closest( '.cc-pass-group' );
				if ( ! wrap ) {
					return;
				}
				var input = wrap.querySelector( 'input' );
				var icon  = btn.querySelector( '.dashicons' );
				if ( ! input || ! icon ) {
					return;
				}
				if ( 'password' === input.type ) {
					input.type = 'text';
					icon.classList.remove( 'dashicons-visibility' );
					icon.classList.add( 'dashicons-hidden' );
				} else {
					input.type = 'password';
					icon.classList.remove( 'dashicons-hidden' );
					icon.classList.add( 'dashicons-visibility' );
				}
			} );
		} );

		// Copy-to-clipboard for code blocks and URLs.
		document.querySelectorAll( '.cc-copy-btn' ).forEach( function( btn ) {
			btn.addEventListener( 'click', function( e ) {
				e.preventDefault();
				var target = document.querySelector( btn.getAttribute( 'data-copy-target' ) );
				var text   = target ? target.textContent || target.value : '';
				if ( ! text ) {
					return;
				}

				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( text.trim() ).then( function() {
						flashCopied( btn );
					} ).catch( function() {
						fallbackCopy( btn, text );
					} );
				} else {
					fallbackCopy( btn, text );
				}
			} );
		} );

		function flashCopied( btn ) {
			btn.classList.add( 'cc-copied' );
			var orig = btn.innerHTML;
			btn.innerHTML = '<span class="dashicons dashicons-yes"></span> Copied!';
			setTimeout( function() {
				btn.classList.remove( 'cc-copied' );
				btn.innerHTML = orig;
			}, 2000 );
		}

		function fallbackCopy( btn, text ) {
			var ta = document.createElement( 'textarea' );
			ta.value   = text.trim();
			ta.style.position = 'fixed';
			ta.style.left     = '-9999px';
			document.body.appendChild( ta );
			ta.select();
			try {
				document.execCommand( 'copy' );
				flashCopied( btn );
			} catch ( e ) {
				/* silent fail */
			}
			document.body.removeChild( ta );
		}

		// Sub-tab navigation (AI Provider Config / Enrichment Actions).
		var subtabs = document.querySelectorAll( '.cc-subtab' );
		if ( subtabs.length > 0 ) {
			function showSubtabPanel( target ) {
				subtabs.forEach( function( btn ) {
					btn.classList.toggle( 'is-active', btn.getAttribute( 'data-target' ) === target );
				} );
				document.querySelectorAll( '.cc-subtab-panel' ).forEach( function( panel ) {
					if ( panel.getAttribute( 'data-subtab' ) === target ) {
						panel.removeAttribute( 'hidden' );
					} else {
						panel.setAttribute( 'hidden', '' );
					}
				} );
			}

			var defaultTarget = 'config';
			if ( window.location.hash === '#ai-actions' ) {
				defaultTarget = 'actions';
			}
			showSubtabPanel( defaultTarget );

			subtabs.forEach( function( btn ) {
				btn.addEventListener( 'click', function() {
					var target = btn.getAttribute( 'data-target' );
					showSubtabPanel( target );
					window.location.hash = target === 'actions' ? 'ai-actions' : '';
				} );
			} );
		}

		// =====================================================================
		// GEO Health — AJAX filtering & pagination (progressive enhancement).
		// The GET form still works without JS; this just avoids full reloads.
		// =====================================================================
		initHealthFilters();

		function initHealthFilters() {
			var cfg     = window.clustovaCommerce;
			var form    = document.querySelector( '.cc-filter-bar' );
			var results = document.getElementById( 'cc-health-results' );

			if ( ! cfg || ! cfg.ajaxUrl || ! cfg.healthNonce || ! form || ! results ) {
				return;
			}

			var debounceTimer = null;
			var inFlight       = null;

			function currentParams( paged ) {
				var params = new URLSearchParams();
				new FormData( form ).forEach( function( value, key ) {
					if ( 'page' === key ) {
						return;
					}
					if ( '' !== String( value ) ) {
						params.append( key, value );
					}
				} );
				if ( paged && paged > 1 ) {
					params.append( 'paged', paged );
				}
				return params;
			}

			function syncUrl( params ) {
				if ( ! window.history || ! window.history.replaceState ) {
					return;
				}
				var url = form.getAttribute( 'action' ) + '?page=clustova-health';
				var qs  = params.toString();
				if ( qs ) {
					url += '&' + qs;
				}
				window.history.replaceState( null, '', url );
			}

			function fetchResults( paged ) {
				var params = currentParams( paged );
				syncUrl( params );

				results.classList.add( 'is-loading' );

				var body = new URLSearchParams( params.toString() );
				body.append( 'action', 'clustova_health_filter' );
				body.append( 'nonce', cfg.healthNonce );

				if ( inFlight && inFlight.abort ) {
					inFlight.abort();
				}
				var controller = ( typeof AbortController !== 'undefined' ) ? new AbortController() : null;
				inFlight = controller;

				fetch( cfg.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
					body: body.toString(),
					signal: controller ? controller.signal : undefined
				} ).then( function( resp ) {
					return resp.json();
				} ).then( function( json ) {
					if ( json && json.success && json.data && typeof json.data.html === 'string' ) {
						results.innerHTML = json.data.html;
					}
					results.classList.remove( 'is-loading' );
					inFlight = null;
				} ).catch( function( err ) {
					results.classList.remove( 'is-loading' );
					inFlight = null;
					// Network/abort errors fall back silently; the GET form remains usable.
					if ( err && 'AbortError' === err.name ) {
						return;
					}
				} );
			}

			// Submit (Apply button / Enter key) — AJAX instead of reload.
			form.addEventListener( 'submit', function( e ) {
				e.preventDefault();
				fetchResults( 1 );
			} );

			// Instant filtering on select changes.
			form.querySelectorAll( 'select' ).forEach( function( sel ) {
				sel.addEventListener( 'change', function() {
					fetchResults( 1 );
				} );
			} );

			// Debounced filtering as the user types in search / price.
			form.querySelectorAll( 'input[type="search"], input[type="number"]' ).forEach( function( input ) {
				input.addEventListener( 'input', function() {
					window.clearTimeout( debounceTimer );
					debounceTimer = window.setTimeout( function() {
						fetchResults( 1 );
					}, 400 );
				} );
			} );

			// Reset link — clear fields, then refetch.
			form.addEventListener( 'click', function( e ) {
				var reset = e.target.closest( '.cc-filter-reset' );
				if ( ! reset ) {
					return;
				}
				e.preventDefault();
				form.querySelectorAll( 'input[type="search"], input[type="number"]' ).forEach( function( i ) {
					i.value = '';
				} );
				form.querySelectorAll( 'select' ).forEach( function( s ) {
					s.value = '';
				} );
				fetchResults( 1 );
			} );

			// Delegated pagination clicks inside the results block.
			results.addEventListener( 'click', function( e ) {
				var link = e.target.closest( '.cc-pagination-links a.page-numbers' );
				if ( ! link ) {
					return;
				}
				e.preventDefault();
				var paged = 1;
				try {
					var url = new URL( link.href, window.location.origin );
					paged   = parseInt( url.searchParams.get( 'paged' ), 10 ) || 1;
				} catch ( err ) {
					paged = 1;
				}
				fetchResults( paged );
				results.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} );
		}
	} );
} )();
