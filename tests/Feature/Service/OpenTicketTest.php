<?php

use App\Modules\Contract\Models\Contract;
use App\Modules\Contract\Models\Customer;
use App\Modules\Contract\Models\CustomerSite;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Holiday;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TitlePriority;
use App\Modules\Tenancy\Models\Branch;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Friday 16:00, Bangkok
    $this->travelTo('2026-06-12 16:00');

    allowAllBranches('helpdesk'); // a head-office dispatcher
    $this->helpdesk = userWithRole('helpdesk', ['name' => 'Helpdesk Here']);
    $this->branch = Branch::create(['code' => 'BKK', 'name' => 'Bangkok']);
    $this->tech = userWithRole('technician', ['name' => 'Tech One', 'branch_id' => $this->branch->id]);

    $this->customer = createCustomer(['name' => 'Acme']);
    $this->asset = createAsset(createAssetCategory(), ['customer_id' => $this->customer->id, 'branch_id' => $this->branch->id]);
    $this->contract = createContract($this->customer, [
        'service_window' => '8x5',
        'slas' => ['critical' => ['response_minutes' => 60, 'resolve_minutes' => 240]],
    ]);
    $this->contract->contractAssets()->create(['asset_id' => $this->asset->id]);
});

function ticketPayload(array $overrides = []): array
{
    return $overrides + [
        'customer_id' => test()->customer->id,
        'asset_id' => test()->asset->id,
        'contract_id' => test()->contract->id,
        // A critical title (config/sla.php): the priority comes from the title.
        'title' => 'Switch ไม่ทำงาน / ไฟพอร์ตไม่ติด',
        'source' => 'phone',
        'description' => 'ไฟสถานะดับทั้งตู้',
        'contact_name' => 'คุณสมศรี',
        'contact_phone' => '081-234-5678',
        'assignee_id' => test()->tech->id,
    ];
}

it('opens a ticket with a number, the contract SLA and business-hour due times', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload())->assertSessionHasNoErrors();

    $ticket = Ticket::first();
    expect($ticket->ticket_no)->toBe('TK001-2569-00001')
        ->and($ticket->status)->toBe(Ticket::STATUS_ASSIGNED)
        ->and($ticket->branch_id)->toBe($this->branch->id)
        ->and($ticket->service_window)->toBe('8x5')
        ->and($ticket->response_minutes)->toBe(60)
        // Friday 16:00 + 1h = Friday 17:00; + 4h = Friday 17:00 then Monday 08:00-11:00
        ->and($ticket->response_due_at->format('Y-m-d H:i'))->toBe('2026-06-12 17:00')
        ->and($ticket->resolve_due_at->format('Y-m-d H:i'))->toBe('2026-06-15 11:00')
        ->and($ticket->events()->pluck('type')->all())->toBe(['created', 'assigned']);

    $ticket->update(['status' => Ticket::STATUS_CLOSED]); // a device has one ticket at a time
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => 'Second']));
    expect(Ticket::latest('id')->first()->ticket_no)->toBe('TK001-2569-00002');
});

it('skips the company holidays when working out due times', function () {
    Holiday::create(['date' => '2026-06-15', 'name' => 'วันหยุดชดเชย']);

    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload());

    expect(Ticket::first()->resolve_due_at->format('Y-m-d H:i'))->toBe('2026-06-16 11:00');
});

