/** Read-only previews and checks. Scan and rebuild are explicit, independent actions. */
(function () {
	'use strict';

	const ui = window.LLMF_UI;
	const find = (selector, node = document) => node.querySelector(selector);
	const all = (selector, node = document) => Array.from(node.querySelectorAll(selector));
	if (!ui || !find('#llmf-diagnostics')) return;

	const { i18n: text, previewNonce, mechanicsNonce } = ui.config;
	const format = (template, ...values) => template.replace(/%(\d+)\$s/g, (_, index) => values[index - 1]);
	const emit = (type, detail) => document.dispatchEvent(new CustomEvent('llmf:' + type, { detail }));
	const date = (iso) => new Date(iso).toLocaleString(document.documentElement.lang.replace(/_/g, '-') || undefined);
	const version = (data) => format(text.probeVersion, date(data.checkedAt || data.generatedAt), data.revision.slice(0, 8));
	const itemName = (post) => post ? '#' + post.id + ' · ' + (post.title || text.probeNoAccess) : text.probeMissing;
	const access = (code) => code === 'disabled' ? text.probeDisabled : text[code];
	const line = (parent, message, tone = '') => {
		const row = document.createElement('p');
		row.textContent = message;
		row.className = 'llmf-check__item';
		if (tone) row.dataset.tone = tone;
		parent.append(row);
		return row;
	};

	const panel = (name, selector) => {
		const root = find(selector);
		const status = find('[data-llmf-' + name + '-status]', root);
		const details = find('details', root);
		const input = find('#llmf-' + name + '-id', root);
		return {
			root, input, busy: false, serial: 0,
			say(message, tone = '') {
				status.dataset.tone = tone;
				status.textContent = message;
			},
			technical(data) {
				if (!details) return;
				details.hidden = !data;
				find('pre', details).textContent = data ? JSON.stringify(data, null, 2) : '';
			},
			wait(busy) {
				this.busy = busy;
				all('button', root).forEach((button) => {
					if (busy) button.setAttribute('aria-disabled', 'true');
					else button.removeAttribute('aria-disabled');
				});
			},
			reset() {
				this.serial++;
				this.wait(false);
				this.technical(null);
				if (input) input.removeAttribute('aria-invalid');
				this.say('');
			},
			invalid(message) {
				input.setAttribute('aria-invalid', 'true');
				this.say(message, 'error');
				input.focus();
			},
		};
	};

	const preview = panel('preview', '#llmf-preview');
	const compare = panel('compare', '#llmf-compare');
	const diagnostic = panel('diagnostic', '#llmf-diagnostics');
	const coverage = panel('coverage', '#llmf-coverage');
	const rebuild = panel('regenerate', '#llmf-rebuild');

	// Each panel owns its request. A late scan status can never replace an HTTP result.
	const perform = async (job, action, params, pending, render) => {
		if (job.busy) return;
		if (job.input) {
			const id = job.input.value.trim();
			job.input.removeAttribute('aria-invalid');
			if (id && !/^0*[1-9][0-9]*$/.test(id)) return job.invalid(text.probeID);
			params.post_id = id;
		}
		const serial = ++job.serial;
		const revision = ui.state().revision;
		job.wait(true);
		job.say(pending);
		try {
			const result = await ui.request(action, {
				llmf_ui: '1', llmf_revision: revision, nonce: mechanicsNonce, ...params,
			}, { timeout: 40000 });
			if (serial !== job.serial) return;
			if (result.revision !== revision || ui.state().revision !== revision) {
				job.say(text.probeStale, 'warning');
				return;
			}
			render(result);
		} catch (error) {
			if (serial !== job.serial) return;
			const message = error.data?.message || (error.status !== undefined ? error.message : text.server);
			if (job.input && error.data?.field === 'post_id') job.invalid(message);
			else job.say(message || text.server, 'error');
		} finally {
			if (serial === job.serial) job.wait(false);
		}
	};

	const previewLoad = find('[data-llmf-preview-load]');
	const previewCopy = find('[data-llmf-preview-copy]');
	const previewContent = find('[data-llmf-preview-content]');
	const previewMeta = find('[data-llmf-preview-meta]');
	const previewDirty = find('[data-llmf-preview-dirty]');
	const clearPreview = () => {
		previewContent.hidden = true;
		previewContent.textContent = '';
		previewMeta.replaceChildren();
		previewCopy.disabled = true;
		previewCopy.removeAttribute('aria-disabled');
		previewCopy.textContent = text.probeCopy;
	};
	previewLoad.addEventListener('click', () => {
		if (preview.busy) return;
		clearPreview();
		perform(preview, 'llmf_preview_llms', { nonce: previewNonce }, text.previewLoading, (data) => {
			if (!data.enabled) return preview.say(text.previewDisabled, 'warning');
			previewContent.textContent = data.content;
			previewContent.hidden = false;
			previewCopy.textContent = data.truncated ? text.probeShortCopy : text.probeCopy;
			previewCopy.disabled = !data.content || ui.state().dirty;
			previewDirty.hidden = !ui.state().dirty;
			const cache = { cached: text.cacheCached, needs_regeneration: text.cacheNeedsRegen, not_cached: text.cacheNotCached };
			[version(data), cache[data.cacheStatus], data.truncated && text.previewTruncated].filter(Boolean).forEach((label) => {
				const badge = document.createElement('span');
				badge.textContent = label;
				previewMeta.append(badge);
			});
			preview.say(data.truncated ? text.previewTruncated : text.previewReady, data.truncated ? 'warning' : 'success');
		});
	});
	previewCopy.addEventListener('click', async () => {
		if (preview.busy || previewCopy.disabled || previewCopy.hasAttribute('aria-disabled')) return;
		const serial = preview.serial;
		previewCopy.setAttribute('aria-disabled', 'true');
		const copied = await ui.copy(previewContent.textContent).catch(() => false);
		if (serial !== preview.serial) return;
		previewCopy.removeAttribute('aria-disabled');
		preview.say(copied ? text.copySuccess : text.copyError, copied ? 'success' : 'error');
		if (!copied) {
			previewContent.focus();
			window.getSelection()?.selectAllChildren(previewContent);
		}
	});

	const warnings = (container, output) => {
		const reasons = Object.values(output.denialReasons || {}).flat();
		const messages = new Set(reasons);
		(output.warnings || []).forEach((warning) => {
			if (reasons.includes(warning) || warning === 'not_exportable') return;
			messages.add(text['warning_' + warning] || text.probeWarning);
		});
		if ((output.warnings || []).includes('not_exportable') || output.indexAccess === 'not_exportable' || output.markdownAccess === 'not_exportable') {
			messages.add(text.probeProblem);
		}
		messages.forEach((message) => line(container, message, 'warning'));
	};

	const comparison = find('[data-llmf-comparison]');
	const trials = all('[data-llmf-trial]');
	const narrow = window.matchMedia('(max-width: 782px)');
	let view = 'root';
	let side = 'saved';
	const showOutput = () => {
		find('[data-llmf-sides]').hidden = !narrow.matches;
		all('[data-llmf-view]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.llmfView === view)));
		all('[data-llmf-pick]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.llmfPick === side)));
		all('[data-llmf-output]').forEach((node) => { node.hidden = node.dataset.llmfOutput !== view; });
		all('[data-llmf-side]').forEach((node) => { node.hidden = narrow.matches && node.dataset.llmfSide !== side; });
	};
	if (narrow.addEventListener) narrow.addEventListener('change', showOutput);
	else narrow.addListener(showOutput);
	const activeFragment = () => find('[data-llmf-output="' + view + '"] [data-llmf-side="' + side + '"] pre');
	all('[data-llmf-view], [data-llmf-pick]').forEach((button) => button.addEventListener('click', () => {
		const scroll = button.dataset.llmfPick ? activeFragment().scrollTop : null;
		if (button.dataset.llmfView) view = button.dataset.llmfView;
		if (button.dataset.llmfPick) side = button.dataset.llmfPick;
		showOutput();
		if (scroll !== null) activeFragment().scrollTop = scroll;
	}));
	const diff = (a, b) => {
		if (a === b) return text.probeSame;
		const rows = (s) => s ? s.replace(/\n$/, '').split('\n') : [];
		const first = rows(a);
		const second = rows(b);
		let lineNumber = 0;
		while (lineNumber < Math.min(first.length, second.length) && first[lineNumber] === second[lineNumber]) lineNumber++;
		return format(text.probeDiff, lineNumber + 1, first.length, second.length);
	};
	const doCompare = () => {
		if (compare.busy) return;
		comparison.hidden = true;
		const fields = {};
		trials.forEach((select) => { fields[select.dataset.llmfTrial] = select.value; });
		perform(compare, 'llmf_compare_modes', fields, text.probeCompare, (data) => {
			const details = {};
			for (const kind of ['root', 'markdown']) {
				const area = find('[data-llmf-output="' + kind + '"]');
				const a = data.saved[kind];
				const b = data.selected[kind];
				find('[data-llmf-differences]', area).textContent = a || b ? diff(a, b) : '';
				for (const key of ['saved', 'selected']) {
					const output = data[key];
					const post = output.post;
					const cell = find('[data-llmf-side="' + key + '"]', area);
					const notes = find('[data-llmf-notes]', cell);
					notes.replaceChildren();
					find('[data-llmf-mode]', cell).textContent = [
						output.indexMode === 'structured' ? text.probeStructured : text.probeLegacy,
						output.contentProfile === 'enhanced' ? text.probeEnhanced : text.probeLegacy,
					].join(' · ');
					const content = find('pre', cell);
					content.textContent = output[kind];
					content.hidden = !output[kind];
					if (kind === 'root') {
						if (!output.rootEnabled) line(notes, text.previewDisabled);
						if (output.largeRoot) line(notes, text.rootSizeWarning, 'warning');
						if (output.rootTruncated) line(notes, text.previewTruncated, 'warning');
						if (post) line(notes, text.probeIndex + ' · ' + access(post.indexAccess));
					} else {
						line(notes, post ? text.probeMarkdown + ' · ' + access(post.markdownAccess) : text.probeMissing);
						warnings(notes, { ...post, warnings: output.warnings });
						details[key] = { warnings: output.warnings, post };
					}
				}
			}
			compare.technical(details);
			compare.say(itemName(data.selected.post) + ' · ' + version(data));
			view = fields.post_id || compare.input.value.trim() ? 'markdown' : 'root';
			side = 'saved';
			showOutput();
			comparison.hidden = false;
		});
	};
	find('[data-llmf-compare]').addEventListener('click', doCompare);

	const report = find('[data-llmf-report]');
	const renderDiagnostics = (data) => {
		const counts = { available: 0, failed: 0, unable_to_check: 0, skipped: 0 };
		const skipped = { disabled: text.probeDisabled, legacy: text.probeCatalog, no_item: text.probeMissing, not_exportable: text.probeProblem };
		report.replaceChildren();
		line(report, version(data) + ' · ' + itemName(data.post));
		for (const kind of ['root', 'markdown', 'catalog']) {
			const endpoint = text['endpoint_' + kind];
			if (data.skipped[kind]) {
				counts.skipped += 2;
				line(report, endpoint + ' · GET / HEAD · ' + text.probeSkipped + ' · ' + skipped[data.skipped[kind]]);
				continue;
			}
			const header = line(report, endpoint + ' · ');
			const url = data.urls[kind];
			const link = document.createElement('a');
			link.href = url;
			link.textContent = url;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			if (/^https?:\/\//i.test(url)) header.append(link);
			for (const [method, result] of Object.entries(data.endpoints[kind])) {
				counts[result.status]++;
				let advice = '';
				if (result.limited) advice = text.probeLimit;
				else if (result.status === 'unable_to_check') advice = [result.reason, text.probeBlocked].filter(Boolean).join(' ');
				else if (result.status === 'failed') advice = result.httpStatus === 200 ? text.probeFormat : text.probeHTTP;
				const message = [method, result.httpStatus, text[result.status], advice].filter(Boolean).join(' · ');
				line(report, message, result.status === 'available' ? 'success' : 'warning');
			}
		}
		const { post, cache } = data;
		if (cache.rootCached && !data.cacheBefore.rootCached) line(report, text.probeRefreshed);
		if (!cache.rootCached) line(report, text.probeNoMap);
		if (post) {
			line(report, text.probeIndex + ' · ' + access(post.indexAccess));
			line(report, text.probeMarkdown + ' · ' + access(post.markdownAccess));
			if (cache.rootCached && post.indexAccess === 'exportable') line(report, post.inShortMap ? text.probeInMap : text.shortMapMissing);
			if (post.overrideState) {
				line(report, text.descriptionSourceLabel + ' · ' + text['source_' + post.descriptionSource]);
				line(report, text.overrideLabel + ' · ' + text['override_' + post.overrideState]);
			}
			warnings(report, post);
		}
		diagnostic.technical(data);
		const summary = format(text.probeCounts, counts.available, counts.failed, counts.unable_to_check, counts.skipped);
		const none = counts.skipped === 6;
		diagnostic.say(none ? text.probeNone : summary, none || counts.failed || counts.unable_to_check ? 'warning' : 'success');
		emit('checked', data);
		// HTTP requests can change a map and invalidate the separate scan.
		refreshScan();
	};
	const doCheck = () => {
		if (diagnostic.busy || diagnostic.input.disabled) return;
		report.replaceChildren();
		diagnostic.technical(null);
		perform(diagnostic, 'llmf_diagnostics', {}, text.probeCheck, renderDiagnostics);
	};
	find('[data-llmf-diagnostics]').addEventListener('click', doCheck);

	// Only Enter inside the auxiliary field invokes a probe. It never submits settings.
	for (const [job, start] of [[compare, doCompare], [diagnostic, doCheck]]) {
		job.input.addEventListener('keydown', (event) => {
			if (event.key !== 'Enter' || event.isComposing) return;
			event.preventDefault();
			event.stopPropagation();
			start();
		});
		job.input.addEventListener('input', () => {
			job.reset();
			if (job === compare) comparison.hidden = true;
			else report.replaceChildren();
		});
	}
	trials.forEach((select) => select.addEventListener('change', () => {
		compare.reset();
		comparison.hidden = true;
	}));

	const scanReport = find('[data-llmf-coverage-report]');
	const scanActions = all('[data-llmf-coverage]');
	let scanToken = '';
	let refreshPending = false;
	const refreshScan = () => {
		if (coverage.busy) refreshPending = true;
		else scan('status');
	};
	const scanButtons = (status) => {
		const previous = document.activeElement;
		scanActions.forEach((button) => {
			const action = button.dataset.llmfCoverage;
			button.hidden = !(
				action === 'status' ||
				(action === 'start' && status === 'not_started') ||
				(action === 'continue' && status === 'running') ||
				(action === 'restart' && ['complete', 'running', 'stale'].includes(status))
			);
		});
		if (scanActions.includes(previous) && previous.hidden) scanActions.find((button) => !button.hidden).focus();
	};
	const renderScan = (data) => {
		scanToken = data.scanToken;
		scanButtons(data.status);
		const summary = data.status === 'stale' ? text.scan_stale :
			format(text.coverageSummary, data.scanned, data.exportable || 0, data.inShortMap || 0, text['scan_' + data.status]);
		const outcomes = { busy: text.probeBusy, failed: text.probeFailed, changed: text.probeChanged };
		const problem = outcomes[data.outcome];
		const advanced = data.outcome === 'advanced' && data.status === 'running';
		const tone = problem || data.status === 'stale' ? 'warning' : (data.status === 'complete' ? 'success' : '');
		coverage.say([problem || (advanced && text.probeBatch), summary].filter(Boolean).join(' '), tone);
		scanReport.replaceChildren();
		if (data.updatedAt) line(scanReport, text.checked + ' · ' + date(data.updatedAt));
		if (data.status === 'stale') {
			coverage.technical(data);
			return;
		}
		if (!data.hasMap && data.status !== 'not_started') line(scanReport, text.probeNoMap);
		if (data.notExportable) line(scanReport, text.not_exportable + ' · ' + data.notExportable);
		for (const [set, prefix] of [['warnings', 'warning_'], ['overrides', 'override_'], ['descriptionSources', 'source_']]) {
			for (const [key, count] of Object.entries(data[set] || {})) {
				const label = key === 'not_exportable' ? text.not_exportable : text[prefix + key] || text.probeWarning;
				line(scanReport, label + ' · ' + count, set === 'warnings' ? 'warning' : '');
			}
		}
		if (data.notExportable || Object.keys(data.warnings || {}).length) line(scanReport, text.probeReview);
		coverage.technical(data);
	};
	const scan = async (operation) => {
		if (coverage.busy || (operation === 'restart' && !window.confirm(text.probeRestart))) return;
		const fields = { operation, scan_token: scanToken, confirm_restart: operation === 'restart' ? 1 : 0 };
		const pending = operation === 'status' ? text.probeProgress : text.probeScan;
		scanToken = '';
		scanReport.replaceChildren();
		coverage.technical(null);
		await perform(coverage, 'llmf_coverage', fields, pending, renderScan);
		if (refreshPending && !coverage.busy) {
			refreshPending = false;
			return scan('status');
		}
		// A lost response may follow a successful write. Re-read progress before retrying.
		if (!scanToken && !coverage.busy) scanButtons('');
	};
	scanActions.forEach((button) => button.addEventListener('click', () => scan(button.dataset.llmfCoverage)));

	const submit = find('#llmf-regenerate-submit');
	submit.form.addEventListener('submit', (event) => {
		event.preventDefault();
		if (rebuild.busy || submit.disabled) return;
		if (ui.state().dirty) return rebuild.say(text.blocked, 'warning');
		const fields = { llmf_regenerate_nonce: find('#llmf_regenerate_nonce').value };
		perform(rebuild, 'llmf_regenerate_llms', fields, text.probeRebuild, (data) => {
			rebuild.say(text.probeRebuilt, 'success');
			emit('regenerated', data);
			diagnostic.reset();
			if (report.childElementCount) diagnostic.say(text.probeStale, 'warning');
			report.replaceChildren();
			refreshScan();
		});
	});

	const updateChannels = () => {
		const options = ui.state().options;
		const disabled = !Number(options.enabled_llms_txt);
		previewLoad.disabled = disabled;
		find('[data-llmf-preview-open]').hidden = disabled;
		submit.disabled = disabled;
		find('[data-llmf-rebuild-disabled]').hidden = !disabled;
		if (disabled) preview.say(text.previewDisabled);
		diagnostic.input.disabled = disabled && !Number(options.enabled_markdown);
		find('[data-llmf-diagnostics]').disabled = diagnostic.input.disabled;
		if (diagnostic.input.disabled) diagnostic.say(text.probeNone);
	};
	const invalidate = () => {
		const hadPreview = preview.busy || !previewContent.hidden;
		preview.reset();
		clearPreview();
		previewDirty.hidden = previewDirty.hidden && !hadPreview;
		const hadComparison = compare.busy || !comparison.hidden;
		compare.reset();
		comparison.hidden = true;
		if (hadComparison) compare.say(text.probeStale, 'warning');
		const hadReport = diagnostic.busy || report.childElementCount;
		diagnostic.reset();
		report.replaceChildren();
		if (hadReport) diagnostic.say(text.probeStale, 'warning');
		updateChannels();
	};
	document.addEventListener('llmf:changed', invalidate);
	document.addEventListener('llmf:saved', () => {
		invalidate();
		refreshScan();
	});

	all('[data-llmf-probe]').forEach((node) => { node.hidden = false; });
	updateChannels();
	scanButtons('');
	scan('status');
	find('.llmf-settings-page').classList.add('llmf-checks-ready');
})();
