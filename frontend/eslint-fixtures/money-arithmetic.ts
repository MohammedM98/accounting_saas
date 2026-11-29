type Money = string & {};

export function sum(a: Money, b: Money) {
  return +a + +b;
}
