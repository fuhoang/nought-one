<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardArchiveListTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/cards';

    private const CACHE = 'no-store, private';

    public function test_default_and_all_match_and_filtered_pages_use_owner_totals_before_pagination(): void
    {
        config(['entitlements.enforcement_enabled' => false]);
        $owner = User::factory()->create();
        $at = now()->startOfSecond();
        $active = Card::factory()->for($owner)->count(17)->create(['created_at' => $at->subDay()]);
        $archives = Card::factory()->for($owner)->published()->count(18)->create([
            'archived_at' => $at, 'created_at' => $at,
        ]);
        Card::factory()->count(2)->create();
        $this->actingAs($owner);

        $unfiltered = $this->getJson(self::PATH)->assertOk()->assertJsonPath('meta.total', 35)
            ->assertHeader('Cache-Control', self::CACHE);
        $this->getJson(self::PATH.'?archive_state=all')->assertOk()
            ->assertJsonPath('data', $unfiltered->json('data'))->assertJsonPath('meta.last_page', 3);

        $this->getJson(self::PATH.'?archive_state=active')->assertOk()->assertJsonPath('meta.total', 17)
            ->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.per_page', 15)->assertJsonCount(15, 'data')
            ->assertJsonPath('data.0.is_published', false)->assertJsonPath('data.0.effective_archived', false)
            ->assertJsonPath('links.next', fn (string $url): bool => str_contains($url, 'archive_state=active'));
        $tail = $this->getJson(self::PATH.'?archive_state=active&page=2')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame($active->pluck('id')->sort()->take(2)->reverse()->values()->all(), array_column($tail->json('data'), 'id'));
        $this->getJson(self::PATH.'?archive_state=active&page=99')->assertOk()
            ->assertJsonPath('meta.current_page', 99)->assertJsonPath('meta.total', 17)->assertJsonCount(0, 'data');

        $tail = $this->getJson(self::PATH.'?archive_state=archived&page=2')->assertOk()
            ->assertJsonPath('meta.total', 18)->assertJsonPath('meta.last_page', 2)->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.effective_archived', true)->assertJsonPath('data.0.is_published', true);
        $this->assertSame($archives->pluck('id')->sort()->take(3)->reverse()->values()->all(), array_column($tail->json('data'), 'id'));
    }

    public function test_unsupported_filters_and_pages_and_unauthenticated_reads_are_not_cacheable(): void
    {
        $this->getJson(self::PATH.'?archive_state=active')->assertUnauthorized()->assertHeader('Cache-Control', self::CACHE);
        $this->actingAs(User::factory()->create());
        foreach (['Active', 'active%20', '', 'unknown', 'true', '2'] as $invalid) {
            $this->getJson(self::PATH.'?archive_state='.$invalid)->assertUnprocessable()
                ->assertJsonValidationErrors('archive_state')->assertHeader('Cache-Control', self::CACHE);
        }
        $this->getJson(self::PATH.'?archive_state%5B%5D=active')->assertUnprocessable()
            ->assertJsonValidationErrors('archive_state');
        $this->getJson(self::PATH.'?archive_state=active&page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson(self::PATH.'?archive_state=archived')->assertOk()
            ->assertJsonPath('meta.total', 0)->assertJsonPath('meta.last_page', 1)->assertJsonCount(0, 'data');
    }

    #[DataProvider('entitlementWindows')]
    public function test_filters_and_annotations_share_the_resolved_entitlement_and_do_not_write(string $mode, int $activeCount): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $end = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $this->travelTo($mode === 'expiry' ? $end : $end->subMicrosecond());
        $owner = User::factory()->create();
        if ($mode !== 'free') {
            $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill($mode === 'transition'
                ? ['transition_starts_at' => $end->subMonth(), 'transition_expires_at' => $end]
                : ['coverage_starts_at' => $end->subMonth(), 'paid_through_at' => $end]));
        }

        $cards = Card::factory()->for($owner)->published()->count(16)->create(['created_at' => $end->subDay()]);
        $choice = Card::factory()->for($owner)->create(['created_at' => $end->subDays(2)]);
        DB::table('card_retention_selections')->insert(['user_id' => $owner->id, 'slot' => 1, 'card_id' => $choice->id]);
        $archive = Card::factory()->for($owner)->create(['archived_at' => $end->subDay()]);
        $this->actingAs($owner);

        DB::enableQueryLog();
        $first = $this->getJson(self::PATH.'?archive_state=active')->assertOk()->assertJsonPath('meta.total', $activeCount);
        $queries = collect(DB::getQueryLog())->where(fn (array $entry): bool => str_contains($entry['query'], '"cards"'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $rows = $first->json('data');
        if ($activeCount > 15) {
            $rows = [...$rows, ...$this->getJson(self::PATH.'?archive_state=active&page=2')->assertOk()->json('data')];
        }
        $ranked = [$choice->id, ...$cards->pluck('id')->sort()->values()->all()];
        $this->assertEqualsCanonicalizing(array_slice($ranked, 0, $activeCount), array_column($rows, 'id'));
        $this->assertSame([false], array_values(array_unique(array_column($rows, 'effective_archived'))));

        $archived = $this->getJson(self::PATH.'?archive_state=archived')->assertOk()->assertJsonPath('meta.total', 18 - $activeCount);
        $archivedRows = $archived->json('data');
        if ($archived->json('meta.last_page') > 1) {
            $archivedRows = [...$archivedRows, ...$this->getJson(self::PATH.'?archive_state=archived&page=2')->assertOk()->json('data')];
        }
        $this->assertEqualsCanonicalizing([$archive->id, ...array_slice($ranked, $activeCount)], array_column($archivedRows, 'id'));
        foreach ($archivedRows as $row) {
            $this->assertTrue($row['effective_archived']);
            if ($row['id'] !== $archive->id) {
                $this->assertNull($row['archived_at']);
            }
        }
        // The trusted ranking agrees with the list and GET never materializes archives.
        $snapshot = app(CardAvailability::class)->ownerSnapshot($owner, CarbonImmutable::now('UTC'));
        $this->assertSame($activeCount, $snapshot['non_archived']);
        $this->assertSame(1, $owner->cards()->whereNotNull('archived_at')->count());
    }

    public static function entitlementWindows(): array
    {
        return [
            'Free' => ['free', 2],
            'Pro before expiry' => ['paid', 10],
            'exact expiry' => ['expiry', 2],
            'active transition' => ['transition', 17],
        ];
    }
}
