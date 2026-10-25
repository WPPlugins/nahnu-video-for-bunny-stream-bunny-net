/**
 * Nahnu Video, front-end hover preview (Settings → Hover Preview,
 * off by default). Only enqueued when that setting is on, see
 * Nahnu_Video_Render::ensure_assets().
 *
 * Same play()/pause()-on-hover technique the reference plugin's own
 * video-hero cards use, a real <video> needs an explicit call, it
 * doesn't loop on its own the way an animated image would. The one
 * addition this needs that a plain link card doesn't: since there's
 * no separate page to navigate to, a click here swaps the thumbnail/
 * preview/play-button card for the real iframe in place. The preview
 * clip and the live iframe are never both present at once, matching
 * the reference plugin, where the preview always sits on a static
 * image and the real player only exists on whatever you actually
 * clicked through to.
 *
 * mouseenter/mouseleave don't bubble, so delegating them from a single
 * document-level listener requires the capture phase (the `true`
 * third argument below).
 */
( function () {
	'use strict';

	function getPreviewVideo( wrap ) {
		return wrap.querySelector( '.nahnu-video-hover-preview' );
	}

	document.addEventListener( 'mouseenter', function ( e ) {
		var wrap = e.target.closest && e.target.closest( '.nahnu-video-wrap.has-hover-preview' );
		if ( ! wrap ) {
			return;
		}
		var video = getPreviewVideo( wrap );
		if ( ! video ) {
			return;
		}
		var playPromise = video.play();
		if ( playPromise && typeof playPromise.catch === 'function' ) {
			// Ignored, a browser blocking autoplay here just means the
			// static thumbnail stays visible instead, not a real error.
			playPromise.catch( function () {} );
		}
	}, true );

	document.addEventListener( 'mouseleave', function ( e ) {
		var wrap = e.target.closest && e.target.closest( '.nahnu-video-wrap.has-hover-preview' );
		if ( ! wrap ) {
			return;
		}
		var video = getPreviewVideo( wrap );
		if ( ! video ) {
			return;
		}
		video.pause();
		video.currentTime = 0;
	}, true );

	// Click anywhere on the card (including the play button) swaps it
	// for the real iframe. Click bubbles normally, so one delegated
	// listener on document covers every card without a capture phase.
	document.addEventListener( 'click', function ( e ) {
		var wrap = e.target.closest && e.target.closest( '.nahnu-video-wrap.has-hover-preview' );
		if ( ! wrap ) {
			return;
		}

		// Nahnu Player mode: the card becomes the on-page player instead
		// of an iframe. The click is the play action, so autoplay is on.
		if ( wrap.dataset.nahnuPlayer && window.NahnuPlayer ) {
			wrap.querySelectorAll( '.nahnu-video-hover-cover, .nahnu-video-hover-preview, .nahnu-video-hover-play' ).forEach( function ( el ) {
				el.remove();
			} );
			wrap.classList.remove( 'has-hover-preview' );
			wrap.classList.remove( 'nahnu-local-player-card' );
			wrap.classList.add( 'nahnu-local-player' );
			window.NahnuPlayer.load( wrap, { autoplay: true } );
			return;
		}

		var src = wrap.dataset.iframeSrc;
		if ( ! src ) {
			return;
		}

		var iframe = document.createElement( 'iframe' );
		iframe.src = src;
		iframe.loading = 'lazy';
		iframe.allow = wrap.dataset.iframeAllow || '';
		iframe.allowFullscreen = true;
		iframe.style.cssText = 'border:none;position:absolute;top:0;inset-inline-start:0;height:100%;width:100%;';

		// Remove only the thumbnail/preview/play-button, label/note
		// badges (if any) stay exactly where they already are, since
		// they're siblings of these, not descendants.
		wrap.querySelectorAll( '.nahnu-video-hover-cover, .nahnu-video-hover-preview, .nahnu-video-hover-play' ).forEach( function ( el ) {
			el.remove();
		} );
		wrap.classList.remove( 'has-hover-preview' );
		wrap.prepend( iframe );
	} );
} )();
