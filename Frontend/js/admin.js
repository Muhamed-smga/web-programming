import { get, post, put, patch, delete as deleteRequest } from './api.js';
import { getUser, isAdmin } from './auth.js';

const entityConfig = {
  places: {
    label: 'Place',
    fields: [
      { name: 'category_id', label: 'Category', type: 'select', required: true, options: 'categories' },
      { name: 'name', label: 'Name', required: true, maxLength: 150 },
      { name: 'description', label: 'Description', type: 'textarea', maxLength: 65535 },
      { name: 'address', label: 'Address', required: true, maxLength: 255 },
      { name: 'latitude', label: 'Latitude', type: 'number', min: -90, max: 90, step: 'any' },
      { name: 'longitude', label: 'Longitude', type: 'number', min: -180, max: 180, step: 'any' },
      { name: 'phone', label: 'Phone', maxLength: 30 },
      { name: 'website', label: 'Website', type: 'url', maxLength: 255 },
      { name: 'opening_hours', label: 'Opening hours', type: 'textarea', maxLength: 65535 },
      { name: 'image_url', label: 'Image URL', type: 'url', maxLength: 500 }
    ]
  },
  categories: {
    label: 'Category',
    fields: [
      { name: 'name', label: 'Name', required: true, maxLength: 100 },
      { name: 'description', label: 'Description', type: 'textarea', maxLength: 65535 }
    ]
  },
  events: {
    label: 'Event',
    fields: [
      { name: 'place_id', label: 'Place', type: 'select', options: 'places' },
      { name: 'title', label: 'Title', required: true, maxLength: 150 },
      { name: 'description', label: 'Description', type: 'textarea', maxLength: 65535 },
      { name: 'event_date', label: 'Date', type: 'date', required: true, maxLength: 10 },
      { name: 'start_time', label: 'Start time', type: 'time', step: 1 },
      { name: 'end_time', label: 'End time', type: 'time', step: 1 },
      { name: 'image_url', label: 'Image URL', type: 'url', maxLength: 500 }
    ]
  },
  users: {
    label: 'User',
    fields: [
      { name: 'name', label: 'Name', required: true, maxLength: 100 },
      { name: 'email', label: 'Email', type: 'email', required: true, maxLength: 150 },
      { name: 'role', label: 'Role', type: 'select', required: true, options: [
        { id: 'user', name: 'User' },
        { id: 'admin', name: 'Admin' }
      ] },
      { name: 'password', label: 'Password', type: 'password', requiredOnCreate: true, minLength: 8, maxLength: 255 }
    ]
  }
};

const tableColumns = {
  places: 5,
  categories: 3,
  events: 4,
  reviews: 5,
  users: 4
};

let activeAdminTab = 'overview';
let tableRequestIds = {};
let formRequestId = 0;
let pendingDelete = null;

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  })[character]);
}

function notify(message, type = 'success') {
  window.dispatchEvent(new CustomEvent('sarajevo2b:notice', {
    detail: { message, type }
  }));
}

function apiPath(entity, id) {
  return `/${entity}${id === undefined || id === null ? '' : `/${encodeURIComponent(id)}`}`;
}

function getTableBody(entity) {
  return document.getElementById(`admin-${entity}-rows`);
}

function setTableState(entity, message, isError = false) {
  const body = getTableBody(entity);
  if (!body) return;
  const content = isError
    ? `${escapeHtml(message)} <button class="btn btn-sm btn-outline-danger ms-2" type="button" data-admin-retry="${entity}">Try again</button>`
    : escapeHtml(message);
  body.innerHTML = `<tr><td colspan="${tableColumns[entity]}" class="text-center py-4 ${isError ? 'text-danger' : 'text-secondary'}" role="${isError ? 'alert' : 'status'}">${content}</td></tr>`;
}

function rowActions(entity, record, label) {
  const id = escapeHtml(record.id);
  const safeLabel = escapeHtml(label);
  const remove = `<button type="button" class="btn btn-sm btn-outline-danger" data-admin-delete="${entity}" data-admin-id="${id}" data-admin-label="${safeLabel}" aria-label="Delete ${safeLabel}">Delete</button>`;
  if (entity === 'reviews') return remove;
  return `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-outline-dark" data-admin-edit="${entity}" data-admin-id="${id}" aria-label="Edit ${safeLabel}">Edit</button>${remove}</div>`;
}

