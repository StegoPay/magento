define([
    'Magento_Checkout/js/view/payment/default',
    'mage/url'
], function (Component, url) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'StegoPay_Cryptocurrency/payment/stegopay',
            redirectAfterPlaceOrder: false
        },

        /** The order is placed and waits for payment: go and pay it. */
        afterPlaceOrder: function () {
            window.location.replace(url.build('cryptocurrency/checkout/redirect'));
        }
    });
});
