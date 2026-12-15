import { useState } from 'react';

import { GRINDERS } from '../i18n/translations.js';
import { saveShared } from '../lib/api.js';

/**
 * SaveToMine
 * On a shared recipe: keep it in your own log, with the grind setting worked
 * out for the grinder you actually own. The server does the arithmetic with the
 * same tables as a fresh recipe — no AI call, so it costs no quota.
 *
 * Saving again (say, after picking another grinder) updates the same copy.
 */
// The grinder this browser last saved a recipe for — most likely the one its
// owner actually has, so the next shared recipe starts there instead of on the
// sender's grinder. Not personal data, and losing it costs one dropdown pick.
const MY_GRINDER_KEY = 'brewmaster.my_grinder';

function rememberedGrinder() {
  try {
    const stored = localStorage.getItem(MY_GRINDER_KEY);
    return GRINDERS.includes(stored) ? stored : null;
  } catch {
    return null; // Storage blocked (private mode): just use the default.
  }
}

export default function SaveToMine({ t, token, initialGrinder, onAdapted }) {
  const [grinder, setGrinder] = useState(() => rememberedGrinder() ?? initialGrinder ?? 'Other');
  const [savedFor, setSavedFor] = useState(null);
  const [brewId, setBrewId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [errorCode, setErrorCode] = useState(null);

  async function handleSave(event) {
    event.preventDefault();
    setSaving(true);
    setErrorCode(null);
    try {
      const result = await saveShared(token, grinder);
      setBrewId(result.brew_id);
      setSavedFor(grinder);
      try {
        localStorage.setItem(MY_GRINDER_KEY, grinder);
      } catch {
        // Not remembering it is harmless.
      }
      onAdapted(result.recipe.grind_clicks ?? '');
    } catch (error) {
      setErrorCode(error.message);
    } finally {
      setSaving(false);
    }
  }

  const upToDate = savedFor !== null && savedFor === grinder;

  return (
    <section className="panel save-mine">
      <h2 className="panel-title">{t.saveMineTitle}</h2>
      <p className="hint">{t.saveMineHint}</p>

      <form className="save-mine-form" onSubmit={handleSave}>
        <label className="field">
          <span className="field-label">{t.saveMineGrinder}</span>
          <select className="input" value={grinder} onChange={(event) => setGrinder(event.target.value)}>
            {GRINDERS.map((option) => (
              <option key={option} value={option}>
                {option === 'Other' ? t.grinderOther : option}
              </option>
            ))}
          </select>
        </label>

        <button type="submit" className="btn btn-primary save-mine-submit" disabled={saving || upToDate}>
          {saving ? t.saving : savedFor === null ? t.saveMine : upToDate ? t.saveMineDone : t.saveMineUpdate}
        </button>
      </form>

      {errorCode && <p className="error">{t.errors[errorCode] ?? t.errors.UNKNOWN}</p>}

      {brewId !== null && (
        <p className="save-mine-done" role="status">
          <span>{t.saveMineSaved}</span>{' '}
          {/* A real link: the main app opens this brew from ?open=, and
              dropping the /r/ path makes refresh and back behave normally. */}
          <a href={`/?open=${brewId}`}>{t.saveMineOpen}</a>
        </p>
      )}
    </section>
  );
}
