<?php

use App\Modules\Asset\Models\Asset;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Tenancy\Models\Branch;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Adding a new asset or part straight into the stock of another company of the checkout group
 * (StockCompanies): made inside that company, as its own, checked against its own lists.
 */

beforeEach(function () {
    $this->a = $this->tenant;
    $this->admin = userWithRole('admin_company', ['name' => 'Admin A']);
    $this->pcA = createAssetCategory(['name' => 'PC A', 'code_prefix' => 'PCA']);

    $this->b = createTenant('beta');
    [$this->pcB, $this->branchB] = asTenant($this->b, fn () => [
        createAssetCategory(['name' => 'PC B', 'code_prefix' => 'PCB']),
        Branch::create(['code' => 'B1', 'name' => 'สาขา B']),
    ]);

    $this->group = fn (array $tenants) => config(['tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, $tenants)]);
    $this->asset = fn (array $data = []) => $this->actingAs($this->admin)->post('/assets', $data + [
        'stock_company' => $this->b->ulid,
        'category_id' => $this->pcB->id,
        'branch_id' => $this->branchB->id,
        'name' => 'Switch สำรอง',
        'status' => 'spare',
        'owner' => 'company',
        'serials' => ['SN-1'],
    ]);
});

it('offers the companies of the group and the lists of the one picked', function () {
    ($this->group)([$this->a, $this->b]);

    $this->actingAs($this->admin)->get('/assets/create')->assertInertia(fn (Assert $page) => $page
        ->where('companies', fn ($companies) => collect($companies)->pluck('name')->sort()->values()->all() === ['Beta', 'Default'])
        ->where('company', $this->a->ulid)
        ->where('categories', fn ($categories) => collect($categories)->pluck('name')->all() === ['PC A']));

    $this->actingAs($this->admin)->get("/assets/create?company={$this->b->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('company', $this->b->ulid)
        ->where('categories', fn ($categories) => collect($categories)->pluck('name')->all() === ['PC B'])
        ->where('branches', [['id' => $this->branchB->id, 'name' => 'สาขา B']])
        ->where('customers', [])
        ->where('handedOutStatuses', []));

    $this->actingAs($this->admin)->get("/parts/create?company={$this->b->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('company', $this->b->ulid)
        ->where('contracts', [])
        ->where('categories', fn ($categories) => collect($categories)->pluck('name')->all() === ['PC B']));
});

it('adds an asset into the stock of another company of the group', function () {
    ($this->group)([$this->a, $this->b]);

    ($this->asset)()->assertSessionHasNoErrors()->assertRedirect('/assets');

    expect(Asset::count())->toBe(0);
    $asset = asTenant($this->b, fn () => Asset::sole());
    expect($asset->only(['tenant_id', 'asset_code', 'category_id', 'branch_id', 'status', 'customer_id', 'serial_number']))->toBe([
        'tenant_id' => $this->b->id, 'asset_code' => 'PCB-00001', 'category_id' => $this->pcB->id,
        'branch_id' => $this->branchB->id, 'status' => 'spare', 'customer_id' => null, 'serial_number' => 'SN-1',
    ]);
    expect(session('success'))->toBe('เพิ่มทรัพย์สิน PCB-00001 เข้าสต๊อกของ Beta เรียบร้อยแล้ว');
});

it('checks an asset for another company against that company only', function () {
    ($this->group)([$this->a, $this->b]);

    // A's category and serials of A mean nothing there; a customer or a holder is not for another company.
    ($this->asset)(['category_id' => $this->pcA->id])->assertSessionHasErrors('category_id');
    ($this->asset)(['owner' => 'customer', 'customer_id' => 1])->assertSessionHasErrors('owner');
    ($this->asset)(['status' => 'loaned', 'holder_name' => 'X', 'handed_out_on' => '2026-01-01'])->assertSessionHasErrors('status');

    createAsset($this->pcA, ['serial_number' => 'SN-1']);
    asTenant($this->b, fn () => createAsset($this->pcB, ['serial_number' => 'SN-B']));
    ($this->asset)()->assertSessionHasNoErrors();
    ($this->asset)(['serials' => ['SN-B']])->assertSessionHasErrors('serials.0');

    expect(asTenant($this->b, fn () => Asset::count()))->toBe(2)->and(Asset::count())->toBe(1);
});

it('adds a part with its first stock into another company of the group', function () {
    ($this->group)([$this->a, $this->b]);

    $this->actingAs($this->admin)->post('/parts', [
        'stock_company' => $this->b->ulid, 'name' => 'SFP 10G', 'unit' => 'ชิ้น', 'asset_category_id' => $this->pcB->id, 'initial_qty' => 3,
    ])->assertSessionHasNoErrors()->assertRedirect('/parts');

    expect(Part::count())->toBe(0);
    [$part, $movement] = asTenant($this->b, fn () => [Part::sole(), StockMovement::sole()]);
    expect($part->only(['tenant_id', 'qty_on_hand', 'asset_category_id']))->toBe(['tenant_id' => $this->b->id, 'qty_on_hand' => 3, 'asset_category_id' => $this->pcB->id])
        ->and($movement->only(['type', 'quantity', 'user_name']))->toBe(['type' => 'receive', 'quantity' => 3, 'user_name' => 'Admin A']);

    // A's category is not B's.
    $this->actingAs($this->admin)->post('/parts', [
        'stock_company' => $this->b->ulid, 'name' => 'SFP 1G', 'unit' => 'ชิ้น', 'asset_category_id' => $this->pcA->id,
    ])->assertSessionHasErrors('asset_category_id');
});

it('lets nobody add into a company outside the group', function () {
    // Tenant isolation: B is not in A's group, so A's staff can neither pick it nor post to it.
    ($this->group)([]);

    $this->actingAs($this->admin)->get('/assets/create')->assertInertia(fn (Assert $page) => $page->where('companies', [])->where('company', null));
    $this->actingAs($this->admin)->get("/assets/create?company={$this->b->ulid}")->assertForbidden();
    ($this->asset)()->assertForbidden();
    $this->actingAs($this->admin)->post('/parts', ['stock_company' => $this->b->ulid, 'name' => 'SFP', 'unit' => 'ชิ้น'])->assertForbidden();

    expect(asTenant($this->b, fn () => [Asset::count(), Part::count()]))->toBe([0, 0]);
});

it('needs the right to add assets in the user\'s own company', function () {
    ($this->group)([$this->a, $this->b]);
    // Staff of the group, but without "add assets" in their own company.
    $user = userWithRole('user');

    $this->actingAs($user)->post('/assets', ['stock_company' => $this->b->ulid, 'category_id' => $this->pcB->id, 'branch_id' => $this->branchB->id,
        'name' => 'X', 'status' => 'spare', 'owner' => 'company'])->assertForbidden();
    expect(asTenant($this->b, fn () => Asset::count()))->toBe(0);
});
