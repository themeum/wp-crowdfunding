/**
 * Screens for moving to Growfund. The work is done by the migration under
 * includes/growfund-migration/: set up, start, then one batch per request.
 */
(function () {
    'use strict';
    var cfg = window.wpcfGrowfund || {};

    function post(action, data) {
        var body = new URLSearchParams(Object.assign({ action: action, nonce: cfg.nonce }, data || {}));
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
            return r.text().then(function (t) {
                try { return JSON.parse(t); } catch (e) { throw new Error(cfg.i18n.server); }
            });
        }, function () { throw new Error(cfg.i18n.network); });
    }

    /* Resolves with the migration state, or rejects with the server's message. */
    function call(action, data) {
        return post(action, data).then(function (j) {
            var d = (j && j.data) || {};
            if (!j || !j.success) {
                var e = new Error(d.message || cfg.i18n.server);
                e.state = d.state;
                throw e;
            }
            var state = d.state || {};
            state.busy = d.busy;
            return state;
        });
    }

    var snooze = document.getElementById('wpcf-gf-snooze');
    if (snooze) {
        snooze.addEventListener('click', function () {
            var notice = document.getElementById('wpcf-gf-notice');
            if (notice) { notice.style.display = 'none'; }
            var body = new URLSearchParams({ action: 'wpcf_gf_snooze', nonce: cfg.snoozeNonce });
            fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body });
        });
    }

    var wizard = document.getElementById('wpcf-gf-wizard');
    if (!wizard) { return; }

    var stepsEl = document.getElementById('wpcf-gf-steps');
    var startBtn = document.getElementById('wpcf-gf-start');
    var retryBtn = document.getElementById('wpcf-gf-retry');
    var failure = document.getElementById('wpcf-gf-failure');
    var titleEl = document.getElementById('wpcf-gf-run-title');
    var leadEl = document.getElementById('wpcf-gf-run-lead');
    var mode = wizard.getAttribute('data-mode');
    var running = false;
    var last = null;

    function view(name) {
        wizard.setAttribute('data-view', name);
        wizard.querySelectorAll('.wpcf-gf-view').forEach(function (v) {
            v.classList.toggle('is-active', v.getAttribute('data-view') === name);
        });
        window.scrollTo({ top: 0 });
    }

    function setMode(failed) {
        titleEl.textContent = titleEl.getAttribute(failed ? 'data-fail' : 'data-run');
        leadEl.textContent = leadEl.getAttribute(failed ? 'data-fail' : 'data-run');
        failure.hidden = !failed;
    }

    function row(key, label) {
        var li = stepsEl.querySelector('[data-step="' + key + '"]');
        if (!li) {
            li = document.createElement('li');
            li.setAttribute('data-step', key);
            li.innerHTML = '<span class="wpcf-gf-ico"></span><div><strong></strong><small></small></div>';
            li.querySelector('strong').textContent = label;
            stepsEl.appendChild(li);
        }
        return li;
    }

    function mark(li, state, text, percent) {
        li.classList.remove('is-running', 'is-done', 'is-error');
        if (state) { li.classList.add('is-' + state); }
        li.querySelector('small').textContent = text || '';
        var bar = li.querySelector('.wpcf-gf-bar');
        if (state === 'running' && typeof percent === 'number') {
            if (!bar) {
                bar = document.createElement('div');
                bar.className = 'wpcf-gf-bar';
                bar.appendChild(document.createElement('i'));
                li.querySelector('div').appendChild(bar);
            }
            bar.firstChild.style.width = percent + '%';
        } else if (bar) {
            bar.remove();
        }
    }

    function render(state) {
        last = state;
        // Before the first batch reports, show the first unfinished step as under way.
        var first = (state.steps || []).filter(function (s) { return !s.done; })[0];
        var current = state.current_step || (state.status === 'running' && first ? first.key : '');
        (state.steps || []).forEach(function (s) {
            var total = Math.max(s.total, s.processed);
            var text = s.processed + ' ' + cfg.i18n.of + ' ' + s.total + (s.skipped ? ' · ' + s.skipped + ' ' + cfg.i18n.skipped : '');
            var li = row(s.key, s.label);
            if (s.done) { mark(li, 'done', text); }
            else if (s.key === current) { mark(li, 'running', text, total ? (s.processed / total) * 100 : 0); }
            else { mark(li, '', ''); }
        });
    }

    function result(state) {
        var list = document.getElementById('wpcf-gf-result');
        list.textContent = '';
        (state.verification || []).forEach(function (v) {
            var li = document.createElement('li');
            var name = document.createElement('span');
            var value = document.createElement('strong');
            name.textContent = v.label;
            value.textContent = v.migrated + ' ' + cfg.i18n.of + ' ' + v.source + (+v.skipped ? ' · ' + v.skipped + ' ' + cfg.i18n.skipped : '');
            li.appendChild(name);
            li.appendChild(value);
            list.appendChild(li);
        });
        list.hidden = !list.children.length;
    }

    function fail(message, state) {
        running = false;
        setMode(true);
        var current = stepsEl.querySelector('.is-running') || stepsEl.querySelector('li:not(.is-done)');
        if (current) { mark(current, 'error', cfg.i18n.stopped); }
        document.getElementById('wpcf-gf-error-msg').textContent = message;
        var list = document.getElementById('wpcf-gf-error-list');
        list.textContent = '';
        var problems = [];
        if (state) {
            (state.checks || []).forEach(function (c) { if (c.status === 'fail') { problems.push(c.label + ': ' + c.message); } });
            (state.errors || []).forEach(function (e) { problems.push(e.message); });
        }
        problems.slice(0, 5).forEach(function (text) {
            var li = document.createElement('li');
            li.textContent = text;
            list.appendChild(li);
        });
    }

    function batches() {
        return call('wpcf_gf_migration_batch').then(function (state) {
            render(state);
            if (state.busy) {
                return new Promise(function (resolve) { setTimeout(resolve, 3000); }).then(batches);
            }
            return state.status === 'running' ? batches() : state;
        });
    }

    function finish(state) {
        running = false;
        if (state.completed) {
            result(state);
            view('done');
            return;
        }
        fail(state.status === 'needs_attention' ? cfg.i18n.attention : cfg.i18n.server, state);
    }

    /* Set up Growfund, then start or continue from wherever the server says it is. */
    function go(retry) {
        if (running) { return; }
        running = true;
        setMode(false);
        view('running');
        var setup = row('setup');
        mark(setup, 'running', cfg.i18n.working);

        post('wpcf_gf_setup_growfund', { mode: mode })
            .then(function (j) {
                if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || cfg.i18n.server); }
                return call('wpcf_gf_migration_status');
            })
            .then(function (state) {
                mark(setup, 'done');
                render(state);
                if (state.completed) { return state; }
                var actions = state.actions || {};
                if (retry && actions.retry && actions.retry.enabled) {
                    return call('wpcf_gf_migration_retry').then(function (s) { render(s); return s.status === 'running' ? batches() : s; });
                }
                if (actions.start && actions.start.visible) {
                    if (!state.can_start) { return state; }
                    var hidden = state.hidden_by_mode ? parseInt(state.hidden_by_mode[mode], 10) || 0 : 0;
                    if (hidden > 0 && !window.confirm(cfg.i18n.modeSwitch.replace('%d', hidden))) {
                        running = false;
                        view('ready');
                        return null;
                    }
                    return call('wpcf_gf_migration_start', { mode: mode }).then(function (s) { render(s); return batches(); });
                }
                if (actions.resume && actions.resume.enabled) {
                    return call('wpcf_gf_migration_resume').then(function (s) { render(s); return batches(); });
                }
                return state.status === 'running' ? batches() : state;
            })
            .then(function (state) { if (state) { finish(state); } })
            .catch(function (e) { fail(e.message, e.state || last); });
    }

    if (startBtn) { startBtn.addEventListener('click', function () { go(false); }); }
    if (retryBtn) { retryBtn.addEventListener('click', function () { go(true); }); }

    // Reopened after completion: show what was moved.
    if (wizard.getAttribute('data-view') === 'done') {
        call('wpcf_gf_migration_status').then(result).catch(function () {});
    }

    window.addEventListener('beforeunload', function (e) {
        if (running) { e.preventDefault(); e.returnValue = ''; }
    });
})();
