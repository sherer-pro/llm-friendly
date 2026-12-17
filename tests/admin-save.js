// Exercise the real admin handlers with a deferred fetch and a minimal DOM.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const handlers = {};
const listen = (event, callback) => { handlers[event] = callback; };
const path = { name: 'llmf_options[base_path]', type: 'text', value: 'llm', addEventListener: listen };
const auto = { name: 'llmf_options[llms_regen_mode]', type: 'radio', value: 'auto', checked: true };
const manual = { ...auto, value: 'manual', checked: false };
const form = {
	addEventListener: listen,
	querySelector: () => null,
	querySelectorAll: (selector) => selector === 'input, select, textarea' ? [path, auto, manual] : [],
};
const pattern = { getAttribute: () => 'https://example.test/' };
const status = {};
const nodes = {
	'#llmf-settings-form': form,
	'#llmf-base-path': path,
	'#llmf-copy-status': status,
	'[data-llmf-markdown-pattern]': pattern,
};
const document = {
	querySelector: (selector) => nodes[selector] || null,
	querySelectorAll: () => [],
	getElementById: () => null,
};

class FormData extends Map {
	constructor() {
		super();
		this.set(path.name, path.value);
	}
}
let pending;
const fetch = (url, { body }) => new Promise((resolve) => {
	pending = { body, resolve };
});
const window = { addEventListener: listen, LLMF_ADMIN: { ajaxUrl: '/ajax' }, fetch, FormData, setTimeout, clearTimeout };
vm.runInNewContext(fs.readFileSync(require.resolve('../assets/llmf-admin.js'), 'utf8'), { window, document, fetch, FormData });

const edit = (value) => {
	path.value = value;
	handlers.input();
	handlers.change();
};
const submit = () => handlers.submit({ preventDefault() {} });
const warned = () => {
	let blocked = false;
	handlers.beforeunload({ preventDefault() { blocked = true; } });
	return blocked;
};
const respond = (success, basePath) => {
	pending.resolve({
		ok: success,
		json: async () => ({ success, data: { message: success ? 'Saved' : 'Failed', options: { base_path: basePath, llms_regen_mode: 'auto' } } }),
	});
	return new Promise((resolve) => setImmediate(resolve));
};

(async () => {
	edit('alpha');
	submit();
	edit('beta');
	assert.equal(pending.body.get(path.name), 'alpha');
	assert.equal(warned(), true, 'An in-flight save must not suppress the warning for later changes');
	await respond(true, 'alpha');
	assert.equal(path.value, 'beta');
	assert.equal(warned(), true, 'A response for alpha must not mark beta as saved');
	edit('alpha');
	assert.equal(warned(), false, 'The acknowledged snapshot is now the baseline');
	edit('Docs/API');
	assert.equal(pattern.textContent, 'https://example.test/docs-api/{post_type}/{path}.md');
	submit();
	await respond(false);
	assert.equal(status.textContent, 'Failed');
	assert.equal(warned(), true, 'A failed save must retain pending edits');
	submit();
	await respond(true, 'docs-api');
	assert.equal(path.value, 'docs-api');
	assert.equal(manual.value, 'manual', 'Normalization must not rewrite radio values');
	assert.equal(warned(), false);
	assert.equal(status.textContent, 'Saved');
	console.log('OK: admin save, delayed response, failure and retry');
})().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
