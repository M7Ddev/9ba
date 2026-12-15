import { useEffect, useState } from 'react';

import RecipeCard from './RecipeCard.jsx';
import BrewTimer from './BrewTimer.jsx';
import SaveToMine from './SaveToMine.jsx';
import { fetchShared, translateRecipe } from '../lib/api.js';

/**
 * SharedRecipe
 * What a friend sees when they open a /r/<token> link: the recipe, read-only,
 * with the brew timer — and a way into the app to make their own.
 *
 * The recipe opens in the language it was written in, by switching the UI to
 * it, because the prose is model output and cannot be relabelled. If the friend
 * switches language anyway, they are offered a translation that keeps every
 * number the same.
 */
export default function SharedRecipe({ t, token, lang, onLanguage }) {
  const [shared, setShared] = useState(null);
  const [recipe, setRecipe] = useState(null);
  const [recipeLang, setRecipeLang] = useState(null);
  const [errorCode, setErrorCode] = useState(null);
  const [translating, setTranslating] = useState(false);

  useEffect(() => {
    let cancelled = false;

    fetchShared(token)
      .then((result) => {
        if (cancelled) return;
        setShared(result);
        setRecipe(result.recipe);
        setRecipeLang(result.language);
        if (result.language) onLanguage(result.language);
      })
      .catch((error) => {
        if (!cancelled) setErrorCode(error.message);
      });

    return () => {
      cancelled = true;
    };
    // onLanguage is a stable setter; the token never changes on this page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [token]);

  async function handleTranslate() {
    setTranslating(true);
    try {
      const { recipe: result } = await translateRecipe({ language: lang, recipe });
      setRecipe(result);
      setRecipeLang(lang);
    } catch (error) {
      setErrorCode(error.message);
    } finally {
      setTranslating(false);
    }
  }

  if (errorCode && !recipe) {
    return (
      <>
        <p className="error">{t.errors[errorCode] ?? t.errors.UNKNOWN}</p>
        <MakeYourOwn t={t} />
      </>
    );
  }

  if (!shared) {
    return <p className="hint shared-loading">{t.sharedLoading}</p>;
  }

  const setup = shared.setup ?? {};
  // "Ethiopia · Natural · V60 · xBloom" — what the recipe was designed for.
  const madeFor = [
    t.origins[setup.origin] ?? setup.origin,
    t.processes[setup.process] ?? setup.process,
    t.roasts[setup.roast] ?? setup.roast,
    t.methods[setup.method] ?? setup.method,
    setup.grinder && setup.grinder !== 'Other' ? setup.grinder : null,
    setup.serve === 'Iced' ? `🧊 ${t.serves?.Iced ?? 'Iced'}` : null,
  ].filter(Boolean);

  const mismatch = recipeLang !== null && recipeLang !== lang;

  return (
    <>
      <section className="panel shared-intro">
        <p className="shared-kicker">{t.sharedHeading}</p>
        <h2 className="shared-name">{shared.name}</h2>
        {/* Each item isolated: adjacent Latin names ("V60", "xBloom") would
            otherwise form one left-to-right run and swap places in Arabic. */}
        <p className="shared-meta">
          {madeFor.flatMap((item, index) => [index > 0 ? ' · ' : null, <bdi key={item}>{item}</bdi>])}
        </p>
      </section>

      {mismatch && (
        <div className="notice">
          <span>{t.languageMismatch}</span>
          <div className="notice-actions">
            <button
              type="button"
              className="btn btn-primary btn-small"
              onClick={handleTranslate}
              disabled={translating}
            >
              {translating ? t.translating : t.translate}
            </button>
          </div>
        </div>
      )}

      {errorCode && <p className="error">{t.errors[errorCode] ?? t.errors.UNKNOWN}</p>}

      <RecipeCard t={t} recipe={recipe} title={shared.name} />
      <BrewTimer t={t} steps={recipe.steps} />
      {/* Only the grind number changes for another grinder; merging it in
          keeps a translation the friend already asked for. */}
      <SaveToMine
        t={t}
        token={token}
        initialGrinder={setup.grinder}
        onAdapted={(grindClicks) => setRecipe((current) => ({ ...current, grind_clicks: grindClicks }))}
      />
      <MakeYourOwn t={t} />
    </>
  );
}

function MakeYourOwn({ t }) {
  return (
    <section className="panel shared-cta">
      <p className="hint shared-cta-hint">{t.sharedCtaHint}</p>
      {/* A real link, not a state change: it drops the /r/ path, so a refresh
          or the back button behaves the way people expect. */}
      <a className="btn btn-primary btn-block shared-cta-link" href="/">
        {t.sharedCta}
      </a>
    </section>
  );
}
