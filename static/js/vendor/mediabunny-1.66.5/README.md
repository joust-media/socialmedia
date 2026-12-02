# Mediabunny 1.66.5 (vendored, unmodified)

Used by `static/js/mov-convert-core.js` to turn an uploaded QuickTime `.MOV` into an `.MP4` in the
browser (a packet-copy remux, or a WebCodecs re-encode when the codecs don't fit an MP4).

- Package: `mediabunny@1.66.5` on npm — https://www.npmjs.com/package/mediabunny/v/1.66.5
- Source: https://github.com/Vanilagy/mediabunny (tag `v1.66.5`; the full TypeScript source is in the npm tarball's `src/`)
- File: `dist/bundles/mediabunny.min.mjs` from that tarball, byte for byte, saved as `mediabunny.min.js`
  (a `.js` name so Apache serves it as JavaScript — some hosts send `.mjs` as `application/octet-stream`,
  which browsers refuse for module scripts). It is an ES module (`export {…}` at the end) with no imports.
- sha256 `42d6f069c9a96836f97be3a93a5c4fdceb3695217e04a07bf345ae597c0dc9c4` (tarball sha256
  `5ff58a9c422550422e75def409bf69e6f722eb49b4135b3d8a352d073547c198`)
- License: Mozilla Public License 2.0 — `LICENSE` here. MPL-2.0 is file-level copyleft: using the file unmodified in
  this (non-MPL) project is fine; if this file is ever changed, the changed file must stay MPL-2.0 and its source
  must be made available. Do not edit it — update by replacing it with a newer release in a new versioned folder.

Loaded only when someone uploads a `.MOV` (in a worker, about 760 KB / 200 KB gzipped); never on a normal page view.
