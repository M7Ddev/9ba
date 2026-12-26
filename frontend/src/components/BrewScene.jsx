import { useEffect, useRef, useState } from 'react';

import { phaseOf, progressLines } from '../lib/brewProgress.js';
import BrewBar from './BrewBar.jsx';

/** Each phase stays on screen at least this long, so a burst of steps still reads as a sequence. */
const STEP_MS = 800;

/**
 * BrewScene
 * What the user watches while the agent works: a small brew bar that follows
 * the agent's real steps. Beans go into the grinder when the bean profile is
 * read, grounds fall into the dripper when the grinder is set, the scale reads
 * the dose (and ice drops in for an iced brew) when the ratio is worked out,
 * and the kettle pours and the server fills while the recipe is written.
 *
 * Under it, the same steps as a checklist with the real numbers, which is
 * what a screen reader announces. The drawing itself is decoration.
 *
 * @param {{t: object, steps: string[], data: object, iced: boolean}} props
 */
export default function BrewScene({ t, steps, data, iced }) {
  const target = phaseOf(steps);
  const [phase, setPhase] = useState(0);
  const rootRef = useRef(null);

  // Walk towards the reported phase one step at a time.
  useEffect(() => {
    if (phase >= target) return undefined;
    const timer = setTimeout(() => setPhase((current) => current + 1), STEP_MS);
    return () => clearTimeout(timer);
  }, [phase, target]);

  // Bring it into view: it appears below the button that started it.
  useEffect(() => {
    rootRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' });
  }, []);

  const pouring = phase >= 4;
  const scale =
    phase >= 4 && (data.brew_water_ml ?? data.water_ml)
      ? `${data.brew_water_ml ?? data.water_ml} ${t.grams}`
      : phase >= 3 && data.coffee_grams
        ? `${data.coffee_grams} ${t.grams}`
        : `0.0 ${t.grams}`;

  return (
    <section ref={rootRef} className="panel brew-scene" aria-busy="true">
      <h2 className="panel-title">{t.progressTitle}</h2>

      <BrewBar
        grinder={phase === 1 ? 'grinding' : phase >= 2 ? 'ground' : 'idle'}
        grounds={phase >= 2}
        pouring={pouring}
        steam={!pouring}
        water={pouring ? 1 : 0}
        coffee={pouring ? 0.8 : 0}
        coffeeMs={9000}
        ice={iced && phase >= 3 ? 3 : 0}
        dripping={pouring}
        scale={scale}
        scaleOn={phase >= 3}
        temp={phase >= 1 && data.recommended_temp_c ? `${data.recommended_temp_c}°` : undefined}
      />

      <ol className="progress-steps" role="status" aria-live="polite">
        {progressLines(phase, data, t).map((line) => (
          <li key={line.key} className={`progress-step ${line.state}`}>
            <span className="progress-mark" aria-hidden="true">
              {line.state === 'done' ? '✓' : ''}
            </span>
            <span className="progress-label">{line.label}</span>
            {line.detail && <bdi className="progress-detail">{line.detail}</bdi>}
          </li>
        ))}
      </ol>
    </section>
  );
}
