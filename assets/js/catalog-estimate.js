/* global jQuery */
(function ($) {
	'use strict';

	$(() => {
		const fragments = document.querySelectorAll('[data-tmx-private-catalog]');
		const view = document.querySelector('[data-tmx-catalog]');
		let active = true;
		const discard = () => {
			active = false;
			for (const fragment of fragments) {
				fragment.removeAttribute('data-tmx-catalog');
				fragment.remove();
			}
		};
		window.addEventListener('pagehide', discard, { once: true });
		window.addEventListener('pageshow', (event) => {
			if (event.persisted) discard();
		});
		if (!view) return;

		const form = view.closest('.summary')?.querySelector('form.cart');
		if (!form) return;

		const output = view.querySelector('[data-tmx-catalog-price]');
		const tiers = view.querySelector('[data-tmx-catalog-tiers]');
		const options = JSON.parse(view.dataset.tmxCatalog);
		const fallback = view.dataset.fallback;
		const variable = form.classList.contains('variations_form');
		const originalSelection = form.querySelector('input[name="variation_id"]');
		let selected = variable ? null : view.dataset.product;

		function render() {
			if (!active) return;
			const input = form.querySelector('input.qty');
			const raw = input?.value ?? '1';
			const rows = variable && originalSelection?.value !== selected ? [] : options[selected] ?? [];
			const quantity = /^[1-9][0-9]{0,4}$/.test(raw) ? Number(raw) : 0;
			const minimum = Math.max(1, Number(input?.min || 1));
			const maximum = Math.min(10000, Number(input?.max || 10000));
			const wholeStep = Number.isInteger(minimum) && Number.isInteger(maximum) &&
				(!input?.step || input.step === '1');
			const current = wholeStep && quantity >= minimum && quantity <= maximum
				? rows.findLast((row) => row.minimum <= quantity)
				: null;

			output.textContent = current?.label ?? fallback;
			tiers.replaceChildren();
			if (!wholeStep || rows.length < 2) return;

			const entries = rows.flatMap((row, index) => {
				const next = rows[index + 1];
				const first = Math.max(minimum, row.minimum);
				const last = Math.min(maximum, next ? next.minimum - 1 : 10000);
				if (first > last) return [];
				const entry = document.createElement('li');
				const interval = first === last ? String(first) : first + '–' + last;
				entry.textContent = interval + ': ' + (row.label ?? fallback);
				return [entry];
			});
			if (entries.length > 1) tiers.append(...entries);
		}

		if (variable) {
			$(form)
				.on('woocommerce_variation_select_change hide_variation reset_data', () => {
					selected = null;
					render();
				})
				.on('woocommerce_variation_has_changed', render)
				.on('show_variation', (event, variation, purchasable) => {
					const id = String(variation.variation_id);
					if (id !== originalSelection?.value) return;
					selected = purchasable ? id : null;
					render();
				});
		}
		form.addEventListener('input', render);
		form.addEventListener('change', render);
		render();
		view.hidden = false;
	});
})(jQuery);
