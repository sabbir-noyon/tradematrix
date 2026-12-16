'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/catalog-estimate.js'), 'utf8');
const quantitySelector = 'input.qty[name="quantity"]';
const variationSelector = 'input[name="variation_id"]';
const options = {
	11: [{ minimum: 1, label: '$8.00' }, { minimum: 5, label: '$6.00' }],
	12: [{ minimum: 1, label: '$7.00' }, { minimum: 3, label: null }],
	13: [{ minimum: 1, label: '$9.00' }],
};
const fallback = 'No estimate for this selection.';
const selection = 'Choose a variation to see an estimate.';
const checking = 'Checking the selected variation…';
const quantityMessage = 'Use a supported whole quantity.';
const native = 'Native price applies';
const current = 'Your quantity';
const cells = (row) => row.children.map((cell) => cell.textContent);

function element() {
	return {
		hidden: true,
		dataset: {},
		textContent: '',
		children: [],
		removed: false,
		attributes: {},
		setAttribute(name, value) {
			this.attributes[name] = value;
		},
		append(...children) {
			this.children.push(...children);
		},
		replaceChildren(...children) {
			this.children = children;
			this.textContent = '';
		},
		removeAttribute(name) {
			if (name === 'data-tmx-catalog') delete this.dataset.tmxCatalog;
		},
		remove() {
			this.removed = true;
		},
	};
}

function cartForm(id, variable = false) {
	const active = [];
	const quantity = { type: 'number', value: '1', min: '1', max: '', step: '1' };
	const variation = { value: '0' };
	const fields = {
		'[name="add-to-cart"]': [{ value: String(id) }],
		[quantitySelector]: [quantity],
		[variationSelector]: variable ? [variation] : [],
		'input[name="product_id"]': variable ? [{ value: String(id) }] : [],
	};
	const controls = {
		on(names, selector, handler) {
			for (const name of names.split(' ')) {
				active.push({ name, selector: handler ? selector : null, handler: handler ?? selector });
			}
			return this;
		},
		off(namespace) {
			for (let index = active.length - 1; index >= 0; index--) {
				if (active[index].name.endsWith(namespace)) active.splice(index, 1);
			}
			return this;
		},
	};
	return {
		classList: { contains: (name) => name === 'variations_form' && variable },
		controls,
		fields,
		quantity,
		variation,
		active,
		querySelectorAll: (selector) => fields[selector] ?? [],
		trigger(name, target, ...payload) {
			for (const row of [...active]) {
				if (row.name.split('.')[0] === name && (!row.selector || fields[row.selector]?.includes(target))) {
					row.handler({ target }, ...payload);
				}
			}
		},
	};
}

function fixture({ forms = [cartForm(11)], data = JSON.stringify(options), single = true, withoutTierIntrinsics = false } = {}) {
	const ready = [];
	const globalEvents = new Map();
	const view = element();
	const archive = element();
	const output = element();
	const tiers = element();
	const table = element();
	tiers.closest = () => table;
	const fragments = single ? [view, archive] : [archive];
	view.dataset = { product: '11', tmxCatalog: data, fallback, selection, checking, quantity: quantityMessage, native, current };
	view.closest = (selector) => selector === '.summary' ? { querySelectorAll: () => forms } : null;
	view.querySelector = (selector) => ({
		'[data-tmx-catalog-price]': output,
		'[data-tmx-catalog-tiers]': tiers,
	})[selector] ?? null;
	archive.textContent = 'Wholesale estimate $8.00';

	const context = vm.createContext({
		jQuery(value) {
			if (typeof value === 'function') ready.push(value);
			else return value.controls;
		},
		window: {
			addEventListener(name, callback) {
				globalEvents.set(name, callback);
			},
		},
		document: {
			querySelector: () => single && !view.removed ? view : null,
			querySelectorAll: (selector) => (selector === '[data-tmx-catalog-archive]' ? [archive] : fragments).filter((fragment) => !fragment.removed),
			createElement: element,
		},
	});
	if (withoutTierIntrinsics) {
		vm.runInContext('delete Object.hasOwn; delete Array.prototype.findLast;', context);
	}
	vm.runInContext(source, context, { filename: 'catalog-estimate.js' });

	return {
		view, archive, output, tiers, table, fragments, forms,
		boot: () => ready.shift()(),
		pagehide: () => globalEvents.get('pagehide')(),
		restore: (persisted) => globalEvents.get('pageshow')({ persisted }),
	};
}

