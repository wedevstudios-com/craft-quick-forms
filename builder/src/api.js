/**
 * Requests to the server: each is a POST of a control panel action from the builder's page, with Craft's CSRF
 * token, as an ordinary form post would send it. Answers are JSON.
 */
export async function post(config, action, data = {}) {
  const body = new FormData();
  body.append('action', action);
  body.append(config.csrf.name, config.csrf.value);
  for (const [name, value] of Object.entries(data)) {
    body.append(name, typeof value === 'string' ? value : JSON.stringify(value));
  }
  let response;
  try {
    response = await fetch(config.postUrl, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
  } catch {
    return { ok: false, status: 0, data: {} };
  }
  let json = {};
  try {
    json = await response.json();
  } catch {
    // Not JSON: a sign-in page, or an error page.
  }
  return { ok: response.ok, status: response.status, data: json ?? {} };
}
