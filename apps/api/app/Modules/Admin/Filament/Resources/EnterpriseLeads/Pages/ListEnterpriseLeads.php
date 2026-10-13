<?php

declare(strict_types=1);

namespace App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages;

use App\Modules\Admin\Filament\Resources\EnterpriseLeads\EnterpriseLeadResource;
use Filament\Resources\Pages\ListRecords;

final class ListEnterpriseLeads extends ListRecords
{
    protected static string $resource = EnterpriseLeadResource::class;
}
