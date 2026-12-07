const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

function setup(success = true) {
    const factories = {};
    const stores = {};
    const calls = [];
    const context = vm.createContext({
        window: {},
        document: { addEventListener(event, callback) { if (event === 'alpine:init') callback(); } },
        Alpine: {
            store(name, value) { if (value) stores[name] = value; return stores[name]; },
            data(name, factory) { factories[name] = factory; },
        },
    });
    vm.runInContext(readFileSync(resolve(__dirname, '../public/js/app.js'), 'utf8'), context);
    const cart = stores.cart;
    cart.add = async (...args) => { calls.push(args); return success; };
    return { card: factories.productCard(5, [100, 700], [0.5, 1]), cart, calls };
}

test('add to cart works without remarks and does not require the optional field', async () => {
    const { card, calls } = setup();
    card.qtys[0] = 1;
    await card.addToCart();
    assert.equal(calls.length, 1);
    assert.equal(calls[0][2], '');
    assert.equal(card.remarks, '');
    assert.deepEqual(Array.from(card.qtys), ['', '']);
});

test('remarks accompany selected quantities and clear only after a successful add', async () => {
    const { card, calls } = setup();
    card.qtys = [0.5, 1];
    card.remarks = '  Firm and fresh  ';
    await card.addToCart();
    assert.equal(calls[0][1].length, 2);
    assert.equal(calls[0][2], 'Firm and fresh');
    assert.equal(card.remarks, '');
    const failed = setup(false);
    failed.card.qtys[0] = 2;
    failed.card.remarks = 'Keep unripe';
    await failed.card.addToCart();
    assert.equal(failed.card.remarks, 'Keep unripe');
    assert.equal(failed.card.qtys[0], 2);
});

test('remarks alone cannot add a product without a quantity', async () => {
    const { card, calls } = setup();
    card.remarks = 'No cuts';
    await card.addToCart();
    assert.equal(calls.length, 0);
});

test('cart quantity and remove requests include the exact line key', async () => {
    const { cart } = setup();
    const sent = [];
    cart.send = async (url, body) => { sent.push(body); return true; };
    const line = { product_id: 5, variant_index: 0, key: '5:0:remark-key', min: 0.5 };
    await cart.setQty(line, 2);
    await cart.remove(line);
    assert.equal(sent[0].key, line.key);
    assert.equal(sent[1].key, line.key);
});
