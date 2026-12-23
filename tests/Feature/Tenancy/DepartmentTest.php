<?php

use App\Modules\Maintenance\Actions\NotifyUpcomingPm;
use App\Modules\Maintenance\Models\PmVisit;
use App\Modules\Maintenance\Notifications\UpcomingPmNotification;
use App\Modules\Service\Jobs\SendTicketNotification;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Department;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = userWithRole('admin_company');
    $this->network = Department::create(['name' => 'Network']);
    $this->empty = Department::create(['name' => 'บัญชี']);
    $this->helpdesk = userWithRole('helpdesk');
    // Two of the department (one in another branch) and one outside it.
    $this->one = userWithRole('technician', ['department_id' => $this->network->id]);
    $this->two = userWithRole('technician', ['department_id' => $this->network->id, 'branch_id' => Branch::create(['code' => 'CNX', 'name' => 'เชียงใหม่'])->id]);
    $this->outsider = userWithRole('technician');
    $this->customer = createCustomer();
});

it('adds, edits, lists and removes departments', function () {
    $this->actingAs($this->admin)->post('/departments', ['name' => ' Data Center ', 'description' => ''])->assertSessionHasNoErrors();
    $department = Department::firstWhere('name', 'Data Center');
    $this->actingAs($this->admin)->post('/departments', ['name' => 'network'])->assertSessionHasErrors('name');
    $this->actingAs($this->admin)->post('/departments', ['name' => ''])->assertSessionHasErrors('name');
    $this->actingAs($this->admin)->put("/departments/{$department->id}", ['name' => 'DC', 'description' => 'ห้อง Server'])->assertSessionHasNoErrors();
    expect($department->fresh()->only(['name', 'description']))->toBe(['name' => 'DC', 'description' => 'ห้อง Server']);

    $this->actingAs($this->admin)->get('/departments?search=net')->assertInertia(fn (Assert $page) => $page->component('Tenancy/Departments')
        ->where('departments.total', 1)->where('departments.data.0.people', 2));
    $this->actingAs($this->admin)->get('/departments?people=no&sort=name&direction=desc')
        ->assertInertia(fn (Assert $page) => $page->where('departments.total', 2)->where('departments.data.1.name', 'DC'));
    $this->actingAs($this->admin)->get('/departments?people=yes')->assertInertia(fn (Assert $page) => $page->where('departments.total', 1));

    // Not while people are in it; a deleted one frees its name.
    $this->actingAs($this->admin)->delete("/departments/{$this->network->id}")->assertSessionHasErrors('department');
    $this->actingAs($this->admin)->delete("/departments/{$department->id}")->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post('/departments', ['name' => 'DC'])->assertSessionHasNoErrors();

    $this->actingAs($this->helpdesk)->get('/departments')->assertForbidden();
    $this->actingAs($this->helpdesk)->post('/departments', ['name' => 'x'])->assertForbidden();
    $this->actingAs($this->helpdesk)->delete("/departments/{$this->empty->id}")->assertForbidden();
});

it('puts a user in a department, never a customer account', function () {
    $data = fn (array $more) => $more + ['name' => 'New', 'email' => 'new@example.com', 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123'];

    $this->actingAs($this->admin)->post('/users', $data(['role' => 'customer_it', 'customer_id' => $this->customer->id, 'department_id' => $this->network->id]))
        ->assertSessionHasErrors('department_id');
    $this->actingAs($this->admin)->post('/users', $data(['role' => 'technician', 'department_id' => $this->network->id]))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get("/users?department_id={$this->network->id}")
        ->assertInertia(fn (Assert $page) => $page->where('users.total', 3)->where('users.data.0.department', 'Network'));
});

it('gives a ticket to a department: all of it sees the job, one takes it, the others still see it', function () {
    Bus::fake([SendTicketNotification::class]);
    $ticket = openTicket($this->helpdesk);
    $assign = fn (?int $id) => $this->actingAs($this->helpdesk)->post("/tickets/{$ticket->ulid}/assign", ['assignee_department_id' => $id]);

    // One without anybody who could do the work would leave the job unseen.
    $assign($this->empty->id)->assertSessionHasErrors('assignee_department_id');
    $assign($this->network->id)->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['assignee_id', 'assignee_role', 'assignee_department_id', 'status']))
        ->toBe(['assignee_id' => null, 'assignee_role' => null, 'assignee_department_id' => $this->network->id, 'status' => Ticket::STATUS_ASSIGNED]);
    Bus::assertDispatched(SendTicketNotification::class, fn ($job) => $job->event === 'assigned'
        && collect($job->userIds)->sort()->values()->all() === [$this->one->id, $this->two->id]);

    foreach ([$this->one, $this->two] as $user) {
        $this->actingAs($user)->get('/my-work')->assertInertia(fn (Assert $page) => $page
            ->where('todo', fn ($todo) => collect($todo)->contains('key', "ticket-{$ticket->id}")));
        $this->actingAs($user)->get('/tickets?assignee=me')->assertInertia(fn (Assert $page) => $page->where('tickets.total', 1)
            ->where('tickets.data.0.assignee', 'ทุกคนในแผนก Network'));
        $this->actingAs($user)->get("/tickets/{$ticket->ulid}")->assertOk();
    }
    $this->actingAs($this->outsider)->get('/tickets')->assertInertia(fn (Assert $page) => $page->where('tickets.total', 0));
    $this->actingAs($this->outsider)->get("/tickets/{$ticket->ulid}")->assertForbidden();
    $this->actingAs($this->admin)->delete("/departments/{$this->network->id}")->assertSessionHasErrors('department');

    $this->actingAs($this->two);
    $this->post("/tickets/{$ticket->ulid}/move", ['action' => 'start'])->assertSessionHasNoErrors();
    expect($ticket->fresh()->only(['assignee_id', 'assignee_department_id']))->toBe(['assignee_id' => $this->two->id, 'assignee_department_id' => $this->network->id]);

    // The other one may look, but not work on it, and it is no longer in their work.
    $this->actingAs($this->one)->get('/tickets')->assertInertia(fn (Assert $page) => $page->where('tickets.total', 1));
    $this->actingAs($this->one)->get("/tickets/{$ticket->ulid}")->assertOk();
    $this->actingAs($this->one)->get('/tickets?assignee=me')->assertInertia(fn (Assert $page) => $page->where('tickets.total', 0));
    $this->post("/tickets/{$ticket->ulid}/move", ['action' => 'hold', 'comment' => 'x'])->assertForbidden();
});

