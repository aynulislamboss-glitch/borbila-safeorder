( function ( $ ) {
	'use strict';

	if ( typeof BorbilaSafeOrderCheckout === 'undefined' ) {
		return;
	}

	var timer = null;
	var lastPayload = '';
	var phoneSelector = [
		'input[name="billing_phone"]',
		'input#billing_phone',
		'input[name="phone"]',
		'input#phone',
		'input[name*="billing"][name*="phone"]',
		'input[name*="phone"]',
		'input[id*="billing-phone"]',
		'input[id*="billing_phone"]',
		'input[id*="phone"]',
		'input[autocomplete="tel"]',
		'input[type="tel"]'
	].join( ', ' );
	var emailSelector = [
		'input[name="billing_email"]',
		'input#billing_email',
		'input[name="email"]',
		'input#email',
		'input[name*="billing"][name*="email"]',
		'input[name*="email"]',
		'input[id*="billing-email"]',
		'input[id*="billing_email"]',
		'input[id*="email"]',
		'input[autocomplete="email"]',
		'input[type="email"]'
	].join( ', ' );
	var nameSelector = [
		'input[name="billing_first_name"]',
		'input[name="billing_full_name"]',
		'input[name="full_name"]',
		'input[name="name"]',
		'input[id*="billing_first_name"]',
		'input[id*="full_name"]',
		'input[autocomplete="name"]'
	].join( ', ' );
	var addressSelector = [
		'input[name="billing_address_1"]',
		'textarea[name="billing_address_1"]',
		'input[name="address"]',
		'textarea[name="address"]',
		'input[name*="address"]',
		'textarea[name*="address"]',
		'input[id*="billing_address"]',
		'textarea[id*="billing_address"]',
		'input[autocomplete="address-line1"]',
		'textarea[autocomplete="address-line1"]'
	].join( ', ' );

	function getFieldValue( selector ) {
		var value = '';

		$( selector ).each( function () {
			var fieldValue = $( this ).val();

			if ( fieldValue ) {
				value = fieldValue;
				return false;
			}

			return true;
		} );

		return value;
	}

	function captureIncompleteOrder() {
		var phone = getFieldValue( phoneSelector );
		var email = getFieldValue( emailSelector );
		var name = getFieldValue( nameSelector );
		var address = getFieldValue( addressSelector );
		var normalizedPhone = phone.replace( /[^0-9+]/g, '' );
		var payload = phone + '|' + email + '|' + name + '|' + address;

		if ( ! phone || normalizedPhone.length < 11 || payload === lastPayload ) {
			return;
		}

		lastPayload = payload;

		$.post( BorbilaSafeOrderCheckout.ajaxUrl, {
			action: BorbilaSafeOrderCheckout.action,
			nonce: BorbilaSafeOrderCheckout.nonce,
			phone: phone,
			email: email,
			name: name,
			address: address
		} ).fail( function () {
			lastPayload = '';
		} );
	}

	function scheduleCapture( delay ) {
		window.clearTimeout( timer );
		timer = window.setTimeout( captureIncompleteOrder, delay || 700 );
	}

	$( document.body ).on( 'input keyup change blur', phoneSelector + ',' + emailSelector + ',' + nameSelector + ',' + addressSelector, function () {
		scheduleCapture( 700 );
	} );

	$( document.body ).on( 'updated_checkout', function () {
		scheduleCapture( 300 );
	} );

	$( function () {
		scheduleCapture( 1200 );
	} );
}( jQuery ) );
