/**
 * Attach to WordPress's normal post save. Gutenberg submits classic metaboxes
 * separately, without replacing their DOM after the request.
 */
(() => {
	'use strict';

	const start = () => {
		const box = document.querySelector('[data-llmf-editor]');
		const labels = window.LLMF_EDITOR;
		if (!box || !labels) return;

		const field = (selector) => box.querySelector(selector);
		const fields = { markdown: field('#llmf-markdown'), description: field('#llmf-llms-description') };
		const confirm = field('[name="llmf_confirm_override"]');
		const review = field('.llmf-editor__review');
		const state = field('#llmf-review-state');
		const status = field('[data-llmf-editor-status]');
		const view = field('[data-llmf-public]');
		const version = field('[name="llmf_editor_version"]');
		const blockEditor = !!window._wpMetaBoxUrl;
		const saved = { markdown: fields.markdown.value, description: fields.description.value };
		let stateLabel = state.textContent;
		let changedSource = false;
		let pending = false;
		let latest = 0;

		// Replacing identical live-region text would announce it on every keystroke.
		const announce = (element, text) => {
			if (element.textContent !== text) element.textContent = text;
		};
		const showError = (key, message) => {
			announce(field('[data-llmf-error="' + key + '"]'), message);
			if (fields[key]) {
				if (message) fields[key].setAttribute('aria-invalid', 'true');
				else fields[key].removeAttribute('aria-invalid');
			}
		};
		const dirty = () => confirm.checked || Object.keys(fields).some((key) => fields[key].value !== saved[key]);
		const count = (key) => {
			const input = fields[key];
			const length = Array.from(input.value).length;
			const row = input.closest('.llmf-editor__field');
			const limit = Number(input.dataset.maxlength);
			row.querySelector('[data-llmf-length]').textContent = String(length);
			row.querySelector('[data-llmf-limit]').textContent = String(limit);
			const over = input.value !== saved[key] && length > limit;
			showError(key, over ? labels.limit : '');
			return !over;
		};
		const update = () => {
			review.hidden = !confirm.value || fields.markdown.value !== saved.markdown;
			confirm.disabled = changedSource || review.hidden;
			if (confirm.disabled) confirm.checked = false;
			const needsSave = changedSource && saved.markdown !== '' && fields.markdown.value === saved.markdown;
			announce(state, needsSave ? labels.source : stateLabel);
			announce(status, dirty() ? labels.dirty : '');
		};
		for (const key of Object.keys(fields)) {
			fields[key].addEventListener('input', () => {
				count(key);
				update();
			});
		}
		confirm.addEventListener('change', update);
		update();

		if (!blockEditor) {
			const form = box.closest('form');
			if (form) form.addEventListener('submit', (event) => {
				const invalid = Object.keys(fields).filter((key) => !count(key));
				if (invalid.length) {
					event.preventDefault();
					fields[invalid[0]].focus();
				}
			}, true);
			return;
		}

		const { apiFetch, data } = window.wp;
		const observeSource = () => {
			const editor = data.select('core/editor');
			if (!editor || !editor.getEditedPostContent || !editor.getCurrentPostAttribute) return;
			const content = editor.getCurrentPostAttribute('content');
			if (typeof content !== 'string') return;
			const next = editor.getEditedPostContent() !== content;
			if (changedSource !== next) {
				changedSource = next;
				update();
			}
		};
		data.subscribe(observeSource);

		const failure = (message, general = message) => {
			showError('general', general);
			const notices = data.dispatch('core/notices');
			if (notices) notices.createErrorNotice(message, { id: 'llmf-editor-issue', isDismissible: true });
		};
		apiFetch.use(async (options, next) => {
			const body = options.body;
			if (!(body instanceof FormData) || !body.has('llmf_md_override_nonce') || !options.url || !options.url.includes('meta-box-loader')) {
				return next(options);
			}
			const request = ++latest;
			const checked = confirm.checked;
			pending = true;
			// Bind to the submitted values. Never overwrite edits made while the save was in flight.
			body.set('llmf_editor_feedback', '1');
			let response;
			try {
				response = await next(options);
				const result = response.clone ? await response.clone().json() : response;
				if (request !== latest) return response;
				if (!result || !result.success || !result.data) throw new Error('Missing editor result');
				const { editor, errors } = result.data;
				showError('general', '');
				if (editor) {
					if (!errors.general) version.value = editor.version;
					for (const key of Object.keys(fields)) {
						const input = fields[key];
						const submitted = body.get(input.name);
						saved[key] = editor[key];
						input.dataset.maxlength = String(editor[key + 'Max']);
						if (input.value === submitted && !Object.keys(errors).length) input.value = saved[key];
						count(key);
						if (errors[key] && input.value === submitted) showError(key, errors[key]);
					}
					if ((checked && !Object.keys(errors).length) || confirm.value !== editor.review) confirm.checked = false;
					confirm.value = editor.review;
					stateLabel = editor.stateLabel;
					state.dataset.state = editor.state;
					field('#llmf-editor-channels').textContent = editor.channels;
					field('#llmf-description-source').textContent = editor.source;
					view.href = editor.url;
					view.hidden = !editor.url;
				}
				update();
				if (Object.keys(errors).length) {
					failure(Object.values(errors).join(' '), errors.general || '');
				} else if (editor) {
					const notices = data.dispatch('core/notices');
					if (notices) notices.removeNotice('llmf-editor-issue');
					if (!dirty()) announce(status, labels.saved);
				}
			} catch (error) {
				if (request === latest) failure(labels.failure);
				if (!response) throw error;
			} finally {
				if (request === latest) pending = false;
			}
			return response;
		});

		window.addEventListener('beforeunload', (event) => {
			if (dirty() || pending) {
				event.preventDefault();
				event.returnValue = '';
			}
		});
	};
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
	else start();
})();
