/* global firepunchMediaVariants */
(function () {
	'use strict';

	const selector = '[data-firepunch-attachment]';
	const initialized = new WeakSet();

	async function requestVariants(id, stage, rows) {
		const body = new URLSearchParams({
			action: 'firepunch_media_variants',
			_ajax_nonce: firepunchMediaVariants.nonce,
			id,
			stage,
		});
		for (const [format, row] of rows) {
			body.set(`versions[${format}]`, row.version);
		}
		const response = await fetch(firepunchMediaVariants.url, { method: 'POST', body });
		if (response.ok) {
			const payload = await response.json();
			if (payload.success && payload.data?.rows) {
				return payload.data;
			}
		}
		throw new Error(firepunchMediaVariants.failure);
	}

	function loadDetails(details) {
		const id = details.dataset.firepunchAttachment;
		if (!id || !details.isConnected || initialized.has(details)) {
			return;
		}

		initialized.add(details);
		const list = details.querySelector('ul');
		const status = details.querySelector('[role="status"]');
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button-link';
		button.textContent = firepunchMediaVariants.refresh;
		details.append(button);
		list.setAttribute('aria-live', 'polite');
		const current = new Map();
		let timer;
		let pending = false;

		function scheduleRefresh(delay = 5000) {
			window.clearTimeout(timer);
			timer = window.setTimeout(() => refresh(true), delay);
		}

		async function checkPublic(probes) {
			if (!probes.size) {
				return;
			}
			try {
				const { rows, stale } = await requestVariants(id, 'public', probes);
				let refreshStale = false;
				for (const [format, row] of probes) {
					if (!details.isConnected || current.get(format) !== row) {
						continue;
					}
					const result = rows[format];
					if (!result) {
						refreshStale = refreshStale || stale;
						row.publicStatus.textContent = firepunchMediaVariants.publicFailure;
						continue;
					}
					row.publicStatus.innerHTML = result.html;
					row.publicStatus.classList.toggle('firepunch-variant-verified', result.verified);
					if (!row.metrics.textContent) {
						if (row.source === 'current' || result.sourceCurrent) {
							row.metrics.textContent = result.verifiedMetrics;
						} else if (row.source === 'legacy_source') {
							row.metrics.textContent = result.recordedMetrics;
						}
					}
				}
				if (refreshStale) {
					scheduleRefresh(0);
				}
			} catch {
				for (const [format, row] of probes) {
					if (current.get(format) === row) {
						row.publicStatus.textContent = firepunchMediaVariants.publicFailure;
					}
				}
			}
		}

		async function refresh(automatic = false) {
			window.clearTimeout(timer);
			if (!details.isConnected || (automatic && !details.getClientRects().length)) {
				return;
			}
			if (automatic && document.hidden) {
				scheduleRefresh();
				return;
			}
			if (button.disabled) {
				scheduleRefresh();
				return;
			}

			button.disabled = true;
			if (!automatic) {
				list.setAttribute('aria-busy', 'true');
				status.textContent = firepunchMediaVariants.checking;
			}
			try {
				const result = await requestVariants(id, 'local', automatic ? current : []);
				pending = result.pending;
				const probes = new Map();
				for (const [format, row] of Object.entries(result.rows)) {
					const previous = list.querySelector(`[data-firepunch-format="${format}"]`);
					if (!previous) {
						continue;
					}
					// The endpoint returns escaped list rows, just like the initial render.
					previous.insertAdjacentHTML('beforebegin', row.html);
					const element = previous.previousElementSibling;
					previous.remove();
					current.set(format, row);
					if (row.probe) {
						row.metrics = element.querySelector('[data-firepunch-metrics]');
						row.publicStatus = element.querySelector('[data-firepunch-public]');
						probes.set(format, row);
					}
				}
				list.hidden = false;
				status.textContent = '';
				checkPublic(probes);
			} catch {
				list.hidden = !automatic;
				status.textContent = firepunchMediaVariants.failure;
			} finally {
				button.disabled = false;
				list.removeAttribute('aria-busy');
				if (pending && details.isConnected) {
					scheduleRefresh();
				}
			}
		}

		button.addEventListener('click', () => refresh());
		refresh();
	}

	const observer = new MutationObserver((changes) => {
		for (const { addedNodes } of changes) {
			for (const node of addedNodes) {
				if (node.nodeType === Node.ELEMENT_NODE) {
					if (node.matches(selector)) {
						loadDetails(node);
					}
					node.querySelectorAll(selector).forEach(loadDetails);
				}
			}
		}
	});
	// WordPress only inserts the summary markup when it renders attachment details.
	observer.observe(document.body, { childList: true, subtree: true });
	document.querySelectorAll(selector).forEach(loadDetails);
})();
