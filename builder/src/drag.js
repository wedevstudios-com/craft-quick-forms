/**
 * What is being dragged, for the drop zones to read while it's over them (browsers only give a drag's data on
 * drop). Dragging is for the mouse; every drag has a keyboard alternative in the field's menu.
 */
const listeners = new Set();

export const drag = {
  current: null,
  start(event, item) {
    this.current = item;
    event.dataTransfer.effectAllowed = 'move';
    // Firefox only starts a drag that carries data.
    event.dataTransfer.setData('text/plain', item.kind === 'type' ? item.type : item.uid);
    // Drawn after the browser takes its picture of what's dragged.
    setTimeout(() => listeners.forEach((listener) => listener(item)), 0);
  },
  end() {
    this.current = null;
    listeners.forEach((listener) => listener(null));
  },
  subscribe(listener) {
    listeners.add(listener);
    return () => listeners.delete(listener);
  },
};
