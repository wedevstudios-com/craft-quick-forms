import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { t } from '../i18n.js';
import { drag } from '../drag.js';
import { canPlace, onScreen, stepTarget } from '../model.js';

/**
 * One page of the form: its rows of fields, with places to drop fields between and beside them while something is
 * dragged, and the list of pages above.
 */
export function Canvas(props) {
  const { config, doc, page, selected, moving, onPage, onAddPage, onEndMove } = props;
  const [dragging, setDragging] = useState(null);
  const canvas = useRef(null);
  useEffect(() => drag.subscribe(setDragging), []);

  // A click anywhere else puts a moving field down where it is.
  useEffect(() => {
    if (!moving) {
      return undefined;
    }
    const onDown = (event) => {
      if (!event.target.closest(`[data-card="${moving.uid}"]`)) {
        onEndMove(true);
      }
    };
    document.addEventListener('mousedown', onDown);
    return () => document.removeEventListener('mousedown', onDown);
  }, [moving, onEndMove]);

  const current = doc.pages[page];

  return (
    <section class={`qfb-canvas${dragging ? ' is-dragging' : ''}`} aria-labelledby="qfb-canvas-title" ref={canvas}>
      <h2 id="qfb-canvas-title" class="qfb-visually-hidden">{t('Form')}</h2>
      <nav class="qfb-pages" aria-label={t('Pages')}>
        <ul>
          {doc.pages.map((item, index) => (
            <li key={item.uid}>
              <button
                type="button"
                class={`qfb-page${index === page ? ' is-current' : ''}${props.errors[`page:${item.uid}.label`] ? ' has-error' : ''}`}
                aria-current={index === page ? 'true' : undefined}
                onClick={() => onPage(index)}
                onDragOver={(event) => { if (dragging?.kind === 'field' && index !== page) { event.preventDefault(); onPage(index); } }}
              >
                <span class="qfb-page__num">{index + 1}</span> {item.label || t('Page {num}', { num: index + 1 })}
              </button>
            </li>
          ))}
          <li>
            <button type="button" class="qfb-page qfb-page--add" onClick={onAddPage}>+ {t('Add a page')}</button>
          </li>
        </ul>
      </nav>

      {moving && (
        <p class="qfb-moving" aria-hidden="true">
          {t('Moving “{label}”: arrow keys move it, Enter puts it down, Escape puts it back.', { label: fieldLabel(doc, moving.uid) })}
        </p>
      )}

      <div class="qfb-rows">
        {current.rows.length === 0 && (
          <DropZone kind="empty" at={{ page, row: 0, newRow: true }} {...props} dragging={dragging}>
            {t('This page has no fields yet. Choose a field type, or drag one here.')}
          </DropZone>
        )}
        {current.rows.map((row, r) => (
          <div key={row.uid}>
            <DropZone kind="gap" at={{ page, row: r, newRow: true }} {...props} dragging={dragging} />
            <div class="qfb-row" role="list" aria-label={t('Row {num}', { num: r + 1 })}>
              {row.fields.map((field, index) => (
                <div class="qfb-row__item" role="listitem" key={field.uid}>
                  <DropZone kind="side" at={{ page, row: r, index }} {...props} dragging={dragging} />
                  <FieldCard {...props} field={field} where={{ page, row: r, index }} isSelected={selected?.kind === 'field' && selected.uid === field.uid} />
                  {index === row.fields.length - 1 && <DropZone kind="side" at={{ page, row: r, index: index + 1 }} {...props} dragging={dragging} />}
                </div>
              ))}
            </div>
          </div>
        ))}
        {current.rows.length > 0 && <DropZone kind="gap" at={{ page, row: current.rows.length, newRow: true }} {...props} dragging={dragging} />}
      </div>
    </section>
  );
}

function fieldLabel(doc, uid) {
  for (const page of doc.pages) {
    for (const row of page.rows) {
      const field = row.fields.find((item) => item.uid === uid);
      if (field) {
        return field.label || field.handle;
      }
    }
  }
  return '';
}

