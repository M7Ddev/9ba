import { useEffect, useMemo, useRef, useState } from 'react';

import { isMuted, keepScreenOn, playCue, rememberMuted, unlockSound } from '../lib/brewCues.js';
import { buildTimeline, stripTime } from '../lib/brewSteps.js';
import { stageAt } from '../lib/brewStage.js';
import BrewBar from './BrewBar.jsx';

/**
 * How long to keep going after the last step of a recipe that does not say when
 * it ends, so a forgotten timer does not hold the screen on all day.
 */
const TRAILING_SECONDS = 180;

/** Format seconds as "M:SS". */
function formatTime(totalSeconds) {
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;

  return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

/**
 * BrewTimer
 * Walks through the recipe while you brew: what to pour now in large text, how
 * long until the next step, and a sound or vibration when it arrives.
 *
 * No AI and no network. The steps already start with timestamps, and
 * lib/brewSteps.js reads those and the pour amounts out of them.
 */
export default function BrewTimer({ t, recipe }) {
  const { steps } = recipe;

  // Milliseconds brewed before the current run, and when that run started.
  // Measured off the clock rather than counted in ticks: phones slow a hidden
  // page's timers right down, and the brew does not slow down with them.
  const [banked, setBanked] = useState(0);
  const [startedAt, setStartedAt] = useState(null);
  const [now, setNow] = useState(0);
  const [done, setDone] = useState(false);
  const [muted, setMuted] = useState(isMuted);
  const cuedPhase = useRef(-1);

  const { phases, end } = useMemo(
    () =>
      buildTimeline(
        recipe.steps,
        recipe.total_time,
        // Iced: water_ml includes the ice, which is never poured.
        (recipe.ice_grams > 0 && recipe.brew_water_ml) || recipe.water_ml || Infinity,
      ),
    [recipe],
  );

  const running = startedAt !== null;
  const elapsedMs = banked + (running ? Math.max(0, now - startedAt) : 0);
  const elapsed = Math.floor(elapsedMs / 1000);
  const begun = elapsedMs > 0 || running;

  // The last phase whose time has come. (findLastIndex is missing on iOS 15.3
  // and older.)
  const phaseIndex = phases.filter((phase) => phase.start <= elapsed).length - 1;
  const phase = phases[phaseIndex] ?? null;
  const next = phases[phaseIndex + 1] ?? null;
  const nextAt = next?.start ?? end;
  const untilNext = nextAt !== null ? Math.max(0, nextAt - elapsed) : null;

  useEffect(() => {
    if (!running) return undefined;

    const id = setInterval(() => setNow(Date.now()), 250);
    return () => clearInterval(id);
  }, [running]);

  useEffect(() => (running ? keepScreenOn() : undefined), [running]);

  // Announce each step once, as it arrives.
  useEffect(() => {
    if (!running || phaseIndex < 0 || cuedPhase.current === phaseIndex) return;
    cuedPhase.current = phaseIndex;
    playCue('step', muted);
  }, [running, phaseIndex, muted]);

  // Stop at the end of the brew.
  useEffect(() => {
    if (!running || phases.length === 0) return;

    const stopAt = end ?? phases[phases.length - 1].start + TRAILING_SECONDS;
    if (elapsed < stopAt) return;

    setBanked(stopAt * 1000);
    setStartedAt(null);
    setDone(true);
    if (end !== null) playCue('done', muted);
  }, [running, elapsed, end, phases, muted]);

  function toggle() {
    if (running) {
      setBanked(elapsedMs);
      setStartedAt(null);
      return;
    }

    unlockSound();
    const time = Date.now();
    setNow(time);
    setStartedAt(time);
  }

  function reset() {
    setStartedAt(null);
    setBanked(0);
    setDone(false);
    cuedPhase.current = -1;
  }

  function toggleMuted() {
    setMuted(!muted);
    rememberMuted(!muted);
  }

  // What the brew bar shows right now. Recomputed on every tick, from the
  // same clock as the timer, so pausing freezes it where it is.
  const stage = stageAt(phases, elapsedMs / 1000, phaseIndex);
  const iced = recipe.ice_grams > 0;
  const lifted = done || stage.swirling;

  /** "Pour to 120 ml". */
  function pourText(pour) {
    return (
      <>
        {pour.kind === 'until' ? t.pourUntil : t.pourAmount} <bdi>{`${pour.amount} ${t.ml}`}</bdi>
      </>
    );
  }

  return (
    <section className="panel timer">
      <div className="timer-title-row">
        <h2 className="panel-title">{t.timerTitle}</h2>
        <button type="button" className="btn btn-ghost btn-small" onClick={toggleMuted}>
          {muted ? `🔕 ${t.soundOff}` : `🔔 ${t.soundOn}`}
        </button>
      </div>

      <div className="timer-head">
        <span className="timer-clock" dir="ltr">
          {formatTime(elapsed)}
        </span>

        <div className="timer-actions">
          {!done && (
            <button type="button" className="btn btn-primary" onClick={toggle}>
              {running ? t.pause : begun ? t.resume : t.start}
            </button>
          )}
          <button type="button" className="btn btn-ghost" onClick={reset} disabled={!begun}>
            {t.reset}
          </button>
        </div>
      </div>

      {/* The same moment, drawn: ice in, the kettle pouring, the cone
          draining, the server filling. Decoration; the text below says it. */}
      <div className="timer-scene">
        <BrewBar
          grinder={null}
          dripper={!lifted}
          grounds
          pouring={running && stage.pouring}
          steam={begun && !done}
          water={done ? 0 : stage.inCone / 100}
          coffee={done ? 0.85 : stage.total ? (stage.brewed / stage.total) * 0.85 : 0}
          coffeeMs={400}
          ice={iced && begun ? 3 : 0}
          dripping={begun && !done && stage.dripping}
          swirling={!done && stage.swirling}
          cupSteam={done && !iced}
          scale={`${Math.round(stage.poured)} ${t.grams}`}
          scaleOn={begun}
          temp={recipe.water_temp_c ? `${recipe.water_temp_c}°` : undefined}
          paused={begun && !running && !done}
        />
      </div>

      {/* The instruction in force right now, readable from arm's length. */}
      {begun && (phase || done) && (
        <div className="timer-now">
          <div aria-live="polite">
            {done ? (
              <p className="timer-now-main">{t.timerDone}</p>
            ) : (
              <>
                {phase.pour && <p className="timer-now-main">{pourText(phase.pour)}</p>}
                {phase.steps.map((step, index) => (
                  <p key={index} className={phase.pour ? 'timer-now-detail' : 'timer-now-detail timer-now-lead'}>
                    <bdi>{stripTime(step)}</bdi>
                  </p>
                ))}
              </>
            )}
          </div>

          {!done && untilNext !== null && (
            <>
              <div className="timer-bar" aria-hidden="true">
                <span
                  style={{
                    width: `${Math.min(100, ((elapsedMs / 1000 - phase.start) / (nextAt - phase.start)) * 100)}%`,
                  }}
                />
              </div>
              <p className={`timer-next${untilNext <= 5 ? ' timer-next-soon' : ''}`}>
                {next ? t.nextStepIn : t.finishIn} <bdi dir="ltr">{formatTime(untilNext)}</bdi>
                {next?.pour && <> — {pourText(next.pour)}</>}
              </p>
            </>
          )}
        </div>
      )}

      <ol className="steps timer-steps">
        {steps.map((step, index) => (
          <li key={index} className={begun && !done && phase?.indices.includes(index) ? 'step-active' : undefined}>
            {/* The recipe can be in the other language from the page. */}
            <bdi>{step}</bdi>
          </li>
        ))}
      </ol>
    </section>
  );
}
