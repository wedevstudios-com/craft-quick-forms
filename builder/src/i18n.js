/**
 * The builder's texts. The page gives each English text with its translation (see Builder.php's list, which a test
 * keeps in step with every `t()` here); placeholders such as `{name}` are filled in after translating.
 */
let messages = {};

export function setMessages(map) {
  messages = map ?? {};
}

export function t(text, params = {}) {
  const translated = messages[text] ?? text;
  return translated.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match));
}
