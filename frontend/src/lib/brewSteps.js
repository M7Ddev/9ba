/**
 * brewSteps.js
 * ---------------------------------------------------------------------------
 * Turns a recipe's prose steps into a timeline the brew timer can follow.
 *
 * The steps are model output, so the wording varies: two steps may share a
 * timestamp, pours may be cumulative ("up to 180 ml") or not ("pour 60 ml"),
 * and weights of ice and coffee sit in the same sentences. Anything that cannot
 * be read with confidence is left out — the timer always shows the full step
 * text, so a missing headline is harmless and a wrong one is not.
 */

const TIME = String.raw`(\d{1,2}):(\d{2})`;
// "0:30 - Pour", "At 0:30 pour", "عند 0:30 صب".
const LEADING_TIME = new RegExp(String.raw`^[\s\[(*]*(?:(?:at|from|عند|من|في|الدقيقة)\s+)*${TIME}`, 'i');
const ANY_TIME = new RegExp(TIME, 'g');

const POUR = /\bpour|\badd\b[^.،,]*\bwater\b|صب|صُب|اسكب|أضف[^.،,]*ماء/i;
const UNIT = String.raw`(?:مل(?![\u0621-\u064A])|ملل|مليلتر|(?:جم|[جغ]رام(?:اً|ًا|ا)?)(?![\u0621-\u0652])|ml\b|g\b|grams?\b)`;
// A number followed by "of ice" / "من القهوة" is not water.
const NOT_WATER = String.raw`(?!\s*(?:of\s+)?(?:(?:medium|fine|coarse|fresh|finely|freshly|medium-ground|ground)[\s-]+)*(?:ice|coffee|grounds)\b)(?!\s*(?:من\s+)?(?:ال)?(?:ثلج|قهوة|بن)(?![\u0621-\u064A]))`;
const AMOUNT = String.raw`(\d+(?:\.\d+)?)\s*${UNIT}${NOT_WATER}`;
const GAP = String.raw`[^\d.،,;؛:()]{0,45}?`;

// Cumulative: what the scale should read when the pour ends.
const UNTIL = [
  new RegExp(String.raw`(?:\btotal(?:\s+of)?|المجموع|الإجمالي|إجمالي)${GAP}${AMOUNT}`, 'gi'),
  new RegExp(String.raw`${AMOUNT}\s*(?:in\s+)?total\b`, 'gi'),
  new RegExp(String.raw`(?:\bup to|\buntil|\breach(?:es|ing)?|\bto|حتى|إلى)(?![\u0621-\u064A])${GAP}${AMOUNT}`, 'gi'),
];
const PLAIN = new RegExp(AMOUNT, 'gi');

/** Arabic-Indic digits to Latin ones, so one set of patterns reads both. */
function latinDigits(text) {
  return String(text).replace(/[٠-٩]/g, (digit) => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit));
}

const toSeconds = (minutes, seconds) => Number(minutes) * 60 + Number(seconds);

/** The step's own "M:SS" in seconds, or null if it has none. */
export function parseStepTime(step) {
  const match = LEADING_TIME.exec(latinDigits(step));
  return match ? toSeconds(match[1], match[2]) : null;
}

/** "3:00", "2:30 - 3:00" -> the later time in seconds, or null. */
export function parseTotalTime(text) {
  const times = [...latinDigits(text ?? '').matchAll(ANY_TIME)].map((m) => toSeconds(m[1], m[2]));
  return times.length ? Math.max(...times) : null;
}

/**
 * The water a step says to pour.
 *
 * @param {string} step
 * @param {number} maxWater  Most water the recipe pours; more than that was
 *                           misread, so it is ignored.
 * @returns {{kind: 'until'|'add', amount: number}|null}
 */
export function parsePour(step, maxWater = Infinity) {
  const text = latinDigits(step);
  if (!POUR.test(text)) return null;

  // Throwing away rinse water is not a pour into the coffee.
  if (/\brinse\b|شطف|filter paper/i.test(text)) return null;

  const usable = (amount) => amount > 0 && amount <= maxWater * 1.05;

  for (const pattern of UNTIL) {
    const amounts = [...text.matchAll(pattern)].map((m) => Number(m[1])).filter(usable);
    if (amounts.length) return { kind: 'until', amount: Math.max(...amounts) };
  }

  // Two different plain amounts in one step: no telling which is the target.
  const plain = [...new Set([...text.matchAll(PLAIN)].map((m) => Number(m[1])).filter(usable))];
  return plain.length === 1 ? { kind: 'add', amount: plain[0] } : null;
}

/**
 * The timeline: steps grouped by when they start, in order.
 *
 * @returns {{
 *   phases: Array<{start: number, steps: string[], indices: number[], pour: object|null}>,
 *   end: number|null,
 * }} `end` is when the brew finishes, or null when the recipe does not say.
 */
export function buildTimeline(steps, totalTime, maxWater) {
  const byStart = new Map();

  steps.forEach((step, index) => {
    const start = parseStepTime(step);
    if (start === null) return;

    const phase = byStart.get(start) ?? { start, steps: [], indices: [], pour: null };
    phase.steps.push(step);
    phase.indices.push(index);
    phase.pour = parsePour(step, maxWater) ?? phase.pour;
    byStart.set(start, phase);
  });

  const phases = [...byStart.values()].sort((a, b) => a.start - b.start);
  const total = parseTotalTime(totalTime);
  const last = phases.at(-1)?.start ?? 0;

  return { phases, end: total !== null && total > last ? total : null };
}

/** The step text without its leading timestamp(s): the clock already shows it. */
export function stripTime(step) {
  return String(step)
    .replace(/^[\s\[(*]*(?:(?:at|from|عند|من|في|الدقيقة)\s+)*[\d٠-٩]{1,2}:[\d٠-٩]{2}(?:\s*[-–—]\s*[\d٠-٩]{1,2}:[\d٠-٩]{2})?[\s\])*]*[-–—:،,]?\s*/i, '');
}
