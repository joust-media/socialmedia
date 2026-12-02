/* =====================================================================
   .MOV → .MP4 in the browser (an ES module; run by mov-convert-worker.js, or on the page when module workers are
   missing). Driven by App.movToMp4 in chunk-upload.js — nothing here touches the DOM.

     convertMov(file, {onProgress(fraction 0..1), forceReencode, store: 'auto' | 'memory' | 'opfs', opfsAbove})
       → Promise({blob, mode: 'remux' | 'reencode', video: [codec], audio: [codec], bytes, store, opfsName})
       → rejects Error with .code: not-quicktime | no-video | video-codec | audio-codec | discarded | invalid-output
         | canceled | failed (and .detail)

   1. Lossless remux (the common case: iPhone / camera H.264 or HEVC + AAC): the encoded packets are copied as they
      are into a fresh ISO-BMFF MP4 (ftyp isom, moov up front, avc1 / hvc1 sample entries, rotation kept as the track
      matrix). No decoding, no quality loss; needs no WebCodecs at all.
   2. Re-encode (anything an MP4 can't hold or a browser can't play — ProRes, PCM / ALAC audio …): WebCodecs decodes
      and encodes H.264 video / AAC audio; a track that is already fine is still copied. Only when this browser
      really has the decoder AND the encoder — otherwise it rejects and the caller uploads the original .MOV.
   Every video and audio track must come through; a dropped track rejects (never a silent MP4 without its sound).

   The output is written either into memory (Blob parts) or, for large files when the Origin Private File System
   is there (a worker with createSyncAccessHandle), straight to disk — so a multi-GB remux does not need its size
   in RAM. The mp4 muxer / demuxer is Mediabunny (vendor/mediabunny-<version>/, MPL-2.0, unmodified).
   ===================================================================== */
import {
  Input, Output, Conversion, BlobSource, StreamTarget, Mp4OutputFormat, ALL_FORMATS, QUALITY_HIGH,
  canEncodeVideo, canEncodeAudio
} from './vendor/mediabunny-1.66.5/mediabunny.min.js';

/** Codecs copied as they are: what an .mp4 holds AND every browser that plays MP4 plays (HEVC: Safari, Edge / Chrome
 *  with hardware support — still the right container; the portal's Open / Download card covers the rest). */
const COPY_VIDEO = ['avc', 'hevc'];
const COPY_AUDIO = ['aac', 'mp3'];
export const OPFS_DIR = 'mov-to-mp4';

function fail(code, detail) { const e = new Error(detail || code); e.code = code; e.detail = detail || ''; return e; }

/** Output sink: Blob parts in memory, or a file in the Origin Private File System. Handles out-of-order writes
 *  (the muxer patches box sizes / the reserved moov after the media data). */
async function makeSink(kind) {
  if (kind === 'opfs') {
    const root = await navigator.storage.getDirectory();
    const dir = await root.getDirectoryHandle(OPFS_DIR, { create: true });
    const name = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8) + '.mp4';
    const fh = await dir.getFileHandle(name, { create: true });
    const handle = await fh.createSyncAccessHandle();
    let size = 0;
    return {
      kind: 'opfs', name,
      write(data, position) {
        let off = 0;
        while (off < data.byteLength) {
          const n = handle.write(data.subarray(off), { at: position + off });
          if (!(n > 0)) throw fail('failed', 'Could not write to the browser\'s file storage (disk full?)');
          off += n;
        }
        size = Math.max(size, position + data.byteLength);
      },
      async finish() { handle.flush(); handle.close(); const f = await fh.getFile(); return f.size === size ? f : f.slice(0, size, 'video/mp4'); },
      async drop() { try { handle.close(); } catch (e) { /* closed */ } try { await dir.removeEntry(name); } catch (e) { /* gone */ } }
    };
  }
  // memory: [{pos, blob}] in file order; a write at an earlier position (a patch) splits what it covers
  let parts = [], end = 0;
  return {
    kind: 'memory', name: '',
    write(data, position) {
      const blob = new Blob([data]), len = data.byteLength;
      if (position === end) { parts.push({ pos: position, blob }); end += len; return; }
      if (position > end) { parts.push({ pos: end, blob: new Blob([new Uint8Array(position - end)]) }); parts.push({ pos: position, blob }); end = position + len; return; }
      const stop = position + len, next = [];
      let placed = false;
      for (const p of parts) {
        const pEnd = p.pos + p.blob.size;
        if (pEnd <= position || p.pos >= stop) { if (!placed && p.pos >= stop) { next.push({ pos: position, blob }); placed = true; } next.push(p); continue; }
        if (p.pos < position) next.push({ pos: p.pos, blob: p.blob.slice(0, position - p.pos) });
        if (!placed) { next.push({ pos: position, blob }); placed = true; }
        if (pEnd > stop) next.push({ pos: stop, blob: p.blob.slice(stop - p.pos) });
      }
      if (!placed) next.push({ pos: position, blob });
      parts = next;
      end = Math.max(end, stop);
    },
    async finish() { return new Blob(parts.map((p) => p.blob), { type: 'video/mp4' }); },
    async drop() { parts = []; }
  };
}

