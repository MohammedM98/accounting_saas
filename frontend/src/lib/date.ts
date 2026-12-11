// Dates are sent `YYYY-MM-DD` and shown `dd/mm/yyyy`; moments are stored in UTC and shown in Asia/Hebron (C1).

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

/** `2026-03-01` → `01/03/2026`, by string, so no time zone can move the day. */
export function formatDate(date: string): string {
  const m = ISO_DATE.exec(date);
  if (!m) throw new Error(`Not a date: "${date}"`);
  return `${m[3]}/${m[2]}/${m[1]}`;
}

const hebron = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Hebron',
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
  hourCycle: 'h23',
});

// A UTC moment as Laravel sends it: `2026-07-01T10:00:00.000000Z`. Without the `Z` it would be read as local time.
const UTC_MOMENT = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,3})?\d*Z$/;

/** A UTC moment from the API → `dd/mm/yyyy HH:mm` in Asia/Hebron. */
export function formatMoment(moment: string): string {
  const m = UTC_MOMENT.exec(moment);
  if (!m) throw new Error(`Not a moment: "${moment}"`);
  const time = new Date(`${m[1]}${m[2] ?? ''}Z`);
  if (Number.isNaN(time.getTime())) throw new Error(`Not a moment: "${moment}"`);
  const part = Object.fromEntries(hebron.formatToParts(time).map((p) => [p.type, p.value]));
  return `${part.day}/${part.month}/${part.year} ${part.hour}:${part.minute}`;
}

/** The last `count` days ending today in `timeZone`, both ends counted, as `YYYY-MM-DD` (a default filter range). */
export function lastDays(count: number, timeZone: string): { from: string; to: string } {
  const to = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  const start = new Date(`${to}T00:00:00Z`);
  start.setUTCDate(start.getUTCDate() - (count - 1));
  return { from: start.toISOString().slice(0, 10), to };
}

/** The calendar month that holds today in `timeZone`, first to last day, as `YYYY-MM-DD` (a report's "هذا الشهر"). */
export function thisMonth(timeZone: string): { from: string; to: string } {
  const today = lastDays(1, timeZone).to;
  const end = new Date(`${today.slice(0, 7)}-01T00:00:00Z`);
  end.setUTCMonth(end.getUTCMonth() + 1);
  end.setUTCDate(0);
  return { from: `${today.slice(0, 7)}-01`, to: end.toISOString().slice(0, 10) };
}