function renderRows(entity, records) {
  if (!records.length) {
    setTableState(entity, `No ${entity} found.`);
    return;
  }

  const rows = {
    places: (place) => `<tr><td>${escapeHtml(place.name)}</td><td>${escapeHtml(place.category_name || '')}</td><td>${escapeHtml(place.address)}</td><td>${place.average_rating === null || place.average_rating === undefined ? 'No reviews' : `${escapeHtml(Number(place.average_rating).toFixed(1))} (${Number(place.review_count) || 0})`}</td><td>${rowActions('places', place, place.name)}</td></tr>`,
    categories: (category) => `<tr><td>${escapeHtml(category.name)}</td><td>${escapeHtml(category.description || '')}</td><td>${rowActions('categories', category, category.name)}</td></tr>`,
    events: (event) => `<tr><td>${escapeHtml(event.title)}</td><td>${escapeHtml(event.place_name || 'No place')}</td><td>${escapeHtml(event.event_date || '')}</td><td>${rowActions('events', event, event.title)}</td></tr>`,
    reviews: (review) => `<tr><td>${escapeHtml(review.place_name || 'Place not specified')}</td><td>${escapeHtml(review.user_name || 'User')}</td><td>${escapeHtml(review.rating)}/5</td><td>${escapeHtml(review.comment || '')}</td><td>${rowActions('reviews', review, `Review for ${review.place_name || 'place'}`)}</td></tr>`,
    users: (user) => `<tr><td>${escapeHtml(user.name)}</td><td>${escapeHtml(user.email)}</td><td>${escapeHtml(user.role)}</td><td>${rowActions('users', user, user.name)}</td></tr>`
  };
  getTableBody(entity).innerHTML = records.map(rows[entity]).join('');
}

async function loadTable(entity) {
  const body = getTableBody(entity);
  if (!body || !document.getElementById('adminView')) return;
  const requestId = (tableRequestIds[entity] || 0) + 1;
  tableRequestIds[entity] = requestId;
  setTableState(entity, `Loading ${entity}…`);
  try {
    const records = await get(apiPath(entity));
    if (!Array.isArray(records)) throw new Error(`The server returned an unexpected ${entity} response.`);
    if (tableRequestIds[entity] !== requestId || !body.isConnected) return;
    renderRows(entity, records);
  } catch (error) {
    if (tableRequestIds[entity] === requestId && body.isConnected) {
      setTableState(entity, error.message || `${entity} could not be loaded.`, true);
    }
  }
}

async function loadOverview() {
  const errorArea = document.getElementById('adminStatsError');
  const recentBody = document.getElementById('adminRecentReviewsBody');
  if (!recentBody) return;
  errorArea.classList.add('d-none');
  recentBody.innerHTML = '<tr><td colspan="4" class="text-center py-4 text-secondary" role="status">Loading overview…</td></tr>';
  try {
    const stats = await get('/admin/stats');
    if (!stats || !stats.counts || !Array.isArray(stats.recent_reviews)) {
      throw new Error('The server returned an unexpected admin summary.');
    }
    for (const entity of ['users', 'places', 'categories', 'events', 'reviews']) {
      document.getElementById(`admin-${entity}-count`).textContent =
        String(Number(stats.counts[entity]) || 0);
    }
    recentBody.innerHTML = stats.recent_reviews.length
      ? stats.recent_reviews.map((review) => `<tr><td>${escapeHtml(review.place_name || 'Place')}</td><td>${escapeHtml(review.user_name || 'User')}</td><td>${escapeHtml(review.rating)}/5</td><td>${escapeHtml(review.comment || '')}</td></tr>`).join('')
      : '<tr><td colspan="4" class="text-center py-4 text-secondary">There are no reviews yet.</td></tr>';
  } catch (error) {
    recentBody.innerHTML = '';
    errorArea.innerHTML = `${escapeHtml(error.message || 'The admin overview could not be loaded.')} <button class="btn btn-sm btn-outline-danger ms-2" type="button" data-admin-overview-retry>Try again</button>`;
    errorArea.classList.remove('d-none');
  }
}

async function loadTab(tab) {
  activeAdminTab = tab;
  if (tab === 'overview') await loadOverview();
  else await loadTable(tab);
}

export async function initializeAdminView() {
  activeAdminTab = 'overview';
  return loadTab(activeAdminTab);
}

function fieldValue(record, name) {
  if (name === 'image_url') return record.image_url ?? record.image ?? '';
  if (name === 'category_id') return record.category_id ?? record.categoryId ?? '';
  if (name === 'place_id') return record.place_id ?? '';
  return record[name] ?? '';
}

