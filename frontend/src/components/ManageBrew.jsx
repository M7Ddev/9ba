import { useState } from 'react';

const NAME_MAX = 60;

/**
 * ManageBrew
 * Rename and delete, opened under one row of the log. Naming a recipe here does
 * not share it.
 */
export default function ManageBrew({ t, brew, onUpdate, onDelete, onClose }) {
  const [name, setName] = useState(brew.name ?? '');
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function run(work) {
    setBusy(true);
    setError(null);
    try {
      await work();
      onClose();
    } catch (failure) {
      setError(failure.message === 'VALIDATION' ? t.shareNameError : t.errors[failure.message] ?? t.errors.UNKNOWN);
      setBusy(false);
    }
  }

  function handleRename(event) {
    event.preventDefault();
    if (name.trim() === '') {
      setError(t.shareNameError);
      return;
    }
    run(() => onUpdate(brew.id, { name: name.trim() }));
  }

  return (
    <div className="log-manage-panel">
      <form className="log-rename" onSubmit={handleRename} noValidate>
        <input
          className="input"
          type="text"
          value={name}
          maxLength={NAME_MAX}
          placeholder={t.shareNamePlaceholder}
          aria-label={t.shareNameLabel}
          autoComplete="off"
          enterKeyHint="done"
          onChange={(event) => setName(event.target.value)}
        />
        <button type="submit" className="btn btn-outline btn-small" disabled={busy}>
          {t.saveName}
        </button>
      </form>

      {confirming ? (
        <div className="confirm-row">
          <span className="hint">{brew.shared ? t.deleteWarningShared : t.deleteWarning}</span>
          <button
            type="button"
            className="btn btn-danger btn-small"
            onClick={() => run(() => onDelete(brew.id))}
            disabled={busy}
          >
            {t.deleteConfirm}
          </button>
          <button type="button" className="btn btn-ghost btn-small" onClick={() => setConfirming(false)}>
            {t.cancel}
          </button>
        </div>
      ) : (
        <button type="button" className="link-button link-danger" onClick={() => setConfirming(true)}>
          {t.deleteRecipe}
        </button>
      )}

      {error && <p className="error">{error}</p>}
    </div>
  );
}
