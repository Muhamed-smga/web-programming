import { get, post, delete as deleteRequest, ApiError } from './api.js';
import { isLoggedIn } from './auth.js';

let placeIds = new Set();
let loaded = false;
let loadingPromise = null;
let generation = 0;

function extractPlaceIds(response) {
  const records = Array.isArray(response)
    ? response
    : response && Array.isArray(response.favorites)
      ? response.favorites
      : response && Array.isArray(response.places)
        ? response.places
        : null;
  if (!records) throw new ApiError('The server returned an unexpected favorites response.');

  return records
    .map((record) => {
      if (typeof record === 'number' || typeof record === 'string') return String(record);
      if (!record || typeof record !== 'object') return '';
      return String(record.place_id ?? (record.place && record.place.id) ?? record.id ?? '');
    })
    .filter((id) => /^[1-9]\d*$/.test(id));
}

function getFavoriteIds() {
  return new Set(placeIds);
}

export function hasFavorite(placeId) {
  return placeIds.has(String(placeId));
}

export function getFavoriteCount() {
  return placeIds.size;
}

export async function loadFavorites(force = false) {
  if (!isLoggedIn()) {
    clearFavorites();
    return getFavoriteIds();
  }
  if (loaded && !force) return getFavoriteIds();
  if (loadingPromise) return loadingPromise;

  const requestGeneration = generation;
  const request = get('/me/favorites')
    .then((response) => {
      const ids = extractPlaceIds(response);
      if (requestGeneration === generation && isLoggedIn()) {
        placeIds = new Set(ids);
        loaded = true;
      }
      return getFavoriteIds();
    });
  let trackedRequest;
  trackedRequest = request.finally(() => {
    if (loadingPromise === trackedRequest) loadingPromise = null;
  });
  loadingPromise = trackedRequest;
  return trackedRequest;
}

export async function toggleFavorite(placeId) {
  if (!isLoggedIn()) throw new ApiError('Please log in to manage favorites.', 401);
  await loadFavorites();

  const id = String(placeId);
  if (!/^[1-9]\d*$/.test(id)) throw new ApiError('The place ID is invalid.', 400);
  const requestGeneration = generation;
  const wasFavorite = placeIds.has(id);
  if (wasFavorite) {
    await deleteRequest(`/me/favorites/${encodeURIComponent(id)}`);
  } else {
    await post('/me/favorites', { place_id: Number(id) });
  }

  if (requestGeneration === generation && isLoggedIn()) {
    if (wasFavorite) placeIds.delete(id);
    else placeIds.add(id);
    loaded = true;
    window.dispatchEvent(new CustomEvent('sarajevo2b:favorites-changed'));
  }
  return !wasFavorite;
}

export function clearFavorites() {
  generation += 1;
  placeIds = new Set();
  loaded = false;
  loadingPromise = null;
}
