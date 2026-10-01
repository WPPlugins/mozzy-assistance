(function () {
  'use strict';

  var toast = document.querySelector('[data-mozzy-branding-toast]');
  if (toast) {
    window.setTimeout(function () { toast.classList.add('is-leaving'); }, 3750);
    window.setTimeout(function () { toast.remove(); }, 4000);
  }

  var primaryInput = document.querySelector('#mozzy-brand-primary');
  var secondaryInput = document.querySelector('#mozzy-brand-secondary');
  var colorStatus = document.querySelector('[data-mozzy-color-status]');
  var saveButton = document.querySelector('.mozzy-branding-settings #submit');
  var themeSwitch = document.querySelector('[data-mozzy-admin-theme-switch]');
  var colorRequest = 0;
  var pendingColorAnalysis = null;
  var applyingTheme = false;

  if (themeSwitch && themeSwitch.form) {
    themeSwitch.addEventListener('change', function () {
      if (applyingTheme) return;
      applyingTheme = true;
      Promise.resolve(pendingColorAnalysis).then(function () {
        var form = themeSwitch.form;
        if (form.requestSubmit) form.requestSubmit();
        else form.submit();
      });
    });
  }

  function clamp(value) { return Math.max(0, Math.min(255, Math.round(value))); }
  function hex(color) {
    return '#' + color.map(function (channel) { return clamp(channel).toString(16).padStart(2, '0'); }).join('');
  }
  function contrastWithWhite(color) {
    var luminance = color.reduce(function (sum, channel, index) {
      var value = channel / 255;
      value = value <= 0.04045 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
      return sum + value * [0.2126, 0.7152, 0.0722][index];
    }, 0);
    return 1.05 / (luminance + 0.05);
  }
  function readable(color) {
    var result = color.slice();
    while (contrastWithWhite(result) < 4.5) {
      result = result.map(function (channel) { return channel * 0.9; });
    }
    return result;
  }
  function colorDistance(first, second) {
    return Math.sqrt(first.reduce(function (sum, channel, index) {
      return sum + Math.pow(channel - second[index], 2);
    }, 0));
  }
  function extractColors(url) {
    return new Promise(function (resolve, reject) {
      var image = new Image();
      var timeout = window.setTimeout(function () { reject(new Error('Image timed out')); }, 8000);
      image.crossOrigin = 'anonymous';
      image.onload = function () {
        window.clearTimeout(timeout);
        try {
          var scale = Math.min(1, 96 / Math.max(image.naturalWidth, image.naturalHeight));
          var canvas = document.createElement('canvas');
          canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
          canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
          var context = canvas.getContext('2d', { willReadFrequently: true });
          context.drawImage(image, 0, 0, canvas.width, canvas.height);
          var pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
          var buckets = {};
          for (var i = 0; i < pixels.length; i += 4) {
            var alpha = pixels[i + 3] / 255;
            if (alpha < 0.5) continue;
            var color = [pixels[i], pixels[i + 1], pixels[i + 2]];
            var max = Math.max.apply(null, color);
            var min = Math.min.apply(null, color);
            if (min > 242) continue;
            var key = color.map(function (channel) { return Math.floor(channel / 24); }).join('-');
            if (!buckets[key]) buckets[key] = { channels: [0, 0, 0], weight: 0, score: 0, saturation: 0 };
            var weight = alpha;
            var saturation = (max - min) / Math.max(max, 1);
            buckets[key].weight += weight;
            buckets[key].score += weight * (0.4 + saturation);
            buckets[key].saturation += weight * saturation;
            color.forEach(function (channel, index) { buckets[key].channels[index] += channel * weight; });
          }
          var candidates = Object.keys(buckets).map(function (key) {
            var bucket = buckets[key];
            return {
              color: bucket.channels.map(function (value) { return value / bucket.weight; }),
              score: bucket.score,
              saturation: bucket.saturation / bucket.weight
            };
          }).sort(function (first, second) { return second.score - first.score; });
          if (!candidates.length) throw new Error('No visible logo color');
          var vivid = candidates.filter(function (candidate) { return candidate.saturation >= 0.2; });
          var ranked = vivid.length ? vivid : candidates;
          var primary = readable(ranked[0].color);
          var alternate = ranked.find(function (candidate) {
            return colorDistance(candidate.color, ranked[0].color) >= 65 && candidate.score >= ranked[0].score * 0.08;
          });
          var secondary = alternate ? readable(alternate.color) : primary.map(function (channel) { return channel * 0.78; });
          if (colorDistance(primary, secondary) < 25) {
            secondary = primary.map(function (channel) { return channel * 0.78; });
          }
          resolve([hex(primary), hex(secondary)]);
        } catch (error) {
          reject(error);
        }
      };
      image.onerror = function () { window.clearTimeout(timeout); reject(new Error('Image could not be loaded')); };
      image.src = url;
    });
  }
  function suggestColors(url) {
    if (!url || !primaryInput || !secondaryInput) return;
    var request = ++colorRequest;
    if (saveButton) saveButton.disabled = true;
    if (colorStatus) colorStatus.textContent = 'Analyzing visible colors in the light mode logo…';
    pendingColorAnalysis = extractColors(url).then(function (colors) {
      if (request !== colorRequest) return;
      primaryInput.value = colors[0];
      secondaryInput.value = colors[1];
      if (colorStatus) colorStatus.textContent = 'Suggested colors applied from the light mode logo. Review them, then save Branding.';
    }).catch(function () {
      if (request !== colorRequest) return;
      if (colorStatus) colorStatus.textContent = 'This logo could not be analyzed. You can choose colors manually below.';
    }).finally(function () {
      if (request === colorRequest && saveButton) saveButton.disabled = false;
    });
  }

  if (!window.wp || !wp.media) return;

  document.querySelectorAll('[data-mozzy-logo-picker]').forEach(function (picker) {
    var select = picker.querySelector('[data-mozzy-logo-select]');
    var remove = picker.querySelector('[data-mozzy-logo-remove]');
    var colors = picker.querySelector('[data-mozzy-logo-colors]');
    var input = picker.querySelector('[data-mozzy-logo-id]');
    var preview = picker.querySelector('[data-mozzy-logo-preview]');
    var mode = picker.getAttribute('data-mode');

    select.addEventListener('click', function () {
      var frame = wp.media({ title: 'Choose ' + mode + ' mode admin bar logo', library: { type: 'image' }, multiple: false });
      frame.on('select', function () {
        var image = frame.state().get('selection').first().toJSON();
        input.value = image.id;
        preview.src = image.sizes && image.sizes.medium ? image.sizes.medium.url : image.url;
        preview.hidden = false;
        remove.hidden = false;
        if (colors) {
          colors.hidden = false;
          suggestColors(preview.src);
        }
      });
      frame.open();
    });

    remove.addEventListener('click', function () {
      input.value = '0';
      preview.removeAttribute('src');
      preview.hidden = true;
      remove.hidden = true;
      if (colors) {
        colorRequest++;
        pendingColorAnalysis = null;
        colors.hidden = true;
        if (saveButton) saveButton.disabled = false;
        if (colorStatus) colorStatus.textContent = 'Light mode logo removed. Existing color choices remain unchanged.';
      }
    });

    if (colors) colors.addEventListener('click', function () { suggestColors(preview.src); });
  });
})();
