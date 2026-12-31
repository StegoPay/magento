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

        /** The small "Powered by StegoPay" line under the method: on unless the merchant set it to No. */
        isPoweredBy: function () {
            var c = window.checkoutConfig && window.checkoutConfig.payment && window.checkoutConfig.payment.stegopay;
            return !c || c.poweredBy !== false;
        },

        /** The order is placed and waits for payment: go and pay it. */
        afterPlaceOrder: function () {
            window.location.replace(url.build('cryptocurrency/checkout/redirect'));
        }
    });
});
