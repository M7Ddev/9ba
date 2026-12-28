import { useEffect, useState } from 'react';

import { deleteBean, fetchBeans, saveBean, updateBean } from '../lib/api.js';

const LABEL_MAX = 60;

/** Today as YYYY-MM-DD where the user is, not in UTC. */
function today() {
  const date = new Date();
  date.setMinutes(date.getMinutes() - date.getTimezoneOffset());
  return date.toISOString().slice(0, 10);
}

/** "12 days ago" for a YYYY-MM-DD date. */
function daysAgo(roastedOn, lang) {
  const days = Math.round((Date.parse(today()) - Date.parse(roastedOn)) / 86_400_000);
  return new Intl.RelativeTimeFormat(lang === 'ar' ? 'ar-u-nu-latn' : 'en', { numeric: 'auto' }).format(-days, 'day');
}

/**
 * BeanShelf
 * Bags the user has entered once. Tapping one fills the bean fields, so a bag
 * is photographed (a Gemini request) only the first time.
 *
 * Lives inside the recipe <form>, so it uses no <form> of its own and every
 * button is type="button".
 */
export default function BeanShelf({ t, lang, setup, onChange, scannedName }) {
  const [beans, setBeans] = useState([]);
  const [pickedId, setPickedId] = useState(null);
  // null = closed; otherwise { id: null for a new bag, label, roaster, roastedOn }.
  const [editor, setEditor] = useState(null);
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  useEffect(() => {
    fetchBeans().then(setBeans);
  }, []);

  // A bag was just scanned: offer to keep it, with its name already filled in.
  useEffect(() => {
    if (scannedName === null) return;
    setPickedId(null);
    setEditor({
      id: null,
      label: scannedName.value.slice(0, LABEL_MAX),
      roaster: scannedName.roaster.slice(0, LABEL_MAX),
      roastedOn: setup.roastedOn ?? '',
    });
  }, [scannedName]);

  // A bag counts as picked only while the form still describes it.
  const picked =
    beans.find(
      (bean) =>
        bean.id === pickedId &&
        bean.origin === setup.origin &&
        bean.process === setup.process &&
        bean.roast === setup.roast &&
        bean.flavor_notes === setup.flavorNotes,
    ) ?? null;

  function pick(bean) {
    setPickedId(bean.id);
    setEditor(null);
    setConfirming(false);
    setError(null);
    onChange({
      ...setup,
      origin: bean.origin,
      process: bean.process,
      roast: bean.roast,
      flavorNotes: bean.flavor_notes,
      roastedOn: bean.roasted_on ?? '',
    });
  }

  function openEditor(values) {
    setError(null);
    setConfirming(false);
    setEditor(values);
  }

  function closeEditor() {
    setError(null);
    setEditor(null);
  }

  /** Run one change against the server, with the shared busy/error handling. */
  async function run(work) {
    setBusy(true);
    setError(null);
    try {
      await work();
    } catch (failure) {
      setError(failure.message === 'VALIDATION' ? t.beanInvalid : t.errors[failure.message] ?? t.errors.UNKNOWN);
    } finally {
      setBusy(false);
    }
  }

  function save() {
    if (busy) return;

    const label = editor.label.trim();
    if (label === '') {
      setError(t.beanNameError);
      return;
    }

    run(async () => {
      const details = { label, roaster: editor.roaster.trim(), roasted_on: editor.roastedOn || null };

      if (editor.id === null) {
        const bean = await saveBean({
          ...details,
          origin: setup.origin,
          process: setup.process,
          roast: setup.roast,
          flavor_notes: setup.flavorNotes,
        });
        setBeans((current) => [bean, ...current]);
        // Also takes the notes as the server tidied them, so the two match.
        pick(bean);
      } else {
        const bean = await updateBean(editor.id, details);
        setBeans((current) => current.map((other) => (other.id === bean.id ? bean : other)));
        setEditor(null);
        // A corrected roast date counts for the next recipe too.
        if (bean.id === pickedId) onChange({ ...setup, roastedOn: bean.roasted_on ?? '' });
      }
    });
  }

  function remove() {
    run(async () => {
      await deleteBean(picked.id);
      setBeans((current) => current.filter((bean) => bean.id !== picked.id));
      setPickedId(null);
      setConfirming(false);
    });
  }

  // Enter would otherwise submit the recipe form and spend Gemini requests.
  function handleKeyDown(event) {
    if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
      event.preventDefault();
      save();
    }
  }

  return (
    <div className="shelf">
      <span className="field-label">{t.shelfTitle}</span>

      <div className="shelf-chips">
        {beans.map((bean) => (
          <button
            key={bean.id}
            type="button"
            className={`chip${picked?.id === bean.id ? ' chip-on' : ''}`}
            aria-pressed={picked?.id === bean.id}
            onClick={() => pick(bean)}
            disabled={busy}
          >
            <bdi>{bean.label}</bdi>
          </button>
        ))}

        {editor === null && (
          <button
            type="button"
            className="chip chip-add"
            onClick={() => openEditor({ id: null, label: '', roaster: '', roastedOn: setup.roastedOn ?? '' })}
          >
            + {t.shelfAdd}
          </button>
        )}
      </div>

      {beans.length === 0 && editor === null && <p className="hint">{t.shelfHint}</p>}

      {picked && editor === null && (
        <div className="shelf-picked">
          <span className="shelf-age">
            {picked.roaster && (
              <>
                <bdi>{picked.roaster}</bdi>
                {' · '}
              </>
            )}
            {picked.roasted_on ? `${t.roasted} ${daysAgo(picked.roasted_on, lang)}` : t.roastUnknown}
          </span>
          {confirming ? (
            <>
              <button type="button" className="btn btn-danger btn-small" onClick={remove} disabled={busy}>
                {t.confirmRemove}
              </button>
              <button type="button" className="btn btn-ghost btn-small" onClick={() => setConfirming(false)}>
                {t.cancel}
              </button>
            </>
          ) : (
            <>
              <button
                type="button"
                className="btn btn-ghost btn-small"
                onClick={() =>
                  openEditor({
                    id: picked.id,
                    label: picked.label,
                    roaster: picked.roaster ?? '',
                    roastedOn: picked.roasted_on ?? '',
                  })
                }
              >
                {t.edit}
              </button>
              <button type="button" className="btn btn-ghost btn-small" onClick={() => setConfirming(true)}>
                {t.remove}
              </button>
            </>
          )}
        </div>
      )}

      {editor !== null && (
        <div className="shelf-editor" onKeyDown={handleKeyDown}>
          {editor.id === null && <p className="hint shelf-editor-hint">{t.shelfAddHint}</p>}

          <label className="field">
            <span className="field-label">{t.beanName}</span>
            <input
              className="input"
              type="text"
              value={editor.label}
              maxLength={LABEL_MAX}
              placeholder={t.beanNamePlaceholder}
              autoComplete="off"
              onChange={(event) => setEditor({ ...editor, label: event.target.value })}
            />
          </label>

          <label className="field">
            <span className="field-label">{t.roaster}</span>
            <input
              className="input"
              type="text"
              value={editor.roaster}
              maxLength={LABEL_MAX}
              autoComplete="off"
              onChange={(event) => setEditor({ ...editor, roaster: event.target.value })}
            />
          </label>

          <label className="field">
            <span className="field-label">{t.roastDate}</span>
            <input
              className="input"
              type="date"
              value={editor.roastedOn}
              max={today()}
              onChange={(event) => setEditor({ ...editor, roastedOn: event.target.value })}
            />
          </label>

          <div className="shelf-editor-actions">
            <button type="button" className="btn btn-primary btn-small" onClick={save} disabled={busy}>
              {busy ? t.saving : t.save}
            </button>
            <button type="button" className="btn btn-ghost btn-small" onClick={closeEditor}>
              {t.cancel}
            </button>
          </div>
        </div>
      )}

      {error && <p className="error shelf-error">{error}</p>}
    </div>
  );
}
