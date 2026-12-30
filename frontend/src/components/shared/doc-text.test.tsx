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
  // jsdom's window is 768 px high and lays nothing out.
  const bar = (top: number, bottom: number) => {
    const element = document.createElement('div');
    element.getBoundingClientRect = () => ({ top, bottom }) as DOMRect;
    return bottomBar(element)!;
  };

  it('gives the room of the last bar drawn, and none once they are gone', () => {
    const form = bar(700, 768);
    expect(room()).toBe('68px');
    // A floating bar at rest above a pager, then one still under the fold.
    const floating = bar(640, 690);
    expect(room()).toBe('128px');
    floating();
    const below = bar(900, 960);
    expect(room()).toBe('0px');
    below();
    expect(room()).toBe('68px');
    form();
    expect(room()).toBe('0px');
  });

  it('leaves the toast at the foot under a dialog that stands in the middle, whatever bar is behind it', () => {
    const form = bar(600, 768);
    const dialog = bar(420, 490);
    expect(room()).toBe('0px');
    dialog();
    form();
  });

  it('still follows the scroll of a bar left after another one leaves', () => {
    const box = { top: 822, bottom: 949 };
    const report = document.createElement('div');
    report.getBoundingClientRect = () => box as DOMRect;
    const leave = bottomBar(report)!;
    bar(420, 490)();
    expect(room()).toBe('0px');
    Object.assign(box, { top: 640, bottom: 767 });
    window.dispatchEvent(new Event('scroll'));
    expect(room()).toBe('128px');
    leave();
  });
});
