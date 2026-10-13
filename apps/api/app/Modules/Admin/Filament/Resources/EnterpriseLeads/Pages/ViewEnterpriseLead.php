<?php

declare(strict_types=1);

namespace App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages;

use App\Modules\Admin\Filament\Resources\EnterpriseLeads\EnterpriseLeadResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * An enterprise lead with every submitted field and the change-status action (FEEDBACK_R1 §16).
 */
final class ViewEnterpriseLead extends ViewRecord
{
    protected static string $resource = EnterpriseLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EnterpriseLeadResource::statusAction()->after(fn () => $this->getRecord()->refresh()),
        ];
    }
}
