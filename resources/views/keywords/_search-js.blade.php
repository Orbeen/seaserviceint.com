{{-- Shared Search / Pause / Stop logic for the Chrome-extension bridge.
     Copied from the backlink tool. Rows are marked up with data-kw-row / data-status /
     data-control / data-own, and an actions cell (data-kw-actions) holding the
     data-kw-search-btn / data-kw-pause-btn / data-kw-stop-btn buttons.

     HOW CONTROL WORKS NOW
       * Pause / Resume / Stop are saved on the SERVER first (keyword_search_runs.control),
         then relayed to the Chrome extension by the browser that is running the search.
       * Every few seconds the page asks the server for the state of the rows that are
         "searching" (no more full-page reload every 15s). So:
           - Paused/Stopping survive a reload,
           - an Admin can Pause/Stop a member's search: the member's open page picks it up
             and tells their extension,
           - a Stop clears the Search Selected queue (it used to carry on with the next keyword),
           - a search whose extension is no longer running it is closed instead of staying
             "Searching" forever.
     The extension IDs and extSend() live in partials/_serp-extension (shared with Analyzer). --}}
@include('partials._serp-extension')
<script>
    const KW_BASE         = @json(route('keywords.index')); // the app lives in a subfolder (/mailer)
    const KW_STATE_URL    = @json(route('keywords.state'));
    const KW_POLL_MS      = 4000;   // normal poll
    const KW_POLL_FAST_MS = 1500;   // while a Stop is being processed
    const KW_IDLE_ABORT_MS = 300000; // extension reports an idle/finished state this long while the server says "searching" => close the run
    const KW_START_GRACE_MS = 60000; // never judge a run during its first minute (the extension is still starting up)
    // States that mean the extension is NOT working on anything. Any other state (starting, collecting,
    // checking DA, sending...) is treated as "still working" so a slow stage can never close a live run.
    const KW_EXT_IDLE_STATES = ['', 'idle', 'done', 'error', 'stopped', 'cancelled', 'canceled', 'finished'];

    function csrfToken() {
        return document.querySelector('meta[name=csrf-token]').content;
    }

    // ── small helpers ────────────────────────────────────────────────────────
    function kwToast(msg) {
        let t = document.getElementById('kwToast');
        if (!t) {
            t = document.createElement('div');
            t.id = 'kwToast';
            t.style.cssText = 'position:fixed;right:16px;bottom:16px;max-width:360px;z-index:9999;background:#111827;color:#fff;padding:10px 14px;border-radius:8px;font-size:13px;box-shadow:0 4px 14px rgba(0,0,0,.25)';
            document.body.appendChild(t);
        }
        t.textContent = msg;
        t.style.display = 'block';
        clearTimeout(t._h);
        t._h = setTimeout(() => { t.style.display = 'none'; }, 6000);
    }

    // Runs started FROM THIS BROWSER (so this browser's extension is the one running them).
    // Only these are auto-relayed to the extension when someone else pauses/stops them.
    const LOCAL_RUNS_KEY = 'kw_local_runs';
    function loadLocalRuns() {
        try {
            const o = JSON.parse(localStorage.getItem(LOCAL_RUNS_KEY) || '{}');
            const cutoff = Date.now() - 2 * 86400000;
            Object.keys(o).forEach(k => { if (o[k] < cutoff) delete o[k]; });
            return o;
        } catch (e) { return {}; }
    }
    function markLocalRun(runId) {
        const o = loadLocalRuns();
        o[runId] = Date.now();
        try { localStorage.setItem(LOCAL_RUNS_KEY, JSON.stringify(o)); } catch (e) {}
    }
    function isLocalRun(runId) { return !!loadLocalRuns()[runId]; }

    // ── extension messaging ──────────────────────────────────────────────────
    function extensionAvailable() {
        return typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.sendMessage
            && SERP_EXTENSION_ID && SERP_EXTENSION_ID !== 'REPLACE_WITH_YOUR_EXTENSION_ID';
    }

    function extensionReady() {
        if (typeof chrome === 'undefined' || !chrome.runtime || !chrome.runtime.sendMessage) {
            alert('Chrome extension messaging isn\'t available. Open this page in Chrome with the SERP Scrapper extension installed.');
            return false;
        }
        if (!SERP_EXTENSION_ID || SERP_EXTENSION_ID === 'REPLACE_WITH_YOUR_EXTENSION_ID') {
            alert('Extension ID not configured yet — see the SERP_EXTENSION_ID comment in this page\'s source.');
            return false;
        }
        return true;
    }

    // Quiet version: never alerts. cb(response, errorMessage|null)
    function sendToExtension(type, cb) {
        if (!extensionAvailable()) { cb && cb(null, 'extension not available in this browser'); return; }
        try {
            extSend({ type }, (response) => {
                if (chrome.runtime.lastError) { cb && cb(null, chrome.runtime.lastError.message); return; }
                cb && cb(response, null);
            });
        } catch (e) {
            cb && cb(null, String(e));
        }
    }

    // Used by the Search Selected queue (alerts when the extension can't be reached).
    function messageExtension(type, cb) {
        if (!extensionReady()) return;
        sendToExtension(type, (response, err) => {
            if (err) { alert('Could not reach the extension: ' + err); return; }
            cb && cb(response);
        });
    }

    // ── server control ───────────────────────────────────────────────────────
    function postControl(runId, action, reason) {
        return fetch(`${KW_BASE}/runs/${runId}/control`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify({ action, reason: reason || null }),
        }).then(r => r.json().catch(() => ({})).then(data => ({ status: r.status, data })));
    }

    // Paint a row's badge + Pause/Stop buttons from the server's state.
    function applyRowState(row, s) {
        if (!row || s.status !== 'searching') return;
        const control = s.control || '';
        row.dataset.control = control;

        const badge    = row.querySelector('[data-kw-status-badge]');
        const pauseBtn = row.querySelector('[data-kw-pause-btn]');
        const stopBtn  = row.querySelector('[data-kw-stop-btn]');

        let label = 'Searching', cls = 'bg-blue-100 text-blue-700';
        if (control === 'paused') { label = 'Paused';   cls = 'bg-amber-100 text-amber-800'; }
        if (control === 'stop')   { label = 'Stopping'; cls = 'bg-red-100 text-red-700'; }

        if (badge) {
            badge.textContent = label;
            badge.className = 'px-2 py-0.5 rounded-full text-xs font-medium ' + cls;
            badge.title = (control && s.by) ? ((control === 'paused' ? 'Paused' : 'Stop requested') + ' by ' + s.by) : '';
        }
        if (pauseBtn) {
            pauseBtn.textContent = control === 'paused' ? 'Resume' : 'Pause';
            pauseBtn.disabled = control === 'stop';
        }
        if (stopBtn) {
            stopBtn.textContent = control === 'stop' ? 'Stopping\u2026' : 'Stop';
            stopBtn.disabled = control === 'stop';
        }
    }

    // Is the extension on THIS browser the one that should act on this row when the user clicks?
    function rowIsMine(row) {
        return row.dataset.own === '1' || isLocalRun(row.dataset.kwRow);
    }

    function pauseOrResume(btn) {
        const row = btn.closest('tr');
        const runId = row.dataset.kwRow;
        const resuming = row.dataset.control === 'paused';
        btn.disabled = true;

        postControl(runId, resuming ? 'resume' : 'pause').then(({ status, data }) => {
            if (status === 409) { location.reload(); return; }
            if (status < 200 || status >= 300 || data.ok === false) {
                btn.disabled = false;
                kwToast('Could not ' + (resuming ? 'resume' : 'pause') + ' — please try again.');
                return;
            }
            applyRowState(row, data);
            if (rowIsMine(row)) {
                row.dataset.relayed = resuming ? '' : 'paused';
                sendToExtension(resuming ? 'RESUME' : 'PAUSE', (resp, err) => {
                    if (err) kwToast('Saved, but this browser could not reach the extension: ' + err);
                });
            } else {
                kwToast((resuming ? 'Resume' : 'Pause') + ' sent — it applies when the member\'s browser picks it up.');
            }
            ensurePolling();
        }).catch(() => { btn.disabled = false; kwToast('Could not reach the server.'); });
    }

    function stopSearch(btn) {
        // Ghost row (older run of a keyword that has a newer run): nothing is running in any
        // extension, so just close it — and never message this browser's extension.
        if (btn.hasAttribute('data-orphan')) {
            if (!confirm('This search is not running any more. Close it?')) return;
            const r = btn.closest('tr');
            postControl(r.dataset.kwRow, 'abort', 'Closed — this search was no longer running.')
                .then(() => location.reload())
                .catch(() => kwToast('Could not reach the server.'));
            return;
        }
        if (!confirm('Stop this search? Whatever has already been collected will still be sent to Analyzer (and Google Sheet, if configured).')) return;
        const row = btn.closest('tr');
        // A Stop must also end the Search Selected queue — otherwise the next keyword starts.
        if (typeof clearBulkQueue === 'function') {
            clearBulkQueue();
            if (typeof setBulkQueueStatus === 'function') setBulkQueueStatus('');
        }
        stopRun(row, '');
    }

    function stopRun(row, reason) {
        const runId = row.dataset.kwRow;
        return postControl(runId, 'stop', reason).then(({ status, data }) => {
            if (status === 409) { location.reload(); return; }
            if (status < 200 || status >= 300 || data.ok === false) {
                kwToast('Could not stop — please try again.');
                return;
            }
            applyRowState(row, data);

            if (rowIsMine(row)) {
                row.dataset.relayed = 'stop';
                sendToExtension('STOP', (resp, err) => {
                    // Nothing to stop in this browser (or extension unreachable): close the row now
                    // instead of leaving it "Stopping" until the grace period runs out.
                    if (err || !resp || !resp.ok) {
                        postControl(runId, 'abort', 'Stopped — the extension was not running this search.')
                            .then(() => location.reload());
                    }
                });
            } else {
                kwToast('Stop sent — the member\'s browser will stop it within a few seconds.');
            }
            ensurePolling();
        }).catch(() => kwToast('Could not reach the server.'));
    }

    // ── live state polling (replaces the old 15s full-page reload) ───────────
    let kwPollTimer = null;
    const kwIdleSince = {};

    function searchingRows() {
        return Array.from(document.querySelectorAll('tr[data-status="searching"]'));
    }

    function ensurePolling() {
        if (kwPollTimer || searchingRows().length === 0) return;
        kwPollTimer = setTimeout(pollRuns, KW_POLL_FAST_MS);
    }
    // Old name kept so nothing else breaks.
    function ensureAutoRefresh() { ensurePolling(); }

    function pollRuns() {
        kwPollTimer = null;
        const rows = searchingRows();
        if (rows.length === 0) return;

        const qs = rows.map(r => 'ids[]=' + encodeURIComponent(r.dataset.kwRow)).join('&');
        fetch(KW_STATE_URL + '?' + qs, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(r => r.ok ? r.json() : Promise.reject())
            .then(d => {
                const seen = new Set();
                let changed = false, fast = false;

                (d.runs || []).forEach(s => {
                    seen.add(String(s.id));
                    const row = document.querySelector(`[data-kw-row="${s.id}"]`);
                    if (!row) return;
                    if (s.status !== 'searching') { changed = true; return; }
                    applyRowState(row, s);
                    if (s.control === 'stop') fast = true;
                    relayServerControl(row, s);
                    watchExtensionIdle(row, s);
                });
                // A row the server no longer returns was deleted.
                rows.forEach(r => { if (!seen.has(String(r.dataset.kwRow))) changed = true; });

                if (changed) { setTimeout(() => location.reload(), 400); return; }
                kwPollTimer = setTimeout(pollRuns, fast ? KW_POLL_FAST_MS : KW_POLL_MS);
            })
            .catch(() => { kwPollTimer = setTimeout(pollRuns, 8000); });
    }

    // Someone (e.g. an Admin, or another tab) changed the control on the server: if THIS browser
    // started the run, tell its extension.
    function relayServerControl(row, s) {
        const runId = row.dataset.kwRow;
        if (!isLocalRun(runId)) return;

        const want = s.control || '';
        const done = row.dataset.relayed || '';
        if (want === done) return;

        if (want === 'stop') {
            row.dataset.relayed = 'stop';
            if (typeof clearBulkQueue === 'function') {
                clearBulkQueue();
                if (typeof setBulkQueueStatus === 'function') setBulkQueueStatus('');
            }
            sendToExtension('STOP', (resp, err) => {
                if (err || !resp || !resp.ok) {
                    postControl(runId, 'abort', 'Stopped — the extension was not running this search.').then(() => location.reload());
                }
            });
            kwToast('Search stopped' + (s.by ? ' by ' + s.by : '') + '.');
        } else if (want === 'paused') {
            row.dataset.relayed = 'paused';
            sendToExtension('PAUSE');
            kwToast('Search paused' + (s.by ? ' by ' + s.by : '') + '.');
        } else if (done === 'paused') {
            row.dataset.relayed = '';
            sendToExtension('RESUME');
            kwToast('Search resumed' + (s.by ? ' by ' + s.by : '') + '.');
        }
    }

    // Server says "searching" but this browser's extension has been idle for a while => the
    // search is dead (extension reloaded, Chrome restarted, tab crashed). Close it so the row
    // is never stuck.
    function watchExtensionIdle(row, s) {
        const runId = row.dataset.kwRow;
        if (!isLocalRun(runId) || !extensionAvailable() || s.control === 'stop') return;

        // Grace period: the run was started from this browser moments ago.
        const startedAt = loadLocalRuns()[runId];
        if (startedAt && Date.now() - startedAt < KW_START_GRACE_MS) { delete kwIdleSince[runId]; return; }

        sendToExtension('GET_STATE', (resp, err) => {
            if (err || !resp || !resp.state) return;
            // Extension v1.4.1: no DA on the results page, the search waits. Shown on every poll until fixed
            // (the beep comes from the extension itself, v1.4.2).
            if (resp.state.mozbarMissing) { kwToast('MozBar is not showing DA, so the search is paused. Turn MozBar on (sign in to Moz), then press Resume in the SERP Scrapper popup.'); }
            const st = String(resp.state.status || '').toLowerCase();
            if (!KW_EXT_IDLE_STATES.includes(st)) { delete kwIdleSince[runId]; return; }   // still working
            if (!kwIdleSince[runId]) { kwIdleSince[runId] = Date.now(); return; }
            if (Date.now() - kwIdleSince[runId] >= KW_IDLE_ABORT_MS) {
                delete kwIdleSince[runId];
                console.warn('Keyword search ' + runId + ' closed: extension state was "' + st + '"', resp.state);
                postControl(runId, 'abort', 'Stopped — the extension was no longer running this search (extension state: ' + (st || 'none') + ').')
                    .then(() => location.reload());
            }
        });
    }

    // ── row state helpers ────────────────────────────────────────────────────
    // Flips a row into "searching" client-side right after a Search click and injects Pause/Stop.
    function setRowSearching(btn) {
        const row = btn.closest('tr');
        row.dataset.status = 'searching';
        row.dataset.control = '';
        row.dataset.relayed = '';
        btn.disabled = true;
        btn.textContent = 'Searching\u2026';
        const badge = row.querySelector('[data-kw-status-badge]');
        if (badge) {
            badge.textContent = 'Searching';
            badge.className = 'px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700';
        }
        injectPauseStopButtons(row);
        ensurePolling();
    }

    function injectPauseStopButtons(row) {
        const actions = row.querySelector('[data-kw-actions]');
        const searchBtn = actions && actions.querySelector('[data-kw-search-btn]');
        if (!actions || !searchBtn || actions.querySelector('[data-kw-pause-btn]')) return;

        const pauseBtn = document.createElement('button');
        pauseBtn.type = 'button';
        pauseBtn.setAttribute('data-kw-pause-btn', '');
        pauseBtn.className = 'px-3 py-1 text-xs bg-amber-600 hover:bg-amber-700 disabled:opacity-50 rounded-md text-white font-medium';
        pauseBtn.textContent = 'Pause';
        pauseBtn.onclick = () => pauseOrResume(pauseBtn);

        const stopBtn = document.createElement('button');
        stopBtn.type = 'button';
        stopBtn.setAttribute('data-kw-stop-btn', '');
        stopBtn.className = 'px-3 py-1 text-xs bg-red-600 hover:bg-red-700 disabled:opacity-50 rounded-md text-white font-medium';
        stopBtn.textContent = 'Stop';
        stopBtn.onclick = () => stopSearch(stopBtn);

        searchBtn.insertAdjacentElement('afterend', pauseBtn);
        pauseBtn.insertAdjacentElement('afterend', stopBtn);
    }

    function rowHasLeadName(runId) {
        const row = document.querySelector(`[data-kw-row="${runId}"]`);
        return !!row && row.dataset.hasLeadName === '1';
    }

    function rowHasProject(runId) {
        const row = document.querySelector(`[data-kw-row="${runId}"]`);
        return !!row && row.dataset.hasProject === '1';
    }

    // ── start a search ───────────────────────────────────────────────────────
    function runKeywordSearch(keywordId, keywordText, btn, currentRunId) {
        if (!extensionReady()) return;

        // 1. Ask Laravel to reuse-or-create the run for this keyword and flip it to "searching".
        fetch(`${KW_BASE}/${keywordId}/search`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        })
        .then(r => r.json().then(data => ({ ok: r.ok, data })))
        .then(({ ok, data }) => {
            if (!ok || data.ok === false) {
                alert(data.error || 'Could not start the search.');
                return;
            }

            // If the server started a BRAND NEW row, the row on screen is the old one — reload
            // once the extension accepts the job so the new row shows up.
            const isNewRun = String(data.run_id) !== String(currentRunId);
            markLocalRun(data.run_id);

            // The run is "searching" on the server now, so if the extension doesn't take the job
            // it must be released again — otherwise it would stay "Searching" forever.
            const release = (why) => postControl(data.run_id, 'abort', why).then(() => location.reload());

            // 2. Hand off to the extension: it scrapes Google, dedupes to root domains + DA,
            //    then POSTs straight to ingest_url.
            extSend({
                type: 'START_FOR_LARAVEL',
                keyword: keywordText,
                keywordId: keywordId,
                runId: data.run_id,
                ingestUrl: data.ingest_url,
                csrfToken: csrfToken(),
                // Keyword Research options (extension v1.4.0+; older versions ignore them).
                hl: data.language || '', gl: data.country || '',
                maxPages: data.max_pages || 0, mapSearch: !!data.map_search,
                // v1.5.4 slow safe mode: the "Safe mode" tick on the Keywords page (one always-on PC).
                safe: localStorage.getItem('kw_safe_mode') === '1',
            }, (response) => {
                if (chrome.runtime.lastError) {
                    alert('Could not reach the extension: ' + chrome.runtime.lastError.message);
                    release('Not started — the extension could not be reached.');
                    return;
                }
                if (!response || !response.ok) {
                    alert((response && response.message) || 'Extension did not accept the search request.');
                    release('Not started — the extension did not accept the search.');
                    return;
                }
                if (isNewRun) {
                    location.reload();
                } else {
                    setRowSearching(btn);
                }
            });
        })
        .catch(() => alert('Could not start the search.'));
    }

    // ── on load ──────────────────────────────────────────────────────────────
    document.addEventListener('DOMContentLoaded', () => {
        const rows = searchingRows();
        if (rows.length === 0) return;
        rows.forEach(row => applyRowState(row, { status: 'searching', control: row.dataset.control || '' }));
        ensurePolling();
    });

    // ── live Duration ticker ─────────────────────────────────────────────────
    // Rows that are "searching" show a running timer in their Duration cell
    // (the server renders the elapsed seconds at load time as data-elapsed; a
    // row that only just flipped to searching on this page starts from 0).
    function fmtKwDuration(s) {
        return Math.floor(s / 60) + 'm ' + (s % 60) + 's';
    }
    setInterval(() => {
        document.querySelectorAll('tr[data-status="searching"] [data-kw-duration]').forEach(td => {
            if (!td.dataset.t0) {
                td.dataset.t0 = Date.now();
                td.dataset.base = td.dataset.elapsed || 0;
                const st = td.closest('tr').querySelector('[data-kw-started]');
                if (st && st.textContent.trim() === '—') st.textContent = 'Just now';
            }
            const secs = parseInt(td.dataset.base, 10) + Math.floor((Date.now() - parseInt(td.dataset.t0, 10)) / 1000);
            td.innerHTML = '<span class="text-blue-700">' + fmtKwDuration(secs) + '</span>';
        });
    }, 1000);

    // Rows loaded later by infinite scroll can be mid-search too.
    document.addEventListener('infinite:rows-appended', () => {
        if (searchingRows().length) ensurePolling();
    });
</script>
