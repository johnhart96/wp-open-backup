/* WP Open Backup admin. No dependencies. */
(function () {
	'use strict';
	var cfg = window.wpobData;
	if (!cfg) { return; }
	var i18n = cfg.i18n;

	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
	function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
	function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); }
			else { fd.append(k, v); }
		});
		return fetch(cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}

	/* ---------------------------------------------------------------- Job runner */

	var box = $('#wpob-progress');
	var running = false;

	function render(st) {
		if (!box) { return; }
		$('#wpob-job-title').textContent = st.type === 'restore' ? 'Restore' : 'Backup';
		$('#wpob-job-msg').textContent = st.message || '';
		var p = Math.max(0, Math.min(100, st.percent || 0));
		$('#wpob-bar-fill').style.width = p + '%';
		$('#wpob-bar-text').textContent = p + '%';
	}

	function showForm(show) {
		var f = $('#wpob-create-form');
		if (f) { f.hidden = !show; }
		if (box) { box.hidden = show; }
	}

	function showResult(st) {
		var el = $('#wpob-result');
		if (!el) { return; }
		var cls = st.status === 'failed' ? 'notice-error' : (st.warnings && st.warnings.length ? 'notice-warning' : 'notice-success');
		var html = '<div class="notice ' + cls + ' inline"><p><strong>' + esc(st.message) + '</strong></p>';
		if (st.warnings && st.warnings.length) {
			html += '<ul class="wpob-warnlist">' + st.warnings.slice(0, 10).map(function (w) { return '<li>' + esc(w) + '</li>'; }).join('') + '</ul>';
		}
		el.innerHTML = html + '</div>';
		el.hidden = false;
	}

	async function loop(token) {
		if (running) { return; }
		running = true;
		if (box) { box.hidden = false; }
		var cf = $('#wpob-create-form'); if (cf) { cf.hidden = true; }
		var res = $('#wpob-result'); if (res) { res.hidden = true; }
		var fails = 0;
		for (;;) {
			var r;
			try {
				r = await post('wpob_step', { token: token });
				fails = 0;
			} catch (e) {
				fails++;
				$('#wpob-job-msg').textContent = i18n.networkError;
				if (fails > 10) { $('#wpob-job-msg').textContent = i18n.giveUp; running = false; return; }
				await sleep(3000);
				continue;
			}
			if (!r.success) {
				running = false;
				showForm(true);
				showResult({ status: 'failed', message: (r.data && r.data.message) || 'Error', warnings: [] });
				return;
			}
			var st = r.data;
			render(st);
			if (st.status !== 'running') {
				running = false;
				showForm(true);
				showResult(st);
				if (st.status === 'done' && st.relogin) {
					$('#wpob-job-msg').textContent = i18n.relogin;
					setTimeout(function () { location.href = cfg.loginUrl; }, 2500);
				} else if (st.status === 'done') {
					setTimeout(function () { location.reload(); }, 2500);
				}
				return;
			}
			await sleep(st.busy ? 2000 : 150);
		}
	}

	function startJob(action, data) {
		return post(action, data).then(function (r) {
			if (!r.success) {
				showForm(true);
				showResult({ status: 'failed', message: (r.data && r.data.message) || 'Error', warnings: [] });
				return;
			}
			render(r.data);
			loop(r.data.token);
		});
	}

	/* ---------------------------------------------------------------- Backups tab */

	var startBtn = $('#wpob-start');
	if (startBtn) {
		startBtn.addEventListener('click', function () {
			var scope = ($('input[name=wpob_scope]:checked') || {}).value || 'full';
			var dests = $$('.wpob-dest:checked').map(function (c) { return c.value; });
			startJob('wpob_start_backup', { scope: scope, storages: dests });
		});
	}

	var cancel = $('#wpob-cancel');
	if (cancel) {
		cancel.addEventListener('click', function () {
			if (!confirm(i18n.confirmCancel)) { return; }
			post('wpob_cancel').then(function () { location.reload(); });
		});
	}

	// Resume an in-flight job after a page load.
	if (box && !box.hidden) {
		post('wpob_status').then(function (r) {
			if (r.success && r.data && r.data.status === 'running') { render(r.data); loop(r.data.token); }
			else { showForm(true); }
		});
	}

	function openModal(id) { var m = $(id); if (m) { m.hidden = false; } }
	$$('.wpob-modal-close').forEach(function (b) {
		b.addEventListener('click', function () { b.closest('.wpob-modal').hidden = true; });
	});

	var table = $('#wpob-backups');
	var currentFile = '';
	if (table) {
		table.addEventListener('click', function (e) {
			var btn = e.target.closest('button');
			if (!btn) { return; }
			var row = btn.closest('tr');
			currentFile = row.getAttribute('data-file');
			if (btn.classList.contains('wpob-delete')) {
				if (!confirm(i18n.confirmDelete)) { return; }
				post('wpob_delete_backup', { file: currentFile }).then(function (r) {
					if (r.success) { row.remove(); } else { alert(r.data.message); }
				});
			} else if (btn.classList.contains('wpob-restore')) {
				var scope = btn.getAttribute('data-scope');
				$('#wpob-restore-file').textContent = currentFile;
				$('#wpob-restore-files').checked = scope !== 'db';
				$('#wpob-restore-files').disabled = scope === 'db';
				$('#wpob-restore-db').checked = scope !== 'files';
				$('#wpob-restore-db').disabled = scope === 'files';
				$('#wpob-restore-confirm').checked = false;
				openModal('#wpob-restore-modal');
			} else if (btn.classList.contains('wpob-push')) {
				$('#wpob-push-file').textContent = currentFile;
				openModal('#wpob-push-modal');
			}
		});
	}

	var goRestore = $('#wpob-restore-go');
	if (goRestore) {
		goRestore.addEventListener('click', function () {
			if (!$('#wpob-restore-confirm').checked) { alert(i18n.confirmRestore); return; }
			$('#wpob-restore-modal').hidden = true;
			startJob('wpob_start_restore', {
				file: currentFile,
				restore_files: $('#wpob-restore-files').checked ? 1 : '',
				restore_db: $('#wpob-restore-db').checked ? 1 : ''
			});
		});
	}

	var goPush = $('#wpob-push-go');
	if (goPush) {
		goPush.addEventListener('click', function () {
			var dests = $$('.wpob-push-dest:checked').map(function (c) { return c.value; });
			if (!dests.length) { alert(i18n.pickStorage); return; }
			$('#wpob-push-modal').hidden = true;
			startJob('wpob_push_backup', { file: currentFile, storages: dests });
		});
	}

	/* ---------------------------------------------------------------- Storage tab */

	function setStatus(card, ok, text) {
		var s = $('.wpob-status', card);
		s.className = 'wpob-status ' + (ok ? 'wpob-ok-text' : 'wpob-err-text');
		s.textContent = text;
	}

	$$('.wpob-storage').forEach(function (card) {
		var id = card.getAttribute('data-id');

		var test = $('.wpob-test', card);
		if (test) {
			test.addEventListener('click', function () {
				test.disabled = true; setStatus(card, true, i18n.working);
				post('wpob_test_storage', { id: id }).then(function (r) {
					test.disabled = false;
					setStatus(card, r.success, r.success ? r.data.message : r.data.message);
				}).catch(function () { test.disabled = false; setStatus(card, false, i18n.networkError); });
			});
		}

		var dis = $('.wpob-disconnect', card);
		if (dis) {
			dis.addEventListener('click', function () {
				post('wpob_disconnect', { id: id }).then(function () { location.reload(); });
			});
		}

		var browse = $('.wpob-browse', card);
		var remote = $('.wpob-remote', card);
		function loadRemote() {
			remote.hidden = false;
			remote.innerHTML = '<p>' + esc(i18n.working) + '</p>';
			post('wpob_remote_list', { id: id }).then(function (r) {
				if (!r.success) { remote.innerHTML = '<p class="wpob-err-text">' + esc(r.data.message) + '</p>'; return; }
				if (!r.data.length) { remote.innerHTML = '<p>' + esc(i18n.noRemote) + '</p>'; return; }
				var h = '<table class="widefat striped"><tbody>';
				r.data.forEach(function (f) {
					h += '<tr data-name="' + esc(f.name) + '"><td><code>' + esc(f.name) + '</code></td><td>' + esc(f.pretty) + '</td><td>' + esc(f.date) + '</td><td>' +
						(f.local ? '<span class="wpob-badge wpob-ok">' + esc(i18n.downloaded) + '</span>' : '<button type="button" class="button button-small wpob-rdl">' + esc(i18n.download) + '</button>') +
						' <button type="button" class="button button-small button-link-delete wpob-rdel">' + esc(i18n['delete']) + '</button></td></tr>';
				});
				remote.innerHTML = h + '</tbody></table>';
			});
		}
		if (browse) { browse.addEventListener('click', loadRemote); }
		remote.addEventListener('click', function (e) {
			var b = e.target.closest('button'); if (!b) { return; }
			var name = b.closest('tr').getAttribute('data-name');
			if (b.classList.contains('wpob-rdl')) {
				b.disabled = true; b.textContent = i18n.working;
				post('wpob_remote_download', { id: id, name: name }).then(function (r) {
					if (r.success) { loadRemote(); } else { b.disabled = false; alert(r.data.message); }
				}).catch(function () { b.disabled = false; alert(i18n.networkError); });
			} else if (b.classList.contains('wpob-rdel')) {
				if (!confirm(i18n.confirmDelRemote)) { return; }
				post('wpob_remote_delete', { id: id, name: name }).then(function (r) {
					if (r.success) { loadRemote(); } else { alert(r.data.message); }
				});
			}
		});
	});
})();
