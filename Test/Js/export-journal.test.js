'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/adminhtml/web/js/export-journal.js'), 'utf8');

function mount(provider) {
    const alerts = [];
    const button = {disabled: true};
    const form = {
        elements: {journal_query: {value: ''}},
        addEventListener(event, handler) {
            assert.equal(event, 'submit');
            this.submit = handler;
        },
        querySelector(selector) {
            assert.equal(selector, 'button');
            return button;
        }
    };
    const registry = {
        get(name, callback) {
            assert.equal(name, 'kramkit_admin_activity_event_listing.kramkit_admin_activity_event_listing_data_source');
            callback(provider);
        }
    };
    vm.runInNewContext(source, {
        define(dependencies, factory) {
            factory(registry, alert => alerts.push(alert.content), value => value)({}, form);
        }
    });
    assert.equal(button.disabled, false);
    return {form, alerts};
}

test('submits applied filters and sorting without visible-page or bookmark markers', () => {
    const provider = {params: {}};
    const {form} = mount(provider);
    provider.params = {
        filters: {placeholder: true, product_sku: 'Papetería_東京', occurred_at: {to: '12/29/2026'}},
        sorting: {field: 'occurred_at', direction: 'desc'},
        paging: {current: 6},
        namespace: 'kramkit_admin_activity_event_listing'
    };
    form.submit({preventDefault: () => assert.fail('The export should submit')});
    assert.deepEqual(JSON.parse(form.elements.journal_query.value), {
        filters: {product_sku: 'Papetería_東京', occurred_at: {to: '12/29/2026'}},
        sorting: {field: 'occurred_at', direction: 'desc'}
    });
});

test('blocks unfiltered downloads and downloads before the journal has loaded', () => {
    const provider = {firstLoad: true, params: {filters: {placeholder: true}}};
    const {form, alerts} = mount(provider);
    let blocked = 0;
    const event = {preventDefault: () => blocked++};
    form.submit(event);
    provider.firstLoad = false;
    form.submit(event);
    assert.equal(blocked, 2);
    assert.equal(form.elements.journal_query.value, '');
    assert.deepEqual(alerts, [
        'Wait for the journal to load successfully before exporting.',
        'Apply at least one journal filter before exporting.'
    ]);
});
