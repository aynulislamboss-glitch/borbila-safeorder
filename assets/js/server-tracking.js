( function () {
	'use strict';

	var config = window.BorbilaServerTracking || {};
	var events = Array.isArray( config.events ) ? config.events : [];

	function clone( value ) {
		if ( ! value || 'object' !== typeof value ) {
			return value;
		}

		try {
			return JSON.parse( JSON.stringify( value ) );
		} catch ( error ) {
			return value;
		}
	}

	function fireDataLayer( event ) {
		if ( ! config.gtmEnabled && ! config.ga4Enabled ) {
			return;
		}

		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push( clone( event.dataLayer || {} ) );
	}

	function fireMeta( event ) {
		if ( ! config.metaEnabled || 'function' !== typeof window.fbq ) {
			return;
		}

		window.fbq( 'track', event.metaName, clone( event.params || {} ), {
			eventID: event.eventId
		} );
	}

	function fireGA4( event ) {
		if ( ! config.ga4Enabled || 'function' !== typeof window.gtag ) {
			return;
		}

		window.gtag( 'event', event.ga4Name, clone( event.ga4Params || {} ) );
	}

	function fireTikTok( event ) {
		var params;

		if ( ! config.tiktokEnabled || ! window.ttq || 'function' !== typeof window.ttq.track ) {
			return;
		}

		params = clone( event.params || {} );
		params.event_id = event.eventId;
		window.ttq.track( event.tiktokName, params );
	}

	function fireEvent( event ) {
		fireDataLayer( event );
		fireMeta( event );
		fireGA4( event );
		fireTikTok( event );
	}

	function boot() {
		events.forEach( fireEvent );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
