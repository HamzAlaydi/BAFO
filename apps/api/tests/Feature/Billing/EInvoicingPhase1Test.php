<?php

declare(strict_types=1);

use App\Modules\Billing\Actions\InvoicePayment;
use App\Modules\Billing\Actions\IssueEInvoice;
use App\Modules\Billing\Actions\RecordCreditNote;
use App\Modules\Billing\Contracts\EInvoicing;
use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Enums\InvoiceType;
use App\Modules\Billing\Events\InvoiceIssued;
use App\Modules\Billing\Http\Resources\InvoiceResource;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Services\EInvoicing\EInvoicingManager;
use App\Modules\Billing\Services\EInvoicing\EInvoicingNotConfigured;
use App\Modules\Billing\Services\EInvoicing\FakeEInvoicing;
use App\Modules\Billing\Services\EInvoicing\Phase1EInvoicing;
use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use App\Modules\Billing\Services\EInvoicing\ZatcaQr;
use App\Modules\Billing\Services\InvoiceDocument;
use App\Modules\Identity\Models\Organization;
use App\Modules\Notifications\Data\NotificationSubject;
use App\Modules\Notifications\Notifications\InvoiceIssuedNotification;
use App\Support\Audit\AuditLog;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use App\Support\Files\File;
use App\Support\Pdf\PdfRenderer;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Billing\Billing;

/*
| ZATCA phase 1 (generation): the `phase1` e-invoicing driver, the QR on the PDF, the refusal of
| the `fake` driver in production and the held (pending) invoices of an unconfigured seller.
*/

/**
 * A configured seller (bafo.billing.seller).
 *
 * @return array<string, string>
 */
function einvoicingSeller(): array
{
    return [
        'name_ar' => 'شركة بافو للتقنية',
        'name_en' => 'BAFO Technology Co.',
        'vat_number' => '310122393500003',
        'cr_number' => '1010101010',
        'address' => 'الرياض، المملكة العربية السعودية',
    ];
}

beforeEach(function () {
    Storage::fake('private');
    config([
        'bafo.billing.einvoicing.driver' => Phase1EInvoicing::NAME,
        'bafo.billing.seller' => einvoicingSeller(),
    ]);
});

/**
 * A succeeded payment of 1,500.00 + VAT 225.00 and its invoice (InvoicePayment: created, then issued).
 */
function einvoicingPaidInvoice(?Organization $organization = null): Invoice
{
    $payment = Payment::factory()->succeeded()->create($organization === null ? [] : ['organization_id' => $organization->id]);
    $payment->lines()->create([
        'kind' => 'plan', 'description' => ['ar' => 'باقة برو — شهري', 'en' => 'Pro plan, monthly'],
        'quantity' => 1, 'unit_price_minor' => 150_000, 'net_minor' => 150_000,
    ]);

    return app(InvoicePayment::class)->handle($payment, Actor::system()) ?? throw new RuntimeException('no invoice');
}

/**
 * Every image of the PDF, decoded as a QR code: the PNG XObjects mPDF embeds are rebuilt into
 * PNG files (their stream is the PNG's IDAT data) and read back with chillerlan/php-qrcode.
 *
 * @return list<string>
 */
function einvoicingPdfQrCodes(string $pdf): array
{
    preg_match_all('/<<(?<dict>[^>]*?\/Subtype \/Image.*?)>>\s*stream\r?\n/s', $pdf, $matches, PREG_OFFSET_CAPTURE);
    $codes = [];

    foreach ($matches[0] as $index => [$header, $offset]) {
        $dict = $matches['dict'][$index][0];
        preg_match('/\/Width (\d+)/', $dict, $width);
        preg_match('/\/Height (\d+)/', $dict, $height);
        preg_match('/\/Length (\d+)/', $dict, $length);
        $colorType = str_contains($dict, '/DeviceGray') ? 0 : 2;
        $data = substr($pdf, $offset + strlen($header), (int) $length[1]);

        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));
        $png = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', (int) $width[1], (int) $height[1], 8, $colorType, 0, 0, 0))
            .$chunk('IDAT', $data)
            .$chunk('IEND', '');

        $codes[] = (string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);
    }

    return $codes;
}

