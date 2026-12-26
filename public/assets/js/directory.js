(function () {
  'use strict';


  const initialBusinesses = Array.isArray(window.INITIAL_BUSINESSES) ? window.INITIAL_BUSINESSES : [];
  const initialPagination = (window.INITIAL_PAGINATION && typeof window.INITIAL_PAGINATION === 'object')
    ? window.INITIAL_PAGINATION
    : {
        page: 1,
        per_page: 25,
        total: initialBusinesses.length,
        total_pages: Math.max(1, Math.ceil(initialBusinesses.length / 25)),
      };

  const state = {
    businesses: initialBusinesses,
    pagination: initialPagination,
    sectors: window.INITIAL_SECTORS || [],
    placeHierarchy: window.PLACE_HIERARCHY || {},
    selectedSectorId: '',
    selectedSpecialtyId: '',
    selectedCountry: '',
    selectedCity: '',
    selectedFounder: '',
    selectedSchool: '',
    openNow: false,
    hasPerk: false,
    b2bReady: false,
    bookable: false,
    userLat: null,
    userLng: null,
    userAccuracy: null,
    isCustomOrigin: false,
    originKey: 'gps',
    originLabel: 'My Current Browser Location',
    radiusKm: '',
    searchQuery: '',
    explicitSort: '',
    activeSort: (initialPagination && initialPagination.sort) ? String(initialPagination.sort) : 'most_referenced',
    shortlistIds: new Set(),
    shortlistedRecords: new Map(),
    activeBusiness: null,
    focusedBusinessId: null,
    activeRoute: null, // { biz, fromLat, fromLng, originLabel, data }
    isLoading: false,
    fetchError: '',
    isConciergeMode: false,
    conciergeLoading: false,
    conciergeData: null,
    currentViewMode: 'grid',
  };

  const els = {
    searchInput: document.getElementById('search-q'),
    searchClearBtn: document.getElementById('btn-clear-search'),
    sectorSelect: document.getElementById('filter-sector'),
    specialtySelect: document.getElementById('filter-specialty'),
    countrySelect: document.getElementById('filter-country'),
    citySelect: document.getElementById('filter-city'),
    radiusSelect: document.getElementById('filter-radius'),
    nearMeBtn: document.getElementById('btn-near-me'),
    sortSelect: document.getElementById('sort-select'),
    cardsGrid: document.getElementById('cards-grid'),
    resultsCount: document.getElementById('results-count'),
    mapCanvas: document.getElementById('map-canvas'),
    mapFocusActions: document.getElementById('map-focus-actions'),
    mapRouteDrawer: document.getElementById('map-route-drawer'),
    modalBackdrop: document.getElementById('biz-modal-backdrop'),
    modalContent: document.getElementById('biz-modal-content'),
    shortlistCount: document.getElementById('shortlist-count'),
    shortlistExportBtn: document.getElementById('btn-export-shortlist'),
    conciergeToggleBtn: document.getElementById('btn-concierge-toggle'),
    conciergePanel: document.getElementById('concierge-panel'),
    conciergePanelInput: document.getElementById('concierge-panel-input'),
    conciergePanelSubmit: document.getElementById('btn-concierge-panel-submit'),
    conciergeExitBtn: document.getElementById('btn-concierge-exit'),
    conciergeModal: document.getElementById('concierge-consent-modal'),
    conciergeAcceptBtn: document.getElementById('btn-concierge-consent-accept'),
    conciergeCancelBtn: document.getElementById('btn-concierge-consent-cancel'),
    conciergeCloseBtn: document.getElementById('btn-close-concierge-modal'),
  };

  // Security (#186): Strictly enforce explicit http:// or https:// absolute URLs; reject javascript:, data:, vbscript:, or malformed inputs.
  function sanitizeHttpUrl(rawUrl) {
    if (typeof rawUrl !== 'string') return '';
    const trimmed = rawUrl.trim();
    if (!trimmed || !/^https?:\/\//i.test(trimmed)) return '';
    try {
      const u = new URL(trimmed);
      if (u.protocol === 'http:' || u.protocol === 'https:') {
        return u.toString();
      }
    } catch (_) {}
    return '';
  }

  function withOutboundAttribution(rawUrl) {
    const clean = sanitizeHttpUrl(rawUrl);
    if (!clean) return '';
    try {
      const u = new URL(clean);
      if (!u.searchParams.has('utm_source')) {
        u.searchParams.set('utm_source', 'busherianbiasharas.com');
      }
      if (!u.searchParams.has('utm_medium')) {
        u.searchParams.set('utm_medium', 'referral');
      }
      if (!u.searchParams.has('utm_campaign')) {
        u.searchParams.set('utm_campaign', 'alumni_directory');
      }
      return u.toString();
    } catch (_) {
      return '';
    }
  }

  function formatKenyaPhone(phone, country) {
    if (!phone) return '';
    const clean = String(phone).trim();
    if (!clean) return '';
    const isKenya = !country || country.toLowerCase() === 'kenya';
    if (!isKenya) return clean;

    const digits = clean.replace(/\D/g, '');
    if (!digits) return clean;

    // Transposition typo: 2457... -> +2547...
    if (/^245([71]\d{8})$/.test(digits)) {
      return '+254' + digits.slice(3);
    }
    // Redundant trunk zero after country code: 25407... -> +2547...
    if (/^2540([71]\d{8})$/.test(digits)) {
      return '+254' + digits.slice(4);
    }
    // Standard full Kenya (mobile 12-digit or landline)
    if (/^254([71]\d{8}|20\d{6,7})$/.test(digits)) {
      return '+' + digits;
    }
    // Local 9-digit without trunk 0 (or +7... / +1... missing 25/254)
    if (/^[71]\d{8}$/.test(digits)) {
      return '+254' + digits;
    }
    // Local 10-digit with trunk 0 (e.g. 07... or 01...)
    if (/^0([71]\d{8})$/.test(digits)) {
      return '+254' + digits.slice(1);
    }
    // Nairobi / Kenyan landline
    if (/^0?(20\d{6,7})$/.test(digits)) {
      return '+254' + digits.replace(/^0?/, '');
    }
    return clean;
  }

  function isValidLatLng(lat, lng) {
    if (lat === null || lat === '' || typeof lat === 'undefined') return false;
    if (lng === null || lng === '' || typeof lng === 'undefined') return false;
    const nLat = Number(lat);
    const nLng = Number(lng);
    return !isNaN(nLat) && !isNaN(nLng) && isFinite(nLat) && isFinite(nLng) &&
           nLat >= -90 && nLat <= 90 && nLng >= -180 && nLng <= 180;
  }

  function withBookingAttribution(rawUrl) {
    const clean = sanitizeHttpUrl(rawUrl);
    if (!clean) return '';
    try {
      const u = new URL(clean);
      if (!u.searchParams.has('utm_source')) {
        u.searchParams.set('utm_source', 'busherianbiasharas.com');
      }
      if (!u.searchParams.has('utm_medium')) {
        u.searchParams.set('utm_medium', 'referral');
      }
      if (!u.searchParams.has('utm_campaign')) {
        u.searchParams.set('utm_campaign', 'appointment_booking');
      }
      return u.toString();
    } catch (_) {
      return '';
    }
  }

  // Business initials extractor for blank school hero banner (#423)
  function getBusinessInitials(name) {
    if (!name || typeof name !== 'string') return 'BB';
    const clean = name.trim();
    if (!clean) return 'BB';

    // Handle camelCase or PascalCase in single words (e.g. "SasaSignal" -> "Sasa Signal")
    const spaced = clean.replace(/([a-z])([A-Z])/g, '$1 $2');
    const words = spaced.split(/[\s\-–—/]+/).filter(w => {
      const alphanumeric = w.replace(/[^a-zA-Z0-9]/g, '');
      return alphanumeric.length > 0;
    });

    if (words.length === 0) return 'BB';

    // Filter out leading article "The" if multiple words exist (e.g. "The Last Village Lodge" -> LVL)
    let significantWords = words;
    if (significantWords.length > 1 && /^the$/i.test(significantWords[0])) {
      significantWords = significantWords.slice(1);
    }

    if (significantWords.length >= 2) {
      const count = significantWords.length === 2 ? 2 : Math.min(significantWords.length, 3);
      const initials = significantWords.slice(0, count).map(w => {
        const match = w.match(/[a-zA-Z0-9]/);
        return match ? match[0].toUpperCase() : '';
      }).join('');
      return initials || 'BB';
    }

    // Single word: take up to first 2 characters
    const single = significantWords[0].replace(/[^a-zA-Z0-9]/g, '');
    if (single.length >= 2) {
      return single.slice(0, 2).toUpperCase();
    }
    return (single || 'BB').toUpperCase();
  }

  function getTodayEatIsoDate() {
    try {
      return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Africa/Nairobi',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
      }).format(new Date());
    } catch (_) {
      return new Date().toISOString().slice(0, 10);
    }
  }

  function hasMapTileConsent() {
    // Unbundled consent (#217 M-09): "Allow for Analysis" NEVER enables third-party OpenStreetMap tiles.
    // Map tiles load ONLY after explicit click on #btn-enable-osm-map ('bbiz_map_tiles_enabled' === 'yes').
    try {
      return localStorage.getItem('bbiz_map_tiles_enabled') === 'yes';
    } catch (_) {
      return false;
    }
  }

  function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function pluralizeUnitLabel(unitLabel) {
    if (!unitLabel) return 'Counties / States / Districts';
    const map = {
      'County': 'Counties',
      'State': 'States',
      'District': 'Districts',
      'Province': 'Provinces',
      'Region': 'Regions',
      'Governorate': 'Governorates',
      'Prefecture': 'Prefectures',
      'Parish': 'Parishes',
      'Emirate': 'Emirates',
      'Canton': 'Cantons',
      'Municipality': 'Municipalities',
      'Department': 'Departments',
      'Division': 'Divisions',
      'Province / Territory': 'Provinces & Territories',
      'State / Territory': 'States & Territories',
      'State / Union Territory': 'States & Union Territories',
      'County / Council': 'Counties & Councils'
    };
    return map[unitLabel] || (unitLabel + 's');
  }

  function populateCitiesDropdown(countryName) {
    if (!els.citySelect) return;
    const unitLabels = window.PLACE_UNIT_LABELS || {};
    const unitPlural = (countryName && unitLabels[countryName])
      ? pluralizeUnitLabel(unitLabels[countryName])
      : 'Counties / States / Districts';
    els.citySelect.innerHTML = `<option value="">📍 All ${escapeHtml(unitPlural)}</option>`;
    const places = new Set();
    if (countryName && Array.isArray(state.placeHierarchy[countryName])) {
      state.placeHierarchy[countryName].forEach(p => places.add(p));
    } else if (!countryName) {
      if (Array.isArray(state.placeHierarchy['Kenya'])) {
        state.placeHierarchy['Kenya'].forEach(p => places.add(p));
      }
      (state.businesses || []).forEach(b => {
        if (b.city_county) places.add(b.city_county);
      });
    }
    (state.businesses || []).forEach(b => {
      if ((!countryName || String(b.country || 'Kenya').toLowerCase() === String(countryName).toLowerCase()) && b.city_county) {
        places.add(b.city_county);
      }
    });
    Array.from(places).sort((a, b) => a.localeCompare(b)).forEach(city => {
      const opt = document.createElement('option');
      opt.value = city;
      opt.textContent = city;
      els.citySelect.appendChild(opt);
    });
  }

  function populateSpecialtiesDropdown(sectorId) {
    if (!els.specialtySelect) return;
    els.specialtySelect.innerHTML = '<option value="">All Specialties</option>';
    const sec = state.sectors.find(s => String(s.id) === String(sectorId));
    if (!sec || !Array.isArray(sec.specialties)) return;
    sec.specialties.forEach(sp => {
      const opt = document.createElement('option');
      opt.value = sp.id;
      opt.textContent = sp.name;
      els.specialtySelect.appendChild(opt);
    });
  }

  function getFocusedBusiness() {
    const pinned = state.businesses.filter(b => b && isValidLatLng(b.latitude, b.longitude));
    if (pinned.length === 1) {
      return pinned[0];
    }
    if (state.focusedBusinessId !== null) {
      const found = pinned.find(b => Number(b.id) === Number(state.focusedBusinessId));
      if (found) return found;
    }
    return null;
  }

  const ALLOWED_PAGE_SIZES = [30, 60, 90, 120];
  state.currentPage = Number(state.pagination.page) || 1;
  state.perPage = ALLOWED_PAGE_SIZES.includes(Number(state.pagination.per_page)) ? Number(state.pagination.per_page) : 30;

  let activeFetchController = null;
  let latestRequestSeq = 0;

  let offlineCatalogCache = Array.isArray(initialBusinesses) ? initialBusinesses.slice() : [];

  function evictListingFromClientCache(bizId) {
    if (!bizId) return;
    const numId = Number(bizId);
    offlineCatalogCache = offlineCatalogCache.filter(b => Number(b.id) !== numId);
    state.businesses = state.businesses.filter(b => Number(b.id) !== numId);
    extraLoadedBusinesses.delete(numId);
    if (navigator.serviceWorker && navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage({
        type: 'PURGE_LISTING',
        id: numId,
      });
    }
  }

  function evictTombstonesFromClient(tombstones) {
    if (!Array.isArray(tombstones) || tombstones.length === 0) return;
    const tombSet = new Set(tombstones.map(Number));
    offlineCatalogCache = offlineCatalogCache.filter(b => !tombSet.has(Number(b.id)));
    state.businesses = state.businesses.filter(b => !tombSet.has(Number(b.id)));
    tombstones.forEach(id => extraLoadedBusinesses.delete(Number(id)));
    if (navigator.serviceWorker && navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage({
        type: 'EVICT_TOMBSTONES',
        tombstones: tombstones,
      });
    }
  }

  function setOfflineBannerVisible(visible) {
    const banner = document.getElementById('pwa-offline-banner');
    if (!banner) return;
    banner.hidden = !visible;
  }

  function filterBusinessesClientSide(pool) {
    const list = Array.isArray(pool) ? pool : [];
    const qLower = (state.searchQuery || '').trim().toLowerCase();
    return list.filter((b) => {
      if (state.selectedSectorId) {
        const secMatch = String(b.sector_id) === String(state.selectedSectorId)
          || (b.secondary_sector_id && String(b.secondary_sector_id) === String(state.selectedSectorId));
        if (!secMatch) return false;
      }
      if (state.selectedSpecialtyId) {
        const specMatch = String(b.specialty_id) === String(state.selectedSpecialtyId)
          || (b.secondary_specialty_id && String(b.secondary_specialty_id) === String(state.selectedSpecialtyId));
        if (!specMatch) return false;
      }
      if (state.selectedCountry && String(b.country || 'Kenya').toLowerCase() !== String(state.selectedCountry).toLowerCase()) {
        return false;
      }
      if (state.selectedCity && String(b.city_county || '').toLowerCase() !== String(state.selectedCity).toLowerCase()) {
        return false;
      }
      if (state.selectedFounder) {
        const hasOptIn = b.founder_role === 'founder' || b.founder_role === 'co_founder';
        const fName = String(b.founder_name || '').trim().toLowerCase();
        if (!hasOptIn || !fName || fName !== String(state.selectedFounder).trim().toLowerCase()) {
          return false;
        }
      }
      if (state.selectedSchool === 'AHS' && b.school_badge !== 'AHS' && b.school_badge !== 'BOTH') {
        return false;
      }
      if (state.selectedSchool === 'AGHS' && b.school_badge !== 'AGHS' && b.school_badge !== 'BOTH') {
        return false;
      }
      if (state.openNow && (!b.hours_status || b.hours_status.state !== 'OPEN')) {
        return false;
      }
      if (state.hasPerk && !b.alumni_perk) {
        return false;
      }
      if (state.b2bReady && !b.b2b_ready && !b.accepts_lpo) {
        return false;
      }
      if (state.bookable && !b.is_bookable && !b.booking_enabled && !b.booking_url) {
        return false;
      }
      if (qLower) {
        const hay = [
          b.name,
          b.tagline,
          b.description,
          b.sector_name,
          b.specialty_name,
          b.secondary_sector_name,
          b.secondary_specialty_name,
          ((b.founder_role === 'founder' || b.founder_role === 'co_founder') ? b.founder_name : ''),
          b.area_neighborhood,
          b.city_county,
          b.street_road,
          b.building_name,
          b.alumni_perk,
        ].filter(Boolean).join(' ').toLowerCase();
        if (!hay.includes(qLower)) return false;
      }
      return true;
    });
  }

  async function fetchBusinesses(options) {
    const opts = options || {};
    if (opts.resetPage !== false) {
      state.currentPage = 1;
    }

    if (activeFetchController && typeof activeFetchController.abort === 'function') {
      try { activeFetchController.abort(); } catch (_) {}
    }
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    activeFetchController = controller;
    const reqSeq = ++latestRequestSeq;

    state.isLoading = true;
    state.fetchError = '';
    if (els.cardsGrid) {
      els.cardsGrid.setAttribute('aria-busy', 'true');
    }
    if (els.resultsCount) {
      els.resultsCount.textContent = 'Updating Busherian Biasharas…';
    }

    const params = new URLSearchParams();
    if (state.searchQuery) params.set('q', state.searchQuery);
    if (state.selectedSectorId) params.set('sector_id', state.selectedSectorId);
    if (state.selectedSpecialtyId) params.set('specialty_id', state.selectedSpecialtyId);
    if (state.selectedCountry) params.set('country', state.selectedCountry);
    if (state.selectedCity) params.set('city_county', state.selectedCity);
    if (state.selectedFounder) params.set('founder', state.selectedFounder);
    if (state.selectedSchool) params.set('school', state.selectedSchool);
    if (state.openNow) params.set('open_now', '1');
    if (state.hasPerk) params.set('has_perk', '1');
    if (state.b2bReady) params.set('b2b_ready', '1');
    if (state.bookable) params.set('bookable', '1');
    if (state.userLat !== null && state.userLng !== null) {
      params.set('lat', String(state.userLat));
      params.set('lng', String(state.userLng));
      if (state.radiusKm) params.set('radius_km', String(state.radiusKm));
    }
    if (state.explicitSort) {
      params.set('sort', state.explicitSort);
    }
    params.set('page', String(state.currentPage));
    params.set('per_page', String(state.perPage));

    try {
      const res = await fetch('/api/businesses.php?' + params.toString(), controller ? { signal: controller.signal } : undefined);
      if (reqSeq !== latestRequestSeq) return;
      if (!res.ok) {
        throw new Error(`Directory request failed (HTTP ${res.status}).`);
      }
      const isOfflineSnapshot = res.headers.get('X-BBiz-Offline-Snapshot') === '1';
      const data = await res.json();
      if (reqSeq !== latestRequestSeq) return;
      if (!data || data.status !== 'ok') {
        throw new Error((data && data.message) || 'Could not load directory listings.');
      }

      state.isLoading = false;
      state.fetchError = '';
      if (Array.isArray(data.tombstones) && data.tombstones.length > 0) {
        evictTombstonesFromClient(data.tombstones);
      }
      if (isOfflineSnapshot) {
        const rawPool = Array.isArray(data.businesses) ? data.businesses : [];
        if (rawPool.length > offlineCatalogCache.length) {
          offlineCatalogCache = rawPool.slice();
        }
        const filtered = filterBusinessesClientSide(rawPool);
        const totalFiltered = filtered.length;
        const totalPages = Math.max(1, Math.ceil(totalFiltered / state.perPage));
        state.currentPage = Math.min(state.currentPage, totalPages);
        const startOffset = (state.currentPage - 1) * state.perPage;
        state.businesses = filtered.slice(startOffset, startOffset + state.perPage);
        state.pagination = {
          page: state.currentPage,
          per_page: state.perPage,
          total: totalFiltered,
          total_pages: totalPages,
        };
        setOfflineBannerVisible(true);
      } else {
        state.businesses = Array.isArray(data.businesses) ? data.businesses : [];
        if (data.sort) state.activeSort = String(data.sort);
        syncSortSelect();
        if (!state.searchQuery && !state.selectedSectorId && !state.selectedSpecialtyId && !state.selectedFounder && state.currentPage === 1 && state.businesses.length >= offlineCatalogCache.length) {
          offlineCatalogCache = state.businesses.slice();
        }
        const pag = (data.pagination && typeof data.pagination === 'object')
          ? data.pagination
          : {
              page: state.currentPage,
              per_page: state.perPage,
              total: typeof data.total_count === 'number' ? data.total_count : state.businesses.length,
              total_pages: Math.max(1, Math.ceil((typeof data.total_count === 'number' ? data.total_count : state.businesses.length) / state.perPage)),
            };
        state.pagination = pag;
        state.currentPage = Number(pag.page) || 1;
        state.perPage = ALLOWED_PAGE_SIZES.includes(Number(pag.per_page)) ? Number(pag.per_page) : state.perPage;
        setOfflineBannerVisible(!navigator.onLine);
      }

      state.businesses.forEach(b => {
        if (state.shortlistIds.has(b.id)) {
          state.shortlistedRecords.set(b.id, b);
        }
      });

      if (state.activeRoute && !state.businesses.some(b => Number(b.id) === Number(state.activeRoute.biz.id))) {
        state.activeRoute = null;
      }
      if (els.cardsGrid) {
        els.cardsGrid.removeAttribute('aria-busy');
      }
      renderCards();
      renderInteractiveMap();
      if (typeof updateSheetApplyButtonText === 'function') updateSheetApplyButtonText();
      if (typeof updateMobileActiveFilterBadge === 'function') updateMobileActiveFilterBadge();
    } catch (err) {
      if (err && err.name === 'AbortError') {
        return;
      }
      if (reqSeq !== latestRequestSeq) {
        return;
      }
      state.isLoading = false;
      if (navigator.onLine === false && offlineCatalogCache.length > 0) {
        const filtered = filterBusinessesClientSide(offlineCatalogCache);
        const totalFiltered = filtered.length;
        const totalPages = Math.max(1, Math.ceil(totalFiltered / state.perPage));
        state.currentPage = Math.min(state.currentPage, totalPages);
        const startOffset = (state.currentPage - 1) * state.perPage;
        state.businesses = filtered.slice(startOffset, startOffset + state.perPage);
        state.pagination = {
          page: state.currentPage,
          per_page: state.perPage,
          total: totalFiltered,
          total_pages: totalPages,
        };
        state.fetchError = '';
        setOfflineBannerVisible(true);
      } else {
        state.fetchError = (err && err.message) ? err.message : 'Network error while loading directory listings.';
      }
      if (els.cardsGrid) {
        els.cardsGrid.removeAttribute('aria-busy');
      }
      renderCards();
      if (typeof updateSheetApplyButtonText === 'function') updateSheetApplyButtonText();
      if (typeof updateMobileActiveFilterBadge === 'function') updateMobileActiveFilterBadge();
    }
  }

  function renderPaginationControls(totalItems, currentPage, totalPages, startIdx, endIdx) {
    const navEl = document.getElementById('directory-pagination');
    if (!navEl) return;
    if (totalItems === 0 || state.fetchError) {
      navEl.innerHTML = '';
      return;
    }

    const pageBtns = [];
    for (let p = 1; p <= totalPages; p++) {
      if (totalPages > 7 && p !== 1 && p !== totalPages && Math.abs(p - currentPage) > 2) {
        if (p === 2 || p === totalPages - 1) {
          pageBtns.push('<span style="padding:0 0.25rem;color:#9CA3AF;">&hellip;</span>');
        }
        continue;
      }
      if (p === currentPage) {
        pageBtns.push(`<button type="button" aria-current="page" class="btn btn-green" style="padding:0.28rem 0.62rem;font-size:0.78rem;">${p}</button>`);
      } else {
        pageBtns.push(`<button type="button" data-goto-page="${p}" class="btn btn-outline" style="padding:0.28rem 0.62rem;font-size:0.78rem;">${p}</button>`);
      }
    }

    navEl.innerHTML = `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.65rem;background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.6rem 0.9rem;">
        <div style="font-size:0.8rem;color:#4B5563;">
          Page <strong>${currentPage}</strong> of <strong>${totalPages}</strong>
          <span style="color:#9CA3AF;">•</span>
          Showing <strong>${startIdx + 1}&ndash;${endIdx}</strong> of <strong>${totalItems}</strong>
        </div>
        <div style="display:flex;gap:0.32rem;align-items:center;flex-wrap:wrap;">
          <button type="button" ${currentPage > 1 ? `data-goto-page="${currentPage - 1}"` : 'disabled'} class="btn btn-outline" style="padding:0.28rem 0.62rem;font-size:0.78rem;${currentPage > 1 ? '' : 'opacity:0.45;cursor:not-allowed;'}">&larr; Prev</button>
          ${pageBtns.join('')}
          <button type="button" ${currentPage < totalPages ? `data-goto-page="${currentPage + 1}"` : 'disabled'} class="btn btn-outline" style="padding:0.28rem 0.62rem;font-size:0.78rem;${currentPage < totalPages ? '' : 'opacity:0.45;cursor:not-allowed;'}">Next &rarr;</button>
        </div>
      </div>
    `;
  }

  const perPageSelectEl = document.getElementById('per-page-select');
  if (perPageSelectEl) {
    if (ALLOWED_PAGE_SIZES.includes(state.perPage)) {
      perPageSelectEl.value = String(state.perPage);
    }
    perPageSelectEl.addEventListener('change', (e) => {
      const nextSize = Number(e.target.value);
      state.perPage = ALLOWED_PAGE_SIZES.includes(nextSize) ? nextSize : 30;
      state.currentPage = 1;
      fetchBusinesses({ resetPage: true });
    });
  }

  // Directory Sort Selector (#314)
  const ALLOWED_SORT_MODES = ['most_referenced', 'trending', 'newest', 'nearest', 'az', 'directory_number'];

  function syncSortSelect() {
    if (els.sortSelect && ALLOWED_SORT_MODES.includes(state.activeSort) && els.sortSelect.value !== state.activeSort) {
      els.sortSelect.value = state.activeSort;
    }
  }

  function syncSortToUrl(mode) {
    try {
      const u = new URL(window.location.href);
      if (mode && mode !== 'most_referenced') {
        u.searchParams.set('sort', mode);
      } else {
        u.searchParams.delete('sort');
      }
      window.history.replaceState(null, '', u.pathname + u.search + u.hash);
    } catch (_) {}
  }

  if (els.sortSelect) {
    els.sortSelect.addEventListener('change', async (e) => {
      const next = ALLOWED_SORT_MODES.includes(e.target.value) ? e.target.value : 'most_referenced';
      if (next === 'nearest' && (state.userLat === null || state.userLng === null)) {
        try {
          await captureBrowserLocation(true);
          if (els.nearMeBtn) {
            els.nearMeBtn.textContent = '📍 Near Me (Active)';
            els.nearMeBtn.classList.add('active');
          }
        } catch (err) {
          e.target.value = state.activeSort || 'most_referenced';
          alert((err && err.message) || 'Please allow browser location access to sort businesses by distance.');
          return;
        }
      }
      state.explicitSort = next;
      state.activeSort = next;
      syncSortToUrl(next);
      fetchBusinesses({ resetPage: true });
    });
  }

  document.addEventListener('click', (e) => {
    const retryBtn = e.target.closest('[data-testid="directory-fetch-retry"]');
    if (retryBtn) {
      e.preventDefault();
      fetchBusinesses({ resetPage: false });
      return;
    }

    const enableOsmBtn = e.target.closest('#btn-enable-osm-map');
    if (enableOsmBtn) {
      e.preventDefault();
      try {
        localStorage.setItem('bbiz_map_tiles_enabled', 'yes');
      } catch (_) {}
      renderInteractiveMap();
      return;
    }

    const pageBtn = e.target.closest('[data-goto-page]');
    if (pageBtn) {
      e.preventDefault();
      e.stopPropagation();
      const targetPage = Number(pageBtn.getAttribute('data-goto-page'));
      if (Number.isFinite(targetPage) && targetPage >= 1 && targetPage !== state.currentPage) {
        state.currentPage = targetPage;
        fetchBusinesses({ resetPage: false });
        const pane = document.getElementById('pane-results');
        if (pane && typeof pane.scrollIntoView === 'function') {
          pane.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      }
    }
  });

  function formatFounderAttributionText(biz, escapeFn) {
    if (!biz || !biz.founder_role || (biz.founder_role !== 'founder' && biz.founder_role !== 'co_founder') || !biz.founder_name) {
      return '';
    }
    const esc = typeof escapeFn === 'function' ? escapeFn : (s => s);
    const prefix = biz.founder_role === 'co_founder' ? 'Co-Founded by ' : 'Founded by ';
    const metaParts = [];
    if (biz.founder_school) metaParts.push(esc(biz.founder_school));
    if (biz.founder_year) metaParts.push(`'${esc(String(biz.founder_year).replace(/^'+/, ''))}`);
    const metaStr = metaParts.length ? ` (${metaParts.join(' ')})` : '';
    return `${esc(prefix)}${esc(biz.founder_name)}${metaStr}`;
  }

  function renderSingleBusinessCard(biz, opts = {}) {
    const isEcosystem = opts.isEcosystem || biz.match_tier === 'ecosystem';
    const isConcierge = opts.isConcierge || !!opts.isEcosystem || biz.match_tier === 'direct';
    const hours = biz.hours_status || { state: 'CLOSED', badge_text: 'Closed' };
    const inShortlist = state.shortlistIds.has(biz.id);
    const hasCoords = biz.latitude !== null && biz.longitude !== null;
    const cardClasses = isEcosystem ? 'biz-card biz-card-ecosystem' : 'biz-card';
    const openSource = isConcierge ? 'concierge' : 'directory';

    const isPhoneObfuscated = Boolean(biz.phone_obfuscated);
    const normWa = formatKenyaPhone(biz.whatsapp_number, biz.country);
    const normPhone = formatKenyaPhone(biz.phone_primary, biz.country);
    const hasWa = Boolean(normWa && normWa.replace(/[^0-9]/g, '').length >= 7);
    const waNumber = hasWa ? normWa.replace(/[^0-9]/g, '') : '';
    const waUrl = (!isPhoneObfuscated && hasWa) ? `https://wa.me/${waNumber}?text=Hello%20${encodeURIComponent(biz.name)}` : '#';
    const callUrl = (!isPhoneObfuscated && normPhone) ? `tel:${normPhone}` : '#';
    const safeCardGmaps = sanitizeHttpUrl(biz.google_maps_url);
    const routeUrl = safeCardGmaps || (hasCoords ? `https://www.google.com/maps/search/?api=1&query=${biz.latitude},${biz.longitude}` : `https://maps.google.com/?q=${encodeURIComponent([biz.name, biz.street_road, biz.area_neighborhood, biz.city_county].filter(Boolean).join(' '))}`);

    const schoolBadgeText = biz.school_badge === 'BOTH' ? 'AHS & AGHS' : (biz.school_badge || 'AHS');
    const schoolCls = (biz.school_badge || 'AHS').toLowerCase();

    // 5. Founded by / Co-Founded by (#383, #384, #457)
    let founderHtml = '';
    const formattedFounderText = formatFounderAttributionText(biz, escapeHtml);
    if (formattedFounderText) {
      founderHtml = `
        <button type="button" class="founder-attribution founder-attribution-btn" data-testid="founder-attribution" data-founder-name="${escapeHtml(biz.founder_name)}" title="View all listings by ${escapeHtml(biz.founder_name)}" onclick="event.stopPropagation(); filterByFounder(this.getAttribute('data-founder-name'))">
          <span>👤</span>
          <span>${formattedFounderText}</span>
        </button>
      `;
    }

    // 6. Perks
    const perkHtml = biz.alumni_perk
      ? `<div class="company-perks" data-testid="company-perks">🎁 <strong>Perk:</strong> ${escapeHtml(biz.alumni_perk)}</div>`
      : '';

    // Concierge badges / reasons if present
    const needBadge = isEcosystem
      ? `<span class="badge-underlying-need" data-testid="badge-underlying-need">★ Underlying Need: ${escapeHtml(biz.underlying_need_label || opts.underlyingNeedLabel || 'Ecosystem Partner')}</span>`
      : '';
    const reasonHtml = isEcosystem && (biz.tailored_reason || opts.tailoredReason)
      ? `<div class="card-adjacency-reason" data-testid="card-adjacency-reason">💡 <strong>Why this biashara:</strong> ${escapeHtml(biz.tailored_reason || opts.tailoredReason)}</div>`
      : (!isEcosystem && isConcierge && (biz.tailored_reason || opts.tailoredReason)
        ? `<div class="card-adjacency-reason" data-testid="card-adjacency-reason" style="background:#F0FDF4;border-left-color:#059669;color:#065F46;">🎯 <strong>Match Context:</strong> ${escapeHtml(biz.tailored_reason || opts.tailoredReason)}</div>`
        : '');

    // Photographs on cards or Blank School Initials/Logo Banner in lieu of photos (#423, #427)
    const photos = Array.isArray(biz.photos) ? biz.photos.filter(p => typeof p === 'string' && p.trim() !== '') : [];
    const schoolRaw = (biz.school_badge || 'AHS').toUpperCase();
    const bannerSchoolCls = schoolRaw === 'AGHS' ? 'banner-aghs' : (schoolRaw === 'BOTH' ? 'banner-both' : 'banner-ahs');
    const initials = getBusinessInitials(biz.name);
    const hasLogo = typeof biz.logo_path === 'string' && biz.logo_path.trim() !== '';

    const cardHeroHtml = photos.length > 0 ? `
      <div class="card-photo-hero" data-testid="biz-card-photo-hero" data-biz-id="${biz.id}" data-biz-name="${escapeHtml(biz.name)}" data-card-photos='${escapeHtml(JSON.stringify(photos))}' data-active-index="0">
        <div class="card-photo-stage" role="button" tabindex="0" aria-label="View ${escapeHtml(biz.name)} details and photos" onclick="openBusinessModal(${biz.id})">
          <img class="card-hero-img" src="${escapeHtml(photos[0])}" alt="${escapeHtml(biz.name)} photo 1" loading="lazy">
          ${photos.length > 1 ? `
            <button type="button" class="card-photo-arrow card-photo-prev" aria-label="Previous photo" onclick="event.stopPropagation(); changeCardPhoto(this, -1)">
              <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>
            </button>
            <button type="button" class="card-photo-arrow card-photo-next" aria-label="Next photo" onclick="event.stopPropagation(); changeCardPhoto(this, 1)">
              <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
            </button>
            <span class="card-photo-count-badge">📷 <span class="card-photo-active-num">1</span> / ${photos.length}</span>
            <div class="card-photo-dots">
              ${photos.map((_, i) => `<span class="card-photo-dot${i === 0 ? ' active' : ''}" data-idx="${i}" onclick="event.stopPropagation(); gotoCardPhoto(this, ${i})"></span>`).join('')}
            </div>
          ` : `
            <span class="card-photo-count-badge">📷 1 photo</span>
          `}
        </div>
      </div>
    ` : `
      <div class="card-photo-hero card-initials-banner ${bannerSchoolCls}" data-testid="biz-card-initials-banner" role="button" tabindex="0" aria-label="View ${escapeHtml(biz.name)} details" onclick="openBusinessModal(${biz.id})">
        ${hasLogo ? `
          <img class="card-banner-logo" data-testid="biz-card-banner-logo" src="${escapeHtml(biz.logo_path)}" alt="${escapeHtml(biz.name)} logo" loading="lazy">
        ` : `
          <span class="card-initials-text" data-testid="biz-card-initials-text">${escapeHtml(initials)}</span>
        `}
      </div>
    `;

    return `
      <article class="${cardClasses}" data-testid="biz-card" data-biz-id="${biz.id}" data-biz-slug="${escapeHtml(biz.slug)}" data-open-biz-source="${openSource}">
        <!-- Top Header Bar: 10. School badge, 12. Open/Closed status, 11. Share button -->
        <div class="card-header-bar">
          <div class="header-badges">
            <span class="school-badge ${schoolCls}">${escapeHtml(schoolBadgeText)}</span>
            ${needBadge}
            ${(biz.is_bookable || biz.booking_enabled || biz.booking_url) ? `<span class="badge-bookable" data-testid="biz-card-bookable-badge">📅 Book Appointment</span>` : ''}
          </div>
          <button type="button" class="btn-share" onclick="event.stopPropagation(); shareBiz('${escapeHtml(biz.slug)}', '${escapeHtml(biz.name)}')">
            <span>🔗</span>
            <span>Share</span>
          </button>
        </div>

        ${cardHeroHtml}

        <!-- 1. Company Name -->
        <h2 class="company-name" data-testid="biz-card-title" onclick="openBusinessModal(${biz.id})">${escapeHtml(biz.name)}</h2>

        <!-- 2. What they do / Specialty -->
        <div class="what-they-do">${escapeHtml(biz.specialty_name || biz.sector_name || '')}</div>
        ${biz.secondary_sector_name && biz.secondary_specialty_name
          ? `<div class="card-taxonomy-secondary" data-testid="biz-card-secondary-taxonomy">+ Also: ${escapeHtml(biz.secondary_sector_name)} &rarr; ${escapeHtml(biz.secondary_specialty_name)}</div>`
          : ''}

        <!-- 3. Location -->
        <div class="company-location">
          <span>📍 ${escapeHtml([biz.area_neighborhood, biz.city_county].filter(Boolean).join(', ') || 'Kenya')}</span>
          ${(biz.distance_km !== null && biz.distance_km !== undefined) ? `<span class="badge-distance" style="margin-left:auto;">(${Number(biz.distance_km).toFixed(1)} km)</span>` : ''}
        </div>

        <!-- 4. Brief tag line -->
        <p class="company-tagline">${escapeHtml(biz.tagline || biz.description || '')}</p>

        <!-- 5. Founded by / Co-Founded by -->
        ${founderHtml}

        <!-- 6. Perks -->
        ${perkHtml}

        ${reasonHtml}

        <!-- 7. Action buttons (WhatsApp / Call) & 8. Details & 9. Route -->
        <div class="card-action-buttons">
          ${hasWa ? `
            <a href="${escapeHtml(waUrl)}" class="btn-action-primary btn-action-whatsapp" target="_blank" rel="noopener" onclick="onCardContactClick(event, ${biz.id}, 'whatsapp')">
              <span>💬</span>
              <span>WhatsApp</span>
            </a>
          ` : `
            <button type="button" class="btn-action-primary btn-action-whatsapp btn-action-disabled" disabled title="No WhatsApp line provided" onclick="event.stopPropagation();">
              <span>💬</span>
              <span>WhatsApp</span>
            </button>
          `}
          <a href="${escapeHtml(callUrl)}" class="btn-action-primary btn-action-call" onclick="onCardContactClick(event, ${biz.id}, 'call')">
            <span>📞</span>
            <span>Call</span>
          </a>
          <div class="card-secondary-row">
            <a href="/biz/${escapeHtml(biz.slug)}" onclick="event.preventDefault(); openBizDetail('${escapeHtml(biz.slug)}')" class="link-secondary">Details &rarr;</a>
            <a href="${escapeHtml(routeUrl)}" target="_blank" rel="noopener" data-route-biz-id="${biz.id}" class="link-secondary" onclick="event.stopPropagation();">🧭 Route</a>
            <button type="button" class="btn-shortlist-toggle" data-shortlist-id="${biz.id}" title="Add to B2B Procurement Shortlist" style="background:${inShortlist ? '#114B3E' : '#F3F4F6'};color:${inShortlist ? '#fff' : '#374151'};border:none;border-radius:6px;padding:0.25rem 0.55rem;font-size:0.74rem;font-weight:600;cursor:pointer;margin-left:auto;" onclick="event.stopPropagation();">
              ${inShortlist ? '✓ Shortlisted' : '+ Shortlist'}
            </button>
          </div>
        </div>
      </article>
    `;
  }

  window.onCardContactClick = async function(event, bizId, channel) {
    let b = (Array.isArray(state.businesses) ? state.businesses.find(item => item.id === bizId) : null) || {};
    if (!b.phone_obfuscated) {
      event.stopPropagation();
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    try {
      const res = await fetch(`/api/businesses.php?id=${bizId}&reveal=1`, { credentials: 'same-origin' });
      if (res.ok) {
        const data = await res.json();
        const fullBiz = (data.businesses && data.businesses[0]) ? data.businesses[0] : null;
        if (fullBiz) {
          b.phone_primary = fullBiz.phone_primary;
          b.whatsapp_number = fullBiz.whatsapp_number;
          b.latitude = fullBiz.latitude;
          b.longitude = fullBiz.longitude;
          b.phone_obfuscated = false;
          b.coords_fuzzed = false;

          const normPhone = formatKenyaPhone(b.phone_primary, b.country);
          const normWa = formatKenyaPhone(b.whatsapp_number || b.phone_primary, b.country);
          if (channel === 'call' && normPhone) {
            window.location.href = `tel:${normPhone}`;
          } else if (channel === 'whatsapp' && normWa) {
            const waClean = normWa.replace(/[^0-9]/g, '');
            window.open(`https://wa.me/${waClean}?text=Hello%20${encodeURIComponent(b.name || '')}`, '_blank', 'noopener');
          }
        }
      }
    } catch (_) {}
  };

  window.changeCardPhoto = function(btnOrEl, step) {
    if (!btnOrEl) return;
    const hero = btnOrEl.closest('.card-photo-hero');
    if (!hero) return;
    const bizId = Number(hero.getAttribute('data-biz-id'));
    let photos = [];
    if (Array.isArray(state.businesses)) {
      const b = state.businesses.find(item => item.id === bizId);
      if (b && Array.isArray(b.photos) && b.photos.length) {
        photos = b.photos;
      }
    }
    if (!photos.length) {
      try {
        photos = JSON.parse(hero.getAttribute('data-card-photos') || '[]');
      } catch (_) {}
    }
    if (!photos.length) return;
    const cur = parseInt(hero.getAttribute('data-active-index') || '0', 10);
    const next = (cur + step + photos.length) % photos.length;
    hero.setAttribute('data-active-index', String(next));
    const img = hero.querySelector('.card-hero-img');
    if (img) {
      img.src = photos[next];
      img.alt = `${hero.getAttribute('data-biz-name') || 'Business'} photo ${next + 1}`;
    }
    const numEl = hero.querySelector('.card-photo-active-num');
    if (numEl) numEl.textContent = String(next + 1);
    const dots = hero.querySelectorAll('.card-photo-dot');
    dots.forEach((dot, idx) => {
      dot.classList.toggle('active', idx === next);
    });
  };

  window.gotoCardPhoto = function(dotEl, targetIdx) {
    if (!dotEl) return;
    const hero = dotEl.closest('.card-photo-hero');
    if (!hero) return;
    const bizId = Number(hero.getAttribute('data-biz-id'));
    let photos = [];
    if (Array.isArray(state.businesses)) {
      const b = state.businesses.find(item => item.id === bizId);
      if (b && Array.isArray(b.photos) && b.photos.length) {
        photos = b.photos;
      }
    }
    if (!photos.length) {
      try {
        photos = JSON.parse(hero.getAttribute('data-card-photos') || '[]');
      } catch (_) {}
    }
    if (!photos.length || targetIdx < 0 || targetIdx >= photos.length) return;
    hero.setAttribute('data-active-index', String(targetIdx));
    const img = hero.querySelector('.card-hero-img');
    if (img) {
      img.src = photos[targetIdx];
      img.alt = `${hero.getAttribute('data-biz-name') || 'Business'} photo ${targetIdx + 1}`;
    }
    const numEl = hero.querySelector('.card-photo-active-num');
    if (numEl) numEl.textContent = String(targetIdx + 1);
    const dots = hero.querySelectorAll('.card-photo-dot');
    dots.forEach((dot, idx) => {
      dot.classList.toggle('active', idx === targetIdx);
    });
  };

  // Touch swipe support for card photo hero carousels
  let _cardTouchStartX = 0;
  let _cardTouchStartY = 0;
  let _cardTouchHero = null;

  document.addEventListener('touchstart', (e) => {
    const hero = e.target.closest('.card-photo-hero');
    if (hero) {
      _cardTouchHero = hero;
      if (e.touches && e.touches[0]) {
        _cardTouchStartX = e.touches[0].clientX;
        _cardTouchStartY = e.touches[0].clientY;
      }
    } else {
      _cardTouchHero = null;
    }
  }, { passive: true });

  document.addEventListener('touchend', (e) => {
    if (!_cardTouchHero) return;
    const hero = _cardTouchHero;
    _cardTouchHero = null;
    if (e.target.closest('.card-photo-arrow') || e.target.closest('.card-photo-dot')) {
      return;
    }
    if (!e.changedTouches || !e.changedTouches[0]) return;
    const endX = e.changedTouches[0].clientX;
    const endY = e.changedTouches[0].clientY;
    const diffX = endX - _cardTouchStartX;
    const diffY = endY - _cardTouchStartY;
    if (Math.abs(diffX) > 35 && Math.abs(diffX) > Math.abs(diffY)) {
      if (diffX < 0) {
        window.changeCardPhoto(hero, 1);
      } else {
        window.changeCardPhoto(hero, -1);
      }
    }
  }, { passive: true });

  function renderCards() {
    if (!els.cardsGrid) return;

    if (state.fetchError) {
      if (els.resultsCount) {
        els.resultsCount.textContent = 'Unable to update directory listings';
      }
      els.cardsGrid.classList.remove('cards-grid-grouped');
      els.cardsGrid.innerHTML = `
        <div data-testid="directory-fetch-error" role="alert" style="grid-column:1/-1;background:#FEF2F2;padding:1.5rem;border-radius:12px;text-align:center;border:2px solid #DC2626;">
          <h3 style="margin:0 0 0.45rem 0;color:#991B1B;">Could not load directory listings</h3>
          <p style="margin:0 0 0.9rem 0;color:#7F1D1D;font-size:0.88rem;">${escapeHtml(state.fetchError)}</p>
          <button type="button" id="btn-retry-fetch" data-testid="directory-fetch-retry" class="btn btn-crimson">🔄 Retry Loading Listings</button>
        </div>
      `;
      renderPaginationControls(0, 1, 1, 0, 0);
      return;
    }

    const perPage = ALLOWED_PAGE_SIZES.includes(Number(state.perPage)) ? Number(state.perPage) : 30;
    const pag = state.pagination || {};
    const pagedBusinesses = Array.isArray(state.businesses) ? state.businesses : [];
    const totalItems = typeof pag.total === 'number' ? pag.total : pagedBusinesses.length;
    const totalPages = typeof pag.total_pages === 'number' ? Math.max(1, pag.total_pages) : Math.max(1, Math.ceil(totalItems / perPage));
    const currentPage = Math.min(Math.max(1, Number(pag.page) || state.currentPage || 1), totalPages);
    state.currentPage = currentPage;

    const startIdx = totalItems === 0 ? 0 : (currentPage - 1) * perPage;
    const endIdx = startIdx + pagedBusinesses.length;

    if (els.resultsCount) {
      if (totalItems === 0 || pagedBusinesses.length === 0) {
        els.resultsCount.textContent = '0 Verified Busherian Biasharas';
      } else {
        els.resultsCount.textContent = `Showing ${startIdx + 1}–${endIdx} of ${totalItems} Verified Busherian ${totalItems === 1 ? 'Biashara' : 'Biasharas'}`;
      }
    }

    if (totalItems === 0 || pagedBusinesses.length === 0) {
      els.cardsGrid.classList.remove('cards-grid-grouped');
      els.cardsGrid.innerHTML = `
        <div style="grid-column:1/-1;background:#fff;padding:2rem;border-radius:12px;text-align:center;border:1px dashed #D1D5DB;">
          <h3 style="margin:0 0 0.5rem 0;color:#7B1113;">No matching businesses found</h3>
          <p style="margin:0;color:#6B7280;font-size:0.9rem;">Try clearing filters or searching another Kenyan/Swahili keyword (e.g., wakili, daktari, solar, coffee).</p>
        </div>
      `;
      renderPaginationControls(0, 1, 1, 0, 0);
      return;
    }

    els.cardsGrid.classList.remove('cards-grid-grouped');
    els.cardsGrid.innerHTML = pagedBusinesses.map(biz => renderSingleBusinessCard(biz)).join('');

    renderPaginationControls(totalItems, state.currentPage, totalPages, startIdx, endIdx);
  }

  function renderConciergeWelcome() {
    if (!els.cardsGrid) return;
    if (els.resultsCount) {
      els.resultsCount.textContent = 'Biashara Advisor is ready';
    }
    const currentQ = escapeHtml(state.searchQuery || (els.searchInput ? els.searchInput.value : '') || '');
    els.cardsGrid.innerHTML = `
      <div data-testid="concierge-welcome" style="grid-column:1/-1;background:linear-gradient(180deg, #FFFDF8 0%, #FFFFFF 100%);padding:2rem 1.5rem;border-radius:12px;text-align:center;border:1.5px dashed #FCD34D;">
        <span style="font-size:2rem;display:block;margin-bottom:0.5rem;" aria-hidden="true">🤖</span>
        <h3 style="margin:0 0 0.5rem 0;color:#78350F;font-size:1.15rem;">Ask Biashara Advisor</h3>
        <p style="margin:0 0 1.25rem 0;color:#6B7280;font-size:0.9rem;max-width:540px;margin-left:auto;margin-right:auto;line-height:1.5;">
          Describe your project, journey, or business challenge anywhere in the world. The Advisor maps verified alumni practitioners and companion partners across complete business lifecycles.
        </p>
        <div style="max-width:540px;margin:0 auto 1.25rem auto;display:flex;gap:0.5rem;flex-wrap:wrap;">
          <input type="text" id="concierge-welcome-input" data-testid="concierge-welcome-input" class="input-control" style="flex:1;min-width:240px;padding:0.65rem 0.95rem;border:1.5px solid #FCD34D;border-radius:8px;font-size:0.92rem;background:#FFFFFF;" placeholder="Type your project or business challenge here..." value="${currentQ}" />
          <button type="button" id="btn-concierge-welcome-submit" data-testid="btn-concierge-welcome-submit" class="btn btn-gold btn-concierge-submit" style="white-space:nowrap;padding:0.65rem 1.15rem;font-weight:700;">★ Ask Advisor</button>
        </div>
        <div style="display:flex;gap:0.5rem;justify-content:center;flex-wrap:wrap;">
          <button type="button" class="starter-prompt-chip" data-prompt="Launching a new enterprise or company">🚀 Launching a new company</button>
          <button type="button" class="starter-prompt-chip" data-prompt="Looking for an architect & contractor for a commercial build">🏗️ Commercial architecture &amp; build</button>
          <button type="button" class="starter-prompt-chip" data-prompt="Planning a corporate leadership offsite or retreat">🏕️ Corporate retreat or offsite</button>
          <button type="button" class="starter-prompt-chip" data-prompt="Exporting avocados & organic produce to Europe">🥑 Agricultural export &amp; logistics</button>
          <button type="button" class="starter-prompt-chip" data-prompt="Publishing an industry whitepaper & book launch">📚 Book publishing &amp; communications</button>
        </div>
      </div>
    `;
    renderPaginationControls(0, 1, 1, 0, 0);

    const welcomeInput = document.getElementById('concierge-welcome-input');
    const welcomeSubmit = document.getElementById('btn-concierge-welcome-submit');
    if (welcomeInput && welcomeSubmit) {
      welcomeSubmit.addEventListener('click', () => {
        const val = (welcomeInput.value || '').trim();
        if (val) {
          if (els.searchInput) els.searchInput.value = val;
          const panelInput = document.getElementById('concierge-panel-input');
          if (panelInput) panelInput.value = val;
          state.searchQuery = val;
          runConciergeSearch(val);
        }
      });
      welcomeInput.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter') {
          ev.preventDefault();
          welcomeSubmit.click();
        }
      });
    }
  }

  function getFollowUpPrompts(intent) {
    const map = {
      company_launch: [
        'Corporate legal counsel & governance',
        'Tax structuring & statutory compliance',
        'Brand design & web development',
      ],
      property_construction: [
        'Commercial architects & planning',
        'Structural & civil engineering',
        'Property conveyancing lawyer',
      ],
      events_retreats: [
        'Corporate retreat venue in Naivasha',
        'Team leadership facilitator & coach',
        'Event catering & audiovisual production',
      ],
      health_wellness: [
        'Occupational health & wellness consultant',
        'Diagnostic laboratory services',
      ],
      agribusiness_value_chain: [
        'Agricultural export logistics & phytosanitary',
        'Cold storage & haulage',
        'Food safety & GLOBALG.A.P. certification',
      ],
      tech_digital_scaling: [
        'Cybersecurity audit & penetration testing',
        'Cloud infrastructure & DevOps',
        'Data protection compliance auditor',
      ],
      creative_publishing: [
        'Book publishing & editorial layout',
        'Commercial video & photography studio',
        'Intellectual property advocate',
      ],
      relocation_facility: [
        'Commercial office interior fit-out',
        'Facilities management & security',
      ],
    };
    return map[intent] || [
      'Corporate legal counsel & registration',
      'Tax accounting & audit',
      'Digital marketing & brand strategy',
    ];
  }

  function renderConciergeResults(data) {
    if (!els.cardsGrid) return;

    const directMatches = Array.isArray(data.direct_recommendations) ? data.direct_recommendations : [];
    const ecosystemMatches = Array.isArray(data.ecosystem_recommendations) ? data.ecosystem_recommendations : [];

    // Cache extra loaded businesses for modal lookup and update map
    const allMatches = [...directMatches, ...ecosystemMatches];
    allMatches.forEach(b => {
      extraLoadedBusinesses.set(Number(b.id), b);
    });
    state.businesses = allMatches;
    try {
      renderInteractiveMap();
    } catch (mapErr) {
      console.warn('Map rendering in concierge failed safely:', mapErr);
    }

    let html = '';

    // 1. Conversational Guidance Card
    const modeBadge = data.mode === 'gemini'
      ? '<span class="badge-gemini" title="Synthesized with Gemini REST inference with strict candidate verification">★ Grounded AI</span>'
      : '<span class="badge-local" title="Synthesized with deterministic Local Smart Mode">★ Local Smart Mode</span>';
    const piiNotice = data.pii_was_redacted
      ? '<div class="concierge-pii-notice">🛡️ Private contact details in your query were automatically redacted before analysis.</div>'
      : '';
    const guidanceParas = escapeHtml(data.conversational_response || '')
      .split(/\n\n+/)
      .map(p => `<p>${p.replace(/\n/g, '<br>')}</p>`)
      .join('');

    html += `
      <div class="concierge-guidance-card" data-testid="concierge-guidance-card">
        <div class="concierge-guidance-header">
          <span style="font-size:1.2rem;" aria-hidden="true">🤖</span>
          <strong>Biashara Advisor Guidance</strong>
          ${modeBadge}
        </div>
        <div class="concierge-guidance-text">
          ${guidanceParas}
        </div>
        ${piiNotice}
      </div>
    `;

    // Helper to render concierge cards in unified grid (#423)
    function renderConciergeCards(matches, isEcosystem) {
      if (!matches || matches.length === 0) return '';
      const tierPrefix = isEcosystem ? 'ecosystem' : 'direct';
      return `
        <div class="cards-group concierge-${tierPrefix}-group business-grid" data-testid="concierge-${tierPrefix}-grid">
          ${matches.map(b => renderSingleBusinessCard(b, { isConcierge: true, isEcosystem })).join('')}
        </div>
      `;
    }

    // 2. Direct Matches
    if (directMatches.length > 0) {
      html += `
        <div class="concierge-tier-header" data-testid="concierge-tier-direct-header">
          <h3 style="margin:0.8rem 0 0.35rem 0;font-size:1.05rem;color:#114B3E;display:flex;align-items:center;gap:0.4rem;">
            🎯 Direct Matches <span class="concierge-tier-count">(${directMatches.length})</span>
          </h3>
          <p style="margin:0 0 0.6rem 0;font-size:0.8rem;color:#6B7280;">Verified alumni biasharas matching your immediate search specialty.</p>
        </div>
      `;
      html += renderConciergeCards(directMatches, false);
    }

    // 3. Smart Ecosystem Suggestions
    if (ecosystemMatches.length > 0) {
      html += `
        <div class="concierge-tier-header" data-testid="concierge-tier-ecosystem-header" style="margin-top:1.5rem;">
          <h3 style="margin:0.8rem 0 0.35rem 0;font-size:1.05rem;color:#7B1113;display:flex;align-items:center;gap:0.4rem;">
            🌐 Smart Ecosystem Suggestions <span class="concierge-tier-count">(${ecosystemMatches.length})</span>
          </h3>
          <p style="margin:0 0 0.6rem 0;font-size:0.8rem;color:#6B7280;">Complementary partners (upstream prerequisites, downstream execution, companion services) across your business journey.</p>
        </div>
      `;
      html += renderConciergeCards(ecosystemMatches, true);
    }

    if (directMatches.length === 0 && ecosystemMatches.length === 0) {
      html += `
        <div style="grid-column:1/-1;background:#fff;padding:2rem;border-radius:12px;text-align:center;border:1px dashed #D1D5DB;">
          <h3 style="margin:0 0 0.5rem 0;color:#7B1113;">No direct or ecosystem matches found</h3>
          <p style="margin:0;color:#6B7280;font-size:0.9rem;">Try broadening your inquiry or phrasing your project in different words.</p>
        </div>
      `;
    }

    // 4. Unmet Community Demand Card (Child 9C)
    if (Array.isArray(data.unmet_ecosystem_specialties) && data.unmet_ecosystem_specialties.length > 0) {
      const unmetList = data.unmet_ecosystem_specialties;
      const specText = unmetList.join(', ');
      const inviteMsg = `Habari! We are looking for an Alliance alumnus in ${specText} on Busherian Biasharas. If you or someone you know runs this biashara, please list it here: https://www.busherianbiasharas.com/submit.php`;
      html += `
        <div class="concierge-unmet-card" data-testid="concierge-unmet-card">
          <div style="display:flex;gap:0.75rem;align-items:flex-start;">
            <span style="font-size:1.3rem;" aria-hidden="true">💡</span>
            <div>
              <h4 style="margin:0;font-size:0.95rem;color:#78350F;">Ecosystem Growth Opportunity</h4>
              <p style="margin:0.25rem 0 0 0;font-size:0.84rem;color:#92400E;line-height:1.45;">
                Your project may need <strong>${escapeHtml(specText)}</strong>, but no Busherian has listed in these specialties yet.
              </p>
            </div>
          </div>
          <div style="margin-top:0.85rem;display:flex;gap:0.6rem;align-items:center;flex-wrap:wrap;">
            <a href="https://api.whatsapp.com/send?text=${encodeURIComponent(inviteMsg)}"
               target="_blank" rel="noopener noreferrer"
               class="btn-whatsapp-invite" data-testid="btn-whatsapp-invite">
              💬 Invite a Busherian via WhatsApp &rarr;
            </a>
            <a href="/submit.php" style="font-size:0.8rem;color:#114B3E;text-decoration:underline;font-weight:600;">Or list your business in this field</a>
          </div>
        </div>
      `;
    }

    // 5. Follow-Up Journey Chips
    const followups = getFollowUpPrompts(data.query_intent);
    if (followups.length > 0) {
      html += `
        <div class="concierge-followup-wrap" data-testid="concierge-followup-wrap">
          <span class="concierge-followup-label">Explore related needs:</span>
          ${followups.map(f => `<button type="button" class="followup-chip" data-followup="${escapeHtml(f)}">${escapeHtml(f)}</button>`).join('')}
        </div>
      `;
    }

    els.cardsGrid.innerHTML = html;
    if (els.resultsCount) {
      els.resultsCount.textContent = `Biashara Advisor: ${directMatches.length} Direct, ${ecosystemMatches.length} Ecosystem Suggestions`;
    }
    renderPaginationControls(0, 1, 1, 0, 0);
  }

  async function runConciergeSearch(queryText) {
    const q = (queryText || '').trim();
    if (!q) {
      renderConciergeWelcome();
      return;
    }

    const consentPayload = getConciergeConsentPayload();
    if (!hasConciergeConsent()) {
      state._pendingStarterPrompt = q;
      openConciergeConsentModal();
      return;
    }

    state.conciergeLoading = true;
    if (els.resultsCount) {
      els.resultsCount.textContent = 'Biashara Advisor is analyzing your inquiry…';
    }
    if (els.cardsGrid) {
      els.cardsGrid.innerHTML = `
        <div class="concierge-loading" data-testid="concierge-loading" role="status" aria-live="polite">
          <div class="concierge-typing-dots">
            <span></span><span></span><span></span>
          </div>
          <p>Consulting verified alumni network &amp; business journey graph…</p>
        </div>
      `;
    }

    try {
      const payload = {
        query: q,
        consent: consentPayload,
        b2b_only: state.b2bReady ? 1 : 0,
        open_now_only: state.openNow ? 1 : 0,
        latitude: state.userLat,
        longitude: state.userLng,
      };
      const res = await fetch('/api/concierge.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(payload),
      });

      if (!res.ok) {
        const errData = await res.json().catch(() => ({}));
        if (res.status === 400 && errData.code === 'consent_required') {
          try { localStorage.removeItem('bbiz_concierge_consent'); } catch (e) {}
          if (errData.required_notice_version && els.conciergeModal) {
            els.conciergeModal.dataset.noticeVersion = String(errData.required_notice_version);
            const verLbl = document.getElementById('concierge-notice-version-label');
            if (verLbl) verLbl.textContent = String(errData.required_notice_version);
          }
          state._pendingStarterPrompt = q;
          openConciergeConsentModal();
          return;
        }
        const errMsg = errData.message || 'Unable to retrieve Biashara Advisor recommendations at this moment.';
        const retryAfterHeader = parseInt(res.headers.get('Retry-After') || '', 10);
        const retryAfterBody = parseInt(errData.retry_after || '', 10);
        const retryAfterSec = (!isNaN(retryAfterHeader) && retryAfterHeader > 0)
          ? retryAfterHeader
          : ((!isNaN(retryAfterBody) && retryAfterBody > 0) ? retryAfterBody : 0);

        els.cardsGrid.innerHTML = `
          <div data-testid="concierge-error" role="alert" style="grid-column:1/-1;background:#FEF2F2;padding:1.5rem;border-radius:12px;text-align:center;border:2px solid #DC2626;">
            <h3 style="margin:0 0 0.45rem 0;color:#991B1B;">Biashara Advisor Notice</h3>
            <p style="margin:0 0 0.9rem 0;color:#7F1D1D;font-size:0.88rem;">${escapeHtml(errMsg)}</p>
            <button type="button" id="btn-retry-concierge" data-testid="concierge-retry" class="btn btn-crimson" ${retryAfterSec > 0 ? 'disabled' : ''}>${retryAfterSec > 0 ? `Wait ${retryAfterSec}s…` : '🔄 Try Again'}</button>
          </div>
        `;
        const retryBtn = document.getElementById('btn-retry-concierge');
        if (retryBtn) {
          if (retryAfterSec > 0) {
            let remaining = retryAfterSec;
            const cdTimer = setInterval(() => {
              remaining--;
              if (remaining <= 0) {
                clearInterval(cdTimer);
                if (retryBtn && retryBtn.isConnected) {
                  retryBtn.disabled = false;
                  retryBtn.textContent = '🔄 Try Again';
                }
              } else {
                if (retryBtn && retryBtn.isConnected) {
                  retryBtn.textContent = `Wait ${remaining}s…`;
                }
              }
            }, 1000);
          }
          retryBtn.addEventListener('click', () => runConciergeSearch(q));
        }
        renderPaginationControls(0, 1, 1, 0, 0);
        state.conciergeLoading = false;
        return;
      }

      const data = await res.json();
      state.conciergeData = data;
      renderConciergeResults(data);
    } catch (err) {
      els.cardsGrid.innerHTML = `
        <div data-testid="concierge-error" role="alert" style="grid-column:1/-1;background:#FEF2F2;padding:1.5rem;border-radius:12px;text-align:center;border:2px solid #DC2626;">
          <h3 style="margin:0 0 0.45rem 0;color:#991B1B;">Could not reach Biashara Advisor</h3>
          <p style="margin:0 0 0.9rem 0;color:#7F1D1D;font-size:0.88rem;">${escapeHtml(err.message || 'Network error')}</p>
          <button type="button" id="btn-retry-concierge" data-testid="concierge-retry" class="btn btn-crimson">🔄 Try Again</button>
        </div>
      `;
      const retryBtn = document.getElementById('btn-retry-concierge');
      if (retryBtn) {
        retryBtn.addEventListener('click', () => runConciergeSearch(q));
      }
      renderPaginationControls(0, 1, 1, 0, 0);
    } finally {
      state.conciergeLoading = false;
    }
  }

  let leafletMap = null;
  let markersLayer = null;
  let routeLayer = null;
  let mapOverlayBadge = null;

  function renderMapFocusBar() {
    if (!els.mapFocusActions) return;
    const focused = getFocusedBusiness();
    if (!focused) {
      els.mapFocusActions.innerHTML = `<span style="font-size:0.74rem;color:#6B7280;">Click any pin or card to focus</span>`;
      return;
    }
    const shortName = focused.name.length > 22 ? focused.name.slice(0, 20) + '…' : focused.name;
    const showAllBtn = (state.focusedBusinessId !== null || state.activeRoute !== null)
      ? `<button type="button" data-clear-route="1" class="btn btn-outline" style="padding:0.32rem 0.65rem;font-size:0.74rem;background:#fff;">🗺️ Show All Businesses</button>`
      : '';
    els.mapFocusActions.innerHTML = `
      <div style="display:flex;gap:0.4rem;align-items:center;flex-wrap:wrap;">
        <button type="button" data-route-biz-id="${focused.id}" class="btn btn-gold" style="padding:0.32rem 0.7rem;font-size:0.76rem;">
          🧭 Distance &amp; Directions: ${escapeHtml(shortName)}
        </button>
        ${showAllBtn}
      </div>
    `;
  }

  function saveCustomOriginToSession(lat, lng, label) {
    state.userLat = Number(lat);
    state.userLng = Number(lng);
    state.userAccuracy = 15;
    state.isCustomOrigin = true;
    state.originLabel = label || 'Custom Starting Location';
    try {
      sessionStorage.setItem('bbiz_custom_origin', JSON.stringify({
        lat: state.userLat,
        lng: state.userLng,
        label: state.originLabel,
      }));
    } catch (_) {}
  }

  function clearCustomOriginFromSession() {
    state.isCustomOrigin = false;
    try {
      sessionStorage.removeItem('bbiz_custom_origin');
    } catch (_) {}
  }

  function loadCustomOriginFromSession() {
    try {
      const raw = sessionStorage.getItem('bbiz_custom_origin');
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed.lat === 'number' && typeof parsed.lng === 'number') {
        state.userLat = parsed.lat;
        state.userLng = parsed.lng;
        state.userAccuracy = 15;
        state.isCustomOrigin = true;
        state.originLabel = parsed.label || 'Custom Starting Location';
        return {
          lat: state.userLat,
          lng: state.userLng,
          accuracy: 15,
          isCustomOrigin: true,
          label: state.originLabel,
        };
      }
    } catch (_) {}
    return null;
  }

  function buildRouteCardHtml(activeRoute) {
    const { biz, fromLat, fromLng, originLabel, accuracy, isCustomOrigin, data } = activeRoute;
    const isCoarseIp = !isCustomOrigin && Number(accuracy || 0) > 400;
    // If laptop returned a coarse ISP location (e.g. Pumwani), let Google Maps determine origin itself unless user set a precise origin
    const gmapsDirUrl = isCoarseIp
      ? `https://www.google.com/maps/dir/?api=1&destination=${biz.latitude},${biz.longitude}&travelmode=driving`
      : `https://www.google.com/maps/dir/?api=1&origin=${fromLat},${fromLng}&destination=${biz.latitude},${biz.longitude}&travelmode=driving`;
    const wazeDirUrl = `https://waze.com/ul?ll=${biz.latitude},${biz.longitude}&navigate=yes`;
    const destCues = [biz.building_name, biz.street_road, biz.area_neighborhood, biz.city_county].filter(Boolean).join(', ');
    const landmarkCue = biz.landmark_directions ? `Landmark: ${biz.landmark_directions}` : '';
    const overviewItems = (data.steps || []).map(st => (
      `<li>${escapeHtml(st.instruction)}${st.distance ? ` <strong style="color:#114B3E;">(${escapeHtml(st.distance)})</strong>` : ''}</li>`
    ));
    if (destCues) {
      overviewItems.push(`<li>Destination area: <strong>${escapeHtml(destCues)}</strong>${landmarkCue ? ` — <em>${escapeHtml(landmarkCue)}</em>` : ''}</li>`);
    }
    const stepsHtml = overviewItems.join('');

    const coarseBanner = isCoarseIp ? `
      <div style="background:#FFFBEB;border:1px solid #F59E0B;border-radius:8px;padding:0.45rem 0.65rem;margin-top:0.45rem;font-size:0.75rem;color:#92400E;">
        ⚠️ <strong>Laptop coarse ISP location detected (±${Math.max(1, Math.round(Number(accuracy) / 1000))} km):</strong> Laptops without GPS hardware often report your ISP's central Nairobi exchange (e.g. Pumwani). Type your street/estate below (e.g. <em>Marist Lane, Karen</em>) or drag the blue pin on the map:
      </div>
    ` : '';

    return `
      <div class="route-summary-row">
        <div>
          <span class="route-metrics-pill">🚗 ~${Number(data.road_km).toFixed(1)} km drive • ~${Number(data.duration_min)} min</span>
          <span style="font-size:0.75rem;color:#4B5563;margin-left:0.35rem;">(${Number(data.straight_km).toFixed(1)} km direct to <strong>${escapeHtml(biz.name)}</strong>)</span>
        </div>
        <button type="button" data-clear-route="1" style="background:none;border:none;color:#7B1113;font-weight:800;font-size:0.76rem;cursor:pointer;">✕ Show All Businesses</button>
      </div>

      ${coarseBanner}

      <form data-origin-search-form="${biz.id}" style="display:flex;align-items:center;gap:0.4rem;flex-wrap:wrap;margin-top:0.5rem;">
        <span style="font-size:0.74rem;font-weight:700;color:#114B3E;">📍 Start (${escapeHtml(originLabel || 'My Location')}):</span>
        <input type="text" name="origin_query" class="input-control" style="flex:1;min-width:190px;padding:0.26rem 0.55rem;font-size:0.75rem;"
          placeholder="Type your street/area (e.g. Marist Lane, Karen) or drag blue pin..."
          value="${isCustomOrigin ? escapeHtml(originLabel) : ''}">
        <button type="submit" class="btn btn-crimson" style="padding:0.26rem 0.6rem;font-size:0.74rem;">Set Start</button>
        <button type="button" data-refresh-gps="${biz.id}" class="btn btn-outline" style="padding:0.26rem 0.55rem;font-size:0.72rem;background:#fff;" title="Capture live browser GPS coordinates">
          🔄 Use GPS
        </button>
        <a href="${escapeHtml(gmapsDirUrl)}" target="_blank" rel="noopener noreferrer" data-track="map_pin" class="btn btn-green" style="padding:0.26rem 0.6rem;font-size:0.74rem;">
          🗺️ Open in Google Maps
        </a>
        <a href="${escapeHtml(wazeDirUrl)}" target="_blank" rel="noopener noreferrer" data-track="map_pin" class="btn btn-outline" style="padding:0.26rem 0.6rem;font-size:0.74rem;background:#fff;">
          🚗 Waze
        </a>
      </form>

      ${stepsHtml ? `
        <div style="margin-top:0.5rem;">
          <div style="font-size:0.76rem;font-weight:700;color:#7B1113;margin-bottom:0.2rem;">General Route Overview</div>
          <ul class="route-steps-list" style="list-style:disc;padding-left:1.15rem;">${stepsHtml}</ul>
        </div>
      ` : ''}
    `;
  }

  function renderRouteDrawerAndModalBox() {
    if (els.mapRouteDrawer) {
      if (state.activeRoute) {
        els.mapRouteDrawer.style.display = 'block';
        els.mapRouteDrawer.innerHTML = buildRouteCardHtml(state.activeRoute);
      } else {
        els.mapRouteDrawer.style.display = 'none';
        els.mapRouteDrawer.innerHTML = '';
      }
    }

    const modalRouteBox = document.getElementById('modal-route-box');
    if (modalRouteBox && state.activeBusiness) {
      if (state.activeRoute && Number(state.activeRoute.biz.id) === Number(state.activeBusiness.id)) {
        modalRouteBox.style.display = 'block';
        modalRouteBox.innerHTML = buildRouteCardHtml(state.activeRoute);
      } else {
        modalRouteBox.style.display = 'none';
        modalRouteBox.innerHTML = '';
      }
    }
  }

  /**
   * Capture the user's real browser location via Geolocation API using watchPosition
   * with maximumAge: 0 so coarse cached ISP IP fixes (e.g. Pumwani on laptops) can be
   * refined by Wi-Fi positioning if available, while preserving any user-specified street origin.
   */
  function captureBrowserLocation(forceRefreshGps) {
    return new Promise((resolve, reject) => {
      if (forceRefreshGps) {
        clearCustomOriginFromSession();
      } else {
        const savedCustom = loadCustomOriginFromSession();
        if (savedCustom) {
          resolve(savedCustom);
          return;
        }
        if (state.userLat !== null && state.userLng !== null && state.userAccuracy !== null && state.userAccuracy <= 150) {
          resolve({
            lat: state.userLat,
            lng: state.userLng,
            accuracy: state.userAccuracy,
            isCustomOrigin: state.isCustomOrigin,
            label: state.originLabel || 'My Current Location',
          });
          return;
        }
      }

      if (!navigator.geolocation) {
        reject(new Error('Browser Geolocation is not supported on this device/browser.'));
        return;
      }

      let bestPos = null;
      let settled = false;
      let watchId = null;
      let settleTimer = null;

      const finishWithPos = (pos) => {
        if (settled) return;
        settled = true;
        if (watchId !== null) {
          try { navigator.geolocation.clearWatch(watchId); } catch (_) {}
        }
        if (settleTimer !== null) clearTimeout(settleTimer);
        state.userLat = pos.coords.latitude;
        state.userLng = pos.coords.longitude;
        state.userAccuracy = Math.round(pos.coords.accuracy || 0);
        state.isCustomOrigin = false;
        state.originLabel = state.userAccuracy > 400 ? 'Browser ISP Estimate' : 'My Current GPS Location';
        resolve({
          lat: state.userLat,
          lng: state.userLng,
          accuracy: state.userAccuracy,
          isCustomOrigin: false,
          label: state.originLabel,
        });
      };

      watchId = navigator.geolocation.watchPosition(
        (pos) => {
          if (!bestPos || (pos.coords.accuracy && pos.coords.accuracy < bestPos.coords.accuracy)) {
            bestPos = pos;
          }
          // If mobile GPS or accurate Wi-Fi BSSID fix (<= 150m), resolve immediately
          if (pos.coords.accuracy && pos.coords.accuracy <= 150) {
            finishWithPos(pos);
          } else if (settleTimer === null) {
            // Coarse initial reading (e.g. laptop ISP centroid): wait up to 2.0s for a finer Wi-Fi scan fix
            settleTimer = setTimeout(() => {
              if (bestPos) finishWithPos(bestPos);
            }, 2000);
          }
        },
        (err) => {
          if (bestPos) {
            finishWithPos(bestPos);
            return;
          }
          if (watchId !== null) {
            try { navigator.geolocation.clearWatch(watchId); } catch (_) {}
          }
          if (err && err.code === 1) {
            reject(new Error('Browser location access was blocked. Type your street/estate below (e.g. Marist Lane, Karen) or allow location access in your browser.'));
            return;
          }
          navigator.geolocation.getCurrentPosition(
            (pos2) => finishWithPos(pos2),
            () => reject(new Error('Could not determine your location automatically. Type your street/estate below (e.g. Marist Lane, Karen).')),
            { enableHighAccuracy: false, timeout: 8000, maximumAge: 0 }
          );
        },
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 0 }
      );
    });
  }

  async function calculateRouteFromOrigin(biz, origin) {
    const qs = new URLSearchParams({
      from_lat: String(origin.lat),
      from_lng: String(origin.lng),
      to_lat: String(biz.latitude),
      to_lng: String(biz.longitude),
    });
    const res = await fetch('/api/route-directions.php?' + qs.toString());
    const json = await res.json();
    if (json && json.status === 'ok' && json.route) {
      state.activeRoute = {
        biz,
        fromLat: origin.lat,
        fromLng: origin.lng,
        originLabel: origin.label,
        accuracy: origin.accuracy || 0,
        isCustomOrigin: Boolean(origin.isCustomOrigin),
        data: json.route,
      };
      trackClick(biz.id, 'map_pin');
      if (window.BBizMetrics) window.BBizMetrics.track('route_request', { business_id: biz.id, meta_label: biz.name });
      renderRouteDrawerAndModalBox();
      renderInteractiveMap();
    }
  }

  async function geocodeAndSetCustomOrigin(bizId, queryText) {
    const biz = state.businesses.find(b => Number(b.id) === Number(bizId));
    if (!biz || !queryText.trim()) return;
    const loadingHtml = `<div style="font-weight:700;color:#114B3E;">📍 Locating "${escapeHtml(queryText.trim())}" &amp; calculating route to ${escapeHtml(biz.name)}...</div>`;
    if (els.mapRouteDrawer) {
      els.mapRouteDrawer.style.display = 'block';
      els.mapRouteDrawer.innerHTML = loadingHtml;
    }
    const modalRouteBox = document.getElementById('modal-route-box');
    if (modalRouteBox) {
      modalRouteBox.style.display = 'block';
      modalRouteBox.innerHTML = loadingHtml;
    }
    try {
      const res = await fetch('/api/geocode.php?q=' + encodeURIComponent(queryText.trim()));
      const json = await res.json();
      if (!res.ok || !json || json.status !== 'ok' || !json.location) {
        throw new Error((json && json.message) || 'Could not find that street or area.');
      }
      saveCustomOriginToSession(json.location.latitude, json.location.longitude, json.location.label);
      await calculateRouteFromOrigin(biz, {
        lat: json.location.latitude,
        lng: json.location.longitude,
        accuracy: 15,
        isCustomOrigin: true,
        label: json.location.label,
      });
    } catch (err) {
      alert(err.message || 'Could not find that street or area. Try adding the neighborhood (e.g. "Marist Lane, Karen").');
      renderRouteDrawerAndModalBox();
    }
  }

  async function requestDistanceAndDirections(bizId, forceRefreshGps) {
    const biz = state.businesses.find(b => Number(b.id) === Number(bizId));
    if (!biz || biz.latitude === null || biz.longitude === null) return;

    // Isolate this specific business on the map immediately and reveal map dock
    state.focusedBusinessId = biz.id;
    toggleMapVisibility(true, { scrollIntoView: true });

    const loadingHtml = `<div style="font-weight:700;color:#114B3E;">📍 Getting your location &amp; calculating route to ${escapeHtml(biz.name)}...</div>`;
    if (els.mapRouteDrawer) {
      els.mapRouteDrawer.style.display = 'block';
      els.mapRouteDrawer.innerHTML = loadingHtml;
    }
    const modalRouteBox = document.getElementById('modal-route-box');
    if (modalRouteBox) {
      modalRouteBox.style.display = 'block';
      modalRouteBox.innerHTML = loadingHtml;
    }

    let origin;
    try {
      origin = await captureBrowserLocation(Boolean(forceRefreshGps));
    } catch (geoErr) {
      const gmapsDirect = `https://www.google.com/maps/dir/?api=1&destination=${biz.latitude},${biz.longitude}&travelmode=driving`;
      const errHtml = `
        <div style="color:#991B1B;font-weight:600;font-size:0.82rem;margin-bottom:0.45rem;">
          ⚠️ ${escapeHtml(geoErr.message || 'Please enter your starting street/estate below or allow browser location access.')}
        </div>
        <form data-origin-search-form="${biz.id}" style="display:flex;gap:0.4rem;flex-wrap:wrap;align-items:center;">
          <input type="text" name="origin_query" class="input-control" style="flex:1;min-width:190px;padding:0.28rem 0.55rem;font-size:0.75rem;"
            placeholder="Type your street/area (e.g. Marist Lane, Karen)..." required>
          <button type="submit" class="btn btn-crimson" style="padding:0.28rem 0.65rem;font-size:0.75rem;">📍 Set Start</button>
          <button type="button" data-refresh-gps="${biz.id}" class="btn btn-gold" style="padding:0.28rem 0.65rem;font-size:0.75rem;">🔄 Retry GPS</button>
          <a href="${escapeHtml(gmapsDirect)}" target="_blank" rel="noopener noreferrer" class="btn btn-green" style="padding:0.28rem 0.65rem;font-size:0.75rem;">🗺️ Open in Google Maps</a>
          <button type="button" data-clear-route="1" class="btn btn-outline" style="padding:0.28rem 0.65rem;font-size:0.75rem;background:#fff;">✕ Show All Businesses</button>
        </form>
      `;
      if (els.mapRouteDrawer) els.mapRouteDrawer.innerHTML = errHtml;
      if (modalRouteBox) modalRouteBox.innerHTML = errHtml;
      return;
    }

    try {
      await calculateRouteFromOrigin(biz, origin);
    } catch (_) {
      if (els.mapRouteDrawer) {
        els.mapRouteDrawer.innerHTML = `<div style="color:#991B1B;font-weight:600;">Could not calculate route right now. Try opening Google Maps directly.</div>`;
      }
    }
  }

  /**
   * Real Interactive Spatial Map powered by self-hosted Leaflet + OpenStreetMap Road & Feature Tiles.
   * When a specific business is selected (Directions or Focus), ONLY that business is shown on the map;
   * all other businesses are blanked out until returned to the generic directory view.
   */
  function renderInteractiveMap() {
    renderMapFocusBar();
    if (!els.mapCanvas) return;
    const allPinned = state.businesses.filter(b => b && isValidLatLng(b.latitude, b.longitude));

    // Isolate the single selected business on the map whenever a specific business is selected or routed
    const isolatedBizId = state.activeRoute
      ? Number(state.activeRoute.biz.id)
      : (state.focusedBusinessId !== null ? Number(state.focusedBusinessId) : null);

    const visiblePinned = isolatedBizId !== null
      ? allPinned.filter(b => Number(b.id) === isolatedBizId)
      : allPinned;

    if (!hasMapTileConsent()) {
      if (leafletMap) {
        try { leafletMap.remove(); } catch (_) {}
        leafletMap = null;
        markersLayer = null;
        routeLayer = null;
        mapOverlayBadge = null;
      }
      els.mapCanvas.innerHTML = `
        <div data-testid="map-consent-placeholder" style="display:flex;flex-direction:column;height:100%;min-height:320px;align-items:center;justify-content:center;background:#F9FAFB;padding:1.5rem;text-align:center;gap:0.75rem;">
          <div style="font-size:1.85rem;" aria-hidden="true">🗺️</div>
          <h3 style="margin:0;font-size:1rem;color:#114B3E;">Interactive OpenStreetMap Pin Map</h3>
          <p style="margin:0;max-width:360px;font-size:0.81rem;color:#4B5563;line-height:1.5;">
            Interactive street map tiles are served by <strong>OpenStreetMap</strong> (<code>tile.openstreetmap.org</code>). Loading map tiles shares your browser IP address and map view with OpenStreetMap.
          </p>
          <button type="button" id="btn-enable-osm-map" data-testid="btn-enable-osm-map" class="btn btn-green" style="font-size:0.84rem;padding:0.55rem 1.05rem;">
            🗺️ Load Interactive Map (OpenStreetMap)
          </button>
          <span style="font-size:0.73rem;color:#6B7280;">${visiblePinned.length} verified location pin(s) ready on this page • <a href="/privacy.php" style="color:#7B1113;font-weight:600;">Privacy Notice</a></span>
        </div>
      `;
      return;
    }

    if (typeof window.L === 'undefined') {
      els.mapCanvas.innerHTML = '<div style="display:flex;height:100%;align-items:center;justify-content:center;color:#6B7280;padding:1rem;text-align:center;">Interactive map loading...</div>';
      return;
    }

    if (!leafletMap) {
      els.mapCanvas.innerHTML = '';
      leafletMap = window.L.map(els.mapCanvas, {
        center: [-1.286389, 36.817223],
        zoom: 12,
        scrollWheelZoom: true,
        zoomControl: true,
      });

      window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors',
      }).addTo(leafletMap);

      routeLayer = window.L.layerGroup().addTo(leafletMap);
      markersLayer = window.L.layerGroup().addTo(leafletMap);

      mapOverlayBadge = document.createElement('div');
      mapOverlayBadge.style.cssText = 'position:absolute;top:10px;right:12px;background:rgba(255,255,255,0.95);padding:5px 11px;border-radius:8px;font-size:0.74rem;font-weight:700;color:#114B3E;border:1px solid #D1D5DB;z-index:1000;box-shadow:0 2px 6px rgba(0,0,0,0.12);pointer-events:none;';
      els.mapCanvas.appendChild(mapOverlayBadge);
    }

    markersLayer.clearLayers();
    routeLayer.clearLayers();

    if (mapOverlayBadge) {
      if (isolatedBizId !== null && visiblePinned.length === 1) {
        mapOverlayBadge.textContent = `📍 Showing only: ${visiblePinned[0].name}`;
      } else {
        mapOverlayBadge.textContent = `📍 ${visiblePinned.length} ${visiblePinned.length === 1 ? 'Location' : 'Locations'} • Click any pin for details & directions`;
      }
    }

    const boundsPoints = [];
    const focused = getFocusedBusiness();

    if (isValidLatLng(state.userLat, state.userLng) && !state.activeRoute) {
      const uLat = Number(state.userLat);
      const uLng = Number(state.userLng);
      const radiusMeters = (Number(state.radiusKm) || 2) * 1000;
      window.L.circle([uLat, uLng], {
        radius: radiusMeters,
        color: '#114B3E',
        weight: 2,
        dashArray: '6, 6',
        fillColor: '#114B3E',
        fillOpacity: 0.08,
      }).addTo(markersLayer);

      const userDot = window.L.circleMarker([uLat, uLng], {
        radius: 8,
        color: '#ffffff',
        weight: 3,
        fillColor: '#2563EB',
        fillOpacity: 1,
      }).addTo(markersLayer);
      userDot.bindTooltip('Your Current Location', { direction: 'top', offset: [0, -8] });
      boundsPoints.push([uLat, uLng]);
    }

    visiblePinned.forEach((b) => {
      if (!isValidLatLng(b.latitude, b.longitude)) return;
      const bLat = Number(b.latitude);
      const bLng = Number(b.longitude);
      const isAghs = b.school_badge === 'AGHS' || b.school_badge === 'BOTH';
      const bg = isAghs
        ? 'linear-gradient(135deg, #114B3E 0%, #1F513F 32%, #582428 68%, #7B1113 100%)'
        : '#114B3E';
      const pinSchoolClass = isAghs ? 'bbiz-pin-aghs' : 'bbiz-pin-ahs';
      const label = b.name.length > 24 ? b.name.slice(0, 22) + '…' : b.name;
      const area = b.area_neighborhood || b.city_county || '';
      const isFocused = focused && Number(focused.id) === Number(b.id);

      const icon = window.L.divIcon({
        className: 'bbiz-leaflet-pin',
        html: `<div class="bbiz-pin-pill ${pinSchoolClass} ${isFocused ? 'bbiz-pin-focused' : ''}" style="background:${bg};" title="${escapeHtml(b.name)} (${escapeHtml(b.school_badge || 'AHS')}) — ${escapeHtml(area)}">📍 ${escapeHtml(label)}</div>`,
        iconSize: [0, 0],
        iconAnchor: [0, 0],
      });

      const marker = window.L.marker([bLat, bLng], { icon }).addTo(markersLayer);
      marker.on('click', () => {
        state.focusedBusinessId = b.id;
        renderInteractiveMap();
        openBusinessModal(b.id);
      });
      if (!state.activeRoute) {
        boundsPoints.push([bLat, bLng]);
      }
    });

    if (state.activeRoute && Array.isArray(state.activeRoute.data.polyline) && state.activeRoute.data.polyline.length >= 2) {
      const polyPts = state.activeRoute.data.polyline;
      // Gold outer casing + Crimson inner route line
      window.L.polyline(polyPts, { color: '#D4AF37', weight: 8, opacity: 0.85 }).addTo(routeLayer);
      const mainLine = window.L.polyline(polyPts, { color: '#7B1113', weight: 4.5, opacity: 0.95 }).addTo(routeLayer);

      const startIcon = window.L.divIcon({
        className: 'bbiz-start-pin',
        html: '<div style="width:20px;height:20px;border-radius:50%;background:#2563EB;border:3px solid #ffffff;box-shadow:0 2px 6px rgba(0,0,0,0.35);cursor:grab;" title="Drag to adjust your exact starting location"></div>',
        iconSize: [20, 20],
        iconAnchor: [10, 10],
      });
      if (isValidLatLng(state.activeRoute.fromLat, state.activeRoute.fromLng)) {
        const startMarker = window.L.marker([Number(state.activeRoute.fromLat), Number(state.activeRoute.fromLng)], {
          icon: startIcon,
          draggable: true,
        }).addTo(routeLayer);
        startMarker.bindTooltip(`Start: ${state.activeRoute.originLabel} (Drag blue dot to adjust)`, { permanent: false, direction: 'top' });
        startMarker.on('dragend', async (ev) => {
          const pos = ev.target.getLatLng();
          if (pos && state.activeRoute && state.activeRoute.biz) {
            const customLbl = `Pinned on Map (${pos.lat.toFixed(4)}, ${pos.lng.toFixed(4)})`;
            saveCustomOriginToSession(pos.lat, pos.lng, customLbl);
            await calculateRouteFromOrigin(state.activeRoute.biz, {
              lat: pos.lat,
              lng: pos.lng,
              accuracy: 10,
              isCustomOrigin: true,
              label: customLbl,
            });
          }
        });
      }

      leafletMap.fitBounds(mainLine.getBounds(), { padding: [50, 50], maxZoom: 16, animate: true });
      return;
    }

    const validBoundsPoints = boundsPoints.filter(pt => Array.isArray(pt) && pt.length >= 2 && isValidLatLng(pt[0], pt[1]));
    if (validBoundsPoints.length === 1) {
      leafletMap.setView(validBoundsPoints[0], 15, { animate: true });
    } else if (validBoundsPoints.length > 1) {
      const bounds = window.L.latLngBounds(validBoundsPoints);
      leafletMap.fitBounds(bounds, { padding: [45, 45], maxZoom: 15, animate: true });
    }
  }

  let lastHumanInteractionToken = '';
  function refreshHumanInteractionToken() {
    lastHumanInteractionToken = 'human_verified_' + Date.now();
  }
  ['pointerdown', 'keydown', 'touchstart', 'focusin'].forEach(evName => {
    document.addEventListener(evName, refreshHumanInteractionToken, { passive: true });
  });

  function recordCheckout(businessId, signalType) {
    if (!businessId || !signalType || !lastHumanInteractionToken) return;
    try {
      fetch('/api/record-checkout.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        keepalive: signalType === 'phone' || signalType === 'email',
        body: JSON.stringify({
          business_id: Number(businessId),
          signal_type: signalType,
          interaction_token: lastHumanInteractionToken,
        }),
      }).catch(() => {});
    } catch (_) {}
  }

  function trackClick(businessId, eventType) {
    if (eventType && eventType !== 'shortlist') {
      recordCheckout(businessId, eventType);
      return;
    }
    if (!window.BBizMetrics || !window.BBizMetrics.hasConsent()) return;
    try {
      fetch('/api/track-click.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ business_id: businessId, event_type: eventType }),
      });
    } catch (_) {}
  }

  const extraLoadedBusinesses = new Map();

  function openBizDetail(slugOrId) {
    let biz = null;
    if (typeof slugOrId === 'number' || /^\d+$/.test(String(slugOrId))) {
      biz = state.businesses.find(b => Number(b.id) === Number(slugOrId)) || extraLoadedBusinesses.get(Number(slugOrId));
    } else {
      biz = state.businesses.find(b => b.slug === String(slugOrId));
    }
    if (!biz && window.REQUESTED_BIZ && (window.REQUESTED_BIZ.slug === slugOrId || Number(window.REQUESTED_BIZ.id) === Number(slugOrId))) {
      biz = window.REQUESTED_BIZ;
    }
    if (!biz || biz.phone_obfuscated) {
      const qParam = /^\d+$/.test(String(slugOrId)) ? ('id=' + encodeURIComponent(String(slugOrId))) : ('slug=' + encodeURIComponent(String(slugOrId)));
      fetch('/api/businesses.php?' + qParam + '&reveal=1')
        .then(res => {
          if (res.status === 410 || res.status === 404) {
            return res.json().then(errData => {
              throw { status: res.status, data: errData };
            }).catch(e => {
              if (e && e.status) throw e;
              throw { status: res.status };
            });
          }
          return res.json();
        })
        .then(data => {
          if (data && Array.isArray(data.businesses) && data.businesses.length > 0) {
            extraLoadedBusinesses.set(Number(data.businesses[0].id), data.businesses[0]);
            if (Array.isArray(state.businesses)) {
              const idx = state.businesses.findIndex(b => Number(b.id) === Number(data.businesses[0].id));
              if (idx !== -1) {
                state.businesses[idx] = data.businesses[0];
              }
            }
            populateBizDetail(data.businesses[0]);
          } else {
            throw { status: 404 };
          }
        })
        .catch(err => {
          if (err && (err.status === 410 || err.status === 404)) {
            const evictedId = biz && biz.id ? biz.id : (/^\d+$/.test(String(slugOrId)) ? Number(slugOrId) : null);
            if (evictedId) {
              evictListingFromClientCache(evictedId);
            }
            showDirectoryView();
            renderCards();
            alert((err.data && err.data.message) || 'This listing has been withdrawn or unpublished under Kenya DPA 2019.');
          }
        });
      return;
    }
    populateBizDetail(biz);
  }

  function populateBizDetail(biz) {
    if (!biz) return;
    state.activeBusiness = biz;
    state.focusedBusinessId = biz.id;
    recordCheckout(biz.id, 'profile_checkout');

    if (window.history && window.history.pushState) {
      window.history.pushState({ slug: biz.slug }, biz.name + ' — Busherian Biasharas', '/biz/' + encodeURIComponent(biz.slug));
    }
    document.title = biz.name + ' — Busherian Biasharas';

    const detailShell = document.getElementById('view-directory-shell');
    const detailView = document.getElementById('view-biz-detail');
    if (detailShell) detailShell.style.display = 'none';
    if (detailView) {
      detailView.style.display = 'flex';
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    const initialsEl = document.getElementById('detail-initials');
    if (initialsEl) initialsEl.textContent = (biz.name || 'BB').slice(0, 2).toUpperCase();

    const nameEl = document.getElementById('detail-name');
    if (nameEl) nameEl.textContent = biz.name || '';

    const metaSectorEl = document.getElementById('detail-meta-sector');
    if (metaSectorEl) metaSectorEl.textContent = `${biz.sector_name || ''} / ${biz.specialty_name || ''}`;

    const metaAreaEl = document.getElementById('detail-meta-area');
    if (metaAreaEl) metaAreaEl.textContent = [biz.area_neighborhood, biz.city_county].filter(Boolean).join(', ');

    const taglineEl = document.getElementById('detail-tagline');
    if (taglineEl) taglineEl.textContent = biz.tagline || biz.description || '';

    const descEl = document.getElementById('detail-desc');
    if (descEl) descEl.textContent = biz.description || biz.tagline || '';

    const founderBox = document.getElementById('detail-founder');
    const founderText = document.getElementById('detail-founder-text');
    if (founderBox && founderText) {
      const rawFounderText = formatFounderAttributionText(biz, null);
      if (rawFounderText) {
        founderText.textContent = rawFounderText;
        founderBox.setAttribute('data-founder-name', String(biz.founder_name || ''));
        founderBox.setAttribute('title', `View all listings by ${biz.founder_name || ''}`);
        founderBox.style.display = 'flex';
      } else {
        founderBox.setAttribute('data-founder-name', '');
        founderBox.removeAttribute('title');
        founderBox.style.display = 'none';
      }
    }

    const hoursChip = document.getElementById('detail-hours-chip');
    if (hoursChip) hoursChip.style.display = 'none';

    const schoolChip = document.getElementById('detail-school-chip');
    if (schoolChip) schoolChip.textContent = `🎓 Verified Alum · ${biz.school_badge || 'AHS'}`;

    const perkChip = document.getElementById('detail-perk-chip');
    if (perkChip) {
      if (biz.alumni_perk) {
        perkChip.textContent = `🎁 Perk: ${biz.alumni_perk}`;
        perkChip.style.display = 'inline-flex';
      } else {
        perkChip.style.display = 'none';
      }
    }

    const normWa = formatKenyaPhone(biz.whatsapp_number, biz.country);
    const normPhone = formatKenyaPhone(biz.phone_primary, biz.country);
    const hasWa = Boolean(normWa && normWa.replace(/[^0-9]/g, '').length >= 7);
    const waClean = hasWa ? normWa.replace(/[^0-9]/g, '') : '';
    const waBtn = document.getElementById('detail-wa-btn');
    if (waBtn) {
      if (hasWa) {
        waBtn.href = `https://wa.me/${waClean}?text=Hello%20${encodeURIComponent(biz.name)}`;
        waBtn.classList.remove('btn-action-disabled');
        waBtn.removeAttribute('aria-disabled');
        waBtn.title = 'Chat on WhatsApp';
      } else {
        waBtn.href = '#';
        waBtn.classList.add('btn-action-disabled');
        waBtn.setAttribute('aria-disabled', 'true');
        waBtn.title = 'No WhatsApp line provided';
        waBtn.onclick = (e) => e.preventDefault();
      }
    }

    const callBtn = document.getElementById('detail-call-btn');
    if (callBtn) {
      callBtn.href = normPhone ? `tel:${normPhone}` : '#';
    }

    const websiteBtn = document.getElementById('detail-website-btn');
    const safeWebHref = withOutboundAttribution(biz.website_url);
    if (websiteBtn) {
      if (safeWebHref) {
        websiteBtn.href = safeWebHref;
        websiteBtn.style.display = 'inline-flex';
      } else {
        websiteBtn.href = '#';
        websiteBtn.style.display = 'none';
      }
    }

    const routeBtn = document.getElementById('detail-route-btn');
    if (routeBtn) {
      const safeDetailGmaps = sanitizeHttpUrl(biz.google_maps_url);
      routeBtn.href = safeDetailGmaps || `https://maps.google.com/?q=${encodeURIComponent([biz.name, biz.street_road, biz.area_neighborhood, biz.city_county].filter(Boolean).join(' '))}`;
    }

    const shareBtn = document.getElementById('detail-share-btn');
    if (shareBtn) {
      shareBtn.onclick = () => shareBiz(biz.slug, biz.name);
    }

    const shareWaBtn = document.getElementById('detail-share-wa-btn');
    if (shareWaBtn) {
      const canonUrl = window.location.origin + '/biz/' + encodeURIComponent(biz.slug);
      shareWaBtn.href = `https://wa.me/?text=${encodeURIComponent(`Check out ${biz.name} on Busherian Biasharas: ${canonUrl}`)}`;
    }

    const copyLinkBtn = document.getElementById('detail-copy-link-btn');
    if (copyLinkBtn) {
      copyLinkBtn.onclick = () => {
        const canonUrl = window.location.origin + '/biz/' + encodeURIComponent(biz.slug);
        if (navigator.clipboard) {
          navigator.clipboard.writeText(canonUrl).then(() => {
            showToast('✓ Link copied to clipboard!');
          }).catch(() => {
            showToast('Link: ' + canonUrl);
          });
        }
      };
    }

    const servicesList = document.getElementById('detail-services-list');
    if (servicesList) {
      const items = [biz.specialty_name, biz.secondary_specialty_name].filter(Boolean);
      servicesList.innerHTML = items.map(s => `<li>${escapeHtml(s)}</li>`).join('');
    }

    const photosGrid = document.getElementById('detail-photos-grid');
    const photosNav = document.getElementById('detail-photos-nav');
    const btnShowAll = document.getElementById('btn-show-all-photos');
    const photosCountEl = document.getElementById('detail-photos-count');
    const mobileCounterEl = document.getElementById('mobile-photo-counter');
    const mobileIndexEl = document.getElementById('mobile-photo-index');
    const mobileTotalEl = document.getElementById('mobile-photo-total');

    if (photosGrid) {
      const photos = Array.isArray(biz.photos) ? biz.photos : [];
      window._currentDetailPhotos = photos;
      window._currentDetailBizName = biz.name || '';
      const mosaicClass = photos.length >= 5 ? ' photos-mosaic-5' : '';
      photosGrid.className = 'photos-carousel-track airbnb-photos-grid photos-count-' + photos.length + mosaicClass;

      if (photos.length > 0) {
        photosGrid.innerHTML = photos.map((url, i) => {
          const isFeatured = i === 0 ? ' photo-featured' : '';
          const isExtra = i >= 5 ? ' photo-overflow-hidden' : '';
          return `
            <div class="photo-slot${isFeatured}${isExtra}" data-photo-index="${i}" role="button" tabindex="0" aria-label="Enlarge photo ${i+1} of ${photos.length}">
              <img src="${escapeHtml(url)}" alt="${escapeHtml(biz.name)} photo ${i+1}" loading="lazy">
              <div class="photo-expand-badge" aria-hidden="true" title="Click to enlarge">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg>
              </div>
            </div>
          `;
        }).join('');

        // Attach click handlers to open Airbnb-style lightbox
        photosGrid.querySelectorAll('.photo-slot').forEach(slot => {
          slot.onclick = () => {
            const idx = parseInt(slot.getAttribute('data-photo-index') || '0', 10);
            openPhotoLightbox(photos, idx, biz.name);
          };
          slot.onkeydown = (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
              e.preventDefault();
              const idx = parseInt(slot.getAttribute('data-photo-index') || '0', 10);
              openPhotoLightbox(photos, idx, biz.name);
            }
          };
        });

        // Floating "Show all photos" button
        if (btnShowAll) {
          btnShowAll.style.display = 'inline-flex';
          if (photosCountEl) photosCountEl.textContent = String(photos.length);
          btnShowAll.onclick = () => openPhotoLightbox(photos, 0, biz.name);
        }

        // Mobile photo counter badge
        if (mobileCounterEl) {
          mobileCounterEl.style.display = photos.length > 1 ? 'inline-flex' : 'none';
          if (mobileIndexEl) mobileIndexEl.textContent = '1';
          if (mobileTotalEl) mobileTotalEl.textContent = String(photos.length);
        }

        // Mobile scroll tracking to update active photo index
        photosGrid.onscroll = () => {
          if (photos.length > 1 && mobileIndexEl && photosGrid.offsetWidth > 0) {
            const idx = Math.round(photosGrid.scrollLeft / photosGrid.offsetWidth) + 1;
            mobileIndexEl.textContent = String(Math.min(Math.max(idx, 1), photos.length));
          }
          updatePhotoNavButtons();
        };

        // Show/hide navigation controls
        if (photosNav) {
          photosNav.style.display = photos.length > 3 ? 'flex' : 'none';
        }
        updatePhotoNavButtons();
      } else {
        const hasLogo = typeof biz.logo_path === 'string' && biz.logo_path.trim() !== '';
        photosGrid.innerHTML = `
          <div class="photo-branded-banner" role="img" aria-label="Business crest banner">
            <div class="banner-crest-motif">
              ${hasLogo ? `
                <img src="${escapeHtml(biz.logo_path)}" alt="${escapeHtml(biz.name)} logo" class="detail-banner-logo" data-testid="detail-banner-logo">
              ` : `
                <span id="detail-initials">${escapeHtml((biz.name || 'BB').slice(0, 2).toUpperCase())}</span>
              `}
            </div>
            <div class="banner-crest-meta">
              <span class="banner-badge">Verified Busherian Biashara</span>
              <span class="banner-hint">Photographs &amp; premises gallery coming soon</span>
            </div>
          </div>
        `;
        if (btnShowAll) btnShowAll.style.display = 'none';
        if (mobileCounterEl) mobileCounterEl.style.display = 'none';
        if (photosNav) photosNav.style.display = 'none';
      }
    }

    const phoneRow = document.getElementById('detail-phone-row');
    if (phoneRow) {
      const displayPhone = formatKenyaPhone(biz.phone_primary, biz.country);
      phoneRow.innerHTML = `<strong>${escapeHtml(displayPhone || 'Contact via WhatsApp')}</strong><div style="font-size:12px;color:#7E8D84;">Primary business phone and verified WhatsApp</div>`;
    }
    const websiteRow = document.getElementById('detail-website-row');
    const websiteLink = document.getElementById('detail-website-link');
    if (websiteRow && websiteLink) {
      if (safeWebHref) {
        websiteLink.href = safeWebHref;
        websiteLink.textContent = biz.website_url || safeWebHref;
        websiteRow.style.display = 'block';
      } else {
        websiteRow.style.display = 'none';
      }
    }
    const locRow = document.getElementById('detail-loc-row');
    if (locRow) {
      locRow.innerHTML = `<strong>${escapeHtml([biz.street_road, biz.area_neighborhood, biz.city_county].filter(Boolean).join(', '))}</strong><div style="font-size:12px;color:#7E8D84;">${escapeHtml(biz.landmark_directions || 'Directions available via route link')}</div>`;
    }

    const moreSection = document.getElementById('detail-more-section');
    const moreGrid = document.getElementById('detail-more-grid');
    if (moreSection && moreGrid) {
      const sameSector = state.businesses.filter(b => b.id !== biz.id && b.sector_id === biz.sector_id).slice(0, 4);
      if (sameSector.length > 0) {
        moreGrid.innerHTML = sameSector.map(b => `
          <a class="mini-biz-card" href="/biz/${escapeHtml(b.slug)}" onclick="event.preventDefault(); openBizDetail('${escapeHtml(b.slug)}')">
            <strong style="color:#114B3E;">${escapeHtml(b.name)}</strong>
            <span style="font-size:12px;color:#7B1113;">${escapeHtml(b.specialty_name || '')}</span>
            <span style="font-size:11.5px;color:#7E8D84;">${escapeHtml(b.city_county || '')}</span>
          </a>
        `).join('');
        moreSection.style.display = 'block';
      } else {
        moreSection.style.display = 'none';
      }
    }

    const confDateEl = document.getElementById('detail-confirmed-date');
    if (confDateEl) {
      const dStr = biz.verified_at || biz.created_at || '2026-10-01';
      const d = new Date(dStr);
      const months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
      confDateEl.textContent = `${months[d.getMonth()]} ${d.getFullYear()}`;
    }
    const reportLink = document.getElementById('detail-report-link');
    if (reportLink) {
      reportLink.href = `/takedown.php?biz=${encodeURIComponent(biz.slug)}`;
    }

    renderRecommendationsPanel(biz.id, biz.recommendations);
  }

  function getVisitorToken() {
    let token = localStorage.getItem('bbiz_visitor_token');
    if (!token) {
      token = 'bbvt_' + Math.random().toString(36).substring(2, 15) + Math.random().toString(36).substring(2, 15);
      try { localStorage.setItem('bbiz_visitor_token', token); } catch (_) {}
    }
    return token;
  }

  function getRecommenderProfile() {
    try {
      const raw = localStorage.getItem('bbiz_recommender_profile');
      if (raw) return JSON.parse(raw);
    } catch (_) {}
    return null;
  }

  function saveRecommenderProfile(prof) {
    try {
      localStorage.setItem('bbiz_recommender_profile', JSON.stringify(prof));
    } catch (_) {}
  }

  function renderRecommendationsPanel(bizId, initialRecs) {
    const btn = document.getElementById('btn-toggle-recommend');
    if (btn) btn.setAttribute('data-biz-id', String(bizId));

    if (initialRecs && typeof initialRecs === 'object') {
      updateRecommendationsUI(initialRecs);
    }

    // Fetch live recommendation status for this visitor
    fetch(`/api/recommend.php?business_id=${bizId}&visitor_token=${encodeURIComponent(getVisitorToken())}`)
      .then(r => r.json())
      .then(data => {
        if (data && data.status === 'ok') {
          updateRecommendationsUI(data);
        }
      })
      .catch(() => {});
  }

  function updateRecommendationsUI(data) {
    const summaryEl = document.getElementById('detail-recs-summary');
    if (summaryEl && data.summary_html) {
      summaryEl.innerHTML = data.summary_html;
    }
    const btn = document.getElementById('btn-toggle-recommend');
    if (btn) {
      if (data.user_recommended) {
        btn.textContent = '✓ You recommended this (Click to take back)';
        btn.classList.add('is-recommended');
      } else {
        btn.textContent = 'I have used them and recommend them';
        btn.classList.remove('is-recommended');
      }
    }
  }

  window.handleRecommendButtonClick = async function() {
    const btn = document.getElementById('btn-toggle-recommend');
    if (!btn) return;
    const bizId = Number(btn.getAttribute('data-biz-id'));
    if (!bizId) return;

    const isAlreadyRecommended = btn.classList.contains('is-recommended');

    if (isAlreadyRecommended) {
      btn.disabled = true;
      try {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const resp = await fetch('/api/recommend.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            business_id: bizId,
            visitor_token: getVisitorToken(),
            csrf_token: csrfToken,
            action: 'retract'
          })
        });
        const data = await resp.json();
        if (data.status === 'ok') {
          updateRecommendationsUI(data);
          showToast('Recommendation taken back');
        } else {
          showToast(data.message || 'Could not take back recommendation. Please refresh the page and try again.');
        }
      } catch (err) {
        console.error(err);
        showToast('Could not take back recommendation');
      } finally {
        btn.disabled = false;
      }
      return;
    }

    window.openRecommendationModal(bizId);
  };

  const FALLBACK_HOUSES = {
    AHS: ['Livingstone', 'Aggrey', 'Wilberforce', 'Grieve', 'Arthur', 'Francis', 'Smith', 'Sellwood', 'Campbell', 'Sanders', 'Wangai', 'Githaiga', 'Maneno'],
    AGHS: ['Watson', 'Stephenson', 'Burns', 'Kenya', 'McPherson', 'Bruce', 'Dorcas Luseno', 'Joan Waithaka', 'Joan Mjomba', 'Rebecca Karanja', 'Other / Unlisted House']
  };

  function updateRecommendHousesDropdown(schoolCode, targetHouse) {
    const houseSelect = document.getElementById('rec-house');
    if (!houseSelect) return;
    const code = (schoolCode || 'AHS').toUpperCase().indexOf('GIRL') !== -1 || (schoolCode || 'AHS').toUpperCase().indexOf('AGHS') !== -1 ? 'AGHS' : 'AHS';
    const houses = (window.BB_HOUSES && window.BB_HOUSES[code]) ? window.BB_HOUSES[code] : (FALLBACK_HOUSES[code] || FALLBACK_HOUSES.AHS);
    const currentVal = targetHouse || houseSelect.value;
    houseSelect.innerHTML = '<option value="">Select your house...</option>';
    houses.forEach(function(h) {
      const opt = document.createElement('option');
      opt.value = h;
      opt.textContent = h;
      if (h === currentVal) opt.selected = true;
      houseSelect.appendChild(opt);
    });
  }

  window.openRecommendationModal = function(bizId) {
    const modal = document.getElementById('modal-recommend');
    if (!modal) return;
    const bizInput = document.getElementById('rec-biz-id');
    if (bizInput) bizInput.value = String(bizId);

    const schoolEl = document.getElementById('rec-school');
    if (schoolEl && !schoolEl.hasAttribute('data-houses-bound')) {
      schoolEl.setAttribute('data-houses-bound', '1');
      schoolEl.addEventListener('change', function() {
        updateRecommendHousesDropdown(schoolEl.value, '');
      });
    }

    const prof = getRecommenderProfile() || {};
    const serverProf = window.BBIZ_ALUMNI_PROFILE || {};

    const activeSchool = serverProf.school || prof.school || (schoolEl ? schoolEl.value : 'AHS');
    if (schoolEl && activeSchool) {
      schoolEl.value = activeSchool;
    }

    const activeHouse = serverProf.house || prof.house || '';
    updateRecommendHousesDropdown(activeSchool, activeHouse);

    const nameEl = document.getElementById('rec-name');
    if (nameEl && !nameEl.value) {
      nameEl.value = prof.name || window.BBIZ_CURRENT_MEMBER_NAME || '';
    }

    const yearEl = document.getElementById('rec-year');
    if (yearEl && !yearEl.value) {
      const activeYear = serverProf.year || prof.year;
      if (activeYear) yearEl.value = activeYear;
    }

    modal.hidden = false;
    modal.classList.add('open');
  };

  window.closeRecommendationModal = function() {
    const modal = document.getElementById('modal-recommend');
    if (!modal) return;
    modal.classList.remove('open');
    modal.hidden = true;
  };

  window.submitRecommendationModal = async function() {
    const bizId = Number(document.getElementById('rec-biz-id').value);
    const nameEl = document.getElementById('rec-name');
    const name = nameEl ? nameEl.value.trim() : '';
    const schoolEl = document.getElementById('rec-school');
    const school = schoolEl ? schoolEl.value : 'AHS';
    const yearEl = document.getElementById('rec-year');
    const year = yearEl ? yearEl.value.trim() : '';
    const houseEl = document.getElementById('rec-house');
    const house = houseEl ? houseEl.value.trim() : '';

    if (!house) {
      showToast('Please select your House to complete verification.');
      if (houseEl) houseEl.focus();
      return;
    }

    const consentEl = document.getElementById('rec-consent');
    if (!consentEl || !consentEl.checked) {
      showToast('Please check the box to confirm consent to publish your recommendation.');
      return;
    }

    saveRecommenderProfile({ name, school, house, year: year ? Number(year) : null });
    window.closeRecommendationModal();

    const btn = document.getElementById('btn-toggle-recommend');
    if (btn) btn.disabled = true;

    try {
      const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const resp = await fetch('/api/recommend.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({
          business_id: bizId,
          visitor_token: getVisitorToken(),
          csrf_token: csrfToken,
          action: 'recommend',
          name: name,
          school: school,
          house: house,
          year: year ? Number(year) : null,
          consent_18_publication: 1
        })
      });
      const data = await resp.json();
      if (data.status === 'ok') {
        updateRecommendationsUI(data);
        if (data.action_taken === 'already_recommended') {
          showToast('You have already recommended this biashara.');
        } else {
          showToast('✓ Verified recommendation added!');
        }
      } else if (data.requires_auth) {
        showToast(data.message || 'Please sign in to recommend businesses.');
        window.openRecommendationModal(bizId);
      } else if (data.requires_alumni_profile) {
        showToast(data.message || 'Please select your House to complete verification.');
        window.openRecommendationModal(bizId);
      } else {
        showToast(data.message || 'Could not add recommendation');
      }
    } catch (err) {
      console.error(err);
      showToast('Could not add recommendation');
    } finally {
      if (btn) btn.disabled = false;
    }
  };

  // --- Airbnb-Style Photo Lightbox & Gallery Scrolling (#403) ---
  const photoLightboxState = {
    photos: [],
    currentIndex: 0,
    title: ''
  };

  function updatePhotoNavButtons() {
    const photosGrid = document.getElementById('detail-photos-grid');
    const btnLeft = document.getElementById('btn-photos-scroll-left');
    const btnRight = document.getElementById('btn-photos-scroll-right');
    if (!photosGrid || !btnLeft || !btnRight) return;

    const canScrollLeft = photosGrid.scrollLeft > 4;
    const canScrollRight = (photosGrid.scrollLeft + photosGrid.clientWidth) < (photosGrid.scrollWidth - 6);

    btnLeft.style.opacity = canScrollLeft ? '1' : '0.35';
    btnLeft.style.pointerEvents = canScrollLeft ? 'auto' : 'none';
    btnRight.style.opacity = canScrollRight ? '1' : '0.35';
    btnRight.style.pointerEvents = canScrollRight ? 'auto' : 'none';
  }

  function initPhotoGalleryNav() {
    const photosGrid = document.getElementById('detail-photos-grid');
    const btnLeft = document.getElementById('btn-photos-scroll-left');
    const btnRight = document.getElementById('btn-photos-scroll-right');

    if (btnLeft && photosGrid) {
      btnLeft.onclick = () => {
        photosGrid.scrollBy({ left: -Math.max(200, photosGrid.clientWidth * 0.75), behavior: 'smooth' });
      };
    }
    if (btnRight && photosGrid) {
      btnRight.onclick = () => {
        photosGrid.scrollBy({ left: Math.max(200, photosGrid.clientWidth * 0.75), behavior: 'smooth' });
      };
    }
    if (photosGrid) {
      photosGrid.addEventListener('scroll', updatePhotoNavButtons, { passive: true });
    }

    const btnCloseLightbox = document.getElementById('btn-close-lightbox');
    if (btnCloseLightbox) {
      btnCloseLightbox.onclick = closePhotoLightbox;
    }
    const lightboxBackdrop = document.getElementById('lightbox-backdrop');
    if (lightboxBackdrop) {
      lightboxBackdrop.onclick = closePhotoLightbox;
    }
    const btnLightboxPrev = document.getElementById('btn-lightbox-prev');
    if (btnLightboxPrev) {
      btnLightboxPrev.onclick = (e) => {
        e.stopPropagation();
        stepPhotoLightbox(-1);
      };
    }
    const btnLightboxNext = document.getElementById('btn-lightbox-next');
    if (btnLightboxNext) {
      btnLightboxNext.onclick = (e) => {
        e.stopPropagation();
        stepPhotoLightbox(1);
      };
    }

    // Touch swipe support for lightbox viewport
    const viewport = document.getElementById('lightbox-viewport');
    if (viewport) {
      let touchStartX = 0;
      let touchStartY = 0;
      viewport.addEventListener('touchstart', (e) => {
        if (e.touches && e.touches[0]) {
          touchStartX = e.touches[0].clientX;
          touchStartY = e.touches[0].clientY;
        }
      }, { passive: true });
      viewport.addEventListener('touchend', (e) => {
        if (e.changedTouches && e.changedTouches[0]) {
          const deltaX = e.changedTouches[0].clientX - touchStartX;
          const deltaY = e.changedTouches[0].clientY - touchStartY;
          if (Math.abs(deltaX) > Math.abs(deltaY) && Math.abs(deltaX) > 40) {
            stepPhotoLightbox(deltaX < 0 ? 1 : -1);
          } else if (deltaY > 60 && Math.abs(deltaX) < 40) {
            closePhotoLightbox();
          }
        }
      }, { passive: true });
    }

    // Bind server-rendered photo slots
    if (photosGrid) {
      photosGrid.querySelectorAll('.photo-slot').forEach(slot => {
        slot.onclick = () => {
          const idx = parseInt(slot.getAttribute('data-photo-index') || '0', 10);
          const photos = state.activeBusiness && Array.isArray(state.activeBusiness.photos)
            ? state.activeBusiness.photos
            : Array.from(photosGrid.querySelectorAll('.photo-slot img')).map(img => img.src);
          const title = state.activeBusiness ? state.activeBusiness.name : (document.getElementById('detail-name')?.textContent || '');
          openPhotoLightbox(photos, idx, title);
        };
      });
    }

    const btnShowAllServer = document.getElementById('btn-show-all-photos');
    if (btnShowAllServer) {
      btnShowAllServer.onclick = () => {
        const photos = state.activeBusiness && Array.isArray(state.activeBusiness.photos)
          ? state.activeBusiness.photos
          : Array.from(photosGrid ? photosGrid.querySelectorAll('.photo-slot img') : []).map(img => img.src);
        const title = state.activeBusiness ? state.activeBusiness.name : (document.getElementById('detail-name')?.textContent || '');
        openPhotoLightbox(photos, 0, title);
      };
    }
  }

  function openPhotoLightbox(photos, startIndex = 0, title = '') {
    if (!Array.isArray(photos) || photos.length === 0) return;
    photoLightboxState.photos = photos;
    photoLightboxState.currentIndex = Math.max(0, Math.min(startIndex, photos.length - 1));
    photoLightboxState.title = title || (state.activeBusiness ? state.activeBusiness.name : 'Photo Gallery');

    const lightbox = document.getElementById('bb-photo-lightbox');
    if (!lightbox) return;

    lightbox.hidden = false;
    document.body.style.overflow = 'hidden';

    renderLightboxPhoto();
    renderLightboxThumbs();
  }

  function closePhotoLightbox() {
    const lightbox = document.getElementById('bb-photo-lightbox');
    if (!lightbox) return;
    lightbox.hidden = true;
    document.body.style.overflow = '';
  }

  function stepPhotoLightbox(step) {
    const total = photoLightboxState.photos.length;
    if (total <= 1) return;
    photoLightboxState.currentIndex = (photoLightboxState.currentIndex + step + total) % total;
    renderLightboxPhoto();
    renderLightboxThumbs();
  }

  function gotoPhotoLightbox(index) {
    if (index < 0 || index >= photoLightboxState.photos.length) return;
    photoLightboxState.currentIndex = index;
    renderLightboxPhoto();
    renderLightboxThumbs();
  }

  function renderLightboxPhoto() {
    const img = document.getElementById('lightbox-img');
    const counter = document.getElementById('lightbox-counter');
    const titleEl = document.getElementById('lightbox-title');
    const prevBtn = document.getElementById('btn-lightbox-prev');
    const nextBtn = document.getElementById('btn-lightbox-next');

    const total = photoLightboxState.photos.length;
    const cur = photoLightboxState.currentIndex;
    const url = photoLightboxState.photos[cur];

    if (img && url) {
      img.src = url;
      img.alt = `${photoLightboxState.title} - Photo ${cur + 1} of ${total}`;
    }
    if (counter) {
      counter.textContent = `${cur + 1} / ${total}`;
    }
    if (titleEl) {
      titleEl.textContent = photoLightboxState.title;
    }
    if (prevBtn) {
      prevBtn.style.display = total > 1 ? 'inline-flex' : 'none';
    }
    if (nextBtn) {
      nextBtn.style.display = total > 1 ? 'inline-flex' : 'none';
    }
  }

  function renderLightboxThumbs() {
    const thumbs = document.getElementById('lightbox-thumbs');
    if (!thumbs) return;
    const total = photoLightboxState.photos.length;
    if (total <= 1) {
      thumbs.style.display = 'none';
      return;
    }
    thumbs.style.display = 'flex';
    thumbs.innerHTML = photoLightboxState.photos.map((url, i) => `
      <div class="lightbox-thumb${i === photoLightboxState.currentIndex ? ' active' : ''}" data-thumb-index="${i}" role="button" tabindex="0" aria-label="View photo ${i + 1}">
        <img src="${escapeHtml(url)}" alt="Thumbnail ${i + 1}">
      </div>
    `).join('');

    thumbs.querySelectorAll('.lightbox-thumb').forEach(th => {
      th.onclick = () => {
        const idx = parseInt(th.getAttribute('data-thumb-index') || '0', 10);
        gotoPhotoLightbox(idx);
      };
      th.onkeydown = (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          const idx = parseInt(th.getAttribute('data-thumb-index') || '0', 10);
          gotoPhotoLightbox(idx);
        }
      };
    });
  }

  window.openPhotoLightbox = openPhotoLightbox;
  window.closePhotoLightbox = closePhotoLightbox;
  window.stepPhotoLightbox = stepPhotoLightbox;

  window.openAllDetailPhotos = function () {
    if (window._currentDetailPhotos && window._currentDetailPhotos.length) {
      openPhotoLightbox(window._currentDetailPhotos, 0, window._currentDetailBizName || '');
    }
  };

  /* ==========================================================================
     Mobile Minimalist Filters & Bottom Sheet Logic (#405)
     ========================================================================== */
  function updateMobileActiveFilterBadge() {
    const badge = document.getElementById('mobile-active-filter-badge');
    if (!badge) return;
    let count = 0;
    if (state.selectedSectorId) count++;
    if (state.selectedCountry) count++;
    if (state.selectedCity) count++;
    if (state.selectedFounder) count++;
    if (state.selectedSchool) count++;
    if (state.openNow) count++;
    if (state.hasPerk) count++;
    if (state.b2bReady) count++;
    if (state.bookable) count++;
    if (state.searchQuery) count++;

    if (count > 0) {
      badge.textContent = String(count);
      badge.style.display = 'inline-block';
    } else {
      badge.style.display = 'none';
    }
  }

  function updateSheetApplyButtonText() {
    const applyBtn = document.getElementById('btn-sheet-apply');
    if (!applyBtn) return;
    const total = (state.pagination && state.pagination.total != null) ? state.pagination.total : state.businesses.length;
    applyBtn.textContent = 'Show ' + total + ' Biashara' + (total === 1 ? '' : 's');
  }

  function openMobileFilterSheet() {
    const sheet = document.getElementById('mobile-filter-sheet');
    const backdrop = document.getElementById('mobile-filter-sheet-backdrop');
    if (!sheet || !backdrop) return;

    // Sync sheet controls with current state
    const sortGroup = document.getElementById('sheet-sort-group');
    if (sortGroup) {
      sortGroup.querySelectorAll('.sheet-segment-btn').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-sheet-sort') === (state.activeSort || 'most_referenced'));
      });
    }

    const sectorSelect = document.getElementById('sheet-filter-sector');
    if (sectorSelect) {
      sectorSelect.value = state.selectedSectorId || '';
    }

    const founderSelect = document.getElementById('sheet-filter-founder');
    if (founderSelect) {
      const targetFounderLower = String(state.selectedFounder || '').trim().toLowerCase();
      let matchedVal = '';
      Array.from(founderSelect.options).forEach(opt => {
        if (targetFounderLower && String(opt.value || '').trim().toLowerCase() === targetFounderLower) {
          matchedVal = opt.value;
        }
      });
      founderSelect.value = matchedVal;
    }

    const countrySelect = document.getElementById('sheet-filter-country');
    const citySelect = document.getElementById('sheet-filter-city');
    if (countrySelect) {
      countrySelect.value = state.selectedCountry || '';
      countrySelect.classList.toggle('active-filter', Boolean(state.selectedCountry));
      syncSubdivisionsToSelect(citySelect, state.selectedCountry, state.selectedCity);
    }

    const schoolGroup = document.getElementById('sheet-school-group');
    if (schoolGroup) {
      schoolGroup.querySelectorAll('.sheet-segment-btn').forEach(btn => {
        btn.classList.toggle('active', (btn.getAttribute('data-sheet-school') || '') === (state.selectedSchool || ''));
      });
    }

    updateSheetApplyButtonText();
    backdrop.classList.add('active');
    sheet.classList.add('sheet-open');
    document.body.style.overflow = 'hidden';
  }

  function closeMobileFilterSheet() {
    const sheet = document.getElementById('mobile-filter-sheet');
    const backdrop = document.getElementById('mobile-filter-sheet-backdrop');
    if (sheet) sheet.classList.remove('sheet-open');
    if (backdrop) backdrop.classList.remove('active');
    document.body.style.overflow = '';
    updateMobileActiveFilterBadge();
  }

  function resetAllMobileFilters() {
    state.selectedSectorId = '';
    state.selectedSpecialtyId = '';
    state.selectedCountry = '';
    state.selectedCity = '';
    state.selectedFounder = '';
    state.selectedSchool = '';
    state.openNow = false;
    state.hasPerk = false;
    state.b2bReady = false;
    state.bookable = false;
    state.searchQuery = '';
    state.activeSort = 'most_referenced';
    state.explicitSort = '';

    // Clear search inputs
    const mobInput = document.getElementById('mobile-search-q');
    if (mobInput) mobInput.value = '';
    const deskInput = document.getElementById('search-q');
    if (deskInput) deskInput.value = '';
    const clearBtn = document.getElementById('btn-mobile-clear-search');
    if (clearBtn) clearBtn.style.display = 'none';

    // Clear rail pills
    const rail = document.getElementById('mobile-quick-rail');
    if (rail) {
      rail.querySelectorAll('.rail-pill').forEach(pill => {
        pill.classList.toggle('active', pill.getAttribute('data-rail-filter') === 'all');
      });
    }

    // Reset desktop controls
    if (els.sortSelect) els.sortSelect.value = 'most_referenced';
    if (els.countrySelect) {
      els.countrySelect.value = '';
      els.countrySelect.classList.remove('active-filter');
    }
    if (els.citySelect) {
      els.citySelect.value = '';
      els.citySelect.classList.remove('active-filter');
    }
    const sheetCountry = document.getElementById('sheet-filter-country');
    const sheetCity = document.getElementById('sheet-filter-city');
    if (sheetCountry) {
      sheetCountry.value = '';
      sheetCountry.classList.remove('active-filter');
    }
    if (sheetCity) {
      sheetCity.value = '';
      sheetCity.classList.remove('active-filter');
      syncSubdivisionsToSelect(sheetCity, '', '');
    }
    document.querySelectorAll('#sidebar-sector-nav .sector-nav-item').forEach(btn => {
      btn.classList.toggle('active', btn.getAttribute('data-sector-id') === '');
    });
    document.querySelectorAll('#sidebar-founder-nav .founder-nav-item').forEach(btn => {
      btn.classList.toggle('active', (btn.getAttribute('data-founder') || '') === '');
    });
    const sheetFounderReset = document.getElementById('sheet-filter-founder');
    if (sheetFounderReset) sheetFounderReset.value = '';
    updateFounderHeaderHint();
    document.querySelectorAll('#sidebar-school-nav .school-nav-item').forEach(btn => {
      btn.classList.toggle('active', (btn.getAttribute('data-school') || '') === '');
    });
    document.querySelectorAll('.quick-pills .pill').forEach(pill => {
      pill.classList.toggle('active', pill.getAttribute('data-quick-filter') === 'all');
    });

    state.pagination.page = 1;
    fetchBusinesses();
    closeMobileFilterSheet();
  }

  function syncSubdivisionsToSelect(citySelect, countryName, selectedCity) {
    if (!citySelect) return;
    const hierarchy = state.placeHierarchy || window.PLACE_HIERARCHY || {};
    let subdivisions = [];
    if (countryName && Array.isArray(hierarchy[countryName])) {
      subdivisions = hierarchy[countryName];
    } else if (!countryName && Array.isArray(hierarchy['Kenya'])) {
      subdivisions = hierarchy['Kenya'];
    }

    const unitLabels = window.PLACE_UNIT_LABELS || {};
    const unitPlural = (countryName && unitLabels[countryName])
      ? pluralizeUnitLabel(unitLabels[countryName])
      : 'Counties / Cities';

    citySelect.innerHTML = `<option value="">📍 All ${escapeHtml(unitPlural)}</option>`;
    subdivisions.forEach(sub => {
      const opt = document.createElement('option');
      opt.value = sub;
      opt.textContent = sub;
      if (sub === selectedCity) opt.selected = true;
      citySelect.appendChild(opt);
    });
    citySelect.classList.toggle('active-filter', Boolean(selectedCity));
  }

  function initMobileMinimalFilters() {
    window.openMobileFilterSheet = openMobileFilterSheet;
    window.closeMobileFilterSheet = closeMobileFilterSheet;
    window.resetAllMobileFilters = resetAllMobileFilters;

    // 1. Mobile Search input
    const mobSearchInput = document.getElementById('mobile-search-q');
    const mobClearBtn = document.getElementById('btn-mobile-clear-search');
    const deskSearchInput = document.getElementById('search-q');

    if (mobSearchInput) {
      let debounceTimer = null;
      mobSearchInput.addEventListener('input', (e) => {
        const val = e.target.value.trim();
        if (mobClearBtn) mobClearBtn.style.display = e.target.value.length > 0 ? 'inline-block' : 'none';
        if (deskSearchInput) deskSearchInput.value = e.target.value;

        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
          state.searchQuery = val;
          state.pagination.page = 1;
          fetchBusinesses();
          updateMobileActiveFilterBadge();
        }, 300);
      });
    }

    if (mobClearBtn) {
      mobClearBtn.addEventListener('click', () => {
        if (mobSearchInput) mobSearchInput.value = '';
        if (deskSearchInput) deskSearchInput.value = '';
        mobClearBtn.style.display = 'none';
        state.searchQuery = '';
        state.pagination.page = 1;
        fetchBusinesses();
        updateMobileActiveFilterBadge();
      });
    }

    // 2. Mobile Quick Rail Pills
    const rail = document.getElementById('mobile-quick-rail');
    if (rail) {
      rail.addEventListener('click', (e) => {
        const pill = e.target.closest('.rail-pill');
        if (!pill) return;
        const filterKey = pill.getAttribute('data-rail-filter');
        if (!filterKey) return;

        if (filterKey === 'all') {
          state.openNow = false;
          state.hasPerk = false;
          state.b2bReady = false;
          state.bookable = false;
          state.selectedSchool = '';
        } else if (filterKey === 'open_now') {
          state.openNow = !state.openNow;
        } else if (filterKey === 'has_perk') {
          state.hasPerk = !state.hasPerk;
        } else if (filterKey === 'b2b_ready') {
          state.b2bReady = !state.b2bReady;
        } else if (filterKey === 'bookable') {
          state.bookable = !state.bookable;
        } else if (filterKey === 'AHS' || filterKey === 'AGHS') {
          state.selectedSchool = state.selectedSchool === filterKey ? '' : filterKey;
        }

        // Sync rail pill active states
        const anyActive = state.openNow || state.hasPerk || state.b2bReady || state.bookable || !!state.selectedSchool;
        rail.querySelectorAll('.rail-pill').forEach(p => {
          const k = p.getAttribute('data-rail-filter');
          if (k === 'all') p.classList.toggle('active', !anyActive);
          else if (k === 'open_now') p.classList.toggle('active', state.openNow);
          else if (k === 'has_perk') p.classList.toggle('active', state.hasPerk);
          else if (k === 'b2b_ready') p.classList.toggle('active', state.b2bReady);
          else if (k === 'bookable') p.classList.toggle('active', state.bookable);
          else if (k === 'AHS' || k === 'AGHS') p.classList.toggle('active', state.selectedSchool === k);
        });

        // Sync desktop pills
        document.querySelectorAll('.quick-pills .pill').forEach(p => {
          const k = p.getAttribute('data-quick-filter');
          if (k === 'all') p.classList.toggle('active', !anyActive);
          else if (k === 'open_now') p.classList.toggle('active', state.openNow);
          else if (k === 'has_perk') p.classList.toggle('active', state.hasPerk);
          else if (k === 'b2b_ready') p.classList.toggle('active', state.b2bReady);
          else if (k === 'bookable') p.classList.toggle('active', state.bookable);
          else if (k === 'AHS' || k === 'AGHS') p.classList.toggle('active', state.selectedSchool === k);
        });

        state.pagination.page = 1;
        fetchBusinesses();
        updateMobileActiveFilterBadge();
      });
    }

    // 3. Bottom Sheet Controls
    const sortGroup = document.getElementById('sheet-sort-group');
    if (sortGroup) {
      sortGroup.addEventListener('click', (e) => {
        const btn = e.target.closest('.sheet-segment-btn');
        if (!btn) return;
        const sortVal = btn.getAttribute('data-sheet-sort');
        if (!sortVal) return;

        sortGroup.querySelectorAll('.sheet-segment-btn').forEach(b => b.classList.toggle('active', b === btn));
        state.activeSort = sortVal;
        state.explicitSort = sortVal;
        if (els.sortSelect) els.sortSelect.value = sortVal;

        state.pagination.page = 1;
        fetchBusinesses().then(updateSheetApplyButtonText);
      });
    }

    const sheetSector = document.getElementById('sheet-filter-sector');
    if (sheetSector) {
      sheetSector.addEventListener('change', (e) => {
        const secId = e.target.value;
        state.selectedSectorId = secId;
        state.selectedSpecialtyId = '';

        document.querySelectorAll('#sidebar-sector-nav .sector-nav-item').forEach(b => {
          b.classList.toggle('active', b.getAttribute('data-sector-id') === secId);
        });

        state.pagination.page = 1;
        fetchBusinesses().then(updateSheetApplyButtonText);
      });
    }

    const sheetFounder = document.getElementById('sheet-filter-founder');
    if (sheetFounder) {
      sheetFounder.addEventListener('change', (e) => {
        const fName = (e.target.value || '').trim();
        state.selectedFounder = fName;
        const fLower = fName.toLowerCase();
        document.querySelectorAll('#sidebar-founder-nav .founder-nav-item').forEach(b => {
          const bf = (b.getAttribute('data-founder') || '').trim().toLowerCase();
          b.classList.toggle('active', bf === fLower);
        });
        updateFounderHeaderHint();
        state.pagination.page = 1;
        fetchBusinesses({ resetPage: true }).then(updateSheetApplyButtonText);
      });
    }

    const sheetCountry = document.getElementById('sheet-filter-country');
    const sheetCity = document.getElementById('sheet-filter-city');
    if (sheetCountry && sheetCity) {
      sheetCountry.addEventListener('change', (e) => {
        const cCode = e.target.value;
        state.selectedCountry = cCode;
        state.selectedCity = '';
        sheetCountry.classList.toggle('active-filter', Boolean(cCode));
        syncSubdivisionsToSelect(sheetCity, cCode, '');

        if (els.countrySelect) {
          els.countrySelect.value = cCode;
          els.countrySelect.classList.toggle('active-filter', !!cCode);
          if (els.citySelect) {
            populateCitiesDropdown(cCode);
            els.citySelect.value = '';
            els.citySelect.classList.remove('active-filter');
          }
          if (window.filterByCountry) window.filterByCountry(cCode);
        }

        state.pagination.page = 1;
        fetchBusinesses().then(updateSheetApplyButtonText);
      });

      sheetCity.addEventListener('change', (e) => {
        const cityName = e.target.value;
        state.selectedCity = cityName;
        sheetCity.classList.toggle('active-filter', Boolean(cityName));
        if (els.citySelect) {
          els.citySelect.value = cityName;
          els.citySelect.classList.toggle('active-filter', !!cityName);
        }

        state.pagination.page = 1;
        fetchBusinesses().then(updateSheetApplyButtonText);
      });
    }

    const sheetSchool = document.getElementById('sheet-school-group');
    if (sheetSchool) {
      sheetSchool.addEventListener('click', (e) => {
        const btn = e.target.closest('.sheet-segment-btn');
        if (!btn) return;
        const schoolVal = btn.getAttribute('data-sheet-school') || '';

        sheetSchool.querySelectorAll('.sheet-segment-btn').forEach(b => b.classList.toggle('active', b === btn));
        state.selectedSchool = schoolVal;

        document.querySelectorAll('#sidebar-school-nav .school-nav-item').forEach(b => {
          b.classList.toggle('active', (b.getAttribute('data-school') || '') === schoolVal);
        });

        state.pagination.page = 1;
        fetchBusinesses().then(updateSheetApplyButtonText);
      });
    }

    updateMobileActiveFilterBadge();
  }

  function showDirectoryView() {
    const detailShell = document.getElementById('view-directory-shell');
    const detailView = document.getElementById('view-biz-detail');
    if (detailView) detailView.style.display = 'none';
    if (detailShell) detailShell.style.display = 'flex';
    document.title = 'Busherian Biasharas — Verified Alumni Business Directory of the Alliances (AHS & AGHS)';
    if (window.history && window.history.pushState) {
      window.history.pushState({}, document.title, '/');
    }
  }

  function switchDirectoryView(viewMode) {
    state.currentViewMode = viewMode;
    const btnGrid = document.getElementById('btn-view-grid');
    const btnList = document.getElementById('btn-view-list');
    const btnSector = document.getElementById('btn-view-sector');
    const containerGrid = document.getElementById('cards-grid');
    const containerList = document.getElementById('container-list');
    const containerSector = document.getElementById('container-sector');

    if (btnGrid) btnGrid.classList.toggle('active', viewMode === 'grid');
    if (btnList) btnList.classList.toggle('active', viewMode === 'list');
    if (btnSector) btnSector.classList.toggle('active', viewMode === 'sector');

    if (viewMode === 'grid') {
      if (containerGrid) containerGrid.style.display = 'grid';
      if (containerList) containerList.style.display = 'none';
      if (containerSector) containerSector.style.display = 'none';
    } else if (viewMode === 'list') {
      if (containerGrid) containerGrid.style.display = 'none';
      if (containerList) {
        containerList.style.display = 'block';
        renderListView();
      }
      if (containerSector) containerSector.style.display = 'none';
    } else if (viewMode === 'sector') {
      if (containerGrid) containerGrid.style.display = 'none';
      if (containerList) containerList.style.display = 'none';
      if (containerSector) {
        containerSector.style.display = 'flex';
        renderSectorView();
      }
    }
  }

  function renderListView() {
    const containerList = document.getElementById('container-list');
    if (!containerList) return;
    const items = state.businesses || [];
    if (items.length === 0) {
      containerList.innerHTML = `
        <div style="background:#FFFFFF;border:1px dashed #D1D5DB;border-radius:12px;padding:2rem;text-align:center;">
          <h3 style="margin:0 0 0.5rem 0;color:#7B1113;">No matching biasharas found</h3>
          <p style="margin:0;color:#6B7280;font-size:0.9rem;">Try clearing your search or selecting another sector or location.</p>
        </div>
      `;
      return;
    }

    containerList.innerHTML = `
      <div class="biz-list-group" data-testid="biz-list-group">
        ${items.map(b => {
          const normWa = formatKenyaPhone(b.whatsapp_number, b.country);
          const normPhone = formatKenyaPhone(b.phone_primary, b.country);
          const hasWa = Boolean(normWa && normWa.replace(/[^0-9]/g, '').length >= 7);
          const waClean = hasWa ? normWa.replace(/[^0-9]/g, '') : '';
          const schoolBadge = b.school_badge === 'BOTH' ? 'AHS & AGHS' : (b.school_badge || 'AHS');
          const schoolCls = (b.school_badge || 'ahs').toLowerCase();
          const locText = [b.area_neighborhood, b.city_county].filter(Boolean).join(', ');

          const hours = b.hours_status || { state: 'CLOSED', badge_text: 'Closed' };

          let founderHtml = '';
          const listFounderText = formatFounderAttributionText(b, escapeHtml);
          if (listFounderText) {
            founderHtml = `
              <div class="biz-list-founder">
                <span>👤</span>
                <span>${listFounderText}</span>
              </div>
            `;
          }

          const perkHtml = b.alumni_perk
            ? `<div class="biz-list-perk">🎁 <strong>Perk:</strong> ${escapeHtml(b.alumni_perk)}</div>`
            : '';

          return `
            <article class="biz-list-item" data-biz-id="${b.id}" data-testid="biz-list-item">
              <div class="biz-list-item-inner">
                <div class="biz-list-main-info">
                  <div class="biz-list-title-row">
                    <a href="/biz/${escapeHtml(b.slug)}" class="biz-list-title" onclick="event.preventDefault(); openBizDetail('${escapeHtml(b.slug)}')">
                      ${escapeHtml(b.name)}
                    </a>
                    <div class="biz-list-badges">
                      <span class="school-badge ${schoolCls}">${escapeHtml(schoolBadge)}</span>
                    </div>
                  </div>

                  <div class="biz-list-meta-row">
                    <span class="biz-list-specialty">${escapeHtml(b.specialty_name || b.sector_name || '')}</span>
                    ${locText ? `<span class="biz-list-meta-dot">•</span><span class="biz-list-location">📍 ${escapeHtml(locText)}</span>` : ''}
                  </div>

                  ${founderHtml}
                  ${perkHtml}
                </div>

                <div class="biz-list-actions">
                  ${hasWa ? `
                    <a href="https://wa.me/${waClean}?text=Hello%20${encodeURIComponent(b.name)}" target="_blank" rel="noopener" class="btn-list-action btn-list-wa" title="Chat on WhatsApp" onclick="event.stopPropagation()">
                      <span>💬</span> <span>WhatsApp</span>
                    </a>
                  ` : `
                    <button type="button" class="btn-list-action btn-list-wa btn-action-disabled" disabled title="No WhatsApp line provided" onclick="event.stopPropagation()">
                      <span>💬</span> <span>WhatsApp</span>
                    </button>
                  `}
                  ${normPhone ? `
                    <a href="tel:${escapeHtml(normPhone)}" class="btn-list-action btn-list-call" title="Call directly" onclick="event.stopPropagation()">
                      <span>📞</span> <span>Call</span>
                    </a>
                  ` : ''}
                  <a href="/biz/${escapeHtml(b.slug)}" class="btn-list-action btn-list-details" onclick="event.preventDefault(); openBizDetail('${escapeHtml(b.slug)}');">
                    <span>Details</span> <span>&rarr;</span>
                  </a>
                </div>
              </div>
            </article>
          `;
        }).join('')}
      </div>
    `;
  }

  function renderSectorView() {
    const containerSector = document.getElementById('container-sector');
    if (!containerSector) return;
    const items = state.businesses || [];
    if (items.length === 0) {
      containerSector.innerHTML = '<p style="padding:20px;text-align:center;color:#6B7280;">No biasharas found.</p>';
      return;
    }
    const bySector = {};
    items.forEach(b => {
      const sName = b.sector_name || 'General Biasharas';
      if (!bySector[sName]) bySector[sName] = [];
      bySector[sName].push(b);
    });

    containerSector.innerHTML = Object.entries(bySector).map(([secName, bizList]) => `
      <section style="background:#FFFFFF;border:1px solid #E5DEC9;border-radius:14px;padding:20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;border-bottom:1.5px solid #EFE9DC;padding-bottom:8px;">
          <h3 style="font-size:16px;font-weight:800;color:#114B3E;margin:0;">📁 ${escapeHtml(secName)}</h3>
          <span style="font-size:12px;font-weight:700;background:#E8F2EE;color:#114B3E;padding:3px 10px;border-radius:999px;">${bizList.length} ${bizList.length === 1 ? 'Biashara' : 'Biasharas'}</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill, minmax(300px, 1fr));gap:16px;">
          ${bizList.map(b => {
            const normWa = formatKenyaPhone(b.whatsapp_number, b.country);
            const normPhone = formatKenyaPhone(b.phone_primary, b.country);
            const hasWa = Boolean(normWa && normWa.replace(/[^0-9]/g, '').length >= 7);
            const waClean = hasWa ? normWa.replace(/[^0-9]/g, '') : '';
            return `
              <div style="border:1px solid #E5DEC9;border-radius:10px;padding:16px;background:#FBF8F3;">
                <div style="font-weight:800;font-size:16px;color:#114B3E;cursor:pointer;" onclick="openBizDetail('${escapeHtml(b.slug)}')">${escapeHtml(b.name)}</div>
                <div style="font-size:12.5px;color:#7B1113;font-weight:700;margin-top:2px;">${escapeHtml(b.specialty_name || '')} · ${escapeHtml(b.city_county || '')}</div>
                ${formatFounderAttributionText(b, escapeHtml) ? `<div style="font-size:12px;color:#57645C;margin:4px 0;">👤 ${formatFounderAttributionText(b, escapeHtml)}</div>` : ''}
                <div style="display:flex;gap:6px;margin-top:12px;align-items:center;">
                  ${hasWa ? `<a href="https://wa.me/${waClean}" target="_blank" rel="noopener" class="btn-action-primary btn-action-whatsapp" style="font-size:12px;height:32px;padding:0 12px;">💬 WhatsApp</a>` : `<button type="button" class="btn-action-primary btn-action-whatsapp btn-action-disabled" disabled style="font-size:12px;height:32px;padding:0 12px;" title="No WhatsApp line provided">💬 WhatsApp</button>`}
                  ${normPhone ? `<a href="tel:${escapeHtml(normPhone)}" class="btn-action-primary btn-action-call" style="font-size:12px;height:32px;padding:0 12px;">📞 Call</a>` : ''}
                  <a href="/biz/${escapeHtml(b.slug)}" onclick="event.preventDefault(); openBizDetail('${escapeHtml(b.slug)}')" class="link-secondary" style="margin-left:auto;font-size:12px;">Details &rarr;</a>
                </div>
              </div>
            `;
          }).join('')}
        </div>
      </section>
    `).join('');
  }

  function toggleSidebarFilters() {
    const sidebar = document.getElementById('filters-sidebar');
    const hideBtn = document.getElementById('btn-sidebar-hide');
    if (!sidebar) return;
    const isCollapsed = sidebar.classList.toggle('collapsed');
    if (hideBtn) hideBtn.textContent = isCollapsed ? 'Show' : 'Hide';
  }

  function toggleSectorCollapse(forceOpen) {
    const nav = document.getElementById('sidebar-sector-nav');
    const btn = document.getElementById('btn-toggle-sector-collapse');
    if (!nav || !btn) return;
    const isCurrentlyCollapsed = nav.classList.contains('collapsed');
    const willOpen = typeof forceOpen === 'boolean' ? forceOpen : isCurrentlyCollapsed;
    nav.classList.toggle('collapsed', !willOpen);
    btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
  }

  function updateSectorHeaderHint() {
    const hintEl = document.getElementById('sector-selected-hint');
    if (!hintEl) return;
    if (!state.selectedSectorId) {
      hintEl.style.display = 'none';
      hintEl.textContent = '';
    } else {
      const activeBtn = document.querySelector(`#sidebar-sector-nav .sector-nav-item[data-sector-id="${state.selectedSectorId}"]`);
      const name = activeBtn ? (activeBtn.querySelector('span:first-child')?.textContent || '').trim() : '';
      if (name && name !== 'All sectors') {
        hintEl.textContent = name.length > 18 ? (name.slice(0, 16) + '…') : name;
        hintEl.style.display = 'inline-block';
      } else {
        hintEl.style.display = 'none';
        hintEl.textContent = '';
      }
    }
  }

  function toggleFounderCollapse(forceOpen) {
    const nav = document.getElementById('sidebar-founder-nav');
    const btn = document.getElementById('btn-toggle-founder-collapse');
    if (!nav || !btn) return;
    const isCurrentlyCollapsed = nav.classList.contains('collapsed');
    const willOpen = typeof forceOpen === 'boolean' ? forceOpen : isCurrentlyCollapsed;
    nav.classList.toggle('collapsed', !willOpen);
    btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
  }

  function updateFounderHeaderHint() {
    const hintEl = document.getElementById('founder-selected-hint');
    if (!hintEl) return;
    const fName = String(state.selectedFounder || '').trim();
    if (!fName) {
      hintEl.style.display = 'none';
      hintEl.textContent = '';
    } else {
      hintEl.textContent = fName.length > 18 ? (fName.slice(0, 16) + '…') : fName;
      hintEl.style.display = 'inline-block';
    }
  }

  function syncFounderControls(founderName) {
    const clean = String(founderName || '').trim();
    const targetLower = clean.toLowerCase();
    document.querySelectorAll('#sidebar-founder-nav .founder-nav-item').forEach(btn => {
      const btnVal = String(btn.getAttribute('data-founder') || '').trim().toLowerCase();
      btn.classList.toggle('active', btnVal === targetLower);
    });
    const sheetFounder = document.getElementById('sheet-filter-founder');
    if (sheetFounder) {
      let matchedVal = '';
      Array.from(sheetFounder.options).forEach(opt => {
        if (targetLower && String(opt.value || '').trim().toLowerCase() === targetLower) {
          matchedVal = opt.value;
        }
      });
      sheetFounder.value = matchedVal;
    }
    updateFounderHeaderHint();
  }

  function filterByFounder(founderName) {
    const clean = String(founderName || '').trim();
    state.selectedFounder = clean;
    syncFounderControls(clean);
    if (clean) {
      toggleFounderCollapse(true);
    }
    state.currentPage = 1;
    fetchBusinesses({ resetPage: true });
  }

  function filterByFounderFromDetail(founderName) {
    const clean = String(founderName || '').trim();
    if (!clean) return;
    showDirectoryView();
    filterByFounder(clean);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function toggleMobileDrawer(open) {
    const sidebar = document.getElementById('filters-sidebar');
    const backdrop = document.getElementById('drawer-backdrop');
    if (!sidebar) return;
    const willOpen = (typeof open === 'boolean') ? open : !sidebar.classList.contains('drawer-open');
    sidebar.classList.toggle('drawer-open', willOpen);
    if (backdrop) {
      backdrop.classList.toggle('active', willOpen);
    }
    document.body.style.overflow = willOpen ? 'hidden' : '';
  }

  function filterBySector(sectorId) {
    state.selectedSectorId = sectorId ? String(sectorId) : '';
    if (els.sectorSelect) els.sectorSelect.value = state.selectedSectorId;
    const navItems = document.querySelectorAll('#sidebar-sector-nav .sector-nav-item');
    navItems.forEach(btn => {
      const sid = btn.getAttribute('data-sector-id') || '';
      btn.classList.toggle('active', sid === state.selectedSectorId);
    });
    updateSectorHeaderHint();
    fetchBusinesses();
  }

  function filterBySchool(schoolCode) {
    state.selectedSchool = schoolCode || '';
    const schoolItems = document.querySelectorAll('#sidebar-school-nav .school-nav-item');
    schoolItems.forEach(btn => {
      const code = btn.getAttribute('data-school') || '';
      btn.classList.toggle('active', code === state.selectedSchool);
    });
    fetchBusinesses();
  }

  function toggleQuickCheckbox(filterKey, isChecked) {
    if (filterKey === 'open_now') state.openNow = Boolean(isChecked);
    if (filterKey === 'has_perk') state.hasPerk = Boolean(isChecked);
    fetchBusinesses();
  }

  function triggerNearMeLocation() {
    if (els.nearMeBtn) {
      els.nearMeBtn.click();
    }
  }

  function shareBiz(slug, name) {
    const url = window.location.origin + '/biz/' + encodeURIComponent(slug);
    if (navigator.share) {
      navigator.share({
        title: name + ' — Busherian Biasharas',
        text: `Check out ${name} on Busherian Biasharas:`,
        url: url
      }).catch(() => {});
    } else if (navigator.clipboard) {
      navigator.clipboard.writeText(url).then(() => {
        showToast('✓ Link copied: ' + url);
      }).catch(() => {
        prompt('Copy business link:', url);
      });
    } else {
      prompt('Copy business link:', url);
    }
  }

  function showToast(msg) {
    let toast = document.getElementById('toast-msg');
    if (!toast) {
      toast = document.createElement('div');
      toast.id = 'toast-msg';
      toast.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#0B332A;color:#FFFFFF;padding:10px 22px;border-radius:999px;font-size:13px;font-weight:600;box-shadow:0 10px 30px rgba(0,0,0,0.2);z-index:2000;';
      document.body.appendChild(toast);
    }
    toast.textContent = msg;
    toast.style.display = 'block';
    setTimeout(() => { toast.style.display = 'none'; }, 3000);
  }

  window.openBizDetail = openBizDetail;
  window.showDirectoryView = showDirectoryView;
  window.switchDirectoryView = switchDirectoryView;
  window.toggleSidebarFilters = toggleSidebarFilters;
  window.toggleMobileDrawer = toggleMobileDrawer;
  window.toggleSectorCollapse = toggleSectorCollapse;
  window.toggleFounderCollapse = toggleFounderCollapse;
  window.filterBySector = filterBySector;
  window.filterByFounder = filterByFounder;
  window.filterByFounderFromDetail = filterByFounderFromDetail;
  window.filterBySchool = filterBySchool;
  window.toggleQuickCheckbox = toggleQuickCheckbox;
  window.triggerNearMeLocation = triggerNearMeLocation;
  window.shareBiz = shareBiz;
  window.showToast = showToast;

  window.addEventListener('popstate', (e) => {
    if (window.location.pathname.startsWith('/biz/')) {
      const slug = window.location.pathname.replace('/biz/', '').replace(/\/$/, '');
      if (slug) openBizDetail(slug);
    } else {
      showDirectoryView();
    }
  });

  async function openBusinessByIdOrFetch(bizId, opts) {
    const numericId = Number(bizId);
    if (!Number.isFinite(numericId) || numericId <= 0) return;
    const existing = state.businesses.find(b => Number(b.id) === numericId) || extraLoadedBusinesses.get(numericId);
    if (existing) {
      openBusinessModal(numericId, opts);
      return;
    }
    try {
      const res = await fetch('/api/businesses.php?id=' + encodeURIComponent(String(numericId)) + '&reveal=1');
      if (!res.ok) return;
      const data = await res.json();
      if (data && data.status === 'ok' && Array.isArray(data.businesses) && data.businesses.length > 0) {
        extraLoadedBusinesses.set(numericId, data.businesses[0]);
        openBusinessModal(numericId, opts);
      }
    } catch (_) {}
  }

  function openBusinessModal(bizId, opts) {
    const biz = state.businesses.find(b => Number(b.id) === Number(bizId)) || extraLoadedBusinesses.get(Number(bizId));
    if (!biz || !els.modalBackdrop || !els.modalContent) return;
    state.activeBusiness = biz;
    state.focusedBusinessId = biz.id;
    const isConcierge = Boolean(opts && opts.source === 'concierge');
    recordCheckout(biz.id, isConcierge ? 'concierge_ref' : 'profile_checkout');
    if (window.BBizMetrics) window.BBizMetrics.track('modal_open', { business_id: biz.id, meta_label: biz.name });
    renderInteractiveMap();

    const hours = biz.hours_status || { state: 'CLOSED', badge_text: 'Closed', today_key: 'mon', schedule_table: {} };
    const scheduleRows = Object.entries(hours.schedule_table || {}).map(([key, row]) => {
      const isToday = key === hours.today_key;
      return `<tr class="${isToday ? 'today-row' : ''}">
        <td>${escapeHtml(row.label)} ${isToday ? '(Today)' : ''}</td>
        <td style="text-align:right;">${escapeHtml(row.hours)}</td>
      </tr>`;
    }).join('');

    const normWaModal = formatKenyaPhone(biz.whatsapp_number || biz.phone_primary, biz.country);
    const waNumber = normWaModal.replace(/[^0-9]/g, '');
    const waText = encodeURIComponent(`Hi ${biz.name}, I found your business on Busherian Biasharas!`);
    const waUrl = waNumber ? `https://wa.me/${waNumber}?text=${waText}` : '';

    const safeCustomGmaps = sanitizeHttpUrl(biz.google_maps_url);
    const gmapsUrl = safeCustomGmaps
      || (biz.latitude !== null && biz.longitude !== null
        ? `https://www.google.com/maps/search/?api=1&query=${biz.latitude},${biz.longitude}`
        : `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(biz.name + ' ' + biz.city_county)}`);

    const wazeUrl = (biz.latitude !== null && biz.longitude !== null)
      ? `https://waze.com/ul?ll=${biz.latitude},${biz.longitude}&navigate=yes`
      : '';

    const safeWebsiteHref = withOutboundAttribution(biz.website_url);
    const safeBookingHref = withBookingAttribution(biz.booking_url);
    const isBuiltInBookable = !safeBookingHref && Boolean(biz.booking_enabled || biz.is_bookable);
    const minBookingDate = getTodayEatIsoDate();

    const socials = biz.socials || {};
    const socialBadges = [
      ['instagram', 'Instagram', socials.instagram],
      ['linkedin', 'LinkedIn', socials.linkedin],
      ['x', 'X (Twitter)', socials.x],
      ['facebook', 'Facebook', socials.facebook],
      ['tiktok', 'TikTok', socials.tiktok],
      ['youtube', 'YouTube', socials.youtube],
    ].map(([key, label, url]) => [key, label, withOutboundAttribution(url)])
     .filter(s => !!s[2]).map(([key, label, safeHref]) => `
      <a href="${escapeHtml(safeHref)}" target="_blank" rel="noopener noreferrer" data-track="social" class="btn btn-outline" style="font-size:0.8rem;padding:0.4rem 0.75rem;">
        ${escapeHtml(label)} &nearr;
      </a>
    `).join('');

    const schoolLabel = biz.school_badge === 'BOTH' ? 'AHS & AGHS' : `${biz.school_badge}`;
    const hasCoords = biz.latitude !== null && biz.longitude !== null;
    const modalPhotos = Array.isArray(biz.photos) ? biz.photos : [];
    const galleryHtml = modalPhotos.length > 0 ? `
      <div class="biz-photo-carousel" data-carousel-index="0">
        <div class="carousel-stage">
          <img id="modal-carousel-main-img" src="${escapeHtml(modalPhotos[0])}" alt="${escapeHtml(biz.name)} photo 1">
          ${modalPhotos.length > 1 ? `
            <button type="button" class="carousel-nav prev" data-carousel-step="-1" aria-label="Previous photo">&lsaquo;</button>
            <button type="button" class="carousel-nav next" data-carousel-step="1" aria-label="Next photo">&rsaquo;</button>
            <span id="modal-carousel-counter" class="carousel-counter">1 / ${modalPhotos.length}</span>
          ` : ''}
        </div>
        ${modalPhotos.length > 1 ? `
          <div class="carousel-thumbs">
            ${modalPhotos.map((u, idx) => `
              <button type="button" class="carousel-thumb ${idx === 0 ? 'active' : ''}" data-carousel-goto="${idx}">
                <img src="${escapeHtml(u)}" alt="Thumbnail ${idx + 1}">
              </button>
            `).join('')}
          </div>
        ` : ''}
      </div>
    ` : '';

    els.modalContent.innerHTML = `
      <div class="modal-header">
        <div>
          <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;margin-bottom:0.4rem;">
            ${(safeBookingHref || isBuiltInBookable) ? '<span class="badge-bookable">📅 Direct Booking Available</span>' : ''}
            ${biz.b2b_ready ? '<span class="badge-distance">🏢 B2B & LPO Ready</span>' : ''}
            ${biz.regulator_name ? `<span class="badge-distance">🛡️ ${escapeHtml(biz.regulator_name)}${biz.regulator_license ? ': ' + escapeHtml(biz.regulator_license) : ''}</span>` : ''}
          </div>
          <h2 style="margin:0;font-size:1.4rem;color:#111827;">${escapeHtml(biz.name)}</h2>
          <div style="font-size:0.86rem;font-weight:700;color:#7B1113;margin-top:0.2rem;">
            ${escapeHtml(biz.sector_name)} &rarr; ${escapeHtml(biz.specialty_name)}
          </div>
          ${biz.secondary_sector_name && biz.secondary_specialty_name ? `
            <div data-testid="modal-secondary-taxonomy" style="font-size:0.8rem;font-weight:700;color:#114B3E;margin-top:0.18rem;">
              + Secondary Field: ${escapeHtml(biz.secondary_sector_name)} &rarr; ${escapeHtml(biz.secondary_specialty_name)}
            </div>
          ` : ''}
        </div>
        <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;">
          ${biz.can_edit && biz.edit_url ? `<a href="${escapeHtml(biz.edit_url)}" class="btn btn-green" style="font-size:0.82rem;padding:0.4rem 0.85rem;">✏️ Edit My Business</a>` : ''}
          <button type="button" id="btn-close-modal" class="btn btn-outline" aria-label="Close modal">✕ Close</button>
        </div>
      </div>
      <div class="modal-body">
        ${galleryHtml}
        <p style="margin-top:0;color:#374151;font-size:0.95rem;">${escapeHtml(biz.description)}</p>

        ${biz.alumni_perk ? `
          <div class="card-Perk" style="font-size:0.88rem;padding:0.65rem 0.9rem;">
            🎁 <strong>Verified Busherian Alumni Offer:</strong> ${escapeHtml(biz.alumni_perk)}
          </div>
        ` : ''}

        <div class="cta-grid">
          ${safeBookingHref
            ? `<a href="${escapeHtml(safeBookingHref)}" target="_blank" rel="noopener noreferrer" data-track="booking" data-testid="modal-book-appointment-cta" class="btn btn-booking">📅 Book Appointment &nearr;</a>`
            : (isBuiltInBookable
                ? `<button type="button" data-open-booking-drawer="${biz.id}" data-testid="modal-book-appointment-cta" aria-expanded="false" aria-controls="modal-booking-drawer-${biz.id}" class="btn btn-booking">📅 Book Appointment</button>`
                : '')}
          ${safeWebsiteHref ? `<a href="${escapeHtml(safeWebsiteHref)}" target="_blank" rel="noopener noreferrer" data-track="website" class="btn btn-crimson">🌐 Visit Website &nearr;</a>` : ''}
          ${biz.phone_primary ? `<a href="tel:${escapeHtml(formatKenyaPhone(biz.phone_primary, biz.country))}" data-track="call" class="btn btn-green">📞 Call ${escapeHtml(formatKenyaPhone(biz.phone_primary, biz.country))}</a>` : ''}
          ${waUrl ? `<a href="${escapeHtml(waUrl)}" target="_blank" rel="noopener noreferrer" data-track="whatsapp" class="btn btn-gold">💬 WhatsApp Now</a>` : ''}
          ${biz.email_public ? `<a href="mailto:${escapeHtml(biz.email_public)}" data-track="email" class="btn btn-outline">✉️ Email Business</a>` : ''}
        </div>

        ${isBuiltInBookable ? `
          <div id="modal-booking-drawer-${biz.id}" data-testid="modal-booking-drawer" class="modal-booking-drawer" hidden>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:0.65rem;flex-wrap:wrap;margin-bottom:0.65rem;">
              <div>
                <h4 style="margin:0;color:#114B3E;font-size:0.98rem;">📅 Request an Appointment / Consultation with ${escapeHtml(biz.name)}</h4>
                <p style="margin:0.15rem 0 0 0;font-size:0.78rem;color:#4B5563;">Share your preferred slot below — your request goes directly to the business with zero platform commission.</p>
              </div>
              <button type="button" data-close-booking-drawer="${biz.id}" class="btn btn-outline" style="padding:0.25rem 0.6rem;font-size:0.76rem;">✕ Close</button>
            </div>
            <form data-booking-inquiry-form="${biz.id}" data-testid="modal-booking-form" novalidate>
              <input type="hidden" name="business_id" value="${biz.id}">
              <input type="hidden" name="csrf_token" value="">
              <input type="hidden" name="form_ts" value="">
              <input type="hidden" name="form_nonce" value="">
              <input type="hidden" name="form_sig" value="">
              <input type="hidden" name="js_interaction_token" value="">
              <div class="bbiz-contact-ext-field" aria-hidden="true">
                <label for="booking-ext-web-${biz.id}">Organization Website</label>
                <input type="text" id="booking-ext-web-${biz.id}" name="website" value="" autocomplete="nope" tabindex="-1">
              </div>

              <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(195px,1fr));gap:0.7rem;">
                <div>
                  <label for="booking-name-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Your Full Name *</label>
                  <input type="text" id="booking-name-${biz.id}" name="requester_name" data-testid="booking-requester-name" class="input-control" maxlength="120" required placeholder="e.g. Jane Wanjiku">
                </div>
                <div>
                  <label for="booking-email-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Your Email *</label>
                  <input type="email" id="booking-email-${biz.id}" name="requester_email" data-testid="booking-requester-email" class="input-control" maxlength="190" required placeholder="you@example.com">
                </div>
                <div>
                  <label for="booking-phone-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Your Phone / WhatsApp</label>
                  <input type="tel" id="booking-phone-${biz.id}" name="requester_phone" data-testid="booking-requester-phone" class="input-control" maxlength="40" placeholder="+2547...">
                </div>
              </div>

              <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(195px,1fr));gap:0.7rem;margin-top:0.7rem;">
                <div>
                  <label for="booking-date-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Preferred Date (EAT) *</label>
                  <input type="date" id="booking-date-${biz.id}" name="preferred_date" data-testid="booking-preferred-date" class="input-control" min="${escapeHtml(minBookingDate)}" value="${escapeHtml(minBookingDate)}" required>
                </div>
                <div>
                  <label for="booking-slot-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Preferred Time Window *</label>
                  <select id="booking-slot-${biz.id}" name="preferred_slot" data-testid="booking-preferred-slot" class="select-control" required>
                    <option value="Morning (8:00 AM - 12:00 PM EAT)">Morning (8:00 AM – 12:00 PM EAT)</option>
                    <option value="Midday / Early Afternoon (12:00 PM - 3:00 PM EAT)">Midday / Early Afternoon (12:00 PM – 3:00 PM EAT)</option>
                    <option value="Late Afternoon (3:00 PM - 6:00 PM EAT)">Late Afternoon (3:00 PM – 6:00 PM EAT)</option>
                    <option value="Evening / Flexible (By Arrangement)">Evening / Flexible (By Arrangement)</option>
                  </select>
                </div>
              </div>

              <div style="margin-top:0.7rem;">
                <label for="booking-topic-${biz.id}" style="font-weight:700;font-size:0.79rem;display:block;margin-bottom:0.2rem;">Brief Consultation Topic / Note *</label>
                <textarea id="booking-topic-${biz.id}" name="topic" data-testid="booking-topic" rows="2" maxlength="500" class="input-control" required placeholder="Briefly describe the service or consultation you would like to book..."></textarea>
              </div>

              <div style="margin-top:0.65rem;background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:0.6rem 0.75rem;font-size:0.77rem;color:#374151;">
                <label for="booking-age-${biz.id}" style="display:flex;align-items:flex-start;gap:0.45rem;margin-bottom:0.35rem;cursor:pointer;">
                  <input type="checkbox" id="booking-age-${biz.id}" name="age_attestation_18" data-testid="booking-age-checkbox" value="1" required style="margin-top:0.15rem;">
                  <span>I confirm that I am 18 years of age or older. *</span>
                </label>
                <label for="booking-privacy-${biz.id}" style="display:flex;align-items:flex-start;gap:0.45rem;cursor:pointer;">
                  <input type="checkbox" id="booking-privacy-${biz.id}" name="privacy_acknowledged" data-testid="booking-privacy-checkbox" value="1" required style="margin-top:0.15rem;">
                  <span>I consent to sharing the details above with <strong>${escapeHtml(biz.name)}</strong> to arrange this appointment in accordance with the <a href="/privacy.php" target="_blank" style="color:#7B1113;text-decoration:underline;">Privacy Notice</a>. *</span>
                </label>
              </div>

              <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-top:0.75rem;">
                ${biz.has_booking_email ? `<button type="submit" data-testid="booking-submit-email-btn" class="btn btn-crimson" style="font-size:0.82rem;">✉️ Send Request by Email</button>` : ''}
                ${waNumber ? `<button type="button" data-booking-whatsapp-btn="${biz.id}" data-wa-digits="${escapeHtml(waNumber)}" data-testid="booking-submit-whatsapp-btn" class="btn btn-green" style="font-size:0.82rem;">💬 Request via WhatsApp &nearr;</button>` : ''}
              </div>
              <div id="booking-drawer-status-${biz.id}" data-testid="booking-drawer-status" role="status" aria-live="polite" style="margin-top:0.6rem;font-size:0.82rem;font-weight:600;display:none;"></div>
            </form>
          </div>
        ` : ''}

        ${socialBadges ? `
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-top:0.6rem;">
            ${socialBadges}
          </div>
        ` : ''}

        <div id="modal-route-box" class="map-route-drawer" style="display:none;border-radius:10px;border:1px solid #D4AF37;margin-top:1rem;"></div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.15rem;margin-top:1.25rem;padding-top:1.1rem;border-top:1px solid #E5E7EB;">
          <div>
            <h4 style="margin:0 0 0.5rem 0;color:#114B3E;font-size:0.9rem;">📍 Physical Location & Navigation Pin</h4>
            <p style="margin:0 0 0.35rem 0;font-size:0.88rem;color:#111827;">
              <strong>${escapeHtml(biz.building_name || biz.branch_name || biz.name)}</strong>
              ${biz.floor_suite ? `, ${escapeHtml(biz.floor_suite)}` : ''}
            </p>
            <p style="margin:0 0 0.35rem 0;font-size:0.85rem;color:#4B5563;">
              ${escapeHtml([biz.street_road, biz.area_neighborhood, biz.city_county, (biz.country && biz.country !== 'Kenya') ? biz.country : ''].filter(Boolean).join(', '))}
            </p>
            ${biz.landmark_directions ? `<p style="margin:0 0 0.5rem 0;font-size:0.8rem;color:#6B7280;"><em>Landmark: ${escapeHtml(biz.landmark_directions)}</em></p>` : ''}
            ${biz.plus_code ? `<p style="margin:0 0 0.65rem 0;font-size:0.78rem;color:#114B3E;font-family:monospace;">Plus Code: ${escapeHtml(biz.plus_code)}</p>` : ''}
            <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
              ${hasCoords ? `
                <button type="button" data-route-biz-id="${biz.id}" class="btn btn-gold" style="font-size:0.8rem;">
                  🧭 Get Distance &amp; Directions
                </button>
              ` : ''}
              <a href="${escapeHtml(gmapsUrl)}" target="_blank" rel="noopener noreferrer" data-track="map_pin" class="btn btn-outline" style="font-size:0.8rem;">🗺️ Open in Google Maps</a>
              ${wazeUrl ? `<a href="${escapeHtml(wazeUrl)}" target="_blank" rel="noopener noreferrer" data-track="map_pin" class="btn btn-outline" style="font-size:0.8rem;">🚗 Navigate in Waze</a>` : ''}
            </div>
          </div>

          <div>
            <h4 style="margin:0 0 0.5rem 0;color:#114B3E;font-size:0.9rem;">🕒 Operating Hours (East Africa Time)</h4>
            <table class="hours-table">
              <tbody>${scheduleRows}</tbody>
            </table>
          </div>
        </div>

        <div style="margin-top:1.15rem;padding:0.8rem 0.95rem;background:#F0FDF4;border:1px solid #BBF7D0;border-radius:10px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.65rem;">
          <div style="font-size:0.8rem;color:#065F46;">
            ${biz.can_edit && biz.edit_url
              ? `<strong>✓ You manage this listing.</strong> Update hours, photos, contacts, or map pin anytime.`
              : `<strong>👤 Own this business? Sign in to edit</strong>${Array.isArray(biz.owner_email_hints) && biz.owner_email_hints.length > 0 ? ` <span style="color:#047857;">(Linked email: <strong>${escapeHtml(biz.owner_email_hints.join(' or '))}</strong>)</span>` : ''}`}
          </div>
          <div style="display:flex;gap:0.75rem;align-items:center;flex-wrap:wrap;">
            ${biz.can_edit && biz.edit_url
              ? `<a href="${escapeHtml(biz.edit_url)}" class="btn btn-green" style="font-size:0.78rem;padding:0.38rem 0.8rem;">✏️ Edit My Business Listing</a>`
              : `<a href="/owner/login.php?biz=${biz.id}" class="btn btn-green" style="font-size:0.78rem;padding:0.38rem 0.8rem;">🔑 Owner Sign In to Edit</a>`}
            <a href="/takedown.php?business_id=${biz.id}" style="color:#7B1113;font-weight:600;font-size:0.76rem;">Report or Remove Listing</a>
          </div>
        </div>
      </div>
    `;

    els.modalBackdrop.classList.add('open');
    renderRouteDrawerAndModalBox();
  }

  function exportB2BShortlist() {
    const selected = Array.from(state.shortlistIds)
      .map(id => state.shortlistedRecords.get(id) || state.businesses.find(b => Number(b.id) === Number(id)))
      .filter(Boolean);
    if (selected.length === 0) {
      alert('Select at least one business using "+ B2B Shortlist" on any card to export a procurement summary.');
      return;
    }
    const headers = ['Business Name', 'Industry Sector', 'Specialty', 'City/Area', 'B2B Ready', 'Accepts LPO', 'Regulator', 'Phone', 'Email', 'Website', 'Booking'];
    const sanitizeCsv = (val) => {
      const s = String(val ?? '').trim();
      const safe = (/^[=+\-@|\t\r]/.test(s)) ? ("'" + s) : s;
      return '"' + safe.replace(/"/g, '""') + '"';
    };
    const rows = selected.map(b => [
      b.name,
      b.secondary_sector_name ? `${b.sector_name} (+ ${b.secondary_sector_name})` : b.sector_name,
      b.secondary_specialty_name ? `${b.specialty_name} (+ ${b.secondary_specialty_name})` : b.specialty_name,
      `${b.area_neighborhood || ''} ${b.city_county || ''}`.trim(),
      b.b2b_ready ? 'Yes' : 'No',
      b.accepts_lpo ? 'Yes' : 'No',
      b.regulator_name ? (b.regulator_license ? `${b.regulator_name} (${b.regulator_license})` : b.regulator_name) : '',
      b.phone_primary,
      b.email_public,
      b.website_url,
      b.booking_url || ((b.booking_enabled || b.is_bookable) ? 'Direct Request' : 'No'),
    ].map(sanitizeCsv).join(','));

    const csvContent = [headers.map(sanitizeCsv).join(','), ...rows].join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'busherian-b2b-procurement-shortlist.csv';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  }

  // Wire Event Listeners
  const drawerSearchInput = document.getElementById('drawer-search-q');
  const drawerClearBtn = document.getElementById('btn-drawer-clear-search');

  if (els.searchInput) {
    let timer = null;
    const syncClearBtn = () => {
      const hasVal = els.searchInput.value.length > 0;
      if (els.searchClearBtn) {
        els.searchClearBtn.style.display = hasVal ? 'inline-flex' : 'none';
      }
      if (drawerSearchInput && drawerSearchInput.value !== els.searchInput.value) {
        drawerSearchInput.value = els.searchInput.value;
      }
      if (drawerClearBtn) {
        drawerClearBtn.style.display = hasVal ? 'inline-flex' : 'none';
      }
    };
    els.searchInput.addEventListener('input', (e) => {
      syncClearBtn();
      state.searchQuery = e.target.value.trim();
      if (els.conciergePanelInput) els.conciergePanelInput.value = e.target.value;
      const welcomeInput = document.getElementById('concierge-welcome-input');
      if (welcomeInput) welcomeInput.value = e.target.value;
      clearTimeout(timer);
      if (state.isConciergeMode) {
        if (state.searchQuery.length === 0) {
          renderConciergeWelcome();
        }
      } else {
        timer = setTimeout(() => {
          if (state.searchQuery.length >= 2 && window.BBizMetrics) {
            window.BBizMetrics.track('search', { meta_label: state.searchQuery });
          }
          fetchBusinesses();
        }, 220);
      }
    });
    els.searchInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        clearTimeout(timer);
        if (state.isConciergeMode) {
          if (state.searchQuery.length >= 2) {
            if (!hasConciergeConsent()) {
              state._pendingStarterPrompt = state.searchQuery;
              openConciergeConsentModal();
              return;
            }
            runConciergeSearch(state.searchQuery);
          }
        } else {
          fetchBusinesses();
        }
      }
    });
    if (els.searchClearBtn) {
      els.searchClearBtn.addEventListener('click', () => {
        els.searchInput.value = '';
        if (els.conciergePanelInput) els.conciergePanelInput.value = '';
        const welcomeInput = document.getElementById('concierge-welcome-input');
        if (welcomeInput) welcomeInput.value = '';
        syncClearBtn();
        state.searchQuery = '';
        clearTimeout(timer);
        if (state.isConciergeMode) {
          renderConciergeWelcome();
        } else {
          fetchBusinesses();
        }
        els.searchInput.focus();
      });
    }
    syncClearBtn();
  }

  // Wire Mobile Drawer Search input & clear button (#398)
  if (drawerSearchInput) {
    drawerSearchInput.addEventListener('input', (e) => {
      if (els.searchInput) {
        els.searchInput.value = e.target.value;
        els.searchInput.dispatchEvent(new Event('input'));
      }
      if (drawerClearBtn) {
        drawerClearBtn.style.display = e.target.value.length > 0 ? 'inline-flex' : 'none';
      }
    });
    drawerSearchInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        if (els.searchInput) {
          els.searchInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        }
      }
    });
    if (drawerClearBtn) {
      drawerClearBtn.addEventListener('click', () => {
        drawerSearchInput.value = '';
        drawerClearBtn.style.display = 'none';
        if (els.searchClearBtn) {
          els.searchClearBtn.click();
        } else if (els.searchInput) {
          els.searchInput.value = '';
          els.searchInput.dispatchEvent(new Event('input'));
        }
      });
    }
  }

  if (els.sectorSelect) {
    els.sectorSelect.addEventListener('change', (e) => {
      state.selectedSectorId = e.target.value;
      state.selectedSpecialtyId = '';
      populateSpecialtiesDropdown(state.selectedSectorId);
      fetchBusinesses();
    });
  }

  if (els.specialtySelect) {
    els.specialtySelect.addEventListener('change', (e) => {
      state.selectedSpecialtyId = e.target.value;
      fetchBusinesses();
    });
  }

  if (els.countrySelect) {
    populateCitiesDropdown('');
    els.countrySelect.addEventListener('change', (e) => {
      state.selectedCountry = e.target.value;
      state.selectedCity = '';
      els.countrySelect.classList.toggle('active-filter', Boolean(state.selectedCountry));
      if (els.citySelect) {
        els.citySelect.classList.remove('active-filter');
      }
      populateCitiesDropdown(state.selectedCountry);
      fetchBusinesses();
    });
  }

  if (els.citySelect) {
    els.citySelect.addEventListener('change', (e) => {
      state.selectedCity = e.target.value;
      els.citySelect.classList.toggle('active-filter', Boolean(state.selectedCity));
      fetchBusinesses();
    });
  }

  if (els.radiusSelect) {
    els.radiusSelect.addEventListener('change', (e) => {
      state.radiusKm = e.target.value;
      fetchBusinesses();
    });
  }

  if (els.nearMeBtn) {
    els.nearMeBtn.addEventListener('click', async () => {
      els.nearMeBtn.textContent = '📍 Locating...';
      try {
        await captureBrowserLocation(true);
        els.nearMeBtn.textContent = '📍 Near Me (Active)';
        els.nearMeBtn.classList.add('active');
        fetchBusinesses();
      } catch (err) {
        els.nearMeBtn.textContent = '📍 Near Me';
        alert(err.message || 'Please allow browser location access to filter businesses near you.');
      }
    });
  }

  document.querySelectorAll('[data-quick-filter]').forEach(btn => {
    btn.addEventListener('click', () => {
      const f = btn.getAttribute('data-quick-filter');
      if (f === 'all') {
        state.openNow = false;
        state.hasPerk = false;
        state.b2bReady = false;
        state.bookable = false;
        state.selectedSchool = '';
        state.selectedCountry = '';
        state.selectedCity = '';
        if (els.countrySelect) {
          els.countrySelect.value = '';
          els.countrySelect.classList.remove('active-filter');
        }
        if (els.citySelect) {
          populateCitiesDropdown('');
          els.citySelect.value = '';
          els.citySelect.classList.remove('active-filter');
        }
        document.querySelectorAll('[data-quick-filter]').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('[data-quick-filter="all"]').forEach(b => b.classList.add('active'));
      } else if (f === 'open_now') {
        state.openNow = !state.openNow;
        document.querySelectorAll('[data-quick-filter="open_now"]').forEach(b => b.classList.toggle('active', state.openNow));
      } else if (f === 'has_perk') {
        state.hasPerk = !state.hasPerk;
        document.querySelectorAll('[data-quick-filter="has_perk"]').forEach(b => b.classList.toggle('active', state.hasPerk));
      } else if (f === 'b2b_ready') {
        state.b2bReady = !state.b2bReady;
        document.querySelectorAll('[data-quick-filter="b2b_ready"]').forEach(b => b.classList.toggle('active', state.b2bReady));
      } else if (f === 'bookable') {
        state.bookable = !state.bookable;
        document.querySelectorAll('[data-quick-filter="bookable"]').forEach(b => b.classList.toggle('active', state.bookable));
      } else if (f === 'AHS' || f === 'AGHS') {
        state.selectedSchool = (state.selectedSchool === f) ? '' : f;
        document.querySelectorAll('[data-quick-filter="AHS"],[data-quick-filter="AGHS"]').forEach(b => {
          b.classList.toggle('active', b.getAttribute('data-quick-filter') === state.selectedSchool);
        });
      }
      if (window.BBizMetrics) window.BBizMetrics.track('filter', { meta_label: f });
      fetchBusinesses();
    });
  });

  async function ensureBookingFormTokens(formEl, statusEl) {
    if (!formEl) return false;
    const csrfInput = formEl.querySelector('input[name="csrf_token"]');
    const tsInput = formEl.querySelector('input[name="form_ts"]');
    const nonceInput = formEl.querySelector('input[name="form_nonce"]');
    const sigInput = formEl.querySelector('input[name="form_sig"]');
    if (csrfInput && csrfInput.value && nonceInput && nonceInput.value && sigInput && sigInput.value) {
      return true;
    }
    try {
      const res = await fetch('/api/book-appointment.php?action=tokens', { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok || !data || data.status !== 'ok' || !data.tokens) {
        throw new Error((data && data.message) || 'Could not initialize booking security token.');
      }
      if (csrfInput) csrfInput.value = String(data.tokens.csrf_token || '');
      if (tsInput) tsInput.value = String(data.tokens.form_ts || '');
      if (nonceInput) nonceInput.value = String(data.tokens.form_nonce || '');
      if (sigInput) sigInput.value = String(data.tokens.form_sig || '');
      return true;
    } catch (err) {
      if (statusEl) {
        statusEl.style.display = 'block';
        statusEl.style.color = '#991B1B';
        statusEl.textContent = '⚠️ ' + ((err && err.message) || 'Could not prepare booking form. You can still contact the business directly.');
      }
      return false;
    }
  }

  document.addEventListener('submit', async (e) => {
    const bookingForm = e.target.closest('[data-booking-inquiry-form]');
    if (bookingForm) {
      e.preventDefault();
      const bizId = Number(bookingForm.getAttribute('data-booking-inquiry-form'));
      const statusEl = document.getElementById(`booking-drawer-status-${bizId}`);
      const submitBtn = bookingForm.querySelector('[data-testid="booking-submit-email-btn"]');

      const nameVal = (bookingForm.querySelector('[name="requester_name"]')?.value || '').trim();
      const emailVal = (bookingForm.querySelector('[name="requester_email"]')?.value || '').trim();
      const dateVal = (bookingForm.querySelector('[name="preferred_date"]')?.value || '').trim();
      const slotVal = (bookingForm.querySelector('[name="preferred_slot"]')?.value || '').trim();
      const topicVal = (bookingForm.querySelector('[name="topic"]')?.value || '').trim();
      const ageChecked = Boolean(bookingForm.querySelector('[name="age_attestation_18"]')?.checked);
      const privChecked = Boolean(bookingForm.querySelector('[name="privacy_acknowledged"]')?.checked);

      if (!nameVal || !emailVal || !dateVal || !slotVal || !topicVal) {
        if (statusEl) {
          statusEl.style.display = 'block';
          statusEl.style.color = '#991B1B';
          statusEl.textContent = '⚠️ Please fill in your name, email, preferred date, time window, and brief consultation topic.';
        }
        return;
      }
      if (!ageChecked || !privChecked) {
        if (statusEl) {
          statusEl.style.display = 'block';
          statusEl.style.color = '#991B1B';
          statusEl.textContent = '⚠️ Please confirm both the 18+ attestation and Privacy Notice consent checkboxes.';
        }
        return;
      }

      const tokenReady = await ensureBookingFormTokens(bookingForm, statusEl);
      if (!tokenReady) return;

      if (submitBtn) submitBtn.disabled = true;
      if (statusEl) {
        statusEl.style.display = 'block';
        statusEl.style.color = '#114B3E';
        statusEl.textContent = '⏳ Sending your appointment request...';
      }

      try {
        const fd = new FormData(bookingForm);
        const res = await fetch('/api/book-appointment.php', {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
        });
        const payload = await res.json();
        if (!res.ok || !payload || payload.status !== 'ok') {
          const nonceEl = bookingForm.querySelector('input[name="form_nonce"]');
          if (nonceEl) nonceEl.value = '';
          await ensureBookingFormTokens(bookingForm, null);
          throw new Error((payload && payload.message) || 'Could not send appointment request right now.');
        }

        if (statusEl) {
          statusEl.style.display = 'block';
          statusEl.style.color = '#065F46';
          statusEl.textContent = '✓ ' + (payload.message || 'Your appointment request has been sent!');
        }
        if (window.BBizMetrics && state.activeBusiness) {
          window.BBizMetrics.track('booking', { business_id: bizId, meta_label: state.activeBusiness.name });
        }
        bookingForm.reset();
        const nonceEl = bookingForm.querySelector('input[name="form_nonce"]');
        if (nonceEl) nonceEl.value = '';
      } catch (err) {
        if (statusEl) {
          statusEl.style.display = 'block';
          statusEl.style.color = '#991B1B';
          statusEl.textContent = '⚠️ ' + ((err && err.message) || 'Could not send appointment request.');
        }
      } finally {
        if (submitBtn) submitBtn.disabled = false;
      }
      return;
    }

    const originForm = e.target.closest('[data-origin-search-form]');
    if (originForm) {
      e.preventDefault();
      const bizId = Number(originForm.getAttribute('data-origin-search-form'));
      const input = originForm.querySelector('input[name="origin_query"]');
      if (input && input.value.trim() !== '') {
        geocodeAndSetCustomOrigin(bizId, input.value.trim());
      }
    }
  });

  document.addEventListener('click', (e) => {
    const carouselStepBtn = e.target.closest('[data-carousel-step]');
    if (carouselStepBtn && state.activeBusiness && Array.isArray(state.activeBusiness.photos)) {
      e.stopPropagation();
      const photos = state.activeBusiness.photos;
      const wrap = document.querySelector('.biz-photo-carousel');
      if (wrap && photos.length > 1) {
        const cur = Number(wrap.getAttribute('data-carousel-index') || 0);
        const step = Number(carouselStepBtn.getAttribute('data-carousel-step') || 1);
        const nextIdx = (cur + step + photos.length) % photos.length;
        wrap.setAttribute('data-carousel-index', String(nextIdx));
        const mainImg = document.getElementById('modal-carousel-main-img');
        if (mainImg) mainImg.src = photos[nextIdx];
        const counter = document.getElementById('modal-carousel-counter');
        if (counter) counter.textContent = `${nextIdx + 1} / ${photos.length}`;
        wrap.querySelectorAll('.carousel-thumb').forEach((th, i) => th.classList.toggle('active', i === nextIdx));
      }
      return;
    }

    const carouselGotoBtn = e.target.closest('[data-carousel-goto]');
    if (carouselGotoBtn && state.activeBusiness && Array.isArray(state.activeBusiness.photos)) {
      e.stopPropagation();
      const photos = state.activeBusiness.photos;
      const nextIdx = Number(carouselGotoBtn.getAttribute('data-carousel-goto') || 0);
      const wrap = document.querySelector('.biz-photo-carousel');
      if (wrap && photos[nextIdx]) {
        wrap.setAttribute('data-carousel-index', String(nextIdx));
        const mainImg = document.getElementById('modal-carousel-main-img');
        if (mainImg) mainImg.src = photos[nextIdx];
        const counter = document.getElementById('modal-carousel-counter');
        if (counter) counter.textContent = `${nextIdx + 1} / ${photos.length}`;
        wrap.querySelectorAll('.carousel-thumb').forEach((th, i) => th.classList.toggle('active', i === nextIdx));
      }
      return;
    }

    const modalMainImg = e.target.closest('#modal-carousel-main-img');
    if (modalMainImg && state.activeBusiness && Array.isArray(state.activeBusiness.photos) && state.activeBusiness.photos.length > 0) {
      e.stopPropagation();
      const wrap = document.querySelector('.biz-photo-carousel');
      const cur = Number(wrap ? wrap.getAttribute('data-carousel-index') || 0 : 0);
      openPhotoLightbox(state.activeBusiness.photos, cur, state.activeBusiness.name);
      return;
    }

    const refreshGpsBtn = e.target.closest('[data-refresh-gps]');
    if (refreshGpsBtn) {
      e.stopPropagation();
      const id = Number(refreshGpsBtn.getAttribute('data-refresh-gps'));
      requestDistanceAndDirections(id, true);
      return;
    }

    const clearRouteBtn = e.target.closest('[data-clear-route]');
    if (clearRouteBtn) {
      e.stopPropagation();
      state.activeRoute = null;
      state.focusedBusinessId = null;
      renderRouteDrawerAndModalBox();
      renderInteractiveMap();
      return;
    }

    const routeBtn = e.target.closest('[data-route-biz-id]');
    if (routeBtn) {
      e.stopPropagation();
      const id = Number(routeBtn.getAttribute('data-route-biz-id'));
      requestDistanceAndDirections(id);
      return;
    }

    const shortlistBtn = e.target.closest('[data-shortlist-id]');
    if (shortlistBtn) {
      e.stopPropagation();
      const id = Number(shortlistBtn.getAttribute('data-shortlist-id'));
      if (state.shortlistIds.has(id)) {
        state.shortlistIds.delete(id);
        state.shortlistedRecords.delete(id);
      } else {
        if (state.shortlistIds.size >= 5) {
          alert('You can shortlist up to 5 alumni vendors at a time.');
          return;
        }
        state.shortlistIds.add(id);
        const foundBiz = state.businesses.find(b => Number(b.id) === id);
        if (foundBiz) state.shortlistedRecords.set(id, foundBiz);
        trackClick(id, 'shortlist');
      }
      if (els.shortlistCount) {
        els.shortlistCount.textContent = String(state.shortlistIds.size);
      }
      document.querySelectorAll('.drawer-shortlist-count').forEach(el => {
        el.textContent = String(state.shortlistIds.size);
      });
      renderCards();
      return;
    }

    const editBizLink = e.target.closest('[data-edit-biz-link]');
    if (editBizLink) {
      e.stopPropagation();
      return;
    }

    const conciergeCard = e.target.closest('[data-concierge-biz-id]');
    if (conciergeCard) {
      e.preventDefault();
      e.stopPropagation();
      const cid = Number(conciergeCard.getAttribute('data-concierge-biz-id'));
      openBusinessByIdOrFetch(cid, { source: 'concierge' });
      return;
    }

    const cardOrPin = e.target.closest('[data-biz-id]');
    if (cardOrPin) {
      if (e.target.closest('a') || e.target.closest('button')) {
        return;
      }
      const id = Number(cardOrPin.getAttribute('data-biz-id'));
      openBusinessModal(id);
      return;
    }

    if (e.target.id === 'btn-close-modal' || e.target === els.modalBackdrop) {
      if (els.modalBackdrop) els.modalBackdrop.classList.remove('open');
      state.activeBusiness = null;
      if (!state.activeRoute) {
        state.focusedBusinessId = null;
        renderInteractiveMap();
      }
      return;
    }

    const openBookingBtn = e.target.closest('[data-open-booking-drawer]');
    if (openBookingBtn) {
      e.stopPropagation();
      const bizId = Number(openBookingBtn.getAttribute('data-open-booking-drawer'));
      const drawer = document.getElementById(`modal-booking-drawer-${bizId}`);
      if (drawer) {
        const willOpen = drawer.hidden;
        drawer.hidden = !willOpen;
        openBookingBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        if (willOpen) {
          const bForm = drawer.querySelector('[data-booking-inquiry-form]');
          const statusEl = document.getElementById(`booking-drawer-status-${bizId}`);
          if (bForm && !drawer.dataset.humanBound) {
            drawer.dataset.humanBound = '1';
            const markBookingHuman = () => {
              const jt = bForm.querySelector('input[name="js_interaction_token"]');
              if (jt && !jt.value) {
                jt.value = 'human_verified_' + Date.now();
              }
            };
            ['focusin', 'keydown', 'pointerdown', 'touchstart'].forEach(evName => {
              drawer.addEventListener(evName, markBookingHuman, { passive: true });
            });
          }
          ensureBookingFormTokens(bForm, statusEl);
          const firstField = drawer.querySelector('input[name="requester_name"]');
          if (firstField) firstField.focus();
        }
      }
      return;
    }

    const closeBookingBtn = e.target.closest('[data-close-booking-drawer]');
    if (closeBookingBtn) {
      e.stopPropagation();
      const bizId = Number(closeBookingBtn.getAttribute('data-close-booking-drawer'));
      const drawer = document.getElementById(`modal-booking-drawer-${bizId}`);
      const toggleBtn = els.modalContent ? els.modalContent.querySelector(`[data-open-booking-drawer="${bizId}"]`) : null;
      if (drawer) drawer.hidden = true;
      if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
      return;
    }

    const waBookingBtn = e.target.closest('[data-booking-whatsapp-btn]');
    if (waBookingBtn) {
      e.stopPropagation();
      const bizId = Number(waBookingBtn.getAttribute('data-booking-whatsapp-btn'));
      const waDigits = waBookingBtn.getAttribute('data-wa-digits') || '';
      const bForm = els.modalContent ? els.modalContent.querySelector(`[data-booking-inquiry-form="${bizId}"]`) : null;
      const statusEl = document.getElementById(`booking-drawer-status-${bizId}`);
      if (!bForm || !waDigits) return;

      const nameVal = (bForm.querySelector('[name="requester_name"]')?.value || '').trim();
      const dateVal = (bForm.querySelector('[name="preferred_date"]')?.value || '').trim();
      const slotVal = (bForm.querySelector('[name="preferred_slot"]')?.value || '').trim();
      const topicVal = (bForm.querySelector('[name="topic"]')?.value || '').trim();
      const ageChecked = Boolean(bForm.querySelector('[name="age_attestation_18"]')?.checked);
      const privChecked = Boolean(bForm.querySelector('[name="privacy_acknowledged"]')?.checked);

      if (!nameVal || !dateVal || !slotVal || !topicVal || !ageChecked || !privChecked) {
        if (statusEl) {
          statusEl.style.display = 'block';
          statusEl.style.color = '#991B1B';
          statusEl.textContent = '⚠️ Please enter your name, preferred date, time window, topic, and confirm both checkboxes before opening WhatsApp.';
        }
        return;
      }

      const bizName = (state.activeBusiness && state.activeBusiness.name) ? state.activeBusiness.name : 'your business';
      const msgLines = [
        `Hi ${bizName}, I'd like to request an appointment via Busherian Biasharas:`,
        `• Name: ${nameVal}`,
        `• Preferred Date: ${dateVal} (${slotVal})`,
        `• Topic: ${topicVal}`,
      ];
      trackClick(bizId, 'booking');
      if (window.BBizMetrics) window.BBizMetrics.track('booking', { business_id: bizId, meta_label: bizName });
      window.open(`https://wa.me/${waDigits}?text=${encodeURIComponent(msgLines.join('\n'))}`, '_blank', 'noopener,noreferrer');
      return;
    }

    const trackEl = e.target.closest('[data-track]');
    if (trackEl && state.activeBusiness) {
      const evtType = trackEl.getAttribute('data-track');
      trackClick(state.activeBusiness.id, evtType);
      if (evtType === 'booking' && window.BBizMetrics) {
        window.BBizMetrics.track('booking', { business_id: state.activeBusiness.id, meta_label: state.activeBusiness.name });
      }
    }
  });

  if (els.shortlistExportBtn) {
    els.shortlistExportBtn.addEventListener('click', exportB2BShortlist);
  }

  // Mobile View Toggle (List vs Map)
  const btnList = document.getElementById('btn-mobile-list');
  const btnMap = document.getElementById('btn-mobile-map');
  const paneResults = document.getElementById('pane-results');
  const paneMap = document.getElementById('pane-map');
  if (btnList && btnMap && paneResults && paneMap) {
    btnList.addEventListener('click', () => {
      paneResults.classList.remove('mobile-hidden');
      paneMap.classList.add('mobile-hidden');
      btnList.classList.add('btn-crimson');
      btnMap.classList.remove('btn-crimson');
    });
    btnMap.addEventListener('click', () => {
      paneMap.classList.remove('mobile-hidden');
      if (leafletMap) setTimeout(() => leafletMap.invalidateSize(), 80);
      paneResults.classList.add('mobile-hidden');
      btnMap.classList.add('btn-crimson');
      btnList.classList.remove('btn-crimson');
    });
  }

  // Map Visibility Toggle Checkbox (#397)
  function toggleMapVisibility(visible, opts = {}) {
    const paneMap = document.getElementById('pane-map');
    const chkSide = document.getElementById('chk-show-map');
    const chkBottom = document.getElementById('chk-show-map-bottom');
    const isVisible = Boolean(visible);

    if (chkSide && chkSide.checked !== isVisible) chkSide.checked = isVisible;
    if (chkBottom && chkBottom.checked !== isVisible) chkBottom.checked = isVisible;

    if (paneMap) {
      if (isVisible) {
        paneMap.style.display = 'block';
        paneMap.classList.remove('mobile-hidden');
        renderInteractiveMap();
        if (leafletMap) {
          setTimeout(() => leafletMap.invalidateSize(), 100);
        }
        if (opts && opts.scrollIntoView) {
          paneMap.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      } else {
        paneMap.style.display = 'none';
        paneMap.classList.add('mobile-hidden');
      }
    }
  }
  window.toggleMapVisibility = toggleMapVisibility;

  window.addEventListener('bbiz:consent-changed', () => {
    renderInteractiveMap();
  });

  // Progressive Web App (PWA): Install Prompt, Guide Modal, Offline Status & Service Worker (#287, #289, #290)
  const btnInstallApp = document.getElementById('btn-install-app');
  const btnInstallAppDrawer = document.getElementById('btn-install-app-drawer');
  const pwaInstallModal = document.getElementById('pwa-install-modal');
  const btnClosePwaModal = document.getElementById('btn-close-pwa-modal');
  const pwaGuideIos = document.getElementById('pwa-guide-ios');
  const pwaGuideOther = document.getElementById('pwa-guide-other');
  let deferredInstallPrompt = null;

  function isMobileContext() {
    try {
      if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) return true;
      if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) return true;
      if (/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent)) return true;
    } catch (_) {}
    return false;
  }

  function syncPwaInstallButtons(visible) {
    const isMobile = isMobileContext();
    if (btnInstallApp) btnInstallApp.hidden = !visible || !isMobile;
    if (btnInstallAppDrawer) btnInstallAppDrawer.hidden = !visible || !isMobile;
  }

  function isStandaloneApp() {
    try {
      if (window.navigator && window.navigator.standalone === true) return true;
      if (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) return true;
    } catch (_) {}
    return false;
  }

  function isAppleTouchDevice() {
    const ua = String((window.navigator && window.navigator.userAgent) || '');
    if (/iPad|iPhone|iPod/i.test(ua)) return true;
    return /Macintosh/i.test(ua) && Number((window.navigator && window.navigator.maxTouchPoints) || 0) > 1;
  }

  function openPwaInstallModal() {
    if (!pwaInstallModal) return;
    const onIos = isAppleTouchDevice();
    if (pwaGuideIos) pwaGuideIos.classList.toggle('recommended', onIos);
    if (pwaGuideOther) pwaGuideOther.classList.toggle('recommended', !onIos);
    pwaInstallModal.hidden = false;
    pwaInstallModal.classList.add('open');
  }

  function closePwaInstallModal() {
    if (!pwaInstallModal) return;
    pwaInstallModal.classList.remove('open');
    pwaInstallModal.hidden = true;
  }

  if (btnInstallApp || btnInstallAppDrawer) {
    if (!isStandaloneApp()) {
      syncPwaInstallButtons(true);
    }

    window.addEventListener('beforeinstallprompt', (ev) => {
      ev.preventDefault();
      deferredInstallPrompt = ev;
      if (!isStandaloneApp()) {
        syncPwaInstallButtons(true);
      }
    });

    window.addEventListener('appinstalled', () => {
      deferredInstallPrompt = null;
      syncPwaInstallButtons(false);
      closePwaInstallModal();
    });

    window.addEventListener('resize', () => {
      if (!isStandaloneApp()) {
        syncPwaInstallButtons(true);
      }
    });

    const handleInstallClick = async () => {
      if (deferredInstallPrompt && typeof deferredInstallPrompt.prompt === 'function') {
        const promptEvt = deferredInstallPrompt;
        deferredInstallPrompt = null;
        try {
          await promptEvt.prompt();
          const choice = promptEvt.userChoice ? await promptEvt.userChoice : null;
          if (choice && choice.outcome === 'accepted') {
            syncPwaInstallButtons(false);
          }
        } catch (_) {
          openPwaInstallModal();
        }
        return;
      }
      openPwaInstallModal();
    };

    if (btnInstallApp) {
      btnInstallApp.addEventListener('click', handleInstallClick);
    }
    if (btnInstallAppDrawer) {
      btnInstallAppDrawer.addEventListener('click', handleInstallClick);
    }
  }

  if (btnClosePwaModal) {
    btnClosePwaModal.addEventListener('click', closePwaInstallModal);
  }
  if (pwaInstallModal) {
    pwaInstallModal.addEventListener('click', (ev) => {
      if (ev.target === pwaInstallModal) {
        closePwaInstallModal();
      }
    });
  }
  document.addEventListener('keydown', (ev) => {
    const photoLightbox = document.getElementById('bb-photo-lightbox');
    if (photoLightbox && !photoLightbox.hidden) {
      if (ev.key === 'Escape') {
        ev.preventDefault();
        closePhotoLightbox();
      } else if (ev.key === 'ArrowLeft') {
        ev.preventDefault();
        stepPhotoLightbox(-1);
      } else if (ev.key === 'ArrowRight') {
        ev.preventDefault();
        stepPhotoLightbox(1);
      }
    }
    if (ev.key === 'Escape' && pwaInstallModal && !pwaInstallModal.hidden) {
      closePwaInstallModal();
    }
    if (ev.key === 'Escape' && charterModal && !charterModal.hidden) {
      closeCharterModal();
    }
  });

  // Community Charter Quick-View Modal (#298, #300)
  const btnOpenCharterModal = document.getElementById('btn-open-charter-modal');
  const charterModal = document.getElementById('community-charter-modal');
  const btnCloseCharterModal = document.getElementById('btn-close-charter-modal');

  function openCharterModal() {
    if (!charterModal) return;
    charterModal.hidden = false;
    charterModal.classList.add('open');
  }

  function closeCharterModal() {
    if (!charterModal) return;
    charterModal.classList.remove('open');
    charterModal.hidden = true;
  }

  if (btnOpenCharterModal && charterModal) {
    btnOpenCharterModal.addEventListener('click', (ev) => {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
      ev.preventDefault();
      openCharterModal();
    });
  }
  if (btnCloseCharterModal) {
    btnCloseCharterModal.addEventListener('click', closeCharterModal);
  }
  if (charterModal) {
    charterModal.addEventListener('click', (ev) => {
      if (ev.target === charterModal) {
        closeCharterModal();
      }
    });
  }

  // Chapter 2 Chunk 9 (#343, #344, #345, #346, #536): Biashara Concierge Modal & Interactions
  function getActiveConciergeNoticeVersion() {
    return (els.conciergeModal && els.conciergeModal.dataset && els.conciergeModal.dataset.noticeVersion)
      ? els.conciergeModal.dataset.noticeVersion
      : '2026-11-v4';
  }

  function openConciergeConsentModal() {
    if (!els.conciergeModal) return;
    const adultCheck = document.getElementById('concierge-adult-attestation');
    const procCheck = document.getElementById('concierge-processing-consent');
    const errBox = document.getElementById('concierge-consent-error');
    if (adultCheck) adultCheck.checked = false;
    if (procCheck) procCheck.checked = false;
    if (errBox) {
      errBox.textContent = '';
      errBox.style.display = 'none';
    }
    els.conciergeModal.hidden = false;
    els.conciergeModal.classList.add('open');
  }

  function closeConciergeConsentModal(preservePending) {
    if (preservePending !== true) {
      delete state._pendingStarterPrompt;
    }
    if (!els.conciergeModal) return;
    els.conciergeModal.classList.remove('open');
    els.conciergeModal.hidden = true;
  }

  function setConciergeMode(active) {
    state.isConciergeMode = active;
    if (els.conciergeToggleBtn) {
      if (active) {
        els.conciergeToggleBtn.classList.add('active');
        els.conciergeToggleBtn.setAttribute('aria-pressed', 'true');
      } else {
        els.conciergeToggleBtn.classList.remove('active');
        els.conciergeToggleBtn.setAttribute('aria-pressed', 'false');
      }
    }
    if (els.conciergePanel) {
      els.conciergePanel.hidden = !active;
    }
    if (els.searchInput) {
      els.searchInput.placeholder = active
        ? "Describe your business challenge or project (e.g. Planning a company launch, commercial build, corporate retreat)..."
        : "Search businesses, services, or Kiswahili terms (e.g., wakili, daktari, solar, coffee, Westlands)...";
    }

    if (active) {
      if (els.conciergePanelInput && els.searchInput) {
        els.conciergePanelInput.value = els.searchInput.value;
        setTimeout(() => els.conciergePanelInput.focus(), 60);
      }
      if (state.searchQuery && state.searchQuery.length >= 2) {
        if (!hasConciergeConsent()) {
          state._pendingStarterPrompt = state.searchQuery;
          openConciergeConsentModal();
        } else {
          runConciergeSearch(state.searchQuery);
        }
      } else {
        renderConciergeWelcome();
      }
    } else {
      if (els.conciergePanelInput) {
        els.conciergePanelInput.value = '';
      }
      fetchBusinesses();
    }
  }

  function hasConciergeConsent() {
    try {
      const raw = localStorage.getItem('bbiz_concierge_consent');
      if (!raw) return false;
      const parsed = JSON.parse(raw);
      const activeVersion = getActiveConciergeNoticeVersion();
      return !!(
        parsed &&
        typeof parsed === 'object' &&
        parsed.granted === true &&
        parsed.adult_attested === true &&
        parsed.notice_version === activeVersion &&
        typeof parsed.consented_at === 'string' &&
        parsed.consented_at.length >= 10
      );
    } catch (e) {
      return false;
    }
  }

  function getConciergeConsentPayload() {
    try {
      const raw = localStorage.getItem('bbiz_concierge_consent');
      if (!raw) {
        return { granted: false, adult_attested: false, notice_version: '' };
      }
      const parsed = JSON.parse(raw);
      const activeVersion = getActiveConciergeNoticeVersion();
      if (
        parsed &&
        typeof parsed === 'object' &&
        parsed.granted === true &&
        parsed.adult_attested === true &&
        parsed.notice_version === activeVersion
      ) {
        return {
          granted: true,
          adult_attested: true,
          notice_version: parsed.notice_version,
          consented_at: typeof parsed.consented_at === 'string' ? parsed.consented_at : ''
        };
      }
    } catch (e) {}
    return { granted: false, adult_attested: false, notice_version: '' };
  }

  if (els.conciergeToggleBtn) {
    els.conciergeToggleBtn.addEventListener('click', () => {
      if (!hasConciergeConsent() && !state.isConciergeMode) {
        openConciergeConsentModal();
        return;
      }
      setConciergeMode(!state.isConciergeMode);
    });
  }

  if (els.conciergeAcceptBtn) {
    els.conciergeAcceptBtn.addEventListener('click', () => {
      const adultCheck = document.getElementById('concierge-adult-attestation');
      const procCheck = document.getElementById('concierge-processing-consent');
      const errBox = document.getElementById('concierge-consent-error');
      const missingAdult = !adultCheck || !adultCheck.checked;
      const missingProc = !procCheck || !procCheck.checked;
      if (missingAdult || missingProc) {
        const msg = missingAdult && missingProc
          ? 'Please confirm both your 18+ adult attestation and your consent to temporary AI query processing.'
          : (missingAdult
            ? 'Please confirm that you are 18 years of age or older to use Biashara Advisor.'
            : 'Please tick the AI query processing consent box to use Biashara Advisor.');
        if (errBox) {
          errBox.textContent = msg;
          errBox.style.display = 'block';
        }
        return;
      }
      if (errBox) {
        errBox.textContent = '';
        errBox.style.display = 'none';
      }
      const record = {
        granted: true,
        adult_attested: true,
        notice_version: getActiveConciergeNoticeVersion(),
        consented_at: new Date().toISOString()
      };
      localStorage.setItem('bbiz_concierge_consent', JSON.stringify(record));
      closeConciergeConsentModal(true);
      setConciergeMode(true);
      if (state._pendingStarterPrompt) {
        const p = state._pendingStarterPrompt;
        delete state._pendingStarterPrompt;
        if (els.searchInput) {
          els.searchInput.value = p;
          state.searchQuery = p;
          if (els.searchClearBtn) els.searchClearBtn.style.display = 'inline-flex';
        }
        runConciergeSearch(p);
      } else if (els.searchInput) {
        els.searchInput.focus();
      }
    });
  }

  const resetConsentBtn = document.getElementById('btn-concierge-reset-consent');
  if (resetConsentBtn) {
    resetConsentBtn.addEventListener('click', () => {
      localStorage.removeItem('bbiz_concierge_consent');
      delete state._pendingStarterPrompt;
      if (els.searchInput) els.searchInput.value = '';
      state.searchQuery = '';
      if (els.searchClearBtn) els.searchClearBtn.style.display = 'none';
      setConciergeMode(false);
      alert('Your AI Advisor consent and preferences have been reset.');
    });
  }

  if (els.conciergeCancelBtn) {
    els.conciergeCancelBtn.addEventListener('click', () => closeConciergeConsentModal(false));
  }
  if (els.conciergeCloseBtn) {
    els.conciergeCloseBtn.addEventListener('click', () => closeConciergeConsentModal(false));
  }
  if (els.conciergeModal) {
    els.conciergeModal.addEventListener('click', (ev) => {
      if (ev.target === els.conciergeModal) {
        closeConciergeConsentModal(false);
      }
    });
  }

  if (els.conciergeExitBtn) {
    els.conciergeExitBtn.addEventListener('click', () => {
      if (els.searchInput) {
        els.searchInput.value = '';
      }
      if (els.conciergePanelInput) {
        els.conciergePanelInput.value = '';
      }
      const welcomeInput = document.getElementById('concierge-welcome-input');
      if (welcomeInput) {
        welcomeInput.value = '';
      }
      state.searchQuery = '';
      if (els.searchClearBtn) {
        els.searchClearBtn.style.display = 'none';
      }
      setConciergeMode(false);
    });
  }

  if (els.conciergePanelSubmit && els.conciergePanelInput) {
    const handlePanelSubmit = () => {
      const q = (els.conciergePanelInput.value || '').trim();
      if (!q) return;
      if (!hasConciergeConsent()) {
        state._pendingStarterPrompt = q;
        openConciergeConsentModal();
        return;
      }
      if (els.searchInput) {
        els.searchInput.value = q;
        if (els.searchClearBtn) els.searchClearBtn.style.display = 'inline-flex';
      }
      state.searchQuery = q;
      runConciergeSearch(q);
    };

    els.conciergePanelSubmit.addEventListener('click', handlePanelSubmit);
    els.conciergePanelInput.addEventListener('keydown', (ev) => {
      if (ev.key === 'Enter') {
        ev.preventDefault();
        handlePanelSubmit();
      }
    });
    els.conciergePanelInput.addEventListener('input', (ev) => {
      const v = ev.target.value;
      if (els.searchInput) {
        els.searchInput.value = v;
        if (els.searchClearBtn) els.searchClearBtn.style.display = v.length > 0 ? 'inline-flex' : 'none';
      }
      const welcomeInput = document.getElementById('concierge-welcome-input');
      if (welcomeInput) welcomeInput.value = v;
      state.searchQuery = v.trim();
    });
  }

  document.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape' && els.conciergeModal && !els.conciergeModal.hidden) {
      closeConciergeConsentModal();
    }
  });

  document.addEventListener('click', (e) => {
    const starterChip = e.target.closest('.starter-prompt-chip');
    if (starterChip) {
      const p = starterChip.getAttribute('data-prompt');
      if (p) {
        if (!hasConciergeConsent()) {
          state._pendingStarterPrompt = p;
          openConciergeConsentModal();
          return;
        }
        if (!state.isConciergeMode) {
          setConciergeMode(true);
        }
        if (els.searchInput) {
          els.searchInput.value = p;
          state.searchQuery = p;
          if (els.searchClearBtn) els.searchClearBtn.style.display = 'inline-flex';
        }
        runConciergeSearch(p);
      }
      return;
    }

    const followupChip = e.target.closest('[data-followup]');
    if (followupChip) {
      const f = followupChip.getAttribute('data-followup');
      if (f) {
        if (els.searchInput) {
          els.searchInput.value = f;
          state.searchQuery = f;
          if (els.searchClearBtn) els.searchClearBtn.style.display = 'inline-flex';
        }
        runConciergeSearch(f);
      }
      return;
    }
  });

  window.addEventListener('offline', () => setOfflineBannerVisible(true));
  window.addEventListener('online', () => {
    setOfflineBannerVisible(false);
    fetchBusinesses({ resetPage: false });
  });
  if (!navigator.onLine) {
    setOfflineBannerVisible(true);
  }

  function registerPwaServiceWorker() {
    if (!('serviceWorker' in navigator)) return;
    const swBase = (typeof window.BBIZ_BASE_PATH === 'string' && window.BBIZ_BASE_PATH)
      ? window.BBIZ_BASE_PATH.replace(/\/$/, '')
      : '';
    if (!swBase && window.location.pathname.startsWith('/admin/')) {
      return;
    }
    navigator.serviceWorker.register((swBase || '') + '/sw.js', { scope: (swBase || '') + '/' }).catch(() => {});
  }

  if (document.readyState === 'complete') {
    registerPwaServiceWorker();
  } else {
    window.addEventListener('load', registerPwaServiceWorker, { once: true });
  }

  // Initial Render + PWA Shortcut Query Deep-Links (?filter=bookable|has_perk|b2b_ready|open_now|AHS|AGHS, ?q=...)
  renderCards();
  renderInteractiveMap();

  try {
    const initParams = new URLSearchParams(window.location.search);
    const initQ = (initParams.get('q') || '').trim();
    const initFilter = (initParams.get('filter') || '').trim();
    let needsInitialFetch = false;

    if (initQ && els.searchInput) {
      els.searchInput.value = initQ;
      state.searchQuery = initQ;
      if (els.searchClearBtn) els.searchClearBtn.style.display = 'inline-flex';
      needsInitialFetch = true;
    }

    if (initFilter && ['open_now', 'has_perk', 'b2b_ready', 'bookable', 'AHS', 'AGHS'].includes(initFilter)) {
      document.querySelectorAll('[data-quick-filter="all"]').forEach(b => b.classList.remove('active'));
      if (initFilter === 'open_now') state.openNow = true;
      if (initFilter === 'has_perk') state.hasPerk = true;
      if (initFilter === 'b2b_ready') state.b2bReady = true;
      if (initFilter === 'bookable') state.bookable = true;
      if (initFilter === 'AHS' || initFilter === 'AGHS') state.selectedSchool = initFilter;
      document.querySelectorAll(`[data-quick-filter="${initFilter}"]`).forEach(p => p.classList.add('active'));
      needsInitialFetch = true;
    }

    if (window.location.hash === '#search-q' && els.searchInput) {
      els.searchInput.focus();
    }

    const initSort = (initParams.get('sort') || '').trim().toLowerCase();
    const allowedInitSorts = ['most_referenced', 'trending', 'newest', 'nearest', 'az', 'directory_number'];
    if (initSort && allowedInitSorts.includes(initSort)) {
      state.explicitSort = initSort;
      state.activeSort = initSort;
      syncSortSelect();
      if (initSort !== (initialPagination && initialPagination.sort)) {
        needsInitialFetch = true;
      }
    }

    const initFounder = (initParams.get('founder') || '').trim();
    if (initFounder) {
      state.selectedFounder = initFounder;
      syncFounderControls(initFounder);
      toggleFounderCollapse(true);
      needsInitialFetch = true;
    }

    const initCountry = (initParams.get('country') || '').trim();
    const initCity = (initParams.get('city_county') || initParams.get('city') || '').trim();
    if (initCountry && els.countrySelect) {
      state.selectedCountry = initCountry;
      els.countrySelect.value = initCountry;
      els.countrySelect.classList.add('active-filter');
      populateCitiesDropdown(initCountry);
      if (initCity && els.citySelect) {
        state.selectedCity = initCity;
        els.citySelect.value = initCity;
        els.citySelect.classList.add('active-filter');
      }
      needsInitialFetch = true;
    } else if (initCity && els.citySelect) {
      state.selectedCity = initCity;
      els.citySelect.value = initCity;
      els.citySelect.classList.add('active-filter');
      needsInitialFetch = true;
    }

    if (initParams.get('map') === '1' || initParams.get('show_map') === '1') {
      toggleMapVisibility(true);
    }

    initPhotoGalleryNav();
    initMobileMinimalFilters();

    const initMode = (initParams.get('mode') || '').trim().toLowerCase();
    const initAdvisor = initParams.get('advisor');
    if (initMode === 'concierge' || initAdvisor === '1') {
      if (hasConciergeConsent()) {
        setConciergeMode(true);
        needsInitialFetch = false;
      } else {
        openConciergeConsentModal();
      }
    } else if (needsInitialFetch) {
      fetchBusinesses();
    }

    const initBizSlug = window.REQUESTED_BIZ_SLUG || (initParams.get('biz') && !/^\d+$/.test(initParams.get('biz')) ? initParams.get('biz') : null);
    if (initBizSlug) {
      openBizDetail(initBizSlug);
    } else if (window.location.pathname.startsWith('/biz/')) {
      const pathSlug = window.location.pathname.replace('/biz/', '').replace(/\/$/, '');
      if (pathSlug) openBizDetail(pathSlug);
    } else {
      const initBizId = Number(initParams.get('biz') || initParams.get('open_biz') || 0);
      const initRef = (initParams.get('ref') || '').trim().toLowerCase();
      if (Number.isFinite(initBizId) && initBizId > 0) {
        const openSrc = initRef === 'concierge' ? 'concierge' : 'direct';
        openBusinessByIdOrFetch(initBizId, { source: openSrc });
        if (openSrc === 'concierge' && !lastHumanInteractionToken) {
          const creditDeferredConciergeRef = () => {
            refreshHumanInteractionToken();
            recordCheckout(initBizId, 'concierge_ref');
            ['pointerdown', 'keydown', 'touchstart'].forEach(ev => {
              document.removeEventListener(ev, creditDeferredConciergeRef);
            });
          };
          ['pointerdown', 'keydown', 'touchstart'].forEach(ev => {
            document.addEventListener(ev, creditDeferredConciergeRef, { passive: true });
          });
        }
      }
    }
  } catch (_) {}
})();
