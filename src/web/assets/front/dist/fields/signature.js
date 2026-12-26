/*!
 * Quick Forms: signature pads. The core loads this only for a form that has one.
 *
 * The pad takes a mouse, a finger or a pen. What's drawn goes with the post as a PNG image, in a hidden input; the
 * server checks it like an upload. Typing a name works too, for anyone who can't or would rather not draw, and is
 * all there is without this script.
 */

/** The size of the image that's sent, whatever the size of the pad on screen. */
const WIDTH = 600;
const HEIGHT = 200;

/**
 * @param {HTMLFormElement} form
 * @param {{announce: Function, json: Function}} api
 * @param {HTMLElement} root
 */
function enhance(form, api, root) {
  const canvas = root.querySelector('canvas');
  const drawing = root.querySelector('[data-qf-drawing]');
  const clear = root.querySelector('[data-qf-clear]');
  const state = root.querySelector('[data-qf-pad-state]');
  const context = canvas?.getContext('2d');
  if (!canvas || !drawing || !context) {
    return;
  }
  const text = api.json(root.dataset.qfSignature);
  /** @type {Array<Array<[number, number]>>} Strokes, in the image's coordinates */
  const strokes = [];
  let stroke = null;
  root.hidden = false;

  const paint = (target, width, height) => {
    const ink = target.getContext('2d');
    ink.clearRect(0, 0, width, height);
    ink.lineWidth = 2.5 * (width / WIDTH);
    ink.lineCap = 'round';
    ink.lineJoin = 'round';
    ink.strokeStyle = '#111';
    for (const points of strokes) {
      ink.beginPath();
      points.forEach(([x, y], i) => {
        const px = (x / WIDTH) * width;
        const py = (y / HEIGHT) * height;
        if (i === 0) {
          ink.moveTo(px, py);
          ink.lineTo(px + 0.01, py);
        } else {
          ink.lineTo(px, py);
        }
      });
      ink.stroke();
    }
  };

  // The pad drawn at the screen's resolution, again whenever its size changes.
  const resize = () => {
    const box = canvas.getBoundingClientRect();
    const scale = window.devicePixelRatio || 1;
    canvas.width = Math.max(1, Math.round(box.width * scale));
    canvas.height = Math.max(1, Math.round(box.height * scale));
    paint(canvas, canvas.width, canvas.height);
  };
  new ResizeObserver(resize).observe(canvas);

  const save = (notify = true) => {
    if (strokes.length) {
      const image = document.createElement('canvas');
      image.width = WIDTH;
      image.height = HEIGHT;
      paint(image, WIDTH, HEIGHT);
      drawing.value = image.toDataURL('image/png');
    } else {
      drawing.value = '';
    }
    if (state) {
      state.textContent = strokes.length ? text.signed ?? '' : text.empty ?? '';
    }
    if (notify) {
      form.dispatchEvent(new Event('input', { bubbles: true }));
    }
  };

  const point = (event) => {
    const box = canvas.getBoundingClientRect();
    return [((event.clientX - box.left) / box.width) * WIDTH, ((event.clientY - box.top) / box.height) * HEIGHT];
  };
  canvas.addEventListener('pointerdown', (event) => {
    event.preventDefault();
    canvas.setPointerCapture(event.pointerId);
    stroke = [point(event)];
    strokes.push(stroke);
    paint(canvas, canvas.width, canvas.height);
  });
  canvas.addEventListener('pointermove', (event) => {
    if (stroke) {
      stroke.push(point(event));
      paint(canvas, canvas.width, canvas.height);
    }
  });
  const end = () => {
    if (stroke) {
      stroke = null;
      save();
    }
  };
  canvas.addEventListener('pointerup', end);
  canvas.addEventListener('pointercancel', end);

  clear?.addEventListener('click', () => {
    strokes.length = 0;
    paint(canvas, canvas.width, canvas.height);
    save();
    api.announce(form, text.cleared ?? '');
  });
  save(false);
}

/**
 * @param {HTMLFormElement} form
 * @param {object} api
 */
export function init(form, api) {
  for (const root of form.querySelectorAll('[data-qf-signature]')) {
    enhance(form, api, root);
  }
}
