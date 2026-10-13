<?php

declare(strict_types=1);

use App\Modules\Bidding\Models\Offer;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Competitions\Database\Seeders\CompetitionsDemoSeeder;
use App\Modules\Competitions\Enums\CompetitionStatus;
use App\Modules\Competitions\Enums\InvitationStatus;
use App\Modules\Competitions\Enums\IssuerLiveVisibility;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Database\Seeders\IdentityDemoSeeder;
use App\Modules\Identity\Models\Organization;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Models\VendorTag;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

it('completes a partially seeded demo and is idempotent', function (): void {
    $this->seed();
    $this->seed(IdentityDemoSeeder::class);

    expect(Subscription::query()->count())->toBe(0)
        ->and(Competition::query()->count())->toBe(0);

    expect(Artisan::call('demo:ensure'))->toBe(0);

    $subscriptions = Subscription::query()->count();
    $competitions = Competition::query()->count();

    expect($subscriptions)->toBe(4)
        ->and($competitions)->toBeGreaterThan(0);

    expect(Artisan::call('demo:ensure'))->toBe(0);

    expect(Subscription::query()->count())->toBe($subscriptions)
        ->and(Competition::query()->count())->toBe($competitions)
        ->and(VendorTag::query()->count())->toBe(3)
        ->and(EnterpriseLead::query()->count())->toBe(1);
});

it('adds the round-1 demo data (FEEDBACK_R1 §19.4) to a seeded demo, once', function (): void {
    Mail::fake();
    Storage::fake('private');
    $this->seed();
    $this->seed(IdentityDemoSeeder::class);

    expect(Artisan::call('demo:ensure'))->toBe(0);

    $blind = CompetitionsDemoSeeder::find('live_blind');
    $issuer = Organization::query()->where('cr_number', DemoSeeder::ORGANIZATIONS['issuer']['cr_number'])->sole();
    $supplierB = Organization::query()->where('cr_number', DemoSeeder::ORGANIZATIONS['supplier_b']['cr_number'])->sole();

    expect($blind?->status)->toBe(CompetitionStatus::Live)
        ->and($blind?->issuer_live_visibility)->toBe(IssuerLiveVisibility::BlindUntilClose)
        ->and(CompetitionsDemoSeeder::find('live_final_window')?->issuer_live_visibility)->toBe(IssuerLiveVisibility::Live)
        ->and(Offer::query()->where('competition_id', $blind?->id)->count())->toBe(3)
        ->and(Comment::query()->where('competition_id', $blind?->id)->whereNull('parent_id')->pluck('visibility')->map->value->sort()->values()->all())->toBe(['private', 'public'])
        ->and(Invitation::query()->where('competition_id', $blind?->id)->where('organization_id', $supplierB->id)->sole()->status)->toBe(InvitationStatus::Sent)
        ->and(Vendor::query()->where('organization_id', $issuer->id)->count())->toBe(8)
        ->and(VendorTag::query()->where('organization_id', $issuer->id)->orderBy('name')->pluck('name')->all())->toBe(['تقنية', 'كهرباء', 'مقاولات'])
        ->and(EnterpriseLead::query()->sole()->status)->toBe(LeadStatus::New);

    expect(Artisan::call('demo:ensure'))->toBe(0)
        ->and(Competition::query()->where('title', CompetitionsDemoSeeder::TITLES['live_blind'])->count())->toBe(1)
        ->and(Vendor::query()->where('organization_id', $issuer->id)->count())->toBe(8);
});

it('refuses to run in production', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    expect(Artisan::call('demo:ensure'))->toBe(1);
});