it('takes a department on the form that opens a ticket', function () {
    $this->actingAs($this->helpdesk)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('assigneeDepartments', [
            ['id' => $this->network->id, 'name' => 'Network', 'people' => 2],
            ['id' => $this->empty->id, 'name' => 'บัญชี', 'people' => 0],
        ]));

    $data = [
        'customer_id' => $this->customer->id, 'outside_contract' => 'chargeable', 'title' => 'เปิดไม่ติด', 'description' => 'x', 'source' => 'phone',
        'contact_name' => 'A', 'contact_phone' => '021234567', 'device_name' => 'PC', 'device_brand' => 'Acer', 'device_model' => 'X', 'device_serial_unknown' => true,
    ];
    $this->actingAs($this->helpdesk)->post('/tickets', $data)->assertSessionHasErrors('assignee_id');
    $this->actingAs($this->helpdesk)->post('/tickets', $data + ['assignee_department_id' => $this->network->id])->assertSessionHasNoErrors();
    expect(Ticket::sole()->assignee_department_id)->toBe($this->network->id);
});

it('gives a PM work order to a department: all of it sees it, whoever starts it does it', function () {
    Notification::fake();
    $asset = createAsset(createAssetCategory(), ['customer_id' => $this->customer->id]);
    $data = ['customer_id' => $this->customer->id, 'title' => 'PM', 'due_on' => today()->addDay()->toDateString(), 'asset_ids' => [$asset->id]];
    $this->actingAs($this->helpdesk)->post('/pm-visits', $data + ['assignee_department_id' => $this->empty->id])->assertSessionHasErrors('assignee_department_id');
    $this->actingAs($this->helpdesk)->post('/pm-visits', $data + ['assignee_department_id' => $this->network->id])->assertSessionHasNoErrors();
    $visit = PmVisit::sole();

    app(NotifyUpcomingPm::class)->handle();
    Notification::assertSentTo([$this->one, $this->two], UpcomingPmNotification::class);
    Notification::assertNotSentTo([$this->outsider, $this->helpdesk], UpcomingPmNotification::class);

    foreach ([$this->one, $this->two] as $user) {
        $this->actingAs($user)->get('/pm-visits?assignee=me')->assertInertia(fn (Assert $page) => $page->where('visits.total', 1)
            ->where('visits.data.0.assignee', 'ทุกคนในแผนก Network'));
        $this->actingAs($user)->get("/pm-visits/{$visit->ulid}")->assertOk();
        $this->actingAs($user)->get('/my-work')->assertInertia(fn (Assert $page) => $page
            ->where('todo', fn ($todo) => collect($todo)->contains(fn ($item) => str_contains($item['title'], $visit->visit_no))));
    }
    $this->actingAs($this->outsider)->get("/pm-visits/{$visit->ulid}")->assertForbidden();
    $this->actingAs($this->outsider)->post("/pm-visits/{$visit->ulid}/start")->assertForbidden();

    $this->actingAs($this->two)->post("/pm-visits/{$visit->ulid}/start")->assertSessionHasNoErrors();
    // A new date does not take it from the department.
    $this->actingAs($this->helpdesk)->put("/pm-visits/{$visit->ulid}", ['scheduled_on' => today()->toDateString(), 'assignee_id' => $this->two->id])->assertSessionHasNoErrors();
    expect($visit->fresh()->only(['assignee_id', 'assignee_department_id']))->toBe(['assignee_id' => $this->two->id, 'assignee_department_id' => $this->network->id]);

    $this->actingAs($this->one)->get("/pm-visits/{$visit->ulid}")->assertOk();
    $this->actingAs($this->one)->get('/pm-visits')->assertInertia(fn (Assert $page) => $page->where('visits.total', 1));
    $this->actingAs($this->one)->post("/pm-visits/{$visit->ulid}/submit")->assertForbidden();

    // Given to someone else by hand, it is theirs alone.
    $this->actingAs($this->helpdesk)->put("/pm-visits/{$visit->ulid}", ['assignee_id' => $this->outsider->id])->assertSessionHasNoErrors();
    expect($visit->fresh()->assignee_department_id)->toBeNull();
});

it('keeps departments per tenant', function () {
    $theirs = asTenant(createTenant('other'), fn () => Department::create(['name' => 'Theirs']));
    $ticket = openTicket($this->helpdesk);

    $this->actingAs($this->admin)->get('/departments')->assertInertia(fn (Assert $page) => $page->where('departments.total', 2));
    $this->actingAs($this->admin)->put("/departments/{$theirs->id}", ['name' => 'x'])->assertNotFound();
    $this->actingAs($this->admin)->delete("/departments/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->helpdesk)->post("/tickets/{$ticket->ulid}/assign", ['assignee_department_id' => $theirs->id])->assertSessionHasErrors('assignee_department_id');
    $this->actingAs($this->admin)->post('/users', ['name' => 'N', 'email' => 'n@example.com', 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
        'role' => 'technician', 'department_id' => $theirs->id])->assertSessionHasErrors('department_id');
});
