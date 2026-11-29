type Money = string & {};

export function asNumber(total: Money) {
  return parseFloat(total);
}
