/**
 * BrewBar
 * The drawing shared by the loading scene and the brew timer: a grinder, a
 * kettle, a dripper on a server, and a scale. It draws whatever it is told;
 * BrewScene and BrewTimer decide what that is.
 *
 * Decoration only (aria-hidden): both callers say the same thing in text.
 *
 * @param {object} props
 * @param {'idle'|'beans'|'grinding'|'ground'|null} props.grinder  null hides it.
 * @param {boolean} props.dripper      The dripper sits on the server.
 * @param {boolean} props.grounds      Coffee bed in the dripper.
 * @param {boolean} props.pouring      Kettle tipped, water streaming.
 * @param {boolean} props.steam        Kettle steaming.
 * @param {number}  props.water        Water standing in the dripper, 0–1.
 * @param {number}  props.coffee       Coffee in the server, 0–1.
 * @param {number}  props.coffeeMs     How long a change of `coffee` takes to show.
 * @param {number}  props.ice          Ice cubes in the server, 0–3.
 * @param {boolean} props.dripping
 * @param {boolean} props.swirling     The server swirled.
 * @param {boolean} props.cupSteam     Steam over a finished hot brew.
 * @param {string}  props.scale        Scale readout.
 * @param {boolean} props.scaleOn
 * @param {string}  [props.temp]       Shown under the kettle.
 * @param {boolean} [props.paused]     Freeze every animation.
 */
export default function BrewBar({
  grinder,
  dripper = true,
  grounds,
  pouring,
  steam,
  water,
  coffee,
  coffeeMs,
  ice,
  dripping,
  swirling,
  cupSteam,
  scale,
  scaleOn,
  temp,
  paused,
}) {
  const fill = (value) => ({ transform: `scaleY(${Math.max(0, Math.min(1, value))})` });

  return (
    <svg
      className={`scene${paused ? ' paused' : ''}${grinder === null ? ' no-grinder' : ''}`}
      viewBox={grinder === null ? '100 0 220 190' : '0 0 320 190'}
      direction="ltr"
      aria-hidden="true"
      focusable="false"
    >
      <defs>
        <clipPath id="scene-cone">
          <polygon points="129,82 191,82 171,118 149,118" />
        </clipPath>
        <clipPath id="scene-server">
          <rect x="135" y="123" width="50" height="46" rx="8" />
        </clipPath>
      </defs>

      <line className="scene-line" x1={grinder === null ? 104 : 12} y1="183" x2="308" y2="183" />

      {/* ── Grinder ─────────────────────────────── */}
      {grinder !== null && (
        <g className="scene-grinder">
          <rect className="scene-body" x="36" y="72" width="38" height="70" rx="6" />
          <rect className="scene-window" x="42" y="82" width="26" height="22" rx="3" />
          <rect className="scene-body" x="40" y="142" width="30" height="40" rx="4" />
          <rect className="scene-body" x="32" y="66" width="46" height="8" rx="3" />
          <g className={`scene-handle${grinder === 'grinding' ? ' spinning' : ''}`}>
            <line className="scene-stroke" x1="55" y1="66" x2="55" y2="52" />
            <line className="scene-stroke" x1="55" y1="52" x2="80" y2="52" />
            <circle className="scene-knob" cx="80" cy="47" r="5" />
          </g>
          {(grinder === 'beans' || grinder === 'grinding') &&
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
          {grinder === 'ground' && <rect className="scene-grounds" x="42" y="166" width="26" height="14" rx="2" />}
        </g>
      )}

      {/* ── Kettle ──────────────────────────────── */}
      <g className={`scene-kettle${pouring ? ' pouring' : ''}`}>
        <path className="scene-body" d="M232 92 L238 54 Q255 44 272 54 L278 92 Z" />
        <circle className="scene-knob" cx="255" cy="47" r="3" />
        <path className="scene-stroke" d="M276 60 Q298 64 279 86" />
        <path className="scene-stroke" d="M237 84 Q214 84 206 60 L196 54" />
      </g>
      {steam && !pouring && (
        <g className="scene-steam">
          <path d="M247 38 q-4 -6 0 -12" />
          <path d="M255 36 q-4 -6 0 -12" style={{ animationDelay: '0.6s' }} />
          <path d="M263 38 q-4 -6 0 -12" style={{ animationDelay: '1.2s' }} />
        </g>
      )}
      {temp && (
        <text className="scene-label" x="255" y="108" textAnchor="middle">
          {temp}
        </text>
      )}
      {pouring && <path className="scene-stream" d="M190 67 Q171 66 162 92" />}

      {/* ── Server, with what is in it ──────────── */}
      <g className={`scene-server${swirling ? ' swirling' : ''}`}>
        <g clipPath="url(#scene-server)">
          <rect
            className="scene-coffee"
            x="135"
            y="123"
            width="50"
            height="46"
            style={{ ...fill(coffee), transitionDuration: `${coffeeMs}ms` }}
          />
          {[
            [141, 153],
            [158, 156],
            [170, 150],
          ]
            .slice(0, ice)
            .map(([x, y], index) => (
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
      </g>
      {cupSteam && (
        <g className="scene-steam">
          <path d="M152 116 q-4 -6 0 -12" />
          <path d="M160 114 q-4 -6 0 -12" style={{ animationDelay: '0.6s' }} />
          <path d="M168 116 q-4 -6 0 -12" style={{ animationDelay: '1.2s' }} />
        </g>
      )}

      {dripping && (
        <g className="scene-drips">
          <circle cx="160" cy="126" r="1.6" />
          <circle cx="160" cy="126" r="1.6" style={{ animationDelay: '0.45s' }} />
        </g>
      )}

      {/* ── Dripper (lifted off to swirl and serve) ── */}
      {dripper && (
        <g className="scene-dripper">
          <g clipPath="url(#scene-cone)">
            <rect className={`scene-grounds-bed${grounds ? ' full' : ''}`} x="129" y="104" width="62" height="14" />
            <rect className="scene-water" x="129" y="90" width="62" height="14" style={fill(water)} />
          </g>
          <polygon className="scene-glass" points="129,82 191,82 171,118 149,118" />
          <rect className="scene-body" x="141" y="118" width="38" height="5" rx="2" />
        </g>
      )}

      {/* ── Scale ───────────────────────────────── */}
      <rect className="scene-body" x="118" y="169" width="84" height="13" rx="3" />
      <text className={`scene-readout${scaleOn ? ' on' : ''}`} x="160" y="179" textAnchor="middle">
        {scale}
      </text>
    </svg>
  );
}
