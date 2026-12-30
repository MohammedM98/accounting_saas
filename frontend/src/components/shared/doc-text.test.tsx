import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { bottomBar } from '@/lib/bottom-bar';
import { DocText } from './doc-text';

// UI-FX-11: what a phone's screen needs from two shared pieces. That a number stays on one line and that
// the toast covers nothing is measured in a browser (e2e/small-display.spec.ts).

const boxes = (text: string) => {
  const { container } = render(<DocText>{text}</DocText>);
  expect(container).toHaveTextContent(text, { normalizeWhitespace: false });
  return [...container.querySelectorAll('span')].map((span) => span.textContent);
};

describe('DocText', () => {
  it('draws each document number as one box and changes no character', () => {
    expect(boxes('فاتورة مبيعات SI-2026-00001')).toEqual(['SI-2026-00001']);
    expect(boxes('عكس القيد JV-2026-00001، JV-2026-123456.')).toEqual(['JV-2026-00001', 'JV-2026-123456']);
    // The series is the fiscal year's name, whatever the company called it (up to 20 characters).
    expect(boxes('سند PV-2026/2027-00012 و RV-سنة 2026-00003')).toEqual(['PV-2026/2027-00012', 'RV-سنة 2026-00003']);
  });

  it('leaves any other text alone', () => {
    expect(boxes('تحصيل INV-778 بتاريخ 2026-03-05، هاتف 02-2951234')).toEqual([]);
  });
});

describe('bottomBar', () => {
  const room = () => document.documentElement.style.getPropertyValue('--bottom-bar');
  const bar = (height: number, bottom: string) => {
    const element = document.body.appendChild(document.createElement('div'));
    Object.defineProperty(element, 'offsetHeight', { value: height });
    element.style.bottom = bottom;
    return element;
  };

  it('gives the room of the last bar drawn, and none once they are gone', () => {
    const form = bottomBar(bar(65, '0px'))!;
    expect(room()).toBe('65px');
    const floating = bottomBar(bar(44, '16px'))!;
    expect(room()).toBe('60px');
    floating();
    expect(room()).toBe('65px');
    form();
    expect(room()).toBe('');
  });
});