function fieldMarkup(field, record, options, isEdit) {
  const id = `admin-field-${field.name}`;
  const value = fieldValue(record, field.name);
  const required = field.required || (field.requiredOnCreate && !isEdit);
  const attributes = [
    required ? 'required' : '',
    field.maxLength ? `maxlength="${field.maxLength}"` : '',
    field.minLength ? `minlength="${field.minLength}"` : '',
    field.min !== undefined ? `min="${field.min}"` : '',
    field.max !== undefined ? `max="${field.max}"` : '',
    field.step !== undefined ? `step="${field.step}"` : '',
    field.name === 'password' && isEdit ? 'autocomplete="new-password"' : ''
  ].filter(Boolean).join(' ');
  let control;

  if (field.type === 'select') {
    const values = Array.isArray(field.options) ? field.options : options[field.options] || [];
    const placeholder = field.required
      ? `<option value="">Choose ${escapeHtml(field.label.toLowerCase())}</option>`
      : '<option value="">No place</option>';
    control = `<select class="form-select" id="${id}" name="${field.name}" data-field="${field.name}" ${required ? 'data-required="true"' : ''} ${attributes} aria-describedby="${id}-error">${placeholder}${values.map((option) => `<option value="${escapeHtml(option.id)}" ${String(option.id) === String(value) ? 'selected' : ''}>${escapeHtml(option.name)}</option>`).join('')}</select>`;
  } else if (field.type === 'textarea') {
    control = `<textarea class="form-control" id="${id}" name="${field.name}" data-field="${field.name}" ${required ? 'data-required="true"' : ''} ${attributes} rows="3" aria-describedby="${id}-error">${escapeHtml(value)}</textarea>`;
  } else {
    control = `<input class="form-control" type="${field.type || 'text'}" id="${id}" name="${field.name}" data-field="${field.name}" value="${field.name === 'password' ? '' : escapeHtml(value)}" ${required ? 'data-required="true"' : ''} ${attributes} aria-describedby="${id}-error" />`;
  }

  const optionalPasswordNote = field.name === 'password' && isEdit
    ? '<div class="form-text">Leave blank to keep the current password.</div>'
    : '';
  return `<div class="mb-3"><label class="form-label" for="${id}">${escapeHtml(field.label)}${required ? ' <span aria-hidden="true">*</span>' : ''}</label>${control}${optionalPasswordNote}<div class="invalid-feedback" id="${id}-error"></div></div>`;
}

async function loadFormOptions(entity) {
  if (entity === 'places') {
    const categories = await get('/categories');
    if (!Array.isArray(categories)) throw new Error('The server returned an unexpected categories response.');
    return { categories };
  }
  if (entity === 'events') {
    const places = await get('/places');
    if (!Array.isArray(places)) throw new Error('The server returned an unexpected places response.');
    return { places };
  }
  return {};
}

export async function openAdminForm(entity, id = null) {
  if (!isAdmin() || !entityConfig[entity]) {
    notify("You don't have permission to do this.", 'warning');
    return;
  }
  const form = document.getElementById('adminEntityForm');
  const body = document.getElementById('adminEntityModalBody');
  const title = document.getElementById('adminEntityModalTitle');
  const submitButton = document.getElementById('adminEntitySubmit');
  if (!form || !body) return;

  const requestId = ++formRequestId;
  form.dataset.entity = entity;
  form.dataset.recordId = id === null ? '' : String(id);
  form.dataset.originalRole = '';
  title.textContent = `${id === null ? 'Add' : 'Edit'} ${entityConfig[entity].label}`;
  submitButton.disabled = true;
  submitButton.textContent = id === null ? 'Create' : 'Save changes';
  body.innerHTML = '<p class="text-secondary mb-0" role="status">Loading form…</p>';
  bootstrap.Modal.getOrCreateInstance(document.getElementById('adminEntityModal')).show();

  try {
    const [record, options] = await Promise.all([
      id === null ? Promise.resolve({}) : get(apiPath(entity, id)),
      loadFormOptions(entity)
    ]);
    if (requestId !== formRequestId || !form.isConnected) return;
    if (entity === 'users' && id !== null) form.dataset.originalRole = String(record.role || '');
    body.innerHTML = `<div id="adminFormError" class="alert alert-danger d-none" role="alert"></div>${entityConfig[entity].fields.map((field) => fieldMarkup(field, record, options, id !== null)).join('')}`;
    submitButton.disabled = false;
  } catch (error) {
    if (requestId !== formRequestId || !form.isConnected) return;
    body.innerHTML = `<div class="alert alert-danger mb-0" role="alert">${escapeHtml(error.message || 'The form could not be loaded.')}</div>`;
  }
}

