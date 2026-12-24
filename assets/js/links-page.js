/* global pppeLinksPage, jQuery */
/**
 * Preview Links admin page — JS
 */
( function ( $, cfg ) {
	'use strict';

	var $toast        = null;
	var $overlay      = null;
	var pendingAction = null;

	$( function () {
		$toast   = $( '#pppe-toast' );
		$overlay = $( '#pppe-dialog-overlay' );

		// ── Dialog: confirm ───────────────────────────────────────────
		$overlay.on( 'click', '#pppe-dialog-confirm', function () {
			var action = pendingAction;
			hideDialog();
			if ( ! action ) { return; }
			if ( 'regen'  === action.type ) { doRegenerate( action ); }
			if ( 'remove' === action.type ) { doRemove( action ); }
		} );

		$overlay.on( 'click', '#pppe-dialog-cancel', hideDialog );
		$overlay.on( 'click', function ( e ) {
			if ( $( e.target ).is( $overlay ) ) { hideDialog(); }
		} );
		$( document ).on( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && $overlay.is( ':visible' ) ) { hideDialog(); }
		} );


		// ── QR modal ─────────────────────────────────────────────────
		var $qrOverlay = $( '#pppe-qr-overlay' );

		$qrOverlay.on( 'click', '#pppe-qr-close', hideQrModal );
		$qrOverlay.on( 'click', function ( e ) {
			if ( $( e.target ).is( $qrOverlay ) ) { hideQrModal(); }
		} );
		$( document ).on( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && $qrOverlay.is( ':visible' ) ) { hideQrModal(); }
		} );

		// ── Share dropdown toggle ─────────────────────────────────────
		$( document ).on( 'click', '.pppe-btn-share-toggle', function ( e ) {
			e.stopPropagation();
			var $menu = $( this ).siblings( '.pppe-share-menu' );
			var isOpen = $menu.is( ':visible' );
			// Close all open menus.
			$( '.pppe-share-menu' ).hide();
			if ( ! isOpen ) {
				$menu.show();
			}
		} );

		// Close all share menus on outside click.
		$( document ).on( 'click', function () {
			$( '.pppe-share-menu' ).hide();
		} );

		// Close all share menus on Escape.
		$( document ).on( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) { $( '.pppe-share-menu' ).hide(); }
		} );

		// Prevent clicks inside the menu from closing it.
		$( document ).on( 'click', '.pppe-share-menu', function ( e ) {
			e.stopPropagation();
		} );
		// Download: pull PNG data from canvas, trigger browser save.
		$qrOverlay.on( 'click', '#pppe-qr-download', function () {
			var canvas = document.getElementById( 'pppe-qr-canvas' );
			if ( ! canvas ) { return; }
			var dataUrl = canvas.toDataURL( 'image/png' );
			var a = document.createElement( 'a' );
			a.href     = dataUrl;
			var title = $qrOverlay.find( '#pppe-qr-title' ).text().trim();
			var safeName = title
				? title.replace( /[^a-z0-9\-_\s]/gi, '' ).trim().replace( /\s+/g, '-' ).substring( 0, 50 )
				: '';
			a.download = ( safeName ? safeName + '-qr' : 'preview-qr' ) + '.png';
			document.body.appendChild( a );
			a.click();
			document.body.removeChild( a );
		} );

		// ── Row events — delegated ────────────────────────────────────
		$( document )
			.on( 'click', '.pppe-btn-copy', function () {
				var url  = $( this ).data( 'url' );
				var $btn = $( this );
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( url )
						.then( function () { flashBtn( $btn ); toast( cfg.i18n.copied, 'success' ); } )
						.catch( function () { legacyCopy( url, $btn ); } );
				} else {
					legacyCopy( url, $btn );
				}
			} )
			.on( 'focus', '.pppe-url-field', function () { this.select(); } )
			.on( 'click', '.pppe-btn-regen', function () {
				var $btn = $( this );
				pendingAction = {
					type:   'regen',
					postId: $btn.data( 'post-id' ),
					$btn:   $btn,
					$row:   $btn.closest( 'tr' ),
				};
				showDialog( cfg.i18n.regenTitle, cfg.i18n.regenBody, cfg.i18n.regenConfirm, 'primary' );
			} )
			.on( 'click', '.pppe-btn-remove', function () {
				var $btn = $( this );
				pendingAction = {
					type:   'remove',
					postId: $btn.data( 'post-id' ),
					$btn:   $btn,
					$row:   $btn.closest( 'tr' ),
				};
				showDialog( cfg.i18n.removeTitle, cfg.i18n.removeBody, cfg.i18n.removeConfirm, 'danger' );
			} )

			// ── QR code button ────────────────────────────────────────
			.on( 'click', '.pppe-btn-qr', function () {
				var $btn  = $( this );
				var url   = $btn.data( 'url' );
				var title = $btn.data( 'title' );
				// Close any open share menus before showing the QR modal.
				$( '.pppe-share-menu' ).hide();
				$( '.pppe-btn-share-toggle' ).attr( 'aria-expanded', 'false' );
				$qrOverlay.find( '#pppe-qr-title' ).text( title );
				$qrOverlay.show();
				pppeDrawQR( document.getElementById( 'pppe-qr-canvas' ), url, 256 );
			} )

			// ── Edit expiry: open panel ───────────────────────────────
			.on( 'click', '.pppe-btn-edit-expiry', function () {
				var postId = $( this ).data( 'post-id' );
				var $panel = $( '#pppe-expiry-panel-' + postId );
				// Close any other open panels first.
				$( '.pppe-expiry-panel' ).not( $panel ).hide();
				$( '.pppe-row' ).removeClass( 'is-editing' );
				$panel.toggle();
				if ( $panel.is( ':visible' ) ) {
					$panel.prev( 'tr' ).addClass( 'is-editing' );
					updateExpiryPreview( $panel );
				}
			} )

			// ── Edit expiry: cancel ───────────────────────────────────
			.on( 'click', '.pppe-btn-cancel-expiry', function ( e ) {
				e.preventDefault();
				var postId = $( this ).data( 'post-id' );
				$( '#pppe-expiry-panel-' + postId ).hide();
				$( '.pppe-row' ).removeClass( 'is-editing' );
			} )

			// ── Edit expiry: type select change ───────────────────────
			.on( 'change', '.pppe-expiry-type-select', function () {
				var $panel = $( this ).closest( '.pppe-expiry-panel-inner' );
				var type   = $( this ).val();
				if ( 'custom' === type ) {
					$panel.find( '.pppe-expiry-custom-fields' ).show();
				} else {
					$panel.find( '.pppe-expiry-custom-fields' ).hide();
				}
				updateExpiryPreview( $panel.closest( 'tr' ) );
			} )

			// ── Edit expiry: duration input change ────────────────────
			.on( 'input change', '.pppe-duration-days, .pppe-duration-hours, .pppe-duration-minutes', function () {
				var $panel = $( this ).closest( 'tr' );
				updateExpiryPreview( $panel );
			} )

			// ── Edit expiry: save ─────────────────────────────────────
			.on( 'click', '.pppe-btn-save-expiry', function () {
				var $btn      = $( this );
				var postId    = $btn.data( 'post-id' );
				var $panel    = $( '#pppe-expiry-panel-' + postId );
				var type      = $panel.find( '.pppe-expiry-type-select' ).val();
				var $dataRow  = $panel.prev( 'tr' );

				var data = {
					action:      'pppe_page_update_expiry',
					post_id:     postId,
					nonce:       cfg.nonce,
					expiry_type: type,
				};

				if ( 'custom' === type ) {
					data.days    = $panel.find( '.pppe-duration-days' ).val()    || 0;
					data.hours   = $panel.find( '.pppe-duration-hours' ).val()   || 0;
					data.minutes = $panel.find( '.pppe-duration-minutes' ).val() || 0;
				}

				$btn.prop( 'disabled', true );

				$.post( cfg.ajaxUrl, data )
					.done( function ( res ) {
						if ( res.success ) {
							$panel.hide();
							$dataRow.removeClass( 'is-editing' );
							var currentTab = new URLSearchParams( window.location.search ).get( 'tab' ) || 'active';
							if ( res.data.is_expired && currentTab === 'active' ) {
								// Row is now expired — remove from active tab, update counts.
								$dataRow.fadeOut( 300, function () {
									$( this ).remove();
									$panel.remove();
									var $activeCount = $( '.nav-tab:first .pppe-tab-count' );
									var activeN = parseInt( $activeCount.text(), 10 );
									if ( ! isNaN( activeN ) && activeN > 0 ) {
										$activeCount.text( activeN - 1 );
									}
									var $expiredCount = $( '.nav-tab:last .pppe-tab-count' );
									var expiredN = parseInt( $expiredCount.text(), 10 );
									if ( ! isNaN( expiredN ) ) {
										$expiredCount.text( expiredN + 1 );
									}
									updateEmptyState();
								} );
								toast( cfg.i18n.expirySaved, 'success' );
							} else if ( ! res.data.is_expired && currentTab === 'expired' ) {
								// Row is now active — remove from expired tab, update counts.
								$dataRow.fadeOut( 300, function () {
									$( this ).remove();
									$panel.remove();
									var $expiredCount = $( '.nav-tab:last .pppe-tab-count' );
									var expiredN = parseInt( $expiredCount.text(), 10 );
									if ( ! isNaN( expiredN ) && expiredN > 0 ) {
										$expiredCount.text( expiredN - 1 );
									}
									var $activeCount = $( '.nav-tab:first .pppe-tab-count' );
									var activeN = parseInt( $activeCount.text(), 10 );
									if ( ! isNaN( activeN ) ) {
										$activeCount.text( activeN + 1 );
									}
									updateEmptyState();
								} );
								toast( cfg.i18n.expirySaved, 'success' );
							} else {
								// Same tab — update label and bar in place.
								$dataRow.find( '.pppe-expiry-label' ).text( res.data.expiry_label );
								$dataRow.attr( 'data-expiry-ts', res.data.expiry_ts );
								updateExpiryBar( $dataRow, res.data.expiry_ts );
								toast( cfg.i18n.expirySaved, 'success' );
							}
						} else {
							toast( cfg.i18n.updateFailed, 'error' );
						}
						$btn.prop( 'disabled', false );
					} )
					.fail( function () {
						toast( cfg.i18n.updateFailed, 'error' );
						$btn.prop( 'disabled', false );
					} );
			} );
	} );

	// ── Actions ───────────────────────────────────────────────────────

	function doRegenerate( action ) {
		action.$btn.prop( 'disabled', true );

		$.post( cfg.ajaxUrl, {
			action:  'pppe_page_regenerate',
			post_id: action.postId,
			nonce:   cfg.nonce,
		} ).done( function ( res ) {
			if ( res.success ) {
				var newUrl = res.data.preview_url;
				action.$row.find( '.pppe-url-field' ).val( newUrl );
				action.$row.find( '.pppe-btn-copy' ).data( 'url', newUrl );
				action.$row.find( '.pppe-expiry-label' ).text( res.data.expiry_label );
				action.$row.find( '.pppe-btn-open' ).attr( 'href', newUrl );
				updateShareLinks( action.$row, newUrl );
				toast( cfg.i18n.regenerated, 'success' );
			} else {
				toast( cfg.i18n.error, 'error' );
			}
			action.$btn.prop( 'disabled', false );
		} ).fail( function () {
			toast( cfg.i18n.error, 'error' );
			action.$btn.prop( 'disabled', false );
		} );
	}

	function doRemove( action ) {
		action.$btn.prop( 'disabled', true );

		$.post( cfg.ajaxUrl, {
			action:  'pppe_page_remove',
			post_id: action.postId,
			nonce:   cfg.nonce,
		} ).done( function ( res ) {
			if ( res.success ) {
				// Also remove adjacent expiry panel if present.
				var $panel = action.$row.next( '.pppe-expiry-panel' );
				action.$row.fadeOut( 250, function () {
					$( this ).remove();
					$panel.remove();
					updateEmptyState();
				} );
				toast( cfg.i18n.removed, 'success' );
			} else {
				toast( cfg.i18n.error, 'error' );
				action.$btn.prop( 'disabled', false );
			}
		} ).fail( function () {
			toast( cfg.i18n.error, 'error' );
			action.$btn.prop( 'disabled', false );
		} );
	}

	// ── Expiry preview (live "Expires on:" update) ────────────────────

	function updateExpiryPreview( $panelRow ) {
		var $inner  = $panelRow.find( '.pppe-expiry-panel-inner' );
		var $text   = $inner.find( '.pppe-expiry-preview-text' );
		var type    = $inner.find( '.pppe-expiry-type-select' ).val();
		var now     = Math.floor( Date.now() / 1000 );
		var ts      = 0;

		if ( 'forever' === type ) {
			$text.text( 'Never expires' );
			return;
		}
		if ( 'expired' === type ) {
			$text.text( 'Expire immediately' );
			return;
		}
		if ( '48hours' === type ) {
			ts = now + 48 * 3600;
		} else if ( 'custom' === type ) {
			var days  = parseInt( $inner.find( '.pppe-duration-days' ).val(),    10 ) || 0;
			var hours = parseInt( $inner.find( '.pppe-duration-hours' ).val(),   10 ) || 0;
			var mins  = parseInt( $inner.find( '.pppe-duration-minutes' ).val(), 10 ) || 0;
			ts = now + days * 86400 + hours * 3600 + mins * 60;
		}

		if ( ts > 0 ) {
			var d = new Date( ts * 1000 );
			$text.text( d.toLocaleString() );
		} else {
			$text.text( '—' );
		}
	}

	// ── Expiry bar updater after save ─────────────────────────────────

	function updateExpiryBar( $row, expiryTs ) {
		var $barWrap = $row.find( '.pppe-expiry-bar-wrap' );
		if ( ! $barWrap.length ) { return; }

		if ( 0 === expiryTs ) {
			// Never expires — remove bar.
			$barWrap.remove();
			return;
		}

		var now       = Math.floor( Date.now() / 1000 );
		var remaining = expiryTs - now;

		if ( remaining <= 0 ) {
			$barWrap.remove();
			return;
		}

		var createdTs = parseInt( $row.attr( 'data-created-ts' ), 10 ) || 0;
		var total;
		if ( createdTs > 0 ) {
			total = expiryTs - createdTs;
		} else {
			total = 7 * 86400;
		}

		var pct   = Math.max( 0, Math.min( 100, Math.round( ( remaining / total ) * 100 ) ) );
		var color = '#00a32a';
		if ( pct < 10 ) {
			color = '#d63638';
		} else if ( pct <= 50 ) {
			color = '#f0b849';
		}

		$row.attr( 'data-expiry-ts', expiryTs );
		$barWrap.find( '.pppe-expiry-bar' ).css( { width: pct + '%', background: color } );
	}

	// ── Dialog helpers ────────────────────────────────────────────────

	function showDialog( title, body, confirmLabel, variant ) {
		$overlay.find( '#pppe-dialog-title' ).text( title );
		$overlay.find( '#pppe-dialog-body' ).text( body );
		var $confirm = $overlay.find( '#pppe-dialog-confirm' )
			.text( confirmLabel )
			.removeClass( 'button-primary pppe-btn-danger' );
		$confirm.addClass( 'danger' === variant ? 'pppe-btn-danger' : 'button-primary' );
		$overlay.show();
		$confirm.trigger( 'focus' );
	}

	function hideDialog() {
		$overlay.hide();
		pendingAction = null;
	}

	function hideQrModal() {
		$( '#pppe-qr-overlay' ).hide();
		var c = document.getElementById( 'pppe-qr-canvas' );
		if ( c ) {
			c.getContext( '2d' ).clearRect( 0, 0, c.width, c.height );
		}
	}

	// ── Share link updater (after regenerate) ─────────────────────────

	function updateShareLinks( $row, newUrl ) {
		var $menu  = $row.find( '.pppe-share-menu' );
		var $fb    = $menu.find( '.pppe-share-menu-item--fb' );
		var $li    = $menu.find( '.pppe-share-menu-item--li' );
		var $x     = $menu.find( '.pppe-share-menu-item--x' );
		var $email = $menu.find( '.pppe-share-menu-item--email' );
		var $qr    = $row.find( '.pppe-btn-qr' );

		var caption = $x.data( 'caption' ) || '';

		$fb.attr( 'href',
			'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent( newUrl ) +
			'&quote=' + encodeURIComponent( caption )
		);
		$li.attr( 'href',
			'https://www.linkedin.com/shareArticle?mini=true&url=' + encodeURIComponent( newUrl ) +
			'&title=' + encodeURIComponent( caption )
		);
		$x.attr( 'href',
			'https://x.com/intent/tweet?text=' + encodeURIComponent( caption ) +
			'&url=' + encodeURIComponent( newUrl )
		);
		$email.attr( 'href',
			'mailto:?subject=' + encodeURIComponent( $email.data( 'caption' ) || '' ) +
			'&body=' + encodeURIComponent( newUrl )
		);
		$qr.data( 'url', newUrl ).attr( 'data-url', newUrl );
		$row.find( '.pppe-btn-open' ).attr( 'href', newUrl );
	}

	// ── Misc helpers ──────────────────────────────────────────────────

	function legacyCopy( url, $btn ) {
		var $tmp = $( '<textarea>' ).val( url ).css( { position: 'fixed', opacity: 0 } ).appendTo( 'body' );
		$tmp[ 0 ].select();
		try {
			document.execCommand( 'copy' ); // eslint-disable-line
			flashBtn( $btn );
			toast( cfg.i18n.copied, 'success' );
		} catch ( e ) {
			toast( cfg.i18n.copyFailed, 'error' );
		}
		$tmp.remove();
	}

	function flashBtn( $btn ) {
		var $icon = $btn.find( '.dashicons' );
		$icon.removeClass( 'dashicons-clipboard' ).addClass( 'dashicons-yes' );
		setTimeout( function () {
			$icon.removeClass( 'dashicons-yes' ).addClass( 'dashicons-clipboard' );
		}, 2000 );
	}

	var toastTimer;
	function toast( text, type ) {
		clearTimeout( toastTimer );
		$toast
			.text( text )
			.removeClass( 'pppe-toast--success pppe-toast--error' )
			.addClass( 'pppe-toast--' + ( type || 'success' ) )
			.addClass( 'pppe-toast--visible' );
		toastTimer = setTimeout( function () {
			$toast.removeClass( 'pppe-toast--visible' );
		}, 4000 );
	}

	function updateEmptyState() {
		var $rows = $( '#pppe-rows' );
		if ( $rows.length && $rows.find( 'tr:not(.pppe-expiry-panel)' ).length === 0 ) {
			$rows.closest( 'table' ).replaceWith(
				'<div class="pppe-empty-state">' +
				'<span class="dashicons dashicons-visibility pppe-empty-icon"></span>' +
				'<p class="pppe-empty-msg">' + cfg.i18n.noLinks + '</p>' +
				'</div>'
			);
		}
	}

}( jQuery, pppeLinksPage ) );
