import Link from 'next/link';

export function DashboardNavigation({ current }: { current: 'cards' | 'billing' }) {
  return <nav aria-label="Dashboard" className="mb-8 flex flex-wrap gap-5 border-b border-[#deded9] text-sm">
    <Link href="/dashboard" aria-current={current === 'cards' ? 'page' : undefined}
      className="inline-flex min-h-11 items-center border-b-2 border-transparent px-1 hover:underline aria-[current=page]:border-current aria-[current=page]:font-semibold">Your cards</Link>
    <Link href="/dashboard/billing" aria-current={current === 'billing' ? 'page' : undefined}
      className="inline-flex min-h-11 items-center border-b-2 border-transparent px-1 hover:underline aria-[current=page]:border-current aria-[current=page]:font-semibold">Billing</Link>
  </nav>;
}
