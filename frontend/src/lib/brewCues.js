/**
 * brewCues.js
 * ---------------------------------------------------------------------------
 * Getting someone's attention while their hands are busy: sound, vibration and
 * a screen that stays on. Every part is optional — a browser without one of
 * them just goes without, and the timer itself never depends on any.
 */

const MUTE_KEY = 'brewmaster.timer_muted';

export function isMuted() {
  try {
    return localStorage.getItem(MUTE_KEY) === '1';
  } catch {
    return false;
  }
}

export function rememberMuted(muted) {
  try {
    localStorage.setItem(MUTE_KEY, muted ? '1' : '0');
  } catch {
    // Storage blocked: the choice lasts until the page closes.
  }
}

let audio = null;

/**
 * Must be called from a tap: browsers only let sound start from one, and the
 * beeps come later, from a timer.
 */
export function unlockSound() {
  try {
    const Context = window.AudioContext ?? window.webkitAudioContext;
    if (!Context) return;
    audio ??= new Context();
    if (audio.state !== 'running') audio.resume().catch(() => {});
  } catch {
    audio = null;
  }
}

function beep(at, frequency, length) {
  const oscillator = audio.createOscillator();
  const gain = audio.createGain();
  oscillator.frequency.value = frequency;
  // Ramped, not switched: a hard edge clicks.
  gain.gain.setValueAtTime(0.0001, at);
  gain.gain.exponentialRampToValueAtTime(0.4, at + 0.02);
  gain.gain.exponentialRampToValueAtTime(0.0001, at + length);
  oscillator.connect(gain).connect(audio.destination);
  oscillator.start(at);
  oscillator.stop(at + length);
}

/** @param {'step'|'done'} kind */
export function playCue(kind, muted) {
  const done = kind === 'done';

  // Vibration stays on when muted: that is how people brew in a quiet house.
  // iPhones do not support it.
  try {
    navigator.vibrate?.(done ? [200, 100, 200, 100, 400] : [250, 100, 250]);
  } catch {
    // Not allowed here.
  }

  if (muted || !audio) return;

  try {
    // iOS suspends audio when the page is hidden.
    if (audio.state !== 'running') audio.resume().catch(() => {});
    const now = audio.currentTime + 0.05;
    const notes = done ? [660, 880, 1100] : [880, 880];
    notes.forEach((note, index) => beep(now + index * 0.22, note, 0.18));
  } catch {
    // No sound is better than a broken timer.
  }
}

/**
 * Keep the screen on. Returns a function that lets it sleep again.
 *
 * The browser drops the lock whenever the page is hidden, so it is taken again
 * each time the page comes back.
 */
export function keepScreenOn() {
  let lock = null;
  let released = false;

  async function acquire() {
    if (released || document.visibilityState !== 'visible') return;
    try {
      const taken = await navigator.wakeLock?.request('screen');
      if (released) taken?.release().catch(() => {});
      else lock = taken ?? null;
    } catch {
      // Refused (battery saver, for one).
    }
  }

  acquire();
  document.addEventListener('visibilitychange', acquire);

  return () => {
    released = true;
    document.removeEventListener('visibilitychange', acquire);
    lock?.release().catch(() => {});
  };
}
