import type { Metadata } from 'next';
import { Suspense } from 'react';
import { BillingDashboard } from '@/components/dashboard/billing-dashboard';
import { apiOrigin } from '@/lib/site-config';

export const metadata: Metadata = { title: 'Billing | nought.one' };

async function BillingScreen({ searchParams }: PageProps<'/dashboard/billing'>) {
  const { checkout } = await searchParams;
  const checkoutReturn = checkout === 'returned' || checkout === 'cancelled' ? checkout : undefined;
  return <BillingDashboard origin={apiOrigin().origin} checkoutReturn={checkoutReturn} />;
}

export default function BillingPage(props: PageProps<'/dashboard/billing'>) {
  return <Suspense fallback={<main className="card-state"><p role="status">Loading billing…</p></main>}>
    <BillingScreen {...props} />
  </Suspense>;
}
