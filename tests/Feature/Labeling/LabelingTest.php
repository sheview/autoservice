<?php

use App\Modules\Contract\Actions\AddContractAssets;
use App\Modules\Identity\Models\Role;
use App\Modules\Labeling\Actions\QrSvg;
use App\Modules\Labeling\Models\AssetLabelPrint;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Tenancy\Models\Branch;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->tech = userWithRole('technician');
    $this->customer = createCustomer(['name' => 'Acme']);
    $category = createAssetCategory(['name' => 'Switch']);
    $this->a1 = createAsset($category, ['name' => 'Core switch', 'customer_id' => $this->customer->id]);
    $this->a2 = createAsset($category, ['name' => 'Edge switch']);
});

it('lists assets to label with search, filters and when they were last printed', function () {
    $this->actingAs($this->tech)->get('/labels')
        ->assertInertia(fn (Assert $page) => $page->component('Labeling/Index')
            ->where('assets.total', 2)
            ->where('assets.data.0.asset_code', $this->a1->asset_code)
            ->where('assets.data.0.customer', 'Acme')
            ->where('assets.data.0.last_printed_at', null));

    $this->actingAs($this->tech)->post('/labels/print', ['assets' => [$this->a1->ulid], 'template' => 'a4_3x8'])
        ->assertSessionHasNoErrors();

    expect(AssetLabelPrint::first())->asset_id->toBe($this->a1->id)->template->toBe('a4_3x8')->user_id->toBe($this->tech->id);

    $this->actingAs($this->tech)->get('/labels?printed=no')
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 1)->where('assets.data.0.ulid', $this->a2->ulid));
    $this->actingAs($this->tech)->get('/labels?printed=yes')
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 1)->where('assets.data.0.last_printed_at', fn ($at) => $at !== null));
    $this->actingAs($this->tech)->get('/labels?search=edge')
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 1));
    $this->actingAs($this->tech)->get("/labels?customer_id={$this->customer->id}&sort=name&direction=desc")
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 1));
});

it('lists the assets of a project and gives all of them to select at once', function () {
    $category = createAssetCategory();
    $assets = collect(range(1, 22))->map(fn () => createAsset($category, ['customer_id' => $this->customer->id]));
    $project = createContract($this->customer);
    app(AddContractAssets::class)->handle($project, $assets->pluck('id')->all());
    createContract($this->customer); // no assets: not offered
    $otherCustomer = createCustomer();
    $admin = userWithRole('admin_company');

    $this->actingAs($admin)->get("/labels?customer_id={$this->customer->id}&contract_id={$project->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->has('projects', 1)
            ->where('projects.0.customer_id', $this->customer->id)
            ->where('filters.contract_id', $project->id)
            ->where('assets.total', 22)
            ->has('assets.data', 20)
            ->has('projectAssets', 22));

    // together with the printed filter
    $this->actingAs($admin)->post('/labels/print', ['assets' => [$assets[0]->ulid, $this->a1->ulid], 'template' => 'roll_50x30']);
    $this->actingAs($admin)->get("/labels?contract_id={$project->id}&printed=no")
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 21)->has('projectAssets', 21));
    $this->actingAs($admin)->get("/labels?contract_id={$project->id}&printed=yes")
        ->assertInertia(fn (Assert $page) => $page->where('assets.total', 1)->where('projectAssets', [$assets[0]->ulid]));

    // a project of another customer than the chosen one is dropped
    $this->actingAs($admin)->get("/labels?customer_id={$otherCustomer->id}&contract_id={$project->id}")
        ->assertInertia(fn (Assert $page) => $page->where('filters.contract_id', null)->where('projectAssets', []));
});

it('offers no projects of another tenant or to someone who may not see contracts', function () {
    $other = createTenant('other');
    $theirs = asTenant($other, function () {
        $customer = createCustomer();
        $project = createContract($customer);
        app(AddContractAssets::class)->handle($project, [createAsset(createAssetCategory(), ['customer_id' => $customer->id])->id]);

        return $project;
    });
    $this->actingAs(userWithRole('admin_company'))->get("/labels?contract_id={$theirs->id}")
        ->assertInertia(fn (Assert $page) => $page->has('projects', 0)->where('filters.contract_id', null)->where('projectAssets', []));

    $mine = createContract($this->customer);
    app(AddContractAssets::class)->handle($mine, [$this->a1->id]);
    Role::create(['name' => 'viewer', 'label' => 'Viewer', 'guard_name' => 'web']);
    grantTo('viewer', ['assets.view', 'labels.view']);
    $this->actingAs(userWithRole('viewer'))->get("/labels?contract_id={$mine->id}")
        ->assertInertia(fn (Assert $page) => $page->has('projects', 0)->where('filters.contract_id', null)->where('projectAssets', []));
});