/** A place to drop what's dragged. Only drawn as a target while something is dragged. */
function DropZone({ kind, at, doc, config, dragging, onMoveTo, onAddAt, children }) {
  const [over, setOver] = useState(false);
  const allowed = dragging && canPlace(doc, dragging.kind === 'field' ? dragging.uid : null, at, config.limits.perRow);
  const accept = (event) => {
    if (allowed) {
      event.preventDefault();
      event.dataTransfer.dropEffect = 'move';
      setOver(true);
    }
  };
  const drop = (event) => {
    event.preventDefault();
    setOver(false);
    const item = drag.current;
    drag.end();
    if (!item || !allowed) {
      return;
    }
    if (item.kind === 'type') {
      onAddAt(item.type, at);
    } else {
      onMoveTo(item.uid, at);
    }
  };
  return (
    <div
      class={`qfb-drop qfb-drop--${kind}${allowed ? ' is-allowed' : ''}${over ? ' is-over' : ''}`}
      onDragOver={accept}
      onDragEnter={accept}
      onDragLeave={() => setOver(false)}
      onDrop={drop}
    >
      {children}
    </div>
  );
}

/** What a field looks like on the form, roughly. Only a picture: it's hidden from screen readers. */
function Sample({ field }) {
  const settings = field.settings ?? {};
  switch (field.type) {
    case 'textarea':
      return <span class="qfb-sample qfb-sample--box qfb-sample--tall" />;
    case 'dropdown':
      return <span class="qfb-sample qfb-sample--box qfb-sample--select">{settings.placeholder || settings.options?.[0]?.label || ''}</span>;
    case 'radios':
    case 'checkboxes': {
      const options = settings.options ?? [];
      const mark = field.type === 'radios' ? '○' : '☐';
      return (
        <span class="qfb-sample qfb-sample--choices">
          {options.slice(0, 4).map((option) => <span key={option.value}>{option.selected ? (field.type === 'radios' ? '◉' : '☑') : mark} {option.label}</span>)}
          {options.length > 4 && <span>{t('+ {count} more', { count: options.length - 4 })}</span>}
        </span>
      );
    }
    case 'scale': {
      const from = Number(settings.from ?? 1);
      const to = Number(settings.to ?? 5);
      const points = Array.from({ length: Math.max(0, to - from + 1) }, (_, i) => from + i);
      return (
        <span class="qfb-sample qfb-sample--scale">
          {settings.lowLabel && <span class="qfb-sample__end">{settings.lowLabel}</span>}
          {settings.style === 'stars' ? <span aria-hidden="true">{'☆'.repeat(points.length)}</span> : points.map((point) => <span key={point} class="qfb-sample__point">{point}</span>)}
          {settings.highLabel && <span class="qfb-sample__end">{settings.highLabel}</span>}
        </span>
      );
    }
    case 'consent':
      return <span class="qfb-sample qfb-sample--choices"><span>☐ {settings.text}</span></span>;
    case 'heading':
    case 'hidden':
      return null;
    case 'calculation':
      return <span class="qfb-sample qfb-sample--code">= {String(settings.formula ?? '').slice(0, 80)}</span>;
    case 'payment':
      return <span class="qfb-sample qfb-sample--code">¤ {settings.amountFrom === 'fixed' ? `${settings.amount ?? ''} ` : ''}{settings.currency ?? ''}</span>;
    case 'group':
    case 'repeater':
    case 'table':
      return (
        <span class="qfb-sample qfb-sample--choices">
          {(settings.fields ?? []).slice(0, 4).map((inner) => <span key={inner.uid}>▫ {inner.label || inner.handle}</span>)}
          {(settings.fields ?? []).length > 4 && <span>{t('+ {count} more', { count: settings.fields.length - 4 })}</span>}
        </span>
      );
    case 'paragraph':
      return <span class="qfb-sample qfb-sample--text">{String(settings.text ?? '').slice(0, 160)}</span>;
    case 'file':
      return <span class="qfb-sample qfb-sample--box qfb-sample--file">⇪ {String(settings.extensions ?? '').slice(0, 80)}</span>;
    case 'signature':
      return <span class="qfb-sample qfb-sample--box qfb-sample--tall qfb-sample--signature">{settings.allowDrawing === false ? '' : '✍'}</span>;
    default:
      return <span class="qfb-sample qfb-sample--box">{settings.placeholder ?? ''}</span>;
  }
}

