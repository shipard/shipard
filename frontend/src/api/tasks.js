/**
 * Komentáře úkolů (#199) — `src/Api/Controller/TasksController.php`:
 *   POST  /_tasks/tasks/{id}/comments   komentář, i s uzavřením / znovuotevřením
 *   PATCH /_tasks/comments/{commentId}  úprava vlastního komentáře
 *
 * Obě volání vracejí jen `{ok: true}` — časovou osu nese detail vieweru
 * Úkolů, volající si ho po úspěchu načte znovu.
 */

import { post, patch } from './client.js';

/**
 * @param {number} taskId
 * @param {{text?: string, close?: 'resolved'|'notPlanned', reopen?: boolean}} body
 */
export async function addTaskComment(taskId, body) {
  return await post(`/_tasks/tasks/${taskId}/comments`, body);
}

/**
 * @param {number} commentId
 * @param {string} text Markdown
 */
export async function editTaskComment(commentId, text) {
  return await patch(`/_tasks/comments/${commentId}`, { text });
}
