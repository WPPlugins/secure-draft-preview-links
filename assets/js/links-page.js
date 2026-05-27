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
			// Capture before hideDialog() clears it.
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

		// ── Row events — delegated from document so both tabs work ────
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
				action.$row.fadeOut( 250, function () {
					$( this ).remove();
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

	// ── Share link updater ────────────────────────────────────────────

	function updateShareLinks( $row, newUrl ) {
		$row.find( '.pppe-share-btn--fb' ).attr( 'href',
			'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent( newUrl )
		);
		$row.find( '.pppe-share-btn--li' ).attr( 'href',
			'https://www.linkedin.com/sharing/share-offsite/?url=' + encodeURIComponent( newUrl )
		);
		var $x = $row.find( '.pppe-share-btn--x' );
		$x.attr( 'href',
			'https://x.com/intent/tweet?text=' + encodeURIComponent( $x.data( 'caption' ) || '' ) +
			'&url=' + encodeURIComponent( newUrl )
		);
		var $email = $row.find( '.pppe-share-btn--email' );
		$email.attr( 'href',
			'mailto:?subject=' + encodeURIComponent( $email.data( 'caption' ) || '' ) +
			'&body=' + encodeURIComponent( newUrl )
		);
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
		if ( $rows.length && $rows.find( 'tr' ).length === 0 ) {
			$rows.closest( 'table' ).replaceWith(
				'<p style="margin-top:20px;color:#646970;font-style:italic;">' +
				cfg.i18n.noLinks + '</p>'
			);
		}
	}

}( jQuery, pppeLinksPage ) );
