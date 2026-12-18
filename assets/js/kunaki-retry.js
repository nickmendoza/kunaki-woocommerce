jQuery( function( $ ) {
	$( document ).on( 'click', '.kunaki-retry-button', function( e ) {
		e.preventDefault();

		var $button  = $( this );
		var $spinner = $button.siblings( '.spinner' );
		var $result  = $button.siblings( '.kunaki-retry-result' );
		var orderId  = $button.data( 'order-id' );

		$button.prop( 'disabled', true );
		$spinner.addClass( 'is-active' );
		$result.text( '' ).removeAttr( 'style' );

		$.post( ajaxurl, {
			action: 'kunaki_retry_order',
			order_id: orderId,
			nonce: kunakiRetry.nonce
		} ).done( function( response ) {
			$spinner.removeClass( 'is-active' );
			if ( response.success ) {
				$result.text( response.data.message ).css( 'color', '#46b450' );
				$button.text( kunakiRetry.i18n.submitted ).prop( 'disabled', true );
				$button.closest( 'tr' ).delay( 1500 ).fadeOut();
			} else {
				$result.text( response.data.message ).css( 'color', '#dc3232' );
				$button.prop( 'disabled', false );
			}
		} ).fail( function() {
			$spinner.removeClass( 'is-active' );
			$result.text( kunakiRetry.i18n.requestFailed ).css( 'color', '#dc3232' );
			$button.prop( 'disabled', false );
		} );
	} );

	// The field sits inside the order's own form. Enter there would save the
	// order and reload the page, with the ID in a field that is never posted.
	$( document ).on( 'keydown', '.kunaki-record-id', function( e ) {
		if ( 'Enter' === e.key ) {
			e.preventDefault();
			$( this ).closest( '.kunaki-record' ).find( '.kunaki-record-button' ).trigger( 'click' );
		}
	} );

	$( document ).on( 'click', '.kunaki-record-button', function( e ) {
		e.preventDefault();

		var $button  = $( this );
		var $box     = $button.closest( '.kunaki-record' );
		var $field   = $box.find( '.kunaki-record-id' );
		var $spinner = $box.find( '.spinner' );
		var $result  = $box.find( '.kunaki-record-result' );

		if ( $button.prop( 'disabled' ) ) {
			return;
		}

		$button.prop( 'disabled', true );
		$spinner.addClass( 'is-active' );
		$result.text( '' ).removeAttr( 'style' );

		$.post( ajaxurl, {
			action: 'kunaki_record_order_id',
			order_id: $button.data( 'order-id' ),
			kunaki_order_id: $field.val(),
			nonce: kunakiRetry.recordNonce
		} ).done( function( response ) {
			$spinner.removeClass( 'is-active' );
			if ( response.success ) {
				$result.text( response.data.message ).css( 'color', '#46b450' );
				$field.prop( 'disabled', true );
				// Kunaki has the order now, as far as this page knows: no Retry.
				$button.closest( '.kunaki-order-info' ).find( '.kunaki-retry-button' ).prop( 'disabled', true );
			} else {
				$result.text( response.data.message ).css( 'color', '#dc3232' );
				$button.prop( 'disabled', false );
			}
		} ).fail( function() {
			$spinner.removeClass( 'is-active' );
			$result.text( kunakiRetry.i18n.requestFailed ).css( 'color', '#dc3232' );
			$button.prop( 'disabled', false );
		} );
	} );
} );
