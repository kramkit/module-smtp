define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var button = $(element),
            result = button.siblings('[data-role="smtp-result"]');

        button.on('click', function () {
            button.prop('disabled', true);
            result.empty().text($t('Checking saved connections…'));
            $.ajax({
                url: config.url,
                type: 'POST',
                dataType: 'json',
                data: {form_key: window.FORM_KEY, store: config.store}
            }).done(function (response) {
                result.empty();
                if (!Array.isArray(response.messages)) {
                    result.text($t('Check your permissions and reload this page.'));
                    return;
                }
                response.messages.forEach(function (message) {
                    $('<p>').addClass(response.ok ? 'message message-success' : 'message message-error')
                        .text(message).appendTo(result);
                });
            }).fail(function () {
                result.text($t('The check could not finish. Review your access and try again.'));
            }).always(function () {
                button.prop('disabled', false);
            });
        });
    };
});
