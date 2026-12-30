// The bars that stick to the foot of a phone's screen (a form's actions, the bulk bar, a whole-screen dialog's
// footer) tell the toasts how much room they take, so a toast stands above the bar in use, never on it.
// `--bottom-bar` on <html> is the height of the last bar drawn, the one on top; nothing when there is none.

const bars: HTMLElement[] = [];

function measure() {
  const bar = bars.at(-1);
  const root = document.documentElement.style;
  if (!bar) root.removeProperty('--bottom-bar');
  // Its own distance from the screen's foot (`bottom-4` of a floating bar) counts too.
  else root.setProperty('--bottom-bar', `${bar.offsetHeight + (parseFloat(getComputedStyle(bar).bottom) || 0)}px`);
}

/** The `ref` of such a bar: `<div ref={bottomBar}>`. */
export function bottomBar(bar: HTMLElement | null) {
  if (!bar) return;
  bars.push(bar);
  // The totals above a form's actions come and go, and a line of text may wrap.
  const observer = new ResizeObserver(measure);
  observer.observe(bar);
  measure();
  return () => {
    observer.disconnect();
    bars.splice(bars.indexOf(bar), 1);
    measure();
  };
}