it('makes staff give the customer and the contract: from the list, or why the job is outside any', function () {
    // a covering contract exists: one from the list, or "outside contract" with its type
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['contract_id' => null, 'contract_ref' => 'MA-OLD']))
        ->assertSessionHasErrors(['contract_id' => __('service.tickets.contract_required')]);
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['customer_id' => null, 'asset_id' => null, 'contract_id' => null]))
        ->assertSessionHasErrors('customer_id');

    // none covers this device: the type is required, "other" needs the reference too
    $uncovered = createAsset(createAssetCategory(), ['customer_id' => $this->customer->id]);
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $uncovered->id, 'contract_id' => null, 'contract_ref' => 'x']))
        ->assertSessionHasErrors(['outside_contract' => __('service.tickets.outside_contract_required')]);
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $uncovered->id, 'contract_id' => null, 'outside_contract' => 'unknown']))
        ->assertSessionHasErrors('outside_contract');
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $uncovered->id, 'contract_id' => null, 'outside_contract' => 'other']))
        ->assertSessionHasErrors('contract_ref');
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $uncovered->id, 'contract_id' => null, 'outside_contract' => 'chargeable', 'contract_ref' => 'QT-2569/12']))
        ->assertSessionHasNoErrors();

    $ticket = Ticket::first();
    // out of contract: the default SLA of its priority, in business hours
    expect($ticket->only(['contract_id', 'outside_contract', 'contract_ref', 'service_window', 'response_minutes', 'resolve_minutes']))
        ->toBe(['contract_id' => null, 'outside_contract' => 'chargeable', 'contract_ref' => 'QT-2569/12', 'service_window' => '8x5']
            + config("sla.defaults.{$ticket->priority}"))
        ->and($ticket->resolve_due_at)->not->toBeNull();
    $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ulid}")
        ->assertInertia(fn (Assert $page) => $page->where('ticket.contract', null)
            ->where('ticket.outside_contract', 'chargeable')->where('ticket.contract_ref', 'QT-2569/12'));

    // a job the covering contract does not take in: outside, the default SLA, the contract is dropped
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['outside_contract' => 'free']))->assertSessionHasNoErrors();
    $free = Ticket::latest('id')->first();
    expect($free->only(['contract_id', 'outside_contract', 'resolve_minutes']))
        ->toBe(['contract_id' => null, 'outside_contract' => 'free', 'resolve_minutes' => config("sla.defaults.{$free->priority}.resolve_minutes")]);
    Ticket::query()->update(['status' => Ticket::STATUS_CLOSED]);

    // a reference with a contract of the system is dropped
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['contract_ref' => 'ignored']))->assertSessionHasNoErrors();
    expect(Ticket::latest('id')->first()->only(['contract_ref', 'outside_contract']))->toBe(['contract_ref' => null, 'outside_contract' => null]);
    Ticket::query()->update(['status' => Ticket::STATUS_CLOSED]);

    // no SLA for the chosen priority on the contract: the default, in the contract's window
    $ticket->update(['status' => Ticket::STATUS_CLOSED]); // a device has one ticket at a time
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => 'ขอตั้งค่า VLAN']));
    $low = Ticket::latest('id')->first();
    expect($low->only(['contract_id', 'service_window', 'response_minutes', 'resolve_minutes']))
        ->toBe(['contract_id' => $this->contract->id, 'service_window' => $this->contract->service_window, 'response_minutes' => 480, 'resolve_minutes' => 4320])
        ->and($low->resolve_due_at)->not->toBeNull();
});

it('makes staff give what is wrong, who reported it and how to reach them', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['description' => '', 'contact_name' => '', 'contact_phone' => '']))
        ->assertSessionHasErrors(['description', 'contact_name', 'contact_phone']);
    expect(Ticket::count())->toBe(0);
});

it('rejects a contract that does not cover the asset and an asset of another customer', function () {
    $other = createCustomer();
    $otherContract = createContract($other);
    $uncovered = createAsset(createAssetCategory(), ['customer_id' => $this->customer->id]);

    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['contract_id' => $otherContract->id]))
        ->assertSessionHasErrors('contract_id');
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $uncovered->id]))
        ->assertSessionHasErrors('contract_id');
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['customer_id' => $other->id, 'contract_id' => null]))
        ->assertSessionHasErrors('asset_id');

    expect(Ticket::count())->toBe(0);
});

it('lets helpdesk assign on opening but not a user without tickets.assign', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['assignee_id' => $this->tech->id]))->assertSessionHasNoErrors();

    $ticket = Ticket::first();
    expect($ticket->status)->toBe(Ticket::STATUS_ASSIGNED)
        ->and($ticket->assignee_id)->toBe($this->tech->id)
        ->and($ticket->events()->pluck('body', 'type')->all())->toBe(['created' => null, 'assigned' => 'Tech One']);

    $this->actingAs(userWithRole('user', ['branch_id' => $this->branch->id]))->post('/tickets', ticketPayload(['assignee_id' => $this->tech->id]))
        ->assertSessionHasErrors('assignee_id');
});

