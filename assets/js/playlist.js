/**
 * Nahnu Video, playlist behavior. Only enqueued when a
 * [bunny_playlist]/"Nahnu Video Playlist" is actually on the page, see
 * Nahnu_Video_Render::ensure_playlist_assets().
 *
 * One live iframe exists per playlist, in the main player at the top.
 * Clicking a thumbnail below it swaps that same iframe's src to the
 * clicked video (with autoplay forced on, since the click itself is
 * the user's play action, the same reasoning the hover-preview cards'
 * click-to-reveal iframe already uses) rather than ever creating a
 * second, separate embed. Delegated from document so this also
 * handles a playlist a page builder or block inserts after this
 * script has already run.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		var item = e.target.closest && e.target.closest( '.nahnu-playlist-item' );
		if ( ! item ) {
			return;
		}

		var playlist = item.closest( '.nahnu-video-playlist' );
		if ( ! playlist ) {
			return;
		}

		var localWrap = playlist.querySelector( '.nahnu-playlist-player.nahnu-local-player' );
		if ( localWrap && item.dataset.nahnuPlayer && window.NahnuPlayer ) {
			// Nahnu Player mode: switch the on-page player to the clicked video.
			var opts;
			try {
				opts = JSON.parse( item.dataset.nahnuPlayer );
			} catch ( err ) {
				return;
			}
			window.NahnuPlayer.load( localWrap, opts );
		} else {
			var iframe = playlist.querySelector( '.nahnu-playlist-iframe' );
			var src = item.dataset.iframeSrc;
			if ( ! iframe || ! src ) {
				return;
			}

			// Bunny's own Player.js docs warn that reusing an identical src
			// can cause player state inconsistencies, and recommend
			// appending a unique value per load. Without this, clicking
			// back to a video that's already loaded (A, then B, then A
			// again) sets iframe.src to the exact same string it already
			// has, a no-op in every browser, so nothing would actually
			// reload.
			var separator = src.indexOf( '?' ) === -1 ? '?' : '&';
			iframe.src = src + separator + '_t=' + Date.now();
		}

		playlist.querySelectorAll( '.nahnu-playlist-item' ).forEach( function ( el ) {
			el.classList.toggle( 'is-active', el === item );
		} );

		var nowPlaying = playlist.querySelector( '.nahnu-playlist-now-playing' );
		if ( nowPlaying && item.dataset.title ) {
			nowPlaying.textContent = item.dataset.title;
		}

		// Scroll the main player into view, mainly for mobile where the
		// grid can sit well below the fold, picking a video further
		// down shouldn't leave the visitor staring at the thumbnail
		// grid while it actually starts playing above the viewport.
		var player = playlist.querySelector( '.nahnu-playlist-player' );
		if ( player && 'scrollIntoView' in player ) {
			player.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	} );
} )();