test('uses exactly one product-matched native form and handles delegated quantity changes', () => {
	const unrelated = cartForm(21);
	const match = cartForm(11);
	const page = fixture({ forms: [unrelated, match] });
	page.boot();
	assert.equal(page.view.hidden, false);
	assert.equal(page.output.textContent, '$8.00');
	assert.equal(unrelated.active.length, 0);
	match.quantity.value = '5';
	match.trigger('change', match.quantity);
	assert.equal(page.output.textContent, '$6.00');
	assert.deepEqual(page.tiers.children.map(cells), [['1–4', '$8.00'], ['5–10000', '$6.00']]);
	assert.equal(page.table.hidden, false);
	assert.equal(page.tiers.children[1].attributes['aria-current'], 'true');
	assert.equal(page.tiers.children[1].children[0].children[0].textContent, current);
	assert.equal(page.tiers.children[0].attributes['aria-current'], undefined);
});

test('displays and updates quantity tiers without newer JavaScript intrinsics', () => {
	const form = cartForm(11);
	const page = fixture({ forms: [form], withoutTierIntrinsics: true });
	page.boot();
	assert.equal(page.output.textContent, '$8.00');
	assert.equal(page.table.hidden, false);
	form.quantity.value = '5';
	form.trigger('input', form.quantity);
	assert.equal(page.output.textContent, '$6.00');
	assert.equal(page.tiers.children[1].attributes['aria-current'], 'true');
});

test('clears estimates rather than guessing at absent, duplicate or mismatched controls', () => {
	const missing = cartForm(11);
	missing.fields[quantitySelector] = [];
	const mismatch = cartForm(21);
	const duplicate = [cartForm(11), cartForm(11)];
	const ambiguousQuantity = cartForm(11);
	ambiguousQuantity.fields[quantitySelector].push({ ...ambiguousQuantity.quantity });
	for (const forms of [[missing], [mismatch], duplicate, [ambiguousQuantity]]) {
		const page = fixture({ forms });
		page.boot();
		assert.equal(page.view.removed, true);
		assert.equal(Object.hasOwn(page.view.dataset, 'tmxCatalog'), false);
	}
});

test('stale variation notifications cannot overwrite the current native ID', () => {
	const form = cartForm(11, true);
	const page = fixture({ forms: [form] });
	page.boot();
	assert.equal(page.output.textContent, selection);
	form.variation.value = '12';
	form.trigger('show_variation', null, { variation_id: 12 }, true);
	assert.equal(page.output.textContent, '$7.00');

	// A supported form still carries a new native control after it is replaced.
	form.fields[variationSelector] = [{ value: '13' }];
	form.trigger('show_variation', null, { variation_id: 12 }, true);
	assert.equal(page.output.textContent, fallback);
	form.trigger('show_variation', null, { variation_id: 13 }, true);
	assert.equal(page.output.textContent, '$9.00');
	form.trigger('show_variation', null, { variation_id: 12 }, true);
	assert.equal(page.output.textContent, '$9.00');

	form.fields[variationSelector][0].value = '0';
	form.trigger('reset_data', null);
	assert.equal(page.output.textContent, selection);
	assert.equal(page.tiers.children.length, 0);
});

test('supports compatible quantity bounds and skips unsupported quantities and steps', () => {
	const form = cartForm(11);
	const page = fixture({ forms: [form] });
	page.boot();
	form.quantity.min = '3';
	form.quantity.max = '6';
	form.quantity.value = '5';
	form.trigger('input', form.quantity);
	assert.deepEqual(page.tiers.children.map(cells), [['3–4', '$8.00'], ['5–6', '$6.00']]);
	assert.equal(page.output.textContent, '$6.00');
	for (const invalid of ['2', '7', '2.5', '1e1', '10001']) {
		form.quantity.value = invalid;
		form.trigger('input', form.quantity);
		assert.equal(page.output.textContent, quantityMessage);
		assert.equal(page.table.hidden, true);
	}
	form.quantity.value = '5';
	for (const [key, value] of [['step', '2'], ['step', 'any'], ['min', '2.5'], ['min', '0x3']]) {
		const previous = form.quantity[key];
		form.quantity[key] = value;
		form.trigger('change', form.quantity);
		assert.equal(page.output.textContent, quantityMessage);
		assert.equal(page.table.hidden, true);
		assert.equal(page.tiers.children.length, 0);
		form.quantity[key] = previous;
	}
	form.quantity.type = 'hidden';
	form.trigger('change', form.quantity);
	assert.equal(page.output.textContent, '$6.00');
	assert.equal(page.tiers.children.length, 0);
});

