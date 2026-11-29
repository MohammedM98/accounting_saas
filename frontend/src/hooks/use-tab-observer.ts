// AlignUI useTabObserver v0.0.0

import * as React from 'react';

/**
 * How far to move an indicator placed at the list's start edge (`start-0`) to sit under the tab:
 * to the right in a left-to-right list, to the left (a negative value) in a right-to-left one.
 */
export function startOffset(list: HTMLElement, tab: HTMLElement) {
  return getComputedStyle(list).direction === 'rtl'
    ? tab.offsetLeft + tab.offsetWidth - list.clientWidth
    : tab.offsetLeft;
}

interface TabObserverOptions {
  onActiveTabChange?: (index: number, element: HTMLElement) => void;
}

export function useTabObserver({ onActiveTabChange }: TabObserverOptions = {}) {
  const [mounted, setMounted] = React.useState(false);
  const listRef = React.useRef<HTMLDivElement>(null);
  const onActiveTabChangeRef = React.useRef(onActiveTabChange);

  React.useEffect(() => {
    onActiveTabChangeRef.current = onActiveTabChange;
  }, [onActiveTabChange]);

  const handleUpdate = React.useCallback(() => {
    if (listRef.current) {
      const tabs = listRef.current.querySelectorAll('[role="tab"]');
      tabs.forEach((el, i) => {
        if (el.getAttribute('data-state') === 'active') {
          onActiveTabChangeRef.current?.(i, el as HTMLElement);
        }
      });
    }
  }, []);

  React.useEffect(() => {
    // The indicator is shown once the list is in the page and measured: one more render, on purpose.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setMounted(true);

    const resizeObserver = new ResizeObserver(handleUpdate);
    const mutationObserver = new MutationObserver(handleUpdate);

    if (listRef.current) {
      resizeObserver.observe(listRef.current);
      mutationObserver.observe(listRef.current, {
        childList: true,
        subtree: true,
        attributes: true,
      });
    }

    handleUpdate();

    return () => {
      resizeObserver.disconnect();
      mutationObserver.disconnect();
    };
  }, [handleUpdate]);

  return { mounted, listRef };
}
