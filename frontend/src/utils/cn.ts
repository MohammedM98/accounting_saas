import clsx, { type ClassValue } from 'clsx';
export { type ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// The AlignUI text, shadow and radius names of src/styles/tokens.css (the starter read them from its
// tailwind.config.ts, which Tailwind v4 does not have). cn.test.ts keeps the lists equal to the file.
export const texts = [
  'title-h1', 'title-h2', 'title-h3', 'title-h4', 'title-h5', 'title-h6',
  'label-xl', 'label-lg', 'label-md', 'label-sm', 'label-xs', 'label-2xs',
  'paragraph-xl', 'paragraph-lg', 'paragraph-md', 'paragraph-sm', 'paragraph-xs',
  'subheading-md', 'subheading-sm', 'subheading-xs', 'subheading-2xs',
  'doc-label', 'doc-paragraph',
];
export const shadows = [
  'regular-xs', 'regular-sm', 'regular-md',
  'button-primary-focus', 'button-important-focus', 'button-error-focus',
  'fancy-buttons-neutral', 'fancy-buttons-primary', 'fancy-buttons-error', 'fancy-buttons-stroke',
  'toggle-switch', 'switch-thumb', 'tooltip',
  'custom-xs', 'custom-sm', 'custom-md', 'custom-lg',
  'complex-12', 'colored-gray', 'complex', 'complex-2', 'complex-4', 'complex-5', 'complex-6',
  'complex-7', 'complex-8', 'complex-9', 'complex-10', 'complex-11',
  'custom-input', 'custom-input-2', 'custom-input-3', 'custom-input-4', 'custom-input-active',
  'gray-shadow', 'gray-shadow-4',
];
export const borderRadii = ['10', '20'];

export const twMergeConfig = {
  extend: {
    classGroups: {
      'font-size': [{ text: texts }],
      shadow: [{ shadow: shadows }],
      rounded: [{ rounded: borderRadii }],
    },
  },
};

const customTwMerge = extendTailwindMerge(twMergeConfig);

/**
 * Utilizes `clsx` with `tailwind-merge`, use in cases of possible class conflicts.
 */
export function cn(...classes: ClassValue[]) {
  return customTwMerge(clsx(...classes));
}
