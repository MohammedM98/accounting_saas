import { useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { toast } from '@/components/shared/toast';
import { api, refusal } from '@/lib/api';
import { useActiveBranches } from '@/features/branches/api';
import { useFiscalYears } from '@/features/fiscal-years/api';
import { useShellDefaults } from './AppShell';

// What the list screens of dated documents share around ListPage and DataTable (S2-05, S3-05 and the lists
// that copy it): the shell's fiscal year and branch as the filters a list opens on, "تصدير" and the `n` key.

const BRANCH = 'filter[branch_id]';
const FROM = 'filter[date_from]';
const TO = 'filter[date_to]';

/**
 * The shell's year and branch, written into the address (the branch kept even as "الكل"), so the filters
 * show them and the address can be shared: when the list opens without them, and again whenever the top
 * bar's switch changes while the list is open (S1-06 part 2). Dates already in the address when it opens stay.
 * `applied`: the address holds them, so the table may ask. `narrowed`: a filter beyond them is set; `beyondRange`:
 * one besides the dates and the branch. `clear` goes back to them.
 */
export function useShellFilters() {
  const [address, setAddress] = useSearchParams();
  const shell = useShellDefaults();
  // The shell's own reads (cached): its defaults are final once both have answered.
  const branches = useActiveBranches();
  const years = useFiscalYears();
  const applied = address.has(BRANCH);
  const ready = !branches.isLoading && !years.isLoading;
  const shellKey = JSON.stringify([shell.filters[BRANCH] ?? '', shell.filters[FROM] ?? '', shell.filters[TO] ?? '']);
  const written = useRef<string | null>(null);
  useEffect(() => {
    if (!ready) return;
    const switched = written.current !== null && written.current !== shellKey;
    if (applied && !switched) {
      written.current = shellKey;
      return;
    }
    written.current = shellKey;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        next.set(BRANCH, shell.filters[BRANCH] ?? '');
        if (switched || (!next.has(FROM) && !next.has(TO))) {
          next.delete(FROM);
          next.delete(TO);
          if (shell.filters[FROM] && shell.filters[TO]) {
            next.set(FROM, shell.filters[FROM]);
            next.set(TO, shell.filters[TO]);
          }
        }
        return next;
      },
      { replace: true },
    );
  }, [applied, ready, shellKey, shell.filters, setAddress]);

  const set = [...address].filter(([name, value]) => isFilterParam(name) && value !== '');
  // Back to the shell's defaults: the effect above writes them again.
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        return next;
      },
      { replace: true },
    );
  return {
    applied,
    narrowed: set.some(([name, value]) => (shell.filters[name] ?? '') !== value),
    beyondRange: set.some(([name]) => ![BRANCH, FROM, TO].includes(name)),
    clear,
  };
}

/**
 * "تصدير": the filtered list as the server builds the file, one at a time; more than 10,000 rows is refused
 * (validation_failed). `params` are the list's fixed ones and win over the address; `failed` is said when the refusal has no words.
 */
export function useListExport(endpoint: string, failed: string, params: Record<string, string> = {}) {
  const [address] = useSearchParams();
  const [exporting, setExporting] = useState(false);
  const exportList = async () => {
    if (exporting) return;
    const query = new URLSearchParams({ format: 'xlsx', ...params });
    for (const [name, value] of address) if (isFilterParam(name) && value !== '' && !(name in params)) query.set(name, value);
    setExporting(true);
    try {
      await api.download(`${endpoint}?${query}`);
    } catch (error) {
      toast.show({ message: refusal(error) ?? failed, tone: 'warning' });
    } finally {
      setExporting(false);
    }
  };
  return { exporting, exportList };
}

/** `n` opens the list's "جديد" when the focus is not in a field, a dialog or a menu (screens, part 7); none, no key. */
export function useNewKey(href: string | undefined) {
  const navigate = useNavigate();
  useEffect(() => {
    if (!href) return;
    const onKey = (event: KeyboardEvent) => {
      // The key itself, so the Arabic layout (ى) and Caps Lock open it too.
      if ((event.code !== 'KeyN' && event.key.toLowerCase() !== 'n') || event.ctrlKey || event.metaKey || event.altKey || event.repeat || event.defaultPrevented) return;
      if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable="true"], [role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"], [role="combobox"]')) return;
      event.preventDefault();
      void navigate(href);
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [href, navigate]);
}
