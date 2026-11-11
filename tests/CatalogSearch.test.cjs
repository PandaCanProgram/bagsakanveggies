const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

function catalogSearch() {
    const components = {};
    const context = vm.createContext({
        window: {},
        document: { addEventListener(event, callback) { if (event === 'alpine:init') callback(); } },
        Alpine: { store() {}, data(name, factory) { components[name] = factory; } },
    });
    vm.runInContext(readFileSync(resolve(__dirname, '../public/js/app.js'), 'utf8'), context);
    return components.catalogSearch([
        { id: 1, name: 'Fresh Red Onions' },
        { id: 2, name: 'White Onions' },
        { id: 3, name: 'Fresh Carrots' },
    ]);
}

test('catalog search matches product names regardless of case or extra spaces', () => {
    const search = catalogSearch();
    assert.equal(search.matchesProduct(3), true);
    search.filterProducts('   ONION ');
    assert.equal(search.searchResultLabel, '2 products found');
    assert.equal(search.matchesProduct(1), true);
    assert.equal(search.matchesProduct(2), true);
    assert.equal(search.matchesProduct(3), false);
    search.filterProducts('   RED   onion ');
    assert.equal(search.searchResultLabel, '1 product found');
    assert.equal(search.matchesProduct(2), false);
});

test('catalog search reports no matches and restores all products when cleared', () => {
    const search = catalogSearch();
    search.filterProducts('pineapple');
    assert.equal(search.searchResultLabel, '0 products found');
    assert.equal(search.matchesProduct(1), false);
    search.filterProducts('  ');
    assert.equal(search.searchResultLabel, '');
    assert.equal(search.matchesProduct(1), true);
    assert.equal(search.matchesProduct(3), true);
});
