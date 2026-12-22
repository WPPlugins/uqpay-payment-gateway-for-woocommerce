/**
 * UQPAY Card — WooCommerce Blocks registration.
 *
 * Minimal JS: registers the payment method so it appears in Blocks checkout.
 * The title, brand icons and notices come from PHP (UQPAY_Blocks_Card).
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
    var cards = Array.isArray( settings.cards ) ? settings.cards : [];
    var qr = Array.isArray( settings.qr ) ? settings.qr : [];

    var brandIcon = function ( brand ) {
        return el( 'img', {
            key: brand.id,
            src: brand.src,
            alt: brand.label,
            className: 'uqpay-brand-icon',
            width: 38,
            height: 24,
            style: { width: '38px', height: '24px' },
        } );
    };

    var BrandIcons = function () {
        if ( ! cards.length && ! qr.length ) {
            return null;
        }
        var icons = cards.map( brandIcon );
        if ( cards.length && qr.length ) {
            icons.push( el( 'span', { key: 'separator', className: 'uqpay-brand-separator', 'aria-hidden': 'true' } ) );
        }
        return el( 'span', { className: 'uqpay-brand-icons' }, icons.concat( qr.map( brandIcon ) ) );
    };

    var Label = function () {
        return el(
            'span',
            { className: 'uqpay-method-label' },
            el( 'span', { className: 'uqpay-method-title' }, title ),
            el( BrandIcons, null )
        );
    };

    var RedirectNotice = function () {
        // Text, then the UQPAY logo, then the suffix (separate strings from PHP).
        var logo = settings.show_logo && settings.logo ? el( 'img', {
            src: settings.logo,
            alt: 'UQPAY',
            className: 'uqpay-redirect-logo',
            width: 71,
            height: 16,
            style: { height: '16px', width: 'auto', verticalAlign: 'middle', marginInlineStart: '0.25em' },
        } ) : null;
        return el(
            'p',
            { className: 'uqpay-redirect-notice', style: { fontStyle: 'italic', color: '#666' } },
            decodeEntities( settings.redirect_notice || '' ),
            logo,
            decodeEntities( settings.redirect_suffix || '' )
        );
    };

    var Content = function () {
        var desc = decodeEntities( settings.description || '' );
        return el(
            'div',
            null,
            desc && el( 'p', null, desc ),
            el( RedirectNotice, null ),
            settings.testmode && settings.testmode_notice && el( 'p', { className: 'uqpay-test-mode-notice', style: { color: '#e65100', fontStyle: 'italic' } },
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
