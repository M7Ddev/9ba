import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';

import App from './App.jsx';
import './styles.css';
import { registerServiceWorker } from './lib/install.js';

// The dev server has no /sw.js, and a cached page would hide edits.
if (import.meta.env.PROD) registerServiceWorker();

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <App />
  </StrictMode>
);
