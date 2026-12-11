(() => {
	const panel = document.getElementById('firepunch-library-progress');
	if (!panel) {
		return;
	}

	const form = panel.querySelector('form');
	const button = form.querySelector('button');
	const report = document.getElementById('firepunch-library-report');
	const bar = report.querySelector('progress');
	const status = document.getElementById('firepunch-library-status');
	const fallbackNote = document.getElementById('firepunch-library-fallback');
	const errorLink = document.getElementById('firepunch-library-failed');
	const totals = document.getElementById('firepunch-library-totals');
	let active = panel.dataset.active === '1';
	let starting = false;
	let polling = false;
	let running = false;
	let expired = false;
	let progress;
	let timer;

	async function request(action) {
		const response = await fetch(window.ajaxurl, {
			method: 'POST',
			body: new URLSearchParams({ action, _ajax_nonce: panel.dataset.nonce }),
		});
		if (response.status === 400 || response.status === 403) {
			expired = true;
			throw new Error(panel.dataset.reloadMessage);
		}

		const result = await response.json();
		if (!response.ok || !result.success || !result.data) {
			throw new Error(typeof result.data === 'string' ? result.data : '');
		}
		return result.data;
	}

	function render(snapshot) {
		progress = snapshot;
		active = snapshot.active;
		button.setAttribute('aria-disabled', String(active));
		report.hidden = false;
		bar.value = snapshot.percent;
		panel.querySelector('[data-count="percent"]').textContent = `${snapshot.percent}%`;
		for (const name of ['checked', 'pending', 'failed']) {
			panel.querySelector(`[data-count="${name}"]`).textContent = snapshot[name];
		}
		if (status.textContent !== snapshot.status) {
			status.textContent = snapshot.status;
		}
		fallbackNote.hidden = !snapshot.fallback;
		errorLink.hidden = !snapshot.has_errors;
		for (const [name, value] of Object.entries(snapshot.rows)) {
			panel.querySelector(`[data-total="${name}"]`).textContent = value;
		}
		totals.hidden = active;
	}

	async function runBatch() {
		if (running || expired || !progress?.fallback || document.hidden) {
			return;
		}
		running = true;
		let advanced = false;
		try {
			const snapshot = await request('firepunch_run_library_batch');
			advanced = ['checked', 'pending', 'failed', 'percent'].some(name => snapshot[name] !== progress[name]);
			render(snapshot);
		} catch {
			status.textContent = expired ? panel.dataset.reloadMessage : panel.dataset.retryMessage;
		} finally {
			running = false;
		}
		if (active && advanced) {
			void runBatch();
		}
	}

	async function refresh() {
		window.clearTimeout(timer);
		if (!active || polling || expired || document.hidden) {
			return;
		}
		polling = true;
		try {
			const previous = progress;
			const snapshot = await request('firepunch_library_progress');
			if (progress === previous) {
				render(snapshot);
			}
			void runBatch();
		} catch {
			status.textContent = expired ? panel.dataset.reloadMessage : panel.dataset.retryMessage;
		} finally {
			polling = false;
		}
		if (active && !expired) {
			timer = window.setTimeout(refresh, 2000);
		}
	}

	form.addEventListener('submit', async event => {
		event.preventDefault();
		if (active || starting || expired) {
			return;
		}
		starting = true;
		button.setAttribute('aria-disabled', 'true');
		status.textContent = panel.dataset.startMessage;
		try {
			render(await request('firepunch_start_library_conversion'));
			void runBatch();
			void refresh();
		} catch (error) {
			status.textContent = error.message && expired ? error.message : panel.dataset.startError;
			button.setAttribute('aria-disabled', String(expired));
		} finally {
			starting = false;
		}
	});

	document.addEventListener('visibilitychange', refresh);
	void refresh();
})();
