/**
 * grindLabel.js
 * ---------------------------------------------------------------------------
 * The backend writes the grinder setting as "22-28 clicks" or "38-46 on the
 * dial". Translated here rather than there, so recipes saved before this — and
 * shared ones opened in the other language — read correctly too.
 */

/**
 * @returns {{range: string, unit: string}|null} null when the text is not in
 *   the backend's format, in which case show it as it is.
 */
export function parseGrindLabel(label, t) {
  const match = /^\s*(\d+(?:\.\d+)?)\s*[-–]\s*(\d+(?:\.\d+)?)\s+(clicks?|on the dial)\s*$/i.exec(label ?? '');
  if (!match) return null;

  const [, min, max, unit] = match;
  if (unit.toLowerCase() === 'on the dial') return { range: `${min}-${max}`, unit: t.grindOnDial };

  // Arabic counts 3-10 with the plural and 11 upwards with the singular.
  return { range: `${min}-${max}`, unit: Number(max) <= 10 ? t.grindClicksFew : t.grindClicks };
}
