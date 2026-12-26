/*!
 * Quick Forms: repeaters and tables. The core loads this only for a form that has one.
 *
 * Visitors add items, up to the field's most, and remove them, down to its least. A new item is a copy of the
 * field's template, with a new index in its names and IDs. Focus moves to the new item's first input, or after a
 * removal to the next item, or the Add button.
 */

/** The parts of an item whose text or label has the item's number. */
const NUMBERED = '[data-qf-item-title], [data-qf-item-name], [data-qf-control][aria-label]';

/**
 * Replaces the template's placeholders in a copy of it: `__qfi__` (the index) in names and IDs, and `__qfn__` (the
 * number) in text and labels.
 *
 * @param {Node} root
 * @param {number} index
 * @param {number} number
 */
function fill(root, index, number) {
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
  for (let node = walker.currentNode; node; node = walker.nextNode()) {
    if (node.nodeType === Node.TEXT_NODE) {
      node.nodeValue = node.nodeValue.replaceAll('__qfn__', String(number));
      continue;
    }
    for (const attribute of [...(node.attributes ?? [])]) {
      if (attribute.value.includes('__qf')) {
        attribute.value = attribute.value.replaceAll('__qfi__', String(index)).replaceAll('__qfn__', String(number));
      }
    }
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {Element} container
 */
function enhanceItems(form, container) {
  const field = container.closest('[data-qf-field]');
  const template = field?.querySelector('template[data-qf-item-template]');
  const add = field?.querySelector('[data-qf-add]');
  if (!field || !(template instanceof HTMLTemplateElement) || !(add instanceof HTMLElement)) {
    return;
  }
  const list = container.querySelector('[data-qf-item-list]') ?? container;
  const min = Number(container.getAttribute('data-qf-min') || 0);
  const max = Number(container.getAttribute('data-qf-max') || 50);
  const patterns = [...template.content.querySelectorAll(NUMBERED)].map((element) => ({
    text: element.matches('[aria-label]') ? element.getAttribute('aria-label') : element.textContent,
    label: element.matches('[aria-label]'),
  }));
  const items = () => [...list.children].filter((child) => child.matches('[data-qf-item]'));
  let next = items().length;

  const refresh = () => {
    const current = items();
    current.forEach((item, i) => {
      item.querySelectorAll(NUMBERED).forEach((element, j) => {
        const pattern = patterns[j];
        if (!pattern) {
          return;
        }
        const text = pattern.text.replaceAll('__qfn__', String(i + 1));
        if (pattern.label) {
          element.setAttribute('aria-label', text);
        } else {
          element.textContent = text;
        }
      });
      const remove = item.querySelector('[data-qf-remove]');
      if (remove instanceof HTMLElement) {
        remove.hidden = current.length <= min;
      }
    });
    add.hidden = current.length >= max;
  };
  const changed = () => {
    refresh();
    form.dispatchEvent(new CustomEvent('qf:items', { bubbles: true }));
  };
  const append = () => {
    const copy = template.content.cloneNode(true);
    fill(copy, next++, items().length + 1);
    const item = copy.querySelector('[data-qf-item]');
    list.append(copy);
    return item;
  };

  add.addEventListener('click', () => {
    if (items().length >= max) {
      return;
    }
    const item = append();
    changed();
    item?.querySelector('input, select, textarea')?.focus();
  });
  list.addEventListener('click', (event) => {
    const remove = event.target instanceof Element ? event.target.closest('[data-qf-remove]') : null;
    const item = remove?.closest('[data-qf-item]');
    if (!item || items().length <= min) {
      return;
    }
    const after = item.nextElementSibling;
    item.remove();
    changed();
    const target = after?.querySelector('input, select, textarea') ?? (add.hidden ? null : add);
    (target ?? field.querySelector('input, select, textarea'))?.focus();
  });
  // A resumed form asks for as many items as the saved answers have.
  field.addEventListener('qf:setitems', (event) => {
    const count = Math.max(min, Math.min(max, Number(event.detail?.count ?? 0)));
    while (items().length < count) {
      append();
    }
    while (items().length > count && items().length > 0) {
      items().at(-1).remove();
    }
    changed();
  });
  refresh();
}

/**
 * @param {HTMLFormElement} form
 */
export function init(form) {
  for (const container of form.querySelectorAll('[data-qf-items]')) {
    enhanceItems(form, container);
  }
}
