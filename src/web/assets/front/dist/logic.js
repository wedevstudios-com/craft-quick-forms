/*!
 * Quick Forms: conditions and calculations. No dependencies.
 *
 * The same language and rules as the server's `src/logic` (Values, Expression, Resolver), step for step, so a form
 * shows what the server will accept. The server works everything out again; its result is the one that counts.
 * `tests/fixtures/logic.json` holds both to the same results.
 */

const NUMERIC = /^[+-]?(\d+(\.\d*)?|\.\d+)$/;
const DATE = /^(\d{4})-(\d{2})-(\d{2})(?:$|T)/;
const SPACE = /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g;

export const MAX_LENGTH = 1000;
export const MAX_DEPTH = 32;

/** Functions and how many arguments each takes: [least, most], most null for any number. */
export const FUNCTIONS = {
  abs: [1, 1], addDays: [2, 2], age: [1, 1], avg: [1, null], ceil: [1, 1], contains: [2, 2], count: [1, 1],
  day: [1, 1], days: [2, 2], floor: [1, 1], if: [3, 3], length: [1, 1], max: [1, null], min: [1, null],
  month: [1, 1], number: [1, 1], round: [1, 2], sum: [1, null], today: [0, 0], weekday: [1, 1], year: [1, 1],
};

/** The operators a condition can use on each kind of answer. */
export const OPERATORS = {
  text: ['is', 'isNot', 'contains', 'notContains', 'startsWith', 'endsWith', 'isEmpty', 'isNotEmpty'],
  number: ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
  date: ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
  choice: ['is', 'isNot', 'isOneOf', 'isNoneOf', 'isEmpty', 'isNotEmpty'],
  list: ['includes', 'excludes', 'isEmpty', 'isNotEmpty'],
  bool: ['isNotEmpty', 'isEmpty'],
  calc: ['is', 'isNot', 'lt', 'lte', 'gt', 'gte', 'isEmpty', 'isNotEmpty'],
  items: ['isNotEmpty', 'isEmpty'],
  group: [],
  none: [],
};
export const NO_VALUE = ['isEmpty', 'isNotEmpty'];
export const LIST_VALUE = ['isOneOf', 'isNoneOf'];

const KEYWORDS = ['and', 'or', 'not', 'true', 'false', 'null'];

/** A formula that can't be read, or a result that can't be worked out. */
export class ExpressionError extends Error {
  constructor(kind, params = {}, position = -1) {
    super(kind);
    this.kind = kind;
    this.params = params;
    this.position = position;
  }
}

const trim = (text) => text.replace(SPACE, '');
const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);

export function toNumber(value) {
  if (value === null || value === undefined) {
    return 0;
  }
  if (typeof value === 'boolean') {
    return value ? 1 : 0;
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : null;
  }
  if (typeof value === 'string') {
    const text = trim(value);
    return text === '' ? 0 : (NUMERIC.test(text) ? parseFloat(text) : null);
  }
  return null;
}

export function isNumeric(value) {
  return typeof value === 'number' || (typeof value === 'string' && NUMERIC.test(trim(value)));
}

export function toText(value) {
  if (typeof value === 'number') {
    if (!Number.isFinite(value) || value === 0) {
      return '0';
    }
    if (Number.isInteger(value) && Math.abs(value) < 1e21) {
      return value.toFixed(0);
    }
    const text = round(value, 10).toFixed(10).replace(/0+$/, '').replace(/\.$/, '');
    return text === '-0' ? '0' : text;
  }
  if (value === null || value === undefined) {
    return '';
  }
  if (typeof value === 'boolean') {
    return value ? 'true' : 'false';
  }
  if (typeof value === 'string') {
    return value;
  }
  if (Array.isArray(value)) {
    return value.map(toText).join(', ');
  }
  return '';
}

export function truthy(value) {
  if (value === null || value === undefined) {
    return false;
  }
  if (typeof value === 'boolean') {
    return value;
  }
  if (typeof value === 'number') {
    return value !== 0;
  }
  if (typeof value === 'string') {
    return trim(value) !== '';
  }
  if (Array.isArray(value)) {
    return value.length > 0;
  }
  return isObject(value) && Object.keys(value).length > 0;
}

export function isBlank(value) {
  return value === null || value === undefined || value === false
    || (Array.isArray(value) && value.length === 0) || (typeof value === 'string' && trim(value) === '');
}

