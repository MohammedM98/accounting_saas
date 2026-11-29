type Money = string & {};

interface Invoice {
  total: Money;
}

export function asNumber(invoice: Invoice) {
  return Number(invoice.total);
}
