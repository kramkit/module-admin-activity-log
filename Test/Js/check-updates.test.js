'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/adminhtml/web/js/check-updates.js'), 'utf8');

function mount() {
    const requests = [];
    const children = [];
    const button = {
        url: '/admin/activity/event/updates/record/14/after/91/',
        on(event, handler) {
            assert.equal(event, 'click');
            this.click = handler;
        },
        attr(name) {
            assert.equal(name, 'data-url');
            return this.url;
        },
        prop(name, value) {
            this[name] = value;
            return this;
        }
    };
    const status = {text(value) { this.value = value; }};
    const links = {
        prop: button.prop,
        empty() {
            children.length = 0;
            return this;
        }
    };
    const editor = {
        find(selector) {
            return {
                '[data-role="check-activity"]': button,
                '[data-role="activity-status"]': status,
                '[data-role="activity-links"]': links
            }[selector];
        }
    };
    function jquery(selector, attrs) {
        if (selector === editor) {
            return editor;
        }
        if (selector === '<a>') {
            return {
                ...attrs,
                attr: button.prop,
                text(value) {
                    this.label = value;
                }
            };
        }
        assert.equal(selector, '<li>');
        return {
            append(link) {
                this.link = link;
                return this;
            },
            appendTo(parent) {
                assert.equal(parent, links);
                children.push(this.link);
            }
        };
    }
    jquery.ajax = options => {
        const request = {
            type: 'POST',
            ...options,
            done(callback) { this.success = callback; return this; },
            fail(callback) { this.failure = callback; return this; },
            always(callback) { this.finalize = callback; return this; }
        };
        requests.push(request);
        return request;
    };
    vm.runInNewContext(source, {
        define(dependencies, factory) {
            factory(jquery, value => value)({}, editor);
        }
    });
    return {button, status, links, children, requests};
}

test('each read overrides the Admin POST default and keeps the original event boundary', () => {
    const {button, status, links, children, requests} = mount();
    button.click();
    assert.equal(requests.length, 1);
    const first = requests[0];
    assert.equal(first.type, 'GET');
    assert.equal(first.url, button.url);
    assert.equal(first.cache, false);
    assert.equal(button.disabled, true);
    first.success({items: [{url: '/event/92', label: '<Price> updated'}]});
    first.finalize();
    assert.equal(button.disabled, false);
    assert.equal(links.hidden, false);
    assert.equal(children.length, 1);
    assert.equal(children[0].href, '/event/92');
    assert.equal(children[0].label, '<Price> updated');
    assert.equal(children[0].rel, 'noopener noreferrer');
    button.click();
    assert.equal(requests[1].url, first.url);
    assert.equal(requests[1].type, 'GET');
    requests[1].success({items: []});
    requests[1].finalize();
    assert.equal(children.length, 0);
    assert.equal(links.hidden, true);
    assert.match(status.value, /No newer activity/);
});

test('an error or malformed response allows retry and never reports a clean record', () => {
    const {button, requests, status} = mount();
    button.click();
    requests[0].failure();
    requests[0].finalize();
    assert.equal(button.disabled, false);
    assert.match(status.value, /unavailable/);
    button.click();
    requests[1].success({error: true});
    requests[1].finalize();
    assert.equal(button.disabled, false);
    assert.match(status.value, /unavailable/);
});