test('a native individually-sold variation excludes other quantities', () => {
	const form = cartForm(11, true);
	const page = fixture({ forms: [form] });
	page.boot();
	form.variation.value = '12';
	form.trigger('show_variation', null, { variation_id: 12, is_sold_individually: 'yes' }, true);
	assert.equal(page.output.textContent, '$7.00');
	assert.equal(page.tiers.children.length, 0);
	form.quantity.value = '2';
	form.trigger('change', form.quantity);
	assert.equal(page.output.textContent, quantityMessage);
});

test('discards captured estimates, dynamic fragments and all listeners on navigation', () => {
	const form = cartForm(11);
	const page = fixture({ forms: [form] });
	page.boot();
	page.restore(false);
	assert.equal(page.output.textContent, '$8.00');

	const lateArchive = element();
	lateArchive.textContent = 'Wholesale estimate $7.00';
	page.fragments.push(lateArchive);
	page.pagehide();
	for (const fragment of page.fragments) {
		assert.equal(fragment.removed, true);
		assert.equal(fragment.textContent, '');
	}
	assert.equal(Object.hasOwn(page.view.dataset, 'tmxCatalog'), false);
	assert.equal(page.output.textContent, '');
	assert.equal(page.tiers.children.length, 0);
	assert.equal(form.active.length, 0);
	page.restore(true);
	form.quantity.value = '5';
	form.trigger('change', form.quantity);
	assert.equal(page.output.textContent, '');
});

test('handles navigation before ready and restoration of an archive-only page', () => {
	const early = fixture();
	early.pagehide();
	early.boot();
	assert.equal(early.view.removed, true);
	assert.equal(early.archive.removed, true);
	assert.equal(early.output.textContent, '');

	const archiveOnly = fixture({ single: false });
	assert.equal(archiveOnly.archive.hidden, true);
	archiveOnly.boot();
	assert.equal(archiveOnly.archive.hidden, false);
	archiveOnly.restore(true);
	assert.equal(archiveOnly.archive.removed, true);
	assert.equal(archiveOnly.archive.textContent, '');
});

test('malformed payloads cannot render a personalized estimate', () => {
	for (const data of ['{', 'null', '[]']) {
		const page = fixture({ data });
		page.boot();
		assert.equal(page.view.removed, true);
	}
	const page = fixture({ data: JSON.stringify({ 11: [{ minimum: 1, label: '$8.00' }, null] }) });
	page.boot();
	assert.equal(page.output.textContent, fallback);
	assert.equal(page.tiers.children.length, 0);
});

test('native selection changes invalidate the prior tier before the matching purchasable event', () => {
	const form = cartForm(11, true);
	const page = fixture({ forms: [form] });
	page.boot();
	form.variation.value = '12';
	form.trigger('change', form.variation);
	assert.equal(page.output.textContent, checking);
	assert.equal(page.output.dataset.tmxPriceState, 'status');
	form.trigger('show_variation', null, { variation_id: 12 }, true);
	assert.equal(page.output.textContent, '$7.00');
	assert.equal(page.output.dataset.tmxPriceState, 'amount');
	form.quantity.value = '3';
	form.trigger('change', form.quantity);
	assert.equal(page.output.textContent, native);
	assert.equal(page.output.dataset.tmxPriceState, 'status');
	assert.deepEqual(page.tiers.children.map(cells), [['1–2', '$7.00'], ['3–10000', native]]);

	form.variation.value = '13';
	form.trigger('change', form.variation);
	form.variation.value = '12';
	form.trigger('change', form.variation);
	form.trigger('show_variation', null, { variation_id: 13 }, true);
	assert.equal(page.output.textContent, checking);
	assert.equal(page.output.dataset.tmxPriceState, 'status');
	assert.equal(page.table.hidden, true);
	form.trigger('show_variation', null, { variation_id: 12 }, false);
	assert.equal(page.output.textContent, fallback);
	assert.equal(page.output.dataset.tmxPriceState, 'status');
	assert.equal(page.tiers.children.length, 0);
});
