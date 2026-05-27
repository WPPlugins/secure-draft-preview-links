/* global pppeClassic, jQuery */
/**
 * Classic Editor — Secure Draft Preview Links
 *
 * Features matching the block editor:
 *  - Checkbox on same line as label
 *  - Disabled state with hint for published posts
 *  - Top/bottom separator borders
 *  - Copy icon button (SVG clipboard) with feedback
 *  - AJAX error feedback on every action
 *  - "Settings saved!" on expiry change
 *  - Error message + red borders when all D/H/M fields are zero
 *  - Live "Expires on:" display
 *  - Pulsate status text on enable/disable
 */
( function ( $, cfg ) {
	'use strict';

	var wrap, postId, nonce;

	$( function () {
		wrap   = $( '#pppe-classic-wrap' );
		if ( ! wrap.length ) return;

		postId = wrap.data( 'post-id' );
		nonce  = wrap.data( 'nonce' );

		// Checkbox toggle.
		wrap.on( 'change', '#pppe-enabled', onToggle );

		// Copy / regenerate.
		wrap.on( 'click', '#pppe-copy-btn',       onCopy );
		wrap.on( 'click', '#pppe-regenerate-btn', onRegenerate );

		// Confirm bar buttons.
		wrap.on( 'click', '#pppe-disable-confirm-yes',    onDisableConfirmed );
		wrap.on( 'click', '#pppe-disable-confirm-cancel', onDisableCancelled );
		wrap.on( 'click', '#pppe-regen-confirm-yes',      onRegenConfirmed );
		wrap.on( 'click', '#pppe-regen-confirm-cancel',   onRegenCancelled );

		// Expiry select.
		wrap.on( 'change', '#pppe-expiry-type', onExpiryTypeChange );

		// D/H/M inputs — validate + save on change.
		wrap.on( 'change', '#pppe-days, #pppe-hours, #pppe-minutes', onDhmChange );

		// Auto-select URL on focus.
		wrap.on( 'focus', '#pppe-preview-url', function () { this.select(); } );

		// Initialise expiry display on page load.
		updateExpiryDisplay();
	} );

	/* ── Checkbox toggle ─────────────────────────────────────────────── */

	function onToggle() {
		if ( $( '#pppe-enabled' ).prop( 'disabled' ) ) { return; }

		var checked = $( this ).prop( 'checked' );

		if ( ! checked ) {
			// Revert checkbox — show inline confirm bar instead.
			$( '#pppe-enabled' ).prop( 'checked', true );
			$( '#pppe-disable-confirm' ).slideDown( 150 );
			return;
		}

		doToggle( true );
	}

	function onDisableConfirmed() {
		$( '#pppe-disable-confirm' ).hide();
		$( '#pppe-enabled' ).prop( 'checked', false );
		doToggle( false );
	}

	function onDisableCancelled() {
		$( '#pppe-disable-confirm' ).slideUp( 150 );
		$( '#pppe-enabled' ).prop( 'checked', true );
	}

	function doToggle( checked ) {
		$( '#pppe-enabled' ).prop( 'disabled', true );

		ajax( 'pppe_toggle', { checked: checked ? 'true' : 'false' }, function ( res ) {
			if ( res.success ) {
				if ( checked ) {
					pulsate( cfg.i18n.enabled, '#00a32a' );
					if ( res.data && res.data.preview_url ) {
						var url = res.data.preview_url;
						$( '#pppe-preview-link' ).attr( 'href', url );
						$( '#pppe-preview-url-text' ).text( url );
						$( '#pppe-copy-btn' ).data( 'url', url );
						$( '#pppe-expiry-type' ).data( 'created', res.data.created || 0 );
						updateExpiryDisplay();
					}				} else {
					showSavedMsg( cfg.i18n.disabled, 'success' );
				}
				$( '#pppe-link-section, #pppe-expiry-section' ).toggle( checked );
			} else {
				showSavedMsg( cfg.i18n.error, 'error' );
				$( '#pppe-enabled' ).prop( 'checked', ! checked );
			}
			$( '#pppe-enabled' ).prop( 'disabled', false );
		}, function () {
			showSavedMsg( cfg.i18n.error, 'error' );
			$( '#pppe-enabled' ).prop( 'checked', ! checked ).prop( 'disabled', false );
		} );
	}

	/* ── Copy ────────────────────────────────────────────────────────── */

	function onCopy() {
		var url = $( '#pppe-preview-url-text' ).text().trim();
		if ( ! url ) return;

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( url )
				.then( function () { showLinkMsg( cfg.i18n.copied, 'success' ); } )
				.catch( function () { legacyCopy( url ); } );
		} else {
			legacyCopy( url );
		}
	}

	function legacyCopy( url ) {
		var $tmp = $( '<textarea>' ).val( url ).css( { position: 'fixed', opacity: 0 } ).appendTo( 'body' );
		$tmp[ 0 ].select();
		try {
			document.execCommand( 'copy' ); // eslint-disable-line
			showLinkMsg( cfg.i18n.copied, 'success' );
		} catch ( e ) {
			showLinkMsg( cfg.i18n.copyFailed, 'error' );
		}
		$tmp.remove();
	}

	/* ── Regenerate ──────────────────────────────────────────────────── */

	function onRegenerate() {
		$( '#pppe-regen-confirm' ).slideDown( 150 );
		$( '#pppe-regenerate-btn' ).prop( 'disabled', true );
	}

	function onRegenConfirmed() {
		$( '#pppe-regen-confirm' ).hide();
		doRegenerate();
	}

	function onRegenCancelled() {
		$( '#pppe-regen-confirm' ).slideUp( 150 );
		$( '#pppe-regenerate-btn' ).prop( 'disabled', false );
	}

	function doRegenerate() {
		var $btn = $( '#pppe-regenerate-btn' ).prop( 'disabled', true );

		ajax( 'pppe_regenerate', {}, function ( res ) {
			if ( res.success && res.data && res.data.preview_url ) {
				var url = res.data.preview_url;
				$( '#pppe-preview-url-text' ).text( url );
				$( '#pppe-preview-link' ).attr( 'href', url );
				$( '#pppe-expiry-type' ).data( 'created', Math.floor( Date.now() / 1000 ) );
				updateExpiryDisplay();
				showLinkMsg( cfg.i18n.newLink, 'success' );
			} else {
				showLinkMsg( cfg.i18n.error, 'error' );
			}
			$btn.prop( 'disabled', false );
		}, function () {
			showLinkMsg( cfg.i18n.error, 'error' );
			$btn.prop( 'disabled', false );
		} );
	}

	/* ── Expiry type change ───────────────────────────────────────────── */

	function onExpiryTypeChange() {
		var type = $( this ).val();

		$( '#pppe-custom-time' ).toggle( 'custom' === type );
		clearDhmError();

		if ( 'custom' === type ) {
			var d = parseInt( $( '#pppe-days' ).val(),    10 ) || 0;
			var h = parseInt( $( '#pppe-hours' ).val(),   10 ) || 0;
			var m = parseInt( $( '#pppe-minutes' ).val(), 10 ) || 0;
			// Default to 48 h so inputs and display show something useful immediately.
			if ( d === 0 && h === 0 && m === 0 ) {
				$( '#pppe-hours' ).val( 48 );
			}
		}

		// updateExpiryDisplay reads DOM values — runs after val() is set above.
		updateExpiryDisplay();
		saveExpiry( function () {
			showSavedMsg( cfg.i18n.expirySaved, 'success' );
		} );
	}
	/* ── D/H/M change ────────────────────────────────────────────────── */

	function onDhmChange() {
		var d  = parseInt( $( '#pppe-days' ).val(),    10 ) || 0;
		var h  = parseInt( $( '#pppe-hours' ).val(),   10 ) || 0;
		var m  = parseInt( $( '#pppe-minutes' ).val(), 10 ) || 0;
		var ms = ( d * 86400 + h * 3600 + m * 60 ) * 1000;

		if ( ms <= 0 ) {
			showDhmError();
			updateExpiryDisplay();
			return; // show error, don't save
		}

		clearDhmError();
		updateExpiryDisplay();
		saveExpiry( function () {
			showSavedMsg( cfg.i18n.expTimeSaved, 'success' );
		} );
	}

	/* ── D/H/M error helpers ─────────────────────────────────────────── */

	function showDhmError() {
		$( '#pppe-dhm-error' ).show();
		$( '.pppe-dhm-input' ).addClass( 'pppe-dhm-input--error' );
	}

	function clearDhmError() {
		$( '#pppe-dhm-error' ).hide();
		$( '.pppe-dhm-input' ).removeClass( 'pppe-dhm-input--error' );
	}

	/* ── Live expiry display ─────────────────────────────────────────── */

	function updateExpiryDisplay() {
		var type    = $( '#pppe-expiry-type' ).val();
		var created = parseInt( $( '#pppe-expiry-type' ).data( 'created' ), 10 ) || 0;
		var $main   = $( '#pppe-expiry-display' );
		var $custom = $( '#pppe-custom-expiry-time' );

		$main.text( '' );
		$custom.text( '' );

		if ( 'always' === type ) {
			$main.text( cfg.i18n.neverExpires );
			return;
		}

		if ( 'expired' === type ) {
			$main.text( cfg.i18n.expiredNow );
			return;
		}

		if ( '48hours' === type ) {
			var base = created > 0 ? ( created + 48 * 3600 ) * 1000 : Date.now() + 48 * 3600 * 1000;
			var remaining = base - Date.now();
			var suffix = '';
			if ( remaining > 0 ) {
				var h48 = Math.floor( remaining / 3600000 );
				var m48 = Math.floor( ( remaining % 3600000 ) / 60000 );
				suffix = ' (' + ( h48 > 0 ? h48 + 'h ' + m48 + 'm' : m48 + 'm' ) + ' ' + cfg.i18n.remaining + ')';
			}
			$main.text( cfg.i18n.expiresOn + ' ' + fmtDate( new Date( base ) ) + suffix );
			return;
		}

		if ( 'custom' === type ) {
			var d  = parseInt( $( '#pppe-days' ).val(),    10 ) || 0;
			var h  = parseInt( $( '#pppe-hours' ).val(),   10 ) || 0;
			var m  = parseInt( $( '#pppe-minutes' ).val(), 10 ) || 0;
			var ms = ( d * 86400 + h * 3600 + m * 60 ) * 1000;

			if ( ms <= 0 ) {
				$custom.text( cfg.i18n.hasExpired );
				return;
			}
			var totalH = Math.floor( ms / 3600000 );
			var remM   = Math.floor( ( ms % 3600000 ) / 60000 );
			var remStr = ( totalH > 0 ? totalH + 'h ' + remM + 'm' : remM + 'm' ) + ' ' + cfg.i18n.remaining;
			$custom.text( cfg.i18n.expiresOn + ' ' + fmtDate( new Date( Date.now() + ms ) ) + ' (' + remStr + ')' );
		}
	}

	function fmtDate( date ) {
		return date.toLocaleString( undefined, {
			year: 'numeric', month: 'short', day: 'numeric',
			hour: '2-digit', minute: '2-digit',
		} );
	}

	/* ── Auto-save expiry ────────────────────────────────────────────── */

	function saveExpiry( onSuccess ) {
		if ( ! $( '#pppe-enabled' ).prop( 'checked' ) ) return;

		var type = $( '#pppe-expiry-type' ).val();
		var data = { expiry_type: type };

		if ( 'custom' === type ) {
			data.days    = parseInt( $( '#pppe-days' ).val(),    10 ) || 0;
			data.hours   = parseInt( $( '#pppe-hours' ).val(),   10 ) || 0;
			data.minutes = parseInt( $( '#pppe-minutes' ).val(), 10 ) || 0;
		}

		ajax( 'pppe_save_expiry', data, function ( res ) {
			if ( res.success && typeof onSuccess === 'function' ) {
				onSuccess();
			} else if ( ! res.success ) {
				showSavedMsg( cfg.i18n.error, 'error' );
			}
		}, function () {
			showSavedMsg( cfg.i18n.error, 'error' );
		} );
	}

	/* ── Message helpers ─────────────────────────────────────────────── */

	function showSavedMsg( text, type ) {
		var $el = $( '#pppe-saved-msg' );
		$el.text( text )
			.removeClass( 'pppe-saved-msg--success pppe-saved-msg--error' )
			.addClass( 'pppe-saved-msg--' + ( type || 'success' ) )
			.stop( true, true ).show().delay( 3500 ).fadeOut();
	}

	// Inline message below the URL / copy buttons.
	function showLinkMsg( text, type ) {
		var $el = $( '#pppe-link-msg' );
		$el.text( text )
			.removeClass( 'pppe-link-msg--success pppe-link-msg--error' )
			.addClass( 'pppe-link-msg--' + ( type || 'success' ) )
			.stop( true, true ).show().delay( 4000 ).fadeOut();
	}

	/* ── Pulsate status text ─────────────────────────────────────────── */

	function pulsate( text, color ) {
		var $el = $( '#pppe-status-text' );
		$el.text( text ).css( { color: color, opacity: 0 } )
			.animate( { opacity: 1 }, 400 )
			.delay( 800 )
			.animate( { opacity: 0 }, 400, function () { $el.text( '' ); } );
	}

	/* ── AJAX helper ─────────────────────────────────────────────────── */

	function ajax( action, extra, done, fail ) {
		$.post(
			cfg.ajaxUrl,
			$.extend( { action: action, post_id: postId, nonce: nonce }, extra ),
			done
		).fail( fail || function () {} );
	}

}( jQuery, pppeClassic ) );

