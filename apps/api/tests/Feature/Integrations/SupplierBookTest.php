<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Category;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Integrations\Enums\VendorStatus;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Models\VendorTag;
use App\Support\Audit\AuditLog;
use App\Support\Features\ReleaseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Billing\Billing;
use Tests\Support\Integrations\IntegrationsFixtures;

/*
|--------------------------------------------------------------------------
| The supplier book (FEEDBACK_R1 §10, items 10 and 23)
|--------------------------------------------------------------------------
|
| Free tags next to the platform categories, filters by tag or category, and "invite this
| group" in one click. Core shows the simplified book: the ERP fields stay hidden.
|
*/

beforeEach(function () {
    Mail::fake();
    [$this->organization, $this->user] = IntegrationsFixtures::signIn(OrgRole::Member, apiEnabled: false);
    $this->releaseScope(ReleaseScope::Core);
});

function bookVendor(int $organizationId, array $attributes = []): Vendor
{
    return Vendor::factory()->create(['organization_id' => $organizationId, 'status' => VendorStatus::Active, ...$attributes]);
}

function bookTag(int $organizationId, string $name): VendorTag
{
    return VendorTag::query()->create(['organization_id' => $organizationId, 'name' => $name]);
}

describe('tags', function () {
    it('creates, lists, renames and deletes tags in core', function () {
        $id = $this->postJson('/api/app/v1/vendor-tags', ['name' => '  مقاولات   كهربائية '])
            ->assertCreated()
            ->assertJsonPath('data.name', 'مقاولات كهربائية')
            ->assertJsonPath('data.vendors_count', 0)
            ->json('data.id');
        $this->postJson('/api/app/v1/vendor-tags', ['name' => 'تقنية'])->assertCreated();

        $vendor = bookVendor($this->organization->id);
        DB::table('vendor_tag')->insert(['vendor_id' => $vendor->id, 'vendor_tag_id' => VendorTag::findByPublicId($id)?->id, 'created_at' => now()]);

        $this->getJson('/api/app/v1/vendor-tags')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'تقنية')
            ->assertJsonPath('data.1.name', 'مقاولات كهربائية')
            ->assertJsonPath('data.1.vendors_count', 1);

        $this->patchJson("/api/app/v1/vendor-tags/{$id}", ['name' => 'كهرباء'])->assertOk()->assertJsonPath('data.name', 'كهرباء');
        $this->deleteJson("/api/app/v1/vendor-tags/{$id}")->assertNoContent();

        expect(VendorTag::query()->count())->toBe(1)
            ->and(DB::table('vendor_tag')->count())->toBe(0)
            ->and(AuditLog::query()->whereIn('action', ['vendor_tag.created', 'vendor_tag.updated', 'vendor_tag.deleted'])->count())->toBe(4);
    });

    it('keeps names unique per organisation regardless of case', function () {
        bookTag($this->organization->id, 'Electrical');

        $this->postJson('/api/app/v1/vendor-tags', ['name' => 'electrical'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->postJson('/api/app/v1/vendor-tags', ['name' => str_repeat('x', 61)])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        // Another organisation may use the same name.
        IntegrationsFixtures::signIn(OrgRole::Member);
        $this->postJson('/api/app/v1/vendor-tags', ['name' => 'Electrical'])->assertCreated();
    });

    it('limits tags to 200 per organisation and 20 per vendor', function () {
        $now = now();
        DB::table('vendor_tags')->insert(array_map(fn (int $i): array => [
            'public_id' => strtolower((string) Str::ulid()),
            'organization_id' => $this->organization->id,
            'name' => "tag {$i}",
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 200)));

        $this->postJson('/api/app/v1/vendor-tags', ['name' => 'one more'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'vendor_tag_limit_reached');

        $tags = VendorTag::query()->limit(21)->pluck('public_id')->all();

        $this->postJson('/api/app/v1/vendors', ['name' => 'مورد', 'email' => 'v@example.sa', 'tag_ids' => array_slice($tags, 0, 21)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tag_ids']);
        $this->postJson('/api/app/v1/vendors', ['name' => 'مورد', 'email' => 'v@example.sa', 'tag_ids' => array_slice($tags, 0, 20), 'new_tags' => ['tag 300']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'vendor_tag_limit_reached');
    });

    it('hides another organisation\'s tags', function () {
        $foreign = bookTag(IntegrationsFixtures::signIn(OrgRole::Member)[0]->id, 'خاص');
        [, $user] = [$this->organization, $this->user];
        Sanctum::actingAs($user);

        $this->patchJson("/api/app/v1/vendor-tags/{$foreign->public_id}", ['name' => 'x'])->assertNotFound();
        $this->postJson('/api/app/v1/vendors', ['name' => 'مورد', 'email' => 'v@example.sa', 'tag_ids' => [$foreign->public_id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tag_ids.0']);
    });
});

describe('vendors', function () {
    it('tags a vendor with existing and new tags, then replaces and adds through PATCH', function () {
        $existing = bookTag($this->organization->id, 'كهرباء');

        $response = $this->postJson('/api/app/v1/vendors', [
            'name' => 'شركة النور',
            'email' => 'sales@alnoor.sa',
            'phone' => '0551234567',
            'tag_ids' => [strtoupper($existing->public_id)],
            'new_tags' => ['مقاولات', 'كهرباء'],
        ])->assertCreated();

        expect(array_column($response->json('data.tags'), 'name'))->toBe(['كهرباء', 'مقاولات'])
            ->and($response->json('data.phone'))->toBe('+966551234567')
            ->and(VendorTag::query()->count())->toBe(2);

        $id = $response->json('data.id');

        $this->patchJson("/api/app/v1/vendors/{$id}", ['new_tags' => ['تقنية']])
            ->assertOk()
            ->assertJsonPath('data.tags.2.name', 'مقاولات');
        $this->patchJson("/api/app/v1/vendors/{$id}", ['tag_ids' => [$existing->public_id]])
            ->assertOk()
            ->assertJsonCount(1, 'data.tags');
    });

    it('filters by tags and categories (any of) and searches the contact and phone', function () {
        $electric = bookTag($this->organization->id, 'كهرباء');
        $it = bookTag($this->organization->id, 'تقنية');
        $category = Category::factory()->create();
        $a = bookVendor($this->organization->id, ['name' => 'أ', 'contact_name' => 'سلمان']);
        $b = bookVendor($this->organization->id, ['name' => 'ب', 'phone' => '+966559999999']);
        $c = bookVendor($this->organization->id, ['name' => 'ج']);
        $a->tags()->attach($electric->id, ['created_at' => now()]);
        $b->tags()->attach($it->id, ['created_at' => now()]);
        $c->categories()->attach($category->id);

        $ids = fn (string $query): array => array_column($this->getJson('/api/app/v1/vendors'.$query)->assertOk()->json('data'), 'id');

        expect($ids("?tag_id={$electric->public_id},{$it->public_id}"))->toBe([$a->public_id, $b->public_id])
            ->and($ids("?category_id={$category->public_id}"))->toBe([$c->public_id])
            ->and($ids('?q='.urlencode('سلمان')))->toBe([$a->public_id])
            ->and($ids('?q=559999'))->toBe([$b->public_id]);
    });

    it('keeps the ERP fields hidden in core and saves them in full', function () {
        $vendor = bookVendor($this->organization->id, ['name_en' => 'Kept Name', 'vat_number' => null]);

        foreach (['name_en' => 'New Name', 'vat_number' => '300000000000013', 'status' => 'blocked'] as $field => $value) {
            $response = $this->patchJson("/api/app/v1/vendors/{$vendor->public_id}", [$field => $value])->assertUnprocessable();
            expect($response->json('errors')[$field])->toBe([__('errors.feature_disabled_field')]);
        }

        $this->patchJson("/api/app/v1/vendors/{$vendor->public_id}", ['name' => 'اسم جديد', 'name_en' => 'Kept Name'])->assertOk();

        $this->releaseScope(ReleaseScope::Full);
        $this->organization->forceFill(['api_enabled' => true])->save();
        $this->patchJson("/api/app/v1/vendors/{$vendor->public_id}", ['name_en' => 'New Name', 'status' => 'blocked'])->assertOk();
    });
});

describe('invite this group', function () {
    beforeEach(function () {
        Billing::subscribe($this->organization);
        $this->competition = Competition::factory()->scheduled()->create(['organization_id' => $this->organization->id, 'created_by_user_id' => $this->user->id]);
        $this->tag = bookTag($this->organization->id, 'كهرباء');
        $this->url = "/api/app/v1/competitions/{$this->competition->public_id}/invitations/from-vendors";
    });

    it('invites every vendor of a tag in one click and skips duplicates and blocked vendors', function () {
        $first = bookVendor($this->organization->id, ['name' => 'أ']);
        $second = bookVendor($this->organization->id, ['name' => 'ب']);
        $blocked = bookVendor($this->organization->id, ['name' => 'ت', 'status' => VendorStatus::Blocked]);
        $invited = bookVendor($this->organization->id, ['name' => 'ث']);
        $archived = bookVendor($this->organization->id, ['name' => 'ج', 'status' => VendorStatus::Archived]);

        foreach ([$first, $second, $blocked, $invited, $archived] as $vendor) {
            $vendor->tags()->attach($this->tag->id, ['created_at' => now()]);
        }

        Invitation::factory()->sent()->create(['competition_id' => $this->competition->id, 'email' => $invited->email]);

        $response = $this->postJson($this->url, ['tag_ids' => [$this->tag->public_id]])
            ->assertCreated()
            ->assertJsonPath('meta.created', 2)
            ->assertJsonCount(2, 'data');

        expect(collect($response->json('meta.skipped'))->sortBy('email')->values()->all())->toEqualCanonicalizing([
            ['vendor_id' => $blocked->public_id, 'email' => $blocked->email, 'code' => 'vendor_blocked'],
            ['vendor_id' => $invited->public_id, 'email' => $invited->email, 'code' => 'invitation_duplicate'],
        ])->and(Invitation::query()->where('competition_id', $this->competition->id)->whereIn('vendor_id', [$first->id, $second->id])->count())->toBe(2);

        $this->postJson($this->url, ['tag_ids' => [$this->tag->public_id]])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'no_vendors_matched')
            ->assertJsonPath('message', 'لا يوجد موردون مطابقون لم تتم دعوتهم بعد.');
    });

    it('expands vendors, tags and categories together', function () {
        $category = Category::factory()->create();
        $byCategory = bookVendor($this->organization->id);
        $byCategory->categories()->attach($category->id);
        $byId = bookVendor($this->organization->id);

        $this->postJson($this->url, ['vendor_ids' => [$byId->public_id], 'category_ids' => [$category->public_id]])
            ->assertCreated()
            ->assertJsonPath('meta.created', 2)
            ->assertJsonPath('meta.skipped', []);
    });

    it('needs at least one group and answers no_vendors_matched for an empty one', function () {
        $this->postJson($this->url, [])->assertUnprocessable()->assertJsonValidationErrors(['vendor_ids', 'tag_ids', 'category_ids']);
        $this->postJson($this->url, ['tag_ids' => [$this->tag->public_id]])->assertUnprocessable()->assertJsonPath('code', 'no_vendors_matched');
    });

    it('keeps the competition rules: the invitation cutoff', function () {
        bookVendor($this->organization->id)->tags()->attach($this->tag->id, ['created_at' => now()]);
        $this->competition->forceFill(['invitation_cutoff_at' => now()->subMinute()])->save();

        $this->postJson($this->url, ['tag_ids' => [$this->tag->public_id]])->assertStatus(409)->assertJsonPath('code', 'invitation_cutoff_passed');
    });
});
