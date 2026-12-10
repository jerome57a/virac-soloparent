/* Eligibility Checker, Part 2 (Valid ID): shows the chosen photo, keeps only one file (camera or upload), and shows
 * "Checking your ID…" while the server reads it. When the server cannot read IDs, the phone reads the photo first (Tesseract.js).
 * Without JavaScript the form still works (no preview; with no server reader, the details can then be typed). */
(function () {
  'use strict';
  var form = document.querySelector('[data-valid-id-form]');
  if (!form) { return; }
  var inputs = form.querySelectorAll('[data-id-file]');
  var img = form.querySelector('[data-id-preview-img]');
  var empty = form.querySelector('[data-id-preview-empty]');
  var nameLine = form.querySelector('[data-id-file-name]');
  var checking = form.querySelector('[data-id-checking]');
  var submit = form.querySelector('[data-id-submit]');
  var url = null;
  var MAX_BYTES = 4 * 1024 * 1024, MAX_SIDE = 2400;

  /* A phone photo is often 5-10 MB, more than the upload limit. Such a photo is made smaller here (at most 2400 px, JPEG),
     upright as the phone took it, which is still sharp enough to read. A picture of another kind (.webp, .avif, .gif, .bmp, or a
     JPEG named .jfif) is saved as a JPG the same way. On any problem the original file is kept. */
  function isJpgOrPng(file) { return /\.(jpe?g|png)$/i.test(file.name) && /^image\/(jpeg|png)$/.test(file.type); }
  function shrink(input, file) {
    if ((isJpgOrPng(file) && file.size <= MAX_BYTES) || !/^image\//.test(file.type) || typeof createImageBitmap !== 'function' || typeof DataTransfer === 'undefined') {
      return Promise.resolve(isJpgOrPng(file) || /\.(jfif|jpe|pjpeg|pjp)$/i.test(file.name));
    }
    return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bitmap) {
      var scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
      var canvas = document.createElement('canvas');
      canvas.width = Math.round(bitmap.width * scale);
      canvas.height = Math.round(bitmap.height * scale);
      canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', 0.9); });
    }).then(function (blob) {
      if (!blob) { return; }
      var transfer = new DataTransfer();
      transfer.items.add(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
      input.files = transfer.files;
      return true;
    }).catch(function () { return isJpgOrPng(file); /* keep the original file */ });
  }

  Array.prototype.forEach.call(inputs, function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      // One photo at a time: choosing one clears the other input.
      Array.prototype.forEach.call(inputs, function (other) { if (other !== input) { other.value = ''; } });
      if (!file) { return; }
      if (url) { URL.revokeObjectURL(url); }
      url = URL.createObjectURL(file);
      if (img) { img.src = url; img.hidden = false; }
      if (empty) { empty.hidden = true; }
      if (nameLine) { nameLine.textContent = file.name; nameLine.classList.remove('is-error'); }
      if (submit) { submit.disabled = true; }
      shrink(input, file).then(function (usable) {
        if (submit) { submit.disabled = false; }
        // A picture this browser cannot open (for example an iPhone .heic on a computer): say so now, not after sending.
        if (usable === false && nameLine) {
          nameLine.textContent = 'This picture type cannot be used. Save it as JPG or PNG, or take a new photo.';
          nameLine.classList.add('is-error');
          if (img) { img.hidden = true; }
          if (empty) { empty.hidden = false; }
          input.value = '';
        }
      });
    });
  });

  /* ---- Reading on the phone (servers without Tesseract): Tesseract.js from public/ocr/tesseract ----
     The same readings as the server (ValidIdVerificationService::verify): the photo enlarged in grey, then only its dark print.
     Reading stops early once an ID number and a date were read. The text is sent with the photo; the server checks it. */
  var phoneReader = form.getAttribute('data-phone-reader');
  var phoneBase = form.getAttribute('data-phone-reader-base');
  var phoneText = form.querySelector('[data-phone-text]');
  var phoneState = form.querySelector('[data-phone-reader-state]');
  var progress = form.querySelector('[data-phone-progress]');
  var progressBar = form.querySelector('[data-phone-progress-bar]');
  var checkingTitle = form.querySelector('[data-id-checking-title]');
  var READ_BUDGET_MS = 90000;      // no new reading starts after this
  var GIVE_UP_MS = 150000;         // a slow connection or phone: send what was read so far (or nothing) after this
  var phoneTexts = [];
  var phoneDone = false;

  function absolute(path) { return new URL(path, window.location.href).href; }
  function say(text) { if (checkingTitle) { checkingTitle.textContent = text; } }
  function setProgress(part, parts, fraction) {
    if (!progress || !progressBar) { return; }
    progress.hidden = false;
    progressBar.style.width = Math.round(((part + Math.max(0, Math.min(1, fraction))) / parts) * 100) + '%';
  }
  function loadScript(src) {
    return new Promise(function (resolve, reject) {
      if (window.Tesseract) { resolve(); return; }
      var tag = document.createElement('script');
      tag.src = src; tag.async = true;
      tag.onload = function () { window.Tesseract ? resolve() : reject(new Error('reader missing')); };
      tag.onerror = function () { reject(new Error('reader not loaded')); };
      document.head.appendChild(tag);
    });
  }
  function chosenFile() {
    for (var i = 0; i < inputs.length; i++) { if (inputs[i].files && inputs[i].files[0]) { return inputs[i].files[0]; } }
    return null;
  }
  function imageOf(file) {
    return new Promise(function (resolve, reject) {
      var image = new Image();
      image.onload = function () { resolve(image); };
      image.onerror = reject;
      image.src = URL.createObjectURL(file);
    });
  }
  /* The photo, upright. Older Safari throws on the options argument instead of rejecting, so every way is tried in turn. */
  function bitmapOf(file) {
    if (typeof createImageBitmap === 'function') {
      var first;
      try { first = createImageBitmap(file, { imageOrientation: 'from-image' }); } catch (e) { first = Promise.reject(e); }
      return first.catch(function () { return createImageBitmap(file); }).catch(function () { return imageOf(file); });
    }
    return imageOf(file);
  }
  /* As the server's prepare(): doubled when under 1400 px wide, at most 2400 px; grey, or only the dark print (black on white). */
  function prepared(source, darkOnly) {
    var w = source.width, h = source.height;
    var target = w < 1400 ? w * 2 : Math.min(2400, w);
    var scale = target / w;
    var canvas = document.createElement('canvas');
    canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
    var ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
    var data = ctx.getImageData(0, 0, canvas.width, canvas.height);
    var px = data.data;
    for (var i = 0; i < px.length; i += 4) {
      var v = darkOnly ? (Math.max(px[i], px[i + 1], px[i + 2]) < 150 ? 0 : 255) : Math.round(px[i] * 0.299 + px[i + 1] * 0.587 + px[i + 2] * 0.114);
      px[i] = px[i + 1] = px[i + 2] = v;
    }
    ctx.putImageData(data, 0, 0);
    return canvas;
  }
  /* Enough was read to check: every word of the account name, an ID number shape and a date. Otherwise the next reading adds to the
     text, as on the server (a name missed by one reading is often found by another). */
  var nameWords = (form.getAttribute('data-account-name') || '').toUpperCase().split(/[^A-ZÀ-ɏ]+/).filter(function (w) { return w.length >= 2; });
  function looksComplete(text) {
    var upper = text.toUpperCase();
    if (!nameWords.every(function (w) { return upper.indexOf(w) !== -1; })) { return false; }
    var number = /\d{4}\s*[-–.]?\s*\d{4}\s*[-–.]?\s*\d{4}\s*[-–.]?\s*\d{4}/.test(text) || /[A-Z]\s?[0-9OQDIL]{2,3}\s*-\s*\d{2}\s*-\s*\d{6}/i.test(text);
    var date = /(19|20)\d{2}[\/-]\d{1,2}[\/-]\d{1,2}/.test(text) || /(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)[A-Z]*\.?\s+\d{1,2},?\s+(19|20)\d{2}/i.test(text);
    return number && date;
  }
  function readOnPhone(file) {
    var started = Date.now();
    var worker = null;
    var texts = phoneTexts = [];
    var part = 0;
    var PARTS = 4;
    say('Reading your ID on this phone…');
    return loadScript(phoneReader).then(function () {
      return window.Tesseract.createWorker('eng', 1, {
        workerPath: absolute(phoneBase + '/worker.min.js'),
        corePath: absolute(phoneBase + '/core'),
        langPath: absolute(phoneBase + '/lang'),
        gzip: false, // lang/eng.traineddata, not .gz: free hosting (InfinityFree) refuses to store archive files
        logger: function (m) { if (m && typeof m.progress === 'number') { setProgress(part, PARTS, m.status === 'recognizing text' ? m.progress : m.progress * 0.2); } }
      });
    }).then(function (w) {
      worker = w;
      return bitmapOf(file);
    }).then(function (source) {
      // The quickest layout first (whole page), then sparse text, the dark print only, and one block of text.
      var plan = [[false, '3'], [false, '11'], [true, '11'], [false, '6']];
      var step = function (i) {
        if (i >= plan.length || Date.now() - started > READ_BUDGET_MS || (texts.length && looksComplete(texts.join('\n')))) { return Promise.resolve(); }
        part = i;
        return worker.setParameters({ tessedit_pageseg_mode: plan[i][1] })
          .then(function () { return worker.recognize(prepared(source, plan[i][0])); })
          .then(function (r) { if (r && r.data && r.data.text) { texts.push(r.data.text); } return step(i + 1); });
      };
      return step(0);
    }).then(function () {
      if (worker) { worker.terminate(); }
      return texts.join('\n');
    }, function (error) {
      if (worker) { try { worker.terminate(); } catch (e) { /* already stopped */ } }
      throw error;
    });
  }

  form.addEventListener('submit', function (event) {
    var submitter = event.submitter;
    if (!submitter || submitter.value !== 'id_verify' || !checking) { return; }
    var chosen = Array.prototype.some.call(inputs, function (i) { return i.files && i.files.length; });
    if (!chosen || !form.checkValidity()) { return; }
    checking.hidden = false;
    if (submit) { setTimeout(function () { submit.disabled = true; }, 0); }
    if (!phoneReader || !phoneText || phoneDone) { return; }

    // Read on the phone first, then send the form (with the text) to the server.
    event.preventDefault();
    var send = function () {
      phoneDone = true;
      say('Checking your ID…');
      setProgress(1, 1, 0);
      var action = document.createElement('input');
      action.type = 'hidden'; action.name = 'action'; action.value = 'id_verify';
      form.appendChild(action);
      HTMLFormElement.prototype.submit.call(form);
    };
    var settled = false;
    var finish = function (text, state) {
      if (settled) { return; }
      settled = true;
      phoneText.value = text;
      if (phoneState) { phoneState.value = state; }
      send();
    };
    var giveUp = setTimeout(function () {
      var soFar = phoneTexts.join(String.fromCharCode(10));
      finish(soFar, soFar ? 'read' : 'unavailable');
    }, GIVE_UP_MS);
    readOnPhone(chosenFile()).then(function (text) {
      clearTimeout(giveUp);
      finish(text, 'read');
    }, function () {
      clearTimeout(giveUp);
      finish('', 'unavailable');
    });
  });
  window.addEventListener('pageshow', function () {
    if (checking) { checking.hidden = true; }
    if (submit) { submit.disabled = false; }
    phoneDone = false;
  });
})();
