/* .MOV → .MP4 off the main thread (a module worker; App.movToMp4 in chunk-upload.js starts it).
   in:  {type: 'convert', id, file, opts}   {type: 'cancel', id}   {type: 'sweep', age}
   out: {type: 'ready'}   {type: 'progress', id, p}   {type: 'done', id, result}   {type: 'error', id, code, message} */
// The core is imported with this worker's own ?v= so a deploy never pairs a fresh worker with a cached core.
const core = import('./mov-convert-core.js' + self.location.search);

const jobs = new Map();
self.onmessage = async (ev) => {
  const m = ev.data || {};
  if (m.type === 'cancel') { const j = jobs.get(m.id); if (j && j.cancel) j.cancel(); return; }
  let mod;
  try { mod = await core; } catch (e) {
    if (m.type === 'convert') self.postMessage({ type: 'error', id: m.id, code: 'unsupported', message: 'The converter did not load (' + (e && e.message || e) + ')' });
    return;
  }
  if (m.type === 'sweep') { mod.sweepOpfs(m.age || 6 * 3600 * 1000, m.keep || '').then((n) => self.postMessage({ type: 'swept', n })); return; }
  if (m.type !== 'convert') return;
  const signal = {};
  jobs.set(m.id, signal);
  let last = -1;
  mod.convertMov(m.file, Object.assign({}, m.opts || {}, {
    signal,
    onProgress: (p) => { const r = Math.floor(p * 1000); if (r !== last) { last = r; self.postMessage({ type: 'progress', id: m.id, p }); } }
  })).then((result) => {
    jobs.delete(m.id);
    self.postMessage({ type: 'done', id: m.id, result });
  }, (e) => {
    jobs.delete(m.id);
    self.postMessage({ type: 'error', id: m.id, code: (e && e.code) || 'failed', message: String((e && (e.detail || e.message)) || e) });
  });
};
self.postMessage({ type: 'ready' });
