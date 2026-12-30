define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';
    return function (config, element) {
        var form = $(element),
            provider = form.find('[name="recipe"]'),
            password = form.find('[name="password"]');

        function update() {
            var selected = provider.find(':selected'),
                custom = provider.val() === 'custom',
                server = custom ? '' : selected.attr('data-host') + ' · 587 · STARTTLS. ';

            form.find('[data-role="custom"]').toggle(custom);
            form.find('[data-role="recipe"]').text(server + selected.attr('data-help'));
            if (provider.val() === 'sendgrid') {
                form.find('[name="username"]').val('apikey');
            }
            password.val('');
        }

        provider.on('change', update);
        form.find('[name="host"], [name="port"]').on('change', function () {
            password.val('');
        });
        update();
    };
});