/** Rounds half away from zero to 0–10 decimals, as the server does. */
export function round(number, decimals = 0) {
  const places = Math.max(0, Math.min(10, decimals));
  const factor = 10 ** places;
  const scaled = Math.abs(number) * factor;
  let whole = Math.floor(scaled);
  if (scaled - whole >= 0.5 - 1e-9) {
    whole += 1;
  }
  if (whole === 0) {
    return 0;
  }
  return (number < 0 ? -whole : whole) / factor;
}

export function lower(value) {
  return trim(toText(value)).toLowerCase();
}

function equals(a, b) {
  if (isNumeric(a) && isNumeric(b)) {
    return toNumber(a) === toNumber(b);
  }
  return toText(a) === toText(b);
}

function order(a, b) {
  if (isNumeric(a) && isNumeric(b)) {
    const x = toNumber(a);
    const y = toNumber(b);
    return x < y ? -1 : (x > y ? 1 : 0);
  }
  if (isBlank(a) || isBlank(b) || Array.isArray(a) || Array.isArray(b) || isObject(a) || isObject(b)) {
    return null;
  }
  const x = toText(a);
  const y = toText(b);
  return x < y ? -1 : (x > y ? 1 : 0);
}

function daysInMonth(year, month) {
  if (month === 2) {
    return (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0 ? 29 : 28;
  }
  return [4, 6, 9, 11].includes(month) ? 30 : 31;
}

/** A date as days since 1970-01-01, or null. */
export function toDays(value) {
  const match = typeof value === 'string' ? DATE.exec(value) : null;
  if (!match) {
    return null;
  }
  let year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  if (year < 1000 || month < 1 || month > 12 || day < 1 || day > daysInMonth(year, month)) {
    return null;
  }
  year -= month <= 2 ? 1 : 0;
  const era = Math.floor(year / 400);
  const yearOfEra = year - era * 400;
  const dayOfYear = Math.floor((153 * (month + (month > 2 ? -3 : 9)) + 2) / 5) + day - 1;
  const dayOfEra = yearOfEra * 365 + Math.floor(yearOfEra / 4) - Math.floor(yearOfEra / 100) + dayOfYear;
  return era * 146097 + dayOfEra - 719468;
}

/** Days since 1970-01-01 as a date, or null outside the years 1000 to 9999. */
export function fromDays(value) {
  const days = value + 719468;
  if (days < 0 || days > 4000000) {
    return null;
  }
  const era = Math.floor(days / 146097);
  const dayOfEra = days - era * 146097;
  const yearOfEra = Math.floor((dayOfEra - Math.floor(dayOfEra / 1460) + Math.floor(dayOfEra / 36524) - Math.floor(dayOfEra / 146096)) / 365);
  let year = yearOfEra + era * 400;
  const dayOfYear = dayOfEra - (365 * yearOfEra + Math.floor(yearOfEra / 4) - Math.floor(yearOfEra / 100));
  const monthPart = Math.floor((5 * dayOfYear + 2) / 153);
  const day = dayOfYear - Math.floor((153 * monthPart + 2) / 5) + 1;
  const month = monthPart < 10 ? monthPart + 3 : monthPart - 9;
  year += month <= 2 ? 1 : 0;
  if (year < 1000 || year > 9999) {
    return null;
  }
  return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function tokenize(text) {
  const tokens = [];
  let i = 0;
  const at = (pattern) => {
    pattern.lastIndex = i;
    return pattern.exec(text);
  };
  while (i < text.length) {
    const char = text[i];
    if (/[ \t\n\r\v\f]/.test(char)) {
      i++;
      continue;
    }
    const start = i;
    let match;
    if ((match = at(/\d+(\.\d+)?/y))) {
      tokens.push(['num', parseFloat(match[0]), start]);
      i += match[0].length;
    } else if (char === '"' || char === "'") {
      let value = '';
      i++;
      for (;;) {
        if (i >= text.length) {
          throw new ExpressionError('unclosedText', {}, start);
        }
        if (text[i] === '\\' && i + 1 < text.length) {
          value += text[i + 1];
          i += 2;
          continue;
        }
        if (text[i] === char) {
          i++;
          break;
        }
        value += text[i++];
      }
      tokens.push(['str', value, start]);
    } else if (char === '{') {
      match = at(/\{\s*([A-Za-z][A-Za-z0-9_]*)(?:\.([A-Za-z][A-Za-z0-9_]*))?\s*\}/y);
      if (!match) {
        throw new ExpressionError('badReference', {}, start);
      }
      tokens.push(['ref', [match[1], match[2] ?? null], start]);
      i += match[0].length;
    } else if ((match = at(/[A-Za-z_][A-Za-z0-9_]*/y))) {
      const word = match[0];
      tokens.push([KEYWORDS.includes(word) ? word : 'name', word, start]);
      i += word.length;
    } else if ((match = at(/(==|!=|<>|<=|>=|&&|\|\||[-+*/%^()<>,?:!&=])/y))) {
      const operator = { '=': '==', '<>': '!=', '&&': 'and', '||': 'or', '!': 'not' }[match[0]] ?? match[0];
      tokens.push([['and', 'or', 'not'].includes(operator) ? operator : 'op', operator, start]);
      i += match[0].length;
    } else {
      throw new ExpressionError('unexpected', { token: String.fromCodePoint(text.codePointAt(i)) }, start);
    }
    if (tokens.length > 500) {
      throw new ExpressionError('tooLong', { max: MAX_LENGTH });
    }
  }
  tokens.push(['end', '', text.length]);
  return tokens;
}

class Parser {
  constructor(tokens) {
    this.list = tokens;
    this.at = 0;
    this.depth = 0;
  }

  accept(kind, value = null) {
    const token = this.list[this.at];
    if (token[0] === kind && (value === null || token[1] === value)) {
      this.at++;
      return true;
    }
    return false;
  }

  expect(operator) {
    if (!this.accept('op', operator)) {
      const token = this.list[this.at];
      throw token[0] === 'end'
        ? new ExpressionError('incomplete', {}, token[2])
        : new ExpressionError('expected', { token: operator }, token[2]);
    }
  }

  deeper() {
    if (++this.depth > MAX_DEPTH) {
      throw new ExpressionError('tooDeep');
    }
  }

  ternary() {
    this.deeper();
    let condition = this.logical('or');
    if (this.accept('op', '?')) {
      const then = this.ternary();
      this.expect(':');
      const otherwise = this.ternary();
      condition = ['if', condition, then, otherwise];
    }
    this.depth--;
    return condition;
  }

  logical(kind) {
    const next = () => (kind === 'or' ? this.logical('and') : this.negation());
    let left = next();
    while (this.accept(kind)) {
      left = [kind, left, next()];
    }
    return left;
  }

  negation() {
    if (this.accept('not')) {
      this.deeper();
      const node = ['not', this.negation()];
      this.depth--;
      return node;
    }
    return this.comparison();
  }

  comparison() {
    let left = this.joined();
    const token = this.list[this.at];
    if (token[0] === 'op' && ['==', '!=', '<', '<=', '>', '>='].includes(token[1])) {
      this.at++;
      left = ['bin', token[1], left, this.joined()];
    }
    return left;
  }

  joined() {
    let left = this.additive();
    while (this.accept('op', '&')) {
      left = ['bin', '&', left, this.additive()];
    }
    return left;
  }

  additive() {
    let left = this.multiplicative();
    let token;
    while ((token = this.list[this.at])[0] === 'op' && ['+', '-'].includes(token[1])) {
      this.at++;
      left = ['bin', token[1], left, this.multiplicative()];
    }
    return left;
  }

  multiplicative() {
    let left = this.unary();
    let token;
    while ((token = this.list[this.at])[0] === 'op' && ['*', '/', '%'].includes(token[1])) {
      this.at++;
      left = ['bin', token[1], left, this.unary()];
    }
    return left;
  }

  unary() {
    if (this.accept('op', '-')) {
      this.deeper();
      const node = ['neg', this.unary()];
      this.depth--;
      return node;
    }
    if (this.accept('op', '+')) {
      return this.unary();
    }
    return this.power();
  }

  power() {
    const base = this.primary();
    if (this.accept('op', '^')) {
      return ['bin', '^', base, this.unary()];
    }
    return base;
  }

  primary() {
    const token = this.list[this.at++];
    switch (token[0]) {
      case 'num':
      case 'str':
        return [token[0], token[1]];
      case 'true':
      case 'false':
        return ['bool', token[0] === 'true'];
      case 'null':
        return ['null'];
      case 'ref':
        return ['ref', token[1][0], token[1][1]];
      case 'name': {
        const name = String(token[1]);
        if (!Object.hasOwn(FUNCTIONS, name)) {
          throw new ExpressionError('unknownFunction', { name }, token[2]);
        }
        this.expect('(');
        const args = [];
        if (!this.accept('op', ')')) {
          do {
            args.push(this.ternary());
          } while (this.accept('op', ','));
          this.expect(')');
        }
        const [least, most] = FUNCTIONS[name];
        if (args.length < least || (most !== null && args.length > most)) {
          throw new ExpressionError('arguments', { name }, token[2]);
        }
        return ['call', name, args];
      }
      case 'op':
        if (token[1] === '(') {
          const node = this.ternary();
          this.expect(')');
          return node;
        }
        break;
      default:
        break;
    }
    if (token[0] === 'end') {
      throw new ExpressionError('incomplete', {}, token[2]);
    }
    throw new ExpressionError('unexpected', { token: String(token[1]) }, token[2]);
  }
}

const parsed = new Map();

/** A formula as a tree; throws an ExpressionError when it can't be read. */
export function parse(formula) {
  const text = String(formula ?? '');
  if (parsed.has(text)) {
    return parsed.get(text);
  }
  if (trim(text) === '') {
    throw new ExpressionError('empty');
  }
  if ([...text].length > MAX_LENGTH) {
    throw new ExpressionError('tooLong', { max: MAX_LENGTH });
  }
  const parser = new Parser(tokenize(text));
  const tree = parser.ternary();
  const token = parser.list[parser.at];
  if (token[0] !== 'end') {
    throw new ExpressionError('unexpected', { token: String(token[1]) }, token[2]);
  }
  if (parsed.size > 200) {
    parsed.clear();
  }
  parsed.set(text, tree);
  return tree;
}

/** The field handles a formula reads, as `handle` or `handle.sub`. */
export function references(formula) {
  const found = new Set();
  const walk = (node) => {
    if (node[0] === 'ref') {
      found.add(node[2] !== null ? `${node[1]}.${node[2]}` : node[1]);
    } else if (node[0] === 'call') {
      node[2].forEach(walk);
    } else {
      node.slice(1).forEach((part) => {
        if (Array.isArray(part)) {
          walk(part);
        }
      });
    }
  };
  walk(parse(formula));
  return [...found];
}

function number(value) {
  const result = toNumber(value);
  if (result === null) {
    throw new ExpressionError('notNumber');
  }
  return result;
}

function finite(value) {
  if (!Number.isFinite(value)) {
    throw new ExpressionError('notNumber');
  }
  return value;
}

function days(value) {
  const result = toDays(value);
  if (result === null) {
    throw new ExpressionError('date');
  }
  return result;
}

function date(value) {
  if (value === null) {
    throw new ExpressionError('date');
  }
  return value;
}

function flatten(values) {
  return values.flatMap((value) => (Array.isArray(value) ? flatten(value) : [value]));
}

function binary(operator, a, b) {
  switch (operator) {
    case '&':
      return toText(a) + toText(b);
    case '==':
      return equals(a, b);
    case '!=':
      return !equals(a, b);
    case '<':
    case '<=':
    case '>':
    case '>=': {
      const result = order(a, b);
      if (result === null) {
        return false;
      }
      return { '<': result < 0, '<=': result <= 0, '>': result > 0, '>=': result >= 0 }[operator];
    }
    default:
      break;
  }
  const x = number(a);
  const y = number(b);
  switch (operator) {
    case '+':
      return finite(x + y);
    case '-':
      return finite(x - y);
    case '*':
      return finite(x * y);
    case '/':
      if (y === 0) {
        throw new ExpressionError('divisionByZero');
      }
      return finite(x / y);
    case '%':
      if (y === 0) {
        throw new ExpressionError('divisionByZero');
      }
      return finite(x % y);
    default:
      return finite(x ** y);
  }
}

function call(name, args, values, today) {
  if (name === 'if') {
    return truthy(evaluate(args[0], values, today)) ? evaluate(args[1], values, today) : evaluate(args[2], values, today);
  }
  const a = args.map((arg) => evaluate(arg, values, today));
  switch (name) {
    case 'round':
      return round(number(a[0]), a.length > 1 ? Math.max(0, Math.min(10, Math.floor(number(a[1])))) : 0);
    case 'floor':
      return Math.floor(number(a[0]));
    case 'ceil':
      return Math.ceil(number(a[0]));
    case 'abs':
      return Math.abs(number(a[0]));
    case 'number':
      return number(a[0]);
    case 'sum':
    case 'avg':
    case 'min':
    case 'max': {
      const numbers = flatten(a).filter((item) => !isBlank(item)).map(number);
      if (name === 'sum') {
        return finite(numbers.reduce((total, item) => total + item, 0));
      }
      if (numbers.length === 0) {
        return null;
      }
      if (name === 'avg') {
        return finite(numbers.reduce((total, item) => total + item, 0) / numbers.length);
      }
      return numbers.reduce((best, item) => ((name === 'min' ? item < best : item > best) ? item : best));
    }
    case 'count':
      return flatten([a[0]]).filter((item) => !isBlank(item)).length;
    case 'length':
      return [...toText(a[0])].length;
    case 'contains':
      if (Array.isArray(a[0])) {
        return a[0].some((item) => lower(item) === lower(a[1]));
      }
      return lower(a[0]).includes(lower(a[1]));
    case 'today':
      return today;
    case 'days':
      return days(a[1]) - days(a[0]);
    case 'addDays': {
      const add = Math.floor(number(a[1]));
      return date(Math.abs(add) <= 4000000 ? fromDays(days(a[0]) + add) : null);
    }
    case 'year':
    case 'month':
    case 'day':
      return Number(date(fromDays(days(a[0]))).split('-')[{ year: 0, month: 1, day: 2 }[name]]);
    case 'weekday':
      return (((days(a[0]) % 7) + 10) % 7) + 1;
    case 'age': {
      const born = date(fromDays(days(a[0])));
      const now = date(fromDays(days(today)));
      const years = Number(now.slice(0, 4)) - Number(born.slice(0, 4));
      return now.slice(5) < born.slice(5) ? years - 1 : years;
    }
    default:
      throw new ExpressionError('unknownFunction', { name });
  }
}

/** Works out a tree with answers by field handle; throws an ExpressionError when it can't. */
export function evaluate(node, values, today) {
  switch (node[0]) {
    case 'num':
    case 'str':
    case 'bool':
      return node[1];
    case 'null':
      return null;
    case 'ref': {
      const value = values[node[1]] ?? null;
      if (node[2] === null) {
        return value;
      }
      if (Array.isArray(value)) {
        return value.map((item) => (isObject(item) ? (item[node[2]] ?? null) : null));
      }
      return isObject(value) ? (value[node[2]] ?? null) : null;
    }
    case 'neg':
      return -number(evaluate(node[1], values, today));
    case 'not':
      return !truthy(evaluate(node[1], values, today));
    case 'and':
      return truthy(evaluate(node[1], values, today)) && truthy(evaluate(node[2], values, today));
    case 'or':
      return truthy(evaluate(node[1], values, today)) || truthy(evaluate(node[2], values, today));
    case 'if':
      return truthy(evaluate(node[1], values, today)) ? evaluate(node[2], values, today) : evaluate(node[3], values, today);
    case 'bin':
      return binary(node[1], evaluate(node[2], values, today), evaluate(node[3], values, today));
    case 'call':
      return call(node[1], node[2], values, today);
    default:
      throw new ExpressionError('unexpected', { token: String(node[0]) });
  }
}

function among(value, list) {
  if (!Array.isArray(list)) {
    return false;
  }
  const needle = lower(value);
  return list.some((item) => lower(item) === needle);
}

function is(value, expected) {
  if (Array.isArray(value) || isObject(value)) {
    return among(expected, items(value));
  }
  if (isNumeric(value) && isNumeric(expected)) {
    return toNumber(value) === toNumber(expected);
  }
  return lower(value) === lower(expected);
}

function compare(value, expected) {
  if (isNumeric(value) && isNumeric(expected)) {
    const x = toNumber(value);
    const y = toNumber(expected);
    return x < y ? -1 : (x > y ? 1 : 0);
  }
  const a = toDays(value);
  const b = toDays(expected);
  if (a === null || b === null) {
    return null;
  }
  return a < b ? -1 : (a > b ? 1 : 0);
}

function items(value) {
  if (Array.isArray(value)) {
    return value;
  }
  if (isObject(value)) {
    return Object.values(value);
  }
  return isBlank(value) ? [] : [value];
}

/** Whether one condition holds for an answer. */
export function holds(condition, value) {
  const expected = condition.value ?? null;
  switch (condition.operator) {
    case 'isEmpty':
      return isBlank(value);
    case 'isNotEmpty':
      return !isBlank(value);
    case 'is':
      return is(value, expected);
    case 'isNot':
      return !is(value, expected);
    case 'contains':
      return lower(value).includes(lower(expected));
    case 'notContains':
      return !lower(value).includes(lower(expected));
    case 'startsWith':
      return lower(value).startsWith(lower(expected));
    case 'endsWith':
      return lower(value).endsWith(lower(expected));
    case 'lt':
      return compare(value, expected) === -1;
    case 'lte':
      return [-1, 0].includes(compare(value, expected));
    case 'gt':
      return compare(value, expected) === 1;
    case 'gte':
      return [1, 0].includes(compare(value, expected));
    case 'isOneOf':
      return !isBlank(value) && among(value, expected);
    case 'isNoneOf':
      return isBlank(value) || !among(value, expected);
    case 'includes':
      return among(expected, items(value));
    case 'excludes':
      return !among(expected, items(value));
    default:
      return false;
  }
}

/** Whether a group of conditions holds, with answers by handle and handles by field UID. */
export function test(group, values, handles) {
  const any = (group.match ?? 'all') === 'any';
  for (const condition of group.conditions ?? []) {
    const result = condition.match !== undefined
      ? test(condition, values, handles)
      : holds(condition, values[handles[condition.field ?? ''] ?? ''] ?? null);
    if (result === any) {
      return any;
    }
  }
  return !any;
}

/** A calculation's result, rounded to its decimals, or null when it can't be worked out. */
export function calculate(field, values, today) {
  let result;
  try {
    result = evaluate(parse(field.formula ?? ''), values, today);
  } catch (error) {
    if (error instanceof ExpressionError) {
      return null;
    }
    throw error;
  }
  if ((field.format ?? 'number') === 'text') {
    return result === null || Array.isArray(result) || isObject(result) ? null : toText(result);
  }
  const value = Array.isArray(result) || isObject(result) || (typeof result === 'string' && !isNumeric(result)) ? null : toNumber(result);
  if (result === null || value === null) {
    return null;
  }
  return round(value, field.decimals ?? 2);
}

function applies(rule, values, handles) {
  if (!rule) {
    return true;
  }
  const result = test(rule.when, values, handles);
  return rule.action === 'hide' ? !result : result;
}

/**
 * What a form shows for a set of answers (by field handle): fields by handle, pages by UID, the send button, the
 * answers that count (null for hidden fields, and the calculations' results), and where redirect and status rules
 * point.
 */
export function resolve(spec, values, today) {
  const fields = spec.fields ?? [];
  const allRules = spec.rules ?? [];
  const handles = {};
  for (const field of fields) {
    handles[field.uid] = field.handle;
  }
  const rules = { field: {}, page: {}, submit: null };
  for (const rule of allRules) {
    if (rule.target === 'submit') {
      rules.submit ??= rule;
    } else if (rule.target === 'field' || rule.target === 'page') {
      rules[rule.target][rule.of] ??= rule;
    }
  }

  let shown = Object.fromEntries(fields.map((field) => [field.handle, true]));
  let pages = Object.fromEntries((spec.pages ?? []).map((uid) => [uid, true]));
  const results = {};
  let effective = {};
  const limit = Math.min(100, fields.length + allRules.length + 2);
  for (let round = 0; round < limit; round++) {
    effective = {};
    for (const field of fields) {
      const { handle } = field;
      effective[handle] = shown[handle] ? (field.kind === 'calc' ? (results[handle] ?? null) : (values[handle] ?? null)) : null;
    }
    const before = JSON.stringify(results);
    for (const field of fields) {
      if (field.kind === 'calc') {
        const result = shown[field.handle] ? calculate(field, effective, today) : null;
        results[field.handle] = result;
        effective[field.handle] = result;
      }
    }
    const nextPages = {};
    for (const uid of Object.keys(pages)) {
      nextPages[uid] = applies(rules.page[uid], effective, handles);
    }
    const nextShown = {};
    for (const field of fields) {
      nextShown[field.handle] = (nextPages[field.page] ?? true) && applies(rules.field[field.uid], effective, handles);
    }
    const stable = JSON.stringify(nextShown) === JSON.stringify(shown)
      && JSON.stringify(nextPages) === JSON.stringify(pages)
      && before === JSON.stringify(results);
    shown = nextShown;
    pages = nextPages;
    if (stable) {
      break;
    }
  }

  let redirect = null;
  let status = null;
  for (const rule of allRules) {
    if (rule.target === 'redirect' && redirect === null && test(rule.when, effective, handles)) {
      redirect = String(rule.url ?? '');
    } else if (rule.target === 'status' && status === null && test(rule.when, effective, handles)) {
      status = String(rule.status ?? '');
    }
  }

  return { fields: shown, pages, submit: applies(rules.submit, effective, handles), values: effective, redirect, status };
}
