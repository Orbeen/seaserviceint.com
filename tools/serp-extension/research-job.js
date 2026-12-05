// Keyword Research: the research itself (suggestions → sites that rank → keywords on those sites →
// duplicates marked). One copy, run in two places: the Keyword Research page ("Find", inlined in
// keywords/research.blade.php) and this extension ("Auto", research-bg.js, so the page can be
// closed). A plain script; needs KeywordMerge (keyword-merge.js). Test: node tests/js/research-job.test.mjs
//
// S is the research (see fresh() on the page): the member's choices (seeds, hl, gl, local, parts,
// areas, map, pages, biz [{type, priority}], siteCount, ownSites, negatives) plus what is found (items,
// pri, dup, no, raw, negHits, errors, lastError, analysed).
//
// env is where it runs:
//   urls {suggest, site, known}; post(url, body) → JSON, throws on an error;
//   serp({q, page, map, hl, gl}) → {ok, links} or {ok: false, captcha, message}; null = no Google;
//   wait(failedSerpAnswer) → resolves when Google may be tried again;
//   stopped() → true after Stop; status(text); changed(siteTarget) → show / save the progress.
var ResearchJob = (() => {
const M = KeywordMerge;
const PLATFORMS = /(^|\.)(youtube|youtu|facebook|reddit|quora|pinterest|instagram|tiktok|twitter|x|linkedin|amazon|ebay|walmart|wikipedia|google|apple|yelp)\.[a-z.]+$/;
const sleep = ms => new Promise(r => setTimeout(r, ms));
const domain = u => new URL(u).hostname.replace(/^www\./, '');
let lastLoad = 0;

// Local rule: every search carries the location ("near me" means nothing to a scraper).
const localQuery = (S, q) => M.withLocation(q, S.parts || (S.local ? [S.local] : []));

// Negative keywords: a phrase that has every word of one of them ("cat" also catches "cats") is left out.
function negative(S, phrase) {
    if (!S.negatives || !S.negatives.length) return false;
    const have = new Set(M.words(phrase).map(M.stem));
    return S.negatives.some(n => { const w = M.words(n).map(M.stem); return w.length > 0 && w.every(x => have.has(x)); });
}

function add(S, phrase, source, needSeed) {
    phrase = String(phrase).replace(/\s+/g, ' ').trim();
    if (!phrase || phrase.length > 80 || phrase.split(' ').length > 12 || (!S.local && /near me|near by|nearby/i.test(phrase))) return false;
    if (needSeed && !M.relevant(phrase, S.seeds)) return false;
    if (negative(S, phrase)) { S.negHits = (S.negHits || 0) + 1; return false; }
    S.raw++;
    const k = phrase.toLowerCase(), it = Object.hasOwn(S.items, k) ? S.items[k] : (S.items[k] = { phrase, sources: [] });
    if (!it.sources.includes(source)) it.sources.push(source);
    return true;
}

const fail = (S, e) => { S.errors++; S.lastError = e.message; };

async function suggestions(S, env) {
    const mods = S.hl === 'en' ? [...'abcdefghijklmnopqrstuvwxyz'].map(l => s => s + ' ' + l).concat(['how', 'what', 'best', 'why', 'for', 'vs'].map(w => s => w + ' ' + s))
        : S.hl === 'bn' ? [...'কখগচতদনপবমরলশস'].map(l => s => s + ' ' + l).concat(['কিভাবে', 'কেন'].map(w => s => w + ' ' + s)) : [];
    const steps = S.seeds.flatMap(s => ['google', 'youtube', 'trends', 'amazon', 'wikipedia'].flatMap(src => {
        const L = S.local ? s + ' ' + S.local : s;
        return (src === 'google' ? [...(S.local ? [s + ' near me', s + ' in ' + S.local] : []), L, ...mods.map(m => m(L))] : [L]).map(term => ({ source: src, term }));
    }));
    for (let i = 0; i < steps.length && !env.stopped(); i++) {
        env.status('Suggestion ' + (i + 1) + '/' + steps.length + ': ' + steps[i].source + ' — ' + steps[i].term);
        try { (await env.post(env.urls.suggest, { ...steps[i], hl: S.hl, gl: S.gl })).phrases.forEach(p => add(S, p, steps[i].source, ['trends', 'wikipedia'].includes(steps[i].source))); } catch (e) { fail(S, e); }
        env.changed(); await sleep(700);
    }
}

// One Google results page, 4-9 s apart like the normal search. A failed page waits (env.wait).
async function google(S, env, q, page, map) {
    while (!env.stopped()) {
        const wait = lastLoad + 4000 + Math.random() * 5000 - Date.now();
        if (wait > 0) await sleep(wait);
        if (env.stopped()) break;
        const r = await env.serp({ q, page, map: !!map, hl: S.hl, gl: S.gl });
        lastLoad = Date.now();
        if (r.ok) return r.links || [];
        await env.wait(r);
    }
    return [];
}

// Sites that rank for the keywords (seeds first, then the best found keywords), up to the number asked.
async function collectSites(S, env) {
    const targets = new Set(S.ownSites || []);
    const limit = (S.siteCount || 0) + targets.size; // the member's own sites are always read; the number asked is for Google's
    if (!env.serp) return [...targets];
    const queries = [...new Set([...S.seeds, ...M.merge(Object.values(S.items)).sort((a, b) => b.sources.length - a.sources.length).map(i => i.phrase)])].slice(0, 40);
    for (const q of queries) {
        if (env.stopped() || targets.size >= limit) break;
        const gq = localQuery(S, q);
        for (let p = 0; p < S.pages && !env.stopped() && targets.size < limit; p++) {
            env.status('Finding sites: ' + gq + ' — page ' + (p + 1));
            const links = await google(S, env, gq, p, false);
            if (!links.length) break;
            for (const u of links) { let d; try { d = domain(u); } catch (e) { continue; } if (!PLATFORMS.test(d) && targets.size < limit) targets.add(d); }
            env.changed(targets.size);
        }
    }
    return [...targets];
}

async function analyse(S, env, targets) {
    for (let i = 0; i < targets.length && !env.stopped(); i++) {
        env.status('Reading keywords from site ' + (i + 1) + '/' + targets.length + ': ' + targets[i]);
        try {
            const d = await env.post(env.urls.site, { site: targets[i] });
            let n = 0;   // at most 300 per site (30 until 3 Dec 2026, before the whole site was read)
            for (const f of d.found) { if (n >= 300) break; let host; try { host = domain(f.url); } catch (e) { host = targets[i]; } if (add(S, f.phrase, host, true)) n++; }
        } catch (e) { fail(S, e); }
        S.analysed++; env.changed(targets.length);
    }
}

// Duplicates: keywords searched before or already in Keywords (any project) are left out of the list.
// The merged spellings count too: "dog trainers" searched before also drops "dog trainer".
async function checkKnown(S, env) {
    const all = M.merge(Object.values(S.items));
    if (!all.length) return;
    const spellings = i => [i.phrase, ...i.variants].map(p => localQuery(S, p));
    try {
        const known = new Set((await env.post(env.urls.known, { keywords: all.flatMap(spellings) })).known.map(k => k.toLowerCase()));
        S.dup = {};
        all.forEach(i => { if (spellings(i).some(p => known.has(p.toLowerCase()))) S.dup[i.phrase.toLowerCase()] = 1; });
    } catch (e) { fail(S, e); }
}

async function run(S, env) {
    await suggestions(S, env);
    for (const s of S.seeds) for (const a of S.areas || []) add(S, s + ' in ' + a, 'area');
    // Business types are searched as they are (the location is added when queued), priority 1 first.
    for (const b of S.biz || []) if (add(S, b.type, 'business')) S.pri[b.type.toLowerCase()] = b.priority;
    env.changed();
    await analyse(S, env, await collectSites(S, env));
    await checkKnown(S, env);
}

// Queue order: seed/suggestion keywords first, then business types by priority.
const order = (S, items) => [...items].sort((a, b) => (S.pri[a.phrase.toLowerCase()] || 0) - (S.pri[b.phrase.toLowerCase()] || 0));

// What "Add to Keywords" sends: merged, without duplicates and "Exclude" ticks, as searched.
const queue = S => order(S, M.merge(Object.values(S.items)).filter(i => !S.dup[i.phrase.toLowerCase()] && !S.no[i.phrase.toLowerCase()]))
    .map(i => localQuery(S, i.phrase));

return { run, localQuery, order, queue };
})();