async function opfsUsable() {
  try {
    if (typeof navigator === 'undefined' || !navigator.storage || !navigator.storage.getDirectory) return false;
    if (typeof FileSystemFileHandle === 'undefined' || !FileSystemFileHandle.prototype.createSyncAccessHandle) return false;   // workers only
    if (navigator.storage.estimate) {
      const q = await navigator.storage.estimate();
      if (q && q.quota && q.usage !== undefined && q.quota - q.usage < 64 * 1048576) return false;
    }
    return true;
  } catch (e) { return false; }
}

/** Remove what an earlier conversion left in the OPFS folder (an upload that never finished) — older than $age ms. */
export async function sweepOpfs(age, keep) {
  try {
    if (!navigator.storage || !navigator.storage.getDirectory) return 0;
    const root = await navigator.storage.getDirectory();
    let dir; try { dir = await root.getDirectoryHandle(OPFS_DIR); } catch (e) { return 0; }
    let n = 0;
    for await (const [name, h] of dir.entries()) {
      if (h.kind !== 'file' || name === keep) continue;
      let old = true;
      try { const f = await h.getFile(); old = Date.now() - f.lastModified > age; } catch (e) { /* in use / unreadable: try anyway */ }
      if (old) { try { await dir.removeEntry(name); n++; } catch (e) { /* in use by another tab */ } }
    }
    return n;
  } catch (e) { return 0; }
}

