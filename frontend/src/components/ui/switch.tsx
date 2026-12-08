import * as React from 'react';
import * as SwitchPrimitives from '@radix-ui/react-switch';
import { cn } from '@/utils/cn';

const Switch = React.forwardRef<
  React.ComponentRef<typeof SwitchPrimitives.Root>,
  React.ComponentPropsWithoutRef<typeof SwitchPrimitives.Root>
>(({ className, disabled, ...rest }, forwardedRef) => {
  return (
    <SwitchPrimitives.Root
      className={cn(
        'touch-target relative group/switch block h-5 w-8 shrink-0 p-0.5 outline-hidden focus:outline-hidden',
        className,
      )}
      ref={forwardedRef}
      disabled={disabled}
      {...rest}
    >
      <div
        className={cn(
          // base
          'h-4 w-7 rounded-full bg-bg-soft-200 p-0.5 outline-hidden',
          'transition duration-200 ease-out',
          !disabled && [
            // hover
            'group-hover/switch:bg-bg-sub-300',
            // focus
            'group-focus-visible/switch:bg-bg-sub-300',
            // pressed
            'group-active/switch:bg-bg-soft-200',
            // checked
            'group-data-[state=checked]/switch:bg-primary-base',
            // checked hover
            'group-hover:data-[state=checked]/switch:bg-primary-darker',
            // checked pressed
            'group-active:data-[state=checked]/switch:bg-primary-base',
            // focus
            'group-focus/switch:outline-hidden',
          ],
          // disabled
          disabled && [
            'bg-bg-white-0 p-[3px] ring-1 ring-inset ring-stroke-sub-300',
          ],
        )}
      >
        <SwitchPrimitives.Thumb
          className={cn(
            // base
            'pointer-events-none relative block size-3',
            'transition-all duration-200 ease-out',
            // checked: toward the end edge, in either direction (a translate would be physical)
            'data-[state=checked]:ms-3',
            !disabled && [
              // before
              'before:absolute before:inset-y-0 before:inset-x-0 before:mx-auto before:w-3 before:rounded-full before:bg-static-white',
              'before:[mask:var(--mask)]',
              // after
              'after:absolute after:inset-y-0 after:inset-x-0 after:mx-auto after:w-3 after:rounded-full after:shadow-switch-thumb',
              // pressed
              'group-active/switch:scale-[.833]',
            ],
            // disabled,
            disabled && ['size-2.5 rounded-full bg-text-soft-400 shadow-none'],
          )}
          style={{
            ['--mask']:
              'radial-gradient(circle farthest-side at 50% 50%, #0000 1.95px, #000 2.05px 100%) 50% 50%/100% 100% no-repeat',
          }}
        />
      </div>
    </SwitchPrimitives.Root>
  );
});
Switch.displayName = SwitchPrimitives.Root.displayName;

export { Switch as Root };
