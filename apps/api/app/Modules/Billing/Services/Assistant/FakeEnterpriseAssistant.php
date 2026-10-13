<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use App\Modules\Billing\Contracts\EnterpriseAssistant;
use App\Modules\Billing\Data\AssistantFields;
use App\Modules\Billing\Data\AssistantOutput;
use App\Modules\Billing\Data\AssistantPrompt;
use App\Modules\Billing\Enums\AssistantStage;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Services\EnterpriseLeadSummary;

/**
 * «مساعد بافو» without a model (`BAFO_AI_DRIVER=fake`): deterministic scripted replies for tests,
 * local runs and demos, with no key and no network.
 *
 * It asks the questions of AssistantInstructions in order (the page greeting asks the first),
 * reads the visitor's answer to the pending question with simple patterns (numbers with «ألف» /
 * «مليون» / k / m, ERP and timeline keywords, the first e-mail), accepts «تخطي» / "skip" except
 * for the three required fields, then shows the summary (`confirming`) and proposes `confirmed`
 * on «نعم» / "yes". The pending question is the one its previous reply ended with. Like the
 * real driver it only proposes: the server validates and gates every turn.
 */
final class FakeEnterpriseAssistant implements EnterpriseAssistant
{
    public const string MODEL = 'fake';

    /**
     * Question key => the schema fields it fills.
     *
     * @var array<string, list<string>>
     */
    private const array STEPS = [
        'company_name' => ['company_name'],
        'contact_name' => ['contact_name'],
        'email' => ['email'],
        'phone' => ['phone'],
        'team' => ['procurement_staff_count', 'users_count'],
        'procurement_value' => ['procurement_value', 'procurement_value_period'],
        'erp' => ['erp', 'erp_other'],
        'suppliers' => ['active_suppliers_count', 'approved_suppliers_count'],
        'budget' => ['budget'],
        'timeline' => ['timeline'],
        'message' => ['message'],
    ];

    private const array REQUIRED_STEPS = ['company_name', 'contact_name', 'email'];

    private const array SKIP_WORDS = ['skip', 'next', 'pass', 'تخطي', 'تخطى', 'تجاوز', 'لا أعرف', 'لا اعرف', 'لا يوجد تعليق'];

    private const array CONFIRM_WORDS = ['نعم', 'أؤكد', 'اؤكد', 'أكد', 'موافق', 'تأكيد', 'أرسل', 'ارسل', 'yes', 'confirm', 'send'];

    public function respond(AssistantPrompt $prompt): AssistantOutput
    {
        $locale = $prompt->locale;
        $text = trim($prompt->latestMessage());

        if ($prompt->stage === AssistantStage::Confirming) {
            return self::matchesAny($text, self::CONFIRM_WORDS)
                ? $this->turn(self::line('sent', $locale), [], AssistantStage::Confirmed)
                : $this->turn(self::line('confirm_again', $locale), [], AssistantStage::Confirming);
        }

        $step = $this->pendingStep($prompt);
        $skip = self::matchesAny($text, self::SKIP_WORDS) && mb_strlen($text) <= 20;

        if ($skip && in_array($step, self::REQUIRED_STEPS, true)) {
            return $this->turn(self::line('required', $locale).' '.self::question($step, $locale), [], AssistantStage::Collecting);
        }

        $fields = $skip ? [] : $this->parse($step, $text);

        if ($fields === null) {
            return $this->turn(self::line('invalid_email', $locale).' '.self::question($step, $locale), [], AssistantStage::Collecting);
        }

        $next = $this->stepAfter($step);

        if ($next !== null) {
            return $this->turn(self::line('ack', $locale).' '.self::question($next, $locale), $fields, AssistantStage::Collecting);
        }

        $gathered = $prompt->fields->merge(AssistantFields::fromModel($fields));
        $missing = $gathered->missingRequired();

        if ($missing !== []) {
            return $this->turn(self::line('required', $locale).' '.self::question($missing[0], $locale), $fields, AssistantStage::Collecting);
        }

        $summary = array_map(
            static fn (array $row): string => '• '.$row[0].': '.$row[1],
            EnterpriseLeadSummary::rows(new EnterpriseLead($gathered->leadData()), $locale),
        );

        return $this->turn(
            implode("\n", [self::line('summary_intro', $locale), ...$summary, self::line('summary_confirm', $locale)]),
            $fields,
            AssistantStage::Confirming,
        );
    }

    /**
     * The question the previous reply ended with; the first one (asked by the page greeting) when
     * there is no assistant turn yet.
     */
    private function pendingStep(AssistantPrompt $prompt): string
    {
        $previous = null;

        foreach ($prompt->history as $turn) {
            if ($turn['role'] === 'assistant') {
                $decoded = json_decode($turn['content'], true);
                $previous = is_array($decoded) && is_string($decoded['reply'] ?? null) ? $decoded['reply'] : null;
            }
        }

        if ($previous === null) {
            return array_key_first(self::STEPS);
        }

        foreach (array_keys(self::STEPS) as $step) {
            if (str_ends_with($previous, self::question($step, $prompt->locale))) {
                return $step;
            }
        }

        // The server replaced the reply (for example "I still need: …"): ask the first missing
        // required detail, else the first question nobody answered.
        foreach (self::STEPS as $step => $fields) {
            $leadFields = array_map(static fn (string $field): string => match ($field) {
                'procurement_value' => 'procurement_value_minor',
                'budget' => 'budget_minor',
                'erp' => 'erp_system',
                default => $field,
            }, $fields);

            if (array_filter($leadFields, static fn (string $field): bool => ($prompt->fields->values[$field] ?? null) !== null) === []) {
                return $step;
            }
        }

        return array_key_last(self::STEPS);
    }

