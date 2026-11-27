/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

/**
 * Sync history modal of the CMS page, block and widget instance edit screens
 *
 * Opens on the click of the "Sync History" button (data-role="cms-sync-history-open"), loads the version
 * list the first time it opens, and asks a confirmation before a version is restored.
 */
define([
    'jquery',
    'mage/translate',
    'Magento_Ui/js/modal/confirm',
    'Magento_Ui/js/modal/modal'
], function ($, $t, confirm) {
    'use strict';

    return function (config, element) {
        var $history = $(element),
            $list = $history.find('[data-role="cms-sync-history-list"]'),
            loading = false,
            loaded = false;

        /**
         * Show a status message in place of the version list
         *
         * @param {String} message
         */
        function showStatus(message) {
            $list.empty().append($('<p>', {
                'class': 'sutunam-cms-sync-history__status',
                text: message
            }));
        }

        /** Load the version list, once */
        function loadList() {
            if (loaded || loading) {
                return;
            }
            loading = true;
            showStatus($t('Loading...'));

            $.ajax({
                url: config.listUrl,
                type: 'GET',
                dataType: 'html',
                data: {isAjax: true}
            }).done(function (html) {
                $list.html(html);
                loaded = true;
            }).fail(function () {
                showStatus(config.errorMessage);
            }).always(function () {
                loading = false;
            });
        }

        $history.removeClass('no-display').modal({
            title: config.title,
            type: 'slide',
            buttons: [],
            opened: loadList
        });

        $(document).on('click', '[data-role="cms-sync-history-open"]', function (event) {
            event.preventDefault();
            $history.modal('openModal');
        });

        $history.on('submit', '[data-role="cms-sync-history-restore"]', function (event) {
            var form = this,
                $button = $(form).find('button[type="submit"]');

            event.preventDefault();
            if ($button.prop('disabled')) {
                return;
            }

            confirm({
                content: config.confirmMessage,
                actions: {
                    /** Restore: only the button of this version is disabled */
                    confirm: function () {
                        $button.prop('disabled', true);
                        form.submit();
                    }
                }
            });
        });
    };
});
