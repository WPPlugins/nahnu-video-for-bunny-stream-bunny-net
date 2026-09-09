/**
 * Nahnu Video Control, page behavior. Vanilla JS, enqueued only on
 * this custom page (class-nahnu-video-control-page.php).
 */
( function () {
	'use strict';

	var STORAGE_KEY = 'nahnuVideoControlView';
	var currentVideo = null; // The video object currently open in the modal.

	document.addEventListener( 'DOMContentLoaded', function () {
		initViewToggle();
		initHoverPreviews();
		initCopyButtons();
		initModal();
		initLiveSearch();
	} );

	/* =========================================================
	 * Grid / Table view toggle, remembered per browser
	 *
	 * Buttons and panels are re-queried on every call rather than
	 * captured once at init, live search replaces #nahnu-vc-results'
	 * contents wholesale, so the grid/table panel elements captured at
	 * page load would otherwise point at detached nodes after the
	 * first search.
	 * ========================================================= */
	function initViewToggle() {
		var buttons = document.querySelectorAll( '.nahnu-vc-view-btn' );
		if ( ! buttons.length ) {
			return;
		}

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				try {
					localStorage.setItem( STORAGE_KEY, btn.dataset.view );
				} catch ( e ) { /* Storage unavailable, view just won't persist. */ }
				applyCurrentView();
			} );
		} );

		applyCurrentView();
	}

	/**
	 * Applies whichever view (grid/table) is currently selected to
	 * whatever panel/button elements exist right now. Called on init,
	 * on a view-toggle click, and after every live-search DOM swap.
	 */
	function applyCurrentView() {
		var buttons = document.querySelectorAll( '.nahnu-vc-view-btn' );
		var panels = document.querySelectorAll( '[data-nahnu-view-panel]' );
		if ( ! buttons.length ) {
			return;
		}

		var view = 'grid';
		try {
			view = localStorage.getItem( STORAGE_KEY ) || 'grid';
		} catch ( e ) { /* Default to grid. */ }

		buttons.forEach( function ( btn ) {
			btn.classList.toggle( 'is-active', btn.dataset.view === view );
		} );
		panels.forEach( function ( panel ) {
			panel.style.display = ( panel.dataset.nahnuViewPanel === view ) ? '' : 'none';
		} );
	}

	/* =========================================================
	 * Thumbnail hover preview (grid cards + table rows)
	 * ========================================================= */
	function initHoverPreviews() {
		document.addEventListener( 'mouseenter', function ( e ) {
			var thumb = e.target.closest && ( e.target.closest( '.nahnu-vc-thumb' ) || e.target.closest( '.nahnu-vc-row-thumb' ) );
			if ( ! thumb || ( ! thumb.dataset.previewWebm && ! thumb.dataset.previewMp4 ) ) {
				return;
			}

			var video = thumb.querySelector( '.nahnu-vc-thumb-preview' );
			if ( ! video ) {
				video = document.createElement( 'video' );
				video.className = 'nahnu-vc-thumb-preview';
				video.muted = true;
				video.loop = true;
				video.playsInline = true;
				video.preload = 'none';

				if ( thumb.dataset.previewWebm ) {
					var webm = document.createElement( 'source' );
					webm.src = thumb.dataset.previewWebm;
					webm.type = 'video/webm';
					video.appendChild( webm );
				}
				if ( thumb.dataset.previewMp4 ) {
					var mp4 = document.createElement( 'source' );
					mp4.src = thumb.dataset.previewMp4;
					mp4.type = 'video/mp4';
					video.appendChild( mp4 );
				}
				thumb.appendChild( video );
			}

			thumb.classList.add( 'is-hovering' );
			var playPromise = video.play();
			if ( playPromise && typeof playPromise.catch === 'function' ) {
				playPromise.catch( function () {} );
			}
		}, true );

		document.addEventListener( 'mouseleave', function ( e ) {
			var thumb = e.target.closest && ( e.target.closest( '.nahnu-vc-thumb' ) || e.target.closest( '.nahnu-vc-row-thumb' ) );
			if ( ! thumb ) {
				return;
			}
			thumb.classList.remove( 'is-hovering' );
			var video = thumb.querySelector( '.nahnu-vc-thumb-preview' );
			if ( video ) {
				video.pause();
				video.currentTime = 0;
			}
		}, true );
	}

	/* =========================================================
	 * Copy shortcode
	 * ========================================================= */
	function initCopyButtons() {
		document.body.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest && e.target.closest( '.nahnu-copy-btn' );
			if ( ! btn ) {
				return;
			}
			copyText( btn.dataset.copy || '' );
			btn.classList.add( 'is-copied' );
			setTimeout( function () { btn.classList.remove( 'is-copied' ); }, 1200 );
		} );
	}

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text );
			return;
		}
		var temp = document.createElement( 'textarea' );
		temp.value = text;
		temp.style.position = 'fixed';
		temp.style.opacity = '0';
		document.body.appendChild( temp );
		temp.select();
		try { document.execCommand( 'copy' ); } catch ( e ) {}
		document.body.removeChild( temp );
	}

	/* =========================================================
	 * Live search / filter / pagination
	 *
	 * Intercepts the filters form entirely: typing in the search box
	 * (debounced), changing a category/tag select, or clicking a
	 * pagination link all fetch and swap in new #nahnu-vc-results
	 * markup instead of a full page reload. The "Filter" button and
	 * plain <a> pagination links still work as a no-JS fallback since
	 * they're real form/link elements underneath.
	 * ========================================================= */
	function initLiveSearch() {
		var form = document.querySelector( '.nahnu-vc-filters' );
		var results = document.getElementById( 'nahnu-vc-results' );
		if ( ! form || ! results || typeof NahnuVideoControl === 'undefined' ) {
			return;
		}

		var searchInput = form.querySelector( '.nahnu-vc-search' );
		var categorySelect = form.querySelector( 'select[name="category"]' );
		var tagSelect = form.querySelector( 'select[name="tag"]' );

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			fetchResults( 1 );
		} );

		var debouncedSearch = debounce( function () {
			fetchResults( 1 );
		}, 350 );
		if ( searchInput ) {
			searchInput.addEventListener( 'input', debouncedSearch );
		}
		if ( categorySelect ) {
			categorySelect.addEventListener( 'change', function () { fetchResults( 1 ); } );
		}
		if ( tagSelect ) {
			tagSelect.addEventListener( 'change', function () { fetchResults( 1 ); } );
		}

		document.body.addEventListener( 'click', function ( e ) {
			var pageLink = e.target.closest && e.target.closest( '.nahnu-vc-page-link' );
			if ( pageLink && results.contains( pageLink ) ) {
				e.preventDefault();
				var url = new URL( pageLink.href );
				fetchResults( parseInt( url.searchParams.get( 'paged' ), 10 ) || 1 );
				return;
			}

			var clearLink = e.target.closest && e.target.closest( '.nahnu-vc-clear' );
			if ( clearLink ) {
				e.preventDefault();
				if ( searchInput ) { searchInput.value = ''; }
				if ( categorySelect ) { categorySelect.value = ''; }
				if ( tagSelect ) { tagSelect.value = ''; }
				clearLink.remove();
				fetchResults( 1 );
			}
		} );

		function fetchResults( paged ) {
			var params = {
				action: 'nahnu_video_control_search',
				nonce: NahnuVideoControl.searchNonce,
				s: searchInput ? searchInput.value : '',
				category: categorySelect ? categorySelect.value : '',
				tag: tagSelect ? tagSelect.value : '',
				paged: paged,
			};

			results.classList.add( 'is-loading' );

			fetch( NahnuVideoControl.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams( params ).toString(),
			} )
				.then( function ( res ) { return res.json(); } )
				.then( function ( json ) {
					results.classList.remove( 'is-loading' );
					if ( ! json.success ) {
						return;
					}
					results.innerHTML = json.data.html;

					var countEl = document.querySelector( '.nahnu-vc-count' );
					if ( countEl ) {
						countEl.textContent = json.data.count;
					}

					updateUrl( params );
					applyCurrentView();
				} )
				.catch( function () {
					results.classList.remove( 'is-loading' );
				} );
		}

		/**
		 * Keeps the address bar in sync with the current filters/page
		 * without a navigation, so refresh, copy-link, and back/forward
		 * keep working sensibly.
		 *
		 * @param {Object} params
		 */
		function updateUrl( params ) {
			if ( ! window.history || ! window.history.replaceState ) {
				return;
			}
			var url = new URL( window.location.href );
			[ 's', 'category', 'tag' ].forEach( function ( key ) {
				if ( params[ key ] ) {
					url.searchParams.set( key, params[ key ] );
				} else {
					url.searchParams.delete( key );
				}
			} );
			if ( params.paged > 1 ) {
				url.searchParams.set( 'paged', params.paged );
			} else {
				url.searchParams.delete( 'paged' );
			}
			window.history.replaceState( {}, '', url.toString() );
		}
	}

	function debounce( fn, wait ) {
		var timer = null;
		return function () {
			var args = arguments;
			clearTimeout( timer );
			timer = setTimeout( function () { fn.apply( null, args ); }, wait );
		};
	}

	/* =========================================================
	 * Edit modal: category/tag chips + preload
	 * ========================================================= */
	function initModal() {
		var overlay = document.getElementById( 'nahnu-vc-modal' );
		if ( ! overlay || typeof NahnuVideoControl === 'undefined' ) {
			return;
		}

		document.body.addEventListener( 'click', function ( e ) {
			var editBtn = e.target.closest && e.target.closest( '.nahnu-vc-edit-btn' );
			if ( editBtn ) {
				var source = editBtn.closest( '[data-video]' );
				if ( source ) {
					openModal( JSON.parse( source.dataset.video ) );
				}
			}

			if ( e.target.closest && e.target.closest( '.nahnu-vc-modal-close' ) ) {
				closeModal();
			}
			if ( e.target === overlay ) {
				closeModal();
			}
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && ! overlay.hidden ) {
				closeModal();
			}
		} );

		var preloadSelect = document.getElementById( 'nahnu-vc-preload-select' );
		preloadSelect.addEventListener( 'change', function () {
			saveVideoMeta( 'preload', preloadSelect.value, document.getElementById( 'nahnu-vc-preload-status' ) );
		} );

		var labelBgInput = document.getElementById( 'nahnu-vc-label-bg' );
		var labelTextInput = document.getElementById( 'nahnu-vc-label-text' );
		var labelStatus = document.getElementById( 'nahnu-vc-label-color-status' );

		labelBgInput.addEventListener( 'change', function () {
			saveVideoMeta( 'label_bg', labelBgInput.value, labelStatus, 'labelBg' );
		} );
		labelTextInput.addEventListener( 'change', function () {
			saveVideoMeta( 'label_text', labelTextInput.value, labelStatus, 'labelText' );
		} );

		document.body.addEventListener( 'click', function ( e ) {
			var resetBtn = e.target.closest && e.target.closest( '.nahnu-vc-reset-color' );
			if ( ! resetBtn ) {
				return;
			}
			var field = resetBtn.dataset.field;
			if ( 'label_bg' === field ) {
				saveVideoMeta( 'label_bg', '', labelStatus, 'labelBg' );
			} else {
				saveVideoMeta( 'label_text', '', labelStatus, 'labelText' );
			}
		} );
	}

	function openModal( video ) {
		currentVideo = video;
		var overlay = document.getElementById( 'nahnu-vc-modal' );
		document.getElementById( 'nahnu-vc-modal-title' ).textContent = video.title;
		document.getElementById( 'nahnu-vc-preload-select' ).value = video.preload || '';
		document.getElementById( 'nahnu-vc-preload-status' ).textContent = '';
		document.getElementById( 'nahnu-vc-label-color-status' ).textContent = '';

		var brandDefaultBg = document.getElementById( 'nahnu-vc-label-bg' ).defaultValue || '#4a7c3f';
		var brandDefaultText = document.getElementById( 'nahnu-vc-label-text' ).defaultValue || '#ffffff';
		document.getElementById( 'nahnu-vc-label-bg' ).value = video.labelBg || brandDefaultBg;
		document.getElementById( 'nahnu-vc-label-text' ).value = video.labelText || brandDefaultText;

		renderTermEditor( 'nahnu_video_category', video.categories );
		renderTermEditor( 'nahnu_video_tag', video.tags );

		overlay.hidden = false;
	}

	function closeModal() {
		document.getElementById( 'nahnu-vc-modal' ).hidden = true;
		currentVideo = null;
	}

	/**
	 * Saves one per-video override field through the generalized
	 * nahnu_video_set_preload AJAX action (handles preload and both
	 * label colors, see Nahnu_Video_Control_Page::ajax_set_preload()).
	 *
	 * @param {string} field       'preload' | 'label_bg' | 'label_text'
	 * @param {string} value       New value, or '' to reset to the site default.
	 * @param {HTMLElement} statusEl
	 * @param {string} [videoKey]  The matching key on the currentVideo object to update locally.
	 */
	function saveVideoMeta( field, value, statusEl, videoKey ) {
		statusEl.textContent = '…';

		var body = new URLSearchParams( {
			action: 'nahnu_video_set_preload',
			nonce: NahnuVideoControl.preloadNonce,
			post_id: currentVideo.postId,
			field: field,
			value: value,
		} );

		fetch( NahnuVideoControl.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				statusEl.textContent = json.success ? 'Saved.' : NahnuVideoControl.i18n.genericError;
				if ( json.success && currentVideo && videoKey ) {
					currentVideo[ videoKey ] = value;
					syncSourceElementData();
				} else if ( json.success && currentVideo ) {
					currentVideo.preload = value;
				}
			} )
			.catch( function () {
				statusEl.textContent = NahnuVideoControl.i18n.genericError;
			} );
	}

	/**
	 * Renders the chip list + "+ add" control for one taxonomy inside
	 * the currently-open modal, matching the taxonomy key used by the
	 * PHP-side data-taxonomy attribute (e.g. "nahnu_video_category").
	 *
	 * @param {string} taxonomy
	 * @param {Array}  terms
	 */
	function renderTermEditor( taxonomy, terms ) {
		var container = document.querySelector( '.nahnu-vc-term-editor[data-taxonomy="' + taxonomy + '"] .nahnu-vc-tag-list' );
		container.innerHTML = '';

		terms.forEach( function ( term ) {
			container.appendChild( buildChip( taxonomy, term ) );
		} );

		var addWrap = document.createElement( 'span' );
		addWrap.className = 'nahnu-vc-add-wrap';
		var addBtn = document.createElement( 'button' );
		addBtn.type = 'button';
		addBtn.className = 'nahnu-vc-add-btn';
		addBtn.textContent = '+ add';
		addWrap.appendChild( addBtn );
		container.appendChild( addWrap );

		addBtn.addEventListener( 'click', function () {
			openAddInput( addWrap, taxonomy );
		} );
	}

	function buildChip( taxonomy, term ) {
		var chip = document.createElement( 'span' );
		chip.className = 'nahnu-vc-chip-removable';
		chip.dataset.termId = term.id;
		chip.textContent = term.name + ' ';

		var x = document.createElement( 'button' );
		x.type = 'button';
		x.className = 'nahnu-vc-chip-x';
		x.innerHTML = '&times;';
		x.addEventListener( 'click', function () {
			removeTerm( taxonomy, term.id, chip );
		} );
		chip.appendChild( x );
		return chip;
	}

	function openAddInput( addWrap, taxonomy ) {
		var existingInput = addWrap.querySelector( 'input' );
		if ( existingInput ) {
			return;
		}

		var addBtn = addWrap.querySelector( '.nahnu-vc-add-btn' );
		addBtn.style.display = 'none';

		var input = document.createElement( 'input' );
		input.type = 'text';
		input.className = 'nahnu-vc-add-input';
		input.placeholder = NahnuVideoControl.i18n.addPlaceholder;

		var suggestions = document.createElement( 'div' );
		suggestions.className = 'nahnu-vc-suggestions';

		addWrap.appendChild( input );
		addWrap.appendChild( suggestions );
		input.focus();

		var searchTimer = null;
		input.addEventListener( 'input', function () {
			clearTimeout( searchTimer );
			searchTimer = setTimeout( function () {
				searchTerms( taxonomy, input.value.trim(), function ( terms ) {
					renderSuggestions( suggestions, terms, input.value.trim(), taxonomy, addWrap );
				} );
			}, 200 );
		} );

		input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				closeAddInput( addWrap );
			} else if ( e.key === 'Enter' ) {
				e.preventDefault();
				var active = suggestions.querySelector( '.nahnu-vc-suggestion.is-active' );
				if ( active ) {
					active.click();
				} else if ( input.value.trim() ) {
					submitAddTerm( taxonomy, input.value.trim(), addWrap );
				}
			}
		} );

		searchTerms( taxonomy, '', function ( terms ) {
			renderSuggestions( suggestions, terms, '', taxonomy, addWrap );
		} );
	}

	function closeAddInput( addWrap ) {
		var input = addWrap.querySelector( 'input' );
		var suggestions = addWrap.querySelector( '.nahnu-vc-suggestions' );
		if ( input ) { input.remove(); }
		if ( suggestions ) { suggestions.remove(); }
		addWrap.querySelector( '.nahnu-vc-add-btn' ).style.display = '';
	}

	function searchTerms( taxonomy, search, callback ) {
		var attachedIds = ( currentVideo[ taxonomy === 'nahnu_video_category' ? 'categories' : 'tags' ] || [] ).map( function ( t ) { return String( t.id ); } );

		var body = new URLSearchParams( {
			action: 'nahnu_video_search_terms',
			nonce: NahnuVideoControl.termsNonce,
			taxonomy: taxonomy,
			search: search,
		} );

		fetch( NahnuVideoControl.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				if ( ! json.success ) {
					callback( [] );
					return;
				}
				callback( json.data.terms.filter( function ( t ) { return attachedIds.indexOf( String( t.id ) ) === -1; } ) );
			} )
			.catch( function () { callback( [] ); } );
	}

	function renderSuggestions( container, terms, query, taxonomy, addWrap ) {
		container.innerHTML = '';

		terms.forEach( function ( term, index ) {
			var item = document.createElement( 'button' );
			item.type = 'button';
			item.className = 'nahnu-vc-suggestion' + ( index === 0 ? ' is-active' : '' );
			item.textContent = term.name;
			item.addEventListener( 'click', function () {
				submitAddTerm( taxonomy, String( term.id ), addWrap );
			} );
			container.appendChild( item );
		} );

		var trimmed = query.trim();
		var exact = terms.some( function ( t ) { return t.name.toLowerCase() === trimmed.toLowerCase(); } );
		if ( trimmed && ! exact ) {
			var createItem = document.createElement( 'button' );
			createItem.type = 'button';
			createItem.className = 'nahnu-vc-suggestion is-create-new';
			createItem.textContent = 'Create "' + trimmed + '"';
			createItem.addEventListener( 'click', function () {
				submitAddTerm( taxonomy, trimmed, addWrap );
			} );
			container.appendChild( createItem );
		}
	}

	function submitAddTerm( taxonomy, term, addWrap ) {
		var body = new URLSearchParams( {
			action: 'nahnu_video_add_term',
			nonce: NahnuVideoControl.termsNonce,
			post_id: currentVideo.postId,
			taxonomy: taxonomy,
			term: term,
		} );

		fetch( NahnuVideoControl.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				if ( ! json.success ) {
					return;
				}
				var key = ( taxonomy === 'nahnu_video_category' ) ? 'categories' : 'tags';
				currentVideo[ key ].push( json.data.term );
				closeAddInput( addWrap );
				renderTermEditor( taxonomy, currentVideo[ key ] );
				syncSourceElementData();
			} );
	}

	function removeTerm( taxonomy, termId, chipEl ) {
		chipEl.style.opacity = '0.4';

		var body = new URLSearchParams( {
			action: 'nahnu_video_remove_term',
			nonce: NahnuVideoControl.termsNonce,
			post_id: currentVideo.postId,
			taxonomy: taxonomy,
			term_id: termId,
		} );

		fetch( NahnuVideoControl.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				if ( ! json.success ) {
					chipEl.style.opacity = '';
					return;
				}
				var key = ( taxonomy === 'nahnu_video_category' ) ? 'categories' : 'tags';
				currentVideo[ key ] = currentVideo[ key ].filter( function ( t ) { return String( t.id ) !== String( termId ); } );
				chipEl.remove();
				syncSourceElementData();
			} );
	}

	/**
	 * After a chip add/remove, writes the updated term list back onto
	 * the originating card/row's data-video attribute, so if the modal
	 * is closed and reopened for the same video without a page reload,
	 * it reflects the change, and the (currently server-rendered, static)
	 * chip display underneath the modal stays consistent on next paint.
	 */
	function syncSourceElementData() {
		if ( ! currentVideo ) {
			return;
		}
		document.querySelectorAll( '[data-video]' ).forEach( function ( el ) {
			try {
				var data = JSON.parse( el.dataset.video );
				if ( data.postId === currentVideo.postId ) {
					el.dataset.video = JSON.stringify( currentVideo );
				}
			} catch ( e ) { /* Ignore malformed data on an unrelated element. */ }
		} );
	}
} )();