/**
 * The invoice document as the HTML InvoiceDocument hands to the PDF renderer, to read its text
 * (the PDF's text is subset-encoded).
 */
function einvoicingHtml(Invoice $invoice): string
{
    app()->instance(PdfRenderer::class, new class implements PdfRenderer
    {
        public function render(string $view, array $data, string $locale): string
        {
            return view($view, $data)->render();
        }
    });

    try {
        return app(InvoiceDocument::class)->render($invoice);
    } finally {
        app()->forgetInstance(PdfRenderer::class);
    }
}

/**
 * The stored PDF of an invoice.
 */
function einvoicingStoredPdf(Invoice $invoice): string
{
    $file = File::query()->findOrFail($invoice->pdf_file_id);

    return (string) Storage::disk($file->disk)->get($file->path);
}

describe('the phase1 driver', function () {
    it('generates the invoice locally with the TLV QR and never claims ZATCA clearance', function () {
        Event::fake([InvoiceIssued::class]);
        $owner = Billing::member();
        $invoice = einvoicingPaidInvoice($owner->membership->organization);

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Generated)
            ->and($invoice->einvoice_provider)->toBe('phase1')
            ->and($invoice->einvoice_document_id)->toBeNull()
            ->and($invoice->zatca_uuid)->toBeNull()
            ->and($invoice->cleared_at)->toBeNull()
            ->and($invoice->einvoice_attempts)->toBe(1)
            ->and($invoice->einvoice_last_error)->toBeNull()
            ->and($invoice->pdf_file_id)->not->toBeNull()
            ->and(ZatcaQr::decode((string) $invoice->qr_payload))->toBe([
                1 => 'شركة بافو للتقنية',
                2 => '310122393500003',
                3 => ZatcaQr::timestamp($invoice->issued_at),
                4 => '1725.00',
                5 => '225.00',
            ])
            ->and(ZatcaQr::decode((string) $invoice->qr_payload)[3])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
            ->and(AuditLog::query()->where('action', 'invoice.issued')->where('subject_public_id', $invoice->public_id)->value('meta'))
            ->toMatchArray(['einvoice_status' => 'generated', 'einvoice_provider' => 'phase1']);

        Event::assertDispatched(InvoiceIssued::class, static fn (InvoiceIssued $event): bool => $event->invoice->is($invoice));

        // The labels say "generated locally", not cleared or reported.
        expect(EInvoiceStatus::Generated->label('ar'))->toBe('صادرة محلياً (المرحلة الأولى)')
            ->and(EInvoiceStatus::Generated->label('en'))->toBe('Generated locally (phase 1)')
            ->and(EInvoiceStatus::Generated->isAcceptedByZatca())->toBeFalse()
            ->and(EInvoiceStatus::Generated->isIssued())->toBeTrue();

        // The customer sees it as issued, with its PDF.
        Billing::actingAs($owner);
        $this->getJson('/api/app/v1/billing/invoices/'.$invoice->public_id)
            ->assertOk()
            ->assertJsonPath('data.einvoice_status', 'generated')
            ->assertJsonPath('data.zatca_uuid', null)
            ->assertJsonPath('data.pdf.available', true);
        $pdf = $this->get('/api/app/v1/billing/invoices/'.$invoice->public_id.'/pdf')->assertOk();
        expect(substr((string) $pdf->streamedContent(), 0, 4))->toBe('%PDF');
    });

    it('attaches the invoice PDF to the invoice.issued e-mail (the invoice pages are hidden in core)', function () {
        Event::fake([InvoiceIssued::class]);
        $owner = Billing::member();
        $invoice = einvoicingPaidInvoice($owner->membership->organization);
        $notification = new InvoiceIssuedNotification(['number' => $invoice->number], NotificationSubject::of($invoice), '/billing/invoices/'.$invoice->public_id);

        $mail = $notification->toMail($owner);

        expect($mail->rawAttachments)->toHaveCount(1)
            ->and($mail->rawAttachments[0]['name'])->toBe($invoice->number.'.pdf')
            ->and($mail->rawAttachments[0]['options'])->toBe(['mime' => 'application/pdf'])
            ->and($mail->rawAttachments[0]['data'])->toBe(einvoicingStoredPdf($invoice))
            ->and(substr($mail->rawAttachments[0]['data'], 0, 4))->toBe('%PDF')
            ->and($mail->viewData['lines'])->toBe([__('notifications.invoice_issued.mail_attached_hint')]);
    });

    it('still sends the invoice.issued e-mail, pointing to the dashboard, when the PDF cannot be read', function () {
        Event::fake([InvoiceIssued::class]);
        Log::spy();
        $owner = Billing::member();
        $invoice = einvoicingPaidInvoice($owner->membership->organization);
        $file = File::query()->findOrFail($invoice->pdf_file_id);
        Storage::disk($file->disk)->delete($file->path);
        $notification = new InvoiceIssuedNotification(['number' => $invoice->number], NotificationSubject::of($invoice), '/billing/invoices/'.$invoice->public_id);

        $mail = $notification->toMail($owner);

        expect($mail->rawAttachments)->toBe([])
            ->and($mail->viewData['lines'])->toBe([__('notifications.invoice_issued.mail_download_hint')]);
        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $message === 'File bytes could not be read.' && $context['file'] === $file->public_id)->once();
    });

    it('draws the QR on the invoice PDF, scannable back to the payload', function () {
        $invoice = einvoicingPaidInvoice();
        $document = app(InvoiceDocument::class);

        $pdf = $document->render($invoice);

        expect(substr($pdf, 0, 4))->toBe('%PDF')
            ->and(einvoicingPdfQrCodes($pdf))->toBe([$invoice->qr_payload]);

        // The stored PDF is the same document.
        $file = File::query()->findOrFail($invoice->pdf_file_id);
        $stored = Storage::disk($file->disk)->get($file->path);
        expect(einvoicingPdfQrCodes((string) $stored))->toBe([$invoice->qr_payload]);

        // Without a payload there is no image at all.
        $invoice->qr_payload = null;
        expect(einvoicingPdfQrCodes($document->render($invoice)))->toBe([]);
    })->skip(! extension_loaded('gd'), 'reading QR codes needs GD');

    it('renders the QR image as a data URI that decodes to the payload', function () {
        $payload = 'AQxCb2JzIFJlY29yZHMCDzMxMDEyMjM5MzUwMDAwMwMUMjAyMi0wNC0yNVQxNTozMDowMFoEBzEwMDAuMDAFBjE1MC4wMA==';
        $image = app(InvoiceDocument::class)->qrImage($payload);

        expect($image)->toStartWith('data:image/png;base64,');

        $blob = base64_decode(substr($image, (int) strpos($image, ',') + 1), true);
        expect((string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob((string) $blob))->toBe($payload);
    })->skip(! extension_loaded('gd'), 'reading QR codes needs GD');

});

