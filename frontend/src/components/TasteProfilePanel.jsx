import { useEffect, useState } from 'react';

import { fetchTasteProfile } from '../lib/api.js';
import {
  describeAdjustments,
  describeLeanings,
  describeTendencies,
  isLearningOn,
  setLearningOn,
} from '../lib/tasteProfile.js';

/**
 * TasteProfilePanel
 * What the app has learned from the user's ratings, what it now changes in
 * their recipes, and a switch to stop it. Reloads whenever a rating changes.
 *
 * @param {{t: object, refreshKey: string}} props
 */
export default function TasteProfilePanel({ t, refreshKey }) {
  const [profile, setProfile] = useState(null);
  const [learning, setLearning] = useState(isLearningOn);

  useEffect(() => {
    let current = true;
    fetchTasteProfile().then((result) => current && setProfile(result));
    return () => {
      current = false;
    };
  }, [refreshKey]);

  if (profile === null) return null;

  function toggle(event) {
    setLearning(event.target.checked);
    setLearningOn(event.target.checked);
  }

  const learned = profile.rated >= profile.needed;
  const feedbackLabel = {
    perfect: t.perfect,
    sour: t.tooSour,
    bitter: t.tooBitter,
    weak: t.tooWeak,
    strong: t.tooStrong,
  };
  const tendencies = describeTendencies(profile.overall, t);
  const leanings = describeLeanings(profile.overall, profile.lean, t);
  const overall = describeAdjustments(profile.overall, t);
  // Roasts whose own profile differs from the overall one.
  const roasts = profile.by_roast.filter(
    (roast) => roast.extraction !== profile.overall.extraction || roast.strength !== profile.overall.strength,
  );

  return (
    <section className="panel taste-panel">
      <h2 className="panel-title">{t.palate.title}</h2>
      <p className="hint taste-intro">{t.palate.intro}</p>

      <p className="taste-count">{t.palate.rated(profile.rated)}</p>
      {profile.rated > 0 && (
        <ul className="taste-counts">
          {['perfect', 'sour', 'bitter', 'weak', 'strong']
            .filter((kind) => profile.counts?.[kind])
            .map((kind) => (
              <li key={kind}>
                {feedbackLabel[kind]} <bdi>{profile.counts[kind]}</bdi>
              </li>
            ))}
        </ul>
      )}

      {!learned && (
        <>
          <div className="taste-meter" aria-hidden="true">
            <span style={{ width: `${(profile.rated / profile.needed) * 100}%` }} />
          </div>
          <p className="hint">{t.palate.toGo(profile.needed - profile.rated)}</p>
        </>
      )}

      {learned && (
        <div className={learning ? undefined : 'taste-muted'}>
          {/* "Landing well" only when nothing leans either way. */}
          {tendencies.length === 0 && roasts.length === 0 && leanings.length === 0 && <p>{t.palate.noPattern}</p>}
          {leanings.map((line) => (
            <p key={line} className="taste-tendency">
              {line}
            </p>
          ))}
          {tendencies.length === 0 && roasts.length === 0 && <p className="hint">{t.palate.why}</p>}
          {tendencies.map((line) => (
            <p key={line} className="taste-tendency">
              {line}
            </p>
          ))}

          {(overall.length > 0 || roasts.length > 0) && (
            <ul className="taste-applied">
              <li className="taste-applied-head">{t.palate.applied}</li>
              {overall.length > 0 && <li>{overall.join(' · ')}</li>}
              {roasts.map((roast) => {
                const changes = describeAdjustments(roast, t);
                return (
                  <li key={roast.scope}>
                    <strong>{t.palate.roastLine(t.roasts[roast.scope] ?? roast.scope)}</strong>{' '}
                    {changes.length ? changes.join(' · ') : t.palate.noPattern}
                  </li>
                );
              })}
            </ul>
          )}
        </div>
      )}

      <label className="taste-toggle">
        <input type="checkbox" checked={learning} onChange={toggle} />
        <span>{t.palate.toggle}</span>
      </label>
      {!learning && <p className="hint">{t.palate.off}</p>}
    </section>
  );
}
