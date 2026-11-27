/** The plugin's REST routes, through wp.apiFetch (cookie auth with the wp_rest nonce). */

const config = () => window.converterStudioConfig;

export function api(path, options = {}) {
  return wp.apiFetch({ path: `/${config().rest}${path}`, ...options });
}

export const getStatus = () => api('/status');

export const claim = (tasks, limit, hevc, leftover = []) =>
  api('/claim', { method: 'POST', data: { tasks, limit, hevc, leftover } });

export const failJob = (job, code) =>
  api(`/jobs/${job.id}/${job.task}/fail`, {
    method: 'POST',
    data: { code, claim: job.claim || '' },
  });

export const renewJob = (job) =>
  api(`/jobs/${job.id}/${job.task}/renew`, { method: 'POST', data: { claim: job.claim || '' } });

/** Gives a claimed task back without counting an attempt (this page cannot run it after all). */
export const releaseJob = (job) =>
  api(`/jobs/${job.id}/${job.task}/release`, { method: 'POST', data: { claim: job.claim || '' } });

/**
 * Sends a task's result: files and fields as multipart form data.
 *
 * @param {number} id Attachment ID.
 * @param {string} task Task.
 * @param {Record<string, Blob|[Blob, string]|string>} parts Form fields; a [blob, filename] pair for files.
 */
export function completeJob(id, task, parts) {
  const body = new FormData();
  for (const [name, value] of Object.entries(parts)) {
    if (Array.isArray(value)) body.append(name, value[0], value[1]);
    else body.append(name, value);
  }
  return api(`/jobs/${id}/${task}`, { method: 'POST', body });
}

export const enqueue = (task, data) => api('/enqueue', { method: 'POST', data: { task, ...data } });

export const restore = (data) => api('/restore', { method: 'POST', data });

export const stopQueue = () => api('/stop', { method: 'POST' });

export const scanBatch = (after) => api(`/scan?after=${after}&limit=200`);

export const unresize = (id) => api(`/unresize/${id}`, { method: 'POST' });

/** Serves an image's originals again instead of their compressed versions. */
export const uncompress = (id) => api(`/uncompress/${id}`, { method: 'POST' });

/** One batch of 50 images whose originals are served again ('restore'). */
export const compressAll = (action, after) =>
  api(`/compress/${action}`, { method: 'POST', data: { after } });

/** One step of work on the web server (about 20 seconds); the page calls it again while there is more. */
export const serverWork = (engine) => api('/server/work', { method: 'POST', data: { engine } });

/** A one-time code for the desktop app, and the converter-studio:// link that carries it. */
export const desktopCode = () => api('/desktop/code', { method: 'POST' });
