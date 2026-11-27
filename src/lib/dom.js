/**
 * A tiny element builder: h('p', { class: 'x', onclick }, 'text', child). Text goes in as text nodes,
 * never as HTML.
 */
export function h(tag, attributes = {}, ...children) {
  const element = document.createElement(tag);
  for (const [name, value] of Object.entries(attributes || {})) {
    if (value === false || value === null || value === undefined) continue;
    if (name.startsWith('on') && typeof value === 'function') {
      element.addEventListener(name.slice(2), value);
    } else if (value === true) {
      element.setAttribute(name, '');
    } else {
      element.setAttribute(name, String(value));
    }
  }
  append(element, children);
  return element;
}

function append(element, children) {
  for (const child of children) {
    if (child === null || child === undefined || child === false) continue;
    if (Array.isArray(child)) append(element, child);
    else element.append(child instanceof Node ? child : document.createTextNode(String(child)));
  }
}

/** Replaces an element's content. */
export function render(target, ...children) {
  if (!target) return;
  target.replaceChildren();
  append(target, children);
}

/** A WordPress admin notice in #cvs-notices (or the given container). */
export function notice(message, type = 'warning', id = '') {
  const container = document.getElementById('cvs-notices');
  if (!container) return null;
  if (id) document.getElementById(id)?.remove();
  const element = h(
    'div',
    { class: `notice notice-${type} inline`, id: id || false },
    h('p', {}, message),
  );
  container.append(element);
  return element;
}
