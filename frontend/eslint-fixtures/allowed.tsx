// Everything here is allowed: logical classes, text set as text, a Money value only passed on.
type Money = string & {};

export function Total({ total, label }: { total: Money; label: string }) {
  const count = 1 + 2;
  return (
    <p className='ms-2 pe-4 text-start'>
      {label}
      <span dir='ltr'>{total}</span>
      {count}
    </p>
  );
}

export function show(el: HTMLElement, text: string) {
  el.textContent = text;
}
