import { test as base, expect, request, type APIRequestContext } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import type { QrSettings } from '../../lib/qr-settings';

export type CardFixture = { id: string; slug: string; display_name: string };
export type Session = { email: string; password: string; api: APIRequestContext; card: CardFixture; mutate: (method: string, path: string, data?: Record<string, unknown>, multipart?: Record<string, string | { name: string; mimeType: string; buffer: Buffer }>) => Promise<import('@playwright/test').APIResponse> };

export function png(color: 'light' | 'dark', size = 128): Buffer {
  const executable = process.env.E2E_PHP_CONTAINER ? 'docker' : 'php';
  const args = process.env.E2E_PHP_CONTAINER ? ['exec', process.env.E2E_PHP_CONTAINER, 'php'] : [];
  return execFileSync(executable, [...args, '-r', `$im=imagecreatetruecolor(${size},${size}); $c=imagecolorallocate($im,${color === 'light' ? '225,225,220' : '45,45,45'}); imagefill($im,0,0,$c); imagepng($im);`]);
}

export function setFixtureArchive(card: CardFixture, archive: boolean): void {
  runCardFixture(card, String.raw`
    $availability = $app->make(App\Services\CardAvailability::class);
    if ($argv[3] === 'archive') {
        $availability->archive($card->user, $card->id);
    } else {
        $availability->restore($card->user, $card->id);
    }
  `, archive ? 'archive' : 'restore');
}

export function setFixtureCoverage(card: CardFixture, coverage: 'pro' | 'expired' | 'transition'): void {
  runCardFixture(card, String.raw`
    $connection->transaction(function () use ($card, $argv) {
        $owner = $card->user()->lockForUpdate()->firstOrFail();
        $now = Carbon\CarbonImmutable::now('UTC');
        $entitlement = $owner->accountEntitlement()->first() ?? new App\Models\AccountEntitlement();
        $owner->accountEntitlement()->save($entitlement->forceFill([
            'coverage_starts_at' => $now->subWeek(),
            'paid_through_at' => $argv[3] === 'pro' ? $now->addWeek() : $now->subSecond(),
            'transition_starts_at' => $argv[3] === 'transition' ? $now->subDay() : null,
            'transition_expires_at' => $argv[3] === 'transition' ? $now->addDays(29) : null,
        ]));
    });
  `, coverage);
}

export function setFixtureQrSettings(card: CardFixture, settings: QrSettings): void {
  runCardFixture(card, String.raw`
    $card->forceFill(['theme_settings' => [
        ...($card->theme_settings ?? []),
        'qr' => json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR),
    ]])->save();
  `, JSON.stringify(settings));
}

function runCardFixture(card: CardFixture, operation: string, value: string): void {
  const script = String.raw`
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $connection = $app['db']->connection();
    if (! $app->environment('testing') || $connection->getDriverName() !== 'pgsql'
        || $connection->getDatabaseName() !== 'nought_one_e2e') {
        throw new RuntimeException('Card fixtures require the isolated browser database.');
    }
    $card = App\Models\Card::query()->whereKey($argv[1])->where('slug', $argv[2])->firstOrFail();
  ` + operation;
  const args = ['-r', script, '--', card.id, card.slug, value];
  if (process.env.E2E_PHP_CONTAINER) {
    execFileSync('docker', ['exec', '-w', '/app', process.env.E2E_PHP_CONTAINER, 'php', ...args]);
  } else {
    execFileSync('php', args, {
      cwd: '../api',
      env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'pgsql', DB_DATABASE: 'nought_one_e2e', DB_URL: '' },
    });
  }
}

export const test = base.extend<{ session: Session }>({
  session: async ({}, provide) => {
    const api = await request.newContext({ baseURL: 'http://localhost:8011', extraHTTPHeaders: { Accept: 'application/json', Origin: 'http://localhost:3011' } });
    async function mutate(method: string, path: string, data?: Record<string, unknown>, multipart?: Record<string, string | { name: string; mimeType: string; buffer: Buffer }>) {
      expect((await api.get('/sanctum/csrf-cookie')).status()).toBe(204);
      const token = (await api.storageState()).cookies.find(cookie => cookie.name === 'XSRF-TOKEN')?.value;
      if (!token) throw new Error('Missing E2E CSRF cookie');
      return api.fetch(path, { method, headers: { 'X-XSRF-TOKEN': decodeURIComponent(token) }, ...(multipart ? { multipart } : { data }) });
    }
    const id = randomUUID();
    expect((await mutate('POST', '/register', { name: 'E2E User', email: `${id}@example.com`, password: 'IsolatedTesting123!', password_confirmation: 'IsolatedTesting123!' })).status()).toBe(201);
    const response = await mutate('POST', '/api/v1/cards', { slug: `test-${id}`, display_name: 'Alex Morgan', job_title: 'Independent designer', company: 'Studio Morgan', bio: 'Thoughtful identities. Lasting connections.\nDesigning the details that bring people together.', email: 'alex@example.com', phone: '+44 20 7946 0958', website: 'https://example.com', location: 'London, United Kingdom', is_published: true });
    expect(response.status()).toBe(201);
    const card = (await response.json()).data as CardFixture;
    try { await provide({ api, card, mutate, email: `${id}@example.com`, password: 'IsolatedTesting123!' }); }
    finally { await mutate('DELETE', `/api/v1/cards/${card.id}`); await api.dispose(); }
  },
});
export { expect };

export function seedRetentionCandidates(card: CardFixture): void {
  runCardFixture(card, String.raw`
    for ($i = 1; $i <= 16; $i++) {
        $card->user->cards()->make([
            'slug' => 'retention-'.Illuminate\Support\Str::uuid(),
            'display_name' => $i <= 2 ? str_repeat('Long duplicate card name ', 4) : 'Retention draft '.$i,
            'is_published' => false,
            'template_key' => 'minimal',
        ])->forceFill(['created_at' => now()->subDays(30 - $i)])->save();
    }
  `, '');
}

export function setFixtureRetentionTransition(card: CardFixture): void {
  runCardFixture(card, String.raw`
    $now = Carbon\CarbonImmutable::now('UTC');
    $owner = $card->user;
    $row = $owner->accountEntitlement()->firstOrNew();
    $owner->accountEntitlement()->save($row->forceFill([
        'coverage_starts_at' => $now->subWeek(),
        'paid_through_at' => $now->addWeek(),
        'suspended_at' => $now->subDay(),
        'transition_starts_at' => $now->subDay(),
        'transition_expires_at' => $now->addDays(29),
    ]));
  `, '');
}
