/**
 * Nahnu Video. Shortcode Generator page behavior.
 * Vanilla JS, enqueued only on this page. The live preview and the
 * copied shortcode are always generated from the exact same state
 * object, so they can never show something different from each other.
 */
( function () {
	'use strict';

	var state = {
		video: {
			id: '',
		},
		gridMode: 'filter',
		gridVideoIds: [], // [{id, title, thumbnail}] for manual mode.
		playlistMode: 'filter',
		playlistVideoIds: [], // [{id, title, thumbnail}] for manual mode.
		columns: {
			grid: { desktop: 3, tablet: 2, mobile: 1 },
			playlist: { desktop: 3, tablet: 2, mobile: 1 },
		},
	};

	var pickerTarget = null; // 'video' | 'grid' | 'playlist', which flow opened the shared picker modal.

	document.addEventListener( 'DOMContentLoaded', function () {
		if ( typeof NahnuVideoGenerator === 'undefined' ) {
			return;
		}
		state.columns.grid.desktop = NahnuVideoGenerator.defaults.columns;
		state.columns.grid.tablet = NahnuVideoGenerator.defaults.columnsTablet;
		state.columns.grid.mobile = NahnuVideoGenerator.defaults.columnsMobile;
		state.columns.playlist.desktop = NahnuVideoGenerator.defaults.columns;
		state.columns.playlist.tablet = NahnuVideoGenerator.defaults.columnsTablet;
		state.columns.playlist.mobile = NahnuVideoGenerator.defaults.columnsMobile;

		initColumnPickers();
		initVideoBuilder();
		initGridBuilder();
		initPlaylistBuilder();
		initPickerModal();
		initCopyButtons();

		updateGridPreview(); // Column pickers exist even before any videos are chosen, nothing to preview yet, but keeps state consistent.
		updatePlaylistPreview();
	} );

	/* =========================================================
	 * Utilities
	 * ========================================================= */

	function debounce( fn, wait ) {
		var timer = null;
		return function () {
			var args = arguments;
			clearTimeout( timer );
			timer = setTimeout( function () { fn.apply( null, args ); }, wait );
		};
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

	function initCopyButtons() {
		document.getElementById( 'nahnu-gen-copy-video' ).addEventListener( 'click', function ( e ) {
			copyText( document.getElementById( 'nahnu-gen-video-shortcode' ).textContent );
			flash( e.target );
		} );
		document.getElementById( 'nahnu-gen-copy-grid' ).addEventListener( 'click', function ( e ) {
			copyText( document.getElementById( 'nahnu-gen-grid-shortcode' ).textContent );
			flash( e.target );
		} );
		document.getElementById( 'nahnu-gen-copy-playlist' ).addEventListener( 'click', function ( e ) {
			copyText( document.getElementById( 'nahnu-gen-playlist-shortcode' ).textContent );
			flash( e.target );
		} );
	}

	function flash( btn ) {
		var original = btn.textContent;
		btn.textContent = 'Copied!';
		setTimeout( function () { btn.textContent = original; }, 1200 );
	}

	function ajaxPreview( type, params, targetEl ) {
		params.action = 'nahnu_video_generator_preview';
		params.nonce = NahnuVideoGenerator.previewNonce;
		params.type = type;

		var body = new URLSearchParams( params );

		fetch( NahnuVideoGenerator.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				if ( json.success ) {
					targetEl.innerHTML = json.data.html;
				}
			} )
			.catch( function () {} );
	}

	/* =========================================================
	 * Column pickers (shared markup builder for desktop/tablet/mobile)
	 * ========================================================= */
	function initColumnPickers() {
		document.querySelectorAll( '.nahnu-vc-col-picker[data-breakpoint]' ).forEach( function ( container ) {
			var group = container.dataset.group || 'grid';
			var breakpoint = container.dataset.breakpoint;
			for ( var i = 1; i <= 6; i++ ) {
				var btn = document.createElement( 'button' );
				btn.type = 'button';
				btn.className = 'nahnu-vc-col-swatch' + ( i === state.columns[ group ][ breakpoint ] ? ' is-selected' : '' );
				btn.textContent = i;
				btn.dataset.value = i;
				container.appendChild( btn );
			}
			container.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest( 'button' );
				if ( ! btn ) {
					return;
				}
				container.querySelectorAll( 'button' ).forEach( function ( b ) { b.classList.remove( 'is-selected' ); } );
				btn.classList.add( 'is-selected' );
				state.columns[ group ][ breakpoint ] = parseInt( btn.dataset.value, 10 );
				if ( 'playlist' === group ) {
					updatePlaylistPreview();
				} else {
					updateGridPreview();
				}
			} );
		} );
	}

	/* =========================================================
	 * Single Video builder
	 * ========================================================= */
	function initVideoBuilder() {
		document.getElementById( 'nahnu-gen-pick-video' ).addEventListener( 'click', function () {
			openPicker( 'video' );
		} );

		var fieldIds = [
			'gen-label', 'gen-label-position', 'gen-label-bg', 'gen-label-color',
			'gen-note', 'gen-note-position', 'gen-autoplay', 'gen-preload', 'gen-player',
		];
		var update = debounce( updateVideoPreview, 300 );
		fieldIds.forEach( function ( id ) {
			var el = document.getElementById( id );
			el.addEventListener( 'input', update );
			el.addEventListener( 'change', update );
		} );

		document.getElementById( 'gen-label-bg' ).value = NahnuVideoGenerator.defaults.labelBg;
		document.getElementById( 'gen-label-color' ).value = NahnuVideoGenerator.defaults.labelText;
	}

	function buildVideoShortcode() {
		if ( ! state.video.id ) {
			return '[bunny_video id="..."]';
		}

		var parts = [ 'id="' + state.video.id + '"' ];
		var label = document.getElementById( 'gen-label' ).value.trim();
		if ( label ) {
			parts.push( 'label="' + label + '"' );
			parts.push( 'label_position="' + document.getElementById( 'gen-label-position' ).value + '"' );
			parts.push( 'label_bg="' + document.getElementById( 'gen-label-bg' ).value + '"' );
			parts.push( 'label_color="' + document.getElementById( 'gen-label-color' ).value + '"' );
		}
		var note = document.getElementById( 'gen-note' ).value.trim();
		if ( note ) {
			parts.push( 'note="' + note + '"' );
			parts.push( 'note_position="' + document.getElementById( 'gen-note-position' ).value + '"' );
		}
		[ 'gen-autoplay', 'gen-preload', 'gen-player' ].forEach( function ( id ) {
			var attr = id.replace( 'gen-', '' ).replace( /-/g, '_' );
			var val = document.getElementById( id ).value;
			if ( val !== '' ) {
				parts.push( attr + '="' + val + '"' );
			}
		} );

		return '[bunny_video ' + parts.join( ' ' ) + ']';
	}

	function updateVideoPreview() {
		var shortcode = buildVideoShortcode();
		document.getElementById( 'nahnu-gen-video-shortcode' ).textContent = shortcode;

		if ( ! state.video.id ) {
			return;
		}

		var params = {
			id: state.video.id,
			label: document.getElementById( 'gen-label' ).value,
			label_position: document.getElementById( 'gen-label-position' ).value,
			label_bg: document.getElementById( 'gen-label-bg' ).value,
			label_color: document.getElementById( 'gen-label-color' ).value,
			note: document.getElementById( 'gen-note' ).value,
			note_position: document.getElementById( 'gen-note-position' ).value,
			autoplay: document.getElementById( 'gen-autoplay' ).value,
			preload: document.getElementById( 'gen-preload' ).value,
			player: document.getElementById( 'gen-player' ).value,
		};
		ajaxPreview( 'video', params, document.getElementById( 'nahnu-gen-video-preview' ) );
	}

	/* =========================================================
	 * Grid builder
	 * ========================================================= */
	function initGridBuilder() {
		document.querySelectorAll( '#nahnu-gen-grid .nahnu-vc-view-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				state.gridMode = btn.dataset.mode;
				document.querySelectorAll( '#nahnu-gen-grid .nahnu-vc-view-btn' ).forEach( function ( b ) {
					b.classList.toggle( 'is-active', b === btn );
				} );
				document.querySelectorAll( '.nahnu-gen-mode-panel' ).forEach( function ( panel ) {
					panel.hidden = panel.dataset.modePanel !== state.gridMode;
				} );
				updateGridPreview();
			} );
		} );

		document.getElementById( 'nahnu-gen-pick-videos' ).addEventListener( 'click', function () {
			openPicker( 'grid' );
		} );

		var update = debounce( updateGridPreview, 300 );
		[ 'gen-grid-category', 'gen-grid-tag', 'gen-grid-count', 'gen-grid-orderby', 'gen-grid-order' ].forEach( function ( id ) {
			var el = document.getElementById( id );
			el.addEventListener( 'input', update );
			el.addEventListener( 'change', update );
		} );
	}

	function renderPickedList() {
		var list = document.getElementById( 'nahnu-gen-picked-list' );
		list.innerHTML = '';
		state.gridVideoIds.forEach( function ( video ) {
			var item = document.createElement( 'div' );
			item.className = 'nahnu-gen-picked-item';

			if ( video.thumbnail ) {
				var img = document.createElement( 'img' );
				img.src = video.thumbnail;
				item.appendChild( img );
			}
			var span = document.createElement( 'span' );
			span.textContent = video.title;
			item.appendChild( span );

			var removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'nahnu-gen-picked-remove';
			removeBtn.innerHTML = '&times;';
			removeBtn.addEventListener( 'click', function () {
				state.gridVideoIds = state.gridVideoIds.filter( function ( v ) { return v.id !== video.id; } );
				renderPickedList();
				updateGridPreview();
			} );
			item.appendChild( removeBtn );

			list.appendChild( item );
		} );
	}

	function buildGridShortcode() {
		var parts = [];
		parts.push( 'columns="' + state.columns.grid.desktop + '"' );
		parts.push( 'columns_tablet="' + state.columns.grid.tablet + '"' );
		parts.push( 'columns_mobile="' + state.columns.grid.mobile + '"' );

		if ( 'manual' === state.gridMode ) {
			var ids = state.gridVideoIds.map( function ( v ) { return v.id; } ).join( ',' );
			parts.push( 'ids="' + ids + '"' );
		} else {
			var category = document.getElementById( 'gen-grid-category' ).value;
			var tag = document.getElementById( 'gen-grid-tag' ).value;
			var count = document.getElementById( 'gen-grid-count' ).value || 9;
			var orderby = document.getElementById( 'gen-grid-orderby' ).value;
			var order = document.getElementById( 'gen-grid-order' ).value;
			if ( category ) { parts.push( 'category="' + category + '"' ); }
			if ( tag ) { parts.push( 'tag="' + tag + '"' ); }
			parts.push( 'count="' + count + '"' );
			parts.push( 'orderby="' + orderby + '"' );
			parts.push( 'order="' + order + '"' );
		}

		return '[bunny_grid ' + parts.join( ' ' ) + ']';
	}

	function updateGridPreview() {
		document.getElementById( 'nahnu-gen-grid-shortcode' ).textContent = buildGridShortcode();

		var params = {
			columns: state.columns.grid.desktop,
			columns_tablet: state.columns.grid.tablet,
			columns_mobile: state.columns.grid.mobile,
		};

		if ( 'manual' === state.gridMode ) {
			if ( ! state.gridVideoIds.length ) {
				return;
			}
			params.ids = state.gridVideoIds.map( function ( v ) { return v.id; } ).join( ',' );
		} else {
			var category = document.getElementById( 'gen-grid-category' ).value;
			var tag = document.getElementById( 'gen-grid-tag' ).value;
			if ( ! category && ! tag ) {
				return; // Nothing to preview yet, avoid rendering "every video" by accident.
			}
			params.category = category;
			params.tag = tag;
			params.count = document.getElementById( 'gen-grid-count' ).value || 9;
			params.orderby = document.getElementById( 'gen-grid-orderby' ).value;
			params.order = document.getElementById( 'gen-grid-order' ).value;
		}

		ajaxPreview( 'grid', params, document.getElementById( 'nahnu-gen-grid-preview' ) );
	}

	/* =========================================================
	 * Playlist builder, mirrors the Grid builder exactly: same
	 * filter/manual mode toggle, same shape of shortcode attributes,
	 * just its own state, DOM ids, and shortcode/render "type".
	 * ========================================================= */
	function initPlaylistBuilder() {
		document.querySelectorAll( '#nahnu-gen-playlist .nahnu-vc-view-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				state.playlistMode = btn.dataset.playlistMode;
				document.querySelectorAll( '#nahnu-gen-playlist .nahnu-vc-view-btn' ).forEach( function ( b ) {
					b.classList.toggle( 'is-active', b === btn );
				} );
				document.querySelectorAll( '#nahnu-gen-playlist .nahnu-gen-mode-panel' ).forEach( function ( panel ) {
					panel.hidden = panel.dataset.playlistModePanel !== state.playlistMode;
				} );
				updatePlaylistPreview();
			} );
		} );

		document.getElementById( 'nahnu-gen-pick-playlist-videos' ).addEventListener( 'click', function () {
			openPicker( 'playlist' );
		} );

		var update = debounce( updatePlaylistPreview, 300 );
		[ 'gen-playlist-category', 'gen-playlist-tag', 'gen-playlist-count', 'gen-playlist-orderby', 'gen-playlist-order' ].forEach( function ( id ) {
			var el = document.getElementById( id );
			el.addEventListener( 'input', update );
			el.addEventListener( 'change', update );
		} );
	}

	function renderPlaylistPickedList() {
		var list = document.getElementById( 'nahnu-gen-playlist-picked-list' );
		list.innerHTML = '';
		state.playlistVideoIds.forEach( function ( video ) {
			var item = document.createElement( 'div' );
			item.className = 'nahnu-gen-picked-item';

			if ( video.thumbnail ) {
				var img = document.createElement( 'img' );
				img.src = video.thumbnail;
				item.appendChild( img );
			}
			var span = document.createElement( 'span' );
			span.textContent = video.title;
			item.appendChild( span );

			var removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'nahnu-gen-picked-remove';
			removeBtn.innerHTML = '&times;';
			removeBtn.addEventListener( 'click', function () {
				state.playlistVideoIds = state.playlistVideoIds.filter( function ( v ) { return v.id !== video.id; } );
				renderPlaylistPickedList();
				updatePlaylistPreview();
			} );
			item.appendChild( removeBtn );

			list.appendChild( item );
		} );
	}

	function buildPlaylistShortcode() {
		var parts = [];
		parts.push( 'columns="' + state.columns.playlist.desktop + '"' );
		parts.push( 'columns_tablet="' + state.columns.playlist.tablet + '"' );
		parts.push( 'columns_mobile="' + state.columns.playlist.mobile + '"' );

		if ( 'manual' === state.playlistMode ) {
			var ids = state.playlistVideoIds.map( function ( v ) { return v.id; } ).join( ',' );
			parts.push( 'ids="' + ids + '"' );
		} else {
			var category = document.getElementById( 'gen-playlist-category' ).value;
			var tag = document.getElementById( 'gen-playlist-tag' ).value;
			var count = document.getElementById( 'gen-playlist-count' ).value || 9;
			var orderby = document.getElementById( 'gen-playlist-orderby' ).value;
			var order = document.getElementById( 'gen-playlist-order' ).value;
			if ( category ) { parts.push( 'category="' + category + '"' ); }
			if ( tag ) { parts.push( 'tag="' + tag + '"' ); }
			parts.push( 'count="' + count + '"' );
			parts.push( 'orderby="' + orderby + '"' );
			parts.push( 'order="' + order + '"' );
		}

		return '[bunny_playlist ' + parts.join( ' ' ) + ']';
	}

	function updatePlaylistPreview() {
		document.getElementById( 'nahnu-gen-playlist-shortcode' ).textContent = buildPlaylistShortcode();

		var params = {
			columns: state.columns.playlist.desktop,
			columns_tablet: state.columns.playlist.tablet,
			columns_mobile: state.columns.playlist.mobile,
		};

		if ( 'manual' === state.playlistMode ) {
			if ( ! state.playlistVideoIds.length ) {
				return;
			}
			params.ids = state.playlistVideoIds.map( function ( v ) { return v.id; } ).join( ',' );
		} else {
			var category = document.getElementById( 'gen-playlist-category' ).value;
			var tag = document.getElementById( 'gen-playlist-tag' ).value;
			if ( ! category && ! tag ) {
				return; // Nothing to preview yet, avoid rendering "every video" by accident.
			}
			params.category = category;
			params.tag = tag;
			params.count = document.getElementById( 'gen-playlist-count' ).value || 9;
			params.orderby = document.getElementById( 'gen-playlist-orderby' ).value;
			params.order = document.getElementById( 'gen-playlist-order' ).value;
		}

		ajaxPreview( 'playlist', params, document.getElementById( 'nahnu-gen-playlist-preview' ) );
	}

	/* =========================================================
	 * Shared video picker modal
	 * ========================================================= */
	function initPickerModal() {
		var overlay = document.getElementById( 'nahnu-gen-picker-modal' );
		var searchInput = document.getElementById( 'nahnu-gen-picker-search' );

		overlay.querySelectorAll( '.nahnu-vc-modal-close' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () { overlay.hidden = true; } );
		} );
		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay ) {
				overlay.hidden = true;
			}
		} );

		var search = debounce( function () {
			fetchPickerResults( searchInput.value.trim() );
		}, 250 );
		searchInput.addEventListener( 'input', search );
	}

	function openPicker( target ) {
		pickerTarget = target;
		document.getElementById( 'nahnu-gen-picker-modal' ).hidden = false;
		document.getElementById( 'nahnu-gen-picker-search' ).value = '';
		fetchPickerResults( '' );
	}

	function fetchPickerResults( search ) {
		var grid = document.getElementById( 'nahnu-gen-picker-grid' );
		grid.innerHTML = '<p>…</p>';

		fetch( NahnuVideoGenerator.restUrl + '?search=' + encodeURIComponent( search ), {
			headers: { 'X-WP-Nonce': NahnuVideoGenerator.pickerNonce },
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( results ) {
				renderPickerResults( Array.isArray( results ) ? results : [] );
			} )
			.catch( function () {
				grid.innerHTML = '<p>' + NahnuVideoGenerator.i18n.genericError + '</p>';
			} );
	}

	function renderPickerResults( results ) {
		var grid = document.getElementById( 'nahnu-gen-picker-grid' );
		grid.innerHTML = '';

		if ( ! results.length ) {
			grid.innerHTML = '<p>' + NahnuVideoGenerator.i18n.noResults + '</p>';
			return;
		}

		var isMultiSelect = 'grid' === pickerTarget || 'playlist' === pickerTarget;
		var pickedIds = ( 'playlist' === pickerTarget ? state.playlistVideoIds : state.gridVideoIds ).map( function ( v ) { return v.id; } );

		results.forEach( function ( video ) {
			var item = document.createElement( 'button' );
			item.type = 'button';
			item.className = 'nahnu-gen-picker-item';
			if ( isMultiSelect && pickedIds.indexOf( video.id ) !== -1 ) {
				item.classList.add( 'is-picked' );
			}

			if ( video.thumbnail ) {
				var img = document.createElement( 'img' );
				img.src = video.thumbnail;
				item.appendChild( img );
			}
			var title = document.createElement( 'span' );
			title.className = 'nahnu-gen-picker-item-title';
			title.textContent = video.title || '(untitled)';
			item.appendChild( title );

			item.addEventListener( 'click', function () {
				handlePickerSelection( video, item );
			} );

			grid.appendChild( item );
		} );
	}

	function handlePickerSelection( video ) {
		if ( 'video' === pickerTarget ) {
			state.video.id = String( video.id );
			document.getElementById( 'nahnu-gen-picked-title' ).textContent = video.title || '';
			document.getElementById( 'nahnu-gen-picker-modal' ).hidden = true;
			updateVideoPreview();
			return;
		}

		// Grid/playlist multi-select: toggle rather than close, so
		// several can be added in one modal session.
		var isPlaylist = 'playlist' === pickerTarget;
		var list = isPlaylist ? state.playlistVideoIds : state.gridVideoIds;
		var existingIndex = list.findIndex( function ( v ) { return v.id === video.id; } );
		if ( existingIndex === -1 ) {
			list.push( video );
		} else {
			list.splice( existingIndex, 1 );
		}

		if ( isPlaylist ) {
			state.playlistVideoIds = list;
			renderPlaylistPickedList();
			updatePlaylistPreview();
		} else {
			state.gridVideoIds = list;
			renderPickedList();
			updateGridPreview();
		}
		fetchPickerResults( document.getElementById( 'nahnu-gen-picker-search' ).value.trim() ); // Refresh is-picked highlighting.
	}
} )();
