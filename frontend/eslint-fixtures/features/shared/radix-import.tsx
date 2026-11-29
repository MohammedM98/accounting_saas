// A shared component is built from the base components, never from a Radix primitive directly.
import * as Popover from '@radix-ui/react-popover';

export function Picker() {
  return <Popover.Root>x</Popover.Root>;
}
