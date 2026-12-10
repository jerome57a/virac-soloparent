# Tesseract.js (bundled)

Reads the valid ID photo in the Solo Parent's own browser when the server cannot run Tesseract (for example on shared hosting).
Loaded only by `public/js/valid-id.js` in that case.

| File | From |
|------|------|
| tesseract.min.js, worker.min.js | npm `tesseract.js@6.0.1` (dist) |
| core/tesseract-core-simd-lstm.wasm.js, core/tesseract-core-lstm.wasm.js | npm `tesseract.js-core@6.0.0` |
| lang/eng.traineddata | npm `@tesseract.js-data/eng@1.0.0` (4.0.0_best_int), unpacked: free hosting (InfinityFree) refuses to store .gz archive files, so `valid-id.js` loads it with `gzip: false` |

License: Apache 2.0 (LICENSE-tesseract.js.md).

Not under a `vendor/` folder on purpose: the root `.htaccess` answers 403 for every `/vendor/` URL (Composer libraries).
