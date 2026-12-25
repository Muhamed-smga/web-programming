import { post } from './api.js';

const SESSION_KEY = 'sarajevo2b-session';
const RETURN_ROUTE_KEY = 'sarajevo2b-return-route';
let memorySession = null;
let memoryReturnRoute = null;

function decodeTokenExpiry(token) {
  try {
    const payload = token.split('.')[1];
    if (!payload) return null;
    const base64 = payload.replace(/-/g, '+').replace(/_/g, '/');
    const padded = base64.padEnd(base64.length + ((4 - (base64.length % 4)) % 4), '=');
    const decoded = JSON.parse(window.atob(padded));
    return Number.isFinite(Number(decoded.exp)) ? Number(decoded.exp) * 1000 : null;
  } catch {
    return null;
  }
}

function readSession() {
  try {
    const stored = localStorage.getItem(SESSION_KEY);
    if (!stored) return memorySession;
    const session = JSON.parse(stored);
    if (!session || typeof session.token !== 'string' || !session.user) return null;
    return session;
  } catch {
    return memorySession;
  }
}

function storeSession(session) {
  memorySession = session;
  try {
    localStorage.setItem(SESSION_KEY, JSON.stringify(session));
  } catch {
    // Keep the session usable for this page when browser storage is unavailable.
  }
}

function clearStoredSession() {
  memorySession = null;
  try {
    localStorage.removeItem(SESSION_KEY);
  } catch {
    // The in-memory session is still cleared if browser storage is unavailable.
  }
}

function getValidSession() {
  const session = readSession();
  if (!session) return null;
  if (!Number.isFinite(session.expiresAt) || Date.now() >= session.expiresAt) {
    clearStoredSession();
    return null;
  }
  return session;
}

export function getToken() {
  const session = getValidSession();
  return session ? session.token : null;
}

export function isLoggedIn() {
  return getValidSession() !== null;
}

export function getUser() {
  const session = getValidSession();
  return session ? session.user : null;
}

export function isAdmin() {
  const user = getUser();
  return Boolean(user && user.role === 'admin');
}

export function updateUserProfile(profile) {
  const session = getValidSession();
  if (!session) return null;

  const user = {
    ...session.user,
    name: String(profile.name ?? session.user.name),
    email: String(profile.email ?? session.user.email),
    role: session.user.role
  };
  storeSession({ ...session, user });
  return user;
}

export async function login(email, password) {
  const response = await post('/auth/login', { email, password }, { loginRequest: true });
  const token = response && response.token;
  const sourceUser = response && response.user;
  const user = sourceUser && {
    id: sourceUser.id,
    name: sourceUser.name,
    email: sourceUser.email,
    role: sourceUser.role
  };

  if (typeof token !== 'string' || !user ||
      user.id === undefined || typeof user.name !== 'string' ||
      typeof user.email !== 'string' || typeof user.role !== 'string') {
    throw new Error('The server returned an incomplete login response.');
  }

  const expiresIn = Number(response.expires_in);
  const expiresAt = Number.isFinite(expiresIn) && expiresIn > 0
    ? Date.now() + expiresIn * 1000
    : decodeTokenExpiry(token);
  if (!expiresAt || Date.now() >= expiresAt) {
    throw new Error('The login session could not be validated. Please try again.');
  }

  storeSession({ token, user, expiresAt });
  return user;
}

export function logout() {
  clearStoredSession();
  memoryReturnRoute = null;
  try {
    localStorage.removeItem(RETURN_ROUTE_KEY);
  } catch {
    // The in-memory return route is still cleared.
  }
}

export function rememberReturnRoute(route) {
  memoryReturnRoute = typeof route === 'string' && route.startsWith('#') ? route : '#home';
  try {
    localStorage.setItem(RETURN_ROUTE_KEY, memoryReturnRoute);
  } catch {
    // Keep the route for the current page when browser storage is unavailable.
  }
}

export function getReturnRoute() {
  let route = memoryReturnRoute;
  try {
    route = localStorage.getItem(RETURN_ROUTE_KEY) || route;
  } catch {
    // Use the in-memory route when browser storage is unavailable.
  }
  return typeof route === 'string' && route.startsWith('#') && route !== '#login'
    ? route
    : '#home';
}

export function clearReturnRoute() {
  memoryReturnRoute = null;
  try {
    localStorage.removeItem(RETURN_ROUTE_KEY);
  } catch {
    // The in-memory route is still cleared.
  }
}
