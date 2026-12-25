import { get, post, put, delete as deleteRequest, ApiError } from './js/api.js';
import {
  clearReturnRoute,
  getReturnRoute,
  getUser,
  isAdmin,
  isLoggedIn,
  login,
  logout,
  rememberReturnRoute
} from './js/auth.js';
import { initializeAdminView } from './js/admin.js';
import { getFavoriteCount, hasFavorite, loadFavorites, toggleFavorite, clearFavorites } from './js/favorites.js';
import { loadDashboardData } from './js/dashboard.js';

const app = document.getElementById('app');
const notice = document.getElementById('appNotice');
const viewCache = new Map();
const PLACEHOLDER_IMAGE = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 800 500%22%3E%3Crect width=%22800%22 height=%22500%22 fill=%22%23e9e2d8%22/%3E%3Cpath d=%22M0 390 220 190l130 120 110-90 340 270H0Z%22 fill=%22%23c6ad8c%22/%3E%3Ccircle cx=%22600%22 cy=%22120%22 r=%2248%22 fill=%22%23d9a441%22/%3E%3C/svg%3E';
const WEATHER_CACHE_TTL_MS = 3 * 60 * 1000;

let activeEventTimer;
let activePlaceCategoryId = 'all';
let categories = [];
let categoryPromise;
let places = [];
let events = [];
let reviewRecords = [];
let modalReviewRecords = [];
let dashboardReviewRecords = [];
let pendingReviewDeletion = null;
let unauthorizedRedirectStarted = false;
let placeListRequestVersion = 0;
const weatherCache = new Map();

function showNotice(message, type = 'warning') {
  notice.className = `alert alert-${type} app-notice`;
  notice.textContent = message;
  notice.hidden = false;
  window.clearTimeout(showNotice.timeout);
  showNotice.timeout = window.setTimeout(() => { notice.hidden = true; }, 6000);
}

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  })[character]);
}

function slugify(value) {
  return String(value).normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
}

function stars(rating) {
  const value = Number(rating);
  if (rating === null || rating === undefined || !Number.isFinite(value)) {
    return '<span class="stars" aria-label="No ratings">☆☆☆☆☆</span>';
  }
  const rounded = Math.max(0, Math.min(5, Math.round(value)));
  return `<span class="stars" aria-label="${value.toFixed(1)} out of 5 stars">${'★'.repeat(rounded)}${'☆'.repeat(5 - rounded)}</span>`;
}

function safeImageUrl(value, fallback) {
  if (typeof value !== 'string' || value.length === 0) return fallback;
  try {
    const url = new URL(value, window.location.href);
    return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : fallback;
  } catch {
    return fallback;
  }
}

function safeExternalUrl(value) {
  if (typeof value !== 'string' || value.trim() === '') return '';
  try {
    const url = new URL(value);
    return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : '';
  } catch {
    return '';
  }
}

function mapPlace(record) {
  const rating = record.average_rating === null || record.average_rating === undefined
    ? null
    : Number(record.average_rating);
  return {
    id: String(record.id),
    categoryId: String(record.category_id ?? ''),
    name: String(record.name || ''),
    category: String(record.category_name || ''),
    address: String(record.address || ''),
    description: String(record.description || ''),
    latitude: record.latitude,
    longitude: record.longitude,
    phone: String(record.phone || ''),
    website: safeExternalUrl(record.website),
    image: safeImageUrl(record.image_url, PLACEHOLDER_IMAGE),
    rating: Number.isFinite(rating) ? rating : null,
    reviewCount: Number(record.review_count) || 0,
    hours: String(record.opening_hours || '')
  };
}

function mapEvent(record) {
  const date = String(record.event_date || '');
  const time = String(record.start_time || '');
  const timeValue = time || '00:00:00';
  const startsAt = new Date(`${date}T${timeValue}`);
  const endTime = String(record.end_time || '');
  const endsAt = endTime ? new Date(`${date}T${endTime}`) : null;
  return {
    id: String(record.id),
    title: String(record.title || ''),
    location: String(record.place_name || ''),
    address: String(record.place_address || ''),
    description: String(record.description || ''),
    image: safeImageUrl(record.image_url, PLACEHOLDER_IMAGE),
    startsAt,
    endsAt,
    hasStartTime: Boolean(time)
  };
}