describe('credit notes', function () {
    it('generates the credit note of a locally generated invoice with its own QR and PDF, titled as a credit note', function () {
        $invoice = einvoicingPaidInvoice();
        $this->travel(5)->minutes();

        $note = app(RecordCreditNote::class)->handle($invoice, 'CN-2026-1', Actor::system());

        expect($note->type)->toBe(InvoiceType::CreditNote)
            ->and($note->original_invoice_id)->toBe($invoice->id)
            ->and($note->einvoice_status)->toBe(EInvoiceStatus::Generated)
            ->and($note->einvoice_provider)->toBe('phase1')
            ->and($note->cleared_at)->toBeNull()
            ->and($note->einvoice_document_id)->toBe('CN-2026-1')
            ->and(ZatcaQr::decode((string) $note->qr_payload))->toBe([
                1 => 'شركة بافو للتقنية',
                2 => '310122393500003',
                3 => ZatcaQr::timestamp($note->issued_at),
                4 => '1725.00',
                5 => '225.00',
            ])
            ->and($note->qr_payload)->not->toBe($invoice->qr_payload)
            ->and($note->pdf_file_id)->not->toBeNull()
            ->and(InvoiceResource::pdfAvailable($note))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'invoice.credit_note_recorded')->where('subject_public_id', $note->public_id)->value('meta'))
            ->toMatchArray(['original' => $invoice->number, 'einvoice_status' => 'generated']);

        // A credit note, never a second «tax invoice»: its title, and the invoice it credits.
        $html = einvoicingHtml($note);
        expect($html)->toContain('إشعار دائن')
            ->toContain('Credit note')
            ->toContain('رقم الإشعار')
            ->toContain('الفاتورة الأصلية')
            ->toContain('Original invoice')
            ->toContain($invoice->number)
            ->toContain($invoice->issue_date->format('Y-m-d'))
            ->not->toContain('فاتورة ضريبية')
            ->not->toContain('Tax invoice');

        // The invoice itself is still titled as a tax invoice, with no original.
        expect(einvoicingHtml($invoice))->toContain('فاتورة ضريبية')
            ->toContain('Tax invoice')
            ->not->toContain('إشعار دائن')
            ->not->toContain('الفاتورة الأصلية');
    });

    it('draws the credit note QR on its PDF', function () {
        $invoice = einvoicingPaidInvoice();

        $note = app(RecordCreditNote::class)->handle($invoice, 'CN-2026-2', Actor::system());

        expect(einvoicingPdfQrCodes(einvoicingStoredPdf($note)))->toBe([$note->qr_payload]);
    })->skip(! extension_loaded('gd'), 'reading QR codes needs GD');

    it('still records a credit note of a cleared invoice as reported, titled as a credit note', function () {
        config(['bafo.billing.einvoicing.driver' => FakeEInvoicing::NAME]);
        $invoice = einvoicingPaidInvoice();

        $note = app(RecordCreditNote::class)->handle($invoice, 'ZATCA-CN-9', Actor::system());

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Cleared)
            ->and($note->einvoice_status)->toBe(EInvoiceStatus::Reported)
            ->and($note->cleared_at)->not->toBeNull()
            ->and($note->pdf_file_id)->not->toBeNull()
            ->and(einvoicingHtml($note))->toContain('Credit note')->not->toContain('Tax invoice');
    });

    it('refuses a credit note of an invoice that was never issued', function (EInvoiceStatus $status) {
        $invoice = Invoice::factory()->create(['einvoice_status' => $status]);

        expect(fn () => app(RecordCreditNote::class)->handle($invoice, 'CN-1', Actor::system()))
            ->toThrow(function (ApiException $e) use ($status): void {
                expect($e->errorCode)->toBe('invalid_state_transition')
                    ->and($e->status)->toBe(409)
                    ->and($e->details)->toBe(['einvoice_status' => $status->value])
                    ->and($e->translatedMessage())->toBe(__('billing.errors.credit_note_not_issued'));
            });

        expect(Invoice::query()->where('type', InvoiceType::CreditNote->value)->count())->toBe(0);
    })->with([
        'pending' => [EInvoiceStatus::Pending],
        'rejected' => [EInvoiceStatus::Rejected],
        'failed' => [EInvoiceStatus::Failed],
    ]);

    it('refuses to credit an invoice held for its seller, then credits it once it is issued', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.seller.vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER]);
        $invoice = einvoicingPaidInvoice();

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and(fn () => app(RecordCreditNote::class)->handle($invoice, 'CN-1', Actor::system()))->toThrow(ApiException::class)
            ->and($invoice->creditNotes()->count())->toBe(0);

        // The held invoice is never issued after a credit note: there is none.
        config(['bafo.billing.seller.vat_number' => '310122393500003']);
        $this->artisan('billing:retry-einvoices')->assertSuccessful();
        expect($invoice->refresh()->einvoice_status)->toBe(EInvoiceStatus::Generated);

        $note = app(RecordCreditNote::class)->handle($invoice, 'CN-2', Actor::system());

        expect($note->einvoice_status)->toBe(EInvoiceStatus::Generated)
            ->and($note->seller_snapshot['vat_number'])->toBe('310122393500003')
            ->and(ZatcaQr::decode((string) $note->qr_payload)[2])->toBe('310122393500003')
            ->and(einvoicingHtml($note))->not->toContain(SellerProfile::PLACEHOLDER_VAT_NUMBER);
    });

    it('refuses a locally generated credit note with an unusable seller', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');
        // Generated outside production with the shipped placeholders, credited in production.
        $invoice = Invoice::factory()->create([
            'einvoice_provider' => Phase1EInvoicing::NAME,
            'einvoice_status' => EInvoiceStatus::Generated,
            'seller_snapshot' => [...einvoicingSeller(), 'vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER],
        ]);

        expect(fn () => app(RecordCreditNote::class)->handle($invoice, 'CN-1', Actor::system()))
            ->toThrow(function (ApiException $e): void {
                expect($e->errorCode)->toBe('einvoicing_not_configured')
                    ->and($e->status)->toBe(503)
                    ->and($e->details)->toBe(['problems' => [SellerProfile::VAT_MISSING]])
                    ->and($e->translatedMessage())->toContain('SELLER_VAT_NUMBER');
            });

        expect($invoice->creditNotes()->count())->toBe(0);
    });
});

