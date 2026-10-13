<?php

declare(strict_types=1);

use App\Modules\Bidding\Services\ReportData;
use App\Modules\Bidding\Services\ReportGenerator;
use App\Modules\Bidding\Support\ReportChevron;
use App\Modules\Bidding\Support\ReportTimelineSvg;
use App\Modules\Competitions\Actions\CloseDueCompetition;
use App\Modules\Competitions\Database\Factories\CompetitionFactory;
use App\Modules\Competitions\Enums\MustBeat;
use App\Support\Pdf\PdfRenderer;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Bidding\Scenario;

/*
|--------------------------------------------------------------------------
| Report charts (FEEDBACK_R1 §15, item 14)
|--------------------------------------------------------------------------
|
| GET …/report/data feeds the web views (summary table, bars, timeline); the PDF gets a charts
| section built from the same numbers.
|
*/

beforeEach(function () {
    Storage::fake('private');
    Queue::fake();
});

/**
 * Participant 1 wins with 9 500 000 after 0 opened with 9 900 000 and improved to 9 600 000.
 */
function chartScenario(object $test, bool $close = true): Scenario
{
    $s = Scenario::make($test, fn (CompetitionFactory $f) => $f->withoutFinalWindow()->live()->blind(), 3, [
        'start_price_minor' => 10_000_000,
        'min_step_bps' => 50,
        'min_step_minor' => null,
        'must_beat' => MustBeat::Own,
        'auto_extend_enabled' => false,
        'auto_extend_window_seconds' => null,
        'auto_extend_by_seconds' => null,
        'auto_extend_max' => null,
        'hard_stop_at' => null,
    ]);
    $s->offer(0, 9_900_000)->assertCreated();
    $s->offer(1, 9_800_000)->assertCreated();
    $s->offer(0, 9_600_000)->assertCreated();
    $s->offer(1, 9_500_000)->assertCreated();

    if ($close) {
        $test->travelTo($s->competition->effective_close_at->addSecond());
        app(CloseDueCompetition::class)->handle($s->competition->id);
        $s->refresh();
    }

    return $s;
}

it('is not available before the first close, and is issuer only', function () {
    $s = chartScenario($this, close: false);

    $s->actingAs($s->issuer);
    $this->getJson($s->url('report/data'))->assertStatus(409)->assertJsonPath('code', 'report_not_available');

    $s->actingAs($s->bidder(0));
    $this->getJson($s->url('report/data'))->assertForbidden();
});

it('returns the ranking, the series, the extensions and the summary after the close', function () {
    $s = chartScenario($this);
    $s->actingAs($s->issuer);

    $data = $this->getJson($s->url('report/data'))->assertOk()->assertJsonPath('meta.truncated', false)->json('data');

    expect(array_keys($data))->toBe(['direction', 'currency', 'start_price_minor', 'opened_at', 'closed_at', 'final_ranking', 'series', 'extensions', 'summary'])
        ->and($data['direction'])->toBe('tender')
        ->and($data['start_price_minor'])->toBe(10_000_000)
        ->and($data['final_ranking'][0])->toMatchArray([
            'participant_id' => $s->participant(1)->public_id,
            'alias_no' => $s->participant(1)->alias_no,
            'rank' => 1,
            'amount_minor' => 9_500_000,
            'first_amount_minor' => 9_800_000,
            'offers_count' => 2,
            'is_best' => true,
            'awarded' => false,
        ])
        ->and($data['final_ranking'][0]['organization']['name'])->toBe($s->participant(1)->organization->name)
        ->and($data['final_ranking'][1]['rank'])->toBe(2)
        ->and($data['final_ranking'][2])->toMatchArray(['rank' => null, 'amount_minor' => null, 'is_best' => false, 'offers_count' => 0])
        ->and(collect($data['series'])->firstWhere('participant_id', $s->participant(0)->public_id)['points'])->toHaveCount(2)
        ->and(array_column(collect($data['series'])->firstWhere('participant_id', $s->participant(0)->public_id)['points'], 'amount_minor'))->toBe([9_900_000, 9_600_000])
        ->and(array_column(collect($data['series'])->firstWhere('participant_id', $s->participant(0)->public_id)['points'], 'improved_best'))->toBe([true, true])
        ->and($data['extensions'])->toBe([])
        ->and($data['summary'])->toMatchArray([
            'offers_count' => 4,
            'participants_joined' => 3,
            'participants_with_offers' => 2,
            'best_improvements_count' => 4,
            'extension_count' => 0,
        ])
        ->and($data['summary']['improvement_vs_start_bps'])->toBe(500);
});

