/**
 * GembaPay payment method for the WooCommerce Cart/Checkout blocks.
 * No build step: uses the globals WooCommerce and WordPress provide.
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var wcSettings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! wcSettings || ! window.wp || ! window.wp.element ) {
		return;
	}

	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( s ) { return s; };
	var settings = wcSettings.getSetting( 'gembapay_data', {} );
	var title = decode( settings.title || 'GembaPay' );
	var description = decode( settings.description || '' );

	var Content = function () {
		return description ? el( 'div', { className: 'gembapay-blocks-description' }, description ) : null;
	};

	var Label = function ( props ) {
		var PaymentMethodLabel = props && props.components && props.components.PaymentMethodLabel;
		return PaymentMethodLabel ? el( PaymentMethodLabel, { text: title } ) : el( 'span', null, title );
	};

	registry.registerPaymentMethod( {
		name: 'gembapay',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( Content, null ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
}() );
