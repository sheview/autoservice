<?php

use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Models\Branch;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Monday 09:00
    $this->travelTo('2026-06-15 09:00');

    allowAllBranches('helpdesk'); // a head-office dispatcher
    $this->helpdesk = userWithRole('helpdesk', ['name' => 'Helpdesk Here']);
    $this->north = Branch::create(['code' => 'N', 'name' => 'North']);
    $this->south = Branch::create(['code' => 'S', 'name' => 'South']);
    $this->tech = userWithRole('technician', ['name' => 'Tech North', 'branch_id' => $this->north->id]);
    $this->otherTech = userWithRole('technician', ['name' => 'Tech South', 'branch_id' => $this->south->id]);

    $customer = createCustomer();
    $asset = createAsset(createAssetCategory(), ['customer_id' => $customer->id, 'branch_id' => $this->north->id]);
    $contract = createContract($customer, ['service_window' => '8x5', 'slas' => ['high' => ['response_minutes' => 120, 'resolve_minutes' => 480]]]);
    $contract->contractAssets()->create(['asset_id' => $asset->id]);

    $this->ticket = openTicket($this->helpdesk, [
        'customer_id' => $customer->id, 'asset_id' => $asset->id, 'contract_id' => $contract->id, 'priority' => 'high',
    ]);
});

function moveTicket(Ticket $ticket, string $action, ?string $comment = null)
{
    return test()->post("/tickets/{$ticket->ulid}/move", array_filter(['action' => $action, 'comment' => $comment]));
}

it('runs a ticket from assignment to closing in one step and keeps the SLA clock right', function () {
    // 8x5: Monday 09:00 + 8 business hours = Monday 17:00
    expect($this->ticket->resolve_due_at->format('Y-m-d H:i'))->toBe('2026-06-15 17:00');

    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_id' => $this->tech->id])->assertSessionHasNoErrors();

    $this->travelTo('2026-06-15 10:00');
    $this->actingAs($this->tech);
    moveTicket($this->ticket, 'start')->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->responded_at->format('H:i'))->toBe('10:00');

    // on hold 11:00 -> 14:00 = 3 business hours added to the resolve time
    $this->travelTo('2026-06-15 11:00');
    moveTicket($this->ticket, 'hold')->assertSessionHasErrors('comment');
    moveTicket($this->ticket, 'hold', 'รออะไหล่จากผู้ขาย')->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->status)->toBe(Ticket::STATUS_ON_HOLD);

    $this->travelTo('2026-06-15 14:00');
    moveTicket($this->ticket, 'start')->assertSessionHasNoErrors();
    $ticket = $this->ticket->fresh();
    expect($ticket->hold_minutes)->toBe(180)
        ->and($ticket->resolve_due_at->format('Y-m-d H:i'))->toBe('2026-06-16 11:00')
        ->and($ticket->responded_at->format('H:i'))->toBe('10:00');

    // Closing is one step: no approval after it.
    $this->travelTo('2026-06-15 15:00');
    moveTicket($this->ticket, 'resolve')->assertSessionHasNoErrors();

    $ticket = $this->ticket->fresh();
    expect($ticket->status)->toBe(Ticket::STATUS_CLOSED)
        ->and($ticket->resolved_at->format('Y-m-d H:i'))->toBe('2026-06-15 15:00')
        ->and($ticket->closed_at->format('Y-m-d H:i'))->toBe('2026-06-15 15:00')
        ->and($ticket->events()->where('type', 'status')->pluck('to_status')->all())
        ->toBe(['in_progress', 'on_hold', 'in_progress', 'closed'])
        ->and($ticket->events()->where('to_status', 'on_hold')->value('body'))->toBe('รออะไหล่จากผู้ขาย');
});

it('still closes, or sends back, a ticket left waiting for approval from before', function () {
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_id' => $this->tech->id])->assertSessionHasNoErrors();
    $this->ticket->refresh()->forceFill(['status' => Ticket::STATUS_RESOLVED, 'resolved_at' => now()])->save();

    $admin = userWithRole('admin_company');
    $this->actingAs($this->tech);
    moveTicket($this->ticket, 'approve')->assertForbidden();
    $this->actingAs($admin);
    moveTicket($this->ticket, 'reject', 'ยังพิมพ์ไม่ออก')->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->only(['status', 'resolved_at']))->toBe(['status' => 'in_progress', 'resolved_at' => null]);

    $this->ticket->refresh()->forceFill(['status' => Ticket::STATUS_RESOLVED, 'resolved_at' => now()])->save();
    moveTicket($this->ticket, 'approve')->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED);
});

it('refuses moves that the status does not allow', function () {
    $this->actingAs(userWithRole('admin_company'));

    moveTicket($this->ticket, 'approve')->assertSessionHasErrors('action');
    moveTicket($this->ticket, 'nonsense')->assertSessionHasErrors('action');
    moveTicket($this->ticket, 'cancel', 'ลูกค้าแจ้งซ้ำ')->assertSessionHasNoErrors();
    moveTicket($this->ticket, 'cancel', 'again')->assertSessionHasErrors('action');

    expect($this->ticket->fresh()->status)->toBe(Ticket::STATUS_CANCELLED);
});

