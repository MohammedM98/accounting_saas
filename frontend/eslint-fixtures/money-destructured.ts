type Money = string & {};

interface Line {
  amount: Money;
}

export function double(line: Line) {
  const { amount } = line;
  const copy = amount;
  return copy + 1;
}
