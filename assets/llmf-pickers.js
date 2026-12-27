/* Paginated WordPress pickers with independent queries and one draft for a new type. */
(function () {
	'use strict';

	const ui = window.LLMF_UI;
	if (!ui) return;
	const { config, request, button } = ui;
	const { i18n: t } = config;
	const root = document.querySelector('.llmf-settings-page');
	const find = (selector, node = root) => node.querySelector(selector);
	const all = (selector, node = root) => Array.from(node.querySelectorAll(selector));
	const names = new Map();
	const label = id => (names.get(id) || t.unavailable) + ' #' + id;
	const selectedTypes = () => ui.state().options.post_types;
	const boxes = all('.llmf-post-type-toggle');
	const groups = new Map();
	const pinType = find('#llmf-pin-type');
	const pinInput = find('#llmf-pin-query');
	const pinList = find('[data-llmf-pin-list]');
	const pinStatus = find('[data-llmf-pin-status]');
	const pinned = find('#llmf-pinned-ids');
	const typesNote = document.createElement('div');
	typesNote.setAttribute('role', 'alert');
	find('.llmf-post-type-grid')?.append(typesNote);
	let stage;
	let pins = [];
	for (const row of all('[data-title]')) names.set(Number(row.dataset.pinId || row.dataset.postId), row.dataset.title);

	function search(input, results, status, type, selected, add, isPin) {
		let serial = 0;
		let timer;
		let matches = [];
		let page = 0;
		let more = false;
		let dismissed = true;
		const title = isPin ? t.addPin : t.addAction;
		const hide = () => {
			++serial;
			clearTimeout(timer);
			results.replaceChildren();
			results.hidden = true;
			status.replaceChildren();
			dismissed = true;
			matches = [];
			page = 0;
			more = false;
		};
		function render() {
			if (dismissed) return;
			const ids = selected();
			const list = matches.filter(id => !ids.includes(id));
			results.replaceChildren();
			for (const id of list) {
				const row = button(label(id), () => {
					if (selected().includes(id)) return;
					if (add(id) === false) return;
					input.focus({ preventScroll: true });
					render();
				});
				const action = document.createElement('span');
				action.textContent = title;
				row.className = 'llmf-result';
				row.append(action);
				row.setAttribute('aria-label', title + ' · ' + label(id));
				results.append(row);
			}
			if (more) results.append(button(t.more, () => load(page + 1)));
			results.hidden = !results.childElementCount;
			if (!list.length) status.textContent = more ? t.filtered : matches.length ? t.searchAgain : t.nothingFound;
		}

		async function load(number) {
			clearTimeout(timer);
			const query = input.value.trim();
			if (number === 1) hide();
			if (Array.from(query).length < config.minChars) {
				status.textContent = query ? t.searchPlaceholder : '';
				return;
			}
			const token = ++serial;
			const postType = type();
			const returnTo = number > 1 ? matches.filter(id => !selected().includes(id)).length : -1;
			dismissed = false;
			status.textContent = t.searching;
			if (number > 1 && results.lastElementChild) results.lastElementChild.disabled = true;
			try {
				const data = await request(isPin ? 'llmf_search_pins' : 'llmf_search_posts', {
					nonce: isPin ? config.mechanicsNonce : config.nonce, post_type: postType, q: query, page: number
				}, { method: isPin ? 'POST' : 'GET' });
				if (serial !== token || type() !== postType || query !== input.value.trim()) return;
				for (const item of data.items) {
					const id = Number(item.id);
					names.set(id, item.title);
					if (!matches.includes(id)) matches.push(id);
				}
				page = number;
				more = !!data.more;
				status.textContent = t.resultsUpdated;
				render();
				if (returnTo >= 0) (results.children[returnTo] || results.lastElementChild || input).focus();
			} catch (error) {
				if (serial !== token) return;
				status.textContent = error.message || t.server;
				if (number > 1 && results.lastElementChild) results.lastElementChild.disabled = false;
				else results.replaceChildren(button(t.retry, () => { input.focus(); load(1); }));
				results.hidden = false;
			}
		}
		input.addEventListener('input', event => {
			hide();
			if (!event.isComposing) timer = setTimeout(() => load(1), 300);
		});
		input.addEventListener('compositionend', () => {
			clearTimeout(timer);
			timer = setTimeout(() => load(1), 300);
		});
		function keydown(event) {
			if (event.isComposing) return;
			if (event.key === 'Escape') {
				event.preventDefault();
				hide();
				input.focus();
			} else if (event.key === 'Enter' && event.target === input) {
				event.preventDefault();
				load(1);
			} else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
				const items = [input, ...all('button:not(:disabled)', results)];
				const step = event.key === 'ArrowDown' ? 1 : -1;
				event.preventDefault();
				items[(items.indexOf(event.target) + step + items.length) % items.length].focus();
			}
		}
		input.addEventListener('keydown', keydown);
		results.addEventListener('keydown', keydown);
		if (!isPin) {
			input.addEventListener('focus', () => {
				if (dismissed && input.value.length >= config.minChars) status.textContent = t.searchAgain;
			});
		}
		if (isPin) {
			pinType.addEventListener('change', hide);
			find('[data-llmf-pin-search]').addEventListener('click', () => load(1));
		}
		document.addEventListener('click', event => {
			if (!dismissed && !event.composedPath().includes(results) && event.target !== input &&
				!event.target.closest('[data-llmf-pin-search], .llmf-result, [data-pin-id], .llmf-excluded-posts__selected-item')) hide();
		});
		window.addEventListener('hashchange', hide);
		return { hide, render };
	}

	function exclusions(node) {
		const type = node.dataset.postType;
		const key = 'excluded_posts.' + type;
		const input = find('input[role="searchbox"]', node);
		const list = find('.llmf-excluded-posts__selected', node);
		const limit = Number(node.dataset.limit);
		const clear = find('.llmf-excluded-posts__clear', node);
		const status = find('[role="status"]', node);
		const count = find('[data-llmf-excluded-count]', node);
		const meta = find('.llmf-excluded-posts__type-meta', node);
		let ids = [];
		const picker = search(input, find('.llmf-excluded-posts__dropdown', node), status, () => type, () => ids, id => {
			if (ids.length >= limit) {
				status.textContent = t.limit;
				return false;
			}
			change([...ids, id]);
			status.textContent = t.itemAdded.replace('%s', () => label(id));
		}, false);

		function remove(id) {
			const at = ids.indexOf(id);
			if (at < 0) return;
			change(ids.filter(other => other !== id));
			picker.render();
			status.textContent = t.itemRemoved.replace('%s', () => label(id));
			(all('button', list)[Math.min(at, ids.length - 1)] || input).focus();
		}

		function display(values) {
			ids = values;
			count.textContent = ids.length;
			meta.textContent = t.count + ' · ' + ids.length + ' / ' + limit;
			clear.disabled = ids.length === 0;
			list.replaceChildren();
			if (!ids.length) {
				const note = document.createElement('p');
				note.className = 'description llmf-excluded-posts__empty';
				note.textContent = t.empty;
				list.append(note);
			}
			for (const id of ids) {
				const row = document.createElement('div');
				row.className = 'llmf-excluded-posts__selected-item';
				row.dataset.postId = id;
				const name = document.createElement('label');
				name.textContent = label(id);
				const box = document.createElement('input');
				box.type = 'checkbox';
				box.className = 'llmf-excluded-posts__checkbox';
				box.name = 'llmf_options[excluded_posts][' + type + '][]';
				box.value = id;
				box.checked = true;
				box.addEventListener('change', () => remove(id));
				name.prepend(box);
				const del = button(t.removePin, () => remove(id));
				del.setAttribute('aria-label', t.removeItemAction.replace('%s', () => label(id)));
				del.classList.add('llmf-excluded-posts__remove');
				row.append(name, del);
				list.append(row);
			}
		}
		function change(values) {
			display(values);
			if (stage?.type !== type) ui.edit(key, { excluded_posts: { [type]: ids } }, input);
		}
		clear.addEventListener('click', () => {
			if (window.confirm(t.bulk)) {
				change([]);
				picker.hide();
				status.textContent = t.empty;
				input.focus();
			}
		});
		return {
			key, node, input, values: () => ids,
			sync(enabled) {
				node.classList.toggle('llmf-excluded-posts__type--hidden', !enabled);
				if (!enabled) picker.hide();
				if (ui.pending(key) || stage?.type === type || ui.pending('post_types')) return;
				const saved = ui.state().options.excluded_posts[type] || [];
				if (!list.dataset.ready || saved.join() !== ids.join()) {
					list.dataset.ready = '1';
					display(saved);
					picker.render();
				}
			}
		};
	}

	for (const node of all('.llmf-excluded-posts__type')) groups.set(node.dataset.postType, exclusions(node));
	function changeType(box) {
		const type = box.value;
		const group = groups.get(type);
		const types = selectedTypes();
		const enabled = types.includes(type);
		typesNote.textContent = '';
		box.checked = enabled;
		if (stage || ui.pending('post_types') || ui.pending(group.key)) {
			typesNote.textContent = t.blocked;
			return;
		}
		if (enabled) {
			if (types.length === 1) {
				typesNote.textContent = t.incompleteType;
				box.setAttribute('aria-invalid', 'true');
				return;
			}
			box.checked = false;
			ui.edit('post_types', { post_types: types.filter(item => item !== type), excluded_posts: { [type]: group.values() } }, box);
			return;
		}
		const actions = document.createElement('div');
		actions.className = 'llmf-stage';
		const title = document.createElement('strong');
		title.textContent = t.stage;
		function finish(apply) {
			stage = null;
			actions.remove();
			ui.stage(null);
			box.focus();
			if (apply) {
				box.checked = true;
				ui.edit('post_types', { post_types: [...selectedTypes(), type], excluded_posts: { [type]: group.values() } }, box);
			} else sync();
		}
		actions.append(title, button(t.enableType + ' · ' + group.node.dataset.postLabel, () => finish(true)), button(t.cancel, () => finish(false)));
		actions.querySelector('button').classList.add('button-primary');
		group.node.prepend(actions);
		stage = { type, cancel: () => finish(false), field: group.input };
		ui.stage(stage);
		group.sync(true);
		group.input.focus({ preventScroll: true });
		group.node.scrollIntoView({ block: 'start' });
	}
	for (const box of boxes) box.addEventListener('change', () => {
		for (const item of boxes) item.removeAttribute('aria-invalid');
		changeType(box);
	});

	const pinSearch = search(pinInput, find('[data-llmf-pin-results]'), pinStatus, () => pinType.value, () => pins, id => {
		if (pins.length >= 100) {
			pinStatus.textContent = t.pinLimit;
			return false;
		}
		changePins([...pins, id]);
		pinStatus.textContent = label(id) + ' · ' + t.position + ' ' + pins.length;
	}, true);

	function drawPins(values) {
		pins = values;
		pinned.value = pins.join(',');
		pinList.replaceChildren();
		for (const [index, id] of pins.entries()) {
			const row = document.createElement('li');
			row.dataset.pinId = id;
			const title = document.createElement('span');
			title.textContent = (index + 1) + '. ' + label(id);
			row.append(title);
			for (const [direction, name, caption, delta] of [
				['up', t.moveUp, '↑', -1], ['down', t.moveDown, '↓', 1], ['remove', t.removePin, t.removePin, 0]
			]) {
				const to = index + delta;
				const control = button(caption, () => {
					if (to < 0 || to >= pins.length) return;
					const next = pins.slice();
					next.splice(index, 1);
					if (delta) next.splice(to, 0, id);
					changePins(next);
					const item = pinList.children[Math.min(to, pins.length - 1)];
					const focused = item && find('[data-pin-' + direction + ']', item);
					(focused || pinInput).focus();
					pinStatus.textContent = delta ? label(id) + ' · ' + t.position + ' ' + (to + 1) + ' / ' + pins.length : t.pinRemoved + ' · ' + label(id);
				});
				control.setAttribute('aria-label', name + ' · ' + label(id));
				control.setAttribute('data-pin-' + direction, '');
				if (to < 0 || to >= pins.length) control.setAttribute('aria-disabled', 'true');
				row.append(control);
			}
			pinList.append(row);
		}
	}

	function changePins(values) {
		drawPins(values);
		pinSearch.render();
		ui.edit('llms_pinned_ids', { llms_pinned_ids: values }, pinInput);
	}

	function sync() {
		const types = selectedTypes();
		for (const box of boxes) {
			const type = box.value;
			const enabled = types.includes(type);
			if (!ui.pending('post_types')) box.checked = enabled;
			find('.llmf-post-type-card__badge', box.parentNode).hidden = !enabled;
			groups.get(type).sync(enabled || stage?.type === type);
		}
		for (const option of pinType.options) option.disabled = option.hidden = !types.includes(option.value);
		if (!types.includes(pinType.value)) {
			pinType.value = types[0] || '';
			pinSearch.hide();
		}
		const saved = ui.state().options.llms_pinned_ids;
		if (!ui.pending('llms_pinned_ids') && (!pinList.dataset.ready || saved.join() !== pins.join())) {
			pinList.dataset.ready = '1';
			drawPins(saved);
			pinSearch.render();
		}
	}
	document.addEventListener('llmf:sync', sync);
	sync();
	root.classList.add('llmf-pickers-ready');
})();