export function openAdminDelete(entity, id, label = '') {
  if (!isAdmin() || !entityConfig[entity] && entity !== 'reviews') {
    notify("You don't have permission to do this.", 'warning');
    return;
  }
  pendingDelete = { entity, id: String(id) };
  document.getElementById('adminDeleteConfirmationText').textContent =
    `Delete ${entityConfig[entity]?.label.toLowerCase() || 'review'}${label ? ` “${label}”` : ''}? This cannot be undone.`;
  document.getElementById('adminDeleteError').classList.add('d-none');
  bootstrap.Modal.getOrCreateInstance(document.getElementById('adminDeleteModal')).show();
}

function addFieldError(input, message) {
  const error = document.getElementById(`${input.id}-error`);
  input.classList.toggle('is-invalid', Boolean(message));
  input.setAttribute('aria-invalid', String(Boolean(message)));
  if (error) error.textContent = message;
}

function validateField(input) {
  const value = input.value.trim();
  const required = input.dataset.required === 'true';
  let message = '';
  if (required && !value) {
    message = 'This field is required.';
  } else if (value && input.maxLength > 0 && value.length > input.maxLength) {
    message = `Use no more than ${input.maxLength} characters.`;
  } else if (value && input.minLength > 0 && value.length < input.minLength) {
    message = `Use at least ${input.minLength} characters.`;
  } else if (value && input.type === 'email' && input.validity.typeMismatch) {
    message = 'Enter a valid email address.';
  } else if (value && input.type === 'url' && !validHttpUrl(value)) {
    message = 'Enter a valid http:// or https:// URL.';
  } else if (value && input.type === 'number') {
    const number = Number(value);
    if (!Number.isFinite(number)) message = 'Enter a valid number.';
    else if (input.min !== '' && number < Number(input.min)) message = `Value must be at least ${input.min}.`;
    else if (input.max !== '' && number > Number(input.max)) message = `Value must be no more than ${input.max}.`;
  } else if (value && input.type === 'date' && input.validity.badInput) {
    message = 'Enter a valid date.';
  }
  addFieldError(input, message);
  return !message;
}

function validHttpUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'http:' || url.protocol === 'https:';
  } catch {
    return false;
  }
}

function validateAdminForm(form) {
  let valid = true;
  form.querySelectorAll('[data-field]').forEach((input) => {
    if (!validateField(input)) valid = false;
  });
  const start = form.querySelector('[name="start_time"]');
  const end = form.querySelector('[name="end_time"]');
  if (start && end && start.value && end.value && end.value <= start.value) {
    addFieldError(end, 'End time must be later than start time.');
    valid = false;
  }
  return valid;
}

function getFormData(form) {
  const data = {};
  form.querySelectorAll('[data-field]').forEach((input) => {
    const { field } = input.dataset;
    const value = input.value.trim();
    if (field === 'category_id') data[field] = Number(value);
    else if (field === 'place_id') data[field] = value ? Number(value) : null;
    else if (field === 'latitude' || field === 'longitude') data[field] = value === '' ? null : Number(value);
    else if (field === 'start_time' || field === 'end_time') data[field] = value || null;
    else if (field === 'password' && !value) return;
    else data[field] = value;
  });
  return data;
}

function setFormBusy(button, busy, isEdit) {
  button.disabled = busy;
  button.innerHTML = busy
    ? '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving…'
    : `${isEdit ? 'Save changes' : 'Create'}`;
}

async function submitAdminForm(form) {
  if (!isAdmin() || !validateAdminForm(form)) return;
  const entity = form.dataset.entity;
  const id = form.dataset.recordId;
  const isEdit = Boolean(id);
  const button = document.getElementById('adminEntitySubmit');
  const errorArea = document.getElementById('adminFormError');
  errorArea.classList.add('d-none');
  setFormBusy(button, true, isEdit);
  try {
    const data = getFormData(form);
    if (isEdit && entity === 'users') {
      const currentUser = getUser();
      if (currentUser && String(currentUser.id) === id && data.role === form.dataset.originalRole) {
        delete data.role;
      }
      await patch(apiPath(entity, id), data);
    } else if (isEdit) await put(apiPath(entity, id), data);
    else await post(apiPath(entity), data);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('adminEntityModal')).hide();
    notify(`${entityConfig[entity].label} ${isEdit ? 'updated' : 'created'} successfully.`);
    await afterMutation(entity);
  } catch (error) {
    if (errorArea.isConnected) {
      errorArea.textContent = error.message || 'The changes could not be saved.';
      errorArea.classList.remove('d-none');
    }
  } finally {
    if (button.isConnected) setFormBusy(button, false, isEdit);
  }
}

