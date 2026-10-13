<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Support;

/**
 * The logo chevrons next to prices in the result PDF (FEEDBACK_R1 §13.2, item 13), as small SVG
 * data URIs (mPDF renders them as images; no text inside):
 *
 *   tender   best → green down, others → red up
 *   auction  best → green up,   others → red down
 *
 * Geometry from `assets/brand/02_logo_files/vector-source/icon_master.svg`, each chevron centred
 * in its own 0 0 200 200 box; never mirrored in RTL.
 */
final class ReportChevron
{
    public const string GREEN = '#0E9F6E';

    public const string RED = '#B3261E';

    public static function forPrice(string $direction, bool $isBest): string
    {
        $bestPointsDown = $direction !== 'auction';
        $down = $isBest ? $bestPointsDown : ! $bestPointsDown;

        return self::dataUri($down ? 'down' : 'up', $isBest ? self::GREEN : self::RED);
    }

    public static function dataUri(string $shape, string $color): string
    {
        $polyline = $shape === 'down'
            ? '<polyline points="45,55 100,145 155,55" fill="none" stroke="'.$color.'" stroke-width="32" stroke-linecap="round" stroke-linejoin="round"/>'
            : '<polyline points="55,130 100,70 145,130" fill="none" stroke="'.$color.'" stroke-width="22" stroke-linecap="round" stroke-linejoin="round"/>';

        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200" width="200" height="200">'.$polyline.'</svg>');
    }

    /**
     * A solid rectangle (a ranking bar or a legend swatch) as an SVG image. mPDF drops the
     * background of an empty `div` inside a table cell, so the PDF draws bars as images sized in
     * millimetres instead.
     */
    public static function swatch(string $color): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 10" width="100" height="10" preserveAspectRatio="none"><rect width="100" height="10" fill="'.$color.'"/></svg>');
    }
}
