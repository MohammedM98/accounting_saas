// Allowed in a shared component: base components, utils, hooks, lib, other shared files and packages.
import { useTranslation } from 'react-i18next';
import * as Button from '@/components/ui/button';
import { formatMoney, type Money } from '@/lib/money';
import { cn } from '@/utils/cn';

export function Total({ total }: { total: Money }) {
  const { t } = useTranslation();
  return <Button.Root className={cn('w-full')}>{t('x')} {formatMoney(total, 2)}</Button.Root>;
}
