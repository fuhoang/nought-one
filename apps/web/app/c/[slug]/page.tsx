import type { Metadata } from 'next';
import { headers } from 'next/headers';
import { notFound } from 'next/navigation';
import { getPublicCard, type PublicCard } from '@/lib/public-card';
import { cardUrl } from '@/lib/site-config';
import { Profile } from '@/components/public-card/profile';
import { walletSnapshotHeader } from '@/lib/wallet-qr';

type Props = { params: Promise<{ slug: string }>; searchParams: Promise<{ w?: string | string[] }> };

async function loadCard({ params, searchParams }: Props) {
  const { slug } = await params;
  if ((await searchParams).w === undefined) return { slug, card: await getPublicCard(slug), wallet: false };

  const snapshot = (await headers()).get(walletSnapshotHeader);
  const card: PublicCard | null = snapshot ? JSON.parse(Buffer.from(snapshot, 'base64url').toString('utf8')) : null;
  return { slug, card: card?.slug === slug ? card : null, wallet: true };
}

export async function generateMetadata(props: Props): Promise<Metadata> {
  const { slug, card, wallet } = await loadCard(props);
  if (!card) return { title: 'Card unavailable | nought.one', robots: { index: false, follow: false } };
  const title = `${card.display_name} | nought.one`;
  const description = (card.bio || [card.job_title, card.company].filter(Boolean).join(' at ') || `Connect with ${card.display_name}.`).slice(0, 180);
  const url = cardUrl(slug);
  const image = `${url}/opengraph-image`;
  return {
    title, description, alternates: { canonical: url },
    robots: { index: !wallet, follow: !wallet },
    openGraph: { type: 'profile', title, description, url, siteName: 'nought.one', images: [{ url: image, width: 1200, height: 630, alt: `${card.display_name}’s digital business card` }] },
    twitter: { card: 'summary_large_image', title, description, images: [image] },
  };
}

export default async function CardPage(props: Props) {
  const { card } = await loadCard(props);
  if (!card) notFound();
  return <Profile card={card} publicUrl={cardUrl(card.slug)} />;
}
