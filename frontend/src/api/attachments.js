/**
 * API helpers for the attachment system.
 *
 * Uses the /_attachments/* endpoints.
 * Upload uses multipart/form-data (not JSON).
 */

import { API_BASE_URL } from './config.js';
import { getBlob, post } from './client.js';

const TOKEN_KEY = 'shpd_token';

function getToken() {
  return localStorage.getItem(TOKEN_KEY);
}

/**
 * List attachments for a record.
 * @param {number} tableId - Numeric tableId
 * @param {number} recordId - Record primary key
 * @param {boolean} includeDeleted - Include soft-deleted attachments
 * @returns {Promise<object>}
 */
export async function listAttachments(tableId, recordId, includeDeleted = false) {
  const params = new URLSearchParams({
    table_id: String(tableId),
    record_id: String(recordId),
  });
  if (includeDeleted) params.set('include_deleted', '1');

  const res = await fetch(`${API_BASE_URL}/_attachments?${params}`, {
    headers: buildHeaders(),
  });
  return res.json();
}

/**
 * Upload an attachment.
 * @param {number} tableId
 * @param {number} recordId
 * @param {File} file
 * @returns {Promise<object>}
 */
export async function uploadAttachment(tableId, recordId, file) {
  const formData = new FormData();
  formData.append('table_id', String(tableId));
  formData.append('record_id', String(recordId));
  formData.append('file', file);

  const headers = {};
  const token = getToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  const res = await fetch(`${API_BASE_URL}/_attachments/upload`, {
    method: 'POST',
    headers,
    body: formData,
  });
  return res.json();
}

/**
 * Oznámí serveru, že se obsah příloh záznamu změnil (`change_endpoint`
 * záložky Přílohy — např. vytěžení textu ve Spisovně). Volá se po nahrání
 * a smazání, na odpověď se nečeká a chyba se nehlásí. `{id}` v cestě je
 * id záznamu.
 * @param {string|null|undefined} endpoint
 * @param {number|null|undefined} recordId
 */
export function notifyAttachmentChange(endpoint, recordId) {
  if (!endpoint || recordId == null) return;
  post(endpoint.replace('{id}', recordId), {}).catch(() => {});
}

/**
 * Rename an attachment.
 * @param {number} id
 * @param {string} newName
 * @returns {Promise<object>}
 */
export async function renameAttachment(id, newName) {
  const res = await fetch(`${API_BASE_URL}/_attachments/${id}`, {
    method: 'PATCH',
    headers: buildHeaders(true),
    body: JSON.stringify({ name: newName }),
  });
  return res.json();
}

/**
 * Zapne / vypne odeslání přílohy se záznamem („Odeslat s dokladem").
 * @param {number} id
 * @param {boolean} value
 * @returns {Promise<object>}
 */
export async function setAttachmentSendFlag(id, value) {
  const res = await fetch(`${API_BASE_URL}/_attachments/${id}`, {
    method: 'PATCH',
    headers: buildHeaders(true),
    body: JSON.stringify({ send_with_record: value }),
  });
  return res.json();
}

/**
 * Soft-delete an attachment.
 * @param {number} id
 * @returns {Promise<boolean>}
 */
export async function deleteAttachment(id) {
  const res = await fetch(`${API_BASE_URL}/_attachments/${id}`, {
    method: 'DELETE',
    headers: buildHeaders(),
  });
  return res.status === 204;
}

/**
 * Restore a soft-deleted attachment.
 * @param {number} id
 * @returns {Promise<object>}
 */
export async function restoreAttachment(id) {
  const res = await fetch(`${API_BASE_URL}/_attachments/${id}/restore`, {
    method: 'POST',
    headers: buildHeaders(true),
  });
  return res.json();
}

/**
 * Náhled přílohy jako blob. Soubory z API se do `<img>` / `<iframe>` nedávají
 * adresou — prohlížeč by k ní hlavičku Authorization nepřipojil. Stahují se
 * přes `getBlob()` (hlavička, obnova tokenu při 401) a zobrazují z object
 * URL, které spravuje `utils/attachmentObjects.js`.
 *
 * @param {number} id
 * @param {number} width
 * @returns {ReturnType<typeof getBlob>}
 */
export function fetchThumbnail(id, width = 300) {
  return getBlob(`/_attachments/${id}/thumbnail?w=${width}`);
}

/**
 * Původní soubor přílohy jako blob. Parametr `inline` endpoint pro `fetch`
 * nepotřebuje — řídí jen hlavičku Content-Disposition, kterou blob nenese.
 *
 * @param {number} id
 * @returns {ReturnType<typeof getBlob>}
 */
export function fetchAttachment(id) {
  return getBlob(`/_attachments/${id}/download`);
}

/**
 * Format file size for display.
 * @param {number} bytes
 * @returns {string}
 */
export function formatFileSize(bytes) {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
  if (bytes < 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
  return `${(bytes / (1024 * 1024 * 1024)).toFixed(1)} GB`;
}

// ── Internal helpers ─────────────────────────────────────────────────────────

function buildHeaders(json = false) {
  const headers = { 'Accept-Language': 'cs' };
  const token = getToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;
  if (json) headers['Content-Type'] = 'application/json';
  return headers;
}
