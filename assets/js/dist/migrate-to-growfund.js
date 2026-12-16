(function () {
    'use strict';
    var cfg = window.wpcfGrowfund || {};

    /* An error whose text is safe to show as it is. Anything else gets a plain replacement. */
    function friendly(msg, extra) {
        var e = new Error(msg);
        e.friendly = true;
        if (extra) { Object.keys(extra).forEach(function (k) { e[k] = extra[k]; }); }
        return e;
    }

    function parse(r) {
        return r.text().then(function (t) {
            var j = null;
            try { j = JSON.parse(t); } catch (e) { j = null; }
            if (j === null) {
                if (r.status === 401 || r.status === 403 || t.trim() === '-1') {
                    throw friendly(cfg.i18n.session, { detail: 'HTTP ' + r.status });
                }
                throw new Error('HTTP ' + r.status + ': ' + t.replace(/\s+/g, ' ').slice(0, 160));
            }
            return j;
        });
    }

    function post(action, data) {
        var body = new URLSearchParams(Object.assign({ action: action, nonce: cfg.nonce }, data || {}));
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(parse)
            .then(function (j) {
                if (!j || !j.success) {
                    var d = (j && j.data) || {};
                    throw friendly(d.message || cfg.i18n.failed, { problems: d.problems, more: d.more, noRestore: d.restore === false, detail: d.detail });
                }
                return j.data;
            });
    }

    function rest(step) {
        return fetch(cfg.restUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce },
            body: JSON.stringify({ step: step })
        }).then(function (r) {
            return parse(r).then(function (j) {
                if (!r.ok || !j || !j.data) { throw friendly((j && j.message) || cfg.i18n.failed); }
                return j.data;
            });
        });
    }

    var snooze = document.getElementById('wpcf-gf-snooze');
    if (snooze) {
        snooze.addEventListener('click', function () {
            var n = document.getElementById(snooze.getAttribute('data-notice') || 'wpcf-gf-notice');
            if (n) { n.style.display = 'none'; }
            post('wpcf_gf_snooze', { kind: snooze.getAttribute('data-kind') || 'notice' }).catch(function () {});
        });
    }

    var card = document.getElementById('wpcf-gf-card');
    if (!card) { return; }

    var stepsEl = document.getElementById('wpcf-gf-steps');
    var startBtn = document.getElementById('wpcf-gf-start');
    var running = false;

    function view(name) {
        var wizard = document.getElementById('wpcf-gf-wizard');
        if (wizard) { wizard.setAttribute('data-view', name); }
        card.querySelectorAll('.wpcf-gf-view').forEach(function (v) {
            v.classList.toggle('is-active', v.getAttribute('data-view') === name);
        });
        window.scrollTo({ top: 0 });
    }

    function row(step) { return stepsEl.querySelector('[data-step="' + step + '"]'); }
    function mark(step, state, text, pct) {
        var li = row(step);
        li.classList.remove('is-running', 'is-done', 'is-error');
        if (state) { li.classList.add('is-' + state); }
        if (typeof text === 'string') { li.querySelector('small').textContent = text; }
        var bar = li.querySelector('.wpcf-gf-bar i');
        if (bar && typeof pct === 'number') { bar.style.width = Math.max(0, Math.min(100, pct)) + '%'; }
    }

    /* Repeat a Growfund step until it reports it is finished. Fails if it stops making progress. */
    function runCounted(step, label) {
        var stalls = 0, last = -1;
        function tick() {
            return rest(step).then(function (d) {
                var total = +d.total || 0, done = +d.completed || 0;
                mark(step, 'running', done + ' / ' + total + ' ' + label, total ? (done / total) * 100 : 100);
                if (!d.is_running) { return d; }
                stalls = done > last ? 0 : stalls + 1;
                last = done;
                if (stalls >= 3) { throw friendly(cfg.i18n.stalled); }
                return tick();
            });
        }
        mark(step, 'running', cfg.i18n.working, 0);
        return tick().then(function (d) {
            var total = +d.total || 0;
            mark(step, 'done', total + ' ' + label, 100);
        });
    }

    var pipeline = [
        { key: 'prepare', run: function () { mark('prepare', 'running', cfg.i18n.working); return post('wpcf_gf_prepare', { token: cfg.token }).then(function () { mark('prepare', 'done', ''); }); } },
        { key: 'onboard', run: function () { mark('onboard', 'running', cfg.i18n.working); return post('wpcf_gf_onboard').then(function () { mark('onboard', 'done', ''); }); } },
        { key: 'migrate-campaigns', run: function () { return runCounted('migrate-campaigns', cfg.i18n.campaigns); } },
        { key: 'migrate-contributions', run: function () { return runCounted('migrate-contributions', cfg.i18n.contributions); } },
        { key: 'repair', run: function () { mark('repair', 'running', cfg.i18n.working); return post('wpcf_gf_repair').then(function () { mark('repair', 'done', ''); }); } },
        { key: 'verify', run: function () {
            mark('verify', 'running', cfg.i18n.working);
            return post('wpcf_gf_verify').then(function (d) {
                var text = d.campaigns + ' ' + cfg.i18n.campaigns + ', ' + d.contributions + ' ' + cfg.i18n.contributions + ', ' + d.raised + ' ' + cfg.i18n.raised;
                mark('verify', 'done', text);
                var set = function (id, val) { var el = document.getElementById(id); if (el) { el.textContent = val; } };
                set('wpcf-gf-r-campaigns', d.campaigns);
                set('wpcf-gf-r-contributions', d.contributions);
                set('wpcf-gf-r-raised', d.raised);
                var result = document.getElementById('wpcf-gf-result');
                if (result) { result.hidden = false; }
            });
        } },
        { key: 'final', run: function () { mark('final', 'running', cfg.i18n.working); return rest('final').then(function () { mark('final', 'done', ''); }); } }
    ];
    var next = 0; // resume point after a failure
    var failedStep = null;

    var titleEl = document.getElementById('wpcf-gf-run-title');
    var leadEl = document.getElementById('wpcf-gf-run-lead');
    var failEl = document.getElementById('wpcf-gf-failure');

    function setMode(mode) {
        titleEl.textContent = titleEl.getAttribute('data-' + mode);
        leadEl.textContent = leadEl.getAttribute('data-' + mode);
        failEl.hidden = mode !== 'fail';
        var runView = card.querySelector('[data-view="running"]');
        if (runView) { runView.classList.toggle('is-failed', mode === 'fail'); }
    }

    var lastDetails = '';

    function fail(step, err) {
        running = false;
        var msg = err && err.friendly ? err.message : (err instanceof TypeError ? cfg.i18n.network : cfg.i18n.server);
        failedStep = step;
        mark(step, 'error', cfg.i18n.stopped);

        document.getElementById('wpcf-gf-error-msg').textContent = msg;

        var list = document.getElementById('wpcf-gf-error-list');
        list.innerHTML = '';
        var items = (err && err.problems) || [];
        items.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; list.appendChild(li); });
        if (err && err.more > 0) { var more = document.createElement('li'); more.textContent = cfg.i18n.andMore.replace('%d', err.more); list.appendChild(more); }
        list.hidden = !list.children.length;

        // If no restore point exists there is nothing to roll back.
        var noRestore = !!(err && err.noRestore);
        var rb = document.getElementById('wpcf-gf-rollback');
        rb.setAttribute('href', cfg.rollbackUrl);
        rb.hidden = noRestore;
        var hint = document.getElementById('wpcf-gf-fail-hint');
        hint.textContent = hint.getAttribute(noRestore ? 'data-norestore' : 'data-default');

        // Plain text a person can paste into a support request.
        var lines = ['WP Crowdfunding ' + cfg.version, 'Step: ' + step, 'Message: ' + msg];
        items.forEach(function (t) { lines.push('- ' + t); });
        if (err && err.detail) { lines.push('Technical: ' + err.detail); }
        if (err && !err.friendly && err.message) { lines.push('Technical: ' + err.message); }
        lines.push('Time: ' + new Date().toISOString());
        lastDetails = lines.join('\n');

        setMode('fail');
        failEl.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    function copyDetails() {
        var btn = document.getElementById('wpcf-gf-copy');
        var label = btn.querySelector('.gfw__copy-label');
        var done = function () { label.textContent = cfg.i18n.copied; btn.classList.add('is-copied'); setTimeout(function () { label.textContent = cfg.i18n.copy; btn.classList.remove('is-copied'); }, 2000); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(lastDetails).then(done, done);
        } else {
            var ta = document.createElement('textarea');
            ta.value = lastDetails; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); } catch (e) { /* nothing more to do */ }
            document.body.removeChild(ta); done();
        }
    }

    function go() {
        if (running) { return; }
        running = true;
        setMode('run');
        if (failedStep) { mark(failedStep, 'running', cfg.i18n.working); failedStep = null; }
        view('running');

        (function loop() {
            if (next >= pipeline.length) { running = false; view('done'); return; }
            var s = pipeline[next];
            s.run().then(function () { next++; loop(); }).catch(function (e) { fail(s.key, e); });
        })();
    }

    if (startBtn) { startBtn.addEventListener('click', function () { startBtn.disabled = true; go(); }); }
    document.getElementById('wpcf-gf-retry').addEventListener('click', go);
    document.getElementById('wpcf-gf-copy').addEventListener('click', copyDetails);

    // Rolling back is handled by WP Crowdfunding, which the run has just switched off: switch it on, then roll back.
    var doneRollback = document.getElementById('wpcf-gf-done-rollback');
    if (doneRollback) {
        doneRollback.addEventListener('click', function (e) {
            e.preventDefault();
            if (doneRollback.getAttribute('aria-disabled') === 'true') { return; }
            doneRollback.setAttribute('aria-disabled', 'true');
            fetch(doneRollback.href, { credentials: 'same-origin' }).then(function () {
                window.location.href = doneRollback.getAttribute('data-rollback');
            }).catch(function () {
                window.location.href = doneRollback.href;
            });
        });
    }

    window.addEventListener('beforeunload', function (e) {
        if (running) { e.preventDefault(); e.returnValue = ''; }
    });
})();
