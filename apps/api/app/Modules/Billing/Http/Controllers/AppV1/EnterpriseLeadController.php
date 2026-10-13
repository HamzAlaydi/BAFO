<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\AppV1;

use App\Modules\Billing\Actions\SubmitEnterpriseLead;
use App\Modules\Billing\Http\Requests\StoreEnterpriseLeadRequest;
use App\Support\Auth\CurrentActor;
use Illuminate\Http\JsonResponse;

/**
 * `POST /enterprise-leads` (guest, `guest-forms` limiter, FEEDBACK_R1 §11.2): the
 * request-a-quote form of the enterprise plan. 201 `{"id"}`.
 */
final class EnterpriseLeadController extends BillingController
{
    public function store(StoreEnterpriseLeadRequest $request, SubmitEnterpriseLead $submit): JsonResponse
    {
        $lead = $submit->handle($request->leadData(), CurrentActor::get());

        return $this->created(['id' => $lead->public_id]);
    }
}
