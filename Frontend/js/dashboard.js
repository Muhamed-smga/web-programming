import { get, patch } from './api.js';
import { updateUserProfile } from './auth.js';
import { loadFavorites } from './favorites.js';

function captureResult(promise) {
  return promise.then((data) => ({ data })).catch((error) => ({ error }));
}

export async function loadDashboardData() {
  const [profile, reviews, events, favorites] = await Promise.all([
    get('/me'),
    captureResult(get('/me/reviews')),
    captureResult(get('/events?upcoming=1')),
    captureResult(loadFavorites())
  ]);
  return { profile: profile && (profile.user || profile), reviews, events, favorites };
}

function setFieldError(input, message) {
  const feedback = document.getElementById(`${input.id}-error`);
  input.classList.toggle('is-invalid', Boolean(message));
  input.setAttribute('aria-invalid', String(Boolean(message)));
  if (feedback) feedback.textContent = message;
}

function validateProfileField(input) {
  const value = input.value.trim();
  let message = '';
  if (input.required && !value) {
    message = 'This field is required.';
  } else if (value && input.maxLength > 0 && value.length > input.maxLength) {
    message = `Use no more than ${input.maxLength} characters.`;
  } else if (input.type === 'email' && value && input.validity.typeMismatch) {
    message = 'Enter a valid email address.';
  } else if (input.name === 'password' && value.length > 0 && value.length < 8) {
    message = 'Password must be at least 8 characters.';
  }
  setFieldError(input, message);
  return !message;
}

function installProfileFormHandlers() {
  document.addEventListener('input', (event) => {
    if (!event.target.matches('#dashboardProfileForm input')) return;
    validateProfileField(event.target);
    const error = document.getElementById('dashboardProfileError');
    if (error) error.classList.add('d-none');
  });

  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (form.id !== 'dashboardProfileForm') return;
    event.preventDefault();

    const fields = [...form.querySelectorAll('input[name]')];
    if (!fields.every(validateProfileField)) return;
    const name = form.elements.namedItem('name').value.trim();
    const email = form.elements.namedItem('email').value.trim();
    const password = form.elements.namedItem('password').value;
    const data = { name, email };
    if (password) data.password = password;

    const button = form.querySelector('button[type="submit"]');
    const error = document.getElementById('dashboardProfileError');
    const initialLabel = button.textContent;
    error.classList.add('d-none');
    button.disabled = true;
    button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving…';
    form.setAttribute('aria-busy', 'true');
    try {
      await patch('/me', data);
      updateUserProfile({ name, email });
      form.elements.namedItem('password').value = '';
      window.dispatchEvent(new CustomEvent('sarajevo2b:notice', {
        detail: { message: 'Your profile has been updated.', type: 'success' }
      }));
      window.dispatchEvent(new CustomEvent('sarajevo2b:profile-updated'));
    } catch (requestError) {
      error.textContent = requestError.message || 'Your profile could not be updated.';
      error.classList.remove('d-none');
    } finally {
      if (button.isConnected) {
        button.disabled = false;
        button.textContent = initialLabel;
      }
      form.removeAttribute('aria-busy');
    }
  });
}

installProfileFormHandlers();
