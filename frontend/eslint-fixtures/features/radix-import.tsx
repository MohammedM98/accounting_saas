// A screen may not reach past the base components to a Radix primitive.
import * as Dialog from '@radix-ui/react-dialog';

export function Ask() {
  return <Dialog.Root>x</Dialog.Root>;
}
