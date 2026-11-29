// Allowed in a screen: layout classes only, on elements and on components, changed by breakpoint.
import * as Button from '@/components/ui/button';
import { cn } from '@/utils/cn';

const columns = { narrow: 'col-span-1', wide: 'col-span-2' };

export function Layout({ wide }: { wide: boolean }) {
  return (
    <div className='grid grid-cols-1 gap-4 md:grid-cols-3'>
      <div className={cn('col-span-2 flex flex-col items-center justify-between gap-x-2', wide && 'w-full')}>x</div>
      <Button.Root className='order-last max-w-sm grow md:order-first' variant='primary'>
        x
      </Button.Root>
      <div className={columns[wide ? 'wide' : 'narrow']}>x</div>
      <div className={wide ? 'hidden lg:block' : `flex ${columns.wide}`}>x</div>
    </div>
  );
}

// A part may take its props apart; destructuring a `className` is not a class written here.
export function Part({ className, label }: { className?: string; label: string }) {
  return <span title={className}>{label}</span>;
}
