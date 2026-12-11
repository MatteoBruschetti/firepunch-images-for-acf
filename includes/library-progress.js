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
	const lastRun = document.getElementById('firepunch-library-last-run');
	const diagnostics = document.getElementById('firepunch-queue-diagnostics');
	const oldestJob = diagnostics.querySelector('strong');
	const progressFields = ['phase', 'percent', 'checked', 'pending', 'queue', 'failed'];
	let active = panel.dataset.active === '1';
	let starting = false;
	let polling = false;
	let running = false;
	let expired = false;
	let loadingDiagnostics = false;
	let progress;
	let timer;
	let pollDelay = active ? 5000 : 30000;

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
		const changed = !progress || progressFields.some(name => snapshot[name] !== progress[name]);
		const fallbackChanged = snapshot.fallback !== progress?.fallback;
		progress = snapshot;
		active = snapshot.active;
		pollDelay = changed || fallbackChanged ? (active ? 5000 : 30000) : Math.min(pollDelay * 2, active ? 30000 : 60000);
		form.hidden = active;
		report.hidden = !snapshot.visible;
		bar.value = snapshot.percent;
		panel.querySelector('[data-count="percent"]').textContent = `${snapshot.percent}%`;
		for (const name of ['processed', 'queue', 'failed']) {
			panel.querySelector(`[data-count="${name}"]`).textContent = snapshot[name];
		}
		const message = snapshot.visible ? snapshot.status : '';
		if (status.textContent !== message) {
			status.textContent = message;
		}
		lastRun.textContent = snapshot.last_run;
		fallbackNote.hidden = !snapshot.fallback;
		errorLink.hidden = !snapshot.has_errors;
		const rows = Object.entries(snapshot.rows);
		for (const [name, value] of rows) {
			panel.querySelector(`[data-total="${name}"]`).textContent = value;
		}
		totals.hidden = rows.length === 0;
		return changed;
	}

	async function runBatch() {
		if (running || expired || !progress?.fallback || document.hidden) {
			return;
		}
		running = true;
		window.clearTimeout(timer);
		let advanced = false;
		try {
			advanced = render(await request('firepunch_run_library_batch'));
		} catch {
			status.textContent = expired ? panel.dataset.reloadMessage : panel.dataset.retryMessage;
		} finally {
			running = false;
			scheduleRefresh();
		}
		if (active && advanced) {
			void runBatch();
		}
	}

	function scheduleRefresh() {
		window.clearTimeout(timer);
		if (!running && !starting && !polling && !expired && !document.hidden) {
			timer = window.setTimeout(refresh, pollDelay);
		}
	}

	async function refresh() {
		window.clearTimeout(timer);
		if (running || starting || polling || expired || document.hidden) {
			return;
		}
		polling = true;
		try {
			const previous = progress;
			const snapshot = await request('firepunch_library_progress');
			if (!starting && progress === previous) {
				render(snapshot);
				void runBatch();
			}
		} catch {
			pollDelay = Math.min(pollDelay * 2, active ? 30000 : 60000);
			if (!starting && (active || expired)) {
				status.textContent = expired ? panel.dataset.reloadMessage : panel.dataset.retryMessage;
			}
		} finally {
			polling = false;
			scheduleRefresh();
		}
	}

	form.addEventListener('submit', async event => {
		event.preventDefault();
		if (active || starting || expired) {
			return;
		}
		starting = true;
		button.disabled = true;
		status.textContent = panel.dataset.startMessage;
		try {
			render(await request('firepunch_start_library_conversion'));
			void runBatch();
		} catch (error) {
			status.textContent = error.message && expired ? error.message : panel.dataset.startError;
		} finally {
			starting = false;
			button.disabled = expired;
			scheduleRefresh();
		}
	});

	diagnostics.addEventListener('toggle', async () => {
		if (!diagnostics.open || loadingDiagnostics) {
			return;
		}
		if (expired) {
			oldestJob.textContent = panel.dataset.reloadMessage;
			return;
		}
		loadingDiagnostics = true;
		oldestJob.textContent = diagnostics.dataset.loading;
		try {
			const result = await request('firepunch_library_diagnostics');
			oldestJob.textContent = result.oldest;
		} catch {
			oldestJob.textContent = expired ? panel.dataset.reloadMessage : diagnostics.dataset.error;
		} finally {
			loadingDiagnostics = false;
		}
	});
	diagnostics.hidden = false;

	document.addEventListener('visibilitychange', refresh);
	scheduleRefresh();
})();
