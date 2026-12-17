import type { Metadata } from 'next';
import { connection } from 'next/server';
import { Suspense } from 'react';
import { BillingDashboard } from '@/components/dashboard/billing-dashboard';
import { apiOrigin } from '@/lib/site-config';

export const metadata: Metadata = { title: 'Billing | nought.one' };

async function BillingScreen() {
  await connection();
  return <BillingDashboard origin={apiOrigin().origin} />;
}

export default function BillingPage() {
  return <Suspense fallback={<main className="card-state"><p role="status">Loading billing…</p></main>}>
    <BillingScreen />
  </Suspense>;
}
