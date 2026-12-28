import { useEffect, useRef, useState } from 'react';

import RecipeForm from './components/RecipeForm.jsx';
import RecipeCard from './components/RecipeCard.jsx';
import FeedbackBar from './components/FeedbackBar.jsx';
import BrewTimer from './components/BrewTimer.jsx';
import BrewLog from './components/BrewLog.jsx';
import Footer from './components/Footer.jsx';
import AccessGate from './components/AccessGate.jsx';
import SharePanel from './components/SharePanel.jsx';
import InstallPanel from './components/InstallPanel.jsx';
import RecoveryPanel from './components/RecoveryPanel.jsx';
import SharedRecipe from './components/SharedRecipe.jsx';
import BrewScene from './components/BrewScene.jsx';
import TasteProfilePanel from './components/TasteProfilePanel.jsx';
import { newProgressId } from './lib/brewProgress.js';
import { readOfflineLog } from './lib/offlineLog.js';
import { formFromSavedSetup } from './lib/savedSetup.js';
import { initialTheme, applyTheme } from './lib/theme.js';
import { getAccessCode, clearAccessCode } from './lib/accessCode.js';

import { translations, LANGUAGES } from './i18n/translations.js';
import {
  generateRecipe,
  adjustRecipe,
  translateRecipe,
  recordFeedback,
  fetchBrews,
  fetchBrew,
  updateBrew,
  deleteBrew,
  checkHealth,
  watchProgress,
} from './lib/api.js';

/**
 * The token of a shared-recipe link (/r/<token>), or null on any other page.
 * Read once at load: the app has no client-side navigation, so the path cannot
 * change without a full page load.
 */
const SHARED_TOKEN = window.location.pathname.match(/^\/r\/([A-Za-z0-9]{24})\/?$/)?.[1] ?? null;

/**
 * App
 * Holds all state (useState only, per the brief) and wires the three stages
 * together: setup form -> AI recipe -> feedback adjustment.
 *
 * The Gemini key is not in this app at all — the browser calls the Laravel
 * backend, and the backend calls Gemini. See src/lib/api.js.
 */