describe('the driver choice', function () {
    it('refuses the fake driver in production', function () {
        config(['bafo.billing.einvoicing.driver' => FakeEInvoicing::NAME]);
        expect(app(EInvoicing::class))->toBeInstanceOf(FakeEInvoicing::class);

        $this->app->detectEnvironment(static fn (): string => 'production');

        expect(fn () => app(EInvoicingManager::class)->driver())->toThrow(EInvoicingNotConfigured::class)
            ->and(fn () => app(EInvoicing::class))->toThrow(EInvoicingNotConfigured::class)
            ->and(app(EInvoicingManager::class)->driver(Phase1EInvoicing::NAME))->toBeInstanceOf(Phase1EInvoicing::class);
    });

    it('holds the invoice instead of faking it when production is configured with the fake driver', function () {
        Event::fake([InvoiceIssued::class]);
        Log::spy();
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.einvoicing.driver' => FakeEInvoicing::NAME]);

        $invoice = einvoicingPaidInvoice();

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($invoice->einvoice_attempts)->toBe(0)
            ->and($invoice->einvoice_last_error)->toContain('EINVOICING_DRIVER')
            ->and($invoice->qr_payload)->toBeNull()
            ->and($invoice->einvoice_document_id)->toBeNull()
            ->and($invoice->pdf_file_id)->toBeNull()
            ->and($invoice->cleared_at)->toBeNull()
            ->and(AuditLog::query()->where('action', 'invoice.einvoice_held')->where('subject_public_id', $invoice->public_id)->count())->toBe(1);

        Event::assertNotDispatched(InvoiceIssued::class);
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'held') && $context['invoice_id'] === $invoice->public_id,
        );

        // Fixing the configuration releases it on the next retry run.
        config(['bafo.billing.einvoicing.driver' => Phase1EInvoicing::NAME]);
        $this->artisan('billing:retry-einvoices')->assertSuccessful();

        expect($invoice->refresh()->einvoice_status)->toBe(EInvoiceStatus::Generated)
            ->and($invoice->einvoice_provider)->toBe('phase1')
            ->and($invoice->einvoice_last_error)->toBeNull()
            ->and($invoice->pdf_file_id)->not->toBeNull();
    });

    it('holds the invoice for an unknown driver name', function () {
        config(['bafo.billing.einvoicing.driver' => 'phase-1']);

        $invoice = einvoicingPaidInvoice();

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($invoice->einvoice_attempts)->toBe(0)
            ->and($invoice->einvoice_last_error)->toContain('EINVOICING_DRIVER');
    });

    it('defaults to phase1 in production and to fake elsewhere', function () {
        config(['bafo.billing.einvoicing.driver' => null]);
        expect(app(EInvoicingManager::class)->defaultName())->toBe(FakeEInvoicing::NAME);

        $this->app->detectEnvironment(static fn (): string => 'production');
        expect(app(EInvoicingManager::class)->defaultName())->toBe(Phase1EInvoicing::NAME);

        // The module config: EINVOICING_DRIVER unset → phase1 when APP_ENV=production.
        $driver = static fn (array $env): mixed => einvoicingWithEnv($env, static fn (): mixed => (require app_path('Modules/Billing/config.php'))['einvoicing']['driver']);

        expect($driver(['APP_ENV' => 'production', 'EINVOICING_DRIVER' => null]))->toBe('phase1')
            ->and($driver(['APP_ENV' => 'local', 'EINVOICING_DRIVER' => null]))->toBe('fake')
            ->and($driver(['APP_ENV' => 'production', 'EINVOICING_DRIVER' => 'fake']))->toBe('fake');
    });
});

