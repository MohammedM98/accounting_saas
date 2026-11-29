// A className handed over in a props object is checked like one written on the element.
import * as Button from '@/components/ui/button';

const props = { className: 'rounded-full' };

export function Save() {
  return <Button.Root {...props}>x</Button.Root>;
}
