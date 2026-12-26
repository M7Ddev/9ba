import { parseGrindLabel } from '../lib/grindLabel.js';
import { freshnessLine } from '../lib/brewProgress.js';
import { tasteLine } from '../lib/tasteProfile.js';

/**
 * RecipeCard
 * Renders the JSON recipe returned by Gemini: three big numbers at the top,
 * then the details, the ordered steps, and any notes.
 *
 * `change_summary` only exists on recipes produced by the feedback loop, so it
 * is rendered conditionally. `title` replaces the heading for a named recipe.
 */
export default function RecipeCard({ t, recipe, title }) {
  const grind = parseGrindLabel(recipe.grind_clicks, t);
  // Worked out in PHP from the roast date, so it is exact whatever the notes say.
  const freshness = freshnessLine(recipe.roast_freshness, t);
  const tuned = tasteLine(recipe.taste_profile, t);

  return (
    <section className="panel recipe">
      {/* A named (shared) recipe shows its name; otherwise the generic title. */}
      <h2 className="panel-title">{title || t.recipeTitle}</h2>

      {freshness && <p className="freshness-line">🫘 {freshness}</p>}
      {tuned && <p className="freshness-line">🎯 {tuned}</p>}

      {/* Headline numbers */}
      <div className="stats">
        <div className="stat">
          <span className="stat-value">
            {recipe.coffee_grams}
            <small>{t.grams}</small>
          </span>
          <span className="stat-label">{t.coffee}</span>
        </div>
        <div className="stat">
          <span className="stat-value">
            {recipe.water_ml}
            <small>{t.ml}</small>
          </span>
          <span className="stat-label">{t.water}</span>
        </div>
        <div className="stat">
          <span className="stat-value">
            {recipe.water_temp_c}
            <small>{t.celsius}</small>
          </span>
          <span className="stat-label">{t.temp}</span>
        </div>
      </div>

      {/* Iced brews split the total into hot water and ice. Showing both stops
          the reader pouring the full water_ml over the ice. */}
      {recipe.ice_grams > 0 && (
        <div className="stats stats-ice">
          <div className="stat">
            <span className="stat-value">
              {recipe.brew_water_ml}
              <small>{t.ml}</small>
            </span>
            <span className="stat-label">{t.brewWater}</span>
          </div>
          <div className="stat">
            <span className="stat-value">
              {recipe.ice_grams}
              <small>{t.grams}</small>
            </span>
            <span className="stat-label">🧊 {t.ice}</span>
          </div>
        </div>
      )}

      {/* Secondary details */}
      <dl className="details">
        <div className="detail">
          <dt>{t.ratio}</dt>
          <dd dir="ltr">{recipe.ratio}</dd>
        </div>
        <div className="detail">
          <dt>{t.grind}</dt>
          <dd>{recipe.grind_size}</dd>
        </div>
        <div className="detail">
          <dt>{t.time}</dt>
          <dd dir="ltr">{recipe.total_time}</dd>
        </div>

        {/* Only present when the user named a grinder we have click data for. */}
        {recipe.grind_clicks && (
          <div className="detail">
            <dt>{t.clicks}</dt>
            <dd>
              {grind ? (
                <>
                  <bdi dir="ltr">{grind.range}</bdi> {grind.unit}
                </>
              ) : (
                <bdi>{recipe.grind_clicks}</bdi>
              )}
            </dd>
          </div>
        )}
      </dl>

      {/* Why the origin and processing method led to these numbers */}
      {recipe.bean_insight && (
        <p className="insight">
          <strong>{t.beanInsight}:</strong> {recipe.bean_insight}
        </p>
      )}

      {/* Shown only after a "too sour" / "too bitter" adjustment */}
      {recipe.change_summary && (
        <p className="change">
          <strong>{t.changed}:</strong> {recipe.change_summary}
        </p>
      )}

      <h3 className="section-title">{t.steps}</h3>
      <ol className="steps">
        {recipe.steps.map((step, index) => (
          <li key={index}><bdi>{step}</bdi></li>
        ))}
      </ol>

      {recipe.notes && (
        <>
          <h3 className="section-title">{t.notes}</h3>
          <p className="notes">{recipe.notes}</p>
        </>
      )}
    </section>
  );
}