function FieldCard(props) {
  const { field, where, isSelected, moving, config, doc, errors, onSelect, onOpen, onStep, onStartMove, onEndMove, onDelete, onDuplicate } = props;
  const isMoving = moving?.uid === field.uid;
  const type = config.types[field.type];
  const locked = !config.advanced && config.advancedTypes.includes(field.type);
  const innerUids = (field.settings?.fields ?? []).map((inner) => `${inner.uid}.`);
  const fieldErrors = Object.entries(errors).filter(([key]) => key.startsWith(`${field.uid}.`) || innerUids.some((prefix) => key.startsWith(prefix)));
  const conditional = (doc.rules ?? []).some((rule) => rule.target === 'field' && rule.of === field.uid);
  const label = field.label || field.handle;
  const id = `qfb-card-${field.uid}`;

  const onKeyDown = (event) => {
    const arrows = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right', PageUp: 'pageUp', PageDown: 'pageDown' };
    if (isMoving) {
      if (arrows[event.key]) {
        event.preventDefault();
        onStep(field.uid, onScreen(arrows[event.key]));
      } else if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        onEndMove(true);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        onEndMove(false);
      } else if (event.key === 'Tab') {
        onEndMove(true);
      }
      return;
    }
    const mod = event.metaKey || event.ctrlKey;
    if (event.altKey && arrows[event.key]) {
      event.preventDefault();
      onStep(field.uid, onScreen(arrows[event.key]));
    } else if (event.key === 'Enter') {
      event.preventDefault();
      onOpen(field.uid);
    } else if ((event.key === 'm' || event.key === 'M') && !mod && !event.altKey) {
      event.preventDefault();
      onStartMove(field.uid);
    } else if ((event.key === 'Delete' || event.key === 'Backspace') && !locked) {
      event.preventDefault();
      onDelete(field.uid);
    } else if (mod && (event.key === 'd' || event.key === 'D') && !locked) {
      event.preventDefault();
      onDuplicate(field.uid);
    }
  };

  return (
    <div
      class={`qfb-card${isSelected ? ' is-selected' : ''}${isMoving ? ' is-moving' : ''}${fieldErrors.length > 0 ? ' has-error' : ''}`}
      data-card={field.uid}
      draggable={!moving}
      onDragStart={(event) => drag.start(event, { kind: 'field', uid: field.uid })}
      onDragEnd={() => drag.end()}
    >
      <span class="qfb-card__grip" aria-hidden="true" title={t('Drag to move')}>⠿</span>
      <div class="qfb-card__body">
        <button
          type="button"
          id={id}
          class="qfb-card__select"
          aria-pressed={isSelected ? 'true' : 'false'}
          aria-describedby={`${id}-meta`}
          aria-keyshortcuts="Enter M Delete Alt+ArrowUp Alt+ArrowDown Alt+ArrowLeft Alt+ArrowRight"
          onClick={() => onSelect(field.uid)}
          onKeyDown={onKeyDown}
        >
          <span class={field.type === 'heading' ? 'qfb-card__heading' : 'qfb-card__label'}>{label}</span>
          {field.required && <span class="qfb-required" aria-hidden="true"> *</span>}
        </button>
        <span aria-hidden="true"><Sample field={field} /></span>
        <p class="qfb-card__meta" id={`${id}-meta`}>
          <span class="qfb-tag">{type?.name ?? field.type}</span>
          {type?.hasValue !== false && <span class="qfb-tag qfb-tag--code">{field.handle}</span>}
          {field.required && <span class="qfb-tag">{t('Required')}</span>}
          {field.hideLabel && <span class="qfb-tag">{t('Label hidden')}</span>}
          {conditional && <span class="qfb-tag qfb-tag--logic">{t('Shows on conditions')}</span>}
          {locked && <span class="qfb-tag">{t('Advanced')}</span>}
          {fieldErrors.length > 0 && <span class="qfb-card__error">{fieldErrors.map(([, message]) => message).join(' ')}</span>}
        </p>
      </div>
      <FieldMenu {...props} label={label} where={where} locked={locked} doc={doc} />
    </div>
  );
}