export default function App() {
  // 'ar' is the default language, so the app opens in Arabic / RTL.
  const [lang, setLang] = useState('ar');

  // Starts from the user's stored choice, else the operating system preference.
  const [theme, setTheme] = useState(initialTheme);

  const [setup, setSetup] = useState({
    method: 'V60',
    roast: 'Medium',
    amountMl: '',
    taste: 'Balanced',
    // The user's beans — these drive the get_bean_profile tool on the backend.
    origin: 'Colombia',
    process: 'Washed',
    flavorNotes: '',
    grinder: 'Other',
    serve: 'Hot',
    // Optional overrides — empty means "assistant decides".
    coffeeGrams: '',
    iceGrams: '',
    // Optional, YYYY-MM-DD: adjusts the recipe for the age of the beans.
    roastedOn: '',
  });

  const [recipe, setRecipe] = useState(null);
  // Which language the displayed recipe was generated in. The recipe body is a
  // snapshot of model output, so toggling the UI language cannot retranslate it
  // — we track the mismatch and offer to regenerate instead.
  const [recipeLang, setRecipeLang] = useState(null);
  const [loading, setLoading] = useState(false); // initial generation
  const [adjusting, setAdjusting] = useState(false); // feedback loop
  const [translating, setTranslating] = useState(false); // language-switch rewrite
  const [satisfied, setSatisfied] = useState(false); // user pressed "perfect"
  const [errorCode, setErrorCode] = useState(null);
  // The agent's steps for the recipe being made, for the brew scene.
  const [progress, setProgress] = useState({ steps: [], data: {} });

  // null = still checking; otherwise the backend's /api/health answer.
  const [health, setHealth] = useState(null);
  const [online, setOnline] = useState(() => navigator.onLine);
  // The server has not answered for a few seconds: it may be starting up.
  const [connecting, setConnecting] = useState(false);

  // Brew log: the id of the recipe currently on screen, and the recent history.
  const [brewId, setBrewId] = useState(null);
  // Starts from the copy kept in this browser, so it shows at once and offline.
  const [brews, setBrews] = useState(readOfflineLog);
  // Changes when a recovery code switches logs, to reload the bean shelf.
  const [logVersion, setLogVersion] = useState(0);

  // The on-screen brew's name and share link, if its owner has shared it.
  const [brewName, setBrewName] = useState(null);
  const [shareToken, setShareToken] = useState(null);
  // The log row being reopened, so it can show progress and others wait.
  const [openingId, setOpeningId] = useState(null);
  const recipeRef = useRef(null);

  // { value, roaster } after a bag scan, so the shelf can offer to keep it. An object,
  // so scanning the same bag twice still counts as a new scan.
  const [scannedName, setScannedName] = useState(null);

  // Set when the backend requires an access code and we do not have a valid one.
  const [locked, setLocked] = useState(false);

  const t = translations[lang];
  const dir = LANGUAGES[lang].dir;

  // Keep the document in sync with the chosen language so the whole page flips.
  useEffect(() => {
    document.documentElement.lang = lang;
    document.documentElement.dir = dir;
  }, [lang, dir]);

  // Write the theme to <html data-theme> and remember the choice.
  useEffect(() => {
    applyTheme(theme);
  }, [theme]);

  // Ask the backend on mount whether it is reachable and has a key configured,
  // so setup problems surface immediately instead of on the first button press.
  useEffect(() => {
    // A shared link is public: it needs neither the access code nor a log.
    if (SHARED_TOKEN) return;

    // "/?open=<id>" — arriving from "open my recipes" after saving a shared
    // one. Opened through the normal owner-only path, so an id that is not
    // this browser's simply fails to open. The query is dropped straight away
    // so a refresh does not reopen it.
    const openId = new URLSearchParams(window.location.search).get('open');
    if (openId && /^\d{1,12}$/.test(openId)) {
      window.history.replaceState(null, '', '/');
      handleOpenBrew(Number(openId));
    }
    // Mount only; handleOpenBrew reads nothing that changes before this runs.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Reach the server on load, and again whenever the internet comes back. A
  // failed try repeats for a while, because a sleeping server needs a minute.
  useEffect(() => {
    if (SHARED_TOKEN) return undefined;

    let stopped = false;
    let retry;
    let slow;

    async function connect(triesLeft) {
      clearTimeout(slow);
      slow = setTimeout(setConnecting, 3000, true);

      const result = await checkHealth();
      if (stopped) return;

      if (result === null && navigator.onLine && triesLeft > 0) {
        retry = setTimeout(connect, 5000, triesLeft - 1);
        return;
      }

      clearTimeout(slow);
      setConnecting(false);
      setHealth(result ?? { ok: false, key_configured: false });

      // Lock the UI when the server wants a code and this browser has none.
      // A stored-but-wrong code is caught later, by a 401 from a real request.
      if (result?.access_required && getAccessCode() === '') setLocked(true);
      if (result) refreshLog();
    }

    function handleOnline() {
      setOnline(true);
      setHealth(null);
      setErrorCode(null);
      clearTimeout(retry);
      connect(12);
    }
    const handleOffline = () => setOnline(false);

    connect(12);
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);

    return () => {
      stopped = true;
      clearTimeout(retry);
      clearTimeout(slow);
      window.removeEventListener('online', handleOnline);
      window.removeEventListener('offline', handleOffline);
    };
  }, []);

  /**
   * Handle a rejected access code from any request: drop the stored value and
   * show the gate again rather than leaving the user with a dead button.
   */
  function handleErrorCode(code) {
    if (code === 'UNAUTHORIZED') {
      clearAccessCode();
      setLocked(true);
      return;
    }

    setErrorCode(code);
  }

  /**
   * Run one recipe request while following its steps for the brew scene.
   *
   * @param {(progressId: string) => Promise<object>} request
   */
  async function withProgress(request) {
    const progressId = newProgressId();
    setProgress({ steps: [], data: {} });
    const stop = watchProgress(progressId, setProgress);

    try {
      return await request(progressId);
    } finally {
      stop();
    }
  }

  /** Refresh the brew log after anything that changes it. */
  function refreshLog() {
    fetchBrews().then(setBrews);
  }

  /** Prefill the bean fields from a scanned bag photo. */
  function handleScanned(beans) {
    setSetup((current) => ({
      ...current,
      origin: beans.origin,
      process: beans.process,
      roast: beans.roast,
      flavorNotes: beans.flavor_notes || current.flavorNotes,
    }));
    setScannedName({ value: beans.bean_name ?? '', roaster: beans.roaster ?? '' });
  }

  const backendReady = health?.ok === true && health?.key_configured === true;

  // Setup banner: distinguish "backend not running" from "backend has no key".
  const setupCode =
    health === null
      ? null
      : health.ok === false
        ? 'API_UNREACHABLE'
        : !health.key_configured
          ? 'MISSING_KEY'
          : null;

  /**
   * Basic client-side guard before we spend an API call.
   * Blank is valid: the backend derives the volume from the dose, or from a
   * standard serving for the method.
   */
  function validAmount() {
    if (setup.amountMl === '' || setup.amountMl === null) return true;

    const amount = Number(setup.amountMl);
    return Number.isFinite(amount) && amount >= 20 && amount <= 2000;
  }

  async function handleGenerate() {
    if (!validAmount()) {
      setErrorCode('AMOUNT');
      return;
    }

    setLoading(true);
    setErrorCode(null);
    setSatisfied(false);

    try {
      const { recipe: result, brewId: id } = await withProgress((progressId) =>
        generateRecipe({
          language: lang,
          setup: { ...setup, amountMl: setup.amountMl === '' ? null : Number(setup.amountMl) },
          progressId,
        }),
      );
      showNewRecipe(result, id);
    } catch (error) {
      // api.js throws the backend's short code ('INVALID_KEY', 'RATE_LIMIT', …).
      handleErrorCode(error.message);
    } finally {
      setLoading(false);
    }
  }

  async function handleFeedback(kind) {
    // Every rating is recorded, including "perfect" — that is what teaches the
    // agent, via the get_brew_history tool, what this user's palate is like.
    await recordFeedback(brewId, kind);
    refreshLog();

    // "Perfect" needs no new recipe — just confirm and stop.
    if (kind === 'perfect') {
      setSatisfied(true);
      return;
    }

    setAdjusting(true);
    setErrorCode(null);
    setSatisfied(false);

    try {
      const { recipe: result, brewId: id } = await withProgress((progressId) =>
        adjustRecipe({
          language: lang,
          setup: { ...setup, amountMl: setup.amountMl === '' ? null : Number(setup.amountMl) },
          recipe,
          feedback: kind,
          progressId,
        }),
      );
      showNewRecipe(result, id);
    } catch (error) {
      handleErrorCode(error.message);
    } finally {
      setAdjusting(false);
    }
  }

  /**
   * Put a freshly generated or adjusted recipe on screen. It is a new brew in
   * the log, so it has no name or share link yet.
   */
  function showNewRecipe(result, id) {
    setRecipe(result);
    setRecipeLang(lang);
    setBrewId(id);
    setBrewName(null);
    setShareToken(null);
    refreshLog();
  }

  /**
   * Reopen a brew from the log: the recipe exactly as it was generated, and the
   * form put back to the settings that produced it, so "too sour" etc. adjust
   * the right recipe.
   */
  async function handleOpenBrew(id) {
    setOpeningId(id);
    setErrorCode(null);

    try {
      const brew = await fetchBrew(id);

      setRecipe(brew.recipe);
      // Null on brews saved before the language was stored: then no
      // translate prompt, rather than a wrong one.
      setRecipeLang(brew.language ?? null);
      setBrewId(brew.id);
      setBrewName(brew.name ?? null);
      setShareToken(brew.share_token ?? null);
      setSetup((current) => formFromSavedSetup(brew.setup, current));
      // Rating it again is allowed: they may brew it again and taste it again.
      setSatisfied(false);

      // The recipe renders above the log, so bring it into view.
      requestAnimationFrame(() => {
        recipeRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    } catch (error) {
      handleErrorCode(error.message);
    } finally {
      setOpeningId(null);
    }
  }

  /** Rename or pin a brew from the log. Throws, so the row can show why. */
  async function handleUpdateBrew(id, changes) {
    const result = await updateBrew(id, changes);
    if (id === brewId) setBrewName(result.name);
    refreshLog();
  }

  /** Take the recipe off the screen. */
  function clearRecipe() {
    setRecipe(null);
    setRecipeLang(null);
    setBrewId(null);
    setBrewName(null);
    setShareToken(null);
  }

  /** A recovery code switched this browser to another log. */
  function handleRestored() {
    clearRecipe();
    setScannedName(null);
    setLogVersion((version) => version + 1);
    refreshLog();
  }

  /** Delete a brew; if it is the one on screen, clear that too. */
  async function handleDeleteBrew(id) {
    await deleteBrew(id);

    if (id === brewId) clearRecipe();
    refreshLog();
  }

  /**
   * Translate the displayed recipe into the current language.
   * Keeps the brewing numbers identical — unlike handleGenerate, which asks the
   * model for a brand-new recipe that may differ slightly.
   */
  async function handleTranslate() {
    setTranslating(true);
    setErrorCode(null);

    try {
      const { recipe: result } = await translateRecipe({ language: lang, recipe });
      // Worked out in PHP, not text: kept from the original, which the
      // translate request does not carry.
      setRecipe({
        ...result,
        ...(recipe.roast_freshness ? { roast_freshness: recipe.roast_freshness } : {}),
        ...(recipe.taste_profile ? { taste_profile: recipe.taste_profile } : {}),
      });
      setRecipeLang(lang);
    } catch (error) {
      handleErrorCode(error.message);
    } finally {
      setTranslating(false);
    }
  }

  // The displayed recipe was written in a language the user is no longer reading.
  const languageMismatch = recipe !== null && recipeLang !== null && recipeLang !== lang;

  // Error text: 'AMOUNT' is our own validation, everything else comes from the API.
  const errorMessage =
    errorCode === 'AMOUNT' ? t.amountError : errorCode ? t.errors[errorCode] ?? t.errors.UNKNOWN : null;

  return (
    <div className="app">
      <header className="header">
        <div>
          <h1 className="brand">{t.appName}</h1>
          <p className="tagline">{t.tagline}</p>
        </div>
        <div className="header-actions">
          {/* Label and icon describe what the button switches TO. */}
          <button
            type="button"
            className="btn btn-ghost theme-toggle"
            onClick={() => setTheme((current) => (current === 'dark' ? 'light' : 'dark'))}
            aria-label={theme === 'dark' ? t.switchToLight : t.switchToDark}
            title={theme === 'dark' ? t.switchToLight : t.switchToDark}
          >
            {theme === 'dark' ? '☀' : '☾'}
          </button>

          <button
            type="button"
            className="btn btn-ghost lang-toggle"
            onClick={() => setLang((current) => (current === 'ar' ? 'en' : 'ar'))}
          >
            {LANGUAGES[lang].label}
          </button>
        </div>
      </header>

      <main className="main">
        {SHARED_TOKEN && <SharedRecipe t={t} token={SHARED_TOKEN} lang={lang} onLanguage={setLang} />}

        {/* Locked: nothing else is usable, so show only the gate. */}
        {locked && (
          <AccessGate
            t={t}
            onUnlocked={() => {
              setLocked(false);
              setErrorCode(null);
              refreshLog();
            }}
          />
        )}

        {!SHARED_TOKEN && !locked && (
          <>
            {/* Setup problem (backend down or key missing), not a user mistake. */}
            {online && setupCode && <p className="error">{t.errors[setupCode]}</p>}
            {!online && <p className="notice">{t.offline}</p>}
            {online && connecting && <p className="notice">{t.connecting}</p>}

        <RecipeForm
          t={t}
          lang={lang}
          scannedName={scannedName}
          shelfKey={`shelf-${logVersion}`}
          setup={setup}
          onChange={setSetup}
          onSubmit={handleGenerate}
          onScanned={handleScanned}
          loading={loading}
          canSubmit={backendReady}
        />

        {loading && <BrewScene t={t} steps={progress.steps} data={progress.data} iced={setup.serve === 'Iced'} />}

        {errorMessage && <p className="error">{errorMessage}</p>}

        {/* The recipe text is model output in the previous language; offer a
            regenerate rather than showing English labels around Arabic steps. */}
        {languageMismatch && (
          <div className="notice">
            <span>{t.languageMismatch}</span>
            <div className="notice-actions">
              {/* Translate keeps the numbers; regenerate asks for a fresh recipe. */}
              <button
                type="button"
                className="btn btn-primary btn-small"
                onClick={handleTranslate}
                disabled={loading || adjusting || translating}
              >
                {translating ? t.translating : t.translate}
              </button>
              <button
                type="button"
                className="btn btn-outline btn-small"
                onClick={handleGenerate}
                disabled={loading || adjusting || translating}
              >
                {loading ? t.generating : t.regenerate}
              </button>
            </div>
          </div>
        )}

        {recipe && (
          <>
            {/* Scroll target for a recipe reopened from the log. */}
            <div ref={recipeRef} className="scroll-anchor">
              <RecipeCard t={t} recipe={recipe} title={brewName} />
            </div>
            {/* Keyed by brew, so a new recipe starts its own clock. */}
            <BrewTimer key={`timer-${brewId}`} t={t} recipe={recipe} />
            <FeedbackBar t={t} onFeedback={handleFeedback} loading={adjusting} satisfied={satisfied} />
            {adjusting && (
              <BrewScene t={t} steps={progress.steps} data={progress.data} iced={setup.serve === 'Iced'} />
            )}

            {/* Only a logged brew can be shared: the link points at its row. */}
            {brewId && (
              <SharePanel
                key={brewId}
                t={t}
                brewId={brewId}
                initialName={brewName}
                initialToken={shareToken}
                onShared={(result) => {
                  setBrewName(result.name);
                  setShareToken(result.share_token);
                  refreshLog();
                }}
                onUnshared={() => {
                  setShareToken(null);
                  refreshLog();
                }}
              />
            )}
          </>
        )}

            <BrewLog
              t={t}
              lang={lang}
              brews={brews}
              activeId={brewId}
              openingId={openingId}
              onOpen={handleOpenBrew}
              onUpdate={handleUpdateBrew}
              onDelete={handleDeleteBrew}
            />

            {/* Reloads whenever a rating changes or the log is switched. */}
            <TasteProfilePanel
              t={t}
              refreshKey={`${logVersion}:${brews.map((brew) => brew.feedback ?? '').join(',')}`}
            />

            <RecoveryPanel t={t} connected={health?.ok === true} onRestored={handleRestored} />
            <InstallPanel t={t} />
          </>
        )}
      </main>

      <Footer t={t} />
    </div>
  );
}
