type Money = string & {};

export function larger(a: Money, b: Money) {
  return a > b ? a : b;
}
