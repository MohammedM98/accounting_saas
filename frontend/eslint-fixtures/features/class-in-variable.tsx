// A class kept in a variable or an object and passed through cn() is still checked.
import { cn } from '@/utils/cn';

const styles = { box: 'grid font-bold' };

export function Box({ wide }: { wide: boolean }) {
  return <div className={cn(styles.box, wide && 'w-full')}>x</div>;
}
