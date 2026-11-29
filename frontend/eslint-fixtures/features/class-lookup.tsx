// A style map picked by a key is still checked: every value it holds.
const tone = { error: 'grid', warning: 'bg-orange-500' };

export function Badge({ kind }: { kind: keyof typeof tone }) {
  return <span className={tone[kind]}>x</span>;
}
