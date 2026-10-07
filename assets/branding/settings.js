(function () {
  'use strict';

  var toast = document.querySelector('[data-mozzy-branding-toast]');
  if (toast) {
    window.setTimeout(function () { toast.classList.add('is-leaving'); }, 3750);
    window.setTimeout(function () { toast.remove(); }, 4000);
  }

  var addressFields = document.querySelector('[data-mozzy-address-fields]');
  var addressDialog = document.querySelector('[data-mozzy-address-dialog]');
  if (addressFields && addressDialog) {
    var addressParts = {};
    addressFields.querySelectorAll('[data-mozzy-address-part]').forEach(function (input) {
      addressParts[input.getAttribute('data-mozzy-address-part')] = input;
    });
    var confirmedAddress = addressFields.querySelector('[data-mozzy-address-confirmed]');
    var addressStatus = addressFields.querySelector('[data-mozzy-address-status]');
    var addressVerifyButton = addressFields.querySelector('[data-mozzy-address-verify]');
    var mapFrame = addressDialog.querySelector('[data-mozzy-address-map]');
    var reviewedAddress = '';
    function addressValue(key) { return addressParts[key].value.trim().replace(/\s+/g, ' '); }
    function combinedAddress(forMaps) {
      var street = [addressValue('street'), addressValue('type')].filter(Boolean).join(' ');
      if (forMaps) street = street.replace(/^[A-Za-z0-9-]+\/(?=\d)/, '');
      var locality = ['suburb', 'state', 'postcode'].map(addressValue).filter(Boolean).join(' ');
      var combined = [street, locality].filter(Boolean).join(', ');
      return forMaps && addressValue('state') ? combined + ', Australia' : combined;
    }
    function updateAddressVerification() {
      var address = combinedAddress(false);
      if (confirmedAddress.value !== address) confirmedAddress.value = '';
      var confirmed = !!address && confirmedAddress.value === address;
      addressVerifyButton.textContent = addressVerifyButton.getAttribute(confirmed ? 'data-verified-label' : 'data-verify-label');
      addressVerifyButton.classList.toggle('is-verified', confirmed);
      addressStatus.textContent = '';
      addressStatus.hidden = true;
    }
    Object.keys(addressParts).forEach(function (key) {
      addressParts[key].addEventListener('input', updateAddressVerification);
      addressParts[key].addEventListener('change', updateAddressVerification);
    });
    updateAddressVerification();
    addressVerifyButton.addEventListener('click', function () {
      var missing = ['street', 'suburb', 'state', 'postcode'].find(function (key) { return !addressValue(key); });
      if (missing || !/^\d{4}$/.test(addressValue('postcode'))) {
        addressStatus.textContent = addressStatus.getAttribute('data-incomplete-label');
        addressStatus.hidden = false;
        addressParts[missing || 'postcode'].focus();
        return;
      }
      reviewedAddress = combinedAddress(false);
      var query = encodeURIComponent(combinedAddress(true));
      addressDialog.querySelector('[data-mozzy-address-dialog-address]').textContent = reviewedAddress;
      mapFrame.src = 'https://www.google.com/maps?q=' + query + '&output=embed';
      addressDialog.querySelector('[data-mozzy-address-map-link]').href = 'https://www.google.com/maps/search/?api=1&query=' + query;
      addressDialog.showModal();
    });
    addressDialog.querySelectorAll('[data-mozzy-address-close]').forEach(function (button) {
      button.addEventListener('click', function () { addressDialog.close(); });
    });
    addressDialog.querySelector('[data-mozzy-address-confirm]').addEventListener('click', function () {
      confirmedAddress.value = reviewedAddress === combinedAddress(false) ? reviewedAddress : '';
      updateAddressVerification();
      addressDialog.close();
    });
    addressDialog.addEventListener('close', function () { mapFrame.removeAttribute('src'); });
  }

  var primaryInput = document.querySelector('#mozzy-brand-primary');
  var secondaryInput = document.querySelector('#mozzy-brand-secondary');
  var colorStatus = document.querySelector('[data-mozzy-color-status]');
  var saveButton = document.querySelector('.mozzy-branding-settings #submit');
  if (saveButton && saveButton.form) {
    var saveText = saveButton.querySelector('[data-mozzy-save-text]');
    var savingBranding = false;
    saveButton.form.addEventListener('submit', function (event) {
      if (event.defaultPrevented) return;
      if (savingBranding) { event.preventDefault(); return; }
      event.preventDefault();
      savingBranding = true;
      saveText.textContent = saveButton.getAttribute('data-mozzy-saving-label');
      saveButton.classList.add('is-saving');
      saveButton.setAttribute('aria-busy', 'true');
      saveButton.disabled = true;
      // Paint the saving state before starting navigation; native validation already passed.
      window.requestAnimationFrame(function () {
        window.requestAnimationFrame(function () {
          HTMLFormElement.prototype.submit.call(saveButton.form);
        });
      });
    });
    window.addEventListener('pageshow', function () {
      savingBranding = false;
      saveText.textContent = saveButton.getAttribute('data-mozzy-save-label');
      saveButton.classList.remove('is-saving');
      saveButton.removeAttribute('aria-busy');
      saveButton.disabled = false;
    });
  }
  var iconStyle = document.querySelector('[data-mozzy-icon-style]');
  var iconPreview = document.querySelector('[data-mozzy-icon-preview]');
  if (iconStyle && iconPreview) {
    iconStyle.addEventListener('change', function () {
      iconPreview.setAttribute('data-mozzy-icon-preview', iconStyle.value);
    });
  }

  var themeSwitch = document.querySelector('[data-mozzy-admin-theme-switch]');
  var modeInputs = document.querySelectorAll('.mozzy-branding-settings input[name="mode"]');
  function displayMode() {
    var selected = document.querySelector('.mozzy-branding-settings input[name="mode"]:checked');
    return selected ? selected.value : 'light';
  }
  var backgroundOptions = document.querySelector('.mozzy-login-background-options');
  var colorRequest = 0;
  var pendingColorAnalysis = null;
  var applyingTheme = false;
  var previewMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  var previewVideos = Array.from(document.querySelectorAll('[data-mozzy-background-preview]'));
  var carousel = document.querySelector('[data-mozzy-background-carousel]');
  if (carousel && backgroundOptions) {
    var previousBackground = carousel.querySelector('[data-mozzy-background-previous]');
    var nextBackground = carousel.querySelector('[data-mozzy-background-next]');
    function updateCarouselControls() {
      var end = backgroundOptions.scrollWidth - backgroundOptions.clientWidth;
      previousBackground.disabled = backgroundOptions.scrollLeft <= 2;
      nextBackground.disabled = backgroundOptions.scrollLeft >= end - 2;
    }
    function browseBackgrounds(direction) {
      var card = backgroundOptions.querySelector('.mozzy-login-background-option');
      var gap = parseFloat(window.getComputedStyle(backgroundOptions).gap) || 0;
      backgroundOptions.scrollBy({
        left: direction * (card.getBoundingClientRect().width + gap),
        behavior: previewMotion.matches ? 'auto' : 'smooth'
      });
    }
    function revealSelectedBackground() {
      var selected = backgroundOptions.querySelector('input:checked');
      if (!selected) return;
      var card = selected.closest('.mozzy-login-background-option');
      var left = card.offsetLeft - 4;
      var right = card.offsetLeft + card.offsetWidth + 4;
      if (left < backgroundOptions.scrollLeft) backgroundOptions.scrollLeft = left;
      else if (right > backgroundOptions.scrollLeft + backgroundOptions.clientWidth) {
        backgroundOptions.scrollLeft = right - backgroundOptions.clientWidth;
      }
      updateCarouselControls();
    }
    previousBackground.addEventListener('click', function () { browseBackgrounds(-1); });
    nextBackground.addEventListener('click', function () { browseBackgrounds(1); });
    backgroundOptions.addEventListener('scroll', updateCarouselControls, { passive: true });
    backgroundOptions.addEventListener('change', revealSelectedBackground);
    if (window.ResizeObserver) new ResizeObserver(updateCarouselControls).observe(backgroundOptions);
    window.requestAnimationFrame(revealSelectedBackground);
  }

  var backgroundDialog = document.querySelector('[data-mozzy-background-dialog]');
  if (backgroundDialog && backgroundOptions) {
    var backgroundLive = backgroundDialog.querySelector('[data-mozzy-background-live]');
    var backgroundPlay = backgroundDialog.querySelector('[data-mozzy-background-play]');
    var backgroundUse = backgroundDialog.querySelector('[data-mozzy-background-use]');
    var previewBackground = '';
    function setBackgroundPaused(paused) {
      backgroundLive.classList.toggle('is-paused', paused);
      backgroundPlay.textContent = backgroundPlay.getAttribute(paused ? 'data-play-label' : 'data-pause-label');
    }
    backgroundOptions.querySelectorAll('[data-mozzy-background-open]').forEach(function (button) {
      button.addEventListener('click', function () {
        previewBackground = button.getAttribute('data-mozzy-background-open');
        backgroundDialog.querySelector('[data-mozzy-background-title]').textContent = button.closest('.mozzy-login-background-option').querySelector('.mozzy-login-background-option-title').textContent;
        backgroundLive.className = 'mozzy-login-background-live mozzy-login-background-' + previewBackground;
        backgroundDialog.classList.toggle('mozzy-login-dark', displayMode() === 'dark');
        backgroundDialog.style.setProperty('--creative-brand', primaryInput.value);
        backgroundDialog.style.setProperty('--creative-brand-hover', secondaryInput.value);
        var radio = backgroundOptions.querySelector('input[value="' + previewBackground + '"]');
        backgroundUse.disabled = !radio || radio.disabled;
        setBackgroundPaused(previewMotion.matches);
        previewVideos.forEach(stopPreview);
        backgroundDialog.showModal();
      });
    });
    backgroundPlay.addEventListener('click', function () { setBackgroundPaused(!backgroundLive.classList.contains('is-paused')); });
    backgroundDialog.querySelector('[data-mozzy-background-close]').addEventListener('click', function () { backgroundDialog.close(); });
    backgroundUse.addEventListener('click', function () {
      var radio = backgroundOptions.querySelector('input[value="' + previewBackground + '"]');
      if (!radio || radio.disabled) return;
      radio.checked = true;
      radio.dispatchEvent(new Event('change', { bubbles: true }));
      backgroundDialog.close();
    });
    backgroundDialog.addEventListener('close', function () {
      setBackgroundPaused(true);
      var focused = document.activeElement;
      if (focused && backgroundOptions.contains(focused)) refreshPreviews();
    });
    previewMotion.addEventListener('change', function () { if (backgroundDialog.open) setBackgroundPaused(previewMotion.matches); });
  }

  function syncBackgroundColours() {
    if (!backgroundOptions || !primaryInput || !secondaryInput) return;
    backgroundOptions.style.setProperty('--creative-brand', primaryInput.value);
    backgroundOptions.style.setProperty('--creative-brand-hover', secondaryInput.value);
  }
  syncBackgroundColours();
  [primaryInput, secondaryInput].forEach(function (input) {
    if (input) input.addEventListener('input', syncBackgroundColours);
  });

  function playPreview(video) {
    if (previewMotion.matches || document.hidden) return;
    video.muted = true;
    var playback = video.play();
    if (playback && playback.catch) playback.catch(function () {});
  }

  function stopPreview(video) {
    video.pause();
    if (video.readyState > 0) video.currentTime = 0;
  }

  previewVideos.forEach(function (video) {
    var option = video.closest('.mozzy-login-background-option');
    option.addEventListener('mouseenter', function () { playPreview(video); });
    option.addEventListener('mouseleave', function () { stopPreview(video); });
    option.addEventListener('focusin', function () { playPreview(video); });
    option.addEventListener('focusout', function (event) {
      if (!option.contains(event.relatedTarget) && !option.matches(':hover')) stopPreview(video);
    });
  });

  function refreshPreviews() {
    previewVideos.forEach(function (video) {
      var option = video.closest('.mozzy-login-background-option');
      if (option.matches(':hover, :focus-within') && !previewMotion.matches && !document.hidden) playPreview(video);
      else stopPreview(video);
    });
  }
  document.addEventListener('visibilitychange', refreshPreviews);
  previewMotion.addEventListener('change', refreshPreviews);

  if (modeInputs.length && backgroundOptions) {
    modeInputs.forEach(function (input) { input.addEventListener('change', function () {
      var mode = displayMode();
      backgroundOptions.classList.toggle('mozzy-login-background-options-dark', mode === 'dark');
      previewVideos.forEach(function (video) {
        stopPreview(video);
        video.poster = video.getAttribute('data-' + mode + '-poster');
        video.src = video.getAttribute('data-' + mode + '-src');
        video.load();
      });
      refreshPreviews();
    }); });
  }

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
          if (!candidates.length) throw new Error('No visible logo colour');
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
    if (colorStatus) colorStatus.hidden = false;
    if (colorStatus) colorStatus.textContent = 'Analysing visible colours in the light mode logo…';
    pendingColorAnalysis = extractColors(url).then(function (colors) {
      if (request !== colorRequest) return;
      primaryInput.value = colors[0];
      secondaryInput.value = colors[1];
      syncBackgroundColours();
      if (colorStatus) colorStatus.textContent = 'Suggested colours applied from the light mode logo. Review them, then save Branding.';
    }).catch(function () {
      if (request !== colorRequest) return;
      if (colorStatus) colorStatus.textContent = 'This logo could not be analysed. You can choose colours manually below.';
    }).finally(function () {
      if (request === colorRequest && saveButton) saveButton.disabled = false;
    });
  }

  var agencyForm = document.querySelector('#mozzy-branding-form');
  if (agencyForm) {
    var managedFields = [];
    try { managedFields = JSON.parse(agencyForm.getAttribute('data-mozzy-managed-fields') || '[]'); } catch (error) {}
    managedFields.forEach(function (field) {
      var name = ['logo_light', 'logo_dark', 'agency_favicon'].indexOf(field) !== -1 ? field + '_id' : field;
      agencyForm.querySelectorAll('[name="' + name + '"]').forEach(function (input) {
        input.disabled = true;
        var row = input.closest('tr');
        if (row && !row.classList.contains('mozzy-agency-managed')) {
          row.classList.add('mozzy-agency-managed');
          var note = document.createElement('p');
          note.className = 'description';
          note.textContent = 'Managed by your agency in Mozzy.';
          row.querySelector('td').appendChild(note);
        }
        var picker = input.closest('[data-mozzy-logo-picker]');
        if (picker) picker.querySelectorAll('button').forEach(function (button) { button.disabled = true; });
      });
      // Managed selection stays read-only; browsing and previews remain available.
    });
    if (managedFields.indexOf('primary') !== -1 || managedFields.indexOf('secondary') !== -1) {
      var matchColors = agencyForm.querySelector('[data-mozzy-logo-colors]');
      if (matchColors) matchColors.disabled = true;
    }
  }

  if (!window.wp || !wp.media) return;

  document.querySelectorAll('[data-mozzy-logo-picker]').forEach(function (picker) {
    var select = picker.querySelector('[data-mozzy-logo-select]');
    var colors = picker.getAttribute('data-mode') === 'light' ? document.querySelector('[data-mozzy-logo-colors]') : null;
    var input = picker.querySelector('[data-mozzy-logo-id]');
    var preview = picker.querySelector('[data-mozzy-logo-preview]');
    var mode = picker.getAttribute('data-mode');

    select.addEventListener('click', function () {
      var frame = wp.media({ title: picker.getAttribute('data-media-title') || 'Choose ' + mode + ' mode admin bar logo', library: { type: 'image' }, multiple: false });
      frame.on('select', function () {
        var image = frame.state().get('selection').first().toJSON();
        input.value = image.id;
        preview.src = image.sizes && image.sizes.medium ? image.sizes.medium.url : image.url;
        preview.hidden = false;
        select.textContent = select.getAttribute('data-change-label') || 'Change logo';
        if (colors) {
          colors.hidden = false;
          suggestColors(preview.src);
        }
      });
      frame.open();
    });

    if (colors) colors.addEventListener('click', function () { suggestColors(preview.src); });
  });
})();
