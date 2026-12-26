/**
 * Nahnu Video. Settings page behavior.
 * Vanilla JS, no jQuery dependency, enqueued only on our own settings
 * screen. Relies on NahnuVideoAdmin (ajaxUrl + nonces + i18n strings)
 * localized in class-nahnu-video-admin-settings.php.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		initSectionNav();
		initColumnPicker();
		initTestConnection();
		initSyncNow();
		initRefreshAllStats();
		initCopyWebhook();
		initBranding();
		initPlayerChoice();
	} );

	/**
	 * Highlights whichever section's card is currently most in view as
	 * the active link in the sticky sidebar nav, purely a visual aid,
	 * the anchors themselves already work via plain browser navigation
	 * with no JS at all.
	 */
	function initSectionNav() {
		var links = document.querySelectorAll( '.nahnu-settings-nav a' );
		if ( ! links.length || typeof IntersectionObserver === 'undefined' ) {
			return;
		}

		var linksBySlug = {};
		links.forEach( function ( link ) {
			linksBySlug[ link.getAttribute( 'href' ).slice( 1 ) ] = link;
		} );

		var observer = new IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					var link = linksBySlug[ entry.target.id ];
					if ( ! link ) {
						return;
					}
					if ( entry.isIntersecting ) {
						links.forEach( function ( l ) { l.classList.remove( 'is-active' ); } );
						link.classList.add( 'is-active' );
					}
				} );
			},
			{ rootMargin: '-15% 0px -70% 0px' } // Fires once a card's top has crossed roughly the upper fifth of the viewport, and stops counting past its lower third, keeps one section active at a time instead of several overlapping.
		);

		Object.keys( linksBySlug ).forEach( function ( id ) {
			var section = document.getElementById( id );
			if ( section ) {
				observer.observe( section );
			}
		} );
	}

	/**
	 * Keeps the visual "selected" swatch in sync with the underlying
	 * radio input, the radios themselves are invisible (see admin.css),
	 * so this is purely cosmetic state, not the source of truth.
	 */
	function initColumnPicker() {
		document.querySelectorAll( '.nahnu-col-swatch input' ).forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				document.querySelectorAll( '.nahnu-col-swatch' ).forEach( function ( swatch ) {
					swatch.classList.remove( 'is-selected' );
				} );
				input.closest( '.nahnu-col-swatch' ).classList.add( 'is-selected' );
			} );
		} );
	}

	function setResult( el, text, state ) {
		el.textContent = text;
		el.className = 'nahnu-inline-result' + ( state ? ' is-' + state : '' );
	}

	/**
	 * "Test Connection" validates whatever is currently typed in the
	 * Library ID / API Key fields, not necessarily saved yet, against
	 * Bunny's API, and reflects the result in both the inline message
	 * and the page-level status pill.
	 */
	function initTestConnection() {
		var button = document.getElementById( 'nahnu-test-connection' );
		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var result   = document.getElementById( 'nahnu-test-result' );
			var pill     = document.getElementById( 'nahnu-connection-status' );
			var libId    = document.getElementById( 'library_id' ).value;
			var apiKey   = document.getElementById( 'api_key' ).value;

			button.disabled = true;
			setResult( result, NahnuVideoAdmin.i18n.testing, 'busy' );

			var body = new URLSearchParams( {
				action: 'nahnu_video_test_connection',
				nonce: NahnuVideoAdmin.testNonce,
				library_id: libId,
				api_key: apiKey,
			} );

			fetch( NahnuVideoAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString(),
			} )
				.then( function ( res ) { return res.json(); } )
				.then( function ( json ) {
					button.disabled = false;

					if ( json.success ) {
						setResult( result, json.data.message || NahnuVideoAdmin.i18n.connected, 'success' );
						if ( pill ) {
							pill.textContent = NahnuVideoAdmin.i18n.connected;
							pill.className = 'nahnu-status-pill is-connected';
						}
					} else {
						setResult( result, ( json.data && json.data.message ) || NahnuVideoAdmin.i18n.disconnected, 'error' );
						if ( pill ) {
							pill.textContent = NahnuVideoAdmin.i18n.disconnected;
							pill.className = 'nahnu-status-pill is-disconnected';
						}
					}
				} )
				.catch( function () {
					button.disabled = false;
					setResult( result, NahnuVideoAdmin.i18n.disconnected, 'error' );
				} );
		} );
	}

	/**
	 * "Sync Now" fires the same AJAX action the cron job calls under the
	 * hood (see Nahnu_Video_Sync::run_sync()), then updates the "Last
	 * synced" line and result count without a full page reload.
	 */
	function initSyncNow() {
		var button = document.getElementById( 'nahnu-sync-now' );
		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var result = document.getElementById( 'nahnu-sync-result' );
			var lastEl = document.getElementById( 'nahnu-last-synced' );

			button.disabled = true;
			setResult( result, NahnuVideoAdmin.i18n.syncing, 'busy' );

			var body = new URLSearchParams( {
				action: 'nahnu_video_sync_now',
				nonce: NahnuVideoAdmin.syncNonce,
			} );

			fetch( NahnuVideoAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString(),
			} )
				.then( function ( res ) { return res.json(); } )
				.then( function ( json ) {
					button.disabled = false;

					if ( json.success ) {
						var d = json.data;
						setResult(
							result,
							NahnuVideoAdmin.i18n.syncDone + ': ' + d.created + ' new, ' + d.updated + ' updated (' + d.total + ' total)' + ( d.removed ? ', ' + d.removed + ' moved to Trash (deleted in Bunny)' : '' ),
							'success'
						);
						if ( lastEl ) {
							lastEl.textContent = 'Last synced: just now';
						}
					} else {
						setResult( result, ( json.data && json.data.message ) || 'Sync failed', 'error' );
					}
				} )
				.catch( function () {
					button.disabled = false;
					setResult( result, 'Sync failed', 'error' );
				} );
		} );
	}

	/**
	 * "Refresh All Stats Now" fires the same AJAX action the daily
	 * cron calls (Nahnu_Video_Stats::refresh_all_stats()), just
	 * triggered on demand rather than waiting for the schedule.
	 */
	function initRefreshAllStats() {
		var button = document.getElementById( 'nahnu-refresh-all-stats' );
		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var result = document.getElementById( 'nahnu-stats-result' );

			button.disabled = true;
			setResult( result, NahnuVideoAdmin.i18n.refreshing, 'busy' );

			// The server refreshes a small batch per request (so no single
			// request runs for minutes); keep asking until it says 'done'.
			var refreshed = 0;
			var failed = 0;

			var runBatch = function ( afterId ) {
				var body = new URLSearchParams( {
					action: 'nahnu_video_refresh_all_stats',
					nonce: NahnuVideoAdmin.statsNonce,
					after_id: afterId,
				} );

				fetch( NahnuVideoAdmin.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
				} )
					.then( function ( res ) { return res.json(); } )
					.then( function ( json ) {
						if ( ! json.success ) {
							button.disabled = false;
							setResult( result, ( json.data && json.data.message ) || 'Refresh failed', 'error' );
							return;
						}

						var d = json.data;
						refreshed += d.refreshed || 0;
						failed += d.failed || 0;

						if ( ! d.done && d.last_id > afterId ) {
							setResult( result, NahnuVideoAdmin.i18n.refreshing + ' ' + ( refreshed + failed ), 'busy' );
							runBatch( d.last_id );
							return;
						}

						button.disabled = false;
						setResult(
							result,
							NahnuVideoAdmin.i18n.statsDone + ': ' + refreshed + ' refreshed' + ( failed ? ', ' + failed + ' failed' : '' ),
							'success'
						);
					} )
					.catch( function () {
						button.disabled = false;
						setResult( result, 'Refresh failed', 'error' );
					} );
			};

			runBatch( 0 );
		} );
	}

	/**
	 * Copy button next to the Bunny webhook URL.
	 */
	function initCopyWebhook() {
		var copyWebhook = document.getElementById( 'nahnu-copy-webhook' );
		if ( ! copyWebhook ) {
			return;
		}
		copyWebhook.addEventListener( 'click', function () {
			var field  = document.getElementById( 'nahnu-webhook-url' );
			var result = document.getElementById( 'nahnu-webhook-copy-result' );
			if ( ! field ) {
				return;
			}
			var done = function () {
				if ( result ) {
					result.textContent = 'Copied';
					result.className = 'nahnu-inline-result is-success';
				}
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( field.value ).then( done ).catch( function () {
					field.select();
					document.execCommand( 'copy' );
					done();
				} );
			} else {
				field.select();
				document.execCommand( 'copy' );
				done();
			}
		} );
	}

	/**
	 * Player Branding card: the "Set" tick next to each color enables or
	 * disables that color input. A disabled input isn't submitted, so the
	 * saved value becomes empty and the player's default color is used.
	 */
	function initBranding() {
		document.querySelectorAll( '.nahnu-color-enable' ).forEach( function ( box ) {
			box.addEventListener( 'change', function () {
				var input = document.getElementById( box.getAttribute( 'data-target' ) );
				if ( input ) {
					input.disabled = ! box.checked;
				}
			} );
		} );
	}

	/**
	 * Marks the checked player card with .is-checked, for browsers
	 * without CSS :has() support (the CSS handles everything else).
	 */
	function initPlayerChoice() {
		var cards = document.querySelectorAll( '.nahnu-player-choice .nahnu-radio-card' );
		function sync() {
			cards.forEach( function ( card ) {
				var input = card.querySelector( 'input[type="radio"]' );
				card.classList.toggle( 'is-checked', !! ( input && input.checked ) );
			} );
		}
		cards.forEach( function ( card ) {
			var input = card.querySelector( 'input[type="radio"]' );
			if ( input ) {
				input.addEventListener( 'change', sync );
			}
		} );
		sync();
	}
} )();
