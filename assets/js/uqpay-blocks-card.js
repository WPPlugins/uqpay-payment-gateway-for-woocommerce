/**
 * UQPAY Card — WooCommerce Blocks registration.
 *
 * Minimal JS: registers the payment method so it appears in Blocks checkout.
 * All payment UI is handled by the hosted checkout page after redirect.
 */
( function () {
    'use strict';

    var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
    var getSetting = wc.wcSettings.getSetting;
    var el = wp.element.createElement;
    var decodeEntities = wp.htmlEntities.decodeEntities;

    var settings = getSetting( 'uqpay_card_data', {} );
    var title = decodeEntities( settings.title || 'Pay with UQPAY' );

    var Label = function ( props ) {
        var components = [];
        if ( settings.icon ) {
            components.push(
                el( 'img', {
                    key: 'icon',
                    src: settings.icon,
                    alt: title,
                    style: { height: '24px', marginRight: '8px' },
                } )
            );
        }
        components.push( el( 'span', { key: 'text' }, title ) );
        return el( 'span', { style: { display: 'flex', alignItems: 'center' } }, components );
    };

    var Content = function () {
        var desc = decodeEntities( settings.description || '' );
        return el(
            'div',
            null,
            desc && el( 'p', null, desc ),
            settings.redirect_notice && el( 'p', { style: { fontStyle: 'italic', color: '#666' } },
                decodeEntities( settings.redirect_notice )
            ),
            settings.testmode && settings.testmode_notice && el( 'p', { style: { color: '#e65100', fontStyle: 'italic' } },
                decodeEntities( settings.testmode_notice )
            )
        );
    };

    registerPaymentMethod( {
        name: 'uqpay_card',
        label: el( Label, null ),
        content: el( Content, null ),
        edit: el( Content, null ),
        canMakePayment: function () { return true; },
        ariaLabel: title,
        supports: {
            features: settings.supports || [ 'products' ],
        },
    } );
} )();