it('renders the print page with a QR code that opens the scan page', function () {
    $this->actingAs($this->tech)->get("/labels/print?assets={$this->a2->ulid},{$this->a1->ulid}&template=roll_40x25")
        ->assertInertia(fn (Assert $page) => $page->component('Labeling/Print')
            ->where('template', 'roll_40x25')
            ->has('labels', 2)
            // in the order asked for
            ->where('labels.0.ulid', $this->a2->ulid)
            ->where('labels.1.customer', 'Acme')
            ->where('labels.0.qr', fn ($svg) => str_starts_with($svg, '<svg') && str_contains($svg, 'viewBox')));

    // a bad link (opened in a new tab) is a 404, not a redirect back to itself
    $this->actingAs($this->tech)->get('/labels/print?assets=')->assertNotFound();
    $this->actingAs($this->tech)->get("/labels/print?assets={$this->a1->ulid}&template=huge")->assertNotFound();
    $this->actingAs($this->tech)->get('/labels/print?assets='.implode(',', array_fill(0, 301, $this->a1->ulid)))->assertNotFound();
});

it('prints the IP address on detailed labels, when the device has one', function () {
    $this->a1->update(['ip_address' => '192.168.100.200']);
    $url = "/labels/print?assets={$this->a1->ulid},{$this->a2->ulid}";

    $this->actingAs($this->tech)->get("{$url}&template=a3_5x6")
        ->assertInertia(fn (Assert $page) => $page->where('labels.0.ip_address', '192.168.100.200')->where('labels.1.ip_address', null));
    $this->actingAs($this->tech)->get("{$url}&template=roll_50x30")
        ->assertInertia(fn (Assert $page) => $page->where('labels.0.ip_address', null));
});

it('puts only its own link in the QR code of each label, not those of the labels before it', function () {
    $own = fn ($asset) => (new QrSvg)->handle(PublicUrl::forTenant($this->tenant, "/q/{$asset->asset_code}?k={$asset->fresh()->public_key}"));

    $this->actingAs($this->tech)->get("/labels/print?assets={$this->a1->ulid},{$this->a2->ulid}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('labels.0.qr', $own($this->a1))
            ->where('labels.1.qr', $own($this->a2)));
});

it('only labels assets the user may see', function () {
    $branch = Branch::create(['code' => 'CNX', 'name' => 'Chiang Mai']);
    $elsewhere = createAsset(createAssetCategory(), ['branch_id' => $branch->id]);
    $myBranch = Branch::create(['code' => 'BKK', 'name' => 'Bangkok']);
    $tech = userWithRole('technician', ['branch_id' => $myBranch->id]);

    $this->actingAs($tech)->get("/labels/print?assets={$elsewhere->ulid}")->assertNotFound();
    $this->actingAs($tech)->post('/labels/print', ['assets' => [$elsewhere->ulid, $this->a1->ulid], 'template' => 'roll_50x30']);
    expect(AssetLabelPrint::pluck('asset_id')->all())->toBe([$this->a1->id]);

    // office users cannot print labels
    $this->actingAs(userWithRole('user'))->get('/labels')->assertForbidden();
});

it('sends labels printed before to the QR page of the asset, for whoever may see the asset', function () {
    $this->get("/a/{$this->a1->ulid}")->assertRedirect('/login');

    $this->actingAs($this->tech)->get("/a/{$this->a1->ulid}")
        ->assertRedirect(PublicUrl::forTenant($this->tenant, '/q/'.$this->a1->asset_code.'?k='.$this->a1->fresh()->public_key));

    // an office user (assets.view own) only reaches what they hold
    $this->actingAs(userWithRole('user'))->get("/a/{$this->a1->ulid}")->assertNotFound();
    $this->actingAs($this->tech)->get('/a/NOTAULID')->assertNotFound();
});
it('keeps labels and scans per tenant, and scanning works with labeling switched off', function () {
    $this->actingAs($this->tech)->post('/labels/print', ['assets' => [$this->a1->ulid], 'template' => 'roll_50x30']);

    $other = createTenant('other');
    $theirAsset = asTenant($other, fn () => createAsset(createAssetCategory()));

    $this->actingAs($this->tech)->get("/a/{$theirAsset->ulid}")->assertNotFound();
    $this->actingAs($this->tech)->get("/labels/print?assets={$theirAsset->ulid}")->assertNotFound();
    $this->actingAs($this->tech)->post('/labels/print', ['assets' => [$theirAsset->ulid], 'template' => 'roll_50x30']);

    asTenant($other, fn () => expect(AssetLabelPrint::count())->toBe(0));
    expect(AssetLabelPrint::count())->toBe(1);

    Feature::for($this->tech->tenant)->deactivate(Modules::feature('labeling'));
    $this->actingAs($this->tech)->get('/labels')->assertNotFound();
    $this->actingAs($this->tech)->get("/a/{$this->a1->ulid}")->assertRedirect();
});

it('lists assets with labels.view but prints only with labels.print', function () {
    Role::create(['name' => 'viewer', 'label' => 'Viewer', 'guard_name' => 'web']);
    grantTo('viewer', ['assets.view', 'labels.view']);
    $viewer = userWithRole('viewer');

    $this->actingAs($viewer)->get('/labels')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.print', false));
    $this->actingAs($viewer)->get("/labels/print?assets={$this->a1->ulid}")->assertForbidden();
    $this->actingAs($viewer)->post('/labels/print', ['assets' => [$this->a1->ulid], 'template' => 'roll_50x30'])->assertForbidden();

    $this->actingAs($this->tech)->get('/labels')->assertInertia(fn (Assert $page) => $page->where('can.print', true));
});
