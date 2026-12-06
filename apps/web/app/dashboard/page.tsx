import { Suspense } from 'react';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { connection } from 'next/server';
import { apiOrigin } from '@/lib/site-config';
import { Dashboard } from '@/components/dashboard/dashboard';
async function DashboardScreen() {
  await connection();
  const walletBadge = existsSync(join(process.cwd(), 'public/wallet/add-to-apple-wallet.svg'));
  return <Dashboard origin={apiOrigin().origin} walletBadge={walletBadge} />;
}
export default function DashboardPage() {
  return <Suspense fallback={<main className="card-state"><p role="status">Loading your dashboard…</p></main>}><DashboardScreen /></Suspense>;
}
