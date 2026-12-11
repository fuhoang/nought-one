import { Suspense } from 'react';
import { connection } from 'next/server';
import { apiOrigin } from '@/lib/site-config';
import { RetentionSession } from '@/components/retention/retention-session';

async function Screen() {
  await connection();
  return <RetentionSession origin={apiOrigin().origin} />;
}

export default function RetentionPage() {
  return <Suspense fallback={<main className="card-state"><p role="status">Loading retention preferences…</p></main>}><Screen /></Suspense>;
}
