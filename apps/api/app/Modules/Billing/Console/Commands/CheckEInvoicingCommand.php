<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console\Commands;

use App\Modules\Billing\Actions\InvoicePayment;
use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\EInvoicing\EInvoicingManager;
use App\Modules\Billing\Services\EInvoicing\EInvoicingNotConfigured;
use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use Illuminate\Console\Command;

/**
 * `billing:check-einvoicing`: can a payment made now get its tax invoice? Read-only, for ops and
 * the deploy (the `migrate` role after `platform:bootstrap`, infra/aws/ENV_CONTRACT.md), so that a
 * missing SELLER_* value is known before the first paying customer instead of after it:
 *
 * - the e-invoicing driver (EINVOICING_DRIVER) and whether it can run here (EInvoicingManager);
 * - every problem of the configured seller (SELLER_*), with the checks of the phase1 driver
 *   (SellerProfile: production also refuses the shipped placeholders);
 * - how many invoices are held as `pending` now (they are issued by `billing:retry-einvoices`
 *   once the configuration is fixed).
 *
 * Exit code 1 when a new invoice would be held, 0 otherwise. Prints no secret (SELLER_* are the
 * public data of the tax invoice).
 */
final class CheckEInvoicingCommand extends Command
{
    protected $signature = 'billing:check-einvoicing';

    protected $description = 'Check that tax invoices can be issued with the e-invoicing and seller configuration (SELLER_*)';

    public function handle(EInvoicingManager $manager): int
    {
        $problems = [];
        $driver = $manager->defaultName();

        try {
            $manager->driver($driver);
        } catch (EInvoicingNotConfigured $e) {
            $problems[] = $e->describe();
        }

        $seller = InvoicePayment::sellerSnapshot();
        $sellerProblems = SellerProfile::problems($seller, $this->laravel->isProduction());

        if ($sellerProblems !== []) {
            $problems[] = SellerProfile::describe($sellerProblems);
        }

        $held = Invoice::query()->where('einvoice_status', EInvoiceStatus::Pending->value)->whereNotNull('einvoice_last_error')->count();

        $this->components->twoColumnDetail('Environment', $this->laravel->environment());
        $this->components->twoColumnDetail('E-invoicing driver (EINVOICING_DRIVER)', $driver);
        $this->components->twoColumnDetail('Seller (SELLER_NAME_AR)', SellerProfile::name($seller) !== '' ? SellerProfile::name($seller) : '—');
        $this->components->twoColumnDetail('Seller VAT number (SELLER_VAT_NUMBER)', SellerProfile::vatNumber($seller) !== '' ? SellerProfile::vatNumber($seller) : '—');
        $this->components->twoColumnDetail('Invoices held as pending', (string) $held);

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->components->error($problem);
            }

            $this->components->warn('New tax invoices are held as pending until this is fixed; billing:retry-einvoices then issues them.');

            return self::FAILURE;
        }

        $this->components->info('Tax invoices can be issued.');

        return self::SUCCESS;
    }
}