/** The field's actions, as a menu: everything dragging does, and more, by keyboard. */
function FieldMenu({ field, label, locked, doc, page, config, onStep, onStartMove, onDuplicate, onDelete, onMoveToPage }) {
  const [open, setOpen] = useState(false);
  const button = useRef(null);
  const menu = useRef(null);
  const can = (direction) => stepTarget(doc, field.uid, onScreen(direction), config.limits.perRow) !== null;
  const items = [
    { label: t('Move with the keyboard'), hint: 'M', run: () => onStartMove(field.uid) },
    { label: t('Move up'), hint: 'Alt+↑', run: () => onStep(field.uid, 'up'), disabled: !can('up') },
    { label: t('Move down'), hint: 'Alt+↓', run: () => onStep(field.uid, 'down'), disabled: !can('down') },
    { label: t('Move left'), hint: 'Alt+←', run: () => onStep(field.uid, onScreen('left')), disabled: !can('left') },
    { label: t('Move right'), hint: 'Alt+→', run: () => onStep(field.uid, onScreen('right')), disabled: !can('right') },
    ...doc.pages.map((item, index) => (index === page ? null : {
      label: t('Move to page {num}: {name}', { num: index + 1, name: item.label || t('Page {num}', { num: index + 1 }) }),
      run: () => onMoveToPage(field.uid, index),
    })).filter(Boolean),
    ...(locked ? [] : [
      { label: t('Duplicate'), hint: '⌘D', run: () => onDuplicate(field.uid), separator: true },
      { label: t('Delete'), hint: '⌫', run: () => onDelete(field.uid), danger: true },
    ]),
  ];

  useLayoutEffect(() => {
    if (open) {
      menu.current?.querySelector('button:not([disabled])')?.focus();
    }
  }, [open]);

  const close = (refocus = true) => {
    setOpen(false);
    if (refocus) {
      button.current?.focus();
    }
  };

  const onKeyDown = (event) => {
    const buttons = [...menu.current.querySelectorAll('button:not([disabled])')];
    const at = buttons.indexOf(document.activeElement);
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      const next = (at + (event.key === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length;
      buttons[next]?.focus();
    } else if (event.key === 'Home' || event.key === 'End') {
      event.preventDefault();
      buttons[event.key === 'Home' ? 0 : buttons.length - 1]?.focus();
    } else if (event.key === 'Escape') {
      event.preventDefault();
      close();
    } else if (event.key === 'Tab') {
      close(false);
    }
  };

  return (
    <div class="qfb-menu">
      <button
        type="button"
        ref={button}
        class="qfb-menu__button"
        aria-haspopup="menu"
        aria-expanded={open ? 'true' : 'false'}
        aria-label={t('Actions for “{label}”', { label })}
        onClick={() => setOpen(!open)}
      >
        ⋯
      </button>
      {open && (
        <ul class="qfb-menu__list" role="menu" aria-label={t('Actions for “{label}”', { label })} ref={menu} onKeyDown={onKeyDown}
          onFocusOut={(event) => { if (!menu.current?.contains(event.relatedTarget) && event.relatedTarget !== button.current) { setOpen(false); } }}>
          {items.map((item) => (
            <li role="none" key={item.label} class={item.separator ? 'has-separator' : ''}>
              <button
                type="button"
                role="menuitem"
                tabIndex={-1}
                class={item.danger ? 'is-danger' : ''}
                disabled={item.disabled}
                onClick={() => { setOpen(false); item.run(); }}
              >
                <span>{item.label}</span>
                {item.hint && <kbd aria-hidden="true">{item.hint}</kbd>}
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
