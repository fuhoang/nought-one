import { Suspense } from 'react';
import { connection } from 'next/server';
import { apiOrigin } from '@/lib/site-config';
import { AnalyticsDashboard } from '@/components/dashboard/analytics-dashboard';

export const metadata = { title: 'Card analytics | nought.one' };
async function AnalyticsScreen({ params }: { params: Promise<{ id: string }> }) {
  await connection();
  return <AnalyticsDashboard origin={apiOrigin().origin} id={(await params).id} />;
}
export default function AnalyticsPage({ params }: { params: Promise<{ id: string }> }) {
  return <Suspense fallback={<main className="card-state"><p role="status">Loading analytics…</p></main>}><AnalyticsScreen params={params} /></Suspense>;
}
