import { useState } from 'react';

import ManageBrew from './ManageBrew.jsx';

// Enough to see recent brews at a glance; the rest is one tap away.
const COLLAPSED_COUNT = 10;

/**
 * BrewLog
 * The user's recipe book. Every recipe they generated is here and reopens with
 * its exact numbers and settings — and the ratings are what `get_brew_history`
 * aggregates when the agent pre-corrects a new recipe.
 */
export default function BrewLog({ t, lang, brews, activeId, openingId, onOpen, onUpdate, onDelete }) {
  const [expanded, setExpanded] = useState(false);
  // The row whose rename/delete controls are open.
  const [managingId, setManagingId] = useState(null);
  const [error, setError] = useState(null);

  async function toggleFavourite(brew) {
    setError(null);
    try {
      await onUpdate(brew.id, { favourite: !brew.favourite });
    } catch (failure) {
      setError(t.errors[failure.message] ?? t.errors.UNKNOWN);
    }
  }

  if (brews.length === 0) return null;

  const feedbackLabel = {
    sour: t.tooSour,
    bitter: t.tooBitter,
    weak: t.tooWeak,
    strong: t.tooStrong,
    perfect: t.perfect,
  };

  // Latin digits even in Arabic, to match every other number in the app.
  const dateFormat = new Intl.DateTimeFormat(lang === 'ar' ? 'ar-u-nu-latn' : 'en', {
    day: 'numeric',
    month: 'short',
  });

  const visible = expanded ? brews : brews.slice(0, COLLAPSED_COUNT);

  return (
    <section className="panel">
      <h2 className="panel-title">{t.logTitle}</h2>
      <p className="hint">
        {t.logOpenHint} {t.logHint}
      </p>

      <ul className="log">
        {visible.map((brew) => {
          const origin = t.origins[brew.origin] ?? brew.origin;
          const method = t.methods[brew.method] ?? brew.method;
          const title = brew.name || `${origin} · ${method}`;
          const opening = openingId === brew.id;
          const date = brew.brewed_at ? dateFormat.format(new Date(brew.brewed_at)) : null;

          return (
            <li key={brew.id} className="log-item">
              <button
                type="button"
                className={`log-star${brew.favourite ? ' log-star-on' : ''}`}
                onClick={() => toggleFavourite(brew)}
                aria-pressed={brew.favourite}
                aria-label={`${t.favourite}: ${title}`}
                title={t.favourite}
              >
                {brew.favourite ? '★' : '☆'}
              </button>

              <button
                type="button"
                className={`log-row log-open${activeId === brew.id ? ' log-row-active' : ''}`}
                onClick={() => onOpen(brew.id)}
                disabled={openingId !== null}
                aria-current={activeId === brew.id ? 'true' : undefined}
                aria-label={`${t.logOpen}: ${title}`}
              >
                <span className="log-main">
                  <span className="log-title">
                    {/* A shared recipe has a name; otherwise describe it. */}
                    {title}
                  </span>
                  <span className="log-sub">
                    {/* Each piece isolated in its own <bdi>: Arabic words,
                        Latin digits and unit labels otherwise reorder across
                        each other ("18.2" ending up away from its "جم"). */}
                    {[
                      brew.name ? <bdi key="what">{`${origin} · ${method}`}</bdi> : null,
                      // Each quantity isolated separately. One run forced to
                      // LTR does not work: the browser still reads "جم / 300مل"
                      // as a single right-to-left run inside it and reverses it.
                      brew.coffee_grams != null ? (
                        <span key="dose">
                          <bdi>{`${brew.coffee_grams} ${t.grams}`}</bdi> /{' '}
                          <bdi>{`${brew.water_ml} ${t.ml}`}</bdi>
                        </span>
                      ) : null,
                      date ? <bdi key="date">{date}</bdi> : null,
                    ]
                      .filter(Boolean)
                      .flatMap((part, index) => (index === 0 ? [part] : [' · ', part]))}
                  </span>
                </span>

                <span className="log-tags">
                  {brew.shared && <span className="log-tag log-tag-shared">🔗 {t.logShared}</span>}
                  <span className={`log-tag log-tag-${brew.feedback ?? 'none'}`}>
                    {opening ? t.opening : feedbackLabel[brew.feedback] ?? t.logUnrated}
                  </span>
                </span>
              </button>

              <button
                type="button"
                className="log-manage"
                onClick={() => setManagingId((id) => (id === brew.id ? null : brew.id))}
                aria-expanded={managingId === brew.id}
                aria-label={`${t.manage}: ${title}`}
                title={t.manage}
              >
                ⋯
              </button>

              {managingId === brew.id && (
                <ManageBrew
                  t={t}
                  brew={brew}
                  onUpdate={onUpdate}
                  onDelete={onDelete}
                  onClose={() => setManagingId(null)}
                />
              )}
            </li>
          );
        })}
      </ul>

      {error && <p className="error">{error}</p>}

      {brews.length > COLLAPSED_COUNT && (
        <button
          type="button"
          className="btn btn-ghost btn-small log-more"
          onClick={() => setExpanded((value) => !value)}
        >
          {expanded ? t.logShowLess : t.logShowAll.replace('{n}', brews.length)}
        </button>
      )}
    </section>
  );
}