async function confirmAdminDelete() {
  if (!pendingDelete || !isAdmin()) return;
  const button = document.getElementById('adminDeleteSubmit');
  const errorArea = document.getElementById('adminDeleteError');
  const { entity, id } = pendingDelete;
  button.disabled = true;
  button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Deleting…';
  errorArea.classList.add('d-none');
  try {
    await deleteRequest(apiPath(entity, id));
    pendingDelete = null;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('adminDeleteModal')).hide();
    notify(`${entityConfig[entity]?.label || 'Review'} deleted successfully.`);
    await afterMutation(entity);
  } catch (error) {
    errorArea.textContent = error.message || 'The record could not be deleted.';
    errorArea.classList.remove('d-none');
  } finally {
    button.disabled = false;
    button.textContent = 'Delete';
  }
}

async function afterMutation(entity) {
  const adminView = document.getElementById('adminView');
  if (adminView) {
    if (activeAdminTab === entity) await loadTable(entity);
    await loadOverview();
  }
  window.dispatchEvent(new CustomEvent('sarajevo2b:admin-changed', {
    detail: { entity }
  }));
}

function activateTab(button) {
  const tab = button.dataset.adminTab;
  if (!tab) return;
  document.querySelectorAll('[data-admin-tab]').forEach((item) => {
    const active = item === button;
    item.classList.toggle('active', active);
    item.setAttribute('aria-selected', String(active));
  });
  document.querySelectorAll('#adminView .tab-pane').forEach((pane) => {
    const active = pane.id === `admin-panel-${tab}`;
    pane.classList.toggle('active', active);
    pane.classList.toggle('show', active);
  });
  void loadTab(tab);
}

function installAdminListeners() {
  document.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-admin-tab]');
    if (tab) {
      activateTab(tab);
      return;
    }
    const add = event.target.closest('[data-admin-add]');
    if (add) {
      void openAdminForm(add.dataset.adminAdd);
      return;
    }
    const edit = event.target.closest('[data-admin-edit]');
    if (edit) {
      void openAdminForm(edit.dataset.adminEdit, edit.dataset.adminId);
      return;
    }
    const remove = event.target.closest('[data-admin-delete]');
    if (remove) {
      openAdminDelete(remove.dataset.adminDelete, remove.dataset.adminId, remove.dataset.adminLabel || '');
      return;
    }
    const retry = event.target.closest('[data-admin-retry]');
    if (retry) void loadTable(retry.dataset.adminRetry);
    if (event.target.closest('[data-admin-overview-retry]')) void loadOverview();
  });

  document.addEventListener('submit', (event) => {
    if (event.target.id !== 'adminEntityForm') return;
    event.preventDefault();
    void submitAdminForm(event.target);
  });

  document.addEventListener('input', (event) => {
    if (!event.target.matches('#adminEntityForm [data-field]')) return;
    validateField(event.target);
    const form = event.target.form;
    if (event.target.name === 'start_time' || event.target.name === 'end_time') {
      const start = form.querySelector('[name="start_time"]');
      const end = form.querySelector('[name="end_time"]');
      if (start && end && (!start.value || !end.value || end.value > start.value)) addFieldError(end, '');
    }
    const errorArea = document.getElementById('adminFormError');
    if (errorArea) errorArea.classList.add('d-none');
  });

  document.addEventListener('change', (event) => {
    if (event.target.matches('#adminEntityForm [data-field]')) validateField(event.target);
    if (event.target.matches('#adminEntityForm [name="start_time"], #adminEntityForm [name="end_time"]')) {
      const form = event.target.form;
      const start = form.querySelector('[name="start_time"]');
      const end = form.querySelector('[name="end_time"]');
      if (start && end && start.value && end.value && end.value <= start.value) {
        addFieldError(end, 'End time must be later than start time.');
      }
    }
  });

  document.addEventListener('click', (event) => {
    if (event.target.closest('#adminDeleteSubmit')) void confirmAdminDelete();
  });
}

installAdminListeners();
