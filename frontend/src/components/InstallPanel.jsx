import { useEffect, useState } from 'react';

import { installMethod, onInstallChange, promptInstall } from '../lib/install.js';

/**
 * InstallPanel
 * Puts the app on the home screen: one button where the browser offers it, the
 * steps on iPhone, and nothing where neither applies or it is already installed.
 */
export default function InstallPanel({ t }) {
  const [method, setMethod] = useState(installMethod);

  useEffect(() => onInstallChange(() => setMethod(installMethod())), []);

  if (method === null) return null;

  return (
    <section className="panel install">
      <h2 className="panel-title">{t.installTitle}</h2>
      <p className="hint panel-hint">{t.installHint}</p>

      {method === 'prompt' ? (
        <button type="button" className="btn btn-primary" onClick={promptInstall}>
          {t.installButton}
        </button>
      ) : (
        <ol className="steps">
          {t.installIosSteps.map((step) => (
            <li key={step}>{step}</li>
          ))}
        </ol>
      )}
    </section>
  );
}
