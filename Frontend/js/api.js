import { getToken } from './auth.js';
import { API_BASE_URL } from './config.js';

const REQUEST_TIMEOUT_MS = 10000;

export class ApiError extends Error {
  constructor(message, status = 0) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
  }
}

async function request(method, path, body, options = {}) {
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
  const headers = { Accept: 'application/json' };

  if (body !== undefined) headers['Content-Type'] = 'application/json';

  try {
    const token = getToken();
    if (token) headers.Authorization = `Bearer ${token}`;

    const response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: controller.signal
    });

    let payload = null;
    if (response.status !== 204) {
      try {
        payload = await response.json();
      } catch {
        payload = null;
      }
    }

    if (!response.ok) {
      if (response.status === 401) {
        if (options.loginRequest) {
          throw new ApiError('Email or password is incorrect.', 401);
        }
        window.dispatchEvent(new CustomEvent('sarajevo2b:unauthorized'));
        throw new ApiError('Your session has expired. Please log in.', 401);
      }

      if (response.status === 403) {
        window.dispatchEvent(new CustomEvent('sarajevo2b:forbidden'));
        throw new ApiError("You don't have permission to do this.", 403);
      }

      if (response.status >= 500) {
        throw new ApiError('Something went wrong. Please try again.', response.status);
      }

      const message = payload && typeof payload.error === 'string'
        ? payload.error
        : 'The request could not be completed. Please try again.';
      throw new ApiError(message, response.status);
    }

    if (response.status === 204) return null;
    if (!payload || !Object.prototype.hasOwnProperty.call(payload, 'data')) {
      throw new ApiError('The server returned an unexpected response.', response.status);
    }
    return payload.data;
  } catch (error) {
    if (error instanceof ApiError) throw error;
    if (error && error.name === 'AbortError') {
      throw new ApiError('The request timed out. Please try again.');
    }
    throw new ApiError("We couldn't connect to the server. Please try again.");
  } finally {
    window.clearTimeout(timeout);
  }
}

export function get(path, options) {
  return request('GET', path, undefined, options);
}

export function post(path, body, options) {
  return request('POST', path, body, options);
}

export function put(path, body, options) {
  return request('PUT', path, body, options);
}

export function patch(path, body, options) {
  return request('PATCH', path, body, options);
}

export function deleteRequest(path, options) {
  return request('DELETE', path, undefined, options);
}

export { deleteRequest as delete };
