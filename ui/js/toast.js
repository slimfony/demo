// Short messages in the corner: something finished, or went wrong. They never move the page, so nobody loses their place.
const SHOWN_MS = 8000;
const KEEP = 3;

function button(label, onClick) {
  const element = Object.assign(document.createElement('button'), { type: 'button', className: 'small', textContent: label });
  element.addEventListener('click', onClick);

  return element;
}

/** `action` is an optional `{ label, run }`: a button that leads to the details. */
export function toast(text, { bad = false, action = null } = {}) {
  const region = document.getElementById('toasts');
  const item = Object.assign(document.createElement('div'), { className: bad ? 'toast bad' : 'toast' });
  const close = () => item.remove();
  item.append(Object.assign(document.createElement('p'), { textContent: text }));
  if (action) item.append(button(action.label, () => { close(); action.run(); }));
  item.append(button('Close', close));
  region.append(item);
  while (region.children.length > KEEP) region.firstElementChild.remove();

  // a problem stays until it is closed; the rest goes by itself, but not from under the pointer or the keyboard focus
  const expire = () => (item.matches(':hover, :focus-within') ? setTimeout(expire, 1000) : close());
  if (!bad) setTimeout(expire, SHOWN_MS);
}