function routeFromHash() {
  const parts = window.location.hash.replace(/^#\/?/, '').split('/');
  return { route: parts[0] || 'home', category: parts[1] || '' };
}

async function navigate() {
  window.clearInterval(activeEventTimer);
  await hideBootstrapModal(document.getElementById('detailsModal'));
  await hideBootstrapModal(document.getElementById('deleteReviewModal'));
  await hideBootstrapModal(document.getElementById('adminEntityModal'));
  await hideBootstrapModal(document.getElementById('adminDeleteModal'));
  const { route, category } = routeFromHash();
  const requestedView = route === 'category' ? 'places' : route;
  const validViews = ['home', 'places', 'events', 'reviews', 'favorites', 'login', 'register', 'dashboard', 'admin'];
  const selectedView = validViews.includes(requestedView)
    ? requestedView
    : 'home';

  if (['favorites', 'dashboard'].includes(selectedView) && !isLoggedIn()) {
    rememberReturnRoute(window.location.hash || `#${selectedView}`);
    showNotice('Please log in to view this page.', 'warning');
    window.location.hash = '#login';
    return;
  }
  if (selectedView === 'admin' && !isLoggedIn()) {
    rememberReturnRoute(window.location.hash || '#admin');
    showNotice('Please log in to view the admin panel.', 'warning');
    window.location.hash = '#login';
    return;
  }
  if (selectedView === 'admin' && !isAdmin()) {
    showNotice("You don't have permission to view this page.", 'warning');
    window.location.hash = '#home';
    return;
  }

  updateNavigation(selectedView);
  app.setAttribute('aria-busy', 'true');
  app.innerHTML = '<div class="container py-5 text-center" role="status">Loading Sarajevo…</div>';

  try {
    let template = viewCache.get(selectedView);
    if (!template) {
      const response = await fetch(`views/${selectedView}.html`);
      if (!response.ok) throw new Error('This view could not be loaded. Please try again.');
      template = await response.text();
      viewCache.set(selectedView, template);
    }
    app.innerHTML = template;
    const titles = {
      home: 'Discover Sarajevo',
      login: 'Login',
      register: 'Register',
      dashboard: 'My Dashboard',
      admin: 'Admin'
    };
    document.title = `${titles[selectedView] || selectedView.charAt(0).toUpperCase() + selectedView.slice(1)} | Sarajevo2B`;
    if (selectedView === 'home') await renderHome();
    if (selectedView === 'places') await renderPlaces(category);
    if (selectedView === 'events') await renderEvents();
    if (selectedView === 'reviews') await renderReviews();
    if (selectedView === 'favorites') await renderFavorites();
    if (selectedView === 'login') renderLogin();
    if (selectedView === 'register') renderRegister();
    if (selectedView === 'dashboard') await renderDashboard();
    if (selectedView === 'admin') await renderAdmin();
    app.setAttribute('aria-busy', 'false');
    updateNavigation(selectedView);
    closeMobileNavigation();
  } catch (error) {
    if (selectedView === 'admin' && error instanceof ApiError && error.status === 403) {
      showNotice("You don't have permission to view this page.", 'warning');
      app.innerHTML = '<div class="container py-5 text-center" role="status">Returning home…</div>';
      app.setAttribute('aria-busy', 'false');
      window.location.hash = '#home';
      return;
    }
    const message = error instanceof ApiError
      ? error.message
      : 'This view could not be loaded. Please try again.';
    app.innerHTML = `<section class="container py-5"><div class="alert alert-danger" role="alert"><h1 class="h4">This view could not be loaded</h1><p class="mb-3">${escapeHtml(message)}</p><button class="btn btn-dark-brown" type="button" data-action="retry">Try again</button></div></section>`;
    app.setAttribute('aria-busy', 'false');
  }
}

function updateNavigation(route) {
  document.querySelectorAll('.navbar-nav [data-route]').forEach((link) => {
    const active = link.dataset.route === route;
    link.classList.toggle('active', active);
    if (active) link.setAttribute('aria-current', 'page');
    else link.removeAttribute('aria-current');
  });
  const loginItem = document.getElementById('guestLoginNavItem');
  const registerItem = document.getElementById('guestRegisterNavItem');
  const favoritesItem = document.getElementById('favoritesNavItem');
  const userItem = document.getElementById('navbarUserItem');
  const dashboardItem = document.getElementById('dashboardNavItem');
  const adminItem = document.getElementById('adminNavItem');
  const logoutItem = document.getElementById('logoutNavItem');
  if (loginItem && registerItem && favoritesItem && userItem && dashboardItem && adminItem && logoutItem) {
    const loggedIn = isLoggedIn();
    const admin = isAdmin();
    const user = getUser();
    loginItem.hidden = loggedIn;
    registerItem.hidden = loggedIn;
    favoritesItem.hidden = !loggedIn;
    const footerFavoritesLink = document.getElementById('favoritesFooterLink');
    footerFavoritesLink.hidden = !loggedIn;
    footerFavoritesLink.classList.toggle('d-none', !loggedIn);
    userItem.hidden = !loggedIn;
    dashboardItem.hidden = !loggedIn;
    adminItem.hidden = !admin;
    logoutItem.hidden = !loggedIn;
    if (user) {
      document.getElementById('navbarUserName').textContent = user.name;
      logoutItem.querySelector('button').setAttribute('aria-label', `Log out ${user.name}`);
    }
  }
  updateFavoriteCount();
}

function updateFavoriteCount() {
  const count = document.getElementById('favoriteCount');
  if (count) count.textContent = String(getFavoriteCount());
}

function updateFavoriteButtons() {
  document.querySelectorAll('[data-action="favorite"]').forEach((button) => {
    const placeId = button.dataset.place;
    const favorite = hasFavorite(placeId);
    const name = button.dataset.placeName || (getPlace(placeId) || {}).name || 'place';
    button.classList.toggle('is-favorite', favorite);
    button.setAttribute('aria-pressed', String(favorite));
    button.setAttribute('aria-label', `${favorite ? 'Remove' : 'Add'} ${name} ${favorite ? 'from' : 'to'} favorites`);
    button.textContent = button.classList.contains('favorite-detail-button')
      ? `${favorite ? '♥ Saved to favorites' : '♡ Add to favorites'}`
      : (favorite ? '♥' : '♡');
  });
}

async function handleFavoriteClick(button, placeId) {
  if (!isLoggedIn()) {
    rememberReturnRoute(window.location.hash || '#home');
    showNotice('Please log in to save places to your favorites.', 'warning');
    window.location.hash = '#login';
    return;
  }
  button.disabled = true;
  try {
    const added = await toggleFavorite(placeId);
    showNotice(added ? 'Added to your favorites.' : 'Removed from your favorites.', 'success');
  } catch (error) {
    if (!(error instanceof ApiError && (error.status === 401 || error.status === 403))) {
      showNotice(error.message || 'Favorites could not be updated.', 'danger');
    }
  } finally {
    if (button.isConnected) button.disabled = false;
  }
}

function closeMobileNavigation() {
  const menu = document.getElementById('mainNavigation');
  if (menu.classList.contains('show')) bootstrap.Collapse.getOrCreateInstance(menu).hide();
}

function hideBootstrapModal(modal) {
  if (!modal || !modal.classList.contains('show')) return Promise.resolve();

  const instance = bootstrap.Modal.getOrCreateInstance(modal);
  return new Promise((resolve) => {
    let settled = false;
    const finish = () => {
      if (settled) return;
      settled = true;
      modal.removeEventListener('shown.bs.modal', hideAfterShown);
      modal.removeEventListener('hidden.bs.modal', finish);
      resolve();
    };
    const hideAfterShown = () => {
      if (modal.classList.contains('show')) instance.hide();
    };

    modal.addEventListener('shown.bs.modal', hideAfterShown, { once: true });
    modal.addEventListener('hidden.bs.modal', finish, { once: true });
    instance.hide();
    if (!modal.classList.contains('show')) finish();
  });
}

function renderListState(containerId, message, state = 'loading') {
  const container = document.getElementById(containerId);
  if (!container) return;
  const isError = state === 'error';
  const isEmpty = state === 'empty';
  const content = isError
    ? `<div class="alert alert-danger mb-0" role="alert">${escapeHtml(message)} <button class="btn btn-sm btn-outline-danger ms-2" type="button" data-action="retry">Try again</button></div>`
    : isEmpty
      ? `<div class="empty-state"><span aria-hidden="true">⌕</span><h2>${escapeHtml(message)}</h2></div>`
      : `<p class="text-secondary text-center py-4 mb-0" role="status">${escapeHtml(message)}</p>`;
  container.innerHTML = `<div class="col-12">${content}</div>`;
}

function placeCard(place, { showNewBadge = false, reviewCard = false } = {}) {
  const isFavorite = hasFavorite(place.id);
  const ratingText = place.rating === null
    ? 'No reviews yet'
    : `${place.rating.toFixed(1)} · ${place.reviewCount} ${place.reviewCount === 1 ? 'review' : 'reviews'}`;
  const favoriteButton = `<button class="favorite-button ${isFavorite ? 'is-favorite' : ''}" type="button" data-action="favorite" data-place="${escapeHtml(place.id)}" data-place-name="${escapeHtml(place.name)}" aria-pressed="${isFavorite}" aria-label="${isFavorite ? 'Remove' : 'Add'} ${escapeHtml(place.name)} ${isFavorite ? 'from' : 'to'} favorites">${isFavorite ? '♥' : '♡'}</button>`;
  const adminActions = isAdmin()
    ? `<div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-sm btn-outline-dark" type="button" data-admin-edit="places" data-admin-id="${escapeHtml(place.id)}">Edit place</button><button class="btn btn-sm btn-outline-danger" type="button" data-admin-delete="places" data-admin-id="${escapeHtml(place.id)}" data-admin-label="${escapeHtml(place.name)}">Delete place</button></div>`
    : '';
  return `<article class="col-sm-6 col-xl-4">
    <div class="place-card h-100">
      <div class="place-image-wrap">
        <img class="place-image" src="${escapeHtml(place.image)}" alt="${escapeHtml(`${place.name} at ${place.address || 'Sarajevo'}`)}" loading="lazy" />
        ${showNewBadge ? '<span class="new-badge">NEW</span>' : ''}
        ${favoriteButton}
      </div>
      <div class="place-card-body">
        <div class="d-flex justify-content-between align-items-center gap-2"><span class="category-label">${escapeHtml(place.category)}</span>${stars(place.rating)}</div>
        <h3>${escapeHtml(place.name)}</h3>
        <p class="place-description">${escapeHtml(place.description)}</p>
        <p class="place-address"><span aria-hidden="true">⌖</span> ${escapeHtml(place.address)}</p>
        ${reviewCard ? `<p class="review-total">${place.reviewCount} ${place.reviewCount === 1 ? 'community review' : 'community reviews'}</p>` : ''}
        <div class="card-actions">
          <button class="btn btn-dark-brown" type="button" data-action="${reviewCard ? 'reviews' : 'details'}" data-place="${escapeHtml(place.id)}">${reviewCard ? 'View Reviews' : 'View Details'}</button>
          <span class="rating-text">${escapeHtml(ratingText)}${place.rating === null ? '' : ' <span class="visually-hidden">out of 5</span>'}</span>
        </div>
        ${adminActions}
      </div>
    </div>
  </article>`;
}

function categoryCard(category) {
  const description = String(category.description || '');
  const destination = `#category/${encodeURIComponent(category.id)}`;
  return `<div class="col-6 col-lg-3">
    <a class="category-card" href="${escapeHtml(destination)}">
      <span class="category-card-copy"><strong>${escapeHtml(category.name)}</strong>${description ? `<small>${escapeHtml(description)}</small>` : ''}</span>
      <span class="category-arrow" aria-hidden="true">↗</span>
    </a>
    ${isAdmin() ? `<div class="d-flex flex-wrap gap-2 mt-2"><button class="btn btn-sm btn-outline-dark" type="button" data-admin-edit="categories" data-admin-id="${escapeHtml(category.id)}">Edit</button><button class="btn btn-sm btn-outline-danger" type="button" data-admin-delete="categories" data-admin-id="${escapeHtml(category.id)}" data-admin-label="${escapeHtml(category.name)}">Delete</button></div>` : ''}
  </div>`;
}

function categoryNavigationError(error) {
  const message = error && error.message ? error.message : 'Categories could not be loaded.';
  document.getElementById('categoryNavigation').innerHTML = `<li><span class="dropdown-item-text text-danger" role="alert">${escapeHtml(message)}</span></li><li><button class="dropdown-item" type="button" data-action="retry-categories">Try again</button></li>`;
  document.getElementById('footerCategoryLinks').innerHTML = `<span class="text-warning" role="alert">${escapeHtml(message)}</span>`;
}

function renderCategoryNavigation(categoryList) {
  const categoryLinks = categoryList.length
    ? categoryList.map((category) => `<li><a class="dropdown-item" href="#category/${encodeURIComponent(category.id)}">${escapeHtml(category.name)}</a></li>`).join('')
    : '<li><span class="dropdown-item-text text-secondary">No categories available.</span></li>';
  document.getElementById('categoryNavigation').innerHTML = `${categoryLinks}<li><hr class="dropdown-divider" /></li><li><a class="dropdown-item" href="#events">Events</a></li>`;
  document.getElementById('footerCategoryLinks').innerHTML = categoryList.length
    ? categoryList.map((category) => `<a href="#category/${encodeURIComponent(category.id)}">${escapeHtml(category.name)}</a>`).join('')
    : '<span class="text-secondary">No categories available.</span>';
}

function loadCategories() {
  if (!categoryPromise) {
    categoryPromise = get('/categories')
      .then((records) => {
        if (!Array.isArray(records)) throw new ApiError('The server returned an unexpected categories response.');
        categories = records.map((record) => ({
          id: String(record.id),
          name: String(record.name || ''),
          description: String(record.description || '')
        }));
        renderCategoryNavigation(categories);
        return categories;
      })
      .catch((error) => {
        categoryPromise = undefined;
        categories = [];
        categoryNavigationError();
        throw error;
      });
  }
  return categoryPromise;
}

async function requestPlaces(filters = {}) {
  const query = new URLSearchParams();
  if (filters.categoryId && filters.categoryId !== 'all') query.set('category_id', filters.categoryId);
  if (filters.search) query.set('search', filters.search);
  const queryString = query.toString();
  const records = await get(`/places${queryString ? `?${queryString}` : ''}`);
  if (!Array.isArray(records)) throw new ApiError('The server returned an unexpected places response.');
  return records.map(mapPlace);
}

async function loadPlaces() {
  places = await requestPlaces();
  return places;
}

async function renderHome() {
  ['popularPlaces', 'newPlaces', 'categoryCards'].forEach((id) => renderListState(id, 'Loading…'));
  void loadWeather();

  const placeGridIds = ['popularPlaces', 'newPlaces'];
  const placesTask = loadPlaces()
    .then((placeList) => {
      if (!document.getElementById('popularPlaces').isConnected) return;
      const popular = [...placeList]
        .sort((first, second) => (second.rating ?? -1) - (first.rating ?? -1))
        .slice(0, 6);
      if (popular.length) {
        document.getElementById('popularPlaces').innerHTML = popular.map((place) => placeCard(place)).join('');
      } else {
        renderListState('popularPlaces', 'No places are available yet.', 'empty');
      }

      const recent = [...placeList]
        .sort((first, second) => Number(second.id) - Number(first.id))
        .slice(0, 4);
      if (recent.length) {
        document.getElementById('newPlaces').innerHTML = recent.map((place) => placeCard(place, { showNewBadge: true })).join('');
      } else {
        renderListState('newPlaces', 'No recently added places yet.', 'empty');
      }
    })
    .catch((error) => {
      placeGridIds.forEach((id) => renderListState(id, error.message || 'Places could not be loaded.', 'error'));
    });

  const categoriesTask = loadCategories()
    .then((categoryList) => {
      const categoryGrid = document.getElementById('categoryCards');
      if (!categoryGrid || !categoryGrid.isConnected) return;
      categoryGrid.innerHTML = categoryList.length
        ? categoryList.map(categoryCard).join('')
        : '<div class="col-12"><div class="empty-state"><h2>No categories available</h2></div></div>';
    })
    .catch((error) => {
      renderListState('categoryCards', error.message || 'Categories could not be loaded.', 'error');
    });

  await Promise.all([placesTask, categoriesTask]);
}

async function loadWeather() {
  const location = document.getElementById('weatherLocation');
  if (!location) return;
  const status = document.getElementById('weatherStatus');
  status.textContent = 'Loading weather…';

  try {
    const weather = await getCachedWeather('sarajevo', '/external/weather');
    location.textContent = String(weather.location || 'Sarajevo');
    populateWeatherDetails('weather', weather);
    status.hidden = true;
  } catch {
    status.textContent = 'Weather is currently unavailable.';
  }
}

async function getCachedWeather(key, path) {
  const cached = weatherCache.get(key);
  if (cached && cached.expiresAt > Date.now()) return cached.data;

  const weather = await get(path);
  if (!weather || typeof weather !== 'object') throw new ApiError('Weather data is unavailable.');
  weatherCache.set(key, { data: weather, expiresAt: Date.now() + WEATHER_CACHE_TTL_MS });
  return weather;
}

function populateWeatherDetails(prefix, weather) {
  const details = document.getElementById(`${prefix}Details`);
  const icon = document.getElementById(`${prefix}Icon`);
  document.getElementById(`${prefix}Temperature`).textContent = formatWeatherValue(weather.temperature, '°C');
  document.getElementById(`${prefix}FeelsLike`).textContent = formatWeatherValue(weather.feels_like, '°C');
  document.getElementById(`${prefix}Description`).textContent = String(weather.description || 'Conditions unavailable');
  document.getElementById(`${prefix}Humidity`).textContent = formatWeatherValue(weather.humidity, '%');
  document.getElementById(`${prefix}Wind`).textContent = formatWeatherValue(weather.wind_speed ?? weather.wind, 'm/s');
  if (typeof weather.icon === 'string' && /^[0-9]{2}[dn]$/.test(weather.icon)) {
    icon.src = `https://openweathermap.org/img/wn/${weather.icon}@2x.png`;
    icon.alt = String(weather.description || 'Weather');
    icon.hidden = false;
  } else {
    icon.hidden = true;
  }
  details.hidden = false;
}

async function loadPlaceWeather(placeId) {
  const section = document.getElementById('placeWeather');
  if (!section || section.dataset.placeId !== String(placeId)) return;
  const status = document.getElementById('placeWeatherStatus');
  try {
    const weather = await getCachedWeather(
      `place:${placeId}`,
      `/external/weather?place_id=${encodeURIComponent(placeId)}`
    );
    if (!section.isConnected || section.dataset.placeId !== String(placeId)) return;
    document.getElementById('placeWeatherLocation').textContent = String(weather.location || 'Nearby');
    populateWeatherDetails('placeWeather', weather);
    status.hidden = true;
  } catch {
    if (section.isConnected && section.dataset.placeId === String(placeId)) {
      status.textContent = 'Weather is currently unavailable.';
    }
  }
}

function formatWeatherValue(value, unit) {
  if (value === null || value === undefined || value === '') return '—';
  const number = Number(value);
  return Number.isFinite(number) ? `${number.toFixed(1)} ${unit}` : '—';
}

function renderPlaceFilters(categoryList) {
  document.getElementById('placeFilters').innerHTML = [
    `<button type="button" class="filter-button ${activePlaceCategoryId === 'all' ? 'active' : ''}" data-filter="all" aria-pressed="${activePlaceCategoryId === 'all'}">All Places</button>`,
    ...categoryList.map((category) => `<button type="button" class="filter-button ${activePlaceCategoryId === category.id ? 'active' : ''}" data-filter="${escapeHtml(category.id)}" aria-pressed="${activePlaceCategoryId === category.id}">${escapeHtml(category.name)}</button>`)
  ].join('');
}

async function updatePlacesList() {
  const searchInput = document.getElementById('placeSearch');
  const grid = document.getElementById('placesGrid');
  if (!searchInput || !grid) return;
  const search = searchInput.value.trim();
  const requestVersion = ++placeListRequestVersion;
  renderListState('placesGrid', 'Loading places…');

  try {
    const placeList = await requestPlaces({
      categoryId: activePlaceCategoryId,
      search
    });
    if (requestVersion !== placeListRequestVersion || !grid.isConnected) return;
    places = placeList;
    grid.innerHTML = placeList.length
      ? placeList.map((place) => placeCard(place)).join('')
      : '<div class="col-12"><div class="empty-state"><span aria-hidden="true">⌕</span><h2>No places found</h2><p>Try a different name, address, or category.</p></div></div>';
  } catch (error) {
    if (requestVersion === placeListRequestVersion && grid.isConnected) {
      renderListState('placesGrid', error.message || 'Places could not be loaded.', 'error');
    }
  }
}

async function renderPlaces(categoryRouteValue = '') {
  const filterContainer = document.getElementById('placeFilters');
  renderListState('placesGrid', 'Loading places…');
  filterContainer.innerHTML = '<span class="text-secondary" role="status">Loading categories…</span>';

  let categoryList = [];
  let categoriesLoaded = true;
  try {
    categoryList = await loadCategories();
  } catch {
    categoriesLoaded = false;
    filterContainer.innerHTML = '<span class="text-danger" role="alert">Categories could not be loaded.</span>';
  }
  if (!filterContainer.isConnected) return;

  const routeValue = (() => {
    try {
      return decodeURIComponent(categoryRouteValue);
    } catch {
      return categoryRouteValue;
    }
  })();
  const selectedCategory = categoryList.find((category) =>
    category.id === routeValue || slugify(category.name) === slugify(routeValue)
  );
  activePlaceCategoryId = selectedCategory ? selectedCategory.id : 'all';
  if (categoriesLoaded) renderPlaceFilters(categoryList);
  document.getElementById('placeSearch').addEventListener('input', filterPlaces);
  await updatePlacesList();
}

function filterPlaces() {
  void updatePlacesList();
}

function formatEventDate(event) {
  if (!(event.startsAt instanceof Date) || Number.isNaN(event.startsAt.getTime())) return 'Date to be announced';
  return new Intl.DateTimeFormat(undefined, {
    weekday: 'short',
    month: 'long',
    day: 'numeric',
    ...(event.hasStartTime ? { hour: 'numeric', minute: '2-digit' } : {})
  }).format(event.startsAt);
}

async function renderEvents() {
  renderListState('eventsGrid', 'Loading events…');
  try {
    const records = await get('/events');
    if (!Array.isArray(records)) throw new ApiError('The server returned an unexpected events response.');
    const grid = document.getElementById('eventsGrid');
    if (!grid || !grid.isConnected) return;
    events = records.map(mapEvent);
    const placeNames = [...new Set(events.map((event) => event.location).filter(Boolean))]
      .sort((first, second) => first.localeCompare(second));
    const hasEventsWithoutPlace = events.some((event) => !event.location);
    document.getElementById('eventPlace').innerHTML = [
      '<option value="">All places</option>',
      ...placeNames.map((placeName) => `<option value="${escapeHtml(`place:${placeName}`)}">${escapeHtml(placeName)}</option>`),
      ...(hasEventsWithoutPlace ? ['<option value="no-place">No place specified</option>'] : [])
    ].join('');
    document.getElementById('eventPlace').addEventListener('change', filterEvents);
    document.getElementById('eventDate').addEventListener('change', filterEvents);
    filterEvents();
    activeEventTimer = window.setInterval(updateCountdowns, 1000);
  } catch (error) {
    renderListState('eventsGrid', error.message || 'Events could not be loaded.', 'error');
  }
}

function filterEvents() {
  const placeFilter = document.getElementById('eventPlace');
  const dateFilter = document.getElementById('eventDate');
  const grid = document.getElementById('eventsGrid');
  if (!placeFilter || !dateFilter || !grid) return;
  const placeValue = placeFilter.value;
  const date = dateFilter.value;
  const filtered = events.filter((event) =>
    (!date || event.startsAt >= new Date(`${date}T00:00:00`)) &&
    (!placeValue ||
      (placeValue === 'no-place' ? !event.location : placeValue === `place:${event.location}`))
  );
  document.getElementById('eventsGrid').innerHTML = filtered.length
    ? filtered.map((event) => `<article class="col-md-6 col-xl-4">
      <div class="event-card h-100">
        <div class="event-image-wrap"><img src="${escapeHtml(event.image)}" alt="${escapeHtml(`${event.title} event in Sarajevo`)}" loading="lazy" /></div>
        <div class="event-card-body"><p class="event-date">${escapeHtml(formatEventDate(event))}</p><h2>${escapeHtml(event.title)}</h2><p class="event-description">${escapeHtml(event.description)}</p>
          <p class="event-location"><strong>${escapeHtml(event.location || 'Place not specified')}</strong>${event.address ? `<br />${escapeHtml(event.address)}` : ''}</p>
          <div class="event-meta"><span class="countdown" data-event="${escapeHtml(event.id)}" aria-live="off"></span></div>
          ${isAdmin() ? `<div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-sm btn-outline-dark" type="button" data-admin-edit="events" data-admin-id="${escapeHtml(event.id)}">Edit event</button><button class="btn btn-sm btn-outline-danger" type="button" data-admin-delete="events" data-admin-id="${escapeHtml(event.id)}" data-admin-label="${escapeHtml(event.title)}">Delete event</button></div>` : ''}
        </div>
      </div>
    </article>`).join('')
    : '<div class="col-12"><div class="empty-state"><span aria-hidden="true">◷</span><h2>No events match those filters</h2><p>Try another place or date.</p></div></div>';
  updateCountdowns();
}

function updateCountdowns() {
  document.querySelectorAll('.countdown[data-event]').forEach((element) => {
    const event = events.find((item) => item.id === element.dataset.event);
    if (!event) return;
    const now = Date.now();
    if (event.endsAt && !Number.isNaN(event.endsAt.getTime()) && now >= event.endsAt.getTime()) {
      element.textContent = 'Event Ended';
      return;
    }
    if (Number.isNaN(event.startsAt.getTime()) || !event.hasStartTime) {
      element.textContent = 'Time not listed';
      return;
    }
    if (now >= event.startsAt.getTime()) {
      element.textContent = 'Event is Live';
      return;
    }
    const secondsRemaining = Math.floor((event.startsAt.getTime() - now) / 1000);
    const days = Math.floor(secondsRemaining / 86400);
    const hours = Math.floor((secondsRemaining % 86400) / 3600);
    const minutes = Math.floor((secondsRemaining % 3600) / 60);
    const seconds = secondsRemaining % 60;
    element.textContent = `${days}d ${String(hours).padStart(2, '0')}h ${String(minutes).padStart(2, '0')}m ${String(seconds).padStart(2, '0')}s`;
    element.setAttribute('aria-label', `${days} days, ${hours} hours, ${minutes} minutes, ${seconds} seconds until event starts`);
  });
}

async function renderReviews() {
  renderListState('reviewsGrid', 'Loading reviews…');
  try {
    const records = await get('/reviews');
    if (!Array.isArray(records)) throw new ApiError('The server returned an unexpected reviews response.');
    const grid = document.getElementById('reviewsGrid');
    if (!grid || !grid.isConnected) return;
    reviewRecords = records;
    const placeFilter = document.getElementById('reviewPlaceFilter');
    const placesById = new Map();
    records.forEach((review) => {
      if (review.place_id === null || review.place_id === undefined) return;
      placesById.set(String(review.place_id), String(review.place_name || 'Place not specified'));
    });
    placeFilter.innerHTML = [
      '<option value="">All places</option>',
      ...[...placesById.entries()]
        .sort((first, second) => first[1].localeCompare(second[1]))
        .map(([placeId, placeName]) => `<option value="${escapeHtml(placeId)}">${escapeHtml(placeName)}</option>`)
    ].join('');
    document.getElementById('reviewSort').addEventListener('change', renderReviewList);
    placeFilter.addEventListener('change', renderReviewList);
    renderReviewList();
  } catch (error) {
    renderListState('reviewsGrid', error.message || 'Reviews could not be loaded.', 'error');
  }
}

function reviewTimestamp(review) {
  const timestamp = Date.parse(String(review.created_at || '').replace(' ', 'T'));
  return Number.isFinite(timestamp) ? timestamp : 0;
}

function renderReviewList() {
  const grid = document.getElementById('reviewsGrid');
  const sort = document.getElementById('reviewSort');
  const placeFilter = document.getElementById('reviewPlaceFilter');
  if (!grid || !sort || !placeFilter) return;

  const filtered = reviewRecords.filter((review) =>
    !placeFilter.value || String(review.place_id) === placeFilter.value
  );
  const sorted = [...filtered].sort((first, second) => {
    if (sort.value === 'highest' && Number(first.rating) !== Number(second.rating)) {
      return Number(second.rating) - Number(first.rating);
    }
    if (sort.value === 'lowest' && Number(first.rating) !== Number(second.rating)) {
      return Number(first.rating) - Number(second.rating);
    }
    return reviewTimestamp(second) - reviewTimestamp(first) || Number(second.id) - Number(first.id);
  });
  grid.innerHTML = sorted.length
    ? renderReviewItems(sorted)
    : '<div class="empty-state"><h2>No reviews match those filters</h2><p>Try another place or check back later.</p></div>';
}

async function renderFavorites() {
  renderListState('favoritesGrid', 'Loading favorites…');
  try {
    await loadFavorites();
    await loadPlaces();
    updateFavoriteCount();
    renderCurrentFavorites();
  } catch (error) {
    renderListState('favoritesGrid', error.message || 'Favorites could not be loaded.', 'error');
  }
}

async function renderDashboard() {
  const data = await loadDashboardData();
  const profile = data.profile;
  if (!profile || typeof profile.name !== 'string' || typeof profile.email !== 'string') {
    throw new ApiError('The server returned an unexpected dashboard response.');
  }
  if (!document.getElementById('dashboardView')) return;

  document.getElementById('dashboardGreetingName').textContent = profile.name;
  const roleBadge = document.getElementById('dashboardRole');
  roleBadge.textContent = profile.role || 'user';
  roleBadge.className = `badge ${profile.role === 'admin' ? 'text-bg-danger' : 'text-bg-dark'}`;
  document.getElementById('dashboardAdminSummary').hidden = !isAdmin();
  document.getElementById('dashboardProfileName').value = profile.name;
  document.getElementById('dashboardProfileEmail').value = profile.email;

  const reviewGrid = document.getElementById('dashboardReviews');
  if (data.reviews.error) {
    document.getElementById('dashboardReviewCount').textContent = '—';
    document.getElementById('dashboardAverageRating').textContent = '—';
    reviewGrid.innerHTML = `<div class="alert alert-danger" role="alert">${escapeHtml(data.reviews.error.message || 'Your reviews could not be loaded.')}</div>`;
  } else if (!Array.isArray(data.reviews.data)) {
    document.getElementById('dashboardReviewCount').textContent = '—';
    document.getElementById('dashboardAverageRating').textContent = '—';
    reviewGrid.innerHTML = '<div class="alert alert-danger" role="alert">The server returned an unexpected reviews response.</div>';
  } else {
    dashboardReviewRecords = data.reviews.data;
    document.getElementById('dashboardReviewCount').textContent = String(dashboardReviewRecords.length);
    const ratings = dashboardReviewRecords.map((review) => Number(review.rating)).filter(Number.isFinite);
    document.getElementById('dashboardAverageRating').textContent = ratings.length
      ? (ratings.reduce((sum, rating) => sum + rating, 0) / ratings.length).toFixed(1)
      : '—';
    reviewGrid.innerHTML = dashboardReviewRecords.length
      ? renderReviewItems(dashboardReviewRecords)
      : '<p class="text-secondary mb-0">You have not written any reviews yet.</p>';
  }

  renderDashboardEvents(data.events);
  await renderDashboardFavorites(data.favorites);
}

function renderDashboardEvents(result) {
  const container = document.getElementById('dashboardUpcomingEvents');
  if (!container) return;
  if (result.error) {
    container.innerHTML = `<div class="col-12"><div class="alert alert-danger" role="alert">${escapeHtml(result.error.message || 'Upcoming events could not be loaded.')}</div></div>`;
    return;
  }
  if (!Array.isArray(result.data)) {
    container.innerHTML = '<div class="col-12"><div class="alert alert-danger" role="alert">The server returned an unexpected events response.</div></div>';
    return;
  }
  container.innerHTML = result.data.length
    ? result.data.map((event) => {
      const eventDate = String(event.event_date || '');
      const eventTime = String(event.start_time || '');
      const date = eventDate
        ? new Date(`${eventDate}T${eventTime || '00:00:00'}`)
        : null;
      const dateText = date && !Number.isNaN(date.getTime())
        ? new Intl.DateTimeFormat(undefined, {
          weekday: 'short',
          month: 'long',
          day: 'numeric',
          ...(eventTime ? { hour: 'numeric', minute: '2-digit' } : {})
        }).format(date)
        : 'Date to be announced';
      return `<article class="col-md-6"><div class="toolbar h-100"><p class="eyebrow">${escapeHtml(dateText)}</p><h3 class="h5">${escapeHtml(event.title || 'Untitled event')}</h3><p class="mb-0">${escapeHtml(event.place_name || 'Place not specified')}</p></div></article>`;
    }).join('')
    : '<div class="col-12"><p class="text-secondary mb-0">There are no upcoming events right now.</p></div>';
}

async function renderDashboardFavorites(result = null) {
  const container = document.getElementById('dashboardFavoritePlaces');
  if (!container) return;
  if (result && result.error) {
    container.innerHTML = `<div class="col-12"><div class="alert alert-danger" role="alert">${escapeHtml(result.error.message || 'Your favorites could not be loaded.')}</div></div>`;
    return;
  }
  try {
    const favoriteIds = result && result.data instanceof Set
      ? result.data
      : await loadFavorites();
    await loadPlaces();
    if (!container.isConnected) return;
    const favoritePlaces = places.filter((place) => favoriteIds.has(place.id));
    container.innerHTML = favoritePlaces.length
      ? favoritePlaces.map((place) => placeCard(place)).join('')
      : '<div class="col-12"><p class="text-secondary mb-0">You have not saved any places yet.</p></div>';
  } catch (error) {
    container.innerHTML = `<div class="col-12"><div class="alert alert-danger" role="alert">${escapeHtml(error.message || 'Your favorite places could not be loaded.')}</div></div>`;
  }
}

async function renderAdmin() {
  await initializeAdminView();
}

function renderCurrentFavorites() {
  const grid = document.getElementById('favoritesGrid');
  if (!grid) return;
  const savedPlaces = places.filter((place) => hasFavorite(place.id));
  grid.innerHTML = savedPlaces.length
    ? savedPlaces.map((place) => placeCard(place)).join('')
    : '<div class="col-12"><div class="empty-state"><span aria-hidden="true">♡</span><h2>Your list is waiting for its first favorite</h2><p>Save places to your account with the heart button on any place.</p><a class="btn btn-dark-brown mt-2" href="#places">Explore places</a></div></div>';
}

function getPlace(placeId) {
  return places.find((place) => place.id === String(placeId));
}

function renderReviewItems(reviews) {
  if (!reviews.length) return '<p class="text-secondary">No reviews yet.</p>';
  return reviews.map(renderReviewItem).join('');
}

function renderReviewItem(review) {
  const user = getUser();
  const ownsReview = Boolean(user && String(user.id) === String(review.user_id));
  const canDelete = ownsReview || isAdmin();
  const reviewId = String(review.id);
  const timestamp = review.created_at ? new Date(String(review.created_at).replace(' ', 'T')) : null;
  const date = timestamp && !Number.isNaN(timestamp.getTime()) ? timestamp.toLocaleDateString() : '';
  const actions = ownsReview || canDelete
    ? `<div class="d-flex gap-2 mt-2">${ownsReview ? `<button class="btn btn-sm btn-outline-dark" type="button" data-action="edit-review" data-review="${escapeHtml(reviewId)}">Edit</button>` : ''}${canDelete ? `<button class="btn btn-sm btn-outline-danger" type="button" data-action="delete-review" data-review="${escapeHtml(reviewId)}">Delete</button>` : ''}</div>`
    : '';
  return `<article class="review-item" data-review-id="${escapeHtml(reviewId)}">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
      <div><strong>${escapeHtml(review.user_name || '')}</strong><p class="mb-0">at ${escapeHtml(review.place_name || 'Place not specified')}</p></div>
      <span>${stars(review.rating)} ${Number(review.rating) || 0}/5</span>
    </div>
    <p>${escapeHtml(review.comment || '')}</p>
    <small>${escapeHtml(date)}</small>
    ${actions}
  </article>`;
}

function findReview(reviewId) {
  const article = [...document.querySelectorAll('.review-item[data-review-id]')]
    .find((item) => item.dataset.reviewId === String(reviewId));
  const records = article && article.closest('#detailsModal')
    ? modalReviewRecords
    : article && article.closest('#dashboardReviews')
      ? dashboardReviewRecords
      : reviewRecords;
  return records.find((review) => String(review.id) === String(reviewId));
}

function startReviewEdit(reviewId) {
  const review = findReview(reviewId);
  const article = [...document.querySelectorAll('.review-item[data-review-id]')]
    .find((item) => item.dataset.reviewId === String(reviewId));
  if (!review || !article) return;

  const ratingOptions = [5, 4, 3, 2, 1]
    .map((rating) => `<option value="${rating}" ${Number(review.rating) === rating ? 'selected' : ''}>${rating} stars</option>`)
    .join('');
  article.innerHTML = `<form data-form="edit-review" data-review="${escapeHtml(review.id)}" data-place="${escapeHtml(review.place_id)}">
    <label class="form-label" for="editReviewRating${escapeHtml(review.id)}">Your rating</label>
    <select class="form-select mb-3" id="editReviewRating${escapeHtml(review.id)}" name="rating" required>${ratingOptions}</select>
    <label class="form-label" for="editReviewComment${escapeHtml(review.id)}">Your comment</label>
    <textarea class="form-control mb-3" id="editReviewComment${escapeHtml(review.id)}" name="comment" rows="3" maxlength="2000" required>${escapeHtml(review.comment || '')}</textarea>
    <div class="alert alert-danger d-none mb-3" data-edit-error role="alert"></div>
    <div class="d-flex gap-2"><button class="btn btn-sm btn-dark-brown" type="submit">Save changes</button><button class="btn btn-sm btn-outline-secondary" type="button" data-action="cancel-review-edit" data-review="${escapeHtml(review.id)}">Cancel</button></div>
  </form>`;
}

function cancelReviewEdit(reviewId) {
  const review = findReview(reviewId);
  const article = [...document.querySelectorAll('.review-item[data-review-id]')]
    .find((item) => item.dataset.reviewId === String(reviewId));
  if (review && article) article.outerHTML = renderReviewItem(review);
}

function reviewForm(place, existingReview = null) {
  const user = getUser();
  if (!user) {
    return `<div class="login-required mt-4" id="authMessage"><strong>Want to leave a review?</strong><p class="mb-0"><a href="#login">Log in to review</a></p></div>`;
  }
  if (existingReview) {
    return `<div class="login-required mt-4"><strong>You have reviewed this place.</strong><p class="mb-2">You can edit or delete your review above.</p><button class="btn btn-sm btn-outline-dark" type="button" data-action="edit-review" data-review="${escapeHtml(existingReview.id)}">Edit your review</button></div>`;
  }
  return `<p class="text-secondary mt-4">Signed in as ${escapeHtml(user.name)}.</p>
    <form class="review-form mt-3" data-form="review" data-place="${escapeHtml(place.id)}">
      <div class="alert alert-danger d-none mb-3" id="reviewFormError" role="alert"></div>
      <fieldset>
        <legend class="fs-6 fw-bold">Write a review</legend>
        <label class="form-label" for="reviewRating">Your rating</label>
        <select class="form-select mb-3" id="reviewRating" required><option value="">Choose a rating</option><option value="5">5 stars</option><option value="4">4 stars</option><option value="3">3 stars</option><option value="2">2 stars</option><option value="1">1 star</option></select>
        <label class="form-label" for="reviewComment">Your comment</label>
        <textarea class="form-control mb-3" id="reviewComment" rows="3" maxlength="2000" placeholder="Share your experience…" required></textarea>
        <button class="btn btn-dark-brown" type="submit">Submit review</button>
      </fieldset>
    </form>`;
}

async function openDetails(placeId) {
  const modalElement = document.getElementById('detailsModal');
  const title = document.getElementById('detailsModalTitle');
  const body = document.getElementById('detailsModalBody');
  modalReviewRecords = [];
  title.textContent = 'Loading place…';
  body.innerHTML = '<p class="text-secondary" role="status">Loading place details and reviews…</p>';
  bootstrap.Modal.getOrCreateInstance(modalElement).show();

  try {
    const [record, reviewResult] = await Promise.all([
      get(`/places/${encodeURIComponent(placeId)}`),
      get(`/reviews?place_id=${encodeURIComponent(placeId)}`)
        .then((reviewRecords) => {
          if (!Array.isArray(reviewRecords)) throw new ApiError('The server returned an unexpected reviews response.');
          return { reviews: reviewRecords };
        })
        .catch((error) => ({ error }))
    ]);
    const place = mapPlace(record);
    modalReviewRecords = reviewResult.reviews || [];
    const user = getUser();
    const existingReview = user && modalReviewRecords.find((review) =>
      String(review.user_id) === String(user.id)
    );
    title.textContent = place.name;
    const isFavorite = hasFavorite(place.id);
    const hasCoordinates = place.latitude !== null && place.latitude !== undefined && place.latitude !== ''
      && place.longitude !== null && place.longitude !== undefined && place.longitude !== '';
    const coordinateQuery = hasCoordinates
      && Number.isFinite(Number(place.latitude)) && Number.isFinite(Number(place.longitude))
      ? `${place.latitude},${place.longitude}`
      : '';
    const directionsQuery = place.address || coordinateQuery;
    const directionsLink = directionsQuery
      ? `<a class="btn btn-outline-dark" href="https://www.google.com/maps/search/?api=1&amp;query=${encodeURIComponent(directionsQuery)}" target="_blank" rel="noopener noreferrer">Get directions <span class="visually-hidden">(opens in a new tab)</span></a>`
      : '';
    const placeWeatherMarkup = coordinateQuery
      ? `<section class="weather-card mt-4" id="placeWeather" data-place-id="${escapeHtml(place.id)}" aria-labelledby="placeWeatherHeading">
          <div class="weather-card-heading"><p class="eyebrow">Local conditions</p><h3 id="placeWeatherHeading">Weather here</h3><p id="placeWeatherLocation" class="weather-location">Nearby</p></div>
          <div class="weather-card-content"><p id="placeWeatherStatus" class="weather-status" role="status">Loading weather…</p>
            <div id="placeWeatherDetails" class="weather-details" hidden><img id="placeWeatherIcon" class="weather-icon" alt="" hidden />
              <div class="weather-temperature"><p id="placeWeatherTemperature"></p><p id="placeWeatherDescription" class="weather-description"></p></div>
              <dl class="weather-facts"><div><dt>Feels like</dt><dd id="placeWeatherFeelsLike"></dd></div><div><dt>Humidity</dt><dd id="placeWeatherHumidity"></dd></div><div><dt>Wind</dt><dd id="placeWeatherWind"></dd></div></dl>
            </div>
          </div>
        </section>`
      : '';
    const phoneValue = place.phone.replace(/[^\d+*#,;]/g, '');
    const phoneLine = place.phone
      ? `<br /><strong>Phone:</strong> ${phoneValue ? `<a href="tel:${escapeHtml(phoneValue)}">${escapeHtml(place.phone)}</a>` : escapeHtml(place.phone)}`
      : '';
    const websiteLine = place.website
      ? `<br /><strong>Website:</strong> <a href="${escapeHtml(place.website)}" target="_blank" rel="noopener noreferrer">${escapeHtml(place.website)}</a>`
      : '';
    const reviewsMarkup = reviewResult.error
      ? `<div class="alert alert-danger" role="alert">${escapeHtml(reviewResult.error.message || 'Reviews could not be loaded.')}</div>`
      : `<div class="reviews-list">${renderReviewItems(reviewResult.reviews)}</div>`;
    body.innerHTML = `<img class="detail-image" src="${escapeHtml(place.image)}" alt="${escapeHtml(`${place.name} at ${place.address || 'Sarajevo'}`)}" />
      <div class="detail-content">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span class="category-label">${escapeHtml(place.category)}</span>
          <span class="detail-rating">${stars(place.rating)} <strong>${place.rating === null ? 'No reviews yet' : place.rating.toFixed(1)}</strong> (${place.reviewCount} ${place.reviewCount === 1 ? 'review' : 'reviews'})</span>
        </div>
        <p class="mt-3">${escapeHtml(place.description)}</p>
        <p><strong>Address:</strong> ${escapeHtml(place.address)}${place.hours ? `<br /><strong>Opening hours:</strong> ${escapeHtml(place.hours)}` : ''}${phoneLine}${websiteLine}</p>
        <div class="d-flex flex-wrap gap-2">${directionsLink}<button class="btn btn-dark-brown favorite-detail-button" type="button" data-action="favorite" data-place="${escapeHtml(place.id)}" data-place-name="${escapeHtml(place.name)}" aria-pressed="${isFavorite}" aria-label="${isFavorite ? 'Remove' : 'Add'} ${escapeHtml(place.name)} ${isFavorite ? 'from' : 'to'} favorites">${isFavorite ? '♥ Saved to favorites' : '♡ Add to favorites'}</button></div>
        ${placeWeatherMarkup}
        <section class="mt-4" aria-labelledby="placeReviewsHeading">
          <h3 class="h5" id="placeReviewsHeading">Reviews</h3>${reviewsMarkup}
        </section>
        ${reviewForm(place, existingReview)}
      </div>`;
    if (coordinateQuery) void loadPlaceWeather(place.id);
  } catch (error) {
    title.textContent = 'Place details';
    body.innerHTML = `<div class="alert alert-danger" role="alert">${escapeHtml(error.message)}</div>`;
    if (!(error instanceof ApiError && (error.status === 401 || error.status === 403))) {
      showNotice(error.message || 'Place details are currently unavailable.', 'danger');
    }
  }
}

function showReviewSubmissionError(form, error) {
  const errorArea = form.querySelector('#reviewFormError');
  if (!errorArea) return;
  const duplicateError = error instanceof ApiError && error.status === 400
    && /(already|duplicate|unique)/i.test(error.message);
  const user = getUser();
  const existingReview = duplicateError && user && modalReviewRecords.find((review) =>
    String(review.user_id) === String(user.id)
  );
  errorArea.classList.remove('d-none');
  if (existingReview) {
    errorArea.innerHTML = `${escapeHtml(error.message)} <button class="btn btn-sm btn-outline-danger ms-2" type="button" data-action="edit-review" data-review="${escapeHtml(existingReview.id)}">Edit your existing review</button>`;
  } else {
    errorArea.textContent = error.message || 'Your review could not be submitted. Please try again.';
  }
}

async function refreshAfterReviewChange(placeId, reopenDetails = false) {
  await navigate();
  if (reopenDetails && isLoggedIn()) await openDetails(placeId);
}

function requestReviewDeletion(reviewId) {
  const review = findReview(reviewId);
  if (!review) return;
  const user = getUser();
  const ownsReview = Boolean(user && String(user.id) === String(review.user_id));
  if (!ownsReview && !isAdmin()) return;

  pendingReviewDeletion = review;
  document.getElementById('deleteReviewConfirmationText').textContent =
    `Delete the review for ${review.place_name || 'this place'}? This cannot be undone.`;
  document.getElementById('deleteReviewError').classList.add('d-none');
  bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteReviewModal')).show();
}

async function confirmReviewDeletion() {
  if (!pendingReviewDeletion) return;
  const review = pendingReviewDeletion;
  const modal = document.getElementById('deleteReviewModal');
  const errorArea = document.getElementById('deleteReviewError');
  const button = modal.querySelector('[data-action="confirm-delete-review"]');
  const reopenDetails = document.getElementById('detailsModal').classList.contains('show');
  button.disabled = true;

  try {
    await deleteRequest(`/reviews/${encodeURIComponent(review.id)}`);
    pendingReviewDeletion = null;
    showNotice('Review deleted.', 'success');
    await hideBootstrapModal(modal);
    await refreshAfterReviewChange(review.place_id, reopenDetails);
  } catch (error) {
    if (error instanceof ApiError && (error.status === 401 || error.status === 403)) {
      await hideBootstrapModal(modal);
      return;
    }
    errorArea.textContent = error.message || 'The review could not be deleted. Please try again.';
    errorArea.classList.remove('d-none');
  } finally {
    button.disabled = false;
  }
}

function setFieldError(input, message) {
  const feedback = document.getElementById(`${input.id}Error`);
  input.classList.toggle('is-invalid', Boolean(message));
  input.setAttribute('aria-invalid', String(Boolean(message)));
  feedback.textContent = message;
}

function validEmail(input) {
  const email = input.value.trim();
  const message = !email
    ? 'Enter your email address.'
    : input.validity.typeMismatch
      ? 'Enter a valid email address.'
      : '';
  setFieldError(input, message);
  return !message;
}

function validPassword(input, label = 'Password') {
  const message = !input.value
    ? `Enter your ${label.toLowerCase()}.`
    : input.value.length < 8
      ? 'Password must be at least 8 characters.'
      : '';
  setFieldError(input, message);
  return !message;
}

function setServerError(element, message) {
  element.textContent = message;
  element.classList.remove('d-none');
}

function setFormBusy(form, button, busy, label, busyLabel) {
  form.toggleAttribute('aria-busy', busy);
  button.disabled = busy;
  if (busy) {
    button.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(busyLabel)}`;
  } else {
    button.textContent = label;
  }
}

function renderLogin() {
  const form = document.getElementById('loginForm');
  const errorArea = document.getElementById('loginError');
  const emailInput = document.getElementById('email');
  const passwordInput = document.getElementById('password');
  const submitButton = document.getElementById('loginSubmit');
  let submitted = false;

  function validate() {
    const emailValid = validEmail(emailInput);
    const passwordValid = validPassword(passwordInput);
    return emailValid && passwordValid;
  }

  form.addEventListener('input', () => {
    errorArea.classList.add('d-none');
    if (submitted) validate();
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submitted = true;
    if (!validate()) return;
    errorArea.classList.add('d-none');
    setFormBusy(form, submitButton, true, 'Login', 'Signing in…');
    try {
      await login(emailInput.value.trim(), passwordInput.value);
      const returnRoute = getReturnRoute();
      clearReturnRoute();
      updateNavigation(routeFromHash().route);
      showNotice('You are now signed in.', 'success');
      void loadFavorites().then(() => {
        updateFavoriteCount();
        updateFavoriteButtons();
      }).catch((error) => {
        if (!(error instanceof ApiError && (error.status === 401 || error.status === 403))) {
          showNotice(error.message || 'Your favorites could not be loaded.', 'danger');
        }
      });
      window.location.hash = returnRoute;
    } catch (error) {
      setServerError(errorArea, error.message || 'Unable to sign in. Please try again.');
    } finally {
      setFormBusy(form, submitButton, false, 'Login', 'Signing in…');
    }
  });
}

function renderRegister() {
  const form = document.getElementById('registerForm');
  const errorArea = document.getElementById('registerError');
  const nameInput = document.getElementById('registerName');
  const emailInput = document.getElementById('registerEmail');
  const passwordInput = document.getElementById('registerPassword');
  const confirmInput = document.getElementById('confirmPassword');
  const submitButton = document.getElementById('registerSubmit');
  let submitted = false;

  function validate() {
    const nameValid = Boolean(nameInput.value.trim());
    setFieldError(nameInput, nameValid ? '' : 'Enter your name.');
    const emailValid = validEmail(emailInput);
    const passwordValid = validPassword(passwordInput);
    let confirmationMessage = '';
    if (!confirmInput.value) confirmationMessage = 'Confirm your password.';
    else if (confirmInput.value !== passwordInput.value) confirmationMessage = 'Passwords do not match.';
    setFieldError(confirmInput, confirmationMessage);
    return nameValid && emailValid && passwordValid && !confirmationMessage;
  }

  form.addEventListener('input', () => {
    errorArea.classList.add('d-none');
    if (submitted) validate();
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submitted = true;
    if (!validate()) return;
    errorArea.classList.add('d-none');
    setFormBusy(form, submitButton, true, 'Create account', 'Creating account…');
    try {
      await post('/auth/register', {
        name: nameInput.value.trim(),
        email: emailInput.value.trim(),
        password: passwordInput.value
      });
      showNotice('Your account has been created. Please log in.', 'success');
      window.location.hash = '#login';
    } catch (error) {
      setServerError(errorArea, error.message || 'Unable to create your account. Please try again.');
    } finally {
      setFormBusy(form, submitButton, false, 'Create account', 'Creating account…');
    }
  });
}

document.addEventListener('click', (event) => {
  const authLink = event.target.closest('a[href="#login"], a[href="#register"]');
  if (!authLink) return;
  const currentRoute = routeFromHash().route;
  if (currentRoute !== 'login' && currentRoute !== 'register') {
    rememberReturnRoute(window.location.hash || '#home');
  }
});

document.addEventListener('click', (event) => {
  const button = event.target.closest('[data-action], [data-filter]');
  if (!button) return;
  if (button.hasAttribute('data-filter')) {
    activePlaceCategoryId = button.dataset.filter;
    document.querySelectorAll('[data-filter]').forEach((filter) => {
      const active = filter.dataset.filter === activePlaceCategoryId;
      filter.classList.toggle('active', active);
      filter.setAttribute('aria-pressed', String(active));
    });
    filterPlaces();
    return;
  }
  const placeId = button.dataset.place;
  if (button.dataset.action === 'edit-review') {
    startReviewEdit(button.dataset.review);
    return;
  }
  if (button.dataset.action === 'cancel-review-edit') {
    cancelReviewEdit(button.dataset.review);
    return;
  }
  if (button.dataset.action === 'delete-review') {
    requestReviewDeletion(button.dataset.review);
    return;
  }
  if (button.dataset.action === 'confirm-delete-review') {
    void confirmReviewDeletion();
    return;
  }
  if (button.dataset.action === 'favorite') {
    void handleFavoriteClick(button, placeId);
    return;
  }
  if (button.dataset.action === 'details') void openDetails(placeId);
  if (button.dataset.action === 'reviews') void openDetails(placeId);
  if (button.dataset.action === 'retry') void navigate();
  if (button.dataset.action === 'retry-categories') {
    void loadCategories().catch(categoryNavigationError);
  }
  if (button.dataset.action === 'logout') {
    logout();
    clearFavorites();
    updateNavigation(routeFromHash().route);
    updateFavoriteButtons();
    showNotice('You have been logged out.', 'info');
    window.location.hash = '#home';
  }
});

document.addEventListener('submit', async (event) => {
  if (!event.target.matches('[data-form="review"]')) return;
  event.preventDefault();
  const form = event.target;
  if (!isLoggedIn()) {
    rememberReturnRoute(window.location.hash || '#home');
    showNotice('Please log in to submit a review.', 'warning');
    window.location.hash = '#login';
    return;
  }

  const button = form.querySelector('button[type="submit"]');
  const errorArea = form.querySelector('#reviewFormError');
  errorArea.classList.add('d-none');
  button.disabled = true;
  try {
    await post('/reviews', {
      place_id: Number(form.dataset.place),
      rating: Number(document.getElementById('reviewRating').value),
      comment: document.getElementById('reviewComment').value.trim()
    });
    showNotice('Your review has been submitted.', 'success');
    await refreshAfterReviewChange(form.dataset.place, true);
  } catch (error) {
    showReviewSubmissionError(form, error);
  } finally {
    button.disabled = false;
  }
});

document.addEventListener('submit', async (event) => {
  if (!event.target.matches('[data-form="edit-review"]')) return;
  event.preventDefault();
  const form = event.target;
  const button = form.querySelector('button[type="submit"]');
  const errorArea = form.querySelector('[data-edit-error]');
  const reopenDetails = Boolean(form.closest('#detailsModal'));
  button.disabled = true;
  errorArea.classList.add('d-none');

  try {
    await put(`/reviews/${encodeURIComponent(form.dataset.review)}`, {
      rating: Number(form.elements.rating.value),
      comment: form.elements.comment.value.trim()
    });
    showNotice('Review updated.', 'success');
    await refreshAfterReviewChange(form.dataset.place, reopenDetails);
  } catch (error) {
    errorArea.textContent = error.message || 'The review could not be updated. Please try again.';
    errorArea.classList.remove('d-none');
  } finally {
    button.disabled = false;
  }
});

window.addEventListener('sarajevo2b:unauthorized', () => {
  if (unauthorizedRedirectStarted) return;
  unauthorizedRedirectStarted = true;
  const currentRoute = window.location.hash || '#home';
  logout();
  clearFavorites();
  updateNavigation(routeFromHash().route);
  updateFavoriteButtons();
  rememberReturnRoute(currentRoute === '#login' ? '#home' : currentRoute);
  showNotice('Your session expired, please log in.', 'warning');
  if (currentRoute !== '#login') window.location.hash = '#login';
  window.setTimeout(() => { unauthorizedRedirectStarted = false; }, 1000);
});

window.addEventListener('sarajevo2b:forbidden', () => {
  showNotice("You don't have permission to do this.", 'warning');
});

window.addEventListener('sarajevo2b:notice', (event) => {
  const detail = event.detail || {};
  if (typeof detail.message === 'string') showNotice(detail.message, detail.type || 'info');
});

window.addEventListener('sarajevo2b:favorites-changed', () => {
  updateFavoriteCount();
  updateFavoriteButtons();
  const route = routeFromHash().route;
  if (route === 'favorites') renderCurrentFavorites();
  if (route === 'dashboard') void renderDashboardFavorites();
});

window.addEventListener('sarajevo2b:profile-updated', () => {
  updateNavigation(routeFromHash().route);
  if (routeFromHash().route === 'dashboard') void renderDashboard();
});

window.addEventListener('sarajevo2b:admin-changed', (event) => {
  const { entity } = event.detail || {};
  if (entity === 'categories') {
    categories = [];
    categoryPromise = undefined;
    void loadCategories().catch(categoryNavigationError);
  }
  if (routeFromHash().route !== 'admin') void navigate();
});

document.addEventListener('error', (event) => {
  const image = event.target;
  if (!(image instanceof HTMLImageElement) || image.dataset.fallbackApplied) return;
  image.dataset.fallbackApplied = 'true';
  image.src = PLACEHOLDER_IMAGE;
}, true);

window.addEventListener('hashchange', navigate);
document.getElementById('currentYear').textContent = String(new Date().getFullYear());
updateNavigation(routeFromHash().route);
void loadCategories().catch(categoryNavigationError);
if (isLoggedIn()) {
  void loadFavorites().then(() => {
    updateFavoriteCount();
    updateFavoriteButtons();
  }).catch((error) => {
    if (!(error instanceof ApiError && (error.status === 401 || error.status === 403))) {
      showNotice(error.message || 'Your favorites could not be loaded.', 'danger');
    }
  });
}
if (!window.location.hash) window.location.hash = '#home';
else void navigate();
