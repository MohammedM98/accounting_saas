/**
 * Where the focus goes when a question about a row closes: the row menu's item that opened it is gone, so
 * the row itself, or the first row when it left the list (a delete, a switch-off). The table is named by its
 * caption as shown, since two lists on one page share row ids.
 */
export function rowOrFirst(caption: string, id: number | undefined): HTMLElement | null {
  const rows = `table[aria-label="${CSS.escape(caption)}"] tbody tr`;
  return document.querySelector<HTMLElement>(`${rows}[data-row-id="${id}"]`) ?? document.querySelector<HTMLElement>(`${rows}[tabindex]`);
}