it('keeps the first, the last and every improvement beyond the point limit', function () {
    $s = chartScenario($this);

    $result = app(ReportData::class)->build($s->competition, maxPoints: 3);
    $points = collect($result['data']['series'])->firstWhere('participant_id', $s->participant(0)->public_id)['points'];

    expect($result['truncated'])->toBeTrue()
        ->and(array_column($points, 'amount_minor'))->toBe([9_900_000, 9_600_000]);
});

it('adds the charts section to the PDF with bars, a text-free timeline and price chevrons', function () {
    $s = chartScenario($this);
    $data = app(ReportGenerator::class)->data($s->competition, 'ar');
    $html = view(ReportGenerator::VIEW, [...$data, 'locale' => 'ar', 'direction' => 'rtl'])->render();

    expect($html)->toContain('الرسوم البيانية', 'الترتيب النهائي', 'العروض عبر الزمن', 'الخط المتقطع الأفقي: سعر البداية.')
        ->toContain('data:image/svg+xml;base64,')
        ->toContain('width: 100%;')
        ->toContain(ReportChevron::forPrice('tender', true))
        ->toContain(ReportChevron::forPrice('tender', false))
        ->and($data['charts']['bars'][0]['percent'])->toBe(99)
        ->and($data['charts']['bars'][0]['best'])->toBeTrue()
        ->and($data['charts']['timeline']['legend'])->toHaveCount(2);

    // Bars and legend swatches are images sized in millimetres: mPDF drops the background of an
    // empty div inside a table cell, so a div bar would print nothing.
    expect($html)->toContain('src="'.ReportChevron::swatch(ReportChevron::GREEN).'" width="'.$data['charts']['bars'][0]['width_mm'].'mm"')
        ->toContain('src="'.$data['charts']['timeline']['legend'][0]['swatch'].'" width="5mm"')
        ->not->toContain('<div style="background-color')
        ->and($data['charts']['bars'][0]['width_mm'])->toBe(75.2);

    $svg = base64_decode(substr((string) $data['charts']['timeline']['uri'], strlen('data:image/svg+xml;base64,')));

    expect($svg)->toContain('<polyline', 'stroke-dasharray="6,4"')->not->toContain('<text');

    // The PDF still renders with the charts.
    expect(app(PdfRenderer::class)->render(ReportGenerator::VIEW, $data, 'ar'))->toStartWith('%PDF');
});

it('draws only the extensions inside the offers window on the PDF timeline', function () {
    $data = [
        'start_price_minor' => 10_000_000,
        'opened_at' => '2026-11-09T10:00:00.000Z',
        'closed_at' => '2026-11-09T12:00:00.000Z',
        'final_ranking' => [['participant_id' => 'p1', 'is_best' => true]],
        'series' => [['participant_id' => 'p1', 'alias_no' => 1, 'points' => [
            ['t' => '2026-11-09T10:05:00.000Z', 'amount_minor' => 9_900_000, 'improved_best' => true],
            ['t' => '2026-11-09T11:58:00.000Z', 'amount_minor' => 9_500_000, 'improved_best' => true],
        ]]],
        'extensions' => [
            // Made while the competition was still scheduled: before the opening, so not drawn.
            ['at' => '2026-11-09T09:30:00.000Z', 'kind' => 'manual', 'new_close_at' => '2026-11-09T11:55:00.000Z'],
            ['at' => '2026-11-09T11:57:00.000Z', 'kind' => 'auto', 'new_close_at' => '2026-11-09T12:00:00.000Z'],
        ],
    ];

    $svg = base64_decode(substr((string) ReportTimelineSvg::build($data)['uri'], strlen('data:image/svg+xml;base64,')));

    expect(substr_count($svg, 'stroke-dasharray="3,3"'))->toBe(1);
});

it('points the best chevron the winning way', function () {
    $decode = static fn (string $uri): string => base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')));

    expect($decode(ReportChevron::forPrice('tender', true)))->toContain('45,55 100,145 155,55', '#0E9F6E')
        ->and($decode(ReportChevron::forPrice('tender', false)))->toContain('55,130 100,70 145,130', '#B3261E')
        ->and($decode(ReportChevron::forPrice('auction', true)))->toContain('55,130 100,70 145,130', '#0E9F6E')
        ->and($decode(ReportChevron::forPrice('auction', false)))->toContain('45,55 100,145 155,55', '#B3261E');
});
