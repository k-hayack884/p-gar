<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FertilizingProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Plant $plant;

    private Site $site;

    private Zone $zone;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-31 15:30:00', 'UTC'));
        Http::preventStrayRequests();
        $this->owner = UserFactory::new()->create();
        $this->site = Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '拠点']);
        $this->zone = Zone::query()->create([
            'user_id' => $this->owner->getKey(), 'site_id' => $this->site->getKey(), 'name' => '置き場',
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
        ]);
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->getKey(), 'zone_id' => $this->zone->getKey(),
            'name' => '蘭', 'category' => 'phalaenopsis',
        ]);
        $this->endpoint = "/api/orchid/plants/{$this->plant->getKey()}/fertilizing-proposal";
        $this->actingAs($this->owner);
    }

    public function test_all_endpoints_reject_foreign_and_non_orchid_plants(): void
    {
        foreach ([UserFactory::new()->create(), $this->owner] as $index => $user) {
            if ($index === 1) {
                $this->plant->update(['category' => 'tomato']);
            }
            $this->actingAs($user)->getJson($this->endpoint)->assertNotFound();
            $this->getJson($this->historyEndpoint())->assertNotFound();
            $this->postJson($this->historyEndpoint(), ['worked_at' => '2026-11-24'])->assertNotFound();
        }
        $this->assertDatabaseEmpty('work_logs');
        $this->assertDatabaseEmpty('orchid_fertilizing_proposals');
    }

    public function test_history_validates_products_and_lengths_and_retries_are_idempotent(): void
    {
        $entry = [
            'worked_at' => '2026-05-30T15:00:00Z', 'product_key' => 'hyponex_orchid',
            'quantity' => '1mL/2L', 'client_uuid' => 'd2ceb25f-9f6e-4ef0-a647-389f880885d4',
        ];
        $record = $this->postJson($this->historyEndpoint(), $entry)->assertCreated()
            ->assertJsonPath('work_type', 'fertilizing')->assertJsonPath('worked_at', '2026-05-31 00:00:00');
        $this->postJson($this->historyEndpoint(), $entry)->assertOk()->assertJsonPath('id', $record->json('id'));
        $this->assertDatabaseCount('work_logs', 1);
        $this->postJson($this->historyEndpoint(), array_replace($entry, [
            'product_key' => 'unknown', 'quantity' => str_repeat('a', 101), 'memo' => str_repeat('a', 501),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['product_key', 'quantity', 'memo']);
        $this->postJson($this->historyEndpoint(), array_replace($entry, ['product_key' => 'other']))
            ->assertUnprocessable()->assertJsonValidationErrors('product_name');
        $this->postJson($this->historyEndpoint(), array_replace($entry, [
            'product_key' => 'other', 'product_name' => '持参品', 'client_uuid' => null,
        ]))->assertCreated()->assertJsonPath('product_name', '持参品');
        foreach (['tosho', 'nisshin', 'molcoat', 'hyponex_original', 'gaviota_neo'] as $key) {
            $this->postJson($this->historyEndpoint(), array_replace($entry, [
                'product_key' => $key, 'client_uuid' => null,
            ]))->assertCreated();
        }
        $this->getJson($this->historyEndpoint())->assertOk()->assertJsonCount(7, 'data');
    }

    public function test_history_requires_quantity_and_valid_uuid_and_date(): void
    {
        $entry = ['worked_at' => '2026-05-31', 'product_key' => 'hyponex_orchid', 'quantity' => '1mL/2L'];
        $this->postJson($this->historyEndpoint(), array_diff_key($entry, ['quantity' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson($this->historyEndpoint(), $entry + ['client_uuid' => 'invalid-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('client_uuid');
        $this->postJson($this->historyEndpoint(), array_replace($entry, ['worked_at' => 'tomorrow']))
            ->assertUnprocessable()->assertJsonValidationErrors('worked_at');
    }

    public function test_latest_history_excludes_future_and_unrelated_records(): void
    {
        $this->log('2026-05-20');
        $this->log('2026-05-25', 'tosho');
        $record = $this->log('2026-05-25');
        $this->log('2026-06-01 00:31:00', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        $this->log('2026-06-01 00:31:00');
        $this->log('2026-06-01', attributes: ['work_type' => 'watering']);
        $this->log('2026-06-01', attributes: ['user_id' => UserFactory::new()->create()->getKey()]);
        $this->log('2026-06-01', attributes: ['loggable_id' => $this->plant->getKey() + 1]);
        $this->log('2026-06-01', attributes: ['loggable_type' => 'zone']);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.work_history.previous_fertilizing.id', $record->getKey())
            ->assertJsonPath('evidence.work_history.previous_repotting', null)
            ->assertJsonPath('action', '次の水やり時に選択した肥料を施す')
            ->assertJsonPath('evidence.season.date_jst', '2026-06-01')
            ->assertJsonPath('evidence.product.dose.dilution', 2000)
            ->assertJsonPath('status', '次の水やり時に施肥')
            ->assertJsonPath('due_on', '2026-06-30');

        $before = DB::table('orchid_fertilizing_proposals')->value('calculated_at');
        $this->assertSame('2026-06-01 00:30:00', $before);
        $this->travelTo(Carbon::parse('2026-06-01 00:30:30', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk();
        $this->assertDatabaseCount('orchid_fertilizing_proposals', 1);
        $this->assertSame($before, DB::table('orchid_fertilizing_proposals')->value('calculated_at'));
    }

    public function test_season_precedes_product_and_frequency_uses_jst_dates(): void
    {
        $previous = $this->log('2026-09-24', 'hyponex_orchid');
        $this->travelTo(Carbon::parse('2026-09-29 15:00:00', 'UTC'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '今回は見送り')
            ->assertJsonPath('due_on', '2026-10-01')->assertJsonPath('reasons.0.type', 'work_history');
        $this->travelTo(Carbon::parse('2026-09-30 15:00:00', 'UTC'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '今回は見送り')
            ->assertJsonPath('due_on', null)->assertJsonPath('reasons.0.type', 'season');
        $this->travelTo(Carbon::parse('2026-09-30', 'Asia/Tokyo'));
        $previous->update(['worked_at' => '2026-09-23']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '次の水やり時に施肥');
        $this->travelTo(Carbon::parse('2026-07-01', 'Asia/Tokyo'));
        $this->log('2026-06-24');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '確認')
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）')
            ->assertJsonPath('due_on', '2026-09-30');
    }

    public function test_repotting_boundaries_and_priority(): void
    {
        $this->log('2026-05-01', 'gaviota_neo');
        $this->log('2026-05-01', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        foreach ([13 => '今回は見送り', 14 => '確認', 20 => '確認', 21 => '次の水やり時に施肥', 22 => '次の水やり時に施肥'] as $days => $action) {
            $this->travelTo(Carbon::parse('2026-05-01', 'Asia/Tokyo')->addDays($days));
            $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', $action);
        }
    }

    public function test_repotting_recovery_uses_latest_repotting_at_jst_day_start(): void
    {
        $this->log('2026-05-01', 'gaviota_neo');
        $this->log('2026-05-01', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        $latest = $this->log('2026-05-10 22:00:00', attributes: ['work_type' => 'repotting', 'product_key' => null]);

        $this->travelTo(Carbon::parse('2026-05-24 00:00:00', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.work_history.previous_repotting.id', $latest->getKey())
            ->assertJsonPath('status', '確認');
    }

    public function test_coating_boundaries_and_known_pot_dose(): void
    {
        $this->plant->update(['pot_size' => '４号', 'growing_medium' => 'sphagnum']);
        $this->log('2025-06-10', 'molcoat');
        $this->log('2025-12-10', 'hyponex_original');
        $this->travelTo(Carbon::parse('2026-06-09', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '確認')
            ->assertJsonPath('reasons.0.type', 'work_history');
        $this->travelTo(Carbon::parse('2026-06-10', 'Asia/Tokyo'));
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '次の水やり時に施肥');

        $this->log('2025-12-11', 'molcoat');
        foreach (['2026-06-10' => '今回は見送り', '2026-06-11' => '確認', '2026-06-12' => '確認'] as $date => $action) {
            $this->travelTo(Carbon::parse($date, 'Asia/Tokyo'));
            $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', $action)
                ->assertJsonPath('evidence.product.dose.grams', 1);
        }
        $this->plant->update(['pot_size' => '8号']);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
    }

    public function test_molcoat_dose_requires_supported_medium_pot_label_and_category(): void
    {
        $this->log('2026-05-20', 'molcoat');
        foreach ([
            ['cattleya', '4号', 'akadama'],
            ['cattleya', '4', 'bark_chips'],
            ['mini_phalaenopsis', '4号', 'bark_chips'],
        ] as [$category, $potSize, $medium]) {
            $this->plant->update(['category' => $category, 'pot_size' => $potSize, 'growing_medium' => $medium]);
            $this->getJson($this->endpoint)->assertOk()
                ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
        }
    }

    public function test_missing_inputs_and_unidentified_have_safe_fallback(): void
    {
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '確認')
            ->assertJsonPath('evidence.work_history.previous_fertilizing', null)
            ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
        foreach ([null, 'hyponex_orchid', 'nisshin', 'other'] as $product) {
            if ($product !== null) {
                $this->log('2026-05-20', $product);
            }
            $this->plant->update(['category' => OrchidPlant::UNIDENTIFIED]);
            $unidentified = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('status', '確認')->json();
            $this->assertNotNull($unidentified['uncertainty']);
            $this->assertNull($unidentified['evidence']['guideline']['source']);
            $this->assertSame('未確認', $unidentified['evidence']['guideline']['status']);
            $this->assertNull($unidentified['due_on']);
            $this->assertSame('未確認（容器の表示を確認）', $unidentified['evidence']['product']['dose']);
            $this->plant->update(['category' => 'other_orchid']);
            $this->assertSame($unidentified, $this->getJson($this->endpoint)->assertOk()->json());
        }
    }

    public function test_uuid_conflicts_do_not_disclose_records_outside_the_fertilizing_history(): void
    {
        $otherPlant = $this->plant->replicate();
        $otherPlant->save();
        foreach ([
            ['user_id' => UserFactory::new()->create()->getKey()],
            ['loggable_id' => $otherPlant->getKey()],
            ['work_type' => 'watering'],
            ['work_type' => 'repotting'],
        ] as $scope) {
            $uuid = (string) Str::uuid();
            $private = ['memo' => 'conflict-memo', 'quantity' => 'conflict-quantity', 'product_name' => 'conflict-product'];
            $this->log('2026-05-25', 'other', $scope + $private + ['client_uuid' => $uuid]);
            $response = $this->postJson($this->historyEndpoint(), [
                'worked_at' => '2026-05-26', 'product_key' => 'molcoat', 'quantity' => '2g', 'client_uuid' => $uuid,
            ])->assertConflict();
            foreach ($private as $field => $value) {
                $response->assertJsonMissingPath($field);
                $this->assertStringNotContainsString($value, $response->getContent());
            }
        }
        $this->assertDatabaseCount('work_logs', 4);
    }

    public function test_product_name_is_only_accepted_for_other_and_unzoned_input_is_jst(): void
    {
        $entry = ['worked_at' => '2026-06-01 00:15:00', 'quantity' => '2g'];
        foreach (['molcoat', 'gaviota_neo', 'tosho', 'nisshin', 'hyponex_orchid', 'hyponex_original'] as $key) {
            $this->postJson($this->historyEndpoint(), $entry + ['product_key' => $key, 'product_name' => '指定製品'])
                ->assertUnprocessable()->assertJsonValidationErrors('product_name');
        }
        foreach ([[], ['product_key' => ['molcoat']], ['product_key' => str_repeat('a', 101)]] as $product) {
            $this->postJson($this->historyEndpoint(), $entry + $product)
                ->assertUnprocessable()->assertJsonValidationErrors('product_key');
        }
        $this->postJson($this->historyEndpoint(), $entry + ['product_key' => 'other', 'product_name' => str_repeat('a', 101)])
            ->assertUnprocessable()->assertJsonValidationErrors('product_name');

        $first = $this->postJson($this->historyEndpoint(), $entry + ['product_key' => 'molcoat'])->assertCreated()
            ->assertJsonPath('worked_at', '2026-06-01 00:15:00');
        $second = $this->postJson($this->historyEndpoint(), $entry + ['product_key' => 'gaviota_neo'])->assertCreated();
        $this->getJson($this->historyEndpoint())->assertOk()
            ->assertJsonPath('data.0.id', $second->json('id'))->assertJsonPath('data.1.id', $first->json('id'));
    }

    public function test_resting_season_precedes_recent_repotting_and_product_checks(): void
    {
        $this->travelTo(Carbon::parse('2026-10-15', 'Asia/Tokyo'));
        $this->log('2026-10-09', 'tosho');
        $this->log('2026-10-10', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('status', '今回は見送り')->assertJsonPath('action', '施肥を控える')
            ->assertJsonPath('due_on', null)
            ->assertJsonPath('reasons.0.type', 'season')
            ->assertJsonPath('reasons.1.text', '植え替えから14日未満です。根の回復を確認してください。')
            ->assertJsonPath('reasons.2.type', 'product');
    }

    public function test_coating_window_precedes_liquid_interval(): void
    {
        $this->log('2026-04-01', 'molcoat');
        $this->log('2026-05-29', 'gaviota_neo');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('status', '今回は見送り')->assertJsonPath('due_on', '2026-09-30')
            ->assertJsonPath('reasons.0.text', 'モルコートの施用から6か月未満です。重ねて追肥しないでください。')
            ->assertJsonPath('reasons.1.text', '前回の施肥から製品の頻度（週1回）の間隔に達していません。');
    }

    public function test_repotting_recovery_precedes_product_month_and_unknown_dose(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01', 'Asia/Tokyo'));
        $this->log('2026-06-30');
        $this->log('2026-06-15', attributes: ['work_type' => 'repotting', 'product_key' => null]);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('status', '確認')->assertJsonPath('due_on', '2026-09-30')
            ->assertJsonPath('reasons.0.text', '植え替え後2〜3週間の範囲です。根の回復を確認してください。')
            ->assertJsonPath('reasons.1.text', '今月は選択した製品の使用表の対象外です。')
            ->assertJsonPath('reasons.2.text', '用量・倍率は未確認です。容器の表示を確認してください。');
    }

    public function test_unconfirmed_and_out_of_growth_months_require_review(): void
    {
        $this->log('2026-05-20', 'gaviota_neo');
        foreach (['mini_cattleya', 'dendrobium_kingianum'] as $category) {
            $this->plant->update(['category' => $category]);
            $this->travelTo(Carbon::parse('2026-08-15', 'Asia/Tokyo'));
            $this->getJson($this->endpoint)->assertOk()
                ->assertJsonPath('status', '確認')->assertJsonPath('due_on', null)
                ->assertJsonPath('action', '株の状態や肥料の表示を確認する')
                ->assertJsonPath('reasons.0.type', 'guideline')
                ->assertJsonPath('evidence.guideline.status', '暫定案')
                ->assertJsonPath('evidence.product.dose.dilution', 2000);
        }
    }

    public function test_doses_do_not_extend_to_unsupported_categories_or_products(): void
    {
        $this->plant->update(['pot_size' => '4号', 'growing_medium' => 'bark_chips']);
        foreach ([
            ['vanda', 'hyponex_orchid'],
            ['furan', 'hyponex_orchid'],
            ['catasetum', 'hyponex_orchid'],
            ['lycaste', 'molcoat'],
            ['phalaenopsis', 'tosho'],
        ] as [$category, $product]) {
            $this->plant->update(['category' => $category]);
            $this->log('2026-05-20', $product);
            $this->getJson($this->endpoint)->assertOk()
                ->assertJsonPath('evidence.product.dose', '未確認（容器の表示を確認）');
        }

        $this->plant->update(['category' => 'cymbidium']);
        $this->log('2026-05-21', 'hyponex_orchid');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.product.dose', ['dilution' => 500, 'ml_per_2l' => 4]);

        $this->plant->update(['category' => 'cattleya']);
        $this->log('2026-05-22', 'hyponex_original');
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('evidence.product.dose.dilution', 2000);
    }

    public function test_guidelines_match_documented_sections_and_growth_months(): void
    {
        $expected = [
            'phalaenopsis' => ['コチョウラン', [5, 6, 7, 8, 9]],
            'cattleya' => ['カトレア', [4, 5, 6, 7, 8, 9]],
            'mini_phalaenopsis' => ['ミニコチョウラン', null],
            'cymbidium' => ['シンビジウム', [4, 5, 6, 7, 8, 9]],
            'dendrobium_kingianum' => ['デンドロビウム・キンギアナム系', [5, 6, 7]],
            'dendrobium_phalaen' => ['デンドロビウム・デンファレ系', [5, 6, 7, 8, 9]],
            'dendrobium_nobile' => ['デンドロビウム・ノビル系', null],
            'mini_cattleya' => ['ミニカトレア', null],
            'vanda' => ['バンダ', null],
            'paphiopedilum' => ['パフィオペディラム', [5, 6, 7, 8, 9, 10]],
            'furan' => ['フウラン', null],
            'coelogyne' => ['セロジネ', [5, 6, 7, 8, 9]],
            'catasetum' => ['カタセタム', null],
            'epidendrum' => ['エピデンドラム', null],
            'oncidium' => ['オンシジウム', null],
            'lycaste' => ['リカステ', null],
            'zygopetalum' => ['ジゴペタラム', [4, 5, 6, 7, 8, 9]],
            'odontoglossum' => ['オドントグロッサム', null],
        ];
        $guidelines = $this->resourceData('orchid-fertilizing-guidelines');
        $repotting = $this->resourceData('orchid-repotting-guidelines');
        $this->assertEqualsCanonicalizing(array_values(array_diff(OrchidPlant::CATEGORIES, ['other_orchid'])), array_keys($expected));
        $this->assertSame(array_keys($expected), array_keys($guidelines));
        foreach ($expected as $key => [$section, $months]) {
            $this->assertSame($section, $guidelines[$key]['section'], $key);
            $this->assertSame($section, $repotting[$key]['section'], $key);
            $this->assertSame($months, $guidelines[$key]['growth_months'], $key);
            $this->assertNotEmpty($guidelines[$key]['growth_months_source'], $key);
            $this->assertNotEmpty($guidelines[$key]['sources'], $key);
            $this->assertTrue($guidelines[$key]['provisional'], $key);
        }
    }

    public function test_fertilizing_guidelines_preserve_reviewed_source_and_season_details(): void
    {
        $guidelines = $this->resourceData('orchid-fertilizing-guidelines');
        $this->assertSame('ハイポネックスの原液の例（4〜9月）', $guidelines['cattleya']['growth_months_source']);
        $this->assertSame(['https://hyponex-gardenshop.net/hpgen/HPB/entries/8.html', 'https://www.joga.or.jp/%E3%82%AB%E3%83%88%E3%83%AC%E3%82%A2', 'https://www.pref.mie.lg.jp/fukyuc/hp/31289030012.htm'], $guidelines['cattleya']['sources']);
        $this->assertSame('JOGAは3〜6月に置肥2回と液肥を月2〜3回の例を示す。別の例として[ハイポネックス](https://hyponex-gardenshop.net/hpgen/HPB/entries/8.html)は植え替え約1か月後から、生育旺盛な4〜9月に「ハイポネックス原液」2,000倍を週1回とする。常時液肥を与えない。 **指定肥料:** 指定液肥6:6:6はメーカー表のカトレア欄（2,000倍、4〜6月）が基本例。モルコートは鉢号・材料別の上表を参照。', $guidelines['cattleya']['fertilizing']);
        $this->assertSame('洋ランのカテゴリ別栽培基準（試作）', $guidelines['cattleya']['document']);
        $this->assertSame([10, 11, 12, 1, 2, 3, 4], $guidelines['phalaenopsis']['rest_months']);
        $this->assertSame(['週1回'], $guidelines['phalaenopsis']['liquid_frequency']);
        $this->assertSame('5〜9月の生育期に薄い液肥を週1回、10〜翌4月は休むのが東海市の例。別例として[福岡市植物園](https://botanical-garden.city.fukuoka.lg.jp/soudan/)は植え替え約1か月後から2,000〜5,000倍（製品名記載なし）を水やり時に施す。両例の頻度・濃度を組み合わせた検証ではない。 **指定肥料:** 指定液肥6:6:6はメーカー表のコチョウラン欄（2,000倍、4〜6月・9〜10月）を基本例とする。固形のモルコートは鉢号・材料別の上表を参照。', $guidelines['phalaenopsis']['fertilizing']);
    }

    public function test_products_match_documented_numeric_examples(): void
    {
        $products = $this->resourceData('orchid-fertilizing-products');
        $this->assertSame([
            'cymbidium' => ['months' => [3, 4, 5, 6, 7, 8, 9], 'dilution' => 500, 'ml_per_2l' => 4],
            'dendrobium_nobile' => ['months' => [3, 4, 5, 6, 7], 'dilution' => 1000, 'ml_per_2l' => 2],
            'oncidium' => ['months' => [4, 5, 6, 9, 10], 'dilution' => 1000, 'ml_per_2l' => 2],
            'cattleya' => ['months' => [4, 5, 6], 'dilution' => 2000, 'ml_per_2l' => 1],
            'phalaenopsis' => ['months' => [4, 5, 6, 9, 10], 'dilution' => 2000, 'ml_per_2l' => 1],
            'general' => ['months' => [4, 5, 6, 9, 10], 'dilution' => 2000, 'ml_per_2l' => 1],
        ], $products['hyponex_orchid']['table']);
        $this->assertSame(7, $products['hyponex_orchid']['interval_days']);
        $this->assertSame(['cymbidium' => [4 => 7, 6 => 15, 7 => 18], 'listed' => [3 => 1, 4 => 2, 5 => 3]], $products['molcoat']['grams']);
        $this->assertSame(1000, $products['hyponex_original']['dilution']);
        $this->assertSame(2000, $products['gaviota_neo']['dilution']);
        $this->assertSame(7, $products['gaviota_neo']['interval_days']);
        $this->assertSame('https://www.10-40.jp/column_jp/detail.php?co=212', $products['tosho']['source']);
        $this->assertSame('4:6:2', $products['tosho']['npk']);
        $this->assertSame('東商「洋ランの肥料」500g', $products['tosho']['name']);
        $this->assertArrayNotHasKey('dilution', $products['tosho']);
        foreach ($products as $product) {
            $this->assertNotEmpty($product['document']);
            $this->assertTrue($product['provisional']);
        }
    }

    private function resourceData(string $name): array
    {
        return json_decode(file_get_contents(resource_path("data/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function historyEndpoint(): string
    {
        return "/api/orchid/plants/{$this->plant->getKey()}/fertilizations";
    }

    private function log(string $date, string $key = 'hyponex_orchid', array $attributes = []): WorkLog
    {
        return WorkLog::query()->create($attributes + [
            'user_id' => $this->owner->getKey(),
            'loggable_type' => 'plant',
            'loggable_id' => $this->plant->getKey(),
            'work_type' => 'fertilizing',
            'worked_at' => $date,
            'product_key' => $key,
        ]);
    }
}
