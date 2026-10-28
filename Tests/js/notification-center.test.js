'use strict';

// Node built-in test runner (node --test local/modules/CommerceAgents/Tests/js).
// The notification center builds its rows as HTML strings, attributes included:
// its escape function must cover the quotes as well as the angle brackets.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const SOURCE = path.join(__dirname, '../../templates/backOffice/default-twig/assets/js/notification-center.js');

function loadEsc() {
    const source = fs.readFileSync(SOURCE, 'utf8');
    const match = source.match(/function esc\(s\) \{[\s\S]*?\n    \}/);
    assert.ok(match, 'esc() is defined in notification-center.js');
    // The DOM stub serializes like a browser: textContent in, innerHTML out, quotes left as they are.
    const document = {
        createElement() {
            return {
                textContent: '',
                get innerHTML() {
                    return this.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                },
            };
        },
    };

    return new Function('document', match[0] + '\nreturn esc;')(document);
}

test('esc escapes the characters that close a tag or an attribute', () => {
    const esc = loadEsc();

    assert.equal(esc('<img src=x onerror="a">'), '&lt;img src=x onerror=&quot;a&quot;&gt;');
    assert.equal(esc("it's"), 'it&#39;s');
    assert.equal(esc('a & b'), 'a &amp; b');
    assert.equal(esc(null), '');
});
