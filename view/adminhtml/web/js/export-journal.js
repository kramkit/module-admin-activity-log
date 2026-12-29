define(['uiRegistry', 'Magento_Ui/js/modal/alert', 'mage/translate'], function (registry, alert, $t) {
    'use strict';

    return function (config, form) {
        var providerName = 'kramkit_admin_activity_event_listing.kramkit_admin_activity_event_listing_data_source';

        registry.get(providerName, function (provider) {
            form.addEventListener('submit', function (event) {
                var filters = Object.assign({}, (provider.params || {}).filters);

                if (provider.firstLoad || provider.lastError) {
                    event.preventDefault();
                    alert({content: $t('Wait for the journal to load successfully before exporting.')});
                    return;
                }

                delete filters.placeholder;
                if (!Object.keys(filters).length) {
                    event.preventDefault();
                    alert({content: $t('Apply at least one journal filter before exporting.')});
                    return;
                }

                form.elements.journal_query.value = JSON.stringify({
                    filters: filters,
                    sorting: (provider.params || {}).sorting || {}
                });
            });
            form.querySelector('button').disabled = false;
        });
    };
});
