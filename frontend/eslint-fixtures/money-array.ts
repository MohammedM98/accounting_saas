type Money = string & {};

// An item of a Money[] list, a callback parameter and a value through a generic are all Money.
export function total(lines: Money[]) {
  const first = lines[0];
  return lines.reduce((sum, line) => sum + globalThis.parseFloat(line), first ? Math.abs(+first) : 0);
}