it('makes staff who may assign pick who takes the job', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['assignee_id' => null]))
        ->assertSessionHasErrors('assignee_id');
    expect(Ticket::count())->toBe(0);
});

it('offers the customer\'s people as the person reporting, or our staff without a customer', function () {
    userWithRole('customer_it', ['name' => 'Acme IT', 'phone' => '081-111-1111', 'customer_id' => $this->customer->id]);
    userWithRole('customer_it', ['name' => 'Beta IT', 'customer_id' => createCustomer(['name' => 'Beta'])->id]);
    userWithRole('customer_it', ['name' => 'Acme Gone', 'customer_id' => $this->customer->id, 'is_active' => false]);

    $this->actingAs($this->helpdesk)->get("/tickets/create?customer_id={$this->customer->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('contactPeople', [['id' => User::where('name', 'Acme IT')->value('id'), 'name' => 'Acme IT', 'phone' => '081-111-1111', 'position' => null]]));

    $this->actingAs($this->helpdesk)->get('/tickets/create')
        ->assertInertia(fn (Assert $page) => $page
            ->where('contactPeople', fn ($people) => collect($people)->pluck('name')->sort()->values()->all() === ['Helpdesk Here', 'Tech One']));
});

it('gives the job to a technician who opens it, not leaving it new for the helpdesk', function () {
    $this->actingAs($this->tech)->post('/tickets', ticketPayload(['assignee_id' => null]))->assertSessionHasNoErrors();

    $ticket = Ticket::sole();
    expect($ticket->status)->toBe(Ticket::STATUS_ASSIGNED)
        ->and($ticket->assignee_id)->toBe($this->tech->id)
        ->and($ticket->reported_by)->toBe($this->tech->id);
});

it('leaves a ticket from someone who does not work on tickets new, for the helpdesk to assign', function () {
    $this->actingAs(userWithRole('user', ['branch_id' => $this->branch->id]))->post('/tickets', ticketPayload([
        'assignee_id' => null, 'asset_id' => null,
        'device_name' => 'Printer', 'device_brand' => 'HP', 'device_model' => 'M404', 'device_serial_unknown' => true, 'device_location' => 'ชั้น 2',
    ]))
        ->assertSessionHasNoErrors();

    expect(Ticket::sole()->status)->toBe(Ticket::STATUS_NEW)
        ->and(Ticket::sole()->assignee_id)->toBeNull();
});

it('fills the form from an asset and offers its covering contracts', function () {
    $this->actingAs($this->helpdesk)->get("/tickets/create?asset={$this->asset->ulid}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Service/Tickets/Create')
            ->where('preset.asset.id', $this->asset->id)
            ->where('preset.customer_id', $this->customer->id)
            ->where('contracts.0.id', $this->contract->id)
            ->where('contracts.0.slas.critical', ['response_minutes' => 60, 'resolve_minutes' => 240])
            ->where('assignees', fn ($users) => collect($users)->pluck('name')->contains('Tech One')));

    $this->actingAs($this->helpdesk)->get("/tickets/create?customer_id={$this->customer->id}&asset_search={$this->asset->asset_code}")
        ->assertInertia(fn (Assert $page) => $page->where('assetOptions.0.id', $this->asset->id)->where('assetOptions.0.photo', null));

    // the customer's sites, offered as where a device not in the system is
    CustomerSite::create(['customer_id' => $this->customer->id, 'name' => 'สำนักงานใหญ่']);
    $this->actingAs($this->helpdesk)->get("/tickets/create?customer_id={$this->customer->id}")
        ->assertInertia(fn (Assert $page) => $page->where('sites', ['สำนักงานใหญ่']));

    // with its photo, small, as in the issue/loan item picker
    $this->asset->addMedia(UploadedFile::fake()->image('front.jpg'))->withCustomProperties(['slot' => 0])->toMediaCollection('photos');
    $this->actingAs($this->helpdesk)->get("/tickets/create?customer_id={$this->customer->id}&asset_search={$this->asset->asset_code}")
        ->assertInertia(fn (Assert $page) => $page->where('assetOptions.0.photo', fn ($url) => str_starts_with($url, route('asset.assets.photos.show', [$this->asset, 0]).'?thumb=1')));
});

it('shows the tickets of an asset on the asset page', function () {
    openTicket($this->helpdesk, ticketPayload());

    $this->actingAs($this->helpdesk)->get("/assets/{$this->asset->ulid}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.0.ticket_no', 'TK001-2569-00001')
            ->where('can.openTicket', true));
});

it('forbids opening tickets without tickets.create', function () {
    $nobody = User::factory()->create(['branch_id' => $this->branch->id]);

    $this->actingAs($nobody)->get('/tickets/create')->assertForbidden();
    $this->actingAs($nobody)->post('/tickets', ticketPayload())->assertForbidden();
});

it('opens no second ticket for a device until the old one is closed or cancelled', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload())->assertSessionHasNoErrors();
    $first = Ticket::first();

    // Still running, and resolved but not yet closed: refused, naming the old ticket.
    foreach ([Ticket::STATUS_NEW, Ticket::STATUS_RESOLVED] as $status) {
        $first->forceFill(['status' => $status])->save();
        $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => 'Again']))
            ->assertSessionHasErrors(['asset_id' => __('service.tickets.asset_has_open', ['no' => $first->ticket_no])]);
    }
    expect(Ticket::count())->toBe(1);

    // Another device, or a job typed in without an asset, is not held up.
    $other = createAsset(createAssetCategory(), ['customer_id' => $this->customer->id]);
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => $other->id, 'contract_id' => null, 'outside_contract' => 'chargeable']))->assertSessionHasNoErrors();
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['asset_id' => null, 'device_name' => 'PC', 'device_brand' => 'Dell', 'device_model' => 'OptiPlex', 'device_serial' => 'SN1']))->assertSessionHasNoErrors();

    // Closed (or cancelled): a new ticket for the device opens.
    foreach ([Ticket::STATUS_CLOSED, Ticket::STATUS_CANCELLED] as $status) {
        Ticket::where('asset_id', $this->asset->id)->update(['status' => $status]);
        $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => "After {$status}"]))->assertSessionHasNoErrors();
    }
    expect(Ticket::where('asset_id', $this->asset->id)->count())->toBe(3);
});

