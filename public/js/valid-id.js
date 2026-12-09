/* New application, step 2 (Valid ID): shows the chosen photo, keeps only one file (camera or upload), and shows
 * "Checking your ID…" while the server reads it. Without JavaScript the form still works (no preview). */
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
     upright as the phone took it, which is still sharp enough to read. On any problem the original file is kept. */
  function shrink(input, file) {
    if (file.size <= MAX_BYTES || !/^image\/(jpeg|png)$/.test(file.type) || typeof createImageBitmap !== 'function' || typeof DataTransfer === 'undefined') {
      return Promise.resolve();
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
    }).catch(function () { /* keep the original file */ });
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
      if (nameLine) { nameLine.textContent = file.name; }
      if (submit) { submit.disabled = true; }
      shrink(input, file).then(function () { if (submit) { submit.disabled = false; } });
    });
  });

  form.addEventListener('submit', function (event) {
    var submitter = event.submitter;
    if (!submitter || submitter.value !== 'id_verify' || !checking) { return; }
    var chosen = Array.prototype.some.call(inputs, function (i) { return i.files && i.files.length; });
    if (!chosen || !form.checkValidity()) { return; }
    checking.hidden = false;
    if (submit) { setTimeout(function () { submit.disabled = true; }, 0); }
  });
  window.addEventListener('pageshow', function () {
    if (checking) { checking.hidden = true; }
    if (submit) { submit.disabled = false; }
  });
})();
