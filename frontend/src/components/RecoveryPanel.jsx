import { useEffect, useState } from 'react';

import { createRecoveryCode, hasRecoveryCode, restoreFromCode } from '../lib/api.js';
import { ANONYMOUS, getClientId } from '../lib/clientId.js';

/**
 * RecoveryPanel
 * Make a code that brings your recipes and bean shelf back on another phone,
 * or enter one. The server keeps only a hash, so a code is shown once.
 *
 * @param {boolean} props.connected  Whether the server is answering.
 * @param {() => void} props.onRestored  This browser now has another log.
 */
export default function RecoveryPanel({ t, connected, onRestored }) {
  // null = still asking, or could not ask.
  const [exists, setExists] = useState(null);
  const [code, setCode] = useState(null);
  const [copied, setCopied] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [entering, setEntering] = useState(false);
  const [typed, setTyped] = useState('');
  const [restored, setRestored] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  useEffect(() => {
    if (!connected) return;
    hasRecoveryCode().then((answer) => {
      if (answer !== null) setExists(answer);
    });
  }, [connected]);

  // Storage is blocked, so there is nothing of this person's own to recover.
  if (getClientId() === ANONYMOUS) return null;

  async function run(work) {
    setBusy(true);
    setError(null);
    try {
      await work();
    } catch (failure) {
      setError(t.errors[failure.message] ?? t.errors.UNKNOWN);
      // Made on another phone in the meantime: offer to replace it instead.
      if (failure.message === 'CODE_EXISTS') setExists(true);
    } finally {
      setBusy(false);
    }
  }

  const create = (replace) =>
    run(async () => {
      setCode(await createRecoveryCode(replace));
      setExists(true);
      setConfirming(false);
      setCopied(false);
      setRestored(null);
    });

  function handleRestore(event) {
    event.preventDefault();
    if (typed.trim() === '') return;

    run(async () => {
      const result = await restoreFromCode(typed);
      setRestored(result);
      setExists(true);
      setCode(null);
      setEntering(false);
      setTyped('');
      onRestored();
    });
  }

  async function handleCopy() {
    try {
      await navigator.clipboard.writeText(code);
      setCopied(true);
    } catch {
      // Refused: the code is selectable text, so it can still be copied.
    }
  }

  return (
    <section className="panel recovery">
      <h2 className="panel-title">{t.recoveryTitle}</h2>
      <p className="hint panel-hint">{t.recoveryHint}</p>

      {restored && (
        <p className="recovery-done" role="status">
          {t.recoveryDone(restored.recipes, restored.beans)}
        </p>
      )}

      {code && (
        <div className="recovery-code-box">
          <p className="recovery-code" dir="ltr">
            {code}
          </p>
          <p className="hint hint-warn">{t.recoverySaveNow}</p>
          <button type="button" className="btn btn-primary btn-small" onClick={handleCopy}>
            {copied ? t.shareCopied : t.recoveryCopy}
          </button>
        </div>
      )}

      {confirming ? (
        <div className="confirm-row">
          <span className="hint">{t.recoveryReplaceWarning}</span>
          <button type="button" className="btn btn-danger btn-small" onClick={() => create(true)} disabled={busy}>
            {t.recoveryReplaceConfirm}
          </button>
          <button type="button" className="btn btn-ghost btn-small" onClick={() => setConfirming(false)}>
            {t.cancel}
          </button>
        </div>
      ) : (
        // Until the server has said, "create" might be the wrong thing to offer.
        !entering &&
        exists !== null && (
          <div className="recovery-actions">
            {exists
              ? !code && (
                  <>
                    <p className="hint recovery-exists">{t.recoveryExists}</p>
                    <button type="button" className="btn btn-outline btn-small" onClick={() => setConfirming(true)}>
                      {t.recoveryReplace}
                    </button>
                  </>
                )
              : (
                  <button type="button" className="btn btn-primary" onClick={() => create(false)} disabled={busy}>
                    {t.recoveryCreate}
                  </button>
                )}
            <button type="button" className="btn btn-ghost btn-small" onClick={() => setEntering(true)}>
              {t.recoveryHaveCode}
            </button>
          </div>
        )
      )}

      {entering && (
        <form className="log-rename" onSubmit={handleRestore} noValidate>
          <input
            className="input recovery-input"
            type="text"
            dir="ltr"
            value={typed}
            maxLength={60}
            placeholder="SABA-XXXX-XXXX-XXXX"
            aria-label={t.recoveryEnterLabel}
            autoComplete="off"
            autoCapitalize="characters"
            spellCheck={false}
            enterKeyHint="done"
            onChange={(event) => setTyped(event.target.value)}
          />
          <button type="submit" className="btn btn-primary btn-small" disabled={busy || typed.trim() === ''}>
            {t.recoveryRestore}
          </button>
          <button
            type="button"
            className="btn btn-ghost btn-small"
            onClick={() => {
              setEntering(false);
              setError(null);
            }}
          >
            {t.cancel}
          </button>
        </form>
      )}

      {error && <p className="error share-error">{error}</p>}
    </section>
  );
}