it('takes the priority from the title, whatever was sent, and medium for a title not on the list', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => 'ขอตั้งค่า VLAN', 'priority' => 'critical']))->assertSessionHasNoErrors();
    $ticket = Ticket::latest('id')->first();
    expect($ticket->priority)->toBe('low');

    $ticket->update(['status' => Ticket::STATUS_CLOSED]); // a device has one ticket at a time
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload(['title' => 'Something else typed by hand', 'priority' => 'critical']))->assertSessionHasNoErrors();
    expect(Ticket::latest('id')->value('priority'))->toBe('medium');

    // The form shows the priority each title gets.
    $this->actingAs($this->helpdesk)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('titlePriorities.อินเทอร์เน็ตใช้งานไม่ได้', 'critical')
        ->where('defaultPriority', 'medium'));
});

it('lists only titles of the picker in the priorities of config/sla.php', function () {
    $presets = collect(__('ui.tickets.title_presets'))->flatMap(fn (array $group) => $group['items'])->all();

    expect(array_diff(array_keys(TitlePriority::map()), $presets))->toBe([]);
});

it('takes "-" as the brand and model of a device not in the system, and as a serial not known', function () {
    $this->actingAs($this->helpdesk)->post('/tickets', ticketPayload([
        'asset_id' => null, 'device_name' => 'PC', 'device_brand' => '-', 'device_model' => '-', 'device_serial' => '-',
    ]))->assertSessionHasNoErrors();

    expect(Ticket::first()->only(['device_brand', 'device_model', 'device_serial', 'device_serial_unknown']))
        ->toBe(['device_brand' => '-', 'device_model' => '-', 'device_serial' => null, 'device_serial_unknown' => true]);
});

