import { describe, expect, it } from 'vitest';
import { startOffset } from './use-tab-observer';

// jsdom lays nothing out, so the sizes are set by hand: a list 300 wide, a tab 80 wide at 200 from the left.
function box(dir: 'ltr' | 'rtl') {
  const list = document.createElement('div');
  list.dir = dir;
  const tab = document.createElement('button');
  list.append(tab);
  document.body.append(list);
  Object.defineProperty(list, 'clientWidth', { value: 300 });
  Object.defineProperty(tab, 'offsetLeft', { value: 200 });
  Object.defineProperty(tab, 'offsetWidth', { value: 80 });
  return { list, tab };
}

describe('startOffset', () => {
  it('moves an indicator from the left edge in an LTR list', () => {
    const { list, tab } = box('ltr');
    expect(startOffset(list, tab)).toBe(200);
  });

  it('moves it from the right edge, toward the left, in an RTL list', () => {
    const { list, tab } = box('rtl');
    // the tab's right edge is at 280, 20 short of the list's right edge
    expect(startOffset(list, tab)).toBe(-20);
  });
});
