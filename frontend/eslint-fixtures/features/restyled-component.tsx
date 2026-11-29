// A screen may not pass a look of its own to a base component.
import * as Button from '@/components/ui/button';

export function Save() {
  return <Button.Root className='col-span-2 shadow-md'>x</Button.Root>;
}
