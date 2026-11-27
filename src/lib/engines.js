import { messageFor } from './messages.js';

/**
 * The page's engine picker (rendered by Admin::render_engine_choice with each option's pros, cons and
 * whether it works here): a change applies to this page's runner. "This browser" is greyed out with
 * the reason when this browser cannot convert.
 */
export function enginePicker(runner) {
  const card = document.getElementById('cvs-engine-card');
  if (!card) return { update() {} };
  for (const input of card.querySelectorAll('input[name="cvs-engine"]')) {
    input.addEventListener('change', () => {
      if (input.checked) runner.setEngine(input.value);
    });
  }
  const update = () => {
    const option = card.querySelector('.cvs-engine[data-engine="browser"]');
    if (!option || runner.state !== 'blocked' || option.classList.contains('cvs-engine-off'))
      return;
    option.classList.add('cvs-engine-off');
    const input = option.querySelector('input');
    if (input) input.disabled = true;
    const reason = option.querySelector('.cvs-engine-reason');
    if (reason) {
      reason.textContent = messageFor(runner.blockedCode);
      reason.hidden = false;
    }
  };
  return { update };
}
