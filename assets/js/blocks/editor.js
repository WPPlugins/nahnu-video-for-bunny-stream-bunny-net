/**
 * Nahnu Video, block editor integration.
 *
 * Written without JSX/webpack on purpose: this plugin ships with no
 * build step, so every element is created via wp.element.createElement
 * directly. Live preview inside the editor uses <ServerSideRender>,
 * which calls this plugin's PHP render_callback over the REST API,
 * meaning the editor preview and the published output can never drift
 * apart, since they're rendered by the exact same PHP function.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var Fragment = wp.element.Fragment;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var ServerSideRender = wp.serverSideRender;

	var C = wp.components;

	/**
	 * Signed CDN URLs (thumbnails, preview clips) expire after a while
	 * server-side (see Nahnu_Video_Bunny_API::sign_cdn_urls()).
	 * <ServerSideRender> only re-fetches when its `attributes` prop
	 * changes, never on its own timer, so a preview left open in an
	 * editor tab for longer than that window would otherwise sit there
	 * showing dead links until something else forces a re-render. This
	 * ticks up every 20 minutes and gets passed in as ServerSideRender's
	 * `key`, which makes React remount (and therefore re-fetch) it,
	 * comfortably inside any reasonable token expiry.
	 *
	 * @return number
	 */
	function useRefreshTick() {
		var tickState = useState( 0 );
		var tick = tickState[ 0 ];
		var setTick = tickState[ 1 ];

		useEffect( function () {
			var interval = setInterval( function () {
				setTick( function ( t ) { return t + 1; } );
			}, 20 * 60 * 1000 );
			return function () { clearInterval( interval ); };
		}, [] );

		return tick;
	}

	/**
	 * Wraps a <ServerSideRender> preview and checks the thumbnail images
	 * inside it. On the front end a broken thumbnail is just a dark box;
	 * in the editor that looks identical to "still loading", which made
	 * the cause impossible to see. A few seconds after each render this
	 * inspects every <img> in the preview and, if any isn't showing,
	 * lists each one with its real state:
	 *
	 *   - "failed":        the browser asked for it and got an error
	 *                      (check its status in the Network tab:
	 *                      403 = Pull Zone refused it, 404 = not in Bunny)
	 *   - "not requested": the browser never fetched it at all
	 *   - "loaded, hidden": it loaded fine but has no visible size
	 *
	 * @param {Object} props { block, attributes, refreshTick }
	 */
	function PreviewWithDiagnostics( props ) {
		var wrapperRef = useRef( null );
		var reportState = useState( null );
		var report = reportState[ 0 ];
		var setReport = reportState[ 1 ];

		function inspect( node ) {
			var imgs = Array.prototype.slice.call( node.querySelectorAll( 'img' ) );
			var rows = imgs.map( function ( img ) {
				var rect = img.getBoundingClientRect();
				var view = img.ownerDocument.defaultView;
				var cs = view ? view.getComputedStyle( img ) : {};
				var state;
				if ( img.complete && img.naturalWidth > 0 ) {
					state = ( rect.width > 2 && rect.height > 2 && cs.visibility !== 'hidden' && cs.display !== 'none' && parseFloat( cs.opacity ) > 0 ) ? 'ok' : 'loaded, hidden';
				} else if ( img.complete ) {
					state = 'failed';
				} else {
					state = 'not requested';
				}
				return {
					src: img.currentSrc || img.src,
					state: state,
					size: Math.round( rect.width ) + 'x' + Math.round( rect.height ),
					lazy: img.getAttribute( 'loading' ) || 'eager',
					natural: img.naturalWidth + 'x' + img.naturalHeight,
				};
			} );
			var problems = rows.filter( function ( r ) { return 'ok' !== r.state; } );
			setReport( problems.length ? { rows: rows, problems: problems.length } : null );
		}

		useEffect(
			function () {
				var node = wrapperRef.current;
				setReport( null );
				// Settings → Block Editor → Preview diagnostics (off by default).
				if ( ! node || ! ( window.NahnuVideoEditor && window.NahnuVideoEditor.diagnostics ) ) {
					return;
				}
				// ServerSideRender fetches asynchronously; give it (and the
				// images) time to settle before judging, then re-check once
				// more in case something was slow.
				var t1 = setTimeout( function () { inspect( node ); }, 4000 );
				var t2 = setTimeout( function () { inspect( node ); }, 9000 );
				return function () {
					clearTimeout( t1 );
					clearTimeout( t2 );
				};
			},
			[ props.block, props.refreshTick, JSON.stringify( props.attributes ) ]
		);

		var version = ( window.NahnuVideoEditor && window.NahnuVideoEditor.version ) || '?';

		return el(
			'div',
			{ ref: wrapperRef, className: 'nahnu-preview-wrap' },
			report
				? el(
					C.Notice,
					{ status: 'warning', isDismissible: false, className: 'nahnu-preview-notice' },
					el( 'strong', {}, __( 'Some thumbnails are not showing in this preview.', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					' ',
					__( 'This only affects the editor preview, not the published page. States: "failed" = the browser asked and got an error (look the URL up in the Network tab: 403 = Pull Zone refused it, 404 = not in Bunny); "not requested" = the browser never fetched it; "loaded, hidden" = it loaded but has no visible size.', 'nahnu-video-for-bunny-stream-bunny-net' ),
					el(
						'ul',
						{ className: 'nahnu-preview-notice-list' },
						report.rows.map( function ( r, i ) {
							return el(
								'li',
								{ key: i },
								el( 'strong', {}, r.state ),
								' (' + r.size + ', loading=' + r.lazy + ', natural=' + r.natural + ') ',
								el( 'code', {}, r.src )
							);
						} )
					),
					el( 'p', { className: 'nahnu-preview-notice-meta' }, 'Nahnu Video ' + version )
				)
				: null,
			el( ServerSideRender, { key: 'preview-' + props.refreshTick, block: props.block, attributes: props.attributes } )
		);
	}

	/**
	 * The "Player" dropdown shared by all three blocks: site default,
	 * Bunny's iframe, or the Nahnu Player.
	 */
	function playerControl( attributes, setAttributes ) {
		return el( C.SelectControl, {
			label: __( 'Player', 'nahnu-video-for-bunny-stream-bunny-net' ),
			value: attributes.player || '',
			options: [
				{ label: __( 'Use site default', 'nahnu-video-for-bunny-stream-bunny-net' ), value: '' },
				{ label: __( 'Bunny player (iframe)', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'bunny' },
				{ label: __( 'Nahnu Player (on-page, brand colors)', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'nahnu' },
			],
			help: __( 'Applies to the published page. The editor preview always uses the Nahnu Player: it\'s there to show the layout, not to play videos (Settings → Block Editor).', 'nahnu-video-for-bunny-stream-bunny-net' ),
			onChange: function ( v ) { setAttributes( { player: v } ); },
		} );
	}

	/* =========================================================
	 * nahnu/video, single video block
	 * ========================================================= */

	registerBlockType( 'nahnu/video', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps();
			var pickerState = useState( false );
			var isPickerOpen = pickerState[ 0 ];
			var setPickerOpen = pickerState[ 1 ];
			var refreshTick = useRefreshTick();

			var inspector = el(
				InspectorControls,
				{},
				el(
					C.PanelBody,
					{ title: __( 'Video', 'nahnu-video-for-bunny-stream-bunny-net' ), initialOpen: true },
					el( C.Button, { variant: 'secondary', onClick: function () { setPickerOpen( true ); } },
						attributes.videoId ? __( 'Change Video', 'nahnu-video-for-bunny-stream-bunny-net' ) : __( 'Choose Video', 'nahnu-video-for-bunny-stream-bunny-net' )
					),
					attributes.videoId
						? el( 'p', { className: 'nahnu-selected-id' }, __( 'Selected ID:', 'nahnu-video-for-bunny-stream-bunny-net' ) + ' ' + attributes.videoId )
						: null
				),
				el(
					C.PanelBody,
					{ title: __( 'Overlay', 'nahnu-video-for-bunny-stream-bunny-net' ), initialOpen: false },
					el( C.TextControl, {
						label: __( 'Label (e.g. "NEW")', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.label,
						onChange: function ( v ) { setAttributes( { label: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Label position', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.labelPosition,
						options: [
							{ label: __( 'Top right', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'top-right' },
							{ label: __( 'Top left', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'top-left' },
						],
						onChange: function ( v ) { setAttributes( { labelPosition: v } ); },
					} ),
					el( 'div', { className: 'nahnu-color-row' },
						el( 'label', {}, __( 'Label background', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						el( 'input', {
							type: 'color',
							value: attributes.labelBg || '#4a7c3f',
							onChange: function ( e ) { setAttributes( { labelBg: e.target.value } ); },
						} ),
						el( C.Button, { variant: 'tertiary', isSmall: true, onClick: function () { setAttributes( { labelBg: '' } ); } }, __( 'Use default', 'nahnu-video-for-bunny-stream-bunny-net' ) )
					),
					el( 'div', { className: 'nahnu-color-row' },
						el( 'label', {}, __( 'Label text color', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
						el( 'input', {
							type: 'color',
							value: attributes.labelColor || '#ffffff',
							onChange: function ( e ) { setAttributes( { labelColor: e.target.value } ); },
						} ),
						el( C.Button, { variant: 'tertiary', isSmall: true, onClick: function () { setAttributes( { labelColor: '' } ); } }, __( 'Use default', 'nahnu-video-for-bunny-stream-bunny-net' ) )
					),
					el( C.TextControl, {
						label: __( 'Note', 'nahnu-video-for-bunny-stream-bunny-net' ),
						help: __( 'A short callout, e.g. "Updated for 2026".', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.note,
						onChange: function ( v ) { setAttributes( { note: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Note position', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.notePosition,
						options: [
							{ label: __( 'Top right', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'top-right' },
							{ label: __( 'Top left', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'top-left' },
							{ label: __( 'Bottom right', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'bottom-right' },
							{ label: __( 'Bottom left', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'bottom-left' },
							{ label: __( 'Bottom banner', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'bottom-banner' },
						],
						onChange: function ( v ) { setAttributes( { notePosition: v } ); },
					} )
				),
				el(
					C.PanelBody,
					{ title: __( 'Playback', 'nahnu-video-for-bunny-stream-bunny-net' ), initialOpen: false },
					playerControl( attributes, setAttributes ),
					el( C.SelectControl, {
						label: __( 'Autoplay', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.autoplay,
						options: [
							{ label: __( 'Use site default', 'nahnu-video-for-bunny-stream-bunny-net' ), value: '' },
							{ label: __( 'On', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'true' },
							{ label: __( 'Off', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'false' },
						],
						onChange: function ( v ) { setAttributes( { autoplay: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Preload', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.preload,
						options: [
							{ label: __( 'Use site default', 'nahnu-video-for-bunny-stream-bunny-net' ), value: '' },
							{ label: __( 'On', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'true' },
							{ label: __( 'Off', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'false' },
						],
						onChange: function ( v ) { setAttributes( { preload: v } ); },
					} )
				)
			);

			var body;
			if ( ! attributes.videoId ) {
				body = el(
					C.Placeholder,
					{
						icon: 'video-alt3',
						label: __( 'Nahnu Video', 'nahnu-video-for-bunny-stream-bunny-net' ),
						instructions: __( 'Choose a video from your Bunny Stream library.', 'nahnu-video-for-bunny-stream-bunny-net' ),
					},
					el( C.Button, { variant: 'primary', onClick: function () { setPickerOpen( true ); } }, __( 'Choose Video', 'nahnu-video-for-bunny-stream-bunny-net' ) )
				);
			} else {
				body = el( PreviewWithDiagnostics, { block: 'nahnu/video', attributes: attributes, refreshTick: refreshTick } );
			}

			return el(
				Fragment,
				{},
				inspector,
				el( 'div', blockProps, body ),
				isPickerOpen
					? el( VideoPickerModal, {
						onSelect: function ( id ) {
							setAttributes( { videoId: String( id ) } );
							setPickerOpen( false );
						},
						onClose: function () { setPickerOpen( false ); },
					} )
					: null
			);
		},
		save: function () {
			return null; // Dynamic block, output comes from render_callback in PHP.
		},
	} );

	/**
	 * Modal video picker: searches the plugin's lightweight REST
	 * endpoint (nahnu-video/v1/picker) rather than the full
	 * /wp/v2/nahnu_video endpoint, since a picker only needs id/title/
	 * thumbnail/duration, not full post content and links.
	 *
	 * Supports two modes: single-select (props.onSelect, used by the
	 * video block, picking closes the modal immediately) and
	 * multi-select (props.multiple + props.selectedIds + props.onToggle,
	 * used by the grid block's manual video-picking, clicking toggles
	 * a video in/out of the selection without closing, since picking
	 * several videos in one modal session is the whole point).
	 */
	function VideoPickerModal( props ) {
		var searchState = useState( '' );
		var search = searchState[ 0 ];
		var setSearch = searchState[ 1 ];

		var resultsState = useState( [] );
		var results = resultsState[ 0 ];
		var setResults = resultsState[ 1 ];

		var loadingState = useState( true );
		var isLoading = loadingState[ 0 ];
		var setLoading = loadingState[ 1 ];

		useEffect(
			function () {
				setLoading( true );
				var handle = setTimeout( function () {
					apiFetch( { path: '/nahnu-video/v1/picker?search=' + encodeURIComponent( search ) } )
						.then( function ( data ) {
							setResults( data );
							setLoading( false );
						} )
						.catch( function () {
							setLoading( false );
						} );
				}, 250 );
				return function () { clearTimeout( handle ); };
			},
			[ search ]
		);

		var selectedIds = ( props.selectedIds || [] ).map( String );

		var grid;
		if ( isLoading ) {
			grid = el( C.Spinner, {} );
		} else if ( ! results.length ) {
			grid = el( 'p', {}, __( 'No videos found. Try syncing your Bunny library from Settings.', 'nahnu-video-for-bunny-stream-bunny-net' ) );
		} else {
			grid = el(
				'div',
				{ className: 'nahnu-picker-grid' },
				results.map( function ( video ) {
					var isSelected = props.multiple && selectedIds.indexOf( String( video.id ) ) !== -1;
					return el(
						'button',
						{
							type: 'button',
							key: video.id,
							className: 'nahnu-picker-item' + ( isSelected ? ' is-selected' : '' ),
							onClick: function () {
								if ( props.multiple ) {
									props.onToggle( video );
								} else {
									props.onSelect( video.id );
								}
							},
						},
						video.thumbnail
							? el( 'img', { src: video.thumbnail, alt: '' } )
							: el(
								'span',
								{ className: 'nahnu-picker-noimg' },
								el(
									'svg',
									{ viewBox: '0 0 24 24', width: 22, height: 22, fill: 'none', stroke: 'currentColor', strokeWidth: 1.6, strokeLinecap: 'round', strokeLinejoin: 'round' },
									el( 'rect', { x: 3, y: 5, width: 18, height: 14, rx: 2 } ),
									el( 'path', { d: 'M9 5v14M15 5v14M3 10h4M3 14h4M17 10h4M17 14h4' } )
								)
							),
						el( 'span', { className: 'nahnu-picker-title' }, video.title || __( '(untitled)', 'nahnu-video-for-bunny-stream-bunny-net' ) )
					);
				} )
			);
		}

		return el(
			C.Modal,
			{ title: __( 'Choose a Video', 'nahnu-video-for-bunny-stream-bunny-net' ), onRequestClose: props.onClose, className: 'nahnu-video-picker-modal' },
			el( C.TextControl, {
				label: __( 'Search', 'nahnu-video-for-bunny-stream-bunny-net' ),
				value: search,
				onChange: setSearch,
				placeholder: __( 'Search by title…', 'nahnu-video-for-bunny-stream-bunny-net' ),
			} ),
			grid,
			props.multiple
				? el( C.Button, { variant: 'primary', onClick: props.onClose, style: { marginTop: '12px' } }, __( 'Done', 'nahnu-video-for-bunny-stream-bunny-net' ) )
				: null
		);
	}

	/* =========================================================
	 * Shared edit() factory for both grid-style blocks:
	 * nahnu/video-grid and nahnu/video-playlist. Both pick videos the
	 * exact same way (category/tag filter or manual multi-pick) and
	 * only differ in which block ServerSideRender previews and what
	 * the videos are eventually displayed as on the front end, so one
	 * factory avoids maintaining two near-identical 200-line edit()
	 * functions that would inevitably drift apart over time.
	 * ========================================================= */

	function makeGridStyleEdit( blockName, videosPanelTitle ) {
		return function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps();

			var pickerState = useState( false );
			var isPickerOpen = pickerState[ 0 ];
			var setPickerOpen = pickerState[ 1 ];

			var pickedMetaState = useState( [] ); // [{id, title, thumbnail}], hydrated titles for display only; the real data lives in attributes.videoIds.
			var pickedMeta = pickedMetaState[ 0 ];
			var setPickedMeta = pickedMetaState[ 1 ];

			var termsState = useState( { categories: [], tags: [] } );
			var terms = termsState[ 0 ];
			var setTerms = termsState[ 1 ];
			var refreshTick = useRefreshTick();

			useEffect( function () {
				apiFetch( { path: '/wp/v2/nahnu_video_category?per_page=100' } )
					.then( function ( data ) {
						setTerms( function ( prev ) {
							return { categories: data, tags: prev.tags };
						} );
					} )
					.catch( function () {} );
				apiFetch( { path: '/wp/v2/nahnu_video_tag?per_page=100' } )
					.then( function ( data ) {
						setTerms( function ( prev ) {
							return { categories: prev.categories, tags: data };
						} );
					} )
					.catch( function () {} );
			}, [] );

			// Hydrate titles/thumbnails for already-picked IDs, needed
			// when the block loads with videoIds already set (e.g.
			// reopening a saved post), since attributes only store IDs.
			useEffect(
				function () {
					var ids = ( attributes.videoIds || '' ).split( ',' ).filter( Boolean );
					if ( ! ids.length ) {
						setPickedMeta( [] );
						return;
					}
					if ( pickedMeta.length === ids.length && ids.every( function ( id ) { return pickedMeta.some( function ( m ) { return String( m.id ) === id; } ); } ) ) {
						return; // Already hydrated for this exact set.
					}
					// The plugin's own picker endpoint (not core's /wp/v2/nahnu_video)
					// so thumbnails come back signed for token-protected Pull Zones.
					apiFetch( { path: '/nahnu-video/v1/picker?include=' + ids.join( ',' ) } )
						.then( function ( posts ) {
							var meta = posts.map( function ( p ) {
								return {
									id: p.id,
									title: p.title || '(untitled)',
									thumbnail: p.thumbnail || '',
								};
							} );
							// Preserve the order stored in videoIds, not whatever order the REST API returned.
							meta.sort( function ( a, b ) { return ids.indexOf( String( a.id ) ) - ids.indexOf( String( b.id ) ); } );
							setPickedMeta( meta );
						} )
						.catch( function () {} );
				},
				[ attributes.videoIds ]
			);

			function toggleVideo( video ) {
				var ids = ( attributes.videoIds || '' ).split( ',' ).filter( Boolean );
				var idStr = String( video.id );
				var index = ids.indexOf( idStr );
				if ( index === -1 ) {
					ids.push( idStr );
				} else {
					ids.splice( index, 1 );
				}
				setAttributes( { videoIds: ids.join( ',' ) } );
			}

			function removeVideo( id ) {
				var ids = ( attributes.videoIds || '' ).split( ',' ).filter( function ( existing ) { return existing !== String( id ); } );
				setAttributes( { videoIds: ids.join( ',' ) } );
			}

			function columnPicker( label, attrKey ) {
				var buttons = [ 1, 2, 3, 4, 5, 6 ].map( function ( n ) {
					return el(
						C.Button,
						{
							key: n,
							isPressed: attributes[ attrKey ] === n,
							variant: attributes[ attrKey ] === n ? 'primary' : 'secondary',
							onClick: function () {
								var change = {};
								change[ attrKey ] = n;
								setAttributes( change );
							},
							className: 'nahnu-col-btn',
						},
						String( n )
					);
				} );
				return el(
					Fragment,
					{},
					el( 'p', { className: 'components-base-control__label' }, label ),
					el( C.ButtonGroup, { className: 'nahnu-col-group' }, buttons )
				);
			}

			var categoryOptions = [ { label: __( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ), value: '' } ].concat(
				terms.categories.map( function ( t ) { return { label: t.name, value: t.slug }; } )
			);
			var tagOptions = [ { label: __( 'Any', 'nahnu-video-for-bunny-stream-bunny-net' ), value: '' } ].concat(
				terms.tags.map( function ( t ) { return { label: t.name, value: t.slug }; } )
			);

			var sourcePanel = 'manual' === attributes.pickMode
				? el(
					Fragment,
					{},
					el( C.Button, { variant: 'secondary', onClick: function () { setPickerOpen( true ); } }, __( 'Manage Videos', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
					pickedMeta.length
						? el(
							'ul',
							{ className: 'nahnu-picked-video-list' },
							pickedMeta.map( function ( video ) {
								return el(
									'li',
									{ key: video.id },
									video.thumbnail ? el( 'img', { src: video.thumbnail, alt: '' } ) : null,
									el( 'span', {}, video.title ),
									el( C.Button, {
										icon: 'no-alt',
										label: __( 'Remove', 'nahnu-video-for-bunny-stream-bunny-net' ),
										isSmall: true,
										onClick: function () { removeVideo( video.id ); },
									} )
								);
							} )
						)
						: el( 'p', { className: 'nahnu-selected-id' }, __( 'No videos picked yet.', 'nahnu-video-for-bunny-stream-bunny-net' ) )
				)
				: el(
					Fragment,
					{},
					el( C.SelectControl, {
						label: __( 'Category', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.category,
						options: categoryOptions,
						onChange: function ( v ) { setAttributes( { category: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Tag', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.tag,
						options: tagOptions,
						onChange: function ( v ) { setAttributes( { tag: v } ); },
					} ),
					el( C.RangeControl, {
						label: __( 'Number of videos', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.count,
						min: 1,
						max: 60,
						onChange: function ( v ) { setAttributes( { count: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Order by', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.orderby,
						options: [
							{ label: __( 'Newest', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'date' },
							{ label: __( 'Title', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'title' },
							{ label: __( 'Most viewed', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'views' },
						],
						onChange: function ( v ) { setAttributes( { orderby: v } ); },
					} ),
					el( C.SelectControl, {
						label: __( 'Order', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.order,
						options: [
							{ label: __( 'Descending', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'DESC' },
							{ label: __( 'Ascending', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'ASC' },
						],
						onChange: function ( v ) { setAttributes( { order: v } ); },
					} )
				);

			var inspector = el(
				InspectorControls,
				{},
				el(
					C.PanelBody,
					{ title: videosPanelTitle, initialOpen: true },
					el( C.SelectControl, {
						label: __( 'Choose videos by', 'nahnu-video-for-bunny-stream-bunny-net' ),
						value: attributes.pickMode,
						options: [
							{ label: __( 'Category / tag', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'filter' },
							{ label: __( 'Pick specific videos', 'nahnu-video-for-bunny-stream-bunny-net' ), value: 'manual' },
						],
						onChange: function ( v ) { setAttributes( { pickMode: v } ); },
					} ),
					sourcePanel
				),
				el(
					C.PanelBody,
					{ title: __( 'Responsive Columns', 'nahnu-video-for-bunny-stream-bunny-net' ), initialOpen: true },
					columnPicker( __( 'Desktop', 'nahnu-video-for-bunny-stream-bunny-net' ), 'columns' ),
					columnPicker( __( 'Tablet', 'nahnu-video-for-bunny-stream-bunny-net' ), 'columnsTablet' ),
					columnPicker( __( 'Mobile', 'nahnu-video-for-bunny-stream-bunny-net' ), 'columnsMobile' )
				),
				el(
					C.PanelBody,
					{ title: __( 'Playback', 'nahnu-video-for-bunny-stream-bunny-net' ), initialOpen: false },
					playerControl( attributes, setAttributes )
				)
			);

			// [bunny_grid]/[bunny_playlist]'s "ids" param and this block's
			// render_callback both expect the same comma-string shape, so
			// no conversion is needed going into ServerSideRender.
			var previewAttributes = Object.assign( {}, attributes );

			return el(
				Fragment,
				{},
				inspector,
				el( 'div', blockProps, el( PreviewWithDiagnostics, { block: blockName, attributes: previewAttributes, refreshTick: refreshTick } ) ),
				isPickerOpen
					? el( VideoPickerModal, {
						multiple: true,
						selectedIds: ( attributes.videoIds || '' ).split( ',' ).filter( Boolean ),
						onToggle: toggleVideo,
						onClose: function () { setPickerOpen( false ); },
					} )
					: null
			);
		};
	}

	/* =========================================================
	 * nahnu/video-grid, grid block
	 * ========================================================= */

	registerBlockType( 'nahnu/video-grid', {
		edit: makeGridStyleEdit( 'nahnu/video-grid', __( 'Videos', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
		save: function () {
			return null;
		},
	} );

	/* =========================================================
	 * nahnu/video-playlist, one live main player + a click-to-switch
	 * thumbnail grid below it, sharing this exact same picker UI
	 * ========================================================= */

	registerBlockType( 'nahnu/video-playlist', {
		edit: makeGridStyleEdit( 'nahnu/video-playlist', __( 'Playlist Videos', 'nahnu-video-for-bunny-stream-bunny-net' ) ),
		save: function () {
			return null;
		},
	} );
} )( window.wp );
