( function ( $ ) {
	'use strict';

	$( function () {
		$( '.bos-delete-link' ).on( 'click', function ( event ) {
			if ( ! window.confirm( 'Remove this item?' ) ) {
				event.preventDefault();
			}
		} );

		$( '.bos-switch-row i' ).on( 'click', function ( event ) {
			event.preventDefault();

			var $input = $( this ).siblings( 'input[type="checkbox"]' );
			$input.prop( 'checked', ! $input.prop( 'checked' ) ).trigger( 'change' );
		} );

		$( document ).on( 'change', '.bsp-module-toggle-form input[type="checkbox"]', function () {
			$( this ).closest( 'form' ).trigger( 'submit' );
		} );

		$( document ).on( 'change', '.bsp-module-toggle-only input[type="checkbox"]', function () {
			var url = $( this ).data( 'toggle-url' );

			if ( url ) {
				window.location.href = url;
			}
		} );

		$( '.bos-check-all' ).on( 'change', function () {
			$( this ).closest( 'table' ).find( 'tbody input[type="checkbox"]' ).prop( 'checked', $( this ).prop( 'checked' ) );
		} );

		$( '.bos-copy-message' ).on( 'click', function () {
			var button = this;
			var message = $( button ).data( 'message' ) || '';

			function markCopied() {
				var original = $( button ).text();
				$( button ).text( 'Copied' );
				window.setTimeout( function () {
					$( button ).text( original );
				}, 1200 );
			}

			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( message ).then( markCopied );
				return;
			}

			var $temp = $( '<textarea />' ).val( message ).appendTo( 'body' ).select();
			document.execCommand( 'copy' );
			$temp.remove();
			markCopied();
		} );

		$( '.bos-copy-selected' ).on( 'click', function () {
			var messages = [];

			$( this ).closest( 'form' ).find( 'tbody input[type="checkbox"]:checked' ).each( function () {
				var text = $( this ).closest( 'tr' ).find( '.bos-message-cell' ).text();

				if ( text ) {
					messages.push( text );
				}
			} );

			if ( ! messages.length ) {
				return;
			}

			var message = messages.join( '\n\n' );

			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( message );
				return;
			}

			var $temp = $( '<textarea />' ).val( message ).appendTo( 'body' ).select();
			document.execCommand( 'copy' );
			$temp.remove();
		} );

		$( '.bos-wrap form' ).on( 'submit', function () {
			var $button = $( this ).find( 'button[type="submit"]' ).first();

			if ( ! $button.length || $button.hasClass( 'button-link-delete' ) ) {
				return;
			}

			$button.addClass( 'bsp-loading' ).attr( 'aria-busy', 'true' );
		} );

		$( '.bsp-dismiss-notice' ).on( 'click', function () {
			$( this ).closest( '.bos-notification' ).addClass( 'bsp-is-dismissing' );
		} );

		function escapeHtml( value ) {
			return String( value )
				.replace( /&/g, '&amp;' )
				.replace( /</g, '&lt;' )
				.replace( />/g, '&gt;' )
				.replace( /"/g, '&quot;' )
				.replace( /'/g, '&#039;' );
		}

		$( document ).on( 'click', '.bsp-order-fraud-check-button', function () {
			if ( 'undefined' === typeof bspOrderFraudCheck ) {
				return;
			}

			var $button = $( this );
			var $wrap = $button.closest( '.bsp-order-fraud-check-wrap, .bsp-order-courier-metabox' );
			var $result = $wrap.find( '.bsp-order-fraud-result' ).first();
			var originalText = $button.data( 'original-text' ) || $button.text();

			$button.data( 'original-text', originalText );
			$button.prop( 'disabled', true ).addClass( 'bsp-is-checking' ).text( bspOrderFraudCheck.strings.loading );
			$result.html( '<div class="bsp-order-fraud-loading">' + escapeHtml( bspOrderFraudCheck.strings.loading ) + '</div>' );

			$.ajax( {
				type: 'POST',
				url: bspOrderFraudCheck.ajaxUrl,
				data: {
					action: 'bsp_order_courier_check',
					nonce: bspOrderFraudCheck.nonce,
					order_id: $button.data( 'order-id' ),
					view: $button.data( 'view' ) || 'compact'
				}
			} )
				.done( function ( response ) {
					if ( response && response.success && response.data && response.data.html ) {
						var successMessage = response.data.message ? '<div class="bsp-courier-inline-success">' + escapeHtml( response.data.message ) + '</div>' : '';
						$result.html( successMessage + response.data.html );
						return;
					}

					var message = response && response.data && response.data.message ? response.data.message : bspOrderFraudCheck.strings.failed;
					$result.html( '<div class="bsp-order-fraud-error">' + escapeHtml( message ) + '</div>' );
				} )
				.fail( function ( xhr ) {
					var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ? xhr.responseJSON.data.message : bspOrderFraudCheck.strings.failed;
					$result.html( '<div class="bsp-order-fraud-error">' + escapeHtml( message ) + '</div>' );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).removeClass( 'bsp-is-checking' ).text( originalText );
				} );
		} );

		$( document ).on( 'click', '.bsp-courier-action-button', function () {
			if ( 'undefined' === typeof bspCourierParcel ) {
				return;
			}

			var $button = $( this );
			var $wrap = $button.closest( '.bsp-courier-order-wrap' );
			var $result = $wrap.find( '.bsp-courier-order-result' ).first();
			var originalText = $button.data( 'original-text' ) || $button.text();
			var ajaxAction = $button.data( 'ajax-action' );
			var loadingText = -1 !== String( ajaxAction ).indexOf( 'check' ) ? bspCourierParcel.strings.checking : bspCourierParcel.strings.sending;

			$button.data( 'original-text', originalText );
			$button.prop( 'disabled', true ).addClass( 'bsp-is-checking' ).text( loadingText );

			$.ajax( {
				type: 'POST',
				url: bspCourierParcel.ajaxUrl,
				data: {
					action: ajaxAction,
					nonce: bspCourierParcel.nonce,
					order_id: $button.data( 'order-id' )
				}
			} )
				.done( function ( response ) {
					if ( response && response.success && response.data && response.data.html ) {
						var successMessage = response.data.message ? '<div class="bsp-courier-inline-success">' + escapeHtml( response.data.message ) + '</div>' : '';
						$result.html( successMessage + response.data.html );
						return;
					}

					var message = response && response.data && response.data.message ? response.data.message : bspCourierParcel.strings.failed;
					$result.html( '<div class="bsp-courier-inline-error">' + escapeHtml( message ) + '</div>' );
				} )
				.fail( function ( xhr ) {
					var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ? xhr.responseJSON.data.message : bspCourierParcel.strings.failed;
					$result.html( '<div class="bsp-courier-inline-error">' + escapeHtml( message ) + '</div>' );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).removeClass( 'bsp-is-checking' ).text( originalText );
				} );
		} );
	} );
}( jQuery ) );
