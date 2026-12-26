import { useEffect, useRef, useState } from 'react';

import { phaseOf, progressLines } from '../lib/brewProgress.js';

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

      <svg className={`scene phase-${phase}`} viewBox="0 0 320 190" direction="ltr" aria-hidden="true" focusable="false">
        <defs>
          <clipPath id="scene-cone">
            <polygon points="129,82 191,82 171,118 149,118" />
          </clipPath>
          <clipPath id="scene-server">
            <rect x="135" y="123" width="50" height="46" rx="8" />
          </clipPath>
        </defs>

        {/* Counter */}
        <line className="scene-line" x1="12" y1="183" x2="308" y2="183" />

        {/* ── Grinder ─────────────────────────────── */}
        <g className="scene-grinder">
          <rect className="scene-body" x="36" y="72" width="38" height="70" rx="6" />
          <rect className="scene-window" x="42" y="82" width="26" height="22" rx="3" />
          <rect className="scene-body" x="40" y="142" width="30" height="40" rx="4" />
          <rect className="scene-body" x="32" y="66" width="46" height="8" rx="3" />
          <g className={`scene-handle${phase === 1 ? ' spinning' : ''}`}>
            <line className="scene-stroke" x1="55" y1="66" x2="55" y2="52" />
            <line className="scene-stroke" x1="55" y1="52" x2="80" y2="52" />
            <circle className="scene-knob" cx="80" cy="47" r="5" />
          </g>

          {/* Beans drop into the window when the profile is read, and are ground after. */}
          {phase === 1 &&
            [
              [48, 98],
              [56, 99],
              [63, 97],
              [52, 92],
              [60, 91],
            ].map(([x, y], index) => (
              <g key={index} className="scene-bean" style={{ animationDelay: `${index * 90}ms` }}>
                <ellipse cx={x} cy={y} rx="3.6" ry="2.6" />
                <line x1={x - 2} y1={y} x2={x + 2} y2={y} />
              </g>
            ))}
          {phase >= 2 && <rect className="scene-grounds" x="42" y="166" width="26" height="14" rx="2" />}
        </g>

        {/* ── Kettle ──────────────────────────────── */}
        <g className={`scene-kettle${pouring ? ' pouring' : ''}`}>
          <path className="scene-body" d="M232 92 L238 54 Q255 44 272 54 L278 92 Z" />
          <circle className="scene-knob" cx="255" cy="47" r="3" />
          <path className="scene-stroke" d="M276 60 Q298 64 279 86" />
          <path className="scene-stroke" d="M237 84 Q214 84 206 60 L196 54" />
        </g>
        {!pouring && (
          <g className="scene-steam">
            <path d="M247 38 q-4 -6 0 -12" />
            <path d="M255 36 q-4 -6 0 -12" style={{ animationDelay: '0.6s' }} />
            <path d="M263 38 q-4 -6 0 -12" style={{ animationDelay: '1.2s' }} />
          </g>
        )}
        {phase >= 1 && data.recommended_temp_c && (
          <text className="scene-label" x="255" y="108" textAnchor="middle">
            {data.recommended_temp_c}°
          </text>
        )}
        {pouring && <path className="scene-stream" d="M190 67 Q171 66 162 92" />}

        {/* ── Server, with what is in it ──────────── */}
        <g clipPath="url(#scene-server)">
          <rect className={`scene-coffee${pouring ? ' filling' : ''}`} x="135" y="123" width="50" height="46" />
          {iced &&
            phase >= 3 &&
            [
              [141, 153],
              [158, 156],
              [170, 150],
            ].map(([x, y], index) => (
              <rect
                key={index}
                className="scene-ice"
                x={x}
                y={y}
                width="11"
                height="11"
                rx="2"
                style={{ animationDelay: `${index * 140}ms` }}
              />
            ))}
        </g>
        <rect className="scene-glass" x="135" y="123" width="50" height="46" rx="8" />
        <path className="scene-stroke scene-thin" d="M185 132 q9 2 8 12 q-1 9 -8 10" />

        {/* Drips from the dripper into the server while it brews. */}
        {pouring && (
          <g className="scene-drips">
            <circle cx="160" cy="126" r="1.6" />
            <circle cx="160" cy="126" r="1.6" style={{ animationDelay: '0.45s' }} />
          </g>
        )}

        {/* ── Dripper ─────────────────────────────── */}
        <g clipPath="url(#scene-cone)">
          <rect className={`scene-grounds-bed${phase >= 2 ? ' full' : ''}`} x="129" y="104" width="62" height="14" />
          <rect className={`scene-water${pouring ? ' full' : ''}`} x="129" y="90" width="62" height="14" />
        </g>
        <polygon className="scene-glass" points="129,82 191,82 171,118 149,118" />
        <rect className="scene-body" x="141" y="118" width="38" height="5" rx="2" />

        {/* ── Scale ───────────────────────────────── */}
        <rect className="scene-body" x="118" y="169" width="84" height="13" rx="3" />
        <text className={`scene-readout${phase >= 3 ? ' on' : ''}`} x="160" y="179" textAnchor="middle">
          {scale}
        </text>
      </svg>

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