export async function convertMov(file, opts = {}) {
  const onProgress = typeof opts.onProgress === 'function' ? opts.onProgress : () => {};
  const input = new Input({ source: new BlobSource(file), formats: ALL_FORMATS });
  let sink = null, conversion = null;
  const state = { canceled: false };
  if (opts.signal) opts.signal.cancel = () => { state.canceled = true; if (conversion) conversion.cancel().catch(() => {}); };
  try {
    let format;
    try { format = await input.getFormat(); } catch (e) { throw fail('not-quicktime', 'Could not read the file (' + (e && e.message || e) + ')'); }
    const fname = String(format && format.name || '');
    if (!/quicktime|mp4/i.test(fname)) throw fail('not-quicktime', 'Not a QuickTime / MP4 file (' + (fname || 'unknown') + ')');
    const vTracks = await input.getVideoTracks(), aTracks = await input.getAudioTracks();
    if (!vTracks.length) throw fail('no-video', 'No video track');

    const plan = { video: new Map(), audio: new Map() };
    let reencode = false;
    for (const t of vTracks) {
      const codec = await t.getCodec();
      if (!opts.forceReencode && COPY_VIDEO.includes(codec)) { plan.video.set(t, { copy: true, codec }); continue; }
      const w = await t.getCodedWidth(), h = await t.getCodedHeight();
      const canDec = codec ? await t.canDecode().catch(() => false) : false;
      const canEnc = await canEncodeVideo('avc', { width: w, height: h, quality: QUALITY_HIGH }).catch(() => false);
      if (!canDec || !canEnc) throw fail('video-codec', (codec || 'unknown') + ' video can\'t be ' + (!canDec ? 'decoded' : 're-encoded to H.264') + ' in this browser');
      plan.video.set(t, { copy: false, codec, to: 'avc' });
      reencode = true;
    }
    for (const t of aTracks) {
      const codec = await t.getCodec();
      if (COPY_AUDIO.includes(codec)) { plan.audio.set(t, { copy: true, codec }); continue; }
      const ch = Math.min(2, (await t.getNumberOfChannels()) || 2), sr = (await t.getSampleRate()) || 48000;
      const rate = [44100, 48000].includes(sr) ? sr : 48000;
      const canDec = codec ? await t.canDecode().catch(() => false) : false;
      const canEnc = await canEncodeAudio('aac', { numberOfChannels: ch, sampleRate: rate, quality: QUALITY_HIGH }).catch(() => false);
      if (!canDec || !canEnc) throw fail('audio-codec', (codec || 'unknown') + ' audio can\'t be ' + (!canDec ? 'decoded' : 're-encoded to AAC') + ' in this browser');
      plan.audio.set(t, { copy: false, codec, to: 'aac', ch, rate });
      reencode = true;
    }
    // Re-encoding the picture is slow (a 4K clip on a phone: minutes) — only up to opts.reencodeCap bytes.
    const videoWork = Array.from(plan.video.values()).some((p) => !p.copy);
    if (videoWork && opts.reencodeCap && file.size > opts.reencodeCap) throw fail('too-large', 'Too large to re-encode in this browser');

    const big = file.size > (opts.opfsAbove || 256 * 1048576);
    const want = opts.store === 'memory' ? 'memory' : opts.store === 'opfs' ? 'opfs' : (big ? 'opfs' : 'memory');
    if (want === 'opfs' && await opfsUsable()) { try { sink = await makeSink('opfs'); } catch (e) { sink = null; } }
    if (!sink) {
      if (opts.store === 'opfs') throw fail('failed', 'No file storage for the output');
      if (opts.memoryCap && file.size > opts.memoryCap) throw fail('too-large', 'Too large to convert in this browser\'s memory');
      sink = await makeSink('memory');
    }
    const s = sink;
    const writable = new WritableStream({ write(chunk) { if (chunk.type === 'write') s.write(chunk.data, chunk.position); } });
    const output = new Output({ format: new Mp4OutputFormat({ fastStart: 'reserve' }), target: new StreamTarget(writable, { chunked: true, chunkSize: 8 * 1048576 }) });

    conversion = await Conversion.init({
      input, output, tracks: 'all', showWarnings: false,
      video: (t) => { const p = plan.video.get(t); return p && !p.copy ? { codec: 'avc', forceTranscode: true, quality: QUALITY_HIGH } : {}; },
      audio: (t) => { const p = plan.audio.get(t); return p && !p.copy ? { codec: 'aac', forceTranscode: true, numberOfChannels: p.ch, sampleRate: p.rate, quality: QUALITY_HIGH } : {}; }
    });
    const dropped = conversion.discardedTracks.filter((d) => d.track.type === 'video' || d.track.type === 'audio');
    if (!conversion.isValid || dropped.length) {
      throw fail('discarded', dropped.map((d) => d.track.type + ' (' + d.reason + ')').join(', ') || 'Nothing to convert');
    }
    if (state.canceled) throw fail('canceled', 'Cancelled');
    conversion.onProgress = (p) => { try { onProgress(Math.max(0, Math.min(1, p))); } catch (e) { /* caller */ } };
    try { await conversion.execute(); } catch (e) {
      if (state.canceled || (e && e.name === 'ConversionCanceledError')) throw fail('canceled', 'Cancelled');
      throw fail('failed', String(e && e.message || e));
    }
    const blob = await sink.finish();
    // A real MP4: an ftyp box first, then moov (fast start) — never hand back something the server would refuse.
    const head = new Uint8Array(await blob.slice(0, 64).arrayBuffer());
    const tag = (o) => String.fromCharCode(head[o], head[o + 1], head[o + 2], head[o + 3]);
    if (blob.size < 64 || tag(4) !== 'ftyp' || !/^(isom|iso\d|mp4[12]|avc1)$/.test(tag(8))) throw fail('invalid-output', 'The converted file did not come out as an MP4');
    const used = (m) => Array.from(m.values()).map((p) => p.copy ? p.codec : p.codec + '→' + p.to);
    return { blob, mode: reencode ? 'reencode' : 'remux', video: used(plan.video), audio: used(plan.audio), bytes: blob.size, store: sink.kind, opfsName: sink.name };
  } catch (e) {
    if (sink) { try { await sink.drop(); } catch (x) { /* already gone */ } }
    throw e && e.code ? e : fail('failed', String(e && e.message || e));
  } finally {
    try { input.dispose(); } catch (e) { /* older builds */ }
  }
}