it('lets only the assignee or a dispatcher work on a ticket', function () {
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_id' => $this->tech->id]);

    // same branch, not the assignee (scope own): cannot even see it
    $colleague = userWithRole('technician', ['branch_id' => $this->north->id]);
    $this->actingAs($colleague)->get("/tickets/{$this->ticket->ulid}")->assertForbidden();
    moveTicket($this->ticket, 'start')->assertForbidden();

    // with scope branch the colleague sees it but still cannot work on it
    setRoleScope('technician', 'branch', ['tickets.view', 'tickets.update']);
    $this->actingAs($colleague)->get("/tickets/{$this->ticket->ulid}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('actions', [])->where('can.update', true));
    moveTicket($this->ticket, 'start')->assertForbidden();

    // other branch: cannot even see it
    $this->actingAs($this->otherTech)->get("/tickets/{$this->ticket->ulid}")->assertForbidden();

    // technicians cannot assign or cancel
    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_id' => $colleague->id])->assertForbidden();
    moveTicket($this->ticket, 'cancel', 'x')->assertForbidden();
});

it('lets the assignee see a ticket of another branch', function () {
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_id' => $this->otherTech->id]);

    $this->actingAs($this->otherTech)->get("/tickets/{$this->ticket->ulid}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('actions', ['start']));
});

it('shows the buttons the user may press', function () {
    $this->actingAs($this->helpdesk)->get("/tickets/{$this->ticket->ulid}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('actions', ['cancel'])
            ->where('assignees', fn ($users) => collect($users)->pluck('name')->contains('Tech North')));
});

it('moves the due times when a new title changes the priority', function () {
    $this->actingAs($this->helpdesk)->put("/tickets/{$this->ticket->ulid}", [
        'title' => 'ขอตั้งค่า VLAN', 'priority' => 'critical', 'source' => 'email',
    ])->assertSessionHasNoErrors();

    $ticket = $this->ticket->fresh();
    // the contract has no SLA for "low": the default one
    expect($ticket->resolve_minutes)->toBe(4320)
        ->and($ticket->resolve_due_at)->not->toBeNull()
        ->and($ticket->events()->where('type', 'updated')->latest('id')->value('body'))->toBe('หัวข้อ, ความเร่งด่วน, ช่องทางแจ้ง');
});

it('corrects a device that is not in the system, and leaves a registered asset\'s alone', function () {
    $device = ['device_name' => 'Print Laser', 'device_brand' => 'PANTUM', 'device_model' => 'CP2100DW', 'device_serial' => 'CSXV000QP', 'device_location' => 'ชั้น 2'];
    $ticket = openTicket($this->helpdesk, $device + ['title' => 'Printer']);
    $form = ['title' => 'Printer', 'priority' => 'medium', 'source' => 'phone'];

    $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ulid}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('device.device_serial', 'CSXV000QP'));

    // the same rules as when opened: name, brand and model; the serial unless unknown
    $this->actingAs($this->helpdesk)->put("/tickets/{$ticket->ulid}", $form + ['device_name' => '', 'device_brand' => 'PANTUM', 'device_model' => 'X', 'device_serial' => ''])
        ->assertSessionHasErrors(['device_name', 'device_serial']);

    $this->actingAs($this->helpdesk)->put("/tickets/{$ticket->ulid}", $form + [
        'device_name' => 'Print Laser สี', 'device_brand' => 'PANTUM', 'device_model' => 'CP2200DW', 'device_serial' => 'OLD',
        'device_serial_unknown' => true, 'device_location' => 'ชั้น 3', 'device_ip' => '10.0.0.5',
    ])->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['device_name', 'device_model', 'device_serial', 'device_serial_unknown', 'device_location', 'device_ip']))->toBe([
        'device_name' => 'Print Laser สี', 'device_model' => 'CP2200DW', 'device_serial' => null,
        'device_serial_unknown' => true, 'device_location' => 'ชั้น 3', 'device_ip' => '10.0.0.5',
    ]);

    // a registered asset: no device form, and typed device facts are ignored
    $this->actingAs($this->helpdesk)->get("/tickets/{$this->ticket->ulid}/edit")->assertInertia(fn (Assert $page) => $page->where('device', null));
    $this->actingAs($this->helpdesk)->put("/tickets/{$this->ticket->ulid}", ['title' => 'X', 'priority' => 'high', 'source' => 'phone', 'device_name' => 'Hacked'])
        ->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->device_name)->not->toBe('Hacked');
});

it('adds comments and internal notes', function () {
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/comments", ['body' => 'โทรหาลูกค้าแล้ว', 'is_internal' => true])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->helpdesk)->get("/tickets/{$this->ticket->ulid}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('events', fn ($events) => collect($events)->where('type', 'comment')
                ->map(fn ($e) => [$e['body'], $e['is_internal'], $e['user_name']])->values()->all() === [['โทรหาลูกค้าแล้ว', true, 'Helpdesk Here']]));
});