    private function stepAfter(string $step): ?string
    {
        $steps = array_keys(self::STEPS);
        $index = array_search($step, $steps, true);

        return $index === false ? null : ($steps[$index + 1] ?? null);
    }

    /**
     * The schema fields read from the answer; null when the e-mail answer holds no e-mail.
     *
     * @return array<string, mixed>|null
     */
    private function parse(string $step, string $text): ?array
    {
        $digits = self::westernDigits($text);

        return match ($step) {
            'company_name', 'contact_name', 'message' => [$step => $text],
            'email' => preg_match('/[^\s@<>"]+@[^\s@<>"]+\.[^\s@<>".,;]+/u', $text, $match) === 1 ? ['email' => $match[0]] : null,
            'phone' => ['phone' => preg_replace('/[^\d+]/', '', $digits)],
            'team' => self::pair($digits, 'procurement_staff_count', 'users_count'),
            'suppliers' => self::pair($digits, 'active_suppliers_count', 'approved_suppliers_count'),
            'procurement_value' => [
                'procurement_value' => self::amount($digits),
                'procurement_value_period' => self::matchesAny($text, ['شهري', 'شهرياً', 'شهريا', 'بالشهر', 'month']) ? 'monthly' : 'annual',
            ],
            'budget' => ['budget' => self::amount($digits)],
            'erp' => self::erp($text),
            'timeline' => ['timeline' => self::timeline($digits)],
            default => [],
        };
    }

    /**
     * @return array<string, int|null>
     */
    private static function pair(string $digits, string $first, string $second): array
    {
        preg_match_all('/\d[\d,]*/', $digits, $matches);
        $numbers = array_map(static fn (string $number): int => (int) str_replace(',', '', $number), $matches[0]);

        return [$first => $numbers[0] ?? null, $second => $numbers[1] ?? null];
    }

    /** "5 ملايين" / "2.5m" / "800 ألف" / "1,200,000" → whole riyals. */
    private static function amount(string $digits): ?int
    {
        if (preg_match('/(\d[\d,]*)(?:\.(\d+))?\s*(مليون|ملايين|million|m\b|ألف|الف|آلاف|thousand|k\b)?/iu', $digits, $match) !== 1) {
            return null;
        }

        $whole = (int) str_replace(',', '', $match[1]);
        $fraction = $match[2] ?? '';
        $unit = mb_strtolower($match[3] ?? '');
        $multiplier = match (true) {
            in_array($unit, ['مليون', 'ملايين', 'million', 'm'], true) => 1_000_000,
            in_array($unit, ['ألف', 'الف', 'آلاف', 'thousand', 'k'], true) => 1_000,
            default => 1,
        };

        // Integer arithmetic only: "2.5m" = 2 × 1,000,000 + 5 × 100,000.
        $fractionValue = $fraction === '' ? 0 : intdiv((int) $fraction * $multiplier, 10 ** strlen($fraction));

        return $whole * $multiplier + $fractionValue;
    }

    /**
     * @return array{erp: string, erp_other: string|null}
     */
    private static function erp(string $text): array
    {
        $erp = match (true) {
            self::matchesAny($text, ['sap', 'ساب']) => 'sap',
            self::matchesAny($text, ['oracle', 'أوراكل', 'اوراكل']) => 'oracle',
            self::matchesAny($text, ['dynamics', 'داينمكس', 'دايناميكس']) => 'dynamics',
            self::matchesAny($text, ['odoo', 'أودو', 'اودو']) => 'odoo',
            self::matchesAny($text, ['none', 'لا يوجد', 'لا نستخدم', 'no erp']) => 'none',
            default => 'other',
        };

        return ['erp' => $erp, 'erp_other' => $erp === 'other' ? $text : null];
    }

    private static function timeline(string $digits): string
    {
        return match (true) {
            self::matchesAny($digits, ['فور', 'الآن', 'حالا', 'asap', 'immediately', 'now']) => 'asap',
            preg_match('/\b(12|١٢)\b|سنة|year/u', $digits) === 1 => 'within_12_months',
            preg_match('/\b6\b|ستة|six/u', $digits) === 1 => 'within_6_months',
            preg_match('/\b3\b|ثلاث|three/u', $digits) === 1 => 'within_3_months',
            default => 'exploring',
        };
    }

    /**
     * @param  list<string>  $words
     */
    private static function matchesAny(string $text, array $words): bool
    {
        $text = mb_strtolower($text);

        foreach ($words as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }

        return false;
    }

    private static function westernDigits(string $text): string
    {
        return strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٬' => ',', '٫' => '.',
        ]);
    }

    private static function question(string $step, string $locale): string
    {
        return self::line('questions.'.$step, $locale);
    }

    private static function line(string $key, string $locale): string
    {
        $line = __('billing.assistant.fake.'.$key, [], $locale);

        return is_string($line) ? $line : $key;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function turn(string $reply, array $fields, AssistantStage $stage): AssistantOutput
    {
        return AssistantOutput::turn($reply, $fields, $stage, self::MODEL);
    }
}
