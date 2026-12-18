/**
 * Nahnu Video, newsletter invitation.
 * Join: posts to admin-ajax (the server sends the sign-up, never the browser).
 * No thanks / X: hides the invitation for good. Without JavaScript both
 * links still work through admin-post.php.
 */
( function () {
	'use strict';

	var cfg = window.NahnuVideoNewsletter;
	var box = document.getElementById( 'nahnu-video-newsletter' );
	if ( ! cfg || ! box ) {
		return;
	}

	var form = box.querySelector( '[data-nahnu-newsletter-form]' );
	var msg = box.querySelector( '[data-nahnu-message]' );

	function post( action, data ) {
		var body = new window.FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( res ) {
				return res.json().catch( function () {
					return { success: false };
				} );
			} );
	}

	function say( text, isError ) {
		msg.textContent = text;
		msg.classList.toggle( 'is-error', !! isError );
	}

	function hide() {
		box.classList.add( 'is-hidden' );
		window.setTimeout( function () {
			if ( box.parentNode ) {
				box.parentNode.removeChild( box );
			}
		}, 250 );
	}

	box.querySelectorAll( '[data-nahnu-dismiss]' ).forEach( function ( link ) {
		link.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			hide();
			post( 'nahnu_video_newsletter_dismiss' );
		} );
	} );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var email = form.elements.email.value.trim();
		var button = form.querySelector( 'button[type="submit"]' );

		if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
			say( cfg.i18n.badEmail, true );
			form.elements.email.focus();
			return;
		}

		button.disabled = true;
		button.textContent = cfg.i18n.sending;
		say( '' );

		post( 'nahnu_video_newsletter_join', { email: email } )
			.then( function ( res ) {
				if ( res && res.success ) {
					form.remove();
					box.classList.add( 'is-done' );
					say( res.data && res.data.message ? res.data.message : '' );
					window.setTimeout( hide, 6000 );
					return;
				}
				button.disabled = false;
				button.textContent = cfg.i18n.join;
				say( res && res.data && res.data.message ? res.data.message : cfg.i18n.failed, true );
			} )
			.catch( function () {
				button.disabled = false;
				button.textContent = cfg.i18n.join;
				say( cfg.i18n.failed, true );
			} );
	} );
}() );
