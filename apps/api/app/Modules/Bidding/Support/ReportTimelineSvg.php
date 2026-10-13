<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Support;

use Carbon\CarbonImmutable;

/**
 * The timeline chart of the result PDF (FEEDBACK_R1 §15.3): one step-after line per participant
 * (x = time from open to close, y = amount), the start price as a dashed reference line and
 * every extension as a dashed vertical marker. The best line is emphasised.
 *
 * mPDF handles Arabic text inside SVG poorly, so the SVG has no text at all: the legend and the
 * axis labels are rendered in HTML under the image. Built from ReportData::build()['data'].
 */
final class ReportTimelineSvg
{
    /** A categorical palette with 3:1 contrast on white (brand green first). */
    public const array PALETTE = ['#0E9F6E', '#2563EB', '#B7791F', '#7C3AED', '#DB2777', '#0891B2', '#4B5563', '#B3261E'];

    private const int WIDTH = 720;

    private const int HEIGHT = 280;

    private const int PAD = 16;

    /**
     * @param  array<string, mixed>  $data  ReportData::build()['data']
     * @return array{uri: string|null, legend: list<array{alias_no: int, color: string, best: bool}>, min_minor: int|null, max_minor: int|null}
     */
    public static function build(array $data): array
    {
        /** @var list<array{participant_id: string, alias_no: int, points: list<array{t: string|null, amount_minor: int|null, improved_best: bool}>}> $series */
        $series = $data['series'] ?? [];
        /** @var list<array<string, mixed>> $ranking */
        $ranking = $data['final_ranking'] ?? [];
        $best = collect($ranking)->firstWhere('is_best', true)['participant_id'] ?? null;

        $amounts = [];
        $times = [];

        foreach ($series as $line) {
            foreach ($line['points'] as $point) {
                if ($point['amount_minor'] !== null && $point['t'] !== null) {
                    $amounts[] = $point['amount_minor'];
                    $times[] = CarbonImmutable::parse($point['t'])->getTimestampMs();
                }
            }
        }

        if ($amounts === []) {
            return ['uri' => null, 'legend' => [], 'min_minor' => null, 'max_minor' => null];
        }

        $start = is_int($data['start_price_minor'] ?? null) ? $data['start_price_minor'] : null;

        if ($start !== null) {
            $amounts[] = $start;
        }

        $t0 = is_string($data['opened_at'] ?? null) ? CarbonImmutable::parse($data['opened_at'])->getTimestampMs() : min($times);
        $t1 = is_string($data['closed_at'] ?? null) ? CarbonImmutable::parse($data['closed_at'])->getTimestampMs() : max($times);
        $t1 = max($t1, max($times), $t0 + 1);
        $min = min($amounts);
        $max = max($amounts);

        if ($max === $min) {
            $max = $min + 1;
        }

        $x = static fn (int $t): float => self::PAD + ($t - $t0) / ($t1 - $t0) * (self::WIDTH - 2 * self::PAD);
        $y = static fn (int $amount): float => self::HEIGHT - self::PAD - ($amount - $min) / ($max - $min) * (self::HEIGHT - 2 * self::PAD);
        $fmt = static fn (float $v): string => number_format($v, 1, '.', '');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'" width="'.self::WIDTH.'" height="'.self::HEIGHT.'">';
        $svg .= '<rect x="0" y="0" width="'.self::WIDTH.'" height="'.self::HEIGHT.'" fill="#FFFFFF"/>';
        $svg .= '<line x1="'.self::PAD.'" y1="'.(self::HEIGHT - self::PAD).'" x2="'.(self::WIDTH - self::PAD).'" y2="'.(self::HEIGHT - self::PAD).'" stroke="#D1D5DB" stroke-width="1"/>';
        $svg .= '<line x1="'.self::PAD.'" y1="'.self::PAD.'" x2="'.self::PAD.'" y2="'.(self::HEIGHT - self::PAD).'" stroke="#D1D5DB" stroke-width="1"/>';

        if ($start !== null) {
            $svg .= '<line x1="'.self::PAD.'" y1="'.$fmt($y($start)).'" x2="'.(self::WIDTH - self::PAD).'" y2="'.$fmt($y($start)).'" stroke="#6B7280" stroke-width="1.5" stroke-dasharray="6,4"/>';
        }

        /** @var list<array{at: string|null}> $extensions */
        $extensions = $data['extensions'] ?? [];

        foreach ($extensions as $extension) {
            if (! is_string($extension['at'] ?? null)) {
                continue;
            }

            $at = CarbonImmutable::parse($extension['at'])->getTimestampMs();

            // An extension made while the competition was still scheduled happened before the
            // opening: it is not on the offers timeline (clamping it would draw a false marker at
            // the opening edge). The web timeline skips it the same way.
            if ($at < $t0 || $at > $t1) {
                continue;
            }

            $ex = $fmt($x($at));
            $svg .= '<line x1="'.$ex.'" y1="'.self::PAD.'" x2="'.$ex.'" y2="'.(self::HEIGHT - self::PAD).'" stroke="#9AA0A6" stroke-width="1" stroke-dasharray="3,3"/>';
        }

        $legend = [];

        foreach ($series as $index => $line) {
            $color = self::PALETTE[$index % count(self::PALETTE)];
            $isBest = $line['participant_id'] === $best;
            $points = [];
            $previous = null;

            foreach ($line['points'] as $point) {
                if ($point['amount_minor'] === null || $point['t'] === null) {
                    continue;
                }

                $px = $x(CarbonImmutable::parse($point['t'])->getTimestampMs());
                $py = $y($point['amount_minor']);

                // Step after: the amount holds until the next offer.
                if ($previous !== null) {
                    $points[] = $fmt($px).','.$fmt($previous);
                }

                $points[] = $fmt($px).','.$fmt($py);
                $previous = $py;
            }

            if ($points === []) {
                continue;
            }

            if ($previous !== null) {
                $points[] = $fmt((float) (self::WIDTH - self::PAD)).','.$fmt($previous);
            }

            $svg .= '<polyline points="'.implode(' ', $points).'" fill="none" stroke="'.$color.'" stroke-width="'.($isBest ? '4' : '2').'" stroke-linejoin="round"/>';
            $legend[] = ['alias_no' => (int) $line['alias_no'], 'color' => $color, 'best' => $isBest];
        }

        $svg .= '</svg>';

        return [
            'uri' => 'data:image/svg+xml;base64,'.base64_encode($svg),
            'legend' => $legend,
            'min_minor' => $min,
            'max_minor' => $max,
        ];
    }
}
