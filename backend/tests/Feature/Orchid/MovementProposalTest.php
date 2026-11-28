<?php

namespace Tests\Feature\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class MovementProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Site $site;

    private Zone $zone;

    private Plant $plant;

    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-27 10:00', 'Asia/Tokyo'));
        $this->owner = UserFactory::new()->create();
        $this->site = Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '拠点']);
        $this->zone = $this->zone('outdoor_shade');
        $this->plant = Plant::query()->create([
            'user_id' => $this->owner->getKey(), 'zone_id' => $this->zone->getKey(),
            'category' => 'cattleya', 'name' => '蘭',
        ]);
        $this->endpoint = "/api/orchid/plants/{$this->plant->getKey()}/movement-proposal";
        $this->actingAs($this->owner);
    }

    public function test_other_owners_and_other_plants_receive_404(): void
    {
        $this->actingAs(UserFactory::new()->create())->getJson($this->endpoint)->assertNotFound();
        $this->plant->update(['category' => 'tomato']);
        $this->actingAs($this->owner)->getJson($this->endpoint)->assertNotFound();
        $this->assertDatabaseEmpty('orchid_movement_proposals');
    }

    #[DataProvider('outdoorBoundaries')]
    public function test_outdoor_minimum_boundary(int|float $temperature, string $action, ?string $deadline): void
    {
        $this->forecast($temperature);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', $action)->assertJsonPath('status', $action)
            ->assertJsonPath('reasons.0.type', 'forecast')->assertJsonPath('due_on', $deadline)
            ->assertJsonPath('evidence.forecast.daily_minimum_c.2026-11-28', $temperature)
            ->assertJsonPath('evidence.guideline.minimum_c', 12)
            ->assertJsonPath('evidence.zone.exposure', 'outdoor_shade');
    }

    public static function outdoorBoundaries(): array
    {
        return [
            'below' => [11.9, '室内へ移動', '2026-11-28'],
            'equal' => [12, '今回は移動なし', null],
            'above' => [12.1, '今回は移動なし', null],
        ];
    }

    #[DataProvider('kingianumOutdoorBoundaries')]
    public function test_kingianum_outdoor_minimum_boundary(int|float $temperature, string $action, ?string $deadline): void
    {
        $this->plant->update(['category' => 'dendrobium_kingianum']);
        $this->forecast($temperature);
        $this->getJson($this->endpoint)->assertOk()
            ->assertJsonPath('action', $action)
            ->assertJsonPath('due_on', $deadline);
    }

    public static function kingianumOutdoorBoundaries(): array
    {
        return [
            'below' => [9.9, '室内へ移動', '2026-11-28'],
            'equal' => [10, '今回は移動なし', null],
            'above' => [10.1, '今回は移動なし', null],
            'old threshold' => [8, '室内へ移動', '2026-11-28'],
            'nine degrees' => [9, '室内へ移動', '2026-11-28'],
        ];
    }

    public function test_missing_forecast_and_unset_zone_are_reported(): void
    {
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('status', '確認')->assertJsonPath('reasons.0.type', 'forecast')
            ->assertJsonPath('unconfirmed.0', '屋外の最低気温予報を確認してください。');

        $this->zone->update(['exposure' => 'indoor']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('unconfirmed.0', '屋外の最低気温予報を確認してください。');

        $this->zone->update(['exposure' => null]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('status', '確認')->assertJsonPath('reasons.0.type', 'zone')
            ->assertJsonPath('unconfirmed.0', '置き場の環境を確認してください。');
    }

    public function test_outdoor_permission_requires_its_own_numeric_basis_and_includes_unranked_owned_zones(): void
    {
        $this->zone->update(['exposure' => 'indoor']);
        $shade = $this->zone('outdoor_shade');
        $sun = $this->zone('outdoor_part_sun');
        $otherSite = Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '別拠点']);
        $this->zone('outdoor_shade', $otherSite);
        $this->zone('outdoor_shade')->update(['cultivation_type' => 'vegetable']);
        $foreign = UserFactory::new()->create();
        $foreignSite = Site::query()->create(['user_id' => $foreign->getKey(), 'name' => '別の拠点']);
        $this->zone('outdoor_shade', $foreignSite);

        $this->forecast(14.9);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('unconfirmed.0', '室温の実測値を入力してください');
        $this->forecast(15);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '屋外へ移動してよい')
            ->assertJsonPath('status', '屋外へ移動してよい')->assertJsonPath('reasons.0.type', 'forecast')
            ->assertJsonPath('due_on', null)
            ->assertJsonPath('unconfirmed', [])
            ->assertJsonPath('destination_candidates', [
                $shade->only(['id', 'site_id', 'name', 'exposure']),
                $sun->only(['id', 'site_id', 'name', 'exposure']),
            ]);

        $this->plant->update(['category' => 'epidendrum']);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
            ->assertJsonPath('evidence.forecast', null)
            ->assertJsonPath('unconfirmed.1', '室温の実測値を入力してください');
    }

    public function test_empty_destinations_and_repeated_get_preserve_original_calculation(): void
    {
        $this->forecast(11);
        $result = $this->getJson($this->endpoint)->assertOk()->assertJsonCount(0, 'destination_candidates')
            ->assertJsonFragment(['type' => 'zone', 'text' => '条件に合う登録済みの置き場がありません。']);
        $this->travel(5)->minutes();
        $this->getJson($this->endpoint)->assertOk()->assertExactJson($result->json());
        $this->assertDatabaseCount('orchid_movement_proposals', 1);

        $destination = $this->zone('indoor');
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('destination_candidates.0.id', $destination->getKey());
        $this->assertDatabaseCount('orchid_movement_proposals', 2);
    }

    public function test_unidentified_matches_other_orchid_with_uncertainty(): void
    {
        foreach (['outdoor_shade', 'indoor', null] as $exposure) {
            $this->zone->update(['exposure' => $exposure]);
            $this->forecast(8);
            $this->plant->update(['category' => 'other_orchid']);
            $result = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認');
            $result->assertJsonPath('status', '確認')->assertJsonPath('reasons.'.($exposure === null ? '1' : '0').'.type', 'guideline');
            $this->assertNotNull($result->json('uncertainty'));

            $this->plant->update(['category' => OrchidPlant::UNIDENTIFIED]);
            $this->getJson($this->endpoint)->assertOk()->assertExactJson($result->json());
        }
    }

    public function test_guidelines_only_contain_the_eighteen_documented_categories(): void
    {
        $data = json_decode(file_get_contents(resource_path('data/orchid-movement-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(18, $data);
        $this->assertEqualsCanonicalizing(array_diff(OrchidPlant::CATEGORIES, ['other_orchid']), array_keys($data));
        foreach ($data as $entry) {
            $this->assertNotEmpty($entry['section']);
            $this->assertNotEmpty($entry['sources']);
            $this->assertTrue($entry['provisional']);
        }
    }

    public function test_guidelines_match_documented_temperature_sections(): void
    {
        $data = json_decode(file_get_contents(resource_path('data/orchid-movement-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            'phalaenopsis' => [
                15, null, 'コチョウラン',
                ['https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003086.html'],
                '通常の管理では最低15℃以上を目安にし、寒い時期は室内に置く。暖房の温風を直接当てない。東海市は購入した開花株について最低13℃を別途示しているが、一般管理の推奨値としては15℃以上を採用する。',
            ],
            'cattleya' => [
                12, 15, 'カトレア',
                ['https://www.joga.or.jp/%E3%82%AB%E3%83%88%E3%83%AC%E3%82%A2', 'https://www.pref.mie.lg.jp/fukyuc/hp/31289030012.htm'],
                '冬は室内などで最低12℃以上を目安にする。屋外管理は最低外気温が15℃以上となってから、風通しのよい場所で行う。三重県は冬10℃以上と記載しており、ここではJOGAの管理目安を採用した。',
            ],
            'mini_phalaenopsis' => [
                15, null, 'ミニコチョウラン',
                ['https://www.rakuten.co.jp/morimizuki/contents/mini/kochouran/sodatekata/'],
                '室内の18〜25℃程度を理想とし、冬はできれば最低15℃以上。冷える窓際や暖房の風を避ける。',
            ],
            'cymbidium' => [
                10, null, 'シンビジウム',
                ['https://www.joga.or.jp/シンビジューム'],
                '春〜秋は風通しよく、霜の前に室内へ。冬は最低10℃以上を管理の目安にする。',
            ],
            'dendrobium_kingianum' => [
                10, null, 'デンドロビウム・キンギアナム系',
                ['https://www.joga.or.jp/デンドロビューム-キンギアナムタイプ', 'https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003080.html'],
                '霜の心配がない時期は風通しのよい戸外、霜の前に室内へ。東海市は低温性の冬の最低温度を8℃以上とする。JOGAは交配種に約10℃必要なものもあるとし、個体差に注意する。',
            ],
            'dendrobium_phalaen' => [
                15, null, 'デンドロビウム・デンファレ系',
                ['https://www.joga.or.jp/デンドロビューム-デンファレタイプ', 'https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003080.html'],
                '高温性で、東海市は冬の最低15℃以上を示す。寒くなる前に室内へ入れる。ノビル系と同じ低温管理をしない。',
            ],
            'dendrobium_nobile' => [
                null, null, 'デンドロビウム・ノビル系',
                ['https://www.joga.or.jp/デンドロビューム-ノビルタイプ', 'https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003080.html'],
                '春〜秋は風通しのよい場所に置き、霜の前に室内へ。花芽形成に秋の低温が関係する。東海市は冬の目安を系統別表で10℃以上、年間表では5℃以上としており、品種差を考慮して管理を確認する。',
            ],
            'mini_cattleya' => [
                12, null, 'ミニカトレア',
                ['https://www.joga.or.jp/ミニカトレア', 'https://www.worldflower.net/shop/growth/g0007?ima=4121&site=w1'],
                '冬は室内の明るい場所に置き、最低12℃以上を目安にする。交配による差がある。',
            ],
            'vanda' => [
                15, null, 'バンダ',
                ['https://www.joga.or.jp/バンダ'],
                '暖かい時期は風通しのよい場所に置き、外気が15℃を下回る前に室内へ。冬に生育させる場合は最低15℃以上が望ましい。',
            ],
            'paphiopedilum' => [
                null, null, 'パフィオペディラム',
                ['https://www.joga.or.jp/パフィオペディラム'],
                '室内管理を基本とする。低温性から高温性まで幅があるため、一律の最低温度は決めず種類を確認する。',
            ],
            'furan' => [
                null, null, 'フウラン',
                ['https://www.engei.net/guides/detail?guide=1380'],
                '風通しよく管理し、冬は北風を避ける。凍結しない場所に置く。',
            ],
            'coelogyne' => [
                null, null, 'セロジネ',
                ['https://www.yasashi.info/se_00003g.htm', 'https://love-evergreen.com/evergreenpost/post/6624'],
                '高温性・低温性で耐寒性が異なる。出典でも高温性の最低温度は10℃以上と15℃を示す例があり、種類を確認して保温する。',
            ],
            'catasetum' => [
                10, null, 'カタセタム',
                ['https://yasashi.info/ka_00020g.htm', 'https://www.aos.org/orchid-care/care-sheets/catasetum-culture-sheet'],
                '寒くなる前に室内へ入れ、冬は10℃以上、可能なら13℃を目安に保温する。',
            ],
            'epidendrum' => [
                10, null, 'エピデンドラム',
                ['https://www.aos.org/orchid-care/orchid-care-basics/reedstem-epidendrum-culture'],
                '暖かい季節は環境に応じて屋外も可能。寒い地域では室内に取り込む。AOSの栽培例では夜間最低約10℃を保つが、種類により確認する。',
            ],
            'oncidium' => [
                10, null, 'オンシジウム',
                ['https://www.city.tokai.aichi.jp/business/1003004/1003061/1003075/1003082.html', 'https://www.joga.or.jp/オンシジューム'],
                '系統により異なる。暖かい時期は風通しよく、冬は室内へ。JOGAは冬10℃以上を望ましい管理例としている。',
            ],
            'lycaste' => [
                null, null, 'リカステ',
                ['https://www.joga.or.jp/リカステ'],
                '暑さへの強さに種類差がある。夏は涼しく風通しよく、冬は室内で管理する。',
            ],
            'zygopetalum' => [
                10, null, 'ジゴペタラム',
                ['https://www.joga.or.jp/ジゴペタラム'],
                '春〜秋は涼しく風通しのよい場所、冬は室内へ。JOGAは最低10℃あれば生育するとしている。',
            ],
            'odontoglossum' => [
                null, null, 'オドントグロッサム',
                ['https://www.joga.or.jp/オドントグロッサム', 'https://www.rhs.org.uk/plants/oncidium-orchids/cool/growing-guide'],
                '冷涼な環境を好み、特に日本の夏の高温に弱い。涼しい場所と風通しを確保し、品種に応じて冬の保温を確認する。',
            ],
        ];

        foreach ($expected as $category => [$minimum, $outdoorMinimum, $section, $sources, $placement]) {
            $entry = $data[$category];
            $this->assertSame($minimum, $entry['minimum_c'], $category);
            $this->assertSame($outdoorMinimum, $entry['outdoor_minimum_c'], $category);
            $this->assertSame($section.' / 温度・置き場所', $entry['section'], $category);
            $this->assertSame($sources, $entry['sources'], $category);
            $this->assertSame($placement, $entry['temperature_placement'], $category);
        }
    }

    public function test_only_the_plants_site_forecast_determines_the_proposal(): void
    {
        $otherSite = Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '別拠点']);
        foreach ([[$this->site, $otherSite], [$otherSite, $this->site]] as [$plantSite, $coldSite]) {
            $this->zone->update(['site_id' => $plantSite->getKey()]);
            $this->storeForecast(['2026-11-28T01:00' => 20], $plantSite);
            $this->storeForecast(['2026-11-28T01:00' => 5.5], $coldSite);
            $this->getJson($this->endpoint)->assertOk()
                ->assertJsonPath('action', '今回は移動なし')
                ->assertJsonPath('evidence.forecast.site_id', $plantSite->getKey())
                ->assertJsonPath('evidence.forecast.daily_minimum_c.2026-11-28', 20);
        }
    }

    public function test_deadline_is_the_first_cold_day(): void
    {
        $this->storeForecast(['2026-11-29T01:00' => 8, '2026-11-28T01:00' => 11]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('due_on', '2026-11-28');
    }

    public function test_deadline_includes_current_hour_and_ignores_completed_hours(): void
    {
        $this->travel(30)->minutes();
        $this->storeForecast(['2026-11-27T09:00' => 5, '2026-11-27T10:00' => 11]);
        $this->getJson($this->endpoint)->assertOk()->assertJsonPath('due_on', '2026-11-27')
            ->assertJsonPath('evidence.forecast.daily_minimum_c.2026-11-27', 11);
    }

    public function test_non_movement_responses_have_exact_keys_no_candidates_and_explain_null_deadline(): void
    {
        $this->zone('indoor');
        $this->zone('outdoor_part_sun');
        foreach (['outdoor_shade' => '今回は移動なし', 'indoor' => '確認'] as $exposure => $status) {
            $this->zone->update(['exposure' => $exposure]);
            $this->forecast(14);
            $response = $this->getJson($this->endpoint)->assertOk()
                ->assertJsonPath('status', $status)->assertJsonPath('due_on', null)
                ->assertJsonPath('destination_candidates', [])
                ->assertJsonFragment(['type' => 'guideline', 'text' => '移動期限を算出できる条件がありません。']);
            $this->assertEqualsCanonicalizing([
                'status', 'action', 'due_on', 'reasons', 'unconfirmed', 'uncertainty',
                'destination_candidates', 'evidence', 'calculated_at',
            ], array_keys($response->json()));
        }
    }

    public function test_failed_fetch_prevents_warm_weather_advice_but_preserves_cold_warning(): void
    {
        $message = '屋外の最低気温予報の最新の取得に失敗しています。予報を確認してください。';
        $this->storeForecast(['2026-11-28T01:00' => 20], failed: true);
        foreach (['indoor', 'outdoor_shade'] as $exposure) {
            $this->zone->update(['exposure' => $exposure]);
            $reply = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '確認')
                ->assertJsonPath('reasons.0.type', 'forecast')
                ->assertJsonPath('unconfirmed.0', $message)
                ->assertJsonPath('evidence.forecast.last_fetch_succeeded', false);
            $this->assertStringNotContainsString('屋外管理の条件である', implode(' ', array_column($reply->json('reasons'), 'text')));
            if ($exposure === 'indoor') {
                $reply->assertJsonPath('unconfirmed.1', '室温の実測値を入力してください');
            }
        }
        $this->storeForecast(['2026-11-28T01:00' => 11], failed: true);
        $reply = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('action', '室内へ移動')
            ->assertJsonPath('due_on', '2026-11-28')
            ->assertJsonPath('evidence.forecast.last_fetch_succeeded', false);
        $this->assertStringContainsString('最新の取得に失敗している保存済みの予報による', $reply->json('reasons.0.text'));
    }

    private function zone(string $exposure, ?Site $site = null): Zone
    {
        $site ??= $this->site;

        return Zone::query()->create([
            'user_id' => $site->getAttribute('user_id'), 'site_id' => $site->getKey(), 'name' => $exposure,
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => $exposure,
        ]);
    }

    private function forecast(float $temperature): void
    {
        $this->storeForecast([
            '2026-11-27T09:00' => 1,
            '2026-11-27T10:00' => 20,
            '2026-11-28T01:00' => $temperature,
            '2026-11-28T02:00' => 21,
        ]);
    }

    private function storeForecast(array $temperatures, ?Site $site = null, bool $failed = false): void
    {
        $now = now('Asia/Tokyo');
        $hourly = [];
        foreach ($temperatures as $time => $temperature) {
            $hourly[] = ['time' => $time, 'temperature_2m' => $temperature];
        }
        DB::table('site_weather_forecasts')->updateOrInsert(['site_id' => ($site ?? $this->site)->getKey()], [
            'last_success_at' => $failed ? $now->copy()->subWeek() : $now,
            'last_failure_at' => $failed ? $now : null,
            'hourly' => json_encode($hourly, JSON_THROW_ON_ERROR),
        ]);
    }
}
