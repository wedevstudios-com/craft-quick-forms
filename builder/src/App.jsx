import { useCallback, useEffect, useLayoutEffect, useMemo, useReducer, useRef, useState } from 'preact/hooks';
import { post } from './api.js';
import { check } from './check.js';
import { t, setMessages } from './i18n.js';
import {
  addField, addInner, addPage, canPlace, copyOf, errorKeys, fieldByUid, fieldCount, handlesOf, innerByUid, locate, makeHandle,
  moveField, moveInner, movePage, newField, newInner, placeAfter, removeField, removeInner, removePage, renamePage, stepTarget,
  updateField, updateInner,
} from './model.js';
import { renameField } from './notifications.js';
import { renameInIntegrations } from './integrations.js';
import { pruneRules } from './rules.js';
import { init, isDirty, reducer } from './state.js';
import { AiPanel } from './components/AiPanel.jsx';
import { Canvas } from './components/Canvas.jsx';
import { CheckPanel } from './components/CheckPanel.jsx';
import { HistoryDialog, PreviewDialog } from './components/Dialogs.jsx';
import { Palette } from './components/Palette.jsx';
import { Panel } from './components/Panel.jsx';
import { RulesDialog } from './components/RulesDialog.jsx';

/** How a keyboard move is said, for the live region. */
function whereText(doc, fieldUid) {
  const where = locate(doc, fieldUid);
  if (!where) {
    return '';
  }
  const page = doc.pages[where.page];
  const row = page.rows[where.row];
  const others = row.fields.filter((field) => field.uid !== fieldUid).map((field) => field.label || field.handle);
  const base = t('Page {page}, row {row} of {rows}', { page: where.page + 1, row: where.row + 1, rows: page.rows.length });
  return others.length > 0
    ? `${base}, ${t('beside {fields}, place {index} of {count}', { fields: others.join(', '), index: where.index + 1, count: row.fields.length })}`
    : `${base}, ${t('on its own')}`;
}

