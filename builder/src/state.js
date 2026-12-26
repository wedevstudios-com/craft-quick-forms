/**
 * The builder's state and its history. Every change to the document goes through `edit`, which keeps the document
 * before it for undo; quick changes to the same setting (typing) count as one step.
 */
export const COALESCE_MS = 1500;

export function init(config) {
  return {
    doc: config.document,
    saved: config.document,
    version: config.version,
    past: [],
    future: [],
    lastKey: null,
    lastTime: 0,
    page: 0,
    selected: null,
    errors: {},
    moving: null,
  };
}

export function reducer(state, action) {
  switch (action.type) {
    case 'edit': {
      if (action.doc === state.doc) {
        return state;
      }
      const now = action.now ?? Date.now();
      const merge = action.key && action.key === state.lastKey && now - state.lastTime < COALESCE_MS;
      const before = action.before ?? state.doc;
      return {
        ...state,
        doc: action.doc,
        past: merge ? state.past : [...state.past, before].slice(-200),
        future: [],
        lastKey: action.key ?? null,
        lastTime: now,
        ...pick(action, ['page', 'selected']),
      };
    }
    case 'commit':
      // The end of a keyboard move: the document before it becomes one step of the history.
      return {
        ...state,
        moving: null,
        past: action.before === state.doc ? state.past : [...state.past, action.before].slice(-200),
        future: action.before === state.doc ? state.future : [],
        lastKey: null,
      };
    case 'replace':
      return { ...state, doc: action.doc, ...pick(action, ['page', 'selected', 'moving']) };
    case 'undo': {
      if (state.past.length === 0) {
        return state;
      }
      const doc = state.past[state.past.length - 1];
      return { ...state, doc, past: state.past.slice(0, -1), future: [state.doc, ...state.future], lastKey: null, ...keepPage(state, doc) };
    }
    case 'redo': {
      if (state.future.length === 0) {
        return state;
      }
      const doc = state.future[0];
      return { ...state, doc, past: [...state.past, state.doc], future: state.future.slice(1), lastKey: null, ...keepPage(state, doc) };
    }
    case 'saved':
      return { ...state, doc: action.doc, saved: action.doc, version: action.version, errors: {}, lastKey: null };
    case 'set':
      return { ...state, ...action.values };
    default:
      return state;
  }
}

function pick(object, names) {
  const picked = {};
  for (const name of names) {
    if (name in object) {
      picked[name] = object[name];
    }
  }
  return picked;
}

/** After undo or redo, the page shown still exists. */
function keepPage(state, doc) {
  return { page: Math.min(state.page, doc.pages.length - 1) };
}

/** Whether the document differs from the one last saved. */
export function isDirty(state) {
  return JSON.stringify(state.doc) !== JSON.stringify(state.saved);
}
