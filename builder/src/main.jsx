import { render } from 'preact';
import { App } from './App.jsx';
import './builder.css';

/**
 * Starts the builder in every element that asks for it. The page gives the form and the strings it needs as
 * JSON in `data-builder`; the builder holds nothing of its own on the server.
 */
export function mount(element) {
  const config = JSON.parse(element.dataset.builder || '{}');
  render(<App config={config} />, element);
}

for (const element of document.querySelectorAll('[data-builder]')) {
  mount(element);
}
