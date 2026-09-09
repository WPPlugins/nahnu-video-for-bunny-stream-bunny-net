/**
 * Nahnu Video. Usage page behavior: copy-to-clipboard for each
 * shortcode example. Same approach as admin-list.js, duplicated rather
 * than shared as a single enqueue since these two admin screens are
 * never loaded on the same request, sharing a handle here would only
 * add an artificial dependency between two independent screens.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		document.body.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest && e.target.closest( '.nahnu-copy-btn' );
			if ( ! btn ) {
				return;
			}
			copyText( btn.dataset.copy || '', btn );
		} );
	} );

	function copyText( text, btn ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( function () {
				flashCopied( btn );
			} );
			return;
		}

		var temp = document.createElement( 'textarea' );
		temp.value = text;
		temp.style.position = 'fixed';
		temp.style.opacity = '0';
		document.body.appendChild( temp );
		temp.select();
		try {
			document.execCommand( 'copy' );
			flashCopied( btn );
		} catch ( err ) {
			/* Clipboard unavailable, silently ignore rather than error the page. */
		}
		document.body.removeChild( temp );
	}

	function flashCopied( btn ) {
		btn.classList.add( 'is-copied' );
		var original = btn.getAttribute( 'title' );
		btn.setAttribute( 'title', 'Copied!' );
		setTimeout( function () {
			btn.classList.remove( 'is-copied' );
			btn.setAttribute( 'title', original );
		}, 1500 );
	}
} )();
