// AlignUI FileUpload v0.0.0

import * as React from 'react';
import { cn } from '@/utils/cn';
import { type PolymorphicComponentProps } from '@/utils/polymorphic';
import { Slot } from '@radix-ui/react-slot';

const FileUpload = React.forwardRef<
  HTMLLabelElement,
  React.LabelHTMLAttributes<HTMLLabelElement> & {
    asChild?: boolean;
  }
>(({ className, asChild, ...rest }, forwardedRef) => {
  const Component = asChild ? Slot : 'label';

  return (
    <Component
      ref={forwardedRef}
      className={cn(
        'flex w-full cursor-pointer flex-col items-center gap-5 rounded-xl border border-dashed border-stroke-sub-300 bg-bg-white-0 p-8 text-center',
        'transition duration-200 ease-out',
        // hover
        'hover:bg-bg-weak-50',
        className,
      )}
      {...rest}
    />
  );
});
FileUpload.displayName = 'FileUpload';

const FileUploadButton = React.forwardRef<
  HTMLDivElement,
  React.HTMLAttributes<HTMLDivElement> & {
    asChild?: boolean;
  }
>(({ className, asChild, ...rest }, forwardedRef) => {
  const Component = asChild ? Slot : 'div';

  return (
    <Component
      ref={forwardedRef}
      className={cn(
        'inline-flex h-8 items-center justify-center gap-2.5 whitespace-nowrap rounded-lg bg-bg-white-0 px-2.5 text-label-sm text-text-sub-600',
        'pointer-events-none ring-1 ring-inset ring-stroke-soft-200',
        className,
      )}
      {...rest}
    />
  );
});
FileUploadButton.displayName = 'FileUploadButton';

function FileUploadIcon<T extends React.ElementType>({
  className,
  as,
  ...rest
}: PolymorphicComponentProps<T>) {
  const Component = as || 'div';

  return (
    <Component
      className={cn('size-6 text-text-sub-600', className)}
      {...rest}
    />
  );
}

/**
 * An image already uploaded, shown whole in an 80 px square on white, as it prints (`PK-03-P4-02`, the
 * logo of S1-12); with no `src`, or one that does not load, its children say there is none.
 */
function FileUploadPreview({ src, alt, children, className, ...rest }: React.HTMLAttributes<HTMLDivElement> & { src?: string | null; alt?: string }) {
  const [failed, setFailed] = React.useState<string | null>(null);
  const shown = src && failed !== src ? src : null;
  return (
    <div
      className={cn(
        'flex size-20 shrink-0 flex-col items-center justify-center gap-1 rounded-10 p-2 text-center text-paragraph-xs text-text-soft-400 ring-1 ring-inset ring-stroke-soft-200',
        '[&_svg]:size-5',
        shown ? 'bg-static-white' : 'bg-bg-white-0',
        className,
      )}
      {...rest}
    >
      {shown ? <img src={shown} alt={alt} onError={() => setFailed(shown)} className='size-full object-contain' /> : children}
    </div>
  );
}

export {
  FileUpload as Root,
  FileUploadPreview as Preview,
  FileUploadButton as Button,
  FileUploadIcon as Icon,
};
