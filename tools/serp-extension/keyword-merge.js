// Keyword Research: free (no AI) merging of near-identical keywords and topic grouping. English rules;
// other languages only get exact-word merging. A plain script (no import/export) so that both the
// Keyword Research page (inlined, keywords/research.blade.php) and this extension (importScripts,
// for the "Auto" research in research-bg.js) run the same code. Test: node tests/js/keyword-merge.test.mjs
var KeywordMerge = (() => {
const FILLER = new Set('a an the to for of in at on and or your my you i is are do does how what why when where which can should best top guide by'.split(' '));

function stem(w) {
  if (!/^[a-z]+$/.test(w)) return w;
  if (w.length > 4 && w.endsWith('ies')) return w.slice(0, -3) + 'y';
  if (w.length > 3 && w.endsWith('s') && !w.endsWith('ss')) w = w.slice(0, -1);
  if (w.length > 5 && w.endsWith('ing')) w = w.slice(0, -3).replace(/([bdgmnprt])\1$/, '$1');
  return w;
}

const words = s => s.toLowerCase().replace(/[^\p{L}\p{M}\p{N}]+/gu, ' ').split(' ').filter(Boolean);

function key(s) {
  const all = words(s), kept = all.filter(w => !FILLER.has(w) && !/^20\d\d$/.test(w));
  return [...new Set((kept.length ? kept : all).map(stem))].sort().join(' ');
}

// items: [{phrase, sources: []}] -> one entry per meaning key, most-sourced then shortest phrase wins.
function merge(items) {
  const map = new Map();
  const better = [...items].sort((a, b) => b.sources.length - a.sources.length || a.phrase.length - b.phrase.length);
  for (const it of better) {
    const k = key(it.phrase);
    if (!k) continue;
    const m = map.get(k);
    if (!m) map.set(k, { key: k, phrase: it.phrase, sources: new Set(it.sources), variants: [] });
    else { m.variants.push(it.phrase); it.sources.forEach(s => m.sources.add(s)); }
  }
  return [...map.values()].map(m => ({ ...m, sources: [...m.sources] }));
}

// Topic groups: rare shared words weigh more than common ones (IDF cosine); seed words are ignored.
function topics(list, seeds, threshold = 0.45) {
  const seedStems = new Set(seeds.flatMap(s => words(s).map(stem)));
  const vecs = list.map(i => i.key.split(' ').filter(w => !seedStems.has(w)));
  const df = {};
  vecs.forEach(v => v.forEach(w => df[w] = (df[w] || 0) + 1));
  const idf = w => Math.log(1 + list.length / df[w]);
  const norm = v => Math.sqrt(v.reduce((n, w) => n + idf(w) ** 2, 0));
  const sim = (a, b) => a.reduce((n, w) => n + (b.includes(w) ? idf(w) ** 2 : 0), 0) / (norm(a) * norm(b) || 1);
  const groups = [], core = [];
  const order = list.map((_, i) => i).sort((a, b) => vecs[a].length - vecs[b].length);
  for (const i of order) {
    if (!vecs[i].length) { core.push(list[i]); continue; }
    let best, score = threshold;
    for (const g of groups) { const s = sim(vecs[i], g.vec); if (s >= score) { best = g; score = s; } }
    if (best) best.rows.push(list[i]); else groups.push({ vec: vecs[i], name: list[i].phrase, rows: [list[i]] });
  }
  const out = groups.filter(g => g.rows.length > 1).sort((a, b) => b.rows.length - a.rows.length);
  const single = groups.filter(g => g.rows.length === 1).flatMap(g => g.rows);
  if (core.length) out.unshift({ name: 'Main keyword', rows: core });
  if (single.length) out.push({ name: 'Single topics', rows: single });
  return out;
}

// A phrase taken from a site must share two seed words (one if the seed has only one).
function relevant(phrase, seeds) {
  const have = new Set(words(phrase).map(stem));
  return seeds.some(s => {
    const need = [...new Set(words(s).filter(w => !FILLER.has(w)).map(stem))];
    return need.filter(w => have.has(w)).length >= Math.min(2, need.length || 1);
  });
}

// Local search: the keyword as it is searched. Each part of the location (place, state) is
// added unless the keyword already has it as a whole name: "new puppy" still gets "New York".
function withLocation(q, parts) {
    if (!parts.length) return q;
    q = q.replace(/\bnear (me|by)\b|\bnearby\b/gi, ' ').replace(/\s+/g, ' ').trim();
    // Punctuation does not count: "austin, texas" already has Texas.
    const flat = s => ' ' + s.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim() + ' ';
    const has = flat(q);
    return [q, ...parts.filter(p => !has.includes(flat(p)))].join(' ');
}

return { stem, words, key, merge, topics, relevant, withLocation };
})();
