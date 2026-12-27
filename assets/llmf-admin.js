/* WordPress settings navigation, feedback and binding to the page-scoped writer. */
(function () {
	'use strict';

	const config = window.LLMF_ADMIN;
	const root = document.querySelector('.llmf-settings-page');
	if (!root || !config || !window.LLMF_SettingsQueue) return;
	const text = config.i18n;
	const find = (selector, node = root) => node.querySelector(selector);
	const all = (selector, node = root) => Array.from(node.querySelectorAll(selector));
	const form = find('#llmf-settings-form');
	const initial = find('#llmf-settings-initial');
	const revision = find('#llmf-settings-revision');
	if (!form || !initial || !revision) return;

	function button(label, action) {
		const node = document.createElement('button');
		node.type = 'button';
		node.className = 'button';
		node.textContent = label;
		node.addEventListener('click', action);
		return node;
	}

	function failure(message, status = 0, data) {
		return Object.assign(new Error(message), { status, data });
	}

	async function request(action, fields, { method = 'POST', timeout = 16000 } = {}) {
		const abort = new AbortController();
		const timer = setTimeout(() => abort.abort(), timeout);
		const body = new URLSearchParams(fields);
		body.set('action', action);
		const url = new URL(config.ajaxUrl, location.href);
		if (method === 'GET') body.forEach((value, key) => url.searchParams.set(key, value));
		let response, content;
		try {
			response = await fetch(url, {
				method, credentials: 'same-origin', signal: abort.signal,
				body: method === 'POST' ? body : undefined, cache: 'no-store'
			});
			content = await response.text();
		} catch (error) {
			throw failure(abort.signal.aborted ? text.unknown : text.offline);
		} finally {
			clearTimeout(timer);
		}
		const { status } = response;
		if (content.trim() === '-1' || content.trim() === '0' || status === 401) throw failure(text.expired, 403);
		let result;
		try { result = JSON.parse(content); } catch (error) { /* No raw HTML in error messages. */ }
		if (response.ok && result?.success === true && result.data) return result.data;
		const data = result?.success === false ? result.data : null;
		const message = data?.code === 'access' ? text.denied : data?.message;
		throw failure(message || (status === 403 ? text.denied : text.server), status, data);
	}

	async function copy(value) {
		try {
			await navigator.clipboard.writeText(value);
			return true;
		} catch (error) {
			return false;
		}
	}

	const emit = (name) => document.dispatchEvent(new CustomEvent('llmf:' + name, { detail: state() }));
	const controls = all('[name^="llmf_options["]:not([type="hidden"])', form)
		.filter(el => !el.matches('.llmf-post-type-toggle, .llmf-excluded-posts__checkbox'));
	const paths = new Map(controls.map(el => [el, el.name.match(/[^\[\]]+/g).slice(1)]));
	const wrapped = (path, value) => path.reduceRight((acc, part) => ({ [part]: acc }), value);
	const read = (values, path) => path.reduce((v, k) => v?.[k], values);
	const review = find('[data-llmf-review]');
	const undo = find('[data-llmf-undo]');
	const status = find('[data-llmf-state]');
	const bar = find('[data-llmf-save-bar]');
	const nav = find('.llmf-select-section');
	const feedback = new Map();
	let stage = null;
	let undoPointer = false;
	let sequence = 0;

	function state() {
		return { ...queue.saved, dirty: queue.dirty || !!stage };
	}

	async function send(mode, job) {
		const fields = {
			_wpnonce: form.elements._wpnonce.value, llmf_mode: mode, llmf_operation: job.operation
		};
		if (mode === 'patch') {
			fields.llmf_revision = job.revision;
			fields.llmf_patch = JSON.stringify(job.patch);
		}
		const data = await request('llmf_save_settings', fields);
		if (!data.options || !data.revision || data.operation !== job.operation || (mode === 'patch' && !data.applied)) {
			throw failure(text.server);
		}
		return data;
	}

	function showSection(id, moveFocus) {
		const target = document.getElementById(id);
		const panel = target && root.contains(target) && target.closest('.llmf-panel');
		let current = panel?.id || 'llmf-overview';
		if (current === 'llmf-exclusions') current = 'llmf-scope';
		for (const block of all('.llmf-panel')) {
			block.hidden = block.id !== current && !(block.id === 'llmf-exclusions' && current === 'llmf-scope');
		}
		nav.value = current;
		for (const link of all('.llmf-settings-nav__link')) {
			if (link.hash === '#' + current) link.setAttribute('aria-current', 'location');
			else link.removeAttribute('aria-current');
		}
		const section = panel ? target : find('#llmf-overview');
		const details = section.closest('details');
		if (details) details.open = true;
		if (moveFocus) {
			const heading = section.querySelector('h2, h3') || section;
			if (heading.tabIndex < 0) heading.tabIndex = -1;
			heading.focus({ preventScroll: true });
			if (section.id === current) window.scrollTo(0, 0);
			else section.scrollIntoView({ block: 'start' });
		}
	}

	function focusField(field) {
		const panel = field.closest('.llmf-panel');
		if (!panel) return;
		if (panel.hidden) {
			history.pushState(null, '', '#' + panel.id);
			showSection(panel.id, false);
		}
		const details = field.closest('details');
		if (details) details.open = true;
		field.focus({ preventScroll: true });
		field.scrollIntoView({ block: 'center' });
	}

	function navigate() {
		showSection(location.hash.slice(1), true);
	}

	window.addEventListener('hashchange', navigate);
	nav.addEventListener('change', () => { location.hash = nav.value; });
	root.addEventListener('click', async event => {
		const link = event.target.closest('a[href^="#llmf-"]');
		if (link && link.hash === location.hash && !event.ctrlKey && !event.metaKey) {
			event.preventDefault();
			navigate();
		}
		const trigger = event.target.closest('[data-llmf-copy]');
		if (!trigger) return;
		const ok = await copy(trigger.dataset.llmfCopy);
		const message = ok ? text.copySuccess : text.copyError;
		find('#llmf-copy-status').textContent = message;
		const note = find('.llmf-copy-result', trigger.parentElement) || document.createElement('span');
		note.className = 'llmf-copy-result';
		note.textContent = message;
		trigger.parentElement.append(note);
		clearTimeout(note.timer);
		if (ok) note.timer = setTimeout(() => note.remove(), 2400);
		else window.getSelection()?.selectAllChildren(find('code', trigger.parentElement));
	});

	function renderChannels() {
		const { options, cacheStatus, routesPending } = queue.saved;
		const pattern = find('[data-llmf-markdown-pattern]');
		const base = pattern.dataset.llmfMarkdownPattern;
		const value = base + options.base_path + '/{post_type}/{path}.md';
		pattern.textContent = value;
		find('[data-llmf-copy]', pattern.parentElement).dataset.llmfCopy = value;
		const cards = all('.llmf-diagnostic-card');
		const map = /^https?:\/\//i.test(options.sitemap_url) ? options.sitemap_url : base + options.sitemap_url.replace(/^\/+/, '');
		find('code', cards[2]).textContent = map;
		find('a', cards[2]).href = map;
		const cache = { cached: text.cacheCached, disabled: text.cacheDisabled, needs_regeneration: text.cacheNeedsRegen };
		find('[data-cache]').textContent = cache[cacheStatus] || text.cacheNotCached;
		find('[data-regen]').textContent = options.llms_regen_mode === 'manual' ? text.manualRegen : text.autoRegen;
		for (const channel of all('[data-channel]')) {
			const md = channel.dataset.channel === 'markdown';
			const enabled = Number(md ? options.enabled_markdown : options.enabled_llms_txt);
			const noindex = Number(md ? options.md_send_noindex : options.llms_send_noindex);
			const badge = find('.llmf-badge', channel);
			badge.textContent = enabled ? text.enable : text.disable;
			badge.className = 'llmf-badge llmf-badge--' + (enabled ? 'success' : 'muted');
			find('[data-channel-body]', channel).hidden = !enabled;
			const guide = find('.llmf-badge', cards[md ? 1 : 0]);
			const indexing = noindex ? 'noindex' : text.indexable;
			guide.textContent = enabled ? indexing : text.disable;
			guide.className = 'llmf-badge llmf-badge--' + (!enabled ? 'muted' : noindex ? 'warning' : 'success');
			find('[data-index]', channel).textContent = indexing;
			find('[data-http]', channel).textContent = routesPending ? text.routes : text.notChecked;
			if (md) {
				find('code', channel).textContent = value;
				find('[data-llmf-copy]', channel).dataset.llmfCopy = value;
			}
			const first = find((md ? '#llmf-markdown' : '#llmf-llms') + ' .llmf-field');
			const hint = find('.llmf-off-hint', first) || document.createElement('p');
			hint.className = 'llmf-off-hint';
			hint.textContent = text.offHint;
			hint.hidden = !!enabled;
			first.append(hint);
		}
		for (const details of all('details.llmf-mode')) {
			const active = details.dataset.llmfMode === options.llms_index_mode;
			if (details.dataset.active !== String(active)) details.open = active;
			details.dataset.active = String(active);
			find('small', details).hidden = active;
		}
	}

	function checked(event) {
		const { cache, checkedAt, endpoints } = event.detail;
		if (cache) find('[data-cache]').textContent = !cache.rootEnabled ? text.cacheDisabled : cache.rootCached ? text.cacheCached : text.cacheNotCached;
		for (const channel of all('[data-channel]')) {
			const key = channel.dataset.channel;
			const result = endpoints?.[key];
			if (result && checkedAt) {
				const stamp = new Date(checkedAt).toLocaleString(document.documentElement.lang || undefined);
				find('[data-http]', channel).textContent = [text.checked + ' ' + stamp, ...['GET', 'HEAD'].map(method =>
					method + ' ' + (text[result[method]?.status] || text.unable_to_check))].join(' · ');
			} else if (key === 'root') {
				find('[data-http]', channel).textContent = text.notChecked;
			}
		}
	}
	document.addEventListener('llmf:checked', checked);
	document.addEventListener('llmf:regenerated', checked);

	function sync() {
		const options = queue.saved.options;
		revision.value = queue.saved.revision;
		for (const [el, path] of paths) {
			if (queue.pending(path.join('.'))) continue;
			const value = read(options, path);
			if (path[0] === 'catalog_taxonomies') el.checked = (value || ['category']).includes(el.value);
			else if (el.type === 'checkbox') el.checked = !!Number(value);
			else if (el.type === 'radio') el.checked = value === el.value;
			else if (value !== undefined && el.value !== String(value)) el.value = value;
		}
		renderChannels();
		emit('sync');
	}

	function describe(job, saved) {
		const opts = saved ? queue.saved.options : job.patch;
		const path = paths.get(job.field);
		const value = path ? read(opts, path) : Object.keys(job.patch).map(key => {
			const v = opts[key];
			if (key === 'excluded_posts') return Object.keys(job.patch[key]).map(type => [type, ...(v[type] || [])].join(' ')).join(', ');
			return v;
		});
		if (job.field.type === 'checkbox' && path && path[0] !== 'catalog_taxonomies') return Number(value) ? text.enable : text.disable;
		if (Array.isArray(value)) return value.flat().join(', ') || '—';
		return String(value ?? '—');
	}

	function fieldLabel(field) {
		const wrap = field.closest('.llmf-field, .llmf-excluded-posts__type, fieldset');
		return find('.llmf-field__label, .llmf-switch-field__label, legend, h3', wrap || field)?.textContent ||
			field.labels?.[0]?.textContent.trim() || text.autosave;
	}

	function renderMessage(phase, job) {
		const { field, key } = job;
		const error = phase === 'error' || phase === 'conflict';
		const queued = queue.pending(key);
		if (queued && queued !== job && !job.unknown) return;
		if (queue.active?.unknown && queue.active.error && queue.active.key === key && queue.active !== job) return;
		if (!feedback.has(key)) {
			const line = document.createElement('div');
			line.id = 'llmf-note-' + feedback.size;
			line.className = 'llmf-note';
			const parent = field.closest('.llmf-excluded-posts__type, .llmf-field__control, .llmf-catalog-topics, .llmf-post-type-grid');
			if (!parent) return;
			parent.append(line);
			field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), line.id].filter(Boolean).join(' '));
			feedback.set(key, line);
		}
		const line = feedback.get(key);
		if (!error && phase === 'pending' && line.dataset.tone === phase && !line.hidden) return;
		line.replaceChildren();
		line.dataset.tone = error ? 'error' : phase;
		if (error) field.setAttribute('aria-invalid', 'true');
		else field.removeAttribute('aria-invalid');
		line.hidden = phase === 'unchanged' || phase === 'sync';
		if (line.hidden) return;
		if (error) {
			const msg = document.createElement('strong');
			msg.setAttribute('role', 'alert');
			msg.textContent = job.conflict ? text.conflict : (job.error?.message || text.server);
			line.append(msg);
			if (job.conflict) {
				for (const saved of [true, false]) {
					const data = document.createElement('div');
					data.textContent = (saved ? text.current : text.draft) + ' · ' + describe(job, saved);
					line.append(data);
				}
			}
			line.append(button(job.conflict ? text.keep : text.retry, () => {
				focusField(field);
				queue.retry(job);
			}));
			if (!job.unknown) line.append(button(text.useSaved, () => {
				queue.cancel(job);
				focusField(field);
			}));
		} else {
			const label = document.createElement('span');
			label.textContent = text[phase] || text.pending;
			if (phase === 'saved' && describe(job, true) !== describe(job, false)) {
				const value = describe(job, true);
				label.textContent += ' · ' + text.current + ' · ' + (value.length > 100 ? value.slice(0, 100) + '…' : value);
			}
			if (phase === 'saved' && queue.saved.routesPending) label.textContent += ' · ' + text.routes;
			line.append(label);
			if (phase === 'saved' && queue.last && queue.last.key === key && !queue.dirty) {
				const local = button(text.undo, () => {
					if (queue.last?.key === key) {
						focusField(field);
						queue.undo();
					}
				});
				local.classList.add('llmf-inline-undo');
				line.append(local);
			}
		}
	}

	function issue() {
		return [queue.active, ...queue.jobs.values()].find(job => job?.error || job?.conflict);
	}

	function header(phase) {
		const failed = issue();
		const last = queue.last;
		const saving = queue.active;
		const name = failed ? text.unsaved : saving ? (saving.checking ? text.waiting :
			saving.cancelled || saving.undo ? text.undoing : text.saving) :
			stage || queue.dirty ? text.pending : phase === 'undone' ? text.undone : queue.history.length ? text.saved : text.autosave;
		if (status.textContent !== name) status.textContent = name;
		bar.dataset.tone = failed ? 'error' : saving ? 'saving' : queue.dirty || stage ? 'pending' : 'ready';
		review.hidden = !failed && !stage;
		undo.hidden = !last && !stage;
		undo.disabled = !!(last && last === saving && (last.undo || last.cancelled));
		undo.setAttribute('aria-label', text.undo + (last && !stage ? ' · ' + fieldLabel(last.field) : ''));
		undo.title = text.undoHelp;
	}

	function notify(phase, job) {
		for (const old of all('.llmf-inline-undo')) old.remove();
		if (['unchanged', 'saved', 'undone', 'sync'].includes(phase)) sync();
		renderMessage(phase, job);
		header(phase);
		if (['saved', 'undone', 'sync'].includes(phase)) emit('saved');
		else if (['pending', 'undoing'].includes(phase)) emit('changed');
	}
	const queue = new window.LLMF_SettingsQueue({
		options: JSON.parse(initial.value), revision: revision.value,
		routesPending: initial.dataset.routesPending === '1', cacheStatus: initial.dataset.cacheStatus
	}, send, notify, () => Date.now().toString(36) + '_' + (++sequence) + '_' + Math.random().toString(36).slice(2));

	undo.addEventListener('pointerdown', () => { undoPointer = true; });
	window.addEventListener('pointerup', () => { undoPointer = false; });
	window.addEventListener('pointercancel', () => { undoPointer = false; });
	undo.addEventListener('click', () => {
		if (stage) stage.cancel();
		else if (queue.last) {
			const field = queue.last.field;
			queue.undo();
			if (undo.hidden) focusField(field);
		}
	});
	review.addEventListener('click', () => {
		const field = issue()?.field || stage?.field;
		if (field) focusField(field);
	});

	for (const [el, path] of paths) {
		const key = path.join('.');
		const edit = (value, delay) => queue.edit(key, wrapped(path, value), el, delay);
		if (path[0] === 'catalog_taxonomies') {
			el.addEventListener('change', () => edit(controls.filter(box => box.name === el.name && box.checked).map(box => box.value)));
		} else if (el.type === 'checkbox') {
			el.addEventListener('change', () => edit(Number(el.checked)));
		} else if (el.type === 'radio' || el.tagName === 'SELECT') {
			el.addEventListener('change', () => edit(el.value));
		} else {
			const onExit = ['base_path', 'sitemap_url'].includes(key) || el.tagName === 'TEXTAREA';
			let composing = false;
			const typed = () => edit(el.type === 'number' && el.value !== '' ? Number(el.value) : el.value, composing || onExit ? -1 : 650);
			el.addEventListener('compositionstart', () => { composing = true; });
			el.addEventListener('compositionend', () => { composing = false; typed(); });
			el.addEventListener('input', typed);
			el.addEventListener('blur', () => { if (!composing && !undoPointer) queue.flush(key); });
			el.addEventListener('keydown', event => {
				if (event.key === 'Enter' && !composing && el.tagName !== 'TEXTAREA') {
					event.preventDefault();
					queue.flush(key);
				}
			});
		}
	}

	// Native keyboard scrolling can reveal just the first line of a large textarea.
	root.addEventListener('focusin', event => {
		const el = event.target;
		if (!el.matches('textarea, select, input, button, a, summary, pre[tabindex]')) return;
		requestAnimationFrame(() => {
			if (el !== document.activeElement || !el.matches(':focus-visible')) return;
			const rect = el.getBoundingClientRect();
			const top = Math.max(0, document.getElementById('wpadminbar')?.getBoundingClientRect().bottom || 0);
			const bottom = window.visualViewport?.height || window.innerHeight;
			if (rect.height < bottom - top - 12 && (rect.top < top + 4 || rect.bottom > bottom - 4)) {
				el.scrollIntoView({ block: 'center', inline: 'nearest' });
			}
		});
	});

	form.addEventListener('submit', event => event.preventDefault());
	form.noValidate = true;
	window.addEventListener('beforeunload', event => {
		if (!state().dirty) return;
		event.preventDefault();
		event.returnValue = '';
	});
	window.addEventListener('pagehide', () => { queue.history.length = 0; });
	window.addEventListener('pageshow', event => {
		if (event.persisted) location.reload();
	});

	window.LLMF_UI = {
		config, request, copy, state, button,
		edit: (key, patch, field) => queue.edit(key, patch, field),
		pending: key => !!queue.pending(key),
		stage: next => { stage = next; header(); emit('changed'); }
	};
	root.classList.add('llmf-ready');
	find('.llmf-form-actions').hidden = true;
	bar.hidden = false;
	nav.hidden = false;
	header();
	sync();
	showSection(location.hash.slice(1), false);
	if (location.hash) requestAnimationFrame(navigate);
})();
