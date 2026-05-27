/* global pppeBlock */
/**
 * Block Editor — Secure Draft Preview Links
 */
( function ( $ ) {
	'use strict';

	var el          = wp.element.createElement;
	var Fragment    = wp.element.Fragment;
	var __          = wp.i18n.__;
	var useState    = wp.element.useState;
	var useEffect   = wp.element.useEffect;
	var useRef      = wp.element.useRef;
	var useSelect   = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;

	var registerPlugin        = wp.plugins.registerPlugin;
	var PluginPostStatusInfo  = wp.editPost.PluginPostStatusInfo;
	var PluginPreviewMenuItem = ( wp.editor && wp.editor.PluginPreviewMenuItem ) || null;

	var CheckboxControl = wp.components.CheckboxControl;
	var TextControl     = wp.components.TextControl;
	var SelectControl   = wp.components.SelectControl;
	var Button          = wp.components.Button;
	var ExternalLink    = wp.components.ExternalLink;
	var Spinner         = wp.components.Spinner;
	var Notice          = wp.components.Notice;

	var seed = window.pppeBlock || {};

	/* ── Copy icon SVG ───────────────────────────────────────────────── */
	var ICON_COPY = el( 'svg', {
		xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24',
		width: 18, height: 18, fill: 'currentColor', 'aria-hidden': 'true',
	},
		el( 'path', { d: 'M16 1H4C2.9 1 2 1.9 2 3v14h2V3h12V1zm3 4H8C6.9 5 6 5.9 6 7v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z' } )
	);

	/* ── Helpers ─────────────────────────────────────────────────────── */
	function fmtDate( date ) {
		return date.toLocaleString( undefined, {
			year: 'numeric', month: 'short', day: 'numeric',
			hour: '2-digit', minute: '2-digit',
		} );
	}

	function calcExpiryDisplay( type, created, days, hours, minutes ) {
		if ( 'always' === type ) {
			return __( 'Preview will never expire', 'secure-draft-preview-links' );
		}
		if ( 'expired' === type ) {
			return __( 'Preview is expired — link no longer works', 'secure-draft-preview-links' );
		}
		if ( '48hours' === type ) {
			var base        = created > 0 ? created * 1000 : Date.now();
			var exp48       = new Date( base + 48 * 3600 * 1000 );
			var remaining48 = exp48.getTime() - Date.now();
			if ( remaining48 <= 0 ) {
				return __( 'Expired', 'secure-draft-preview-links' );
			}
			var h48 = Math.floor( remaining48 / 3600000 );
			var m48 = Math.floor( ( remaining48 % 3600000 ) / 60000 );
			var tl  = h48 > 0
				? h48 + 'h ' + m48 + 'm ' + __( 'remaining', 'secure-draft-preview-links' )
				: m48 + 'm ' + __( 'remaining', 'secure-draft-preview-links' );
			return __( 'Expires on:', 'secure-draft-preview-links' ) + ' ' + fmtDate( exp48 ) + ' (' + tl + ')';
		}
		if ( 'custom' === type ) {
			var d  = parseInt( days,    10 ) || 0;
			var h  = parseInt( hours,   10 ) || 0;
			var m  = parseInt( minutes, 10 ) || 0;
			var ms = ( d * 86400 + h * 3600 + m * 60 ) * 1000;
			if ( ms <= 0 ) { return null; }
			var expDate  = new Date( Date.now() + ms );
			var totalH   = Math.floor( ms / 3600000 );
			var remM     = Math.floor( ( ms % 3600000 ) / 60000 );
			var remLabel = totalH > 0
				? totalH + 'h ' + remM + 'm ' + __( 'remaining', 'secure-draft-preview-links' )
				: remM + 'm ' + __( 'remaining', 'secure-draft-preview-links' );
			return __( 'Expires on:', 'secure-draft-preview-links' ) + ' ' + fmtDate( expDate ) + ' (' + remLabel + ')';
		}
		return '';
	}

	function ajaxPost( action, postId, nonce, extra, done, fail ) {
		$.post(
			seed.ajaxUrl,
			$.extend( { action: action, post_id: postId, nonce: nonce }, extra ),
			done
		).fail( fail || function () {} );
	}

	/* ── Component ───────────────────────────────────────────────────── */
	function PPPEPanel() {
		var postId = useSelect( function ( s ) {
			return s( 'core/editor' ).getCurrentPostId();
		} );
		var postStatus = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostAttribute( 'status' );
		} );
		var postType = useSelect( function ( s ) {
			return s( 'core/editor' ).getEditedPostAttribute( 'type' );
		} );
		var isViewable = useSelect( function ( s ) {
			var t = s( 'core' ).getPostType( postType );
			return t ? !! t.viewable : false;
		} );

		var createNotice = useDispatch( 'core/notices' ).createNotice;

		var [ enabled,     setEnabled     ] = useState( !! seed.enabled );
		var [ previewUrl,  setPreviewUrl  ] = useState( seed.previewUrl  || '' );
		var [ expiryType,  setExpiryType  ] = useState( seed.expiryType  || '48hours' );
		var [ created,     setCreated     ] = useState( seed.created     || 0 );
		var [ days,        setDays        ] = useState( function () {
			// Seed from stored custom expiry timestamp.
			if ( seed.expiryType === 'custom' && seed.expiryTs > 0 ) {
				var rem = Math.max( 0, seed.expiryTs - Math.floor( Date.now() / 1000 ) );
				return Math.floor( rem / 86400 );
			}
			return 0;
		} );
		var [ hours,       setHours       ] = useState( function () {
			if ( seed.expiryType === 'custom' && seed.expiryTs > 0 ) {
				var rem = Math.max( 0, seed.expiryTs - Math.floor( Date.now() / 1000 ) ) % 86400;
				return Math.floor( rem / 3600 );
			}
			// Default 48 for non-custom types so the input is pre-filled when switching.
			return seed.expiryType === 'custom' ? 0 : 48;
		} );
		var [ minutes,     setMinutes     ] = useState( function () {
			if ( seed.expiryType === 'custom' && seed.expiryTs > 0 ) {
				var rem = Math.max( 0, seed.expiryTs - Math.floor( Date.now() / 1000 ) ) % 3600;
				return Math.floor( rem / 60 );
			}
			return 0;
		} );
		var [ loading,     setLoading     ] = useState( false );
		var [ dhmError,    setDhmError    ] = useState( false );
		var [ savedMsg,    setSavedMsg    ] = useState( '' );
		var [ confirm,     setConfirm     ] = useState( null ); // 'regen' | 'disable' | null

		var prevSaving = useRef( false );
		var savedTimer = useRef( null );
		var nonce      = seed.nonce || '';

		/* When post becomes published/private/trashed, clear enabled state reactively. */
		useEffect( function () {
			if ( isDisabled && enabled ) {
				setEnabled( false );
				setPreviewUrl( '' );
				setSavedMsg( '' );
				setConfirm( null );
			}
		} );

		var isDisabled = ! isViewable ||
			[ 'publish', 'private', 'trash', 'auto-draft' ].indexOf( postStatus ) !== -1;

		if ( ! isViewable ) { return null; }

		/* ── Helpers ── */
		function showSaved( msg ) {
			setSavedMsg( msg );
			if ( savedTimer.current ) { clearTimeout( savedTimer.current ); }
			savedTimer.current = setTimeout( function () { setSavedMsg( '' ); }, 3500 );
		}

		function saveExpiry( type, d, h, m ) {
			if ( ! enabled ) { return; }
			var extra = { expiry_type: type };
			if ( 'custom' === type ) {
				extra.days    = parseInt( d, 10 ) || 0;
				extra.hours   = parseInt( h, 10 ) || 0;
				extra.minutes = parseInt( m, 10 ) || 0;
			}
			ajaxPost( 'pppe_save_expiry', postId, nonce, extra );
		}

		/* ── Actions ── */
		function doEnable( pid ) {
			setLoading( true );
			ajaxPost( 'pppe_toggle', pid, nonce, { checked: 'true' }, function ( res ) {
				setLoading( false );
				if ( res.success ) {
					setEnabled( true );
					setPreviewUrl( ( res.data && res.data.preview_url ) || '' );
					setCreated( ( res.data && res.data.created ) || 0 );
					createNotice( 'info',
						__( 'Public preview enabled.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				} else {
					createNotice( 'error',
						__( 'Could not enable preview. Please try again.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				}
			}, function () {
				setLoading( false );
				createNotice( 'error',
					__( 'Request failed. Please check your connection.', 'secure-draft-preview-links' ),
					{ isDismissible: true, type: 'snackbar' }
				);
			} );
		}

		function doDisable() {
			setConfirm( null );
			setLoading( true );
			ajaxPost( 'pppe_toggle', postId, nonce, { checked: 'false' }, function ( res ) {
				setLoading( false );
				if ( res.success ) {
					setEnabled( false );
					setPreviewUrl( '' );
					setDhmError( false );
					setSavedMsg( '' );
					createNotice( 'info',
						__( 'Preview link removed.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				}
			}, function () {
				setLoading( false );
				createNotice( 'error',
					__( 'Request failed. Please check your connection.', 'secure-draft-preview-links' ),
					{ isDismissible: true, type: 'snackbar' }
				);
			} );
		}

		function doRegenerate() {
			setConfirm( null );
			setLoading( true );
			ajaxPost( 'pppe_regenerate', postId, nonce, {}, function ( res ) {
				setLoading( false );
				if ( res.success && res.data && res.data.preview_url ) {
					setPreviewUrl( res.data.preview_url );
					// Only reset created for 48h type — other types use absolute timestamps.
					if ( expiryType === '48hours' ) {
						setCreated( Math.floor( Date.now() / 1000 ) );
					}
					createNotice( 'info',
						__( 'New link generated. Anyone with the old link can no longer access the preview.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				} else {
					createNotice( 'error',
						__( 'Could not generate new link. Please try again.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				}
			}, function () {
				setLoading( false );
				createNotice( 'error',
					__( 'Request failed. Please check your connection.', 'secure-draft-preview-links' ),
					{ isDismissible: true, type: 'snackbar' }
				);
			} );
		}

		function onCheckboxChange( checked ) {
			if ( isDisabled ) { return; }
			if ( checked ) {
				setConfirm( null );
				doEnable( postId );
			} else {
				setConfirm( 'disable' );
			}
		}

		function onExpiryTypeChange( value ) {
			setExpiryType( value );
			setDhmError( false );
			if ( 'expired' === value ) {
				saveExpiry( value, 0, 0, 0 );
				showSaved( __( 'Preview expired. Link no longer works.', 'secure-draft-preview-links' ) );
				return;
			}
			if ( 'custom' === value ) {
				var d = parseInt( days,    10 ) || 0;
				var h = parseInt( hours,   10 ) || 0;
				var m = parseInt( minutes, 10 ) || 0;
				// Only default to 48h if all fields are genuinely empty (first switch).
				if ( d === 0 && h === 0 && m === 0 ) {
					h = 48;
					setHours( 48 );
				}
				saveExpiry( value, d, h, m );
			} else {
				saveExpiry( value, days, hours, minutes );
			}
			showSaved( __( 'Expiry setting saved.', 'secure-draft-preview-links' ) );
		}

		function onDhmChange( field, val ) {
			var d = days, h = hours, m = minutes;
			if ( 'days'    === field ) { d = val; setDays( val );    }
			if ( 'hours'   === field ) { h = val; setHours( val );   }
			if ( 'minutes' === field ) { m = val; setMinutes( val ); }

			var total = ( parseInt( d, 10 ) || 0 ) * 86400
				+ ( parseInt( h, 10 ) || 0 ) * 3600
				+ ( parseInt( m, 10 ) || 0 ) * 60;

			if ( total <= 0 ) {
				setDhmError( true );
				return;
			}
			setDhmError( false );
			saveExpiry( expiryType, d, h, m );
			showSaved( __( 'Expiry time saved.', 'secure-draft-preview-links' ) );
		}

		function onCopy() {
			if ( ! previewUrl ) { return; }
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( previewUrl ).then( function () {
					createNotice( 'info',
						__( 'Preview link copied to clipboard.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				} ).catch( function () {
					createNotice( 'error',
						__( 'Could not copy — please copy the URL manually.', 'secure-draft-preview-links' ),
						{ isDismissible: true, type: 'snackbar' }
					);
				} );
			}
		}

		/* ── Derived values ── */
		var effDays    = parseInt( days,    10 ) || 0;
		var effHours   = parseInt( hours,   10 ) || 0;
		var effMinutes = parseInt( minutes, 10 ) || 0;
		// Only apply the 48h default when first switching to custom (no error, all zero).
		// Don't override during editing — let the user's actual input show.
		if ( expiryType === 'custom' && ! dhmError && effDays === 0 && effHours === 0 && effMinutes === 0 && seed.expiryType !== 'custom' ) {
			effHours = 48;
		}

		var expiryDisplay = calcExpiryDisplay( expiryType, created, effDays, effHours, effMinutes ) || '';

		/* ── Render ── */
		return el( Fragment, null,

			PluginPreviewMenuItem && enabled && previewUrl
				? el( PluginPreviewMenuItem, { href: previewUrl, target: '_blank' },
					__( 'Open public preview', 'secure-draft-preview-links' )
				  )
				: null,

			el( PluginPostStatusInfo, { className: 'pppe-status-info' },

				el( 'div', { className: 'pppe-separator pppe-separator--top' } ),

				/* Checkbox row */
				el( 'div', { className: 'pppe-checkbox-row' },
					loading
						? el( 'div', { className: 'pppe-spinner-inline' }, el( Spinner ) )
						: el( CheckboxControl, {
							label:    __( 'Enable public preview', 'secure-draft-preview-links' ),
							checked:  enabled,
							disabled: isDisabled,
							onChange: onCheckboxChange,
							__nextHasNoMarginBottom: true,
						} ),
					isDisabled && ! loading
						? el( 'span', { className: 'pppe-disabled-hint' },
							'auto-draft' === postStatus
								? __( 'Save the post as a draft first', 'secure-draft-preview-links' )
								: __( 'Not available for published posts', 'secure-draft-preview-links' )
						  )
						: null
				),

				savedMsg
					? el( 'p', { className: 'pppe-inline-msg pppe-inline-msg--saved' }, savedMsg )
					: null,

				/* ── Disable confirm bar — shown below checkbox ── */
				confirm === 'disable'
					? el( 'div', { className: 'pppe-confirm-bar', style: { width: '100%' } },
						el( 'p', { className: 'pppe-confirm-msg' },
							__( 'Stop sharing? The preview link will be removed and anyone with it will lose access.', 'secure-draft-preview-links' )
						),
						el( 'div', { className: 'pppe-confirm-actions' },
							el( Button, {
								variant:       'primary',
								size:          'small',
								isDestructive: true,
								onClick:       doDisable,
							}, __( 'Yes, stop sharing', 'secure-draft-preview-links' ) ),
							el( Button, {
								variant: 'tertiary',
								size:    'small',
								onClick: function () {
									setConfirm( null );
									setEnabled( true );
								},
							}, __( 'Cancel', 'secure-draft-preview-links' ) )
						)
					  )
					: null,

				/* Enabled content */
				! loading && enabled
					? el( 'div', { className: 'pppe-enabled-content' },

						/* URL code box + copy button + open link — all one row */
						el( 'div', { className: 'pppe-url-box-row' },
							el( 'code', {
								className: 'pppe-url-code',
								onClick:   function ( e ) { e.target.parentNode.querySelector( '.pppe-url-code' ) && window.getSelection().selectAllChildren( e.target ); },
							}, previewUrl ),
							el( 'div', { className: 'pppe-url-box-actions' },
								el( Button, {
									className:   'pppe-url-action-btn',
									label:       __( 'Copy the preview URL', 'secure-draft-preview-links' ),
									showTooltip: true,
									onClick:     onCopy,
									size:        'small',
									icon:        ICON_COPY,
								} ),
								el( 'a', {
									href:      previewUrl,
									target:    '_blank',
									rel:       'noopener noreferrer',
									className: 'pppe-url-action-btn pppe-url-open-btn',
									title:     __( 'Open preview', 'secure-draft-preview-links' ),
								},
									el( 'span', { className: 'dashicons dashicons-external', 'aria-hidden': 'true' } )
								)
							)
						),

						/* Description below the box */
						el( 'p', { className: 'pppe-url-description' },
							__( 'Copy and share the preview URL.', 'secure-draft-preview-links' )
						),

						/* Generate new link — underlined text, same as classic editor */
						el( Button, {
							variant:   'tertiary',
							size:      'small',
							className: 'pppe-regen-btn pppe-text-btn-block btn',
							onClick:   function () { setConfirm( 'regen' ); },
							disabled:  loading,
						}, __( 'Generate new link', 'secure-draft-preview-links' ) ),

						/* Confirm bar for regenerate — shown directly below the button */
						confirm === 'regen'
							? el( 'div', { className: 'pppe-confirm-bar', style: { width: '100%' } },
								el( 'p', { className: 'pppe-confirm-msg' },
									__( 'Generate a new link? The current link will stop working immediately.', 'secure-draft-preview-links' )
								),
								el( 'div', { className: 'pppe-confirm-actions' },
									el( Button, {
										variant: 'primary',
										size:    'small',
										onClick: doRegenerate,
									}, __( 'Yes, generate new link', 'secure-draft-preview-links' ) ),
									el( Button, {
										variant: 'tertiary',
										size:    'small',
										onClick: function () { setConfirm( null ); },
									}, __( 'Cancel', 'secure-draft-preview-links' ) )
								)
							  )
							: null,

						/* Expiry section */
						el( 'div', { className: 'pppe-expiry-section' },

							el( SelectControl, {
								label:   __( 'Preview expiration', 'secure-draft-preview-links' ),
								value:   expiryType,
								options: [
									{ label: __( '48 hours',              'secure-draft-preview-links' ), value: '48hours' },
									{ label: __( 'Always available',      'secure-draft-preview-links' ), value: 'always'  },
									{ label: __( 'Custom time',           'secure-draft-preview-links' ), value: 'custom'  },
									{ label: __( 'Expired (disable now)', 'secure-draft-preview-links' ), value: 'expired' },
								],
								onChange: onExpiryTypeChange,
								__nextHasNoMarginBottom: true,
							} ),

							expiryDisplay && expiryType !== 'custom'
								? el( 'p', { className: 'pppe-expiry-display' + ( 'expired' === expiryType ? ' pppe-expiry-display--expired' : '' ) }, expiryDisplay )
								: null,

							expiryType === 'custom'
								? el( 'div', null,
									el( 'div', { className: 'pppe-dhm-row' },
										el( 'div', { className: 'pppe-dhm-field' },
											el( 'label', { htmlFor: 'pppe-days', className: 'pppe-dhm-label' },
												__( 'Days', 'secure-draft-preview-links' )
											),
											el( 'input', {
												id: 'pppe-days', type: 'number',
												className: 'pppe-dhm-input' + ( dhmError ? ' pppe-dhm-input--error' : '' ),
												min: 0, value: effDays,
												onChange: function ( e ) { onDhmChange( 'days', e.target.value ); },
											} )
										),
										el( 'div', { className: 'pppe-dhm-field' },
											el( 'label', { htmlFor: 'pppe-hours', className: 'pppe-dhm-label' },
												__( 'Hours', 'secure-draft-preview-links' )
											),
											el( 'input', {
												id: 'pppe-hours', type: 'number',
												className: 'pppe-dhm-input' + ( dhmError ? ' pppe-dhm-input--error' : '' ),
												min: 0, max: 23, value: effHours,
												onChange: function ( e ) { onDhmChange( 'hours', e.target.value ); },
											} )
										),
										el( 'div', { className: 'pppe-dhm-field' },
											el( 'label', { htmlFor: 'pppe-minutes', className: 'pppe-dhm-label' },
												__( 'Minutes', 'secure-draft-preview-links' )
											),
											el( 'input', {
												id: 'pppe-minutes', type: 'number',
												className: 'pppe-dhm-input' + ( dhmError ? ' pppe-dhm-input--error' : '' ),
												min: 0, max: 59, value: effMinutes,
												onChange: function ( e ) { onDhmChange( 'minutes', e.target.value ); },
											} )
										)
									),
									dhmError
										? el( Notice, {
											status: 'warning', isDismissible: false,
											className: 'pppe-dhm-notice',
										}, __( 'Please enter at least one value, or switch to "48 hours" to use the default.', 'secure-draft-preview-links' ) )
										: null,
									! dhmError && expiryDisplay
										? el( 'p', { className: 'pppe-expiry-display' }, expiryDisplay )
										: null
								)
								: null
						)
					)
					: null,

				el( 'div', { className: 'pppe-separator pppe-separator--bottom' } )
			)
		);
	}

	registerPlugin( 'pppe-block-editor', { render: PPPEPanel } );

}( window.jQuery ) );
