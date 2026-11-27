/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

/**
 * Admin button that sends a POST request with the form key, after a confirmation when a message is given
 *
 * The sync actions change data, so they accept POST only. Initialized through data-mage-init on the button:
 * {"Sutunam_CmsDataSync/js/post-action": {"url": "...", "confirmMessage": "...", "confirmTitle": "..."}}
 */
define([
    'jquery',
    'mage/dataPost',
    'Magento_Ui/js/modal/confirm'
], function ($, dataPost, confirm) {
    'use strict';

    return function (config, element) {
        /**
         * Post to the action URL; dataPost adds the form key of the page when it has a form key input
         */
        function post() {
            dataPost().postData({
                action: config.url,
                data: {
                    'form_key': window.FORM_KEY
                }
            });
        }

        $(element).on('click', function (event) {
            event.preventDefault();

            if (!config.confirmMessage) {
                post();

                return;
            }

            confirm({
                title: config.confirmTitle || '',
                content: $('<p>').text(config.confirmMessage),
                actions: {
                    /** @inheritdoc */
                    confirm: post
                }
            });
        });
    };
});