it('needs the warranty checked before work starts', function () {
    $ticket = openTicket($this->helpdesk, ['title' => 'No warranty yet'], warrantyChecked: false);
    $this->actingAs($this->helpdesk)->post("/tickets/{$ticket->ulid}/assign", ['assignee_id' => $this->tech->id]);

    $this->actingAs($this->tech);
    moveTicket($ticket, 'start')->assertSessionHasErrors(['action' => 'กรุณาตรวจสอบการรับประกันของเครื่องก่อนเริ่มดำเนินการ']);
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    $this->post("/tickets/{$ticket->ulid}/warranty", ['warranty_status' => 'in_warranty'])->assertSessionHasNoErrors();
    moveTicket($ticket, 'start')->assertSessionHasNoErrors();
    expect($ticket->fresh())->warranty_status->toBe('in_warranty')->status->toBe(Ticket::STATUS_IN_PROGRESS);
});

it('takes the warranty from the asset register when the device has a warranty date', function () {
    $category = createAssetCategory(['name' => 'Router']);
    $covered = createAsset($category, ['branch_id' => $this->north->id, 'warranty_expires_at' => '2026-06-15']);
    $expired = createAsset($category, ['branch_id' => $this->north->id, 'warranty_expires_at' => '2026-06-14']);
    $this->actingAs($this->tech);

    foreach ([[$covered, 'in_warranty', '2026-06-15'], [$expired, 'out_of_warranty', '2026-06-14']] as [$asset, $status, $date]) {
        $ticket = openTicket($this->helpdesk, ['asset_id' => $asset->id], warrantyChecked: false);
        app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);

        moveTicket($ticket, 'start')->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        expect($ticket->status)->toBe(Ticket::STATUS_IN_PROGRESS)
            ->and($ticket->warranty_status)->toBe($status)
            ->and($ticket->warranty_expires_on?->toDateString())->toBe($date)
            ->and($ticket->warranty_checked_by_name)->toBe('Tech North')
            ->and($ticket->events()->where('type', 'warranty')->value('body'))->toContain('ทะเบียนทรัพย์สิน');
    }
});

it('needs the repair report before the job is done or closed', function () {
    $ticket = openTicket($this->helpdesk, reportFilled: false);
    app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/move", ['action' => 'start'])->assertSessionHasNoErrors();

    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/move", ['action' => 'resolve'])->assertSessionHasErrors('action');
    expect($ticket->fresh()->status)->toBe('in_progress');

    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/report", ['cause' => 'Fan dead', 'approver_name' => 'Khun A'])->assertSessionHasNoErrors();
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/move", ['action' => 'resolve'])->assertSessionHasNoErrors();
    expect($ticket->fresh()->status)->toBe('closed');
});

it('gives a ticket to a role: everyone with it sees the job in their work, and whoever starts it takes it', function () {
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_role' => 'customer_it'])
        ->assertSessionHasErrors('assignee_role');
    $this->actingAs($this->helpdesk)->post("/tickets/{$this->ticket->ulid}/assign", ['assignee_role' => 'technician'])
        ->assertSessionHasNoErrors();

    $ticket = $this->ticket->fresh();
    expect($ticket->only(['assignee_id', 'assignee_role', 'status']))
        ->toBe(['assignee_id' => null, 'assignee_role' => 'technician', 'status' => Ticket::STATUS_ASSIGNED]);

    // Both technicians (even of another branch) have it in their work, and may see it.
    foreach ([$this->tech, $this->otherTech] as $tech) {
        $this->actingAs($tech)->get('/my-work')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('todo', fn ($todo) => collect($todo)->contains('key', "ticket-{$ticket->id}")));
        $this->actingAs($tech)->get('/tickets?assignee=me')->assertInertia(fn (Assert $page) => $page
            ->where('tickets.data', fn ($rows) => collect($rows)->pluck('ticket_no')->contains($ticket->ticket_no)));
        $this->actingAs($tech)->get("/tickets/{$ticket->ulid}")->assertOk();
    }
    $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('ticket.assignee', 'ทุกคนในบทบาท '.__('ช่างเทคนิค'))
        ->where('assigneeRoles', fn ($roles) => collect($roles)->pluck('name')->contains('technician')
            && ! collect($roles)->pluck('name')->contains('customer_it')));

    // The one who starts takes the job; it leaves the other one's work.
    $this->actingAs($this->otherTech);
    moveTicket($ticket, 'start')->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['assignee_id', 'assignee_role', 'status']))
        ->toBe(['assignee_id' => $this->otherTech->id, 'assignee_role' => null, 'status' => Ticket::STATUS_IN_PROGRESS]);

    $this->actingAs($this->tech)->get('/my-work')->assertInertia(fn (Assert $page) => $page
        ->where('todo', fn ($todo) => ! collect($todo)->contains('key', "ticket-{$ticket->id}")));
    $this->actingAs($this->tech);
    moveTicket($ticket, 'resolve')->assertForbidden();
});
