/* One settings page, one writer. Values in this queue never enter browser storage. */
(function () {
	'use strict';

	const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
	const entries = Object.entries;

	// Copy only the leaves being edited. Arrays are ordered, indivisible values.
	function previous(patch, options, root) {
		const values = {};
		for (const [key, value] of entries(patch)) {
			const saved = options && options[key];
			if (value && typeof value === 'object' && !Array.isArray(value)) {
				values[key] = previous(value, saved, root || key);
			} else if (saved !== undefined) {
				values[key] = saved;
			} else {
				values[key] = root === 'catalog_taxonomies' ? ['category'] : (Array.isArray(value) ? [] : 0);
			}
		}
		return values;
	}

	class SettingsQueue {
		constructor(saved, send, notify, id) {
			this.saved = saved;
			this.send = send;
			this.notify = notify;
			this.id = id;
			this.jobs = new Map();
			this.history = [];
			this.active = null;
		}

		get dirty() {
			return !!(this.active || this.jobs.size);
		}

		get last() {
			const jobs = Array.from(this.jobs.values());
			return jobs[jobs.length - 1] || this.active || this.history[this.history.length - 1];
		}

		pending(key) {
			return this.jobs.get(key) || (this.active && this.active.key === key ? this.active : null);
		}

		edit(key, patch, field, delay = 0) {
			const old = this.jobs.get(key);
			if (old) {
				clearTimeout(old.timer);
				this.jobs.delete(key);
			}
			const job = { key, patch, field, ready: delay === 0 };
			// An in-flight edit can change the baseline even if input is back at its old value.
			if (!this.pending(key) && same(patch, previous(patch, this.saved.options))) {
				this.notify('unchanged', job);
				return;
			}
			if (old && old.conflict) job.conflict = true;
			this.jobs.set(key, job);
			this.notify(job.conflict ? 'conflict' : 'pending', job);
			if (delay > 0) job.timer = setTimeout(() => this.flush(key), delay);
			this.run();
		}

		flush(key) {
			const job = this.jobs.get(key);
			if (job && !job.ready) {
				clearTimeout(job.timer);
				job.ready = true;
				this.run();
			}
		}

		cancel(job) {
			if (this.jobs.get(job.key) !== job) return;
			clearTimeout(job.timer);
			this.jobs.delete(job.key);
			this.notify('unchanged', job);
			this.run();
		}

		async run() {
			if (this.active) return;
			const job = Array.from(this.jobs.values()).find(item => item.ready && !item.error && !item.conflict);
			if (!job) return;
			this.jobs.delete(job.key);
			job.before = previous(job.patch, this.saved.options);
			if (same(job.before, job.patch)) {
				this.notify('unchanged', job);
				return this.run();
			}
			job.revision = this.saved.revision;
			job.operation = this.id();
			this.active = job;
			this.notify(job.undo ? 'undoing' : 'saving', job);
			let data;
			try {
				data = await this.send('patch', job);
			} catch (error) {
				if (!error.data && error.status !== 403) {
					// A timeout, HTML response or disconnect does not say whether the row was written.
					job.unknown = true;
					return this.reconcile(job, error);
				}
				return this.fail(job, error);
			}
			this.accept(job, data);
		}

		async reconcile(job, originalError) {
			job.checking = true;
			job.error = null;
			this.notify('waiting', job);
			let state;
			try {
				state = await this.send('status', job);
			} catch (error) {
				job.checking = false;
				job.error = error;
				this.notify('error', job);
				return;
			}
			job.checking = false;
			job.unknown = false;
			if (state.applied) return this.accept(job, state);
			if (state.revision !== job.revision) return this.fail(job, { status: 409, data: state });
			if (originalError || job.cancelled) return this.fail(job, originalError || {});
			// Reuse the same receipt if an explicit retry races the first request.
			this.notify('saving', job);
			try {
				state = await this.send('patch', job);
			} catch (error) {
				if (!error.data && error.status !== 403) return this.reconcile(job, error);
				return this.fail(job, error);
			}
			this.accept(job, state);
		}

		fail(job, error) {
			this.active = null;
			const conflict = error.status === 409 && error.data && error.data.options;
			if (conflict) {
				const fresh = error.data;
				const touched = patch => !same(previous(patch, this.saved.options), previous(patch, fresh.options));
				this.history = this.history.filter(entry => !touched(entry.patch));
				for (const waiting of this.jobs.values()) {
					if (touched(waiting.patch)) waiting.conflict = true;
				}
				this.saved = fresh;
			}
			const newer = this.jobs.get(job.key);
			if (!newer && !job.cancelled) {
				job.error = error;
				job.conflict = !!conflict;
				this.jobs.set(job.key, job);
			}
			if (conflict) {
				this.notify('sync', job);
				for (const waiting of this.jobs.values()) {
					if (waiting.conflict) this.notify('conflict', waiting);
				}
			} else if (newer) {
				this.notify('pending', newer);
			} else {
				this.notify(job.cancelled ? 'unchanged' : 'error', job);
			}
			this.run();
		}

		accept(job, data) {
			this.active = null;
			this.saved = data;
			const after = previous(job.patch, data.options);
			const changed = !same(job.before, after);
			if (changed && !job.undo) {
				this.history.push({ key: job.key, field: job.field, patch: job.before });
			}
			if (job.undo) this.history = this.history.filter(item => item !== job.undo);
			if (changed && job.cancelled && !this.jobs.has(job.key)) {
				this.reverse(this.history[this.history.length - 1]);
			} else {
				this.notify(job.undo ? 'undone' : 'saved', job);
			}
			this.run();
		}

		retry(job) {
			if (this.active === job && job.unknown && !job.checking) return this.reconcile(job);
			if (this.jobs.get(job.key) !== job) return;
			job.conflict = false;
			job.error = null;
			job.ready = true;
			this.notify('pending', job);
			this.run();
		}

		reverse(entry) {
			const job = { ...entry, ready: true, undo: entry };
			this.jobs.set(job.key, job);
			this.notify('undoing', job);
			this.run();
		}

		undo() {
			const job = this.last;
			if (!job) return;
			if (this.jobs.has(job.key)) return this.cancel(job);
			if (this.active) {
				if (job.undo || job.cancelled) return;
				job.cancelled = true;
				this.notify('undoing', job);
				if (job.unknown && !job.checking) this.reconcile(job);
				return;
			}
			this.reverse(job);
		}
	}

	if (typeof module === 'object' && module.exports) module.exports = SettingsQueue;
	else window.LLMF_SettingsQueue = SettingsQueue;
})();
