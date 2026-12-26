import { h, render } from 'preact';
import { App } from './App.jsx';
import { NotificationsApp } from './components/Notifications.jsx';
import { IntegrationsApp } from './components/Integrations.jsx';
import './builder.css';

/**
 * Starts the builder, or a form's notifications or integrations, in every element that asks for it. The page gives the form and the strings it needs as
 * JSON in `data-builder`; the builder holds nothing of its own on the server.
 */
export function mount(element) {
  if (element.dataset.builderMounted) {
    return;
  }
  element.dataset.builderMounted = '1';
  const config = JSON.parse(element.dataset.builder || '{}');
  element.replaceChildren();
  const view = { notifications: NotificationsApp, integrations: IntegrationsApp }[config.view] ?? App;
  render(h(view, { config }), element);
}

function mountAll(root = document) {
  for (const element of root.querySelectorAll('[data-builder]')) {
    mount(element);
  }
}

mountAll();

// Craft 6 puts some screens' content into the page after their scripts have run: start when it arrives.
new MutationObserver((changes) => {
  for (const change of changes) {
    for (const node of change.addedNodes) {
      if (node.nodeType === 1) {
        if (node.matches('[data-builder]')) {
          mount(node);
        } else if (node.querySelector('[data-builder]')) {
          mountAll(node);
        }
      }
    }
  }
}).observe(document.documentElement, { childList: true, subtree: true });
