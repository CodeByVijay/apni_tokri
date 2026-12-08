/*
 * Veggie Tokri — header delivery-location selector (Phase 2).
 * Isolated module: lazy-loads the Google Maps JavaScript API only when the map
 * step opens, talks to existing /ajax/address/* + /ajax/delivery/select-address.php
 * endpoints. The browser Maps key comes from the server-rendered config; the
 * server-side Google credential is never sent to the page.
 * Requires jQuery. Loaded on every public page (small, deferred).
 */
(function ($, window, document) {
  'use strict';
  if (!$) return;

  var $modal = $('#at-delivery-modal');
  if (!$modal.length) return;

  var CFG = {};
  var DLV_MSG = {};
  try {
    var el = document.getElementById('at-dl-config');
    if (el) CFG = JSON.parse(el.textContent || '{}');
  } catch (e) {
    CFG = {};
  }
  try {
    var msgEl = document.getElementById('at-delivery-msgs');
    if (msgEl) DLV_MSG = JSON.parse(msgEl.textContent || '{}');
  } catch (e2) {
    DLV_MSG = {};
  }
  function dlvMsg(key, fallback) {
    return DLV_MSG[key] != null && DLV_MSG[key] !== '' ? DLV_MSG[key] : fallback;
  }
  var MAP_CFG = CFG.map || {};

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m && m.getAttribute ? (m.getAttribute('content') || '') : '';
  }

  function debounce(fn, ms) {
    var t = null;
    return function () {
      var a = arguments, ctx = this;
      window.clearTimeout(t);
      t = window.setTimeout(function () { fn.apply(ctx, a); }, ms);
    };
  }

  function validCoord(lat, lng) {
    return typeof lat === 'number' && typeof lng === 'number' && isFinite(lat) && isFinite(lng) &&
      lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180 && !(lat === 0 && lng === 0);
  }

  var $steps = $modal.find('[data-at-dl-step]');
  var $msg = $modal.find('[data-at-dl-msg]');
  var $savedList = $modal.find('.at-dl__saved-list');
  var $dlg = $modal.find('.at-modal.at-dl');
  var pageScrollY = 0;
  var docTouchBound = false;
  var dlgTouchBound = false;
  var DL_DEBUG = /(?:^|[?&])at_dl_debug=1(?:&|$)/.test(window.location.search);
  var touchTrack = { lastY: 0, carrier: null, mode: 'none' };
  var userEdited = {};
  var autoFilled = {};
  var origValues = {};

  function dlLog() {
    if (!DL_DEBUG) return;
    if (window.console && console.log) {
      var args = ['[at-dl]'];
      for (var i = 0; i < arguments.length; i++) args.push(arguments[i]);
      console.log.apply(console, args);
    }
  }

  function nativePullToRefresh(enable) {
    var wantEnable = !!enable;
    try {
      if (window.VeggieTokriNativePtr) {
        if (wantEnable) {
          if (typeof window.VeggieTokriNativePtr.releaseForce === 'function') {
            window.VeggieTokriNativePtr.releaseForce();
          } else if (typeof window.VeggieTokriNativePtr.sync === 'function') {
            window.VeggieTokriNativePtr.sync();
          }
        } else if (typeof window.VeggieTokriNativePtr.forceDisable === 'function') {
          window.VeggieTokriNativePtr.forceDisable();
        } else if (typeof window.VeggieTokriNativePtr.apply === 'function') {
          window.VeggieTokriNativePtr.apply(false);
        }
        dlLog('native ptr overlay', wantEnable ? 'release' : 'suppress');
        return;
      }
    } catch (e0) {
      dlLog('native ptr helper error', e0);
    }
    try {
      if (window.VeggieTokriAndroid && typeof window.VeggieTokriAndroid.setPullToRefreshEnabled === 'function') {
        window.VeggieTokriAndroid.setPullToRefreshEnabled(wantEnable);
        dlLog('native setPullToRefreshEnabled', wantEnable);
      } else {
        dlLog('native bridge unavailable');
      }
    } catch (e1) {
      dlLog('native bridge error', e1);
    }
  }

  function canScrollY(el) {
    if (!el) return false;
    return el.scrollHeight > el.clientHeight + 2;
  }

  /** Active vertical scroll surface for a touch target (one scroller per step). */
  function scrollSurfaceForTarget(target) {
    if (!target || !$modal.hasClass('is-open')) {
      return { el: null, mode: 'none' };
    }
    var $t = $(target);
    if ($modal.find('.at-dl__step.is-active[data-at-dl-step="map"]').length &&
        $t.closest('.at-dl__mapwrap, .at-dl__map, [data-at-dl-map-el], .gm-style, .gm-style-moc').length) {
      return { el: null, mode: 'map' };
    }
    /* Text fields keep native caret scrolling; cards/actions use the step scroller. */
    if ($t.closest('input, textarea, select').length) {
      return { el: null, mode: 'interactive' };
    }
    var resultsEl = $(target).closest('.at-dl__results')[0];
    if (resultsEl && canScrollY(resultsEl)) {
      return { el: resultsEl, mode: 'results' };
    }
    var listEl = $(target).closest('[data-at-dl-scroll-saved]')[0];
    if (listEl && canScrollY(listEl)) {
      return { el: listEl, mode: 'saved' };
    }
    var step = $modal.find('.at-dl__step.is-active')[0];
    if (!step) return { el: null, mode: 'static' };
    var stepName = step.getAttribute('data-at-dl-step') || '';
    // Every step (choose / map / form) is its own single vertical scroller.
    if (canScrollY(step)) return { el: step, mode: 'step' };
    return { el: null, mode: 'static' };
  }

  function scrollEdges(el) {
    var top = el.scrollTop <= 0;
    var max = el.scrollHeight - el.clientHeight;
    var bottom = el.scrollTop >= max - 1;
    return { top: top, bottom: bottom, scrollTop: el.scrollTop, max: max };
  }

  function onDialogTouchStart(e) {
    if (!document.body.classList.contains('at-dl-scroll-lock')) return;
    if (!e.touches || !e.touches.length) return;
    touchTrack.lastY = e.touches[0].clientY;
    var surf = scrollSurfaceForTarget(e.target);
    touchTrack.carrier = surf.el;
    touchTrack.mode = surf.mode;
    dlLog('touchstart', surf.mode, surf.el && surf.el.className);
  }

  function onDialogTouchMove(e) {
    if (!document.body.classList.contains('at-dl-scroll-lock')) return;
    if (!e.touches || !e.touches.length) return;
    if (touchTrack.mode === 'map' || touchTrack.mode === 'interactive') return;

    var y = e.touches[0].clientY;
    var dy = y - touchTrack.lastY;
    touchTrack.lastY = y;

    if (touchTrack.mode === 'static') {
      if (Math.abs(dy) > 0.5) {
        e.preventDefault();
        dlLog('prevent static overscroll', dy);
      }
      return;
    }

    var el = touchTrack.carrier;
    if (!el) {
      e.preventDefault();
      return;
    }

    var edge = scrollEdges(el);
    var prevent = (dy > 0 && edge.top) || (dy < 0 && edge.bottom);
    if (prevent) {
      e.preventDefault();
      dlLog('prevent boundary', touchTrack.mode, { dy: dy, edge: edge });
    }
  }

  function onDialogTouchEnd() {
    touchTrack.carrier = null;
    touchTrack.mode = 'none';
  }

  function onDocTouchMoveOutside(e) {
    if (!document.body.classList.contains('at-dl-scroll-lock')) return;
    if ($modal[0] && e.target && $modal[0].contains(e.target)) return;
    e.preventDefault();
  }

  function bindTouchIsolation() {
    if (!dlgTouchBound && $dlg.length) {
      dlgTouchBound = true;
      var d = $dlg[0];
      d.addEventListener('touchstart', onDialogTouchStart, { passive: true });
      d.addEventListener('touchmove', onDialogTouchMove, { passive: false });
      d.addEventListener('touchend', onDialogTouchEnd, { passive: true });
      d.addEventListener('touchcancel', onDialogTouchEnd, { passive: true });
    }
    if (!docTouchBound) {
      docTouchBound = true;
      document.addEventListener('touchmove', onDocTouchMoveOutside, { passive: false, capture: true });
    }
  }

  function unbindTouchIsolation() {
    /* Listeners stay attached; handlers no-op when lock class removed. */
  }

  function lockPageScroll() {
    if (document.body.classList.contains('at-dl-scroll-lock')) {
      return;
    }
    pageScrollY = window.scrollY || window.pageYOffset || 0;
    $('html').addClass('at-dl-scroll-lock');
    $('body').addClass('at-modal-open at-dl-scroll-lock').css('top', '-' + pageScrollY + 'px');
    bindTouchIsolation();
    nativePullToRefresh(false);
    dlLog('modal open lock', { scrollY: pageScrollY });
  }

  function unlockPageScroll() {
    if (!document.body.classList.contains('at-dl-scroll-lock')) return;
    var y = pageScrollY;
    $('html').removeClass('at-dl-scroll-lock');
    $('body').removeClass('at-dl-scroll-lock').css('top', '');
    if (!$('.at-modal-backdrop.is-open').length) {
      $('body').removeClass('at-modal-open');
    }
    touchTrack.carrier = null;
    touchTrack.mode = 'none';
    nativePullToRefresh(true);
    window.scrollTo(0, y);
    dlLog('modal closed unlock', { restoreY: y });
  }

  function newSessionToken() {
    if (!window.crypto || !window.crypto.getRandomValues) return String(Date.now()) + '-' + Math.random();
    var b = new Uint8Array(16);
    window.crypto.getRandomValues(b);
    var h = '';
    for (var i = 0; i < b.length; i++) h += (b[i] < 16 ? '0' : '') + b[i].toString(16);
    return h;
  }

  var sessionToken = newSessionToken();

  /* Every new location selection (search pick, GPS fix, map confirm) bumps this
     token; in-flight lookups for the previous selection are dropped so a slow
     response can never overwrite the customer's newer choice. */
  var locSeq = 0;
  function beginSelection() {
    userEdited = {};
    autoFilled = {};
    origValues = {};
    cancelGps();
    return ++locSeq;
  }

  function showStep(name) {
    $steps.each(function () {
      var on = this.getAttribute('data-at-dl-step') === name;
      $(this).prop('hidden', !on).toggleClass('is-active', on);
    });
    var active = $modal.find('.at-dl__step.is-active')[0];
    if (active) active.scrollTop = 0;
    $savedList.each(function () { this.scrollTop = 0; });
    if (name === 'map') {
      ensureMap();
    }
  }

  function showMsg(text, kind) {
    if (!text) {
      $msg.prop('hidden', true).text('').removeClass('is-ok is-err is-warn');
      return;
    }
    $msg.prop('hidden', false).text(text).removeClass('is-ok is-err is-warn').addClass('is-' + (kind || 'err'));
  }

  function showFormErr(text) {
    var $err = $modal.find('[data-at-dl-formerr]');
    if (!text) {
      $err.prop('hidden', true).text('');
      return;
    }
    $err.prop('hidden', false).text(text);
  }

  function clearCoverageUi() {
    showFormErr('');
    $modal.find('[data-at-dl-formsvc]').prop('hidden', true).text('').removeClass('is-ok is-err is-warn');
  }

  function updateHeader(title, subtitle) {
    if (title) $('[data-at-loc-title]').text(title);
    $('[data-at-loc-pin]').text(subtitle ? ' · ' + subtitle : '');
  }

  /* ------------------------------------------------------------- search */

  var $search = $modal.find('[data-at-dl-search]');
  var $results = $modal.find('[data-at-dl-results]');
  var searchXhr = null;

  var $searchClear = $modal.find('[data-at-dl-search-clear]');
  var $searchSpin = $modal.find('[data-at-dl-search-spinner]');
  var $searchEmpty = $modal.find('[data-at-dl-search-empty]');

  function setSearchLoading(on) {
    $searchSpin.prop('hidden', !on);
    $modal.find('[data-at-dl-searchwrap]').toggleClass('is-loading', !!on).attr('aria-busy', on ? 'true' : 'false');
  }

  function setSearchEmpty(text) {
    if (!text) {
      $searchEmpty.prop('hidden', true).text('');
      return;
    }
    $searchEmpty.prop('hidden', false).text(text);
  }

  function syncSearchClear() {
    $searchClear.prop('hidden', !$.trim($search.val() || ''));
  }

  function hideResults() {
    $results.prop('hidden', true).empty();
    $search.attr('aria-expanded', 'false');
    setSearchEmpty('');
  }

  function renderResults(list) {
    $results.empty();
    if (!list.length) {
      $results.prop('hidden', true);
      return;
    }
    $.each(list, function (_, s) {
      var label = s.label || s.description || s.formatted_address || '';
      if (!label) return;
      var $li = $('<li>');
      if (s.disabled || s.type === 'notice') {
        $li.append($('<div class="at-dl__result at-dl__result--notice">')
          .append($('<strong>').text(label))
          .append(s.detail ? $('<small>').text(s.detail) : null));
        $results.append($li);
        return;
      }
      var $btn = $('<button type="button" class="at-dl__result">');
      $btn.append($('<strong>').text(label));
      if (s.detail) $btn.append($('<small>').text(s.detail));
      $btn.on('click', function () { pickSuggestion(s); });
      $li.append($btn);
      $results.append($li);
    });
    $results.prop('hidden', false);
    $search.attr('aria-expanded', 'true');
  }

  var runSearch = debounce(function () {
    var q = $.trim($search.val() || '');
    if (!CFG.searchEnabled || q.length < (CFG.minChars || 3)) {
      if (searchXhr && searchXhr.abort) searchXhr.abort();
      setSearchLoading(false);
      hideResults();
      if (CFG.searchEnabled && q.length > 0) {
        setSearchEmpty('Keep typing — enter at least ' + (CFG.minChars || 3) + ' characters to search.');
      }
      return;
    }
    if (searchXhr && searchXhr.abort) searchXhr.abort();
    setSearchLoading(true);
    searchXhr = $.ajax({
      url: CFG.autocompleteUrl,
      method: 'POST',
      dataType: 'json',
      data: { _csrf_token: csrf(), q: q, session_token: sessionToken }
    }).done(function (res) {
      setSearchLoading(false);
      if (!res || !res.success) {
        hideResults();
        setSearchEmpty('Search is unavailable right now. Try the map or enter your address manually.');
        return;
      }
      var list = (res.data && res.data.suggestions) || [];
      renderResults(list);
      var hasPickable = false;
      $.each(list, function (_, s) { if (!(s.disabled || s.type === 'notice')) hasPickable = true; });
      setSearchEmpty(list.length ? '' : dlvMsg('searchEmpty', 'We couldn\u2019t find that location. Try searching with a nearby area, street or landmark.'));
    }).fail(function (xhr) {
      if (xhr && xhr.statusText === 'abort') return;
      setSearchLoading(false);
      hideResults();
      setSearchEmpty('Could not search right now. Check your connection, or use the map or manual entry.');
    });
  }, CFG.debounceMs || 400);

  $search.on('input', function () {
    syncSearchClear();
    setSearchEmpty('');
    runSearch();
  });
  $searchClear.on('click', function () {
    if (searchXhr && searchXhr.abort) searchXhr.abort();
    $search.val('');
    setSearchLoading(false);
    hideResults();
    syncSearchClear();
    $search.trigger('focus');
  });
  $search.on('focus', function () {
    if ($results.children().length) $results.prop('hidden', false);
  });
  $modal.on('click', function (e) {
    if (!$(e.target).closest('[data-at-dl-searchwrap], [data-at-dl-results]').length) hideResults();
  });

  function pickSuggestion(s) {
    hideResults();
    $search.val('');
    syncSearchClear();
    var seq = beginSelection();
    // Google Autocomplete predictions carry only place_id + text — address
    // components and coordinates must come from a Place Details lookup.
    if (s.provider === 'google' && s.needs_details && s.place_id && CFG.googlePlaceDetailsUrl) {
      fetchGooglePlace(s, seq);
      return;
    }
    // Photon returns `lat`/`lng`; a Google-shaped suggestion carries `latitude`/`longitude`.
    var lat = parseFloat(s.lat !== undefined ? s.lat : s.latitude);
    var lng = parseFloat(s.lng !== undefined ? s.lng : s.longitude);
    if (validCoord(lat, lng)) {
      // Fill whatever the suggestion already knows, then drop the pin on the map so
      // the customer can fine-tune before confirming — the exact address text is
      // reverse-geocoded again on confirm.
      applyAddressToForm(s);
      mapCoords = { lat: lat, lng: lng };
      mapPickMode = 'pinned';
      mapOpenSeq = seq;
      showMsg('', null);
      showStep('map');
      ensureGoogleMaps().then(function () {
        initMap();
        if (map && seq === locSeq) {
          setMapPoint(lat, lng, false);
          map.setZoom(17);
        }
      }).catch(function (err) {
        showMapUnavailable(err);
      });
      return;
    }
    // Provider returned no coordinates: keep any components it did return and the
    // label as a last-resort area hint — let the customer finish manually.
    applyAddressToForm(s);
    if (!userEdited.area && !field('area').val()) field('area').val(s.label || s.description || '');
    clearCoords();
    showMsg('We found the area — please confirm the exact details below.', 'warn');
    showStep('form');
  }

  var selectedPlaceId = null;

  /* Google Places selection: keep the chosen place_id, resolve it through the
     server-side Place Details endpoint (field-masked response → normalized
     components), then run the same shared autofill pipeline as GPS/map. */
  function fetchGooglePlace(s, seq) {
    selectedPlaceId = s.place_id;
    showStep('form');
    showMsg('Fetching address details…', 'warn');
    $.ajax({
      url: CFG.googlePlaceDetailsUrl,
      method: 'POST',
      dataType: 'json',
      timeout: 15000,
      data: { _csrf_token: csrf(), place_id: s.place_id, session_token: sessionToken }
    }).done(function (res) {
      if (seq !== locSeq) return;
      var a = res && res.data ? res.data.address : null;
      if (!res || !res.success || !a) {
        clearCoords();
        showMsg((res && res.error && res.error.message) || 'Could not load that place — please enter the address below.', 'warn');
        return;
      }
      var lat = parseFloat(a.latitude);
      var lng = parseFloat(a.longitude);
      applyAddressToForm(a);
      if (!validCoord(lat, lng)) {
        clearCoords();
        showMsg('This place has no exact coordinates — please confirm the address details or pick it on the map.', 'warn');
        return;
      }
      setCoords(lat, lng, true, 'Address filled from your search. Please verify your address details before saving.');
      showMsg('', null);
    }).fail(function (xhr) {
      if (seq !== locSeq) return;
      clearCoords();
      var m = 'Could not load the address details — please enter the address below.';
      try {
        if (xhr && xhr.responseJSON && xhr.responseJSON.error && xhr.responseJSON.error.message) m = xhr.responseJSON.error.message;
      } catch (e) { /* ignore */ }
      showMsg(m, 'warn');
    }).always(function () {
      // Place Details concludes Google's billing session — rotate the token so
      // the next search starts a fresh session (per Places API session rules).
      sessionToken = newSessionToken();
    });
  }

  /* ------------------------------------------------------------- map */

  var gmapsPromise = null;
  var gmapsReady = false;
  var map = null;
  var marker = null;
  var mapCoords = null;
  /** @type {'fresh'|'pinned'|'resume'} mapPickMode — how to centre when the map step opens */
  var mapPickMode = 'resume';
  var mapOpenSeq = 0;
  var mapAutoGpsStarted = false;
  var mapPointFromGps = false;
  var mapRevSeq = 0;
  var mapRevTimer = null;
  var mapRevXhr = null;
  var $mapLoading = $modal.find('[data-at-dl-maploading]');
  var $mapPoint = $modal.find('[data-at-dl-mappoint]');
  var $mapConfirm = $modal.find('[data-at-dl-mapconfirm]');
  var GMAPS_CFG = CFG.googleMaps || {};

  // Cost control: the Maps JS API is injected only when the map step opens,
  // once per page. One ping per open feeds the server usage dashboard —
  // browser map loads are billed by Google but invisible to server metering.
  function reportMapLoad(ok) {
    if (!CFG.mapLoadPingUrl) return;
    $.ajax({
      url: CFG.mapLoadPingUrl,
      method: 'POST',
      dataType: 'json',
      timeout: 5000,
      data: { _csrf_token: csrf(), ok: ok ? '1' : '0' }
    });
  }

  function ensureGoogleMaps() {
    if (gmapsPromise) return gmapsPromise;
    gmapsPromise = new Promise(function (resolve, reject) {
      if (gmapsReady && window.google && window.google.maps && window.google.maps.Map) return resolve();
      var key = typeof GMAPS_CFG.apiKey === 'string' ? GMAPS_CFG.apiKey : '';
      if (GMAPS_CFG.enabled === false || key === '') {
        return reject(new Error('map_key_missing'));
      }
      var settled = false;
      var cbName = '__atGmapsLoaded';
      var script = null;
      var finish = function (err) {
        if (settled) return;
        settled = true;
        try { delete window[cbName]; } catch (e) { window[cbName] = undefined; }
        if (err) {
          if (script && script.parentNode) script.parentNode.removeChild(script);
          // Transient failures may retry on the next open; a rejected key will not.
          if (err.message === 'map_load_failed' || err.message === 'map_load_timeout') gmapsPromise = null;
          reject(err);
          return;
        }
        gmapsReady = true;
        resolve();
      };
      window[cbName] = function () {
        if (window.google && window.google.maps && window.google.maps.Map) finish(null);
        else finish(new Error('map_load_failed'));
      };
      var prevAuthFailure = window.gm_authFailure;
      window.gm_authFailure = function () {
        if (typeof prevAuthFailure === 'function') {
          try { prevAuthFailure(); } catch (e) { /* ignore */ }
        }
        // Google calls this for key/referrer/billing failures — before the
        // callback when unlucky, or any time after the map has loaded.
        if (settled) showMapUnavailable(new Error('map_key_rejected'));
        else finish(new Error('map_key_rejected'));
      };
      script = document.createElement('script');
      script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key) +
        '&loading=async&callback=' + cbName;
      script.async = true;
      script.onerror = function () { finish(new Error('map_load_failed')); };
      document.head.appendChild(script);
      window.setTimeout(function () { finish(new Error('map_load_timeout')); }, 15000);
    });
    // Keep the rejected promise handled even if the caller only uses .then().
    gmapsPromise.catch(function () { /* handled by callers */ });
    return gmapsPromise;
  }

  function setMapPoint(lat, lng, fromGps, accuracyM) {
    mapCoords = { lat: lat, lng: lng };
    mapPointFromGps = !!fromGps;
    var pos = { lat: lat, lng: lng };
    if (!marker) {
      marker = new window.google.maps.Marker({
        position: pos,
        map: map,
        draggable: true,
        title: 'Delivery pin — drag to move'
      });
      marker.addListener('dragend', function () {
        var p = marker.getPosition();
        if (!p) return;
        mapCoords = { lat: p.lat(), lng: p.lng() };
        mapPointFromGps = false;
        scheduleMapPointDescribe(false);
      });
    } else {
      marker.setPosition(pos);
      marker.setMap(map);
    }
    map.panTo(pos);
    scheduleMapPointDescribe(fromGps, accuracyM);
    $mapConfirm.prop('disabled', false);
    mapPickMode = 'pinned';
  }

  function describePointCoords(fromGps, accuracyM) {
    if (!mapCoords) {
      $mapPoint.text('No location selected yet.');
      return;
    }
    var prefix = fromGps ? 'Current location: ' : 'Pin: ';
    var suffix = ' — drag to adjust.';
    if (typeof accuracyM === 'number' && isFinite(accuracyM) && accuracyM > 0) {
      suffix = ' (accuracy about ' + Math.round(accuracyM) + ' m)' + suffix;
    }
    $mapPoint.text(prefix + mapCoords.lat.toFixed(5) + ', ' + mapCoords.lng.toFixed(5) + suffix);
  }

  function formatMapAddressLine(addr) {
    addr = addr || {};
    var parts = [];
    ['house_number', 'building_name', 'street', 'area', 'city'].forEach(function (k) {
      var v = addr[k];
      if (v !== null && v !== undefined && String(v).trim() !== '') parts.push(String(v).trim());
    });
    return parts.join(', ');
  }

  function scheduleMapPointDescribe(fromGps, accuracyM) {
    window.clearTimeout(mapRevTimer);
    mapRevSeq += 1;
    if (mapRevXhr && mapRevXhr.abort) {
      try { mapRevXhr.abort(); } catch (eAbort) { /* ignore */ }
      mapRevXhr = null;
    }
    describePointCoords(fromGps, accuracyM);
    if (!mapCoords || !CFG.reverseGeocodeUrl) return;
    var seq = mapRevSeq;
    mapRevTimer = window.setTimeout(function () {
      if (seq !== mapRevSeq || !mapCoords) return;
      var lat = mapCoords.lat;
      var lng = mapCoords.lng;
      var gpsFlag = fromGps;
      mapRevXhr = $.ajax({
        url: CFG.reverseGeocodeUrl,
        method: 'POST',
        dataType: 'json',
        timeout: 12000,
        data: { _csrf_token: csrf(), latitude: String(lat), longitude: String(lng) }
      }).done(function (res) {
        if (seq !== mapRevSeq) return;
        var line = res && res.success && res.data && res.data.address
          ? formatMapAddressLine(res.data.address) : '';
        if (line) {
          var prefix = gpsFlag ? 'Near you: ' : 'Pin: ';
          $mapPoint.text(prefix + line + ' — drag to adjust.');
        }
      }).fail(function () {
        if (seq !== mapRevSeq) return;
      }).always(function () {
        mapRevXhr = null;
      });
    }, 450);
  }

  function clearMapPin() {
    mapCoords = null;
    mapPointFromGps = false;
    mapRevSeq += 1;
    window.clearTimeout(mapRevTimer);
    if (mapRevXhr && mapRevXhr.abort) {
      try { mapRevXhr.abort(); } catch (eAbort2) { /* ignore */ }
      mapRevXhr = null;
    }
    if (marker) {
      marker.setMap(null);
    }
    $mapConfirm.prop('disabled', true);
    $mapPoint.text('No location selected yet.');
  }

  function fallbackMapCenter() {
    var fb = MAP_CFG.center || [22.7196, 75.8577];
    return { lat: fb[0], lng: fb[1] };
  }

  function prepareMapStep() {
    if (!map || !window.google || !window.google.maps) return;
    if (mapPickMode === 'fresh') {
      mapAutoGpsStarted = false;
      clearMapPin();
      var center = fallbackMapCenter();
      map.setCenter(center);
      map.setZoom(MAP_CFG.zoom || 13);
      $mapPoint.text('Finding your location…');
      mapTryAutoGps();
      return;
    }
    if (mapPickMode === 'pinned' && mapCoords && validCoord(mapCoords.lat, mapCoords.lng)) {
      setMapPoint(mapCoords.lat, mapCoords.lng, mapPointFromGps);
      map.setZoom(17);
      return;
    }
    var startLat = parseFloat(field('latitude').val());
    var startLng = parseFloat(field('longitude').val());
    if (validCoord(startLat, startLng)) {
      setMapPoint(startLat, startLng, false);
      map.setZoom(17);
      return;
    }
    clearMapPin();
    map.setCenter(fallbackMapCenter());
    map.setZoom(MAP_CFG.zoom || 13);
    $mapPoint.text('Pan the map and tap your delivery spot, or use the button above to detect your location.');
  }

  function mapTryAutoGps() {
    if (mapPickMode !== 'fresh' || mapAutoGpsStarted) return;
    mapAutoGpsStarted = true;
    var seq = mapOpenSeq;
    geolocate(
      function (lat, lng, meta) {
        if (seq !== locSeq || mapPickMode !== 'fresh' || !$modal.find('[data-at-dl-step="map"]').hasClass('is-active')) {
          return;
        }
        mapPickMode = 'pinned';
        setMapPoint(lat, lng, true, meta && meta.accuracy);
        map.setZoom(17);
        if (meta && meta.lowAccuracy) {
          showMsg('Location detected, but accuracy may be limited. Drag the pin to your building entrance before confirming.', 'warn');
        } else {
          showMsg('', null);
        }
      },
      function (msg) {
        if (seq !== locSeq || !$modal.find('[data-at-dl-step="map"]').hasClass('is-active')) return;
        showMsg(msg, 'warn');
        $mapPoint.text('Could not detect your location automatically. Pan the map, tap your delivery spot, or try the location button again.');
      }
    );
  }

  function initMap() {
    if (map) {
      window.setTimeout(function () { window.google.maps.event.trigger(map, 'resize'); }, 60);
      return;
    }
    var $mapEl = $modal.find('[data-at-dl-map-el]');
    if (!$mapEl.length) return;
    $mapLoading.prop('hidden', false);
    var startLat = parseFloat(field('latitude').val());
    var startLng = parseFloat(field('longitude').val());
    var hasStart = mapPickMode !== 'fresh' && validCoord(startLat, startLng);
    var fb = fallbackMapCenter();
    var center = hasStart ? { lat: startLat, lng: startLng } : fb;
    map = new window.google.maps.Map($mapEl[0], {
      center: center,
      zoom: hasStart ? 17 : (MAP_CFG.zoom || 13),
      maxZoom: MAP_CFG.maxZoom || 19,
      mapTypeId: 'roadmap',
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: false,
      zoomControl: true,
      scrollwheel: false,
      gestureHandling: 'greedy',
      clickableIcons: false
    });
    window.google.maps.event.addListenerOnce(map, 'idle', function () {
      $mapLoading.prop('hidden', true);
      reportMapLoad(true);
    });
    watchMapErrors($mapEl[0]);
    window.setTimeout(function () { $mapLoading.prop('hidden', true); }, 9000);
    map.addListener('click', function (e) {
      if (e && e.latLng) setMapPoint(e.latLng.lat(), e.latLng.lng(), false);
    });
    if (hasStart) {
      setMapPoint(center.lat, center.lng, false);
      map.setZoom(17);
    }
    window.setTimeout(function () { window.google.maps.event.trigger(map, 'resize'); }, 60);
    window.setTimeout(function () { window.google.maps.event.trigger(map, 'resize'); }, 280);
  }

  function mapUnavailableMessage(err) {
    if (err && (err.message === 'map_key_missing' || err.message === 'map_key_rejected')) {
      return 'The interactive map is unavailable right now. You can still enter your address manually.';
    }
    return 'Map could not be loaded. You can still enter your address manually.';
  }

  var mapErrObserver = null;
  // Invalid/restricted keys (and billing-off projects) render Google's own
  // gm-err-container instead of an interactive map — catch that and fall back.
  function watchMapErrors(el) {
    if (mapErrObserver || !window.MutationObserver || !el) return;
    mapErrObserver = new window.MutationObserver(function () {
      if (el.querySelector('.gm-err-container')) {
        showMapUnavailable(new Error('map_key_rejected'));
      }
    });
    mapErrObserver.observe(el, { childList: true, subtree: true });
    if (el.querySelector('.gm-err-container')) {
      showMapUnavailable(new Error('map_key_rejected'));
    }
  }

  function showMapUnavailable(err) {
    $mapLoading.prop('hidden', true);
    if (err && err.message === 'map_key_rejected') reportMapLoad(false);
    showMsg(mapUnavailableMessage(err), 'warn');
    showStep('form');
  }

  function ensureMap() {
    ensureGoogleMaps().then(function () {
      initMap();
      window.setTimeout(function () {
        if (map && window.google && window.google.maps) {
          window.google.maps.event.trigger(map, 'resize');
        }
        prepareMapStep();
      }, 80);
    }).catch(function (err) {
      showMapUnavailable(err);
    });
  }

  /* ------------------------------------------------------------- GPS */

  var GPS_DENIED_MSG = 'Location access is turned off for this site. Allow it in your browser or app settings, or choose \u201cSelect location on map\u201d or \u201cEnter address manually\u201d instead.';
  var gpsKnownDenied = false;
  var gpsActiveSeq = 0;
  var gpsWatchId = null;
  var GPS_ACC_GOOD_M = 80;
  var GPS_ACC_MAX_M = 2000;
  var GPS_BUDGET_MS = 12000;

  function cancelGps() {
    gpsActiveSeq += 1;
    if (gpsWatchId !== null && navigator.geolocation && navigator.geolocation.clearWatch) {
      try { navigator.geolocation.clearWatch(gpsWatchId); } catch (eCw) { /* ignore */ }
    }
    gpsWatchId = null;
  }

  /* If the user later re-enables location in browser settings, clear the flag. */
  function probeGeoPermission() {
    try {
      if (!navigator.permissions || !navigator.permissions.query) { gpsKnownDenied = false; return; }
      navigator.permissions.query({ name: 'geolocation' }).then(function (st) {
        gpsKnownDenied = st.state === 'denied';
      }, function () { gpsKnownDenied = false; });
    } catch (e) { gpsKnownDenied = false; }
  }

  /**
   * Fresh device coordinates with enableHighAccuracy, maximumAge 0, and a short
   * accuracy-improvement window (watchPosition). Calls onOk(lat, lng, meta).
   */
  function geolocate(onOk, onErr, opt) {
    opt = opt || {};
    if (window.isSecureContext === false) {
      onErr('Location needs a secure (HTTPS) connection. Please search or pick on the map.');
      return;
    }
    if (!('geolocation' in navigator) || !navigator.geolocation.getCurrentPosition) {
      onErr('This browser does not support location. Please search or pick on the map.');
      return;
    }
    if (gpsKnownDenied) {
      onErr(GPS_DENIED_MSG);
      probeGeoPermission();
      return;
    }

    cancelGps();
    var seq = gpsActiveSeq;
    var budgetMs = typeof opt.budgetMs === 'number' ? opt.budgetMs : GPS_BUDGET_MS;
    var accGood = typeof opt.accuracyGoodM === 'number' ? opt.accuracyGoodM : GPS_ACC_GOOD_M;
    var accMax = typeof opt.accuracyMaxM === 'number' ? opt.accuracyMaxM : GPS_ACC_MAX_M;
    var settled = false;
    var best = null;

    function stopWatch() {
      if (gpsWatchId !== null && navigator.geolocation.clearWatch) {
        try { navigator.geolocation.clearWatch(gpsWatchId); } catch (eSw) { /* ignore */ }
      }
      gpsWatchId = null;
    }

    function finishOk(lat, lng, accuracy, lowAccuracy) {
      if (settled || seq !== gpsActiveSeq) return;
      settled = true;
      stopWatch();
      onOk(lat, lng, { accuracy: accuracy, lowAccuracy: !!lowAccuracy });
    }

    function finishErr(msg) {
      if (settled || seq !== gpsActiveSeq) return;
      settled = true;
      stopWatch();
      onErr(msg);
    }

    function consider(pos) {
      if (settled || seq !== gpsActiveSeq || !pos || !pos.coords) return;
      var lat = pos.coords.latitude;
      var lng = pos.coords.longitude;
      var acc = typeof pos.coords.accuracy === 'number' ? pos.coords.accuracy : null;
      if (!validCoord(lat, lng)) return;
      if (!best || (acc !== null && (best.accuracy === null || acc < best.accuracy))) {
        best = { lat: lat, lng: lng, accuracy: acc };
      }
      if (acc !== null && acc <= accGood) {
        finishOk(lat, lng, acc, false);
      }
    }

    function geoFail(err) {
      if (settled || seq !== gpsActiveSeq) return;
      if (best) return;
      var msg = 'Location unavailable. Please search or pick on the map.';
      if (err && err.code === 1) { msg = GPS_DENIED_MSG; gpsKnownDenied = true; probeGeoPermission(); }
      else if (err && err.code === 3) msg = 'Location timed out. Please try again or pick on the map.';
      finishErr(msg);
    }

    var geoOpts = { enableHighAccuracy: true, maximumAge: 0 };
    navigator.geolocation.getCurrentPosition(consider, function () { /* watch may still succeed */ },
      $.extend({}, geoOpts, { timeout: Math.min(8000, budgetMs) }));
    if (navigator.geolocation.watchPosition) {
      gpsWatchId = navigator.geolocation.watchPosition(consider, function () { /* ignore */ }, geoOpts);
    }

    window.setTimeout(function () {
      if (settled || seq !== gpsActiveSeq) return;
      if (!best) {
        finishErr('Location unavailable. Please try again, or pick your spot on the map.');
        return;
      }
      var acc = best.accuracy;
      if (acc !== null && acc > accMax) {
        finishErr('Could not get an accurate enough location (about ' + Math.round(acc) +
          ' m uncertainty). Move to an open area, try again, or pick your spot on the map.');
        return;
      }
      finishOk(best.lat, best.lng, acc, acc === null || acc > accGood);
    }, budgetMs);
  }

  var $gpsSub = $modal.find('[data-at-dl-gps-sub]');

  $modal.on('click', '[data-at-dl-gps]', function () {
    var $btn = $(this);
    if ($btn.prop('disabled')) return;
    var seq = beginSelection();
    $btn.prop('disabled', true).addClass('is-busy');
    $gpsSub.text('Locating…');
    var reset = function () {
      $btn.prop('disabled', false).removeClass('is-busy');
      $gpsSub.text('Detect your location using GPS');
    };
    geolocate(
      function (lat, lng, meta) {
        if (seq !== locSeq) {
          reset();
          return;
        }
        /* Coarse GPS is never saved as a confirmed delivery point — the customer
           must place and confirm the pin on the map first. */
        if (meta && meta.lowAccuracy) {
          mapCoords = { lat: lat, lng: lng };
          mapPickMode = 'pinned';
          mapOpenSeq = seq;
          mapPointFromGps = true;
          setCoords(lat, lng, false, null, { showNote: false });
          reset();
          showMsg('Location found with limited accuracy. Drag the pin to your building entrance, then tap Confirm location.', 'warn');
          showStep('map');
          return;
        }
        setCoords(lat, lng, true, null, { showNote: false });
        $gpsSub.text('Fetching address…');
        reverseFill(lat, lng, seq, function (filled, errMsg) {
          reset();
          if (seq !== locSeq) return;
          if (filled) {
            setCoords(lat, lng, true, 'Location detected. Please verify your address details before saving.');
            showMsg('', null);
          } else {
            setCoords(lat, lng, true, null, { showNote: false });
            showMsg(errMsg || 'We could not fetch the address details for this location — please fill them in below.', 'warn');
          }
          showStep('form');
        });
      },
      function (msg) {
        reset();
        if (seq !== locSeq) return;
        showMsg(msg, 'warn');
      }
    );
  });

  $modal.on('click', '[data-at-dl-mapgps]', function () {
    var $btn = $(this);
    if ($btn.prop('disabled') || !map) return;
    var seq = locSeq;
    $btn.prop('disabled', true);
    $modal.find('[data-at-dl-mapgps-label]').text('Locating…');
    $mapPoint.text('Finding your location…');
    geolocate(
      function (lat, lng, meta) {
        $btn.prop('disabled', false);
        $modal.find('[data-at-dl-mapgps-label]').text('Use my current location');
        if (seq !== locSeq) return;
        setMapPoint(lat, lng, true, meta && meta.accuracy);
        map.setZoom(17);
        if (meta && meta.lowAccuracy) {
          showMsg('Location detected, but accuracy may be limited. Drag the pin to your building entrance before confirming.', 'warn');
        } else {
          showMsg('', null);
        }
      },
      function (msg) {
        $btn.prop('disabled', false);
        $modal.find('[data-at-dl-mapgps-label]').text('Use my current location');
        if (seq !== locSeq) return;
        showMsg(msg, 'warn');
        if (!mapCoords) {
          $mapPoint.text('Could not detect your location. Pan the map and tap your delivery spot.');
        }
      }
    );
  });

  /* ------------------------------------------------- reverse geocoding */

  function ajaxErrorMsg(res, xhr, fallback) {
    try {
      var e = res && res.error ? res.error : (xhr && xhr.responseJSON ? xhr.responseJSON.error : null);
      if (e && e.message) return String(e.message);
    } catch (ignore) { /* ignore */ }
    return fallback || null;
  }

  /* Reverse-geocode the confirmed coordinates and run the shared autofill.
     `seq` is the selection token captured when the user chose this location —
     a stale response is dropped before it can touch the form. The callback is
     always invoked so callers can reset their loading state. */
  function reverseFill(lat, lng, seq, done) {
    var finish = function (filled, errMsg) {
      if (typeof done === 'function') done(filled, errMsg);
    };
    $.ajax({
      url: CFG.reverseGeocodeUrl,
      method: 'POST',
      dataType: 'json',
      data: { _csrf_token: csrf(), latitude: String(lat), longitude: String(lng) },
      timeout: 12000
    }).done(function (res) {
      if (seq !== locSeq) {
        finish(false, null);
        return;
      }
      if (!res || !res.success) {
        finish(false, ajaxErrorMsg(res, null, null));
        return;
      }
      var a = res.data ? (res.data.address || {}) : {};
      finish(applyAddressToForm(a) > 0, null);
    }).fail(function (xhr) {
      finish(false, ajaxErrorMsg(null, xhr, null));
    });
  }

  /* ------------------------------------------------------------- form */

  var $form = $modal.find('[data-at-dl-form]');

  function field(name) {
    return $form.find('[name="' + name + '"]');
  }

  var DEFAULT_PINNOTE = 'Location confirmed on map. Please verify your address details before saving.';

  function setCoords(lat, lng, confirmed, noteText, opt) {
    opt = opt || {};
    var ok = confirmed && validCoord(lat, lng);
    field('latitude').val(ok ? String(lat) : '');
    field('longitude').val(ok ? String(lng) : '');
    field('location_confirmed').val(ok ? '1' : '0');
    var $note = $modal.find('[data-at-dl-pinnote]');
    var showNote = ok && opt.showNote !== false && noteText !== null && noteText !== '';
    if (showNote) {
      $note.find('[data-at-dl-pinnote-text]').text(noteText || DEFAULT_PINNOTE);
    }
    $note.prop('hidden', !showNote);
    if ($modal.find('[data-at-dl-step="form"]').hasClass('is-active')) {
      scheduleFormCoverageCheck();
    }
  }

  function clearCoords() {
    setCoords(0, 0, false);
    $modal.find('[data-at-dl-pinnote]').prop('hidden', true);
  }

  // Fields the customer has typed into are never overwritten by geocoded
  // values. autoFilled/origValues track what the pipeline wrote so a later
  // selection can refresh it — or restore the pre-fill value when the new
  // location does not provide that component (no stale text left behind).
  $form.on('input change', 'input[name], textarea[name], select[name]', function () {
    userEdited[this.name] = true;
    delete autoFilled[this.name];
    if (this.name === 'pincode') {
      clearCoords();
      scheduleFormCoverageCheck();
    } else if (this.name === 'latitude' || this.name === 'longitude') {
      scheduleFormCoverageCheck();
    }
  });

  var ADDR_FIELD_MAX = { house_number: 100, building_name: 150, street: 150, area: 150, landmark: 191, city: 128, state: 128 };

  /* Shared autofill for all three location methods. Accepts any normalized
     address shape — Google Place Details (building_name/postcode), the
     reverse-geocode router (street/area/pincode) or a raw suggestion — and
     returns how many form fields were populated. Missing components are left
     blank (or restored to their pre-fill value); nothing is fabricated. */
  function applyAddressToForm(addr) {
    addr = addr || {};
    var map = {
      house_number: addr.house_number,
      building_name: addr.building_name || addr.premise,
      street: addr.street || addr.road,
      area: addr.area || addr.sublocality || addr.suburb || addr.neighbourhood,
      landmark: addr.landmark,
      city: addr.city,
      state: addr.state,
      pincode: addr.pincode || addr.postcode
    };
    var filled = 0;
    $.each(map, function (name, raw) {
      var $f = field(name);
      if (!$f.length || userEdited[name]) return;
      var v = raw === null || raw === undefined ? '' : String(raw).trim();
      if (name === 'pincode') {
        v = v.replace(/\D/g, '').slice(0, 6);
      } else if (ADDR_FIELD_MAX[name]) {
        v = v.slice(0, ADDR_FIELD_MAX[name]);
      }
      if (v !== '') {
        if (origValues[name] === undefined) origValues[name] = $f.val();
        $f.val(v);
        autoFilled[name] = v;
        filled++;
      } else if (autoFilled[name] !== undefined) {
        $f.val(origValues[name] !== undefined ? origValues[name] : '');
        delete autoFilled[name];
      }
    });
    return filled;
  }

  /* "Other" addresses need a customer-facing name (e.g. Parents' Home). The
     field is revealed only for Other and is mandatory there; Home/Work keep
     their existing behaviour and the value is ignored server-side. */
  function syncOtherNameField() {
    var isOther = String($form.find('input[name="address_type"]:checked').val() || '') === 'Other';
    var $wrap = $modal.find('[data-at-dl-other-name]');
    $wrap.prop('hidden', !isOther);
    $wrap.find('input[name="address_name"]').prop('required', isOther);
  }

  $modal.on('change', '[data-at-dl-form] input[name="address_type"]', syncOtherNameField);

  var formCoverageSeq = 0;
  var formCoverageTimer = null;
  function scheduleFormCoverageCheck() {
    if (!CFG.checkPinUrl) return;
    window.clearTimeout(formCoverageTimer);
    formCoverageTimer = window.setTimeout(runFormCoverageCheck, 400);
  }

  function runFormCoverageCheck() {
    if (!$modal.find('[data-at-dl-step="form"]').hasClass('is-active')) return;
    var pin = $.trim(field('pincode').val() || '').replace(/\D/g, '').slice(0, 6);
    if (pin.length !== 6) {
      clearCoverageUi();
      return;
    }
    var lat = field('latitude').val();
    var lng = field('longitude').val();
    var payload = { _csrf_token: csrf(), pincode: pin };
    if (lat && lng) {
      payload.latitude = lat;
      payload.longitude = lng;
    }
    var seq = ++formCoverageSeq;
    $.ajax({
      url: CFG.checkPinUrl,
      method: 'POST',
      dataType: 'json',
      data: payload,
      timeout: 10000
    }).done(function (res) {
      if (seq !== formCoverageSeq) return;
      if (!$modal.find('[data-at-dl-step="form"]').hasClass('is-active')) return;
      var $svc = $modal.find('[data-at-dl-formsvc]');
      if (!$svc.length) return;
      var ok = res && res.success && res.data && res.data.serviceable === true;
      if (ok) {
        $svc.prop('hidden', false).text(dlvMsg('deliveryAvailable', 'Delivery available'))
          .removeClass('is-err is-warn').addClass('is-ok');
        showFormErr('');
        return;
      }
      var m = (res && res.data && res.data.message) || dlvMsg('generalMessage', '');
      if (!m) {
        clearCoverageUi();
        return;
      }
      var kind = res && res.data && res.data.requires_map_pin ? 'warn' : 'err';
      $svc.prop('hidden', false).text(m).removeClass('is-ok is-err is-warn').addClass('is-' + kind);
      showFormErr('');
    }).fail(function () {
      if (seq !== formCoverageSeq) return;
    });
  }
  $modal.on('click', '[data-at-dl-manual]', function () {
    beginSelection();
    selectedPlaceId = null;
    clearCoords();
    showMsg('', null);
    clearCoverageUi();
    showStep('form');
  });

  $modal.on('click', '[data-at-dl-map]', function () {
    var seq = beginSelection();
    selectedPlaceId = null;
    clearCoords();
    mapPickMode = 'fresh';
    mapAutoGpsStarted = false;
    mapOpenSeq = seq;
    showMsg('', null);
    showStep('map');
  });

  $modal.on('click', '[data-at-dl-back]', function () {
    showMsg('', null);
    showStep('choose');
  });

  $modal.on('click', '[data-at-dl-mapconfirm]', function () {
    if (!mapCoords || !validCoord(mapCoords.lat, mapCoords.lng)) return;
    var lat = mapCoords.lat, lng = mapCoords.lng;
    var seq = beginSelection();
    selectedPlaceId = null;
    setCoords(lat, lng, true, null, { showNote: false });
    var $btn = $(this);
    $btn.prop('disabled', true).text('Checking address…');
    reverseFill(lat, lng, seq, function (filled, errMsg) {
      $btn.prop('disabled', false).text('Confirm location');
      if (seq !== locSeq) return;
      if (filled) {
        setCoords(lat, lng, true, DEFAULT_PINNOTE);
        showMsg('', null);
      } else {
        setCoords(lat, lng, true, null, { showNote: false });
        showMsg(errMsg || 'We could not fetch the address details for this location — please fill them in below.', 'warn');
      }
      showStep('form');
    });
  });

  /* ------------------------------------------------------------- save */

  var CHECK_ICON_SVG = '<svg class="w-3 h-3" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';

  function selectedTagHtml() {
    return CHECK_ICON_SVG + ' Selected';
  }

  /* Keep the saved-address list in sync with the session selection: exactly one
     item carries .is-selected + the Selected tag, matching data.selected_saved_id. */
  function updateSavedSelection(data) {
    var selId = data && data.selected_saved_id !== null && data.selected_saved_id !== undefined
      ? String(data.selected_saved_id) : '';
    $modal.find('[data-at-dl-saved]').each(function () {
      var $b = $(this);
      var on = selId !== '' && String($b.attr('data-at-dl-saved')) === selId;
      $b.toggleClass('is-selected', on);
      if (on) {
        $b.attr('aria-current', 'true');
        var $top = $b.find('.at-dl__saved-top');
        var $tag = $top.find('.at-dl__tag--selected');
        if (!$tag.length) {
          $tag = $('<span class="at-dl__tag at-dl__tag--selected">').html(selectedTagHtml());
          $top.append($tag);
        }
      } else {
        $b.removeAttr('aria-current');
        $b.find('.at-dl__tag--selected').remove();
      }
    });
  }

  /* Tell cart/checkout UIs a new authoritative quote (or a failure) is available. */
  function notifyCartQuote(cart, cartError) {
    $(document).trigger('at:delivery-address-changed', [cart || null, cartError || null]);
  }

  function notifyCartQuoteError(message) {
    notifyCartQuote(null, message);
  }

  function savedIdOf(data) {
    if (!data || data.selected_saved_id === null || data.selected_saved_id === undefined) return '';
    return String(data.selected_saved_id).replace(/[^\d]/g, '');
  }

  function checkoutAddressRadio(selId) {
    var id = String(selId || '').replace(/[^\d]/g, '');
    if (!id) return $();
    return $('input[name="address_id"][form="checkout-form"]').filter(function () {
      return String(this.value) === id;
    });
  }

  function publishSelectionEpoch(epoch) {
    window.AT_deliverySelectionEpoch = epoch;
    var hidden = document.getElementById('checkout-selection-epoch');
    if (hidden) hidden.value = String(epoch);
  }

  /* A popup save can create an address that was not in the original checkout HTML. */
  function ensureCheckoutAddressOption(data) {
    var selId = savedIdOf(data);
    if (!selId) return $();
    var $radio = checkoutAddressRadio(selId);
    if ($radio.length) return $radio;
    var card = data.checkout_address || null;
    if (!document.getElementById('checkout-address') && !document.getElementById('checkout-form')) {
      return $();
    }
    var group = document.querySelector('#checkout-address-panel [role="radiogroup"]')
      || document.querySelector('#checkout-address [role="radiogroup"]');
    if (!group) {
      var host = document.getElementById('checkout-address') || document.getElementById('checkout-form');
      if (!host) return $();
      group = document.createElement('div');
      group.className = 'grid gap-3';
      group.setAttribute('role', 'radiogroup');
      group.setAttribute('aria-label', 'Saved delivery addresses');
      host.appendChild(group);
    }
    var label = document.createElement('label');
    label.className = 'at-addr-card';
    var input = document.createElement('input');
    input.type = 'radio';
    input.name = 'address_id';
    input.value = selId;
    input.className = 'mt-1';
    input.setAttribute('form', 'checkout-form');
    var body = document.createElement('span');
    body.className = 'at-addr-card__body';
    if (card && card.summary_html) {
      body.innerHTML = card.summary_html;
    } else {
      body.textContent = (data.address_line || (data.header && data.header.title) || 'Delivery address');
    }
    label.appendChild(input);
    label.appendChild(body);
    group.insertBefore(label, group.firstChild);
    var more = document.querySelector('[data-checkout-pick="address"] [data-checkout-pick-toggle]');
    if (more) {
      var count = group.querySelectorAll('input[name="address_id"]').length;
      var labelNode = more.childNodes[0];
      if (labelNode && labelNode.nodeType === 3) {
        labelNode.textContent = 'View all addresses (' + count + ') ';
      }
    }
    return $(input);
  }

  function ensureSavedListItem(data) {
    var selId = savedIdOf(data);
    if (!selId) return;
    if (!$savedList.length) {
      var $block = $('<div class="at-dl__saved">' +
        '<div class="at-dl__saved-head"><p class="at-dl__saved-title">Your saved addresses</p></div>' +
        '<ul class="at-dl__saved-list" data-at-dl-scroll-saved></ul></div>');
      $modal.find('[data-at-dl-step="choose"]').append($block);
      $savedList = $block.find('.at-dl__saved-list');
    }
    var exists = false;
    $savedList.find('[data-at-dl-saved]').each(function () {
      if (String($(this).attr('data-at-dl-saved')) === selId) exists = true;
    });
    if (exists) return;
    var card = data.checkout_address || {};
    var title = card.label || (data.header && data.header.subtitle) || 'Address';
    var line = data.address_line || '';
    var $btn = $('<button type="button" class="at-dl__saved-item at-focusable">').attr('data-at-dl-saved', selId);
    var $main = $('<span class="at-dl__saved-main">');
    var $top = $('<span class="at-dl__saved-top">');
    $top.append($('<strong>').text(title));
    $main.append($top);
    $main.append($('<span class="at-dl__saved-line">').text(line));
    $btn.append($main);
    $savedList.prepend($('<li>').append($btn));
  }

  /* On the checkout page, preselect the radio matching the session selection and
     re-run the server quote so pay button + summary stay consistent. */
  function syncCheckoutSelection(data) {
    var selId = savedIdOf(data);
    var $radio = ensureCheckoutAddressOption(data);
    if (!$radio.length && selId !== '') $radio = checkoutAddressRadio(selId);
    if ($radio.length) {
      var wasChecked = $radio.prop('checked');
      $radio.prop('checked', true);
      // .prop('checked') does not emit change; only dispatch when we actually
      // switched radios so checkout listeners persist + quote once.
      var radioEl = $radio[0];
      if (!wasChecked && radioEl && radioEl.dispatchEvent) {
        radioEl.dispatchEvent(new Event('change', { bubbles: true }));
        return;
      }
    }
    if (typeof window.AT_CHECKOUT_REFRESH_QUOTE === 'function') {
      window.AT_CHECKOUT_REFRESH_QUOTE();
    }
  }

  function applyDeliverySelectionResponse(data, options) {
    options = options || {};
    if (!data) return;
    if (data.selection_epoch != null) {
      var epoch = Number(data.selection_epoch);
      if (isFinite(epoch) && epoch < deliverySelectionEpoch) {
        return;
      }
      if (isFinite(epoch)) {
        deliverySelectionEpoch = epoch;
        publishSelectionEpoch(epoch);
      }
    }
    if (data.header) updateHeader(data.header.title, data.header.subtitle);
    ensureSavedListItem(data);
    updateSavedSelection(data);
    // Popup "Saved/Current" card must track the same session as the header strip.
    updateCurrentBanner(data);
    if (!options.skipCart) {
      notifyCartQuote(data.cart, data.cart_error);
    }
    if (!options.skipCheckoutSync) {
      syncCheckoutSelection(data);
    }
  }

  window.AT_applyDeliverySelection = function (data, options) {
    applyDeliverySelectionResponse(data, options || {});
  };

  function reconcileFromServer(done) {
    if (!CFG.selectionStateUrl) {
      if (done) done(false);
      return;
    }
    $.ajax({
      url: CFG.selectionStateUrl,
      method: 'POST',
      dataType: 'json',
      data: { _csrf_token: csrf() }
    }).done(function (res) {
      if (!res || !res.success || !res.data) {
        if (done) done(false);
        return;
      }
      var sel = savedIdOf(res.data);
      var radio = document.querySelector('input[name="address_id"][form="checkout-form"]:checked');
      var current = radio ? String(radio.value || '') : '';
      var changed = sel !== '' && current !== '' && sel !== current;
      var epoch = Number(res.data.selection_epoch);
      var sameEpoch = isFinite(epoch) && epoch === deliverySelectionEpoch;
      applyDeliverySelectionResponse(res.data, {
        skipCheckoutSync: !changed,
        skipCart: sameEpoch && !changed
      });
      if (done) done(changed);
    }).fail(function () {
      if (done) done(false);
    });
  }

  window.AT_reconcileDeliverySelection = reconcileFromServer;

  var checkoutPersistSeq = 0;

  /**
   * Persist a saved-address id as the session delivery selection (same endpoint
   * as the header modal). Used from checkout address radios.
   */
  window.AT_persistSavedAddress = function (savedId, callback) {
    if (!CFG.saveUrl || !savedId) {
      if (callback) callback(null);
      return;
    }
    var seq = ++checkoutPersistSeq;
    $.ajax({
      url: CFG.saveUrl,
      method: 'POST',
      dataType: 'json',
      data: { _csrf_token: csrf(), saved_address_id: String(savedId) }
    }).done(function (res) {
      if (seq !== checkoutPersistSeq) return;
      if (res && res.success && res.data) {
        applyDeliverySelectionResponse(res.data, { skipCheckoutSync: true });
      }
      if (callback) callback(res);
    }).fail(function (xhr) {
      if (seq !== checkoutPersistSeq) return;
      if (callback) callback(xhr && xhr.responseJSON ? xhr.responseJSON : null);
    });
  };

  function handleSaved(res) {
    clearAutoPromptDismissed();
    var data = res && res.data ? res.data : {};
    applyDeliverySelectionResponse(data);
    var svc = data.serviceable;
    if (svc === false) {
      showMsg(dlvMsg('manualSavedOutside', data.service_message || dlvMsg('generalMessage', '')), 'warn');
      showStep('choose');
      return;
    }
    var uiToast = (window.VeggieTokri && window.VeggieTokri.toast) ? window.VeggieTokri : window.ApniTokri;
    var msg = dlvMsg('locationUpdated', 'Your delivery location has been updated successfully.');
    if (uiToast && uiToast.toast && msg) uiToast.toast(msg, 'success');
    showMsg('', null);
    closeSelector();
  }

  function updateCurrentBanner(data) {
    var $cur = $modal.find('[data-at-dl-current]');
    if (!$cur.length) {
      $cur = $('<div class="at-dl__current" data-at-dl-current>' +
        '<span class="at-dl__tag" data-at-dl-current-tag>Current</span>' +
        '<div class="at-dl__current-text"><strong data-at-dl-current-title></strong>' +
        '<span data-at-dl-current-subtitle></span>' +
        '<span data-at-dl-current-line></span>' +
        '<span class="at-dl__status" data-at-dl-current-status hidden></span></div></div>');
      $modal.find('[data-at-dl-step="choose"]').prepend($cur);
    }
    $cur.find('[data-at-dl-current-title]').text(data.header && data.header.title ? data.header.title : 'Delivery address');
    var $curSub = $cur.find('[data-at-dl-current-subtitle]');
    if (!$curSub.length) {
      $curSub = $('<span data-at-dl-current-subtitle></span>');
      $cur.find('[data-at-dl-current-title]').after($curSub);
    }
    $curSub.text(data.header && data.header.subtitle ? data.header.subtitle : '');
    $cur.find('[data-at-dl-current-tag]').text(data.selected_kind === 'saved' ? 'Saved' : 'Current');
    $cur.find('[data-at-dl-current-line]').text(data.address_line || '');
    var $status = $cur.find('[data-at-dl-current-status]');
    if (data.serviceable === true) {
      $status.prop('hidden', false).attr('class', 'at-dl__status at-dl__status--ok')
        .empty().text(dlvMsg('deliveryAvailable', 'Delivery available'));
    } else if (data.serviceable === false) {
      var head = data.service_heading || dlvMsg('generalHeading', '');
      var body = data.service_message || dlvMsg('generalMessage', '');
      $status.prop('hidden', false).attr('class', 'at-dl__status at-dl__status--warn').empty();
      if (head) $status.append($('<strong class="block">').text(head));
      $status.append(document.createTextNode(body));
    } else {
      $status.prop('hidden', true).text('');
    }
  }

  function closeSelector() {
    cancelGps();
    mapRevSeq += 1;
    window.clearTimeout(mapRevTimer);
    var $backdrop = $('#at-delivery-modal');
    $backdrop.removeClass('is-open').attr('aria-hidden', 'true');
    $backdrop.find('.at-modal').off('keydown.atTrap');
    unlockPageScroll();
  }

  var saveSeq = 0;
  var deliverySelectionEpoch = Number(CFG.selectionEpoch);
  if (!isFinite(deliverySelectionEpoch) || deliverySelectionEpoch < 0) deliverySelectionEpoch = 0;
  publishSelectionEpoch(deliverySelectionEpoch);

  function postSave(payload, $busyBtn) {
    payload._csrf_token = csrf();
    var seq = ++saveSeq;
    var $controls = $modal.find('[data-at-dl-saved], [data-at-dl-save]');
    $controls.prop('disabled', true);
    $modal.attr('data-at-busy', '1'); // blocks accidental backdrop/Esc close mid-save
    if ($busyBtn) $busyBtn.addClass('is-busy');
    $.ajax({
      url: CFG.saveUrl,
      method: 'POST',
      dataType: 'json',
      data: payload
    }).done(function (res) {
      if (seq !== saveSeq) return;
      if (!res || !res.success) {
        var m = (res && res.error && res.error.message) || 'Could not save the address. Please try again.';
        if (res && res.errors) {
          showMsg('', null);
          var firstKey = Object.keys(res.errors)[0];
          var fe = firstKey ? String(res.errors[firstKey]) : m;
          showFormErr(fe || m);
        } else {
          showFormErr('');
          showMsg(m, 'err');
          notifyCartQuoteError(m);
        }
        return;
      }
      handleSaved(res);
    }).fail(function (xhr) {
      if (seq !== saveSeq) return;
      var m = 'Could not save the address. Please try again.';
      if (xhr && xhr.responseJSON && xhr.responseJSON.error && xhr.responseJSON.error.message) {
        m = xhr.responseJSON.error.message;
      }
      if (xhr && xhr.responseJSON && xhr.responseJSON.errors) {
        showMsg('', null);
        showFormErr(m);
      } else {
        showFormErr('');
        showMsg(m, 'err');
        notifyCartQuoteError(m);
      }
    }).always(function () {
      $controls.prop('disabled', false);
      $modal.removeAttr('data-at-busy');
      if ($busyBtn) $busyBtn.removeClass('is-busy');
    });
  }

  $form.on('submit', function (e) {
    e.preventDefault();
    showFormErr('');
    if (String($form.find('input[name="address_type"]:checked').val() || '') === 'Other' &&
        $.trim($form.find('input[name="address_name"]').val() || '') === '') {
      showFormErr('Enter a name for this address (for example Parents\u2019 Home, Friend\u2019s House, Shop or Office).');
      return;
    }
    var payload = {};
    $form.serializeArray().forEach(function (f) { payload[f.name] = f.value; });
    postSave(payload, $modal.find('[data-at-dl-save]'));
  });

  $modal.on('click', '[data-at-dl-saved]', function () {
    postSave({ saved_address_id: $(this).attr('data-at-dl-saved') }, $(this));
  });

  /* ------------------------------------------------------------- open */

  // Unlock only if the shared modal code really closed it (it refuses while a
  // save is in flight — see data-at-busy).
  function unlockIfClosed() {
    window.requestAnimationFrame(function () {
      if (!$modal.hasClass('is-open')) unlockPageScroll();
    });
  }
  $modal.on('click', '[data-at-modal-close]', unlockIfClosed);
  $modal.on('click', function (e) {
    if (e.target === $modal[0]) unlockIfClosed();
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape' && $modal.hasClass('is-open')) unlockIfClosed();
  });

  function reconcileDeliveryScrollLock() {
    if (!$modal.length) return;
    if ($modal.hasClass('is-open')) {
      if (!document.body.classList.contains('at-dl-scroll-lock')) {
        lockPageScroll();
      }
    } else if (document.body.classList.contains('at-dl-scroll-lock')) {
      unlockPageScroll();
    }
  }

  if (typeof MutationObserver !== 'undefined' && $modal.length) {
    new MutationObserver(function () {
      reconcileDeliveryScrollLock();
    }).observe($modal[0], { attributes: true, attributeFilter: ['class'] });
  }

  reconcileDeliveryScrollLock();

  window.addEventListener('pageshow', function () {
    reconcileDeliveryScrollLock();
  });

  $(document).on('click', '[data-at-open-modal="#at-delivery-modal"], [data-pin-change]', function () {
    lockPageScroll();
    beginSelection();
    selectedPlaceId = null;
    showMsg('', null);
    hideResults();
    $search.val('');
    syncSearchClear();
    setSearchLoading(false);
    syncOtherNameField();
    showStep('choose');
  });

  /* ------------------------------------------------ Phase 1: auto-open (guest, eligible pages) */

  var AUTO_DISMISS_SESSION_KEY = 'at_dl_auto_dismissed';

  function isConsentUiBlocking() {
    var banner = document.getElementById('at-consent');
    if (banner && !banner.hidden && banner.classList.contains('is-visible')) {
      return true;
    }
    var consentModal = document.getElementById('at-consent-modal');
    if (consentModal && !consentModal.hidden && consentModal.classList.contains('is-visible')) {
      return true;
    }
    return false;
  }

  function isOtherModalOpen() {
    return $('.at-ai-panel.is-modal').length > 0
      || $('.at-modal-backdrop.is-open').not('#at-delivery-modal').length > 0;
  }

  function markAutoPromptDismissed() {
    try {
      window.sessionStorage.setItem(AUTO_DISMISS_SESSION_KEY, '1');
    } catch (e0) {
      /* ignore */
    }
  }

  function clearAutoPromptDismissed() {
    try {
      window.sessionStorage.removeItem(AUTO_DISMISS_SESSION_KEY);
    } catch (e1) {
      /* ignore */
    }
  }

  function autoPromptDismissed() {
    try {
      return window.sessionStorage.getItem(AUTO_DISMISS_SESSION_KEY) === '1';
    } catch (e2) {
      return false;
    }
  }

  function prepareChooserUi() {
    beginSelection();
    selectedPlaceId = null;
    showMsg('', null);
    hideResults();
    $search.val('');
    syncSearchClear();
    setSearchLoading(false);
    syncOtherNameField();
    showStep('choose');
  }

  function openDeliverySelectorFromScript() {
    if (!$modal.length || $modal.hasClass('is-open')) {
      return;
    }
    prepareChooserUi();
    var $trigger = $('[data-at-open-modal="#at-delivery-modal"]').first();
    if ($trigger.length) {
      $trigger.trigger('click');
      return;
    }
    lockPageScroll();
    $modal.addClass('is-open').attr('aria-hidden', 'false');
  }

  function tryAutoOpenDeliveryModal() {
    if (!CFG.autoOpen) {
      return;
    }
    if (autoPromptDismissed()) {
      return;
    }
    if (!$modal.length || $modal.hasClass('is-open')) {
      return;
    }
    if (isOtherModalOpen()) {
      return;
    }
    if (isConsentUiBlocking()) {
      return;
    }
    openDeliverySelectorFromScript();
  }

  var autoOpenScheduled = false;
  function scheduleAutoOpenDeliveryModal() {
    if (!CFG.autoOpen || autoOpenScheduled) {
      return;
    }
    autoOpenScheduled = true;
    window.requestAnimationFrame(function () {
      window.requestAnimationFrame(function () {
        if (isConsentUiBlocking()) {
          document.addEventListener('at:consent:change', function onConsent() {
            window.setTimeout(tryAutoOpenDeliveryModal, 80);
          }, { once: true });
          return;
        }
        tryAutoOpenDeliveryModal();
      });
    });
  }

  function onManualDismissWithoutSave() {
    if ($modal.attr('data-at-busy') === '1') {
      return;
    }
    markAutoPromptDismissed();
  }

  $modal.on('click', '[data-at-modal-close]', function () {
    if (!$modal.hasClass('is-open')) {
      return;
    }
    onManualDismissWithoutSave();
  });
  $modal.on('click', function (e) {
    if (e.target === $modal[0] && $modal.hasClass('is-open')) {
      onManualDismissWithoutSave();
    }
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape' && $modal.hasClass('is-open') && $modal.attr('data-at-busy') !== '1') {
      onManualDismissWithoutSave();
    }
  });

  $(function () {
    scheduleAutoOpenDeliveryModal();
  });

  var reconcileTimer = null;
  function scheduleReconcile() {
    if (!CFG.selectionStateUrl) return;
    if (!document.getElementById('checkout-form') && !document.querySelector('[data-cart-delivery], [data-cart-delivery-banner-text]')) {
      return;
    }
    window.clearTimeout(reconcileTimer);
    reconcileTimer = window.setTimeout(function () {
      reconcileFromServer();
    }, 350);
  }
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') scheduleReconcile();
  });
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) reconcileFromServer();
  });
})(window.jQuery, window, document);
