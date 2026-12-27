'use strict';

// Deterministic tests of the production writer. No DOM, timers, WordPress or dependencies.
const assert = require('node:assert/strict');
const Queue = require('../assets/llmf-autosave.js');
const tick = () => new Promise(resolve => setImmediate(resolve));
const response = (revision, options) => ({ revision, options, applied: true });

function writer(options = { title: '', path: 'llm' }) {
	const calls = [], events = [];
	let seq = 0;
	const queue = new Queue(response('r0', options), (mode, job) =>
		new Promise((resolve, reject) => calls.push({ mode, ...job, resolve, reject })),
		(phase, job) => events.push([phase, job.key]), () => 'request-' + (++seq));
	const edit = (key, value, delay) => queue.edit(key, { [key]: value }, { name: key }, delay);
	return { calls, events, queue, edit };
}

async function testInput() {
	const { queue, edit, calls } = writer();
	edit('title', 'Typing', 650);
	edit('title', 'Typed', 650);
	assert.equal(calls.length, 0);
	queue.flush('title');
	edit('title', 'Later');
	edit('title', 'Newest');
	assert.equal(calls.length, 1);
	assert.deepEqual(calls[0].patch, { title: 'Typed' });
	calls[0].resolve(response('r1', { title: 'Typed', path: 'llm' }));
	await tick();
	assert.equal(calls[1].revision, 'r1');
	assert.deepEqual(calls[1].patch, { title: 'Newest' });
	calls[1].resolve(response('r2', { title: 'Newest', path: 'llm' }));
	await tick();
	assert.equal(queue.dirty, false);
	edit('path', 'Docs/Path', -1);
	edit('title', 'Newest');
	assert.equal(calls.length, 2);
	queue.undo();
	assert.equal(queue.saved.options.path, 'llm');
	assert.equal(queue.dirty, false);
	edit('path', 'Docs/Path');
	edit('title', 'Newer', -1);
	edit('title', 'Newest', -1);
	calls[2].resolve(response('r3', { title: 'Newest', path: 'docs-path' }));
	await tick();
	assert.equal(queue.saved.options.path, 'docs-path');
	assert.equal(queue.dirty, false);
	queue.undo();
	assert.deepEqual(calls[3].patch, { path: 'llm' });
	calls[3].resolve(response('r4', { title: 'Newest', path: 'llm' }));
	await tick();
	queue.undo();
	assert.deepEqual(calls[4].patch, { title: 'Typed' });
}

async function testConflict() {
	const { queue, edit, calls, events } = writer();
	edit('path', 'own');
	edit('title', 'draft');
	const fresh = response('other', { title: 'other', path: 'official' });
	calls[0].reject({ status: 409, data: fresh });
	await tick();
	assert.equal(queue.saved, fresh);
	assert.ok(queue.pending('title').conflict);
	assert.ok(queue.pending('path').conflict);
	assert.equal(calls.length, 1);
	queue.cancel(queue.pending('path'));
	edit('title', 'edited');
	assert.ok(queue.pending('title').conflict);
	queue.retry(queue.pending('title'));
	assert.equal(calls[1].revision, 'other');
	assert.deepEqual(calls[1].patch, { title: 'edited' });
	calls[1].resolve(response('mine', { title: 'edited', path: 'official' }));
	await tick();
	assert.equal(events.at(-1)[0], 'saved');
	assert.equal(queue.history.length, 1);
	queue.undo();
	assert.deepEqual(calls[2].patch, { title: 'other' });
	calls[2].reject({ status: 403, data: { code: 'access' } });
	await tick();
	assert.ok(queue.dirty);
	assert.equal(queue.saved.options.title, 'edited');
	assert.equal(queue.history.length, 1);
}

async function testLostResponse() {
	const { queue, edit, calls } = writer();
	edit('title', 'After');
	calls[0].reject(new Error('disconnect'));
	await tick();
	assert.equal(calls[1].mode, 'status');
	assert.equal(calls[1].operation, calls[0].operation);
	calls[1].resolve(response('r1', { title: 'After', path: 'llm' }));
	await tick();
	assert.equal(queue.history.length, 1);
	edit('title', 'Retry');
	calls[2].reject(new Error('disconnect'));
	await tick();
	calls[3].reject(new Error('offline'));
	await tick();
	assert.ok(queue.active.unknown);
	queue.retry(queue.active);
	assert.equal(calls[4].mode, 'status');
	calls[4].resolve({ revision: 'r1', applied: false });
	await tick();
	assert.equal(calls[5].operation, calls[2].operation);
	calls[5].resolve(response('r2', { title: 'Retry', path: 'llm' }));
	await tick();
	assert.equal(queue.history.length, 2);
	assert.equal(queue.dirty, false);
}

async function testUndoInFlight() {
	const { queue, edit, calls } = writer();
	edit('title', 'After');
	queue.undo();
	queue.undo();
	assert.equal(calls.length, 1);
	calls[0].resolve(response('r1', { title: 'After', path: 'llm' }));
	await tick();
	assert.equal(queue.dirty, true);
	assert.deepEqual(calls[1].patch, { title: '' });
	assert.equal(calls[1].revision, 'r1');
	calls[1].resolve(response('r2', { title: '', path: 'llm' }));
	await tick();
	assert.equal(queue.history.length, 0);
	assert.equal(queue.dirty, false);
	edit('path', 'invalid');
	queue.undo();
	calls[2].reject({ status: 400, data: { code: 'invalid' } });
	await tick();
	assert.equal(queue.dirty, false);
	assert.equal(calls.length, 3);
}

async function testRelatedFields() {
	const { queue, calls } = writer({ post_types: ['post'], excluded_posts: { post: [41] } });
	const active = { post_types: ['post', 'page'], excluded_posts: { page: [33] } };
	queue.edit('post_types', active, {});
	calls[0].resolve(response('r1', { ...active, excluded_posts: { page: [33], post: [41] } }));
	await tick();
	queue.undo();
	assert.deepEqual(calls[1].patch, { post_types: ['post'], excluded_posts: { page: [] } });
	calls[1].resolve(response('r2', { post_types: ['post'], excluded_posts: { post: [41] } }));
	await tick();
	assert.equal(queue.history.length, 0);
	const provider = writer({ extensions: { example: { first: 0, second: 1 } } });
	provider.queue.edit('extensions.example.first', { extensions: { example: { first: 1 } } }, {});
	provider.calls[0].resolve(response('r1', { extensions: { example: { first: 1, second: 1 } } }));
	await tick();
	provider.queue.undo();
	assert.deepEqual(provider.calls[1].patch, { extensions: { example: { first: 0 } } });
}

(async () => {
	const cases = [testInput, testConflict, testLostResponse, testUndoInFlight, testRelatedFields];
	for (const run of cases) await run();
	console.log('OK: ' + cases.length + ' settings queue scenarios');
})().catch(error => { console.error(error); process.exitCode = 1; });
