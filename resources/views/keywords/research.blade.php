@extends('layouts.app')
@section('title', 'Keyword Research')

{{-- 1-5 seed keywords -> many keywords (suggestions, ranking sites, local areas) -> near-identical ones merged ->
     added to the Keywords list. The research lives in this browser until it is added. --}}
@section('content')
@include('partials._serp-extension')
<div class="mb-4 flex items-center justify-between"><h1 class="text-xl font-semibold">Keyword Research</h1><a href="{{ route('keywords.index') }}" class="text-sm text-sky-700 underline">&larr; Keywords</a></div>
<style>
    .kr-card{background:#fff;border:1px solid #e5e7eb;border-radius:.5rem;padding:1rem;margin-bottom:1rem}
    .kr-card h2{font-size:.95rem;font-weight:600;color:#111827;margin-bottom:.6rem}
    .kr-row{display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;margin-top:.5rem;font-size:.875rem;color:#374151}
    .kr-in{background:#fff;border:1px solid #d1d5db;border-radius:.375rem;padding:.45rem .6rem;font-size:.875rem;color:#111827}
    .kr-num{width:5.5rem}
    .kr-btn{padding:.5rem 1rem;border-radius:.375rem;font-size:.875rem;font-weight:500;background:#059669;color:#fff}
    .kr-btn:hover{background:#047857}.kr-btn:disabled,.kr-alt:disabled{opacity:.5;cursor:default}
    .kr-alt{padding:.5rem 1rem;border-radius:.375rem;font-size:.875rem;background:#fff;color:#374151;border:1px solid #d1d5db}
    .kr-mut{font-size:.75rem;color:#6b7280}.kr-warn{font-size:.75rem;color:#b45309}
    .kr-stats{display:flex;flex-wrap:wrap;gap:.6rem}.kr-stat{border:1px solid #e5e7eb;border-radius:.5rem;padding:.4rem .8rem;min-width:6rem;font-size:.75rem;color:#6b7280}
    .kr-stat b{display:block;font-size:1.2rem;color:#111827}
    .kr-groups summary{cursor:pointer;font-weight:600;font-size:.875rem;padding:.35rem 0}
    .kr-groups table{width:100%;font-size:.8rem}.kr-groups td{border-bottom:1px solid #f3f4f6;padding:.25rem .5rem;vertical-align:top}
    #krCountryList{position:absolute;left:0;top:calc(100% + 4px);z-index:20;background:#fff;border:1px solid #d1d5db;border-radius:.375rem;max-height:15rem;overflow:auto;min-width:15rem;box-shadow:0 4px 12px rgba(0,0,0,.12)}
    #krCountryList div{padding:.35rem .6rem;cursor:pointer;font-size:.875rem}#krCountryList div:hover{background:#ecfdf5}
</style>

@if($errors->any())
<div class="kr-card" style="border-color:#fca5a5;color:#b91c1c;font-size:.875rem">{{ $errors->first() }}</div>
@endif

<div class="kr-card">
    <h2>1. Seed keywords</h2>
    <div style="display:flex;gap:.75rem;flex-wrap:wrap">
        <textarea id="krSeeds" rows="3" class="kr-in" style="flex:1;min-width:16rem" aria-label="Seed keywords" placeholder="Up to 5, one per line, e.g. ship management company"></textarea>
        <textarea id="krNeg" rows="3" class="kr-in" style="flex:1;min-width:16rem" aria-label="Negative keywords" placeholder="Negative keywords (optional): one per line, e.g. free, jobs, cat. Keywords with these words are left out."></textarea>
    </div>
    <div class="kr-row">
        <label>Language
            <select id="krHl" class="kr-in">
                <option value="en">English</option><option value="bn">Bengali</option><option value="hi">Hindi</option><option value="es">Spanish</option><option value="fr">French</option>
                <option value="de">German</option><option value="pt">Portuguese</option><option value="it">Italian</option><option value="nl">Dutch</option><option value="ar">Arabic</option>
            </select>
        </label>
        <label>Country
            <span style="position:relative;display:inline-block">
                <input type="text" id="krCountry" class="kr-in" value="Greece" placeholder="Type or choose" autocomplete="off" aria-label="Country">
                <div id="krCountryList" role="listbox" aria-label="Countries" hidden></div>
            </span>
        </label>
        <label>Sites to read <input type="number" id="krSiteCount" class="kr-in kr-num" value="10" min="0" max="200"></label>
        <label>Pages <input type="number" id="krPages" class="kr-in kr-num" value="10" min="1" max="10"></label>
    </div>

    <div class="kr-row"><label><input type="checkbox" id="krLocal"> <b>Local search</b></label></div>
    <div id="krLocalBox" hidden>
        <div class="kr-row">
            <label>State <select id="krState" class="kr-in"></select></label>
            <label>Location <select id="krPlace" class="kr-in"></select></label>
            <label><input type="checkbox" id="krMap" checked> Map search</label>
            <label>Max areas <input type="number" id="krAreaMax" class="kr-in kr-num" value="200" min="1" max="200"></label>
            <span class="kr-mut" id="krAreaNote"></span>
        </div>
        <textarea id="krAreas" rows="4" class="kr-in w-full" style="margin-top:.5rem" aria-label="Areas"
                  placeholder="Areas multiplied with each seed keyword, one per line. Filled from the State / Location choice; add or remove lines (e.g. Agrabad)."></textarea>
        <p class="kr-mut" style="margin-top:.5rem">Local rules: keywords are looked up with the location (and "near me"); every area adds "keyword in area"; every search carries the location.</p>
    </div>

    <details style="margin-top:.5rem"><summary class="kr-mut" style="cursor:pointer">Own sites (optional)</summary>
        <textarea id="krSites" rows="3" class="kr-in w-full" placeholder="One site per line" aria-label="Your own sites"></textarea></details>

    <div class="kr-row">
        <button type="button" id="krGo" class="kr-btn">Find</button>
        <button type="button" id="krStop" class="kr-alt" disabled>Stop</button>
        <button type="button" id="krResume" class="kr-alt" hidden>Resume</button>
        <button type="button" id="krReset" class="kr-alt">Reset</button>
        <span class="kr-mut" id="krExt">Checking the extension…</span>
    </div>
</div>

<div class="kr-card">
    <h2>Progress</h2>
    <div class="kr-stats" id="krStats"></div>
    <div class="kr-mut" id="krStatus" role="status" style="margin-top:.5rem"></div>
</div>

<div class="kr-card">
    <h2>2. Keywords found</h2>
    <div class="kr-mut" style="margin-top:.6rem">Near-identical keywords are merged. Tick "Exclude" on a keyword or a group to leave it out of the search.</div>
    <div class="kr-groups" id="krGroups" style="margin-top:.3rem"></div>
    <div class="kr-warn" id="krDup" style="margin-top:.6rem"></div>
    <form method="POST" action="{{ route('keywords.store') }}" id="krQueue" style="position:sticky;bottom:0;margin-top:.8rem;padding:.7rem .8rem;background:#ecfdf5;border:2px solid #059669;border-radius:.6rem">
        @csrf
        <input type="hidden" name="from_research" value="1">
        <input type="hidden" name="language"><input type="hidden" name="country"><input type="hidden" name="max_pages"><input type="hidden" name="map_search">
        <textarea name="keywords" hidden></textarea>
        <div class="kr-row">
            <button type="submit" id="krSend" class="kr-btn" style="font-size:1rem;padding:.6rem 1.4rem" disabled>Add to Keywords</button>
            <button type="button" id="krCsv" class="kr-alt">CSV</button>
        </div>
        <div class="kr-mut" id="krEta" style="margin-top:.4rem"></div>
    </form>
</div>

{{-- The merge rules and the research itself live in the extension folder, so the extension's "Auto"
     mode runs the very same code (tools/serp-extension/research-job.js). --}}
<script>
{!! file_get_contents(base_path('tools/serp-extension/keyword-merge.js')) !!}
{!! file_get_contents(base_path('tools/serp-extension/research-job.js')) !!}
</script>
<script type="module">
const { merge, topics } = KeywordMerge;

const $ = id => document.getElementById(id);
const URLS = { suggest: @json(route('keywords.research.suggest')), site: @json(route('keywords.research.site')), geo: @json(route('keywords.research.geo')), known: @json(route('keywords.research.known')) };
const MIN_EXT = '1.4.0';
const el = (tag, text) => Object.assign(document.createElement(tag), { textContent: text });
const opt = (text, value = text) => Object.assign(el('option', text), { value });

const fresh = () => ({ seeds: [], local: '', areas: [], map: false, pri: {}, no: {}, dup: {}, hl: 'en', gl: 'us', country: 'United States', pages: 5, raw: 0, errors: 0, items: {}, analysed: 0 });
let S;
try { S = JSON.parse(localStorage.getItem('kwResearch') || 'null'); } catch (e) { S = null; }
S = S && S.items ? S : fresh();
const save = () => { try { localStorage.setItem('kwResearch', JSON.stringify(S)); } catch (e) { /* storage full: the research still works until the page is closed */ } };
let busy = false, stopped = false, hasExt = false, extVer = '', resumeFn = null, list = [];

const status = (t, warn) => { $('krStatus').textContent = t; $('krStatus').className = warn ? 'kr-warn' : 'kr-mut'; };
const post = (url, body) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('#krQueue input[name=_token]').value }, body: JSON.stringify(body) })
    .then(async r => { const d = await r.json().catch(() => ({})); if (!r.ok) throw new Error(d.error || d.message || 'HTTP ' + r.status); return d; });

// ── SERP Scrapper extension (reads Google in the member's own browser) ──────────────────────
const ask = (msg, ms = 45000) => new Promise(done => {
    if (typeof chrome === 'undefined' || !chrome.runtime || !chrome.runtime.sendMessage) return done({ error: 'The SERP Scrapper extension is not installed.' });
    const t = setTimeout(() => done({ error: 'The extension did not answer.' }), ms);
    extSend(msg, res => { void chrome.runtime.lastError; clearTimeout(t); done(res || { error: 'The extension did not answer.' }); });
});
const newer = (a, b) => { const x = String(a).split('.').map(Number), y = String(b).split('.').map(Number); for (let i = 0; i < 3; i++) if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0); return true; };
const checkExt = () => ask({ type: 'GET_VERSION' }, 2500).then(r => {
    extVer = r && r.ok ? r.version : '';
    hasExt = !!(extVer && newer(extVer, MIN_EXT));
    $('krExt').textContent = hasExt ? 'Extension ready ✔' : (r && r.ok ? 'Update the SERP Scrapper extension to ' + MIN_EXT + ' (chrome://extensions → Reload)' : 'SERP Scrapper extension not found') + ': sites will not be read from Google.';
    $('krExt').className = hasExt ? 'kr-mut' : 'kr-warn';
});

// Where the research runs when started here (see research-job.js for what each part does).
const pageEnv = () => ({
    urls: URLS, post,
    serp: hasExt ? m => ask({ type: 'RESEARCH_SERP', ...m }) : null,
    wait: async r => {
        status(r.captcha ? 'Google shows a CAPTCHA. Solve it in the opened tab, then press Resume.' : (r.message || r.error || 'The search did not work') + ' Press Resume to try again.', true);
        $('krResume').hidden = false;
        await new Promise(res => resumeFn = res);
        $('krResume').hidden = true;
    },
    stopped: () => stopped,
    status: t => status(t),
    changed: n => { render(n); save(); },
});
const localQuery = q => ResearchJob.localQuery(S, q);

async function run(job) {
    if (busy) return;
    busy = true; stopped = false; render();
    try { await job(); } catch (e) { status('Problem: ' + e.message, true); }
    busy = false; save(); render();
}

$('krGo').onclick = () => run(async () => {
    const seeds = $('krSeeds').value.split('\n').map(s => s.replace(/\s+/g, ' ').trim().slice(0, 80)).filter(Boolean).slice(0, 5);
    if (!seeds.length) return status('Enter a seed keyword.', true);
    if (!fixCountry()) return status('No country called "' + country() + '". Choose one from the list.', true);
    await checkExt();
    if (Object.keys(S.items).length && !confirm('This clears the current research and starts a new one. Continue?')) return;
    const local = $('krLocal').checked ? locName() : '';
    S = { ...fresh(), seeds, local, parts: local ? [$('krPlace').value, $('krState').value ? clean($('krState').value) : country()].filter(Boolean) : [], areas: local ? areaLines().slice(0, areaMax()) : [], map: !!local && $('krMap').checked,
        hl: $('krHl').value, gl: ISO[country().toLowerCase()], country: country(), pages: Math.min(10, Math.max(1, +$('krPages').value || 5)) };
    S.negatives = $('krNeg').value.split('\n').map(s => s.replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 200);
    S.biz = [];
    S.siteCount = Math.min(200, Math.max(0, +$('krSiteCount').value || 0));
    S.ownSites = $('krSites').value.split('\n').map(s => s.trim()).filter(Boolean).slice(0, 200);
    const limit = S.siteCount;
    await ResearchJob.run(S, pageEnv());
    status((stopped ? 'Stopped.' : 'Research finished.') + (hasExt || !limit ? '' : ' No sites were read from Google (extension missing or old).'), !hasExt && !!limit);
});
$('krStop').onclick = () => { stopped = true; resumeFn?.(); };
$('krResume').onclick = () => resumeFn?.();
$('krReset').onclick = () => { if (!busy && confirm('Clear all results?')) { S = fresh(); save(); status(''); render(); } };

const ordered = () => ResearchJob.order(S, list);

function render(targetCount) {
    // S.no: keywords the member ticked as "not wanted"; they stay visible but are not queued.
    const found = merge(Object.values(S.items)), dup = found.filter(i => S.dup[i.phrase.toLowerCase()]), all = found.filter(i => !S.dup[i.phrase.toLowerCase()]), out = i => !!S.no[i.phrase.toLowerCase()];
    const drop = (rows, on) => { rows.forEach(i => on ? S.no[i.phrase.toLowerCase()] = 1 : delete S.no[i.phrase.toLowerCase()]); save(); render(targetCount); };
    const box = (label, on, rows) => { const c = el('input', ''); c.type = 'checkbox'; c.checked = on; c.title = c.ariaLabel = label; c.onclick = e => e.stopPropagation(); c.onchange = () => drop(rows, c.checked); return c; };
    list = all.filter(i => !out(i));
    const total = Object.keys(S.items).length;
    const stats = [['Found (raw)', S.raw], ['Different', total], ['After merge', found.length], ['Duplicates', dup.length + (found.length ? ' (' + Math.round(dup.length / found.length * 100) + '%)' : '')], ['Negative', S.negHits || 0], ['Not wanted', all.length - list.length], ['Sites read', S.analysed + (targetCount ? '/' + targetCount : '')], ['Errors', S.errors + (S.errors && S.lastError ? ' — last: ' + String(S.lastError).slice(0, 90) : '')]];
    $('krStats').replaceChildren(...stats.map(([k, v]) => { const d = el('div', k); d.className = 'kr-stat'; d.append(el('b', v)); return d; }));
    const open = new Set([...document.querySelectorAll('#krGroups details[open]')].map(d => d.dataset.g));
    $('krGroups').replaceChildren(...topics(all, [...S.seeds, S.local || '', ...(S.areas || [])]).map(g => {
        const d = el('details', ''); d.dataset.g = g.name; d.open = open.has(g.name);
        const sum = el('summary', ' ' + g.name + ' (' + g.rows.length + ')'); const lab = el('label', 'Exclude '); lab.style.cssText = 'float:right;font-weight:400'; lab.onclick = e => e.stopPropagation(); lab.append(box('Exclude this whole group from search', g.rows.every(out), g.rows)); sum.append(lab); d.append(sum);
        const t = el('table', '');
        g.rows.forEach(i => { const tr = t.insertRow(); if (out(i)) tr.style.cssText = 'text-decoration:line-through;opacity:.55'; tr.insertCell().textContent = i.phrase; tr.insertCell().textContent = i.sources.slice(0, 4).join(', '); const c = tr.insertCell(); c.className = 'kr-mut'; c.textContent = i.variants.length ? 'merged: ' + i.variants.join(' | ') : ''; const x = tr.insertCell(); x.style.textAlign = 'center'; x.append(box('Exclude from search', out(i), [i])); });
        const th = t.createTHead().insertRow(); ['Keyword', 'Found in', '', 'Exclude from search'].forEach(h => th.append(el('th', h))); th.lastChild.style.cssText = 'text-align:center;white-space:nowrap;width:1%';
        d.append(t); return d;
    }));
    const dd = el('details', ''); const pct = found.length ? Math.round(dup.length / found.length * 100) : 0;
    dd.append(el('summary', dup.length + ' of ' + found.length + ' keyword(s) (' + pct + '%) are duplicates (searched before or already in Keywords) and are not included.'), el('div', dup.map(i => localQuery(i.phrase)).join(', ')));
    $('krDup').replaceChildren(...(dup.length ? [dd] : []));
    const perKw = (+S.pages || 5) + (S.map ? 1 : 0), mins = Math.round(list.length * perKw * 8 / 60);
    $('krEta').textContent = list.length ? list.length + ' keyword(s) × ' + S.pages + ' page(s)' + (S.map ? ' + map' : '') + (S.local ? ', location "' + S.local + '"' : '') + ': about ' + (mins >= 90 ? Math.round(mins / 60) + ' hours' : mins + ' minutes') + ' of searching. They go to the Keywords page; Auto-run searches them one by one.' : '';
    $('krSend').textContent = 'Add to Keywords' + (list.length ? ' (' + list.length + ')' : '');
    $('krGo').disabled = $('krReset').disabled = busy; $('krStop').disabled = !busy; $('krSend').disabled = busy || !list.length;
}

$('krQueue').onsubmit = e => {
    if (busy || !list.length) { e.preventDefault(); return; }
    if (list.length > 3000) { e.preventDefault(); alert('Too many keywords (' + list.length + '). At most 3,000 can be added at one time: tick "Exclude" on some groups, add the rest later.'); return; }
    const f = e.target;
    f.keywords.value = ResearchJob.queue(S).join('\n');
    f.language.value = S.hl; f.country.value = S.gl; f.max_pages.value = S.pages; f.map_search.value = S.map ? 1 : 0;
    setTimeout(() => $('krSend').disabled = true); // a second click must not queue the list twice
};
const cell = s => '"' + String(s).replace(/^[=+\-@\t\r]/, "'$&").replace(/"/g, '""') + '"';
$('krCsv').onclick = () => Object.assign(document.createElement('a'), { download: 'keywords.csv', href: URL.createObjectURL(new Blob(['﻿' + [['keyword', 'search as', 'sources', 'merged'], ...ordered().map(i => [i.phrase, localQuery(i.phrase), i.sources.join(' '), i.variants.join(' | ')])].map(r => r.map(cell).join(',')).join('\n')], { type: 'text/csv' })) }).click();

// ── Country: type or choose; loose names ("USA", "United state of America") are corrected ──────
const ISO = { greece: 'gr', 'united states': 'us', 'united kingdom': 'gb', canada: 'ca', australia: 'au', bangladesh: 'bd', india: 'in' };
const NAME = { greece: 'Greece', 'united states': 'United States', 'united kingdom': 'United Kingdom', canada: 'Canada', australia: 'Australia', bangladesh: 'Bangladesh', india: 'India' };
const ALIAS = { usa: 'united states', us: 'united states', america: 'united states', uk: 'united kingdom', britain: 'united kingdom', 'great britain': 'united kingdom', england: 'united kingdom', uae: 'united arab emirates' };
const geo = (path, body) => post(URLS.geo, { path, ...body }).then(d => d.data);
const country = () => $('krCountry').value.trim();
geo('iso', {}).then(d => d.forEach(c => { if (/^[A-Za-z]{2}$/.test(c.Iso2 || '')) { ISO[c.name.toLowerCase()] = c.Iso2.toLowerCase(); NAME[c.name.toLowerCase()] = c.name; } }), () => {});
function fixCountry() {
    const cw = s => s.toLowerCase().replace(/[^\p{L} ]/gu, ' ').split(' ').filter(w => w && !['of', 'the', 'and'].includes(w)).map(w => w.replace(/s$/, ''));
    const raw = country().toLowerCase().replace(/\./g, ''), mine = cw(raw);
    let best = Object.hasOwn(ISO, raw) ? raw : (Object.hasOwn(ALIAS, raw) ? ALIAS[raw] : ''), score = 0.59;
    if (!best && mine.length) for (const n of Object.keys(ISO)) {
        const nw = cw(n), s = n.startsWith(raw) ? 0.9 : nw.filter(w => mine.includes(w)).length / nw.length;
        if (s > score) { best = n; score = s; }
    }
    if (!best || !Object.hasOwn(ISO, best)) return false;
    $('krCountry').value = NAME[best];
    return true;
}
function showCountries(all) {
    const f = all ? '' : country().toLowerCase();
    const names = Object.values(NAME).sort().filter(n => n.toLowerCase().includes(f));
    $('krCountryList').replaceChildren(...names.map(n => { const d = el('div', n); d.setAttribute('role', 'option'); d.onmousedown = e => { e.preventDefault(); $('krCountry').value = n; $('krCountryList').hidden = true; $('krCountry').onchange(); }; return d; }));
    $('krCountryList').hidden = !names.length;
}
$('krCountry').onfocus = $('krCountry').onclick = () => { $('krCountry').select(); showCountries(true); };
$('krCountry').oninput = () => showCountries(false);
$('krCountry').onblur = () => { $('krCountryList').hidden = true; };
$('krCountry').onchange = () => { if (fixCountry()) { status(''); loadStates(); } else status('No country called "' + country() + '". Choose one from the list.', true); };

// ── Local search: no state = whole country; state + All = whole state; one location = that place ──
let STATES = [];
const clean = s => s.replace(/ (Division|District|State|Province)$/, '');
const tidy = a => [...new Set(a.map(x => x.normalize('NFD').replace(/\p{M}/gu, '').replace(/’/g, "'")))].filter(x => !/ County$|\(historical\)/.test(x));
const locName = () => (($('krPlace').value ? $('krPlace').value + ' ' : '') + ($('krState').value ? clean($('krState').value) : country())).slice(0, 80);
const areaLines = () => [...new Set($('krAreas').value.split('\n').map(s => s.replace(/\s+/g, ' ').trim().slice(0, 40)).filter(Boolean))];
const areaMax = () => Math.min(200, Math.max(1, +$('krAreaMax').value || 200));
const areaNote = () => { const n = areaLines().length; $('krAreaNote').textContent = n ? n + ' area(s), the first ' + Math.min(n, areaMax()) + ' will be used.' : ''; };
const setAreas = a => { $('krAreas').value = a.join('\n'); areaNote(); };
async function loadStates() {
    if (!$('krLocal').checked) return;
    $('krState').replaceChildren(opt('Loading…', ''));
    try { STATES = (await geo('states', { country: country() })).states.map(s => s.name); } catch (e) { STATES = []; }
    $('krState').replaceChildren(opt('All (whole country)', ''), ...STATES.map(s => opt(s)));
    loadAreas();
}
async function loadAreas() {
    const st = $('krState').value;
    $('krPlace').replaceChildren(opt('All', ''));
    if (!st) return setAreas(tidy(STATES.map(clean)));
    $('krAreaNote').textContent = 'Loading areas…';
    let cities = [];
    try { cities = tidy(await geo('state/cities', { country: country(), state: st })); } catch (e) { /* the member can type areas by hand */ }
    $('krPlace').replaceChildren(opt('All (whole state)', ''), ...cities.map(c => opt(c)));
    setAreas(cities);
}
$('krLocal').onchange = () => { $('krLocalBox').hidden = !$('krLocal').checked; loadStates(); };
$('krState').onchange = loadAreas;
$('krPlace').onchange = () => setAreas($('krPlace').value ? [] : [...$('krPlace').options].slice(1).map(o => o.value));
$('krAreas').oninput = $('krAreaMax').oninput = areaNote;

// ── Start: show a saved research again (the State / Location choice is not kept) ────────────
if (S.seeds.length) { $('krSeeds').value = S.seeds.join('\n'); $('krNeg').value = (S.negatives || []).join('\n'); $('krHl').value = S.hl; $('krCountry').value = S.country || 'Greece'; }
// Pages always starts at 10 (the most a search reads); a bigger number is brought back to 10.
$('krPages').onchange = () => { $('krPages').value = Math.min(10, Math.max(1, +$('krPages').value || 10)); };
S.pri = S.pri || {}; S.no = S.no || {}; S.dup = S.dup || {};
render(); checkExt(); loadStates();
</script>
@endsection
