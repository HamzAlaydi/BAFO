<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services\Imports;

/**
 * The vendor import and export columns (ARCHITECTURE §14.7), in template order.
 */
final class VendorColumns
{
    /**
     * @var list<string>
     */
    public const array ALL = [
        'external_system',
        'external_id',
        'name',
        'name_en',
        'cr_number',
        'vat_number',
        'email',
        'contact_name',
        'phone',
        'region_code',
        'city',
        'category_codes',
        'status',
    ];

    /**
     * The supplier book's own columns (FEEDBACK_R1 §10.4), accepted in every import:
     * `categories` (category codes or localised names) and `tags` (created when missing),
     * both `;`-separated, and `notes`.
     *
     * @var list<string>
     */
    public const array SUPPLIER_BOOK_EXTRA = ['categories', 'tags', 'notes'];

    /**
     * The supplier book template (FEEDBACK_R1 §10.4), in order.
     *
     * @var list<string>
     */
    public const array SUPPLIER_BOOK = ['name', 'email', 'phone', 'contact_name', 'categories', 'tags', 'cr_number', 'city', 'notes'];

    /**
     * Arabic and English header spellings people use, mapped to the column (FEEDBACK_R1 §10.4:
     * "AR or EN headers are accepted"). Compared lowercased and trimmed.
     *
     * @var array<string, string>
     */
    public const array ALIASES = [
        'الاسم' => 'name', 'اسم المورد' => 'name', 'اسم الشركة' => 'name', 'supplier' => 'name', 'supplier name' => 'name', 'company' => 'name',
        'البريد الإلكتروني' => 'email', 'البريد الالكتروني' => 'email', 'البريد' => 'email', 'e-mail' => 'email', 'email address' => 'email',
        'الجوال' => 'phone', 'رقم الجوال' => 'phone', 'الهاتف' => 'phone', 'رقم الهاتف' => 'phone', 'mobile' => 'phone', 'phone number' => 'phone',
        'اسم المسؤول' => 'contact_name', 'جهة الاتصال' => 'contact_name', 'المسؤول' => 'contact_name', 'contact' => 'contact_name', 'contact person' => 'contact_name',
        'التخصصات' => 'categories', 'التخصص' => 'categories', 'الفئات' => 'categories', 'الفئة' => 'categories', 'specialties' => 'categories', 'category' => 'categories',
        'الوسوم' => 'tags', 'الوسم' => 'tags', 'tag' => 'tags',
        'السجل التجاري' => 'cr_number', 'رقم السجل التجاري' => 'cr_number', 'cr' => 'cr_number', 'commercial registration' => 'cr_number',
        'المدينة' => 'city',
        'ملاحظات' => 'notes', 'الملاحظات' => 'notes', 'note' => 'notes',
    ];

    /**
     * @var list<string>
     */
    public const array REQUIRED = ['name', 'email'];

    /**
     * Every column an import reads: the full template plus the supplier book's own.
     *
     * @return list<string>
     */
    public static function accepted(): array
    {
        return [...self::ALL, ...self::SUPPLIER_BOOK_EXTRA];
    }

    /**
     * The column a header cell names, or null.
     */
    public static function resolve(string $header): ?string
    {
        $name = mb_strtolower(trim(str_replace("\u{FEFF}", '', $header)));

        if (in_array($name, self::accepted(), true)) {
            return $name;
        }

        return self::ALIASES[$name] ?? null;
    }

    /** Separator of `category_codes`, `categories` and `tags`. */
    public const string LIST_SEPARATOR = ';';
}
