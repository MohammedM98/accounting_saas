import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { api } from '@/lib/api';
import { journalEntriesQueryKey } from '../list/api';
import type { JournalPreview } from './api';
import type { PreviewBody } from './schema';

// The figures S2-06 shows while the user types (part 3): `POST /api/v1/journal-entries/preview` 400 ms
// after the date or a line's currency, rate or amount stops changing, and at once when the form opens.
// The last answer stays while the next one is on its way; a refused preview shows nothing (part 3: "none
// shown"). `current` says the answer is for the form as it is now: `=` and the base cells wait for it, so an
// older difference is never filled and a removed line's base amount never shows on the line below it.
// Every base amount, total, difference and rounding line is the server's (C6).

export const PREVIEW_DELAY = 400;

export function usePreview(body: PreviewBody) {
  const key = JSON.stringify(body);
  const [sent, setSent] = useState(key);
  useEffect(() => {
    const timer = setTimeout(() => setSent(key), PREVIEW_DELAY);
    return () => clearTimeout(timer);
  }, [key]);
  const query = useQuery({
    queryKey: [...journalEntriesQueryKey, 'preview', 'form', sent],
    queryFn: () => api.post<{ data: JournalPreview }>('/api/v1/journal-entries/preview', JSON.parse(sent) as PreviewBody).then((answer) => answer.data),
    placeholderData: keepPreviousData,
    gcTime: 0,
    retry: false,
  });
  return { data: query.data, current: sent === key && !query.isPlaceholderData && query.isSuccess };
}
