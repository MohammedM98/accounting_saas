// The bars at the foot of a phone's screen (a form's actions, the bulk bar, the footer of a dialog or a drawer)
// tell the toasts how much room they take, so a toast stands above the bar in use, never on it.
// `--bottom-bar` on <html> is that room for the last bar drawn, the one on top; nothing when there is none.

/** The room of a toast of two lines: a bar that leaves as much under it (a centred dialog's) needs no more. */
const TOAST = 112;

const bars: HTMLElement[] = [];

function measure() {
  const box = bars.at(-1)?.getBoundingClientRect();
  const foot = window.innerHeight;
  const room = !box || foot - box.bottom >= TOAST ? 0 : Math.max(0, foot - box.top);
  document.documentElement.style.setProperty('--bottom-bar', `${room}px`);
}

/** The `ref` of such a bar: `<div ref={bottomBar}>`. */
export function bottomBar(bar: HTMLElement | null) {
  if (!bar) return;
  bars.push(bar);
  // The bar's own height (the totals of a form come and go), and the page's, which moves a bar at rest.
  const observer = new ResizeObserver(measure);
  observer.observe(bar);
  observer.observe(document.body);
  // This bar's own listener: with one shared by all, a bar that leaves would take it from those that stay.
  const again = () => measure();
  // Captured, since a dialog scrolls inside its own layer.
  window.addEventListener('scroll', again, { capture: true, passive: true });
  window.addEventListener('resize', again);
  measure();
  return () => {
    observer.disconnect();
    window.removeEventListener('scroll', again, { capture: true });
    window.removeEventListener('resize', again);
    bars.splice(bars.indexOf(bar), 1);
    measure();
  };
}
