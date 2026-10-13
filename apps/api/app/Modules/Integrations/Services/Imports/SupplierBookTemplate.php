<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services\Imports;

use App\Modules\Catalog\Models\Category;
use App\Modules\Integrations\Enums\ExportFormat;
use App\Modules\Integrations\Services\Spreadsheets\SheetData;
use App\Modules\Integrations\Services\Spreadsheets\SpreadsheetWriter;

/**
 * `GET /vendors/imports/template?format=csv|xlsx` (FEEDBACK_R1 §10.4): the supplier book's
 * simple template (name, email, phone, contact_name, categories, tags, cr_number, city, notes).
 *
 *   CSV   the header row, UTF-8 with BOM.
 *   XLSX  sheet `suppliers` (header and one example row), sheet `Read me` (each column in Arabic
 *         and English), sheet `Lists` (the platform categories: code and both names).
 *
 * Arabic headers are accepted as well (VendorColumns::ALIASES).
 */
final readonly class SupplierBookTemplate
{
    public function __construct(private SpreadsheetWriter $writer) {}

    public function build(ExportFormat $format): string
    {
        $header = new SheetData('suppliers', [VendorColumns::SUPPLIER_BOOK]);

        if ($format === ExportFormat::Csv) {
            return $this->writer->write($format, [$header]);
        }

        $lists = [['category_code', 'الاسم', 'Name']];

        foreach (Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get() as $category) {
            $lists[] = [$category->code, (string) $category->translated('name', 'ar'), (string) $category->translated('name', 'en')];
        }

        return $this->writer->write($format, [
            $header,
            new SheetData('Read me', $this->readMe()),
            new SheetData('Lists', $lists),
        ]);
    }

    /**
     * @return list<list<string>>
     */
    private function readMe(): array
    {
        $rows = [['column', 'required', 'الوصف', 'Description']];

        foreach (VendorColumns::SUPPLIER_BOOK as $column) {
            $rows[] = [
                $column,
                in_array($column, VendorColumns::REQUIRED, true) ? 'yes' : 'no',
                self::trans('integrations.import.supplier_template.columns.'.$column, 'ar'),
                self::trans('integrations.import.supplier_template.columns.'.$column, 'en'),
            ];
        }

        $rows[] = [];
        $rows[] = ['', '', self::trans('integrations.import.supplier_template.notes', 'ar'), self::trans('integrations.import.supplier_template.notes', 'en')];

        return $rows;
    }

    private static function trans(string $key, string $locale): string
    {
        $value = __($key, [], $locale);

        return is_string($value) ? $value : $key;
    }
}
