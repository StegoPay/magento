define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push({
        type: 'stegopay',
        component: 'StegoPay_Cryptocurrency/js/view/payment/method-renderer/stegopay'
    });

    return Component.extend({});
});
