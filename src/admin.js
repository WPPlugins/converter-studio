import { uncompress } from './lib/api.js';
import { desktopPanel } from './lib/desktop.js';
import { capabilities, loadMedia } from './lib/engine.js';
import { installExtensions, onExtension } from './lib/extensions.js';
import { notice } from './lib/dom.js';
import { enginePicker } from './lib/engines.js';
import { messageFor } from './lib/messages.js';
import { overview } from './lib/overview.js';
import { Runner, watchHeartbeat } from './lib/runner.js';
import { scan } from './lib/scan.js';
import { createStatusPanel } from './lib/status-panel.js';
import { hookUploaders } from './lib/uploader.js';

/**
 * admin.js, loaded in three places (window.converterStudioConfig.mode):
 * - page:     Media → Converter Studio. The queue runner (this browser and the server), the engine
 *             picker, the desktop app's button and progress, the overview, the health scan.
 * - media:    Media Library and Add New. The uploader hook and the queue runner, with a small panel.
 * - uploader: any other screen with the media modal (post editor…). Only the uploader hook.
 */

const config = window.converterStudioConfig;

// Add-ons register their task types, upload converters and scan sections, before or after this.
installExtensions({
  config,
  capabilities,
  loadMedia: () => loadMedia(config.dist + 'media.js'),
  messageFor,
});

function main() {
  const panel = createStatusPanel(config);
  let runner = null;

  if (config.mode === 'page' || config.mode === 'media') {
    let view = null;
    let picker = null;
    runner = new Runner(config, {
      onChange: (r) => {
        if (view) view.onRunnerChange(r);
        if (picker) picker.update();
        if (config.mode === 'media') panel.runner(r);
        if (
          r.state === 'blocked' &&
          ['browser', 'auto'].includes(r.engine) &&
          !r.serverTasks().length
        ) {
          notice(messageFor(r.blockedCode), 'error', 'cvs-blocked-notice');
        }
      },
    });
    if (config.mode === 'page') {
      picker = enginePicker(runner);
      const desktop = desktopPanel(config, runner, {
        onStatus: (status) => view && view.show && view.show(status),
      });
      if (config.tab === 'overview') view = overview(config, runner, desktop);
      if (config.tab === 'scan') scan(config, runner, desktop);
    }
    watchHeartbeat(runner);
    runner.start();
    // A task type registered after the runner started: look for that work too.
    onExtension(() => runner.kick());
  }

  // "Use the originals again" in the media modal's attachment details and on an attachment's edit screen.
  document.addEventListener('click', (event) => {
    const button = event.target.closest && event.target.closest('.cvs-uncompress');
    if (!button) return;
    event.preventDefault();
    button.disabled = true;
    uncompress(Number(button.dataset.id))
      .then(() => {
        const done = document.createElement('span');
        done.textContent = wp.i18n.__(
          'The originals are served again. If you use a page cache, clear it.',
          'converter-studio',
        );
        button.replaceWith(done);
      })
      .catch((error) => {
        button.disabled = false;
        window.alert((error && error.message) || messageFor('other'));
      });
  });

  let wake = 0;
  hookUploaders(config, panel, () => {
    // New uploads are queued with a short delay while WordPress finishes their sub-sizes.
    clearTimeout(wake);
    wake = setTimeout(() => runner && runner.kick(), 12000);
  });
}

// The uploader hook must be in place before plupload-handlers builds its uploader on DOM ready.
main();