export function App({ config }) {
  setMessages(config.messages);
  const [state, dispatch] = useReducer(reducer, config, init);
  const { doc, page, selected, moving } = state;
  const [live, setLive] = useState('');
  const [notice, setNotice] = useState(null);
  const [saving, setSaving] = useState(false);
  const [dialog, setDialog] = useState(null);
  const [aiOpen, setAiOpen] = useState(false);
  const [checkOpen, setCheckOpen] = useState(false);
  const [focusRequest, setFocusRequest] = useState(null);
  const [freshHandles, setFreshHandles] = useState(() => new Set());
  const root = useRef(null);
  const leaving = useRef(false);
  const dirty = isDirty(state);
  const findings = useMemo(() => check(doc), [doc]);
  const savedUids = useMemo(() => new Set(Object.keys(indexFields(state.saved))), [state.saved]);

  const announce = useCallback((text) => {
    // A change of text is what screen readers read: clear first so the same text is read again.
    setLive('');
    requestAnimationFrame(() => setLive(text));
  }, []);

  const edit = (next, extra = {}) => dispatch({ type: 'edit', doc: next, ...extra });

  // Focus a field's card, or another part, as soon as the change that moved it has been drawn: before the next key
  // press, which would otherwise go to the page when the focused card was drawn again in another row.
  useLayoutEffect(() => {
    if (!focusRequest) {
      return;
    }
    const target = focusRequest.uid
      ? root.current?.querySelector(`[data-card="${focusRequest.uid}"] .qfb-card__select`)
      : root.current?.querySelector(focusRequest.selector);
    target?.focus();
    setFocusRequest(null);
  }, [focusRequest, state]);

  // Leaving with unsaved changes asks first.
  useEffect(() => {
    const warn = (event) => {
      if (dirty && !leaving.current) {
        event.preventDefault();
        event.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const selectField = (uid, { focusPanel = false } = {}) => {
    const where = locate(doc, uid);
    if (!where) {
      return;
    }
    dispatch({ type: 'set', values: { selected: { kind: 'field', uid }, page: where.page } });
    if (focusPanel) {
      setFocusRequest({ selector: '.qfb-panel [data-autofocus]' });
    }
  };

  const limitsReached = (at) => {
    if (fieldCount(doc) >= config.limits.fields) {
      announce(t('A form can have {max} fields at most.', { max: config.limits.fields }));
      return true;
    }
    if (at.newRow && doc.pages[at.page].rows.length >= config.limits.rows) {
      announce(t('A page can have {max} rows at most.', { max: config.limits.rows }));
      return true;
    }
    return false;
  };

  /** Adds a field of a type: after the selected field, or at the end of the page shown. */
  const addType = (type, at = null) => {
    const target = at ?? (selected?.kind === 'field' && locate(doc, selected.uid)?.page === page
      ? placeAfter(doc, selected.uid)
      : { page, row: doc.pages[page].rows.length, newRow: true });
    if (limitsReached(target) || !canPlace(doc, null, target, config.limits.perRow)) {
      return;
    }
    const field = newField(doc, type, config.types, config.reserved);
    edit(addField(doc, field, target), { selected: { kind: 'field', uid: field.uid }, page: target.page });
    setFreshHandles((set) => new Set(set).add(field.uid));
    setFocusRequest({ uid: field.uid });
    announce(t('Added “{label}”.', { label: field.label }));
  };

  const moveTo = (uid, at) => {
    if (!canPlace(doc, uid, at, config.limits.perRow) || (at.newRow && locate(doc, uid)?.page !== at.page && doc.pages[at.page].rows.length >= config.limits.rows)) {
      announce(t('That row is full.'));
      return;
    }
    const next = moveField(doc, uid, at);
    edit(next, { selected: { kind: 'field', uid }, page: at.page });
    setFocusRequest({ uid });
    announce(whereText(next, uid));
  };

  /** One step of a move by keyboard: inside move mode it isn't a step of its own in the history. */
  const step = (uid, direction) => {
    const at = stepTarget(doc, uid, direction, config.limits.perRow);
    if (!at) {
      announce(t('It can’t go further that way.'));
      return;
    }
    const next = moveField(doc, uid, at);
    if (moving) {
      dispatch({ type: 'replace', doc: next, page: at.page });
    } else {
      edit(next, { page: at.page });
    }
    setFocusRequest({ uid });
    announce(whereText(next, uid));
  };

  const startMove = (uid) => {
    dispatch({ type: 'set', values: { moving: { uid, before: doc }, selected: { kind: 'field', uid } } });
    announce(t('Moving “{label}”. Arrow keys move it, Page Up and Page Down move it to another page, Enter puts it down, Escape puts it back.', { label: fieldByUid(doc, uid)?.label ?? '' }));
  };

  const endMove = (keep) => {
    if (!moving) {
      return;
    }
    if (keep) {
      dispatch({ type: 'commit', before: moving.before });
      announce(t('Put down. {where}', { where: whereText(doc, moving.uid) }));
    } else {
      dispatch({ type: 'replace', doc: moving.before, moving: null, page: locate(moving.before, moving.uid)?.page ?? page });
      announce(t('Move cancelled.'));
    }
    setFocusRequest({ uid: moving.uid });
  };

  const removeFieldByUid = (uid) => {
    const field = fieldByUid(doc, uid);
    if (!field || (!config.advanced && config.advancedTypes.includes(field.type))) {
      return;
    }
    const where = locate(doc, uid);
    // Rules for the field, and conditions on its answer, go with it.
    const next = pruneRules(removeField(doc, uid));
    const neighbours = next.pages[where.page].rows.flatMap((row) => row.fields);
    const after = locate(doc, uid);
    const focus = neighbours[Math.min(fieldIndexOnPage(doc, after), neighbours.length - 1)];
    edit(next, { selected: focus ? { kind: 'field', uid: focus.uid } : null });
    setFocusRequest(focus ? { uid: focus.uid } : { selector: '.qfb-palette input' });
    announce(t('Deleted “{label}”. Undo brings it back.', { label: field.label }));
  };

  const duplicate = (uid) => {
    const field = fieldByUid(doc, uid);
    if (!field || (!config.advanced && config.advancedTypes.includes(field.type))) {
      return;
    }
    const at = placeAfter(doc, uid);
    if (limitsReached(at)) {
      return;
    }
    const copy = copyOf(doc, field, config.reserved, t('{label} (copy)', { label: field.label }));
    edit(addField(doc, copy, at), { selected: { kind: 'field', uid: copy.uid } });
    setFocusRequest({ uid: copy.uid });
    announce(t('Copied “{label}”.', { label: field.label }));
  };

  const changeField = (uid, patch, key) => {
    let next = updateField(doc, uid, patch);
    // A new field's handle follows its label until someone changes the handle.
    if ('label' in patch && freshHandles.has(uid)) {
      next = updateField(next, uid, { handle: makeHandle(patch.label, handlesOf(next, uid), config.reserved, fieldByUid(next, uid).type) });
    }
    if ('handle' in patch) {
      setFreshHandles((set) => {
        const copy = new Set(set);
        copy.delete(uid);
        return copy;
      });
    }
    // Placeholders for the answer, in notifications and integrations, follow the handle.
    const [before, after] = [fieldByUid(doc, uid)?.handle, fieldByUid(next, uid)?.handle];
    next = renameInIntegrations(renameField(next, before, after), before, after);
    edit(next, { key: `${uid}.${key}` });
    if (state.errors[`${uid}.${key}`]) {
      const errors = { ...state.errors };
      delete errors[`${uid}.${key}`];
      dispatch({ type: 'set', values: { errors } });
    }
  };

  /**
   * Changes a field inside a group, repeater or table: `patch` null removes it, `{ move }` moves it, `{ add }` adds
   * one of that type, and anything else is merged into it.
   */
  /** Changes a field inside a group, repeater or table; returns the new field's UID when it adds one. */
  const changeInner = (parentUid, innerUid, patch, key) => {
    let next;
    let added = null;
    if (patch === null) {
      next = removeInner(doc, parentUid, innerUid);
    } else if ('move' in patch) {
      next = moveInner(doc, parentUid, innerUid, patch.move);
    } else if ('add' in patch) {
      const field = newInner(doc, parentUid, patch.add, config.types);
      next = addInner(doc, parentUid, field);
      added = field.uid;
      setFreshHandles((set) => new Set(set).add(field.uid));
      announce(t('Added “{label}”.', { label: field.label }));
    } else {
      next = updateInner(doc, parentUid, innerUid, patch);
      // A new field's handle follows its label until someone changes the handle.
      if ('label' in patch && freshHandles.has(innerUid)) {
        const siblings = fieldByUid(next, parentUid).settings.fields.filter((field) => field.uid !== innerUid).map((field) => field.handle);
        next = updateInner(next, parentUid, innerUid, { handle: makeHandle(patch.label, siblings, [], innerByUid(next, parentUid, innerUid).type) });
      }
      if ('handle' in patch) {
        setFreshHandles((set) => {
          const copy = new Set(set);
          copy.delete(innerUid);
          return copy;
        });
      }
    }
    edit(next, { key: `${innerUid ?? parentUid}.${key}` });
    return added;
  };

  const pageActions = {
    add: () => {
      if (doc.pages.length >= config.limits.pages) {
        announce(t('A form can have {max} pages at most.', { max: config.limits.pages }));
        return;
      }
      const next = addPage(doc, t('Page {num}', { num: doc.pages.length + 1 }), page);
      edit(next, { page: page + 1, selected: { kind: 'page', uid: next.pages[page + 1].uid } });
      setFocusRequest({ selector: '.qfb-panel [data-autofocus]' });
      announce(t('Added page {num}.', { num: page + 2 }));
    },
    show: (index) => dispatch({ type: 'set', values: { page: index, selected: { kind: 'page', uid: doc.pages[index].uid } } }),
    rename: (index, label) => edit(renamePage(doc, index, label), { key: `page.${doc.pages[index].uid}` }),
    move: (index, by) => {
      const next = movePage(doc, index, by);
      if (next !== doc) {
        edit(next, { page: index + by });
        announce(t('Page moved to place {num}.', { num: index + by + 1 }));
      }
    },
    remove: (index) => {
      const next = pruneRules(removePage(doc, index));
      if (next !== doc) {
        edit(next, { page: Math.max(0, index - 1), selected: null });
        setFocusRequest({ selector: '.qfb-pages [aria-current="true"]' });
        announce(t('Page deleted. Its fields moved to the page before it.'));
      }
    },
  };

  const save = async (overwrite = false) => {
    if (saving) {
      return;
    }
    setSaving(true);
    setNotice({ kind: 'info', text: t('Saving…') });
    const sent = doc;
    const { ok, status, data } = await post(config, 'quick-forms/builder/save', {
      formId: String(config.formId),
      version: String(state.version),
      document: JSON.stringify(sent),
      ...(overwrite ? { overwrite: '1' } : {}),
    });
    setSaving(false);
    if (ok) {
      dispatch({ type: 'saved', doc: data.document, version: data.version });
      setFreshHandles(new Set());
      setNotice({ kind: 'success', text: data.message ?? t('Form saved.') });
      announce(data.message ?? t('Form saved.'));
      return;
    }
    if (status === 409) {
      setNotice({ kind: 'error', text: data.message, conflict: true });
    } else if (status === 400 && data.errors) {
      const errors = errorKeys(sent, data.errors);
      dispatch({ type: 'set', values: { errors } });
      setNotice({ kind: 'error', text: data.message, errors });
    } else {
      setNotice({ kind: 'error', text: data.message ?? t('The form couldn’t be saved. Check your connection, then try again.') });
    }
    announce(data.message ?? t('The form couldn’t be saved.'));
  };

  // Shortcuts: save anywhere on the page; undo and redo inside the builder, outside text boxes (which have their
  // own undo). A layout effect, so the listener knows a dialog has closed before the next key comes in.
  useLayoutEffect(() => {
    const onKey = (event) => {
      const mod = event.metaKey || event.ctrlKey;
      if (!mod || dialog || event.altKey) {
        return;
      }
      const key = event.key.toLowerCase();
      const inside = root.current?.contains(event.target) ?? false;
      const typing = event.target.closest?.('input, textarea, select, [contenteditable="true"]');
      if (key === 's' && !event.shiftKey && (inside || event.target === document.body)) {
        event.preventDefault();
        save();
      } else if (!inside) {
        return;
      } else if (!typing && key === 'z' && !moving) {
        event.preventDefault();
        dispatch({ type: event.shiftKey ? 'redo' : 'undo' });
        announce(event.shiftKey ? t('Redone.') : t('Undone.'));
      } else if (!typing && key === 'y' && !moving) {
        event.preventDefault();
        dispatch({ type: 'redo' });
        announce(t('Redone.'));
      }
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  });

  const selectedField = selected?.kind === 'field' ? fieldByUid(doc, selected.uid) : null;
  const selectedPageIndex = selected?.kind === 'page' ? doc.pages.findIndex((item) => item.uid === selected.uid) : -1;
  const formErrors = Object.entries(state.errors).filter(([key]) => !key.includes('.') || key.startsWith('settings.') || ['name.', 'handle.'].some((prefix) => key.startsWith(prefix)));

  return (
    <div class="qfb" ref={root}>
      <div class="qfb-toolbar" role="toolbar" aria-label={t('Builder')}>
        <button type="button" class="btn" onClick={() => { dispatch({ type: 'undo' }); announce(t('Undone.')); }} disabled={state.past.length === 0 || !!moving} aria-keyshortcuts="Control+Z Meta+Z">{t('Undo')}</button>
        <button type="button" class="btn" onClick={() => { dispatch({ type: 'redo' }); announce(t('Redone.')); }} disabled={state.future.length === 0 || !!moving} aria-keyshortcuts="Control+Shift+Z Meta+Shift+Z">{t('Redo')}</button>
        <span class="qfb-toolbar__gap" />
        <button type="button" class="btn" onClick={() => setDialog('rules')}>{t('Form rules')}{(doc.rules ?? []).some((rule) => ['submit', 'redirect', 'status'].includes(rule.target)) ? <span class="qfb-count">{(doc.rules ?? []).filter((rule) => ['submit', 'redirect', 'status'].includes(rule.target)).length}</span> : null}</button>
        <button type="button" class="btn" onClick={() => setDialog('preview')}>{t('Preview')}</button>
        <button type="button" class="btn" onClick={() => setDialog('history')}>{t('History')}</button>
        {config.ai && <button type="button" class="btn" aria-expanded={aiOpen ? 'true' : 'false'} aria-controls="qfb-ai" onClick={() => setAiOpen(!aiOpen)}>{t('Ask AI')}</button>}
        <button type="button" class={`btn${findings.length > 0 ? ' qfb-has-findings' : ''}`} aria-expanded={checkOpen ? 'true' : 'false'} aria-controls="qfb-check" onClick={() => setCheckOpen(!checkOpen)}>
          {t('Accessibility check')} <span class="qfb-count">{findings.length}</span>
        </button>
        <button type="button" class="btn submit" onClick={() => save()} disabled={saving} aria-keyshortcuts="Control+S Meta+S">{t('Save')}</button>
        <span class="qfb-dirty">{dirty ? t('Unsaved changes') : t('All changes saved')}</span>
      </div>

      {notice && (
        <div class={`qfb-notice qfb-notice--${notice.kind}`} role={notice.kind === 'error' ? 'alert' : 'status'}>
          <p>{notice.text}</p>
          {notice.conflict && (
            <p class="qfb-notice__actions">
              <button type="button" class="btn small" onClick={() => save(true)}>{t('Save mine anyway')}</button>
              <button type="button" class="btn small" onClick={() => { if (window.confirm(t('Your unsaved changes will be lost.'))) { leaving.current = true; window.location.reload(); } }}>{t('Load theirs')}</button>
            </p>
          )}
          {notice.errors && (
            <ul class="qfb-notice__list">
              {Object.entries(notice.errors).map(([key, message]) => {
                const uid = key.split('.')[0];
                const field = fieldByUid(doc, uid);
                const rule = key.startsWith('rules.') ? (doc.rules ?? [])[Number(key.split('.')[1])] : null;
                const ruleField = rule && ['field', 'page'].includes(rule.target) ? rule.of : null;
                return (
                  <li key={key}>
                    {field ? <button type="button" class="qfb-link" onClick={() => selectField(uid, { focusPanel: true })}>{field.label || field.handle}</button> : null}
                    {rule && !ruleField ? <button type="button" class="qfb-link" onClick={() => setDialog('rules')}>{t('Form rules')}</button> : null}
                    {rule && ruleField && fieldByUid(doc, ruleField) ? <button type="button" class="qfb-link" onClick={() => selectField(ruleField, { focusPanel: true })}>{fieldByUid(doc, ruleField).label}</button> : null}
                    {field || rule ? ': ' : ''}{message}
                  </li>
                );
              })}
            </ul>
          )}
          <button type="button" class="qfb-notice__close" onClick={() => setNotice(null)} aria-label={t('Close')}>×</button>
        </div>
      )}

      {aiOpen && (
        <AiPanel
          config={config}
          doc={doc}
          onApply={(changed) => { dispatch({ type: 'edit', doc: changed, selected: null, page: 0 }); announce(t('Applied. Undo takes it back.')); }}
          onClose={() => { setAiOpen(false); setFocusRequest({ selector: '[aria-controls="qfb-ai"]' }); }}
        />
      )}

      {checkOpen && (
        <CheckPanel
          findings={findings}
          doc={doc}
          onClose={() => { setCheckOpen(false); setFocusRequest({ selector: '[aria-controls="qfb-check"]' }); }}
          onGo={(uid) => selectField(uid, { focusPanel: true })}
          onFix={(finding) => {
            changeField(finding.uid, finding.fix, `fix.${finding.id}`);
            announce(t('Fixed.'));
            // The fix's button goes with its finding: focus goes back to the top of the check.
            setFocusRequest({ selector: '#qfb-check-title' });
          }}
        />
      )}

      {formErrors.length > 0 && !notice?.errors && (
        <ul class="qfb-form-errors">{formErrors.map(([key, message]) => <li key={key}>{message}</li>)}</ul>
      )}

      <div class="qfb-layout">
        <Palette config={config} onAdd={addType} />
        <Canvas
          config={config}
          doc={doc}
          page={page}
          selected={selected}
          moving={moving}
          errors={state.errors}
          savedUids={savedUids}
          onPage={pageActions.show}
          onAddPage={pageActions.add}
          onSelect={(uid) => selectField(uid)}
          onOpen={(uid) => selectField(uid, { focusPanel: true })}
          onMoveTo={moveTo}
          onAddAt={addType}
          onStep={step}
          onStartMove={startMove}
          onEndMove={endMove}
          onDuplicate={duplicate}
          onDelete={removeFieldByUid}
          onMoveToPage={(uid, index) => moveTo(uid, { page: index, row: doc.pages[index].rows.length, newRow: true })}
        />
        <Panel
          config={config}
          doc={doc}
          field={selectedField}
          pageIndex={selectedPageIndex}
          errors={state.errors}
          savedUids={savedUids}
          onChange={changeField}
          onInner={changeInner}
          onRules={(next, key) => edit(next, { key })}
          onPage={pageActions}
          onDelete={removeFieldByUid}
        />
      </div>

      <div class="qfb-visually-hidden" role="status" aria-live="polite">{live}</div>

      {dialog === 'preview' && <PreviewDialog config={config} doc={doc} onClose={() => setDialog(null)} />}
      {dialog === 'rules' && <RulesDialog config={config} doc={doc} errors={state.errors} onChange={(next, key) => edit(next, { key })} onClose={() => setDialog(null)} />}
      {dialog === 'history' && (
        <HistoryDialog
          config={config}
          dirty={dirty}
          onClose={() => setDialog(null)}
          onRestored={() => { leaving.current = true; window.location.reload(); }}
        />
      )}
    </div>
  );
}

function indexFields(doc) {
  const map = {};
  for (const page of doc.pages) {
    for (const row of page.rows) {
      for (const field of row.fields) {
        map[field.uid] = field;
      }
    }
  }
  return map;
}

function fieldIndexOnPage(doc, where) {
  let count = 0;
  for (let r = 0; r < where.row; r++) {
    count += doc.pages[where.page].rows[r].fields.length;
  }
  return count + where.index;
}
