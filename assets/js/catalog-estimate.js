/* global jQuery */
(function ($) {
	'use strict';

	const maxQuantity = 10000;
	const positiveId = /^[1-9][0-9]*$/;
	const nonnegativeInteger = /^(?:0|[1-9][0-9]*)$/;
	const privateFragment = '[data-tmx-private-catalog]';
	const scope = '.tmxCatalog';
	let active = true;
	let dispose = null;

	function removeFragment(fragment) {
		fragment.removeAttribute('data-tmx-catalog');
		fragment.replaceChildren();
		fragment.remove();
	}

	function discard() {
		active = false;
		dispose?.();
		dispose = null;
		for (const fragment of document.querySelectorAll(privateFragment)) {
			removeFragment(fragment);
		}
	}

	window.addEventListener('pagehide', discard, { once: true });
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) discard();
	});

	const field = (form, selector) => {
		const fields = form.querySelectorAll(selector);
		return fields.length === 1 ? fields[0] : null;
	};
	const itemField = 'input[name="variation_id"]';
	const quantityField = 'input.qty[name="quantity"]';

	function quantityBounds(input) {
		if (!input || input.disabled || (input.type !== 'number' && input.type !== 'hidden' &&
			!(input.type === 'text' && input.readOnly)) || (input.step && input.step !== '1') ||
			(input.min && !nonnegativeInteger.test(input.min)) || (input.max && !nonnegativeInteger.test(input.max))) {
			return null;
		}

		const min = Number(input.min || 1);
		const max = Number(input.max || maxQuantity);
		if (!Number.isSafeInteger(min) || !Number.isSafeInteger(max) || min < 0 ||
			max < Math.max(1, min) || min > maxQuantity) {
			return null;
		}

		const minimum = Math.max(1, min);
		const maximum = Math.min(max, maxQuantity);
		if (input.type === 'hidden' || input.readOnly) {
			const fixed = Number(input.value);
			if (!/^[1-9][0-9]{0,4}$/.test(input.value) || fixed < minimum || fixed > maximum) {
				return null;
			}
			return [fixed, fixed];
		}
		return [minimum, maximum];
	}

	function schedule(options, id) {
		const rows = id && Object.prototype.hasOwnProperty.call(options, id) ? options[id] : null;
		if (!Array.isArray(rows) || rows.length > 12 || rows[0]?.minimum !== 1 || !rows.every((row, index) =>
			row && Number.isInteger(row.minimum) && row.minimum <= maxQuantity &&
			(!index || rows[index - 1].minimum < row.minimum) && (row.label === null || typeof row.label === 'string')
		)) {
			return [];
		}
		return rows;
	}

	$(() => {
		if (!active) {
			discard();
			return;
		}

		for (const card of document.querySelectorAll('[data-tmx-catalog-archive]')) {
			card.hidden = false;
		}
		const view = document.querySelector('[data-tmx-catalog]');
		if (!view) return;

		const productId = view.dataset.product;
		const forms = Array.from(view.closest('.summary')?.querySelectorAll('form.cart') ?? []).filter((form) =>
			positiveId.test(productId) && field(form, '[name="add-to-cart"]')?.value === productId
		);
		const form = forms.length === 1 ? forms[0] : null;
		const variable = form?.classList.contains('variations_form');
		const output = view.querySelector('[data-tmx-catalog-price]');
		const tiers = view.querySelector('[data-tmx-catalog-tiers]');
		const table = tiers?.closest('table');
		if (!form || !output || !table || !field(form, quantityField) || (variable &&
			(field(form, 'input[name="product_id"]')?.value !== productId || !field(form, itemField)))) {
			removeFragment(view);
			return;
		}

		let options;
		try {
			options = JSON.parse(view.dataset.tmxCatalog);
		} catch {
			removeFragment(view);
			return;
		}
		if (!options || typeof options !== 'object' || Array.isArray(options)) {
			removeFragment(view);
			return;
		}

		const { fallback, selection, checking, quantity: quantityMessage, native, current } = view.dataset;
		const controls = $(form);
		let selected = variable ? null : productId;
		let resolved = false;
		let soldIndividually = false;
		dispose = () => {
			controls.off(scope);
			options = null;
			selected = null;
			output.textContent = '';
			tiers.replaceChildren();
			removeFragment(view);
		};

		function announce(message, state = 'status') {
			const text = message ?? fallback ?? '';
			output.dataset.tmxPriceState = state;
			if (output.textContent !== text) output.textContent = text;
		}

		function render() {
			if (!active) return;

			const input = field(form, quantityField);
			const bounds = quantityBounds(input);
			const nativeId = variable ? field(form, itemField)?.value : productId;
			const id = nativeId === selected ? selected : null;
			const rows = schedule(options, id);
			const raw = input?.value ?? '';
			const quantity = /^[1-9][0-9]{0,4}$/.test(raw) ? Number(raw) : 0;

			table.hidden = true;
			tiers.replaceChildren();
			if (!rows.length) {
				if (variable && !positiveId.test(nativeId ?? '')) announce(selection);
				else if (variable && !resolved) announce(checking);
				else announce(fallback);
				return;
			}
			if (!bounds) {
				announce(quantityMessage);
				return;
			}
			const [minimum, limit] = bounds;
			const maximum = soldIndividually ? Math.min(1, limit) : limit;
			if (quantity < minimum || quantity > maximum) {
				announce(quantityMessage);
				return;
			}

			let activeTierIndex = rows.length - 1;
			while (activeTierIndex > 0 && rows[activeTierIndex].minimum > quantity) {
				activeTierIndex--;
			}
			const activeTier = rows[activeTierIndex];
			announce(activeTier?.label ?? native, activeTier?.label ? 'amount' : 'status');
			if (rows.length < 2) return;

			const entries = rows.flatMap((row, index) => {
				const next = rows[index + 1];
				const first = Math.max(minimum, row.minimum);
				const last = Math.min(maximum, next ? next.minimum - 1 : maxQuantity);
				if (first > last) return [];
				const entry = document.createElement('tr');
				const threshold = document.createElement('th');
				threshold.scope = 'row';
				threshold.textContent = first === last ? String(first) : first + '–' + last;
				const amount = document.createElement('td');
				amount.textContent = row.label ?? native ?? fallback ?? '';
				if (row === activeTier) {
					entry.setAttribute('aria-current', 'true');
					const marker = document.createElement('span');
					marker.className = 'tmx-estimate__current';
					marker.textContent = current ?? '';
					threshold.append(marker);
				}
				entry.append(threshold, amount);
				return [entry];
			});
			if (entries.length > 1) {
				tiers.append(...entries);
				table.hidden = false;
			}
		}

		if (variable) {
			controls
				.on('woocommerce_variation_select_change.tmxCatalog hide_variation.tmxCatalog reset_data.tmxCatalog', () => {
					selected = null;
					resolved = false;
					soldIndividually = false;
					render();
				})
				.on('woocommerce_variation_has_changed.tmxCatalog', render)
				.on('change.tmxCatalog', itemField, () => {
					if (field(form, itemField)?.value !== selected) {
						selected = null;
						resolved = false;
						soldIndividually = false;
					}
					render();
				})
				.on('show_variation.tmxCatalog', (event, variation, purchasable) => {
					const id = String(variation?.variation_id);
					if (positiveId.test(id) && id === field(form, itemField)?.value) {
						selected = purchasable === true ? id : null;
						resolved = true;
						soldIndividually = variation.is_sold_individually === 'yes';
					}
					render();
				});
		}
		controls.on('input.tmxCatalog change.tmxCatalog', quantityField, render);
		render();
		view.hidden = false;
	});
})(jQuery);
