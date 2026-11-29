// A relative import is held to the same layers: src/utils is allowed, src/app is not.
import { cn } from '../../../src/utils/cn';
import { routes } from '../../../src/app/router';

export const both = [cn('w-full'), routes];
