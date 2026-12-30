import type { ReactNode } from 'react';

// Text of ours that may hold a document's number ("فاتورة مبيعات SI-2026-00001", database.md section
// document_sequences: a prefix of two letters, the fiscal year's name, five digits or more). The browser may
// break a line after a hyphen, which cuts the number in two on a phone. Each number is drawn as one box: it goes to
// the next line whole, and breaks only when it is wider than the whole line, so it never widens a narrow
// column. The characters stay as the API sent them, for copying and searching.

const NUMBER = /(\b(?:JV|SI|PI|SR|PR|RV|PV)-.{1,20}?-\d{5,})/;

/** A string with its document numbers kept whole; anything else as it is. */
export function DocText({ children }: { children: ReactNode }) {
  if (typeof children !== 'string') return children;
  // The one group of NUMBER puts each number at an odd place.
  return children.split(NUMBER).map((part, index) =>
    index % 2 === 0 ? (
      part
    ) : (
      <span key={index} className='inline-block max-w-full wrap-anywhere'>
        {part}
      </span>
    ),
  );
}