it('adds a customer that is not there yet from the ticket form, and refuses one that is', function () {
    $page = route('service.tickets.create');
    $this->actingAs($this->helpdesk)->get($page)->assertInertia(fn ($p) => $p->where('can.createCustomer', true)->where('can.createContract', false));

    $this->actingAs($this->helpdesk)->from($page)->post('/customers/quick', ['name' => 'บริษัท ทดสอบเพิ่มเร็ว จำกัด', 'contact_name' => 'คุณเอ', 'phone' => '021234567'])
        ->assertRedirect($page)->assertSessionHasNoErrors();
    $customer = Customer::query()->where('name', 'บริษัท ทดสอบเพิ่มเร็ว จำกัด')->sole();
    expect($customer->code)->toStartWith('CUST')->and($customer->contact_name)->toBe('คุณเอ');

    // the same company written another way
    foreach (['บริษัท ทดสอบเพิ่มเร็ว จำกัด', 'ทดสอบเพิ่มเร็ว', 'บจก.ทดสอบ เพิ่มเร็ว', 'บริษัท ทดสอบเพิ่มเร็ว จำกัด (มหาชน)'] as $name) {
        $this->actingAs($this->helpdesk)->post('/customers/quick', ['name' => $name])
            ->assertSessionHasErrors(['name' => __('contract.customers.already_there', ['name' => $customer->name, 'code' => $customer->code])]);
    }

    $this->actingAs(userWithRole('technician'))->post('/customers/quick', ['name' => 'ลูกค้าอื่น'])->assertForbidden();

    // another company does not see it, and may have a customer of the same name
    $other = userWithRole('helpdesk', tenant: createTenant('other-quick'));
    $this->actingAs($other)->post('/customers/quick', ['name' => 'ทดสอบเพิ่มเร็ว'])->assertSessionHasNoErrors();
});

it('adds a project for a customer with none running, covering the device of the ticket, and never a second one', function () {
    $admin = userWithRole('admin_company');
    $customer = createCustomer(['name' => 'ลูกค้าไม่มีโครงการ']);
    $asset = createAsset(createAssetCategory(['name' => 'Quick', 'code_prefix' => 'QCK']), ['customer_id' => $customer->id]);
    $data = ['customer_id' => $customer->id, 'asset_id' => $asset->id, 'contract_no' => 'PRJ-1', 'title' => 'โครงการใหม่', 'service_window' => '8x5',
        'starts_on' => now()->toDateString(), 'ends_on' => now()->addYear()->toDateString()];

    // helpdesk has no contracts.create by default
    $this->actingAs($this->helpdesk)->post('/contracts/quick', $data)->assertForbidden();
    // it must be running today, or it would not cover the job
    $this->actingAs($admin)->post('/contracts/quick', ['starts_on' => now()->addDay()->toDateString()] + $data)->assertSessionHasErrors('starts_on');
    // another customer's device: nothing is saved
    $foreign = createAsset($asset->category, ['customer_id' => createCustomer()->id]);
    $this->actingAs($admin)->post('/contracts/quick', ['asset_id' => $foreign->id] + $data)->assertSessionHasErrors('asset_ids');
    expect(Contract::query()->where('contract_no', 'PRJ-1')->exists())->toBeFalse();

    $this->actingAs($admin)->post('/contracts/quick', $data)->assertSessionHasNoErrors();
    $this->actingAs($admin)->get("/tickets/create?customer_id={$customer->id}&asset_id={$asset->id}")
        ->assertInertia(fn ($p) => $p->has('contracts', 1)->where('contracts.0.contract_no', 'PRJ-1'));

    $this->actingAs($admin)->post('/contracts/quick', ['contract_no' => 'PRJ-2'] + $data)
        ->assertSessionHasErrors(['contract_no' => __('contract.contracts.already_there', ['no' => 'PRJ-1', 'title' => 'โครงการใหม่'])]);

    // a device outside the project: the form says which project the customer has
    $outside = createAsset($asset->category, ['customer_id' => $customer->id]);
    $this->actingAs($admin)->get("/tickets/create?customer_id={$customer->id}&asset_id={$outside->id}")
        ->assertInertia(fn ($p) => $p->has('contracts', 0)->where('customerContracts', ['PRJ-1 — โครงการใหม่']));

    // another company's customer is out of reach
    $stranger = userWithRole('admin_company', tenant: createTenant('other-project'));
    $this->actingAs($stranger)->post('/contracts/quick', ['contract_no' => 'X-1', 'asset_id' => null] + $data)->assertSessionHasErrors('customer_id');
});
