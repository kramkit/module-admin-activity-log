define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var root = $(element),
            button = root.find('[data-role="check-activity"]'),
            status = root.find('[data-role="activity-status"]'),
            links = root.find('[data-role="activity-links"]');

        function failed() {
            status.text($t('Activity is unavailable. Review the record before saving.'));
        }

        button.on('click', function () {
            button.prop('disabled', true);
            links.empty().prop('hidden', true);
            status.text($t('Checking activity…'));
            $.ajax({
                url: button.attr('data-url'),
                type: 'GET',
                dataType: 'json',
                cache: false,
                timeout: 15000
            }).done(function (data) {
                if (!data || !Array.isArray(data.items)) {
                    failed();
                    return;
                }
                if (!data.items.length) {
                    status.text($t('No newer activity found in the journal. Untracked changes may still exist.'));
                    return;
                }
                status.text($t('Newer activity found. Review the latest changes across stores before saving.'));
                data.items.forEach(function (item) {
                    var link = $('<a>', {target: '_blank', rel: 'noopener noreferrer'});

                    link.attr('href', item.url).text(item.label);
                    $('<li>').append(link).appendTo(links);
                });
                links.prop('hidden', false);
            }).fail(failed).always(function () {
                button.prop('disabled', false);
            });
        });
    };
});
