import { useParams } from 'react-router';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { f1 } from './F1';
import { f2 } from './F2';
import { f3 } from './F3';
import { f4 } from './F4';
import { f5 } from './F5';
import { f6 } from './F6';
import { FlowBar, FlowFrame, type FlowKey, type FlowStep } from './flow';

// `/dev/flows/:flow/:step?` (PK-00-P4-11): the six flows of plan B11 as clickable wireframes. With
// no step the flow opens on its first page.

const FLOWS: Record<FlowKey, FlowStep[]> = { f1, f2, f3, f4, f5, f6 };

export function FlowPage() {
  const params = useParams();
  const flow = params.flow as FlowKey;
  const steps = Object.hasOwn(FLOWS, flow) ? FLOWS[flow] : undefined;
  const step = params.step ? steps?.find((item) => item.slug === params.step) : steps?.[0];
  if (!steps || !step) return <ErrorPage variant='not_found' />;
  const { Page } = step;
  return (
    <FlowFrame plain={step.plain} bar={<FlowBar flow={flow} steps={steps} current={step} />}>
      <Page key={step.slug} to={(slug) => `/dev/flows/${flow}/${slug}`} />
    </FlowFrame>
  );
}
