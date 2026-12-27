<?php

declare(strict_types=1);

use App\Modules\Assistant\Http\Controllers\AssistantController;
use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Assistant module (app_v1): «مساعد بافو», the in-product help assistant
|--------------------------------------------------------------------------
|
| Loaded by App\Support\Routing\ApiRoutes with middleware group "app_v1". Guest-tolerant: the
| controller reads the bearer token softly (customer mode) and never answers 401. The account gate
| does not apply: a blocked account (e-mail not verified, suspended...) is answered as a visitor,
| so someone stuck at "verify your e-mail" can still ask for help.
|
*/

Route::withoutMiddleware(['auth:sanctum', EnsureAccountActive::class])->group(static function (): void {
    Route::post('assistant/messages', [AssistantController::class, 'store'])
        ->middleware('throttle:assistant')
        ->name('assistant.messages.store');
});
