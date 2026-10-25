/**
 * Nahnu Video, the "Nahnu Player": a player rendered by this plugin on
 * the page itself, built on Plyr (the control bar) and hls.js (the HLS
 * stream), the same two libraries Bunny's own player is built on. Only
 * enqueued when a video is set to use it (Settings → Player, or
 * player="nahnu" on a shortcode/block), see
 * Nahnu_Video_Render::ensure_local_player_assets().
 *
 * Because the controls are plain HTML on our page, their colors are
 * CSS variables set from Settings → Player Branding, no Bunny API call
 * involved. See assets/css/local-player.css.
 *
 * Every player is described by one JSON blob in data-nahnu-player on
 * its wrapper (hls URL, poster, captions, playback options). This file
 * exposes window.NahnuPlayer so playlist.js and hover-preview.js can
 * mount or switch a player themselves.
 */
( function () {
	'use strict';

	var cfg = window.NahnuVideoPlayerConfig || {};
	var instances = []; // { wrap, plyr, hls }

	function parseOptions( wrap ) {
		try {
			return JSON.parse( wrap.getAttribute( 'data-nahnu-player' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	}

	function findInstance( wrap ) {
		for ( var i = 0; i < instances.length; i++ ) {
			if ( instances[ i ].wrap === wrap ) {
				return instances[ i ];
			}
		}
		return null;
	}

	function destroy( wrap ) {
		var inst = findInstance( wrap );
		if ( ! inst ) {
			return;
		}
		try {
			if ( inst.hls ) {
				inst.hls.destroy();
			}
			if ( inst.plyr ) {
				inst.plyr.destroy();
			}
		} catch ( e ) {}
		instances.splice( instances.indexOf( inst ), 1 );
	}

	/**
	 * Builds a fresh <video> for a set of options.
	 */
	function buildVideo( opts ) {
		var video = document.createElement( 'video' );
		video.className = 'nahnu-local-video';
		video.setAttribute( 'playsinline', '' );
		// No native controls here: this <video> only exists once JavaScript
		// is running, and Plyr adds its own. (The server-rendered <video>
		// keeps native controls as the no-JavaScript fallback.)
		video.preload = opts.preload ? 'metadata' : 'none';
		if ( opts.poster ) {
			video.poster = opts.poster;
		}
		if ( opts.muted ) {
			video.muted = true;
		}
		if ( opts.loop ) {
			video.loop = true;
		}
		( opts.captions || [] ).forEach( function ( c, i ) {
			if ( ! c.src ) {
				return;
			}
			var track = document.createElement( 'track' );
			track.kind = 'captions';
			track.label = c.label || c.srclang || 'Captions';
			track.srclang = c.srclang || '';
			track.src = c.src;
			if ( 0 === i && opts.captions_default ) {
				track.default = true;
			}
			video.appendChild( track );
		} );
		return video;
	}

	function controlsFor( opts ) {
		if ( opts.compact ) {
			return [ 'play-large', 'play', 'progress', 'mute', 'fullscreen' ];
		}
		var controls = [ 'play-large', 'play', 'progress', 'current-time', 'duration', 'mute', 'volume', 'captions', 'settings', 'pip' ];
		if ( ! opts.disable_airplay ) {
			controls.push( 'airplay' );
		}
		controls.push( 'fullscreen' );
		return controls;
	}

	/* =========================================================
	 * Chromecast (Settings → Player → "Nahnu Player: add a Chromecast
	 * button", off by default). Google's Cast sender script is loaded
	 * from Google's server (cfg.castSdkUrl), only when that setting is
	 * on, only on a page with a player, and only in a browser that can
	 * actually cast (Chrome/Edge on desktop and Android). The TV is
	 * sent the video's HLS URL, poster and captions and plays them
	 * through Google's standard media receiver, straight from Bunny.
	 * ========================================================= */
	var Cast = ( function () {
		var CAST_ICON = '<svg width="18" height="18" viewBox="0 0 18 18" fill="currentColor" aria-hidden="true"><path d="M1 2h16a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1h-5v-2h4V4H2v2H0V3a1 1 0 0 1 1-1z"/><path d="M0 8a8 8 0 0 1 8 8H6a6 6 0 0 0-6-6V8z"/><path d="M0 11.5A4.5 4.5 0 0 1 4.5 16h-2A2.5 2.5 0 0 0 0 13.5v-2z"/><path d="M0 14.5A1.5 1.5 0 0 1 1.5 16H0v-1.5z"/></svg>';
		var state = {
			sdkRequested: false,
			ready: false,
			context: null,
			remote: null,
			controller: null,
			activeWrap: null,
			lastTime: 0,
		};

		function t( key, fallback ) {
			return ( cfg.i18n && cfg.i18n[ key ] ) || fallback;
		}

		function canCast() {
			if ( ! cfg.castSdkUrl ) {
				return false;
			}
			var ua = navigator.userAgent || '';
			// iOS browsers (including Chrome on iOS) can't use the Cast web SDK.
			return /Chrome\/|Edg\//.test( ua ) && ! /iPhone|iPad|iPod|CriOS/.test( ua );
		}

		function absolute( url ) {
			try {
				return new URL( url, window.location.href ).href;
			} catch ( e ) {
				return url;
			}
		}

		function loadSdk() {
			if ( state.sdkRequested ) {
				return;
			}
			state.sdkRequested = true;

			// Another plugin on the page may already have loaded it.
			if ( window.cast && window.cast.framework && window.chrome && window.chrome.cast ) {
				setup();
				return;
			}

			var previous = window.__onGCastApiAvailable;
			window.__onGCastApiAvailable = function ( isAvailable ) {
				if ( 'function' === typeof previous ) {
					try {
						previous( isAvailable );
					} catch ( e ) {}
				}
				if ( isAvailable ) {
					setup();
				}
			};

			var script = document.createElement( 'script' );
			script.src = cfg.castSdkUrl;
			script.async = true;
			document.head.appendChild( script );
		}

		function setup() {
			if ( state.ready || ! window.cast || ! window.cast.framework || ! window.chrome || ! window.chrome.cast ) {
				return;
			}
			var framework = window.cast.framework;
			var ctx = framework.CastContext.getInstance();
			ctx.setOptions( {
				receiverApplicationId: window.chrome.cast.media.DEFAULT_MEDIA_RECEIVER_APP_ID,
				autoJoinPolicy: window.chrome.cast.AutoJoinPolicy.ORIGIN_SCOPED,
			} );
			state.context = ctx;
			state.remote = new framework.RemotePlayer();
			state.controller = new framework.RemotePlayerController( state.remote );
			state.ready = true;

			ctx.addEventListener( framework.CastContextEventType.CAST_STATE_CHANGED, updateButtons );
			ctx.addEventListener( framework.CastContextEventType.SESSION_STATE_CHANGED, function ( event ) {
				if ( event.sessionState === framework.SessionState.SESSION_ENDED ) {
					stopped();
				}
			} );
			state.controller.addEventListener( framework.RemotePlayerEventType.CURRENT_TIME_CHANGED, function () {
				if ( state.remote.currentTime ) {
					state.lastTime = state.remote.currentTime;
				}
			} );
			state.controller.addEventListener( framework.RemotePlayerEventType.IS_PAUSED_CHANGED, function () {
				if ( state.activeWrap ) {
					state.activeWrap.classList.toggle( 'is-cast-paused', !! state.remote.isPaused );
				}
			} );
			updateButtons();
		}

		function updateButtons() {
			if ( ! state.ready ) {
				return;
			}
			var CastState = window.cast.framework.CastState;
			var castState = state.context.getCastState();
			document.querySelectorAll( '.nahnu-cast-btn' ).forEach( function ( btn ) {
				btn.hidden = castState === CastState.NO_DEVICES_AVAILABLE;
				btn.classList.toggle( 'is-connected', castState === CastState.CONNECTED );
			} );
		}

		/**
		 * Adds the Cast button to one player's control bar. It stays
		 * hidden until a Cast device is found on the network.
		 */
		function attach( wrap, player, opts ) {
			if ( ! opts.cast || ! canCast() ) {
				return;
			}
			var controls = wrap.querySelector( '.plyr__controls' );
			if ( ! controls || controls.querySelector( '.nahnu-cast-btn' ) ) {
				return;
			}
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'plyr__controls__item plyr__control nahnu-cast-btn';
			btn.hidden = true;
			btn.setAttribute( 'aria-label', t( 'cast', 'Cast to a device' ) );
			btn.innerHTML = CAST_ICON + '<span class="plyr__tooltip">' + t( 'cast', 'Cast to a device' ) + '</span>';
			btn.addEventListener( 'click', function () {
				start( wrap );
			} );
			var fullscreen = controls.querySelector( '[data-plyr="fullscreen"]' );
			controls.insertBefore( btn, fullscreen || null );

			loadSdk();
			updateButtons();
		}

		function start( wrap ) {
			if ( ! state.ready ) {
				return;
			}
			if ( state.context.getCurrentSession() ) {
				loadMedia( wrap );
				return;
			}
			state.context.requestSession().then(
				function () {
					loadMedia( wrap );
				},
				function () {} // Picker closed without choosing a device.
			);
		}

		/**
		 * Sends the video in a wrapper to the connected device.
		 */
		function loadMedia( wrap ) {
			var session = state.ready ? state.context.getCurrentSession() : null;
			if ( ! session ) {
				return;
			}
			var chromeCast = window.chrome.cast;
			var opts = parseOptions( wrap );
			var inst = findInstance( wrap );
			var video = wrap.querySelector( 'video' );

			var media = new chromeCast.media.MediaInfo( absolute( opts.hls ), 'application/x-mpegurl' );
			media.streamType = chromeCast.media.StreamType.BUFFERED;

			var metadata = new chromeCast.media.GenericMediaMetadata();
			metadata.title = opts.title || '';
			if ( opts.poster ) {
				metadata.images = [ new chromeCast.Image( absolute( opts.poster ) ) ];
			}
			media.metadata = metadata;

			var tracks = ( opts.captions || [] ).filter( function ( c ) { return c.src; } ).map( function ( c, i ) {
				var track = new chromeCast.media.Track( i + 1, chromeCast.media.TrackType.TEXT );
				track.trackContentId = absolute( c.src );
				track.trackContentType = 'text/vtt';
				track.subtype = chromeCast.media.TextTrackType.SUBTITLES;
				track.name = c.label || c.srclang;
				track.language = c.srclang;
				return track;
			} );
			if ( tracks.length ) {
				media.tracks = tracks;
			}

			var request = new chromeCast.media.LoadRequest( media );
			request.autoplay = true;
			request.currentTime = video ? video.currentTime : 0;
			if ( tracks.length && inst && inst.plyr && inst.plyr.captions && inst.plyr.captions.active ) {
				var index = 'number' === typeof inst.plyr.currentTrack && inst.plyr.currentTrack >= 0 ? inst.plyr.currentTrack : 0;
				request.activeTrackIds = [ index + 1 ];
			}

			session.loadMedia( request ).then(
				function () {
					if ( inst && inst.plyr ) {
						inst.plyr.pause();
					}
					var device = session.getCastDevice ? session.getCastDevice() : null;
					state.activeWrap = wrap;
					state.lastTime = request.currentTime;
					showOverlay( wrap, device && device.friendlyName ? device.friendlyName : '' );
				},
				function () {
					showError( wrap );
				}
			);
		}

		function removeOverlay( wrap ) {
			var old = wrap.querySelector( '.nahnu-cast-overlay' );
			if ( old ) {
				old.remove();
			}
			wrap.classList.remove( 'is-casting', 'is-cast-paused' );
		}

		function showOverlay( wrap, deviceName ) {
			removeOverlay( wrap );
			var overlay = document.createElement( 'div' );
			overlay.className = 'nahnu-cast-overlay';

			var label = document.createElement( 'div' );
			label.className = 'nahnu-cast-overlay-label';
			label.innerHTML = CAST_ICON;
			var text = document.createElement( 'span' );
			text.textContent = deviceName ? t( 'castingTo', 'Playing on %s' ).replace( '%s', deviceName ) : t( 'castingGeneric', 'Playing on your TV' );
			label.appendChild( text );

			var actions = document.createElement( 'div' );
			actions.className = 'nahnu-cast-overlay-actions';
			var playPause = document.createElement( 'button' );
			playPause.type = 'button';
			playPause.className = 'nahnu-cast-playpause';
			playPause.textContent = t( 'castPlayPause', 'Play / pause on TV' );
			playPause.addEventListener( 'click', function () {
				if ( state.controller ) {
					state.controller.playOrPause();
				}
			} );
			var stop = document.createElement( 'button' );
			stop.type = 'button';
			stop.className = 'nahnu-cast-stop';
			stop.textContent = t( 'castStop', 'Stop casting' );
			stop.addEventListener( 'click', function () {
				if ( state.context ) {
					state.context.endCurrentSession( true );
				}
			} );
			actions.appendChild( playPause );
			actions.appendChild( stop );

			overlay.appendChild( label );
			overlay.appendChild( actions );
			wrap.appendChild( overlay );
			wrap.classList.add( 'is-casting' );
		}

		function showError( wrap ) {
			removeOverlay( wrap );
			var overlay = document.createElement( 'div' );
			overlay.className = 'nahnu-cast-overlay is-error';
			overlay.textContent = t( 'castError', 'This video could not be cast.' );
			wrap.appendChild( overlay );
			setTimeout( function () {
				if ( overlay.parentNode ) {
					overlay.remove();
				}
			}, 7000 );
		}

		/**
		 * Casting ended (Stop, the TV, or another device took over):
		 * continue on the page where the TV left off.
		 */
		function stopped() {
			var wrap = state.activeWrap;
			state.activeWrap = null;
			if ( ! wrap ) {
				return;
			}
			removeOverlay( wrap );
			var inst = findInstance( wrap );
			var video = wrap.querySelector( 'video' );
			if ( video && state.lastTime ) {
				try {
					video.currentTime = state.lastTime;
				} catch ( e ) {}
			}
			if ( inst && inst.plyr ) {
				inst.plyr.pause();
			}
		}

		function isCasting( wrap ) {
			return !! wrap && state.activeWrap === wrap && !! ( state.ready && state.context.getCurrentSession() );
		}

		return { attach: attach, loadMedia: loadMedia, isCasting: isCasting, _state: state };
	} )();

	/**
	 * Creates the Plyr instance once the quality levels are known (Plyr
	 * reads its quality options at construction time, so hls.js parses
	 * the manifest first).
	 */
	function createPlyr( wrap, video, opts, hls, levels ) {
		var settingsMenu = [ 'captions' ];
		if ( opts.show_speed ) {
			settingsMenu.push( 'speed' );
		}
		var quality = null;
		if ( levels && levels.length ) {
			settingsMenu.push( 'quality' );
			quality = {
				default: 0,
				options: [ 0 ].concat( levels ),
				forced: true,
				onChange: function ( height ) {
					if ( ! hls ) {
						return;
					}
					if ( 0 === height ) {
						hls.currentLevel = -1;
						return;
					}
					hls.levels.forEach( function ( level, index ) {
						if ( level.height === height ) {
							hls.currentLevel = index;
						}
					} );
				},
			};
		}

		var config = {
			controls: controlsFor( opts ),
			settings: settingsMenu,
			autoplay: !! opts.autoplay,
			muted: !! opts.muted,
			loop: { active: !! opts.loop },
			captions: { active: !! opts.captions_default, update: true },
			speed: { selected: 1, options: [ 0.5, 0.75, 1, 1.25, 1.5, 2 ] },
			iconUrl: cfg.iconUrl || '',
			blankVideo: '',
			ratio: '16:9',
			i18n: cfg.i18n || {},
			storage: { enabled: true, key: 'nahnu_video_player' },
		};
		if ( quality ) {
			config.quality = quality;
			config.i18n = Object.assign( {}, config.i18n, { qualityLabel: { 0: cfg.i18n && cfg.i18n.auto ? cfg.i18n.auto : 'Auto' } } );
		}

		var player = new window.Plyr( video, config );

		Cast.attach( wrap, player, opts );
		player.on( 'ready', function () {
			Cast.attach( wrap, player, opts ); // No-op if already added.
		} );

		player.on( 'playing', function () { setStarting( wrap, false ); } );
		player.on( 'pause', function () { setStarting( wrap, false ); } );
		player.on( 'error', function () { setStarting( wrap, false ); } );
		if ( opts.autoplay ) {
			// Plyr's own autoplay can be refused by the browser without an
			// event; asking explicitly lets us notice and clear the spinner.
			var attempt = player.play();
			if ( attempt && 'function' === typeof attempt.catch ) {
				attempt.catch( function () { setStarting( wrap, false ); } );
			}
		}

		wrap.classList.add( 'is-ready' );
		return player;
	}

	/**
	 * Mounts a player into a wrapper, replacing whatever <video> is
	 * there. Returns the instance record.
	 */
	/**
	 * While a video someone just clicked is starting, hide the player's
	 * own big play button (they already pressed play once) and show a
	 * spinner instead. Cleared as soon as it plays, or if the browser
	 * refuses to start it (so the button comes back and one more click
	 * works), with a timeout as a last resort.
	 */
	function setStarting( wrap, on ) {
		wrap.classList.toggle( 'is-starting', !! on );
		if ( wrap._nahnuStartTimer ) {
			clearTimeout( wrap._nahnuStartTimer );
			wrap._nahnuStartTimer = null;
		}
		if ( on ) {
			wrap._nahnuStartTimer = setTimeout( function () {
				wrap.classList.remove( 'is-starting' );
			}, 8000 );
		}
	}

	function mount( wrap, opts ) {
		opts = opts || parseOptions( wrap );
		if ( ! opts.hls ) {
			return null;
		}
		destroy( wrap );

		var old = wrap.querySelector( 'video' );
		var video = buildVideo( opts );
		if ( old ) {
			old.replaceWith( video );
		} else {
			wrap.appendChild( video );
		}

		var inst = { wrap: wrap, plyr: null, hls: null };
		setStarting( wrap, !! opts.autoplay );
		instances.push( inst );

		var Hls = window.Hls;
		if ( Hls && Hls.isSupported() ) {
			var hls = new Hls( {
				enableWebVTT: false,        // Captions come from our own <track> elements.
				enableCEA708Captions: false,
				capLevelToPlayerSize: true,
				autoStartLoad: !! ( opts.preload || opts.autoplay ),
			} );
			inst.hls = hls;
			hls.on( Hls.Events.MANIFEST_PARSED, function () {
				var levels = hls.levels
					.map( function ( l ) { return l.height; } )
					.filter( function ( h, i, arr ) { return h && arr.indexOf( h ) === i; } )
					.sort( function ( a, b ) { return b - a; } );
				inst.plyr = createPlyr( wrap, video, opts, hls, levels );
				if ( ! hls.config.autoStartLoad ) {
					inst.plyr.once( 'play', function () { hls.startLoad(); } );
				}
			} );
			hls.on( Hls.Events.ERROR, function ( event, data ) {
				if ( ! data || ! data.fatal ) {
					return;
				}
				setStarting( wrap, false );

				// The stream's playlist itself was refused (e.g. 403 from the
				// Pull Zone): retrying won't help. Show the player's own
				// controls anyway, with a message that includes what the
				// server answered, instead of a bare browser video.
				var details = String( data.details || '' );
				if ( /manifest/i.test( details ) ) {
					var code = data.response && data.response.code ? data.response.code : '';
					var base = wrap.getAttribute( 'data-error-text' ) || 'This video could not be played.';
					if ( code ) {
						wrap.setAttribute( 'data-error-text', base.replace( /\s*\(.*\)$/, '' ) + ' (' + code + ')' );
					}
					wrap.classList.add( 'has-error' );
					hls.destroy();
					inst.hls = null;
					if ( ! inst.plyr ) {
						inst.plyr = createPlyr( wrap, video, Object.assign( {}, opts, { autoplay: false } ), null, null );
					}
					return;
				}

				wrap.classList.add( 'has-error' );
				if ( Hls.ErrorTypes.NETWORK_ERROR === data.type ) {
					hls.startLoad();
				} else if ( Hls.ErrorTypes.MEDIA_ERROR === data.type ) {
					hls.recoverMediaError();
				}
			} );
			hls.loadSource( opts.hls );
			hls.attachMedia( video );
		} else if ( video.canPlayType( 'application/vnd.apple.mpegurl' ) ) {
			// Safari plays HLS natively; Plyr sits on top of it.
			video.src = opts.hls;
			inst.plyr = createPlyr( wrap, video, opts, null, null );
		} else {
			wrap.classList.add( 'has-error' );
		}

		return inst;
	}

	/**
	 * Switches an existing player to another video (playlist clicks).
	 */
	function load( wrap, opts ) {
		var wasCasting = Cast.isCasting( wrap );
		opts = Object.assign( {}, parseOptions( wrap ), opts || {} );
		opts.autoplay = ! wasCasting; // A click chose this video; play it here unless it's going to the TV.
		wrap.setAttribute( 'data-nahnu-player', JSON.stringify( opts ) );
		var inst = mount( wrap, opts );
		if ( wasCasting ) {
			// Send the newly picked video to the TV as well, from the start.
			var video = wrap.querySelector( 'video' );
			if ( video ) {
				video.currentTime = 0;
			}
			Cast.loadMedia( wrap );
		}
		return inst;
	}

	function init( root ) {
		( root || document ).querySelectorAll( '.nahnu-local-player:not(.is-ready):not(.has-error)' ).forEach( function ( wrap ) {
			if ( ! findInstance( wrap ) ) {
				mount( wrap );
			}
		} );
	}

	window.NahnuPlayer = { mount: mount, load: load, destroy: destroy, init: init, cast: Cast };

	/**
	 * Players can appear after the page has loaded: the block editor's
	 * live preview arrives over the REST API and is swapped in whenever a
	 * block changes, and page builders do the same. Watch for them, start
	 * new ones, and clean up (stop hls.js, remove Plyr) for any whose
	 * markup was removed, so an editing session doesn't pile up
	 * background video downloads.
	 */
	function watch() {
		if ( ! window.MutationObserver || ! document.body ) {
			return;
		}
		var scheduled = false;
		new MutationObserver( function () {
			if ( scheduled ) {
				return;
			}
			scheduled = true;
			setTimeout( function () {
				scheduled = false;
				instances.slice().forEach( function ( inst ) {
					if ( ! inst.wrap.isConnected ) {
						destroy( inst.wrap );
					}
				} );
				init();
			}, 50 );
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	function start() {
		init();
		watch();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
