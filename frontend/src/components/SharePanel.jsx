import { useEffect, useRef, useState } from 'react';

import { shareBrew, shareUrl, unshareBrew } from '../lib/api.js';

const NAME_MAX = 60;

/**
 * SharePanel
 * "انشر الوصفة": the owner names the recipe on screen and gets a link a friend
 * can open. Once a link exists the name can still be changed — the link stays
 * the same, so one already sent keeps working.
 *
 * Mounted with key={brewId} by App, so switching recipes starts it fresh.
 */
export default function SharePanel({ t, brewId, initialName, initialToken, onShared, onUnshared }) {
  const [name, setName] = useState(initialName ?? '');
  const [token, setToken] = useState(initialToken ?? null);
  const [savedName, setSavedName] = useState(initialName ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [copied, setCopied] = useState(false);
  const [confirming, setConfirming] = useState(false);

  const linkRef = useRef(null);
  const copiedTimer = useRef(null);

  // Never leave a timer running against an unmounted component.
  useEffect(() => () => clearTimeout(copiedTimer.current), []);

  // It can be renamed from the log while this panel is open.
  useEffect(() => {
    setName(initialName ?? '');
    setSavedName(initialName ?? '');
  }, [initialName]);

  const trimmed = name.trim();
  const link = token ? shareUrl(token) : '';
  const renamed = token !== null && trimmed !== savedName;

  async function handleSubmit(event) {
    event.preventDefault();

    if (trimmed === '' || trimmed.length > NAME_MAX) {
      setError(t.shareNameError);
      return;
    }

    setBusy(true);
    setError(null);

    try {
      const result = await shareBrew(brewId, trimmed);
      setToken(result.share_token);
      setName(result.name);
      setSavedName(result.name);
      onShared?.(result);
    } catch (failure) {
      setError(failure.message === 'VALIDATION' ? t.shareNameError : t.shareFailed);
    } finally {
      setBusy(false);
    }
  }

  async function handleUnshare() {
    setBusy(true);
    setError(null);

    try {
      await unshareBrew(brewId);
      setToken(null);
      setConfirming(false);
      onUnshared?.();
    } catch {
      setError(t.unshareFailed);
    } finally {
      setBusy(false);
    }
  }

  async function handleCopy() {
    try {
      await navigator.clipboard.writeText(link);
    } catch {
      // Clipboard API refused (older browser, or no permission): select the
      // text so a long-press or Ctrl+C still works.
      linkRef.current?.select();
      return;
    }

    setCopied(true);
    clearTimeout(copiedTimer.current);
    copiedTimer.current = setTimeout(() => setCopied(false), 2000);
  }

  async function handleSend() {
    try {
      await navigator.share({ title: savedName, text: savedName, url: link });
    } catch {
      // Closing the share sheet rejects too; there is nothing to report.
    }
  }

  // The native share sheet is what people expect on a phone (WhatsApp, etc.).
  const canSend = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

  return (
    <section className="panel share">
      <h2 className="panel-title">{t.shareTitle}</h2>
      <p className="hint share-hint">{t.shareHint}</p>

      <form className="share-form" onSubmit={handleSubmit} noValidate>
        <label className="field share-name">
          <span className="field-label">{t.shareNameLabel}</span>
          <input
            className="input"
            type="text"
            value={name}
            maxLength={NAME_MAX}
            placeholder={t.shareNamePlaceholder}
            onChange={(event) => setName(event.target.value)}
            autoComplete="off"
            enterKeyHint="done"
          />
        </label>

        {/* Once shared, the button only matters if the name changed. */}
        {(token === null || renamed) && (
          <button type="submit" className="btn btn-primary share-submit" disabled={busy}>
            {busy ? t.sharing : token === null ? t.shareCreate : t.shareRename}
          </button>
        )}
      </form>

      {error && <p className="error share-error">{error}</p>}

      {token && (
        <div className="share-link">
          <span className="field-label">{t.shareLinkLabel}</span>
          <div className="share-link-row">
            <input
              ref={linkRef}
              className="input share-link-input"
              type="text"
              value={link}
              readOnly
              dir="ltr"
              aria-label={t.shareLinkLabel}
              onFocus={(event) => event.target.select()}
            />
            <div className="share-actions">
              <button type="button" className="btn btn-outline btn-small" onClick={handleCopy}>
                {copied ? t.shareCopied : t.shareCopy}
              </button>
              {canSend && (
                <button type="button" className="btn btn-primary btn-small" onClick={handleSend}>
                  {t.shareSend}
                </button>
              )}
            </div>
          </div>

          {confirming ? (
            <div className="confirm-row">
              <span className="hint">{t.unshareWarning}</span>
              <button type="button" className="btn btn-danger btn-small" onClick={handleUnshare} disabled={busy}>
                {t.unshareConfirm}
              </button>
              <button type="button" className="btn btn-ghost btn-small" onClick={() => setConfirming(false)}>
                {t.cancel}
              </button>
            </div>
          ) : (
            <button type="button" className="link-button" onClick={() => setConfirming(true)}>
              {t.unshare}
            </button>
          )}
        </div>
      )}
    </section>
  );
}