describe('a seller without a usable VAT number', function () {
    it('keeps the invoice pending in production, tells ops, and issues it once SELLER_VAT_NUMBER is set', function () {
        Event::fake([InvoiceIssued::class]);
        Log::spy();
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.seller.vat_number' => '']);

        $owner = Billing::member();
        $invoice = einvoicingPaidInvoice($owner->membership->organization);

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($invoice->einvoice_provider)->toBe('phase1')
            ->and($invoice->einvoice_attempts)->toBe(0)
            ->and($invoice->einvoice_last_error)->toBe(__('billing.einvoicing.held.seller_vat_missing'))
            ->and($invoice->einvoice_last_error)->toContain('SELLER_VAT_NUMBER')
            ->and($invoice->qr_payload)->toBeNull()
            ->and($invoice->pdf_file_id)->toBeNull()
            ->and($invoice->cleared_at)->toBeNull();

        Event::assertNotDispatched(InvoiceIssued::class);
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => str_contains($message, 'held')
                && $context['invoice_id'] === $invoice->public_id
                && str_contains($context['reason'], 'SELLER_VAT_NUMBER'),
        );

        Billing::actingAs($owner);
        $this->getJson('/api/app/v1/billing/invoices/'.$invoice->public_id)
            ->assertOk()
            ->assertJsonPath('data.einvoice_status', 'pending')
            ->assertJsonPath('data.pdf.available', false);
        $this->getJson('/api/app/v1/billing/invoices/'.$invoice->public_id.'/pdf')->assertStatus(409);

        // Retried every five minutes without spending attempts; audited once per reason.
        $this->artisan('billing:retry-einvoices')->assertSuccessful();
        $this->artisan('billing:retry-einvoices')->assertSuccessful();

        expect($invoice->refresh()->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($invoice->einvoice_attempts)->toBe(0)
            ->and(AuditLog::query()->where('action', 'invoice.einvoice_held')->where('subject_public_id', $invoice->public_id)->count())->toBe(1);

        // SELLER_VAT_NUMBER is configured: the next run refreshes the seller and issues it.
        config(['bafo.billing.seller.vat_number' => '310122393500003']);
        $this->artisan('billing:retry-einvoices')->assertSuccessful();

        expect($invoice->refresh()->einvoice_status)->toBe(EInvoiceStatus::Generated)
            ->and($invoice->seller_snapshot['vat_number'])->toBe('310122393500003')
            ->and(ZatcaQr::decode((string) $invoice->qr_payload)[2])->toBe('310122393500003')
            ->and($invoice->einvoice_attempts)->toBe(1)
            ->and($invoice->einvoice_last_error)->toBeNull()
            ->and($invoice->pdf_file_id)->not->toBeNull();

        Event::assertDispatchedTimes(InvoiceIssued::class, 1);
    });

    it('holds the invoice for a placeholder or invalid seller in production', function (array $seller, array $problems) {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.seller' => [...einvoicingSeller(), ...$seller]]);

        $invoice = einvoicingPaidInvoice();

        expect(SellerProfile::problems(InvoicePayment::sellerSnapshot(), true))->toBe($problems)
            ->and($invoice->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($invoice->einvoice_last_error)->toBe(SellerProfile::describe($problems))
            ->and($invoice->qr_payload)->toBeNull();
    })->with([
        'placeholder VAT number' => [['vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER], [SellerProfile::VAT_MISSING]],
        'invalid VAT number' => [['vat_number' => '12345'], [SellerProfile::VAT_INVALID]],
        'placeholder names' => [['name_ar' => SellerProfile::PLACEHOLDER_NAME, 'name_en' => SellerProfile::PLACEHOLDER_NAME], [SellerProfile::NAME_MISSING, SellerProfile::NAME_EN_PLACEHOLDER]],
        'placeholder English name' => [['name_en' => SellerProfile::PLACEHOLDER_NAME], [SellerProfile::NAME_EN_PLACEHOLDER]],
        'placeholder address' => [['address' => SellerProfile::PLACEHOLDER_ADDRESS], [SellerProfile::ADDRESS_MISSING]],
        'empty address' => [['address' => ' '], [SellerProfile::ADDRESS_MISSING]],
        'placeholder CR number' => [['cr_number' => SellerProfile::PLACEHOLDER_CR_NUMBER], [SellerProfile::CR_PLACEHOLDER]],
    ]);

    it('names every held reason in Arabic and English', function () {
        foreach ([SellerProfile::NAME_MISSING, SellerProfile::NAME_TOO_LONG, SellerProfile::NAME_EN_PLACEHOLDER, SellerProfile::VAT_MISSING,
            SellerProfile::VAT_INVALID, SellerProfile::ADDRESS_MISSING, SellerProfile::CR_PLACEHOLDER] as $problem) {
            expect(__('billing.einvoicing.held.'.$problem, [], 'ar'))->not->toBe('billing.einvoicing.held.'.$problem)
                ->and(__('billing.einvoicing.held.'.$problem, [], 'en'))->not->toBe('billing.einvoicing.held.'.$problem);
        }
    });

    it('issues a production invoice without the optional English name and CR number, printing the Arabic name', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.seller' => [...einvoicingSeller(), 'name_en' => '', 'cr_number' => '']]);

        $invoice = einvoicingPaidInvoice();
        $html = einvoicingHtml($invoice);

        expect($invoice->einvoice_status)->toBe(EInvoiceStatus::Generated)
            // The Arabic name in both seller columns, no CR number line for the seller.
            ->and(substr_count($html, 'شركة بافو للتقنية'))->toBe(2)
            ->and($html)->not->toContain(SellerProfile::PLACEHOLDER_NAME)
            ->and($html)->not->toContain('1010101010');
    });

    it('defaults the optional SELLER_NAME_EN and SELLER_CR_NUMBER to empty in production, never to the placeholders', function () {
        $seller = static fn (array $env): mixed => einvoicingWithEnv($env, static fn (): mixed => (require app_path('Modules/Billing/config.php'))['seller']);
        $unset = ['SELLER_NAME_AR' => null, 'SELLER_NAME_EN' => null, 'SELLER_VAT_NUMBER' => null, 'SELLER_CR_NUMBER' => null, 'SELLER_ADDRESS' => null];

        expect($seller(['APP_ENV' => 'production', ...$unset]))->toBe([
            'name_ar' => SellerProfile::PLACEHOLDER_NAME,
            'name_en' => '',
            'vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER,
            'cr_number' => '',
            'address' => SellerProfile::PLACEHOLDER_ADDRESS,
        ])->and($seller(['APP_ENV' => 'local', ...$unset]))->toBe([
            'name_ar' => SellerProfile::PLACEHOLDER_NAME,
            'name_en' => SellerProfile::PLACEHOLDER_NAME,
            'vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER,
            'cr_number' => SellerProfile::PLACEHOLDER_CR_NUMBER,
            'address' => SellerProfile::PLACEHOLDER_ADDRESS,
        ]);

        // The ECS task definitions of the stack at the time of writing (no SELLER_ADDRESS): held.
        $ecs = $seller([
            'APP_ENV' => 'production', ...$unset,
            'SELLER_NAME_AR' => 'شركة بافو للتقنية', 'SELLER_NAME_EN' => '', 'SELLER_VAT_NUMBER' => '310122393500003', 'SELLER_CR_NUMBER' => '',
        ]);
        expect(is_array($ecs) ? SellerProfile::problems($ecs, true) : null)->toBe([SellerProfile::ADDRESS_MISSING]);
    });

    it('also holds an invoice without a VAT number outside production', function () {
        config(['bafo.billing.seller.vat_number' => '']);

        expect(einvoicingPaidInvoice()->einvoice_status)->toBe(EInvoiceStatus::Pending);
    });

    it('accepts the shipped placeholders outside production (local and demo)', function () {
        config(['bafo.billing.seller' => [
            'name_ar' => SellerProfile::PLACEHOLDER_NAME, 'name_en' => SellerProfile::PLACEHOLDER_NAME,
            'vat_number' => SellerProfile::PLACEHOLDER_VAT_NUMBER, 'cr_number' => SellerProfile::PLACEHOLDER_CR_NUMBER,
            'address' => SellerProfile::PLACEHOLDER_ADDRESS,
        ]]);

        expect(einvoicingPaidInvoice()->einvoice_status)->toBe(EInvoiceStatus::Generated);
    });

    it('can be retried by an admin action without spending attempts', function () {
        config(['bafo.billing.seller.vat_number' => '']);
        $invoice = einvoicingPaidInvoice();

        $again = app(IssueEInvoice::class)->handle($invoice, Actor::system());

        expect($again->einvoice_status)->toBe(EInvoiceStatus::Pending)
            ->and($again->einvoice_attempts)->toBe(0);
    });
});

describe('billing:check-einvoicing', function () {
    it('passes when tax invoices can be issued', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->artisan('billing:check-einvoicing')
            ->expectsOutputToContain('phase1')
            ->expectsOutputToContain('310122393500003')
            ->expectsOutputToContain('Tax invoices can be issued.')
            ->assertExitCode(0);
    });

    it('fails before the first paying customer when the seller address is missing in production', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.seller.address' => SellerProfile::PLACEHOLDER_ADDRESS]);

        $this->artisan('billing:check-einvoicing')
            ->expectsOutputToContain('SELLER_ADDRESS')
            ->assertExitCode(1);
    });

    it('names a refused driver and counts the held invoices', function () {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['bafo.billing.einvoicing.driver' => FakeEInvoicing::NAME]);
        einvoicingPaidInvoice();
        einvoicingPaidInvoice();

        $exit = Artisan::call('billing:check-einvoicing');

        expect($exit)->toBe(1)
            ->and(Artisan::output())->toContain('EINVOICING_DRIVER')
            ->toMatch('/Invoices held as pending\W*2\b/');
    });
});

/**
 * Runs the callback with environment variables set (null: unset), then restores them.
 *
 * @param  array<string, string|null>  $vars
 */
function einvoicingWithEnv(array $vars, Closure $callback): mixed
{
    $saved = [];

    foreach ($vars as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];

        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        return $callback();
    } finally {
        foreach ($saved as $name => [$server, $env, $process]) {
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }

            if ($env === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }

            $process === false ? putenv($name) : putenv("{$name}={$process}");
        }
    }
}
