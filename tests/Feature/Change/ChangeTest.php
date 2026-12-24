<?php

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Actions\MyOpenWorkCounts;
use App\Modules\Service\Models\Holiday;
use App\Modules\Tenancy\Support\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Change management: planned, approved by someone else, carried out, checked and closed; the
 * problem it was made for follows.
 */

beforeEach(function () {
    $this->travelTo('2026-12-24 09:00');
    $this->admin = userWithRole('admin_company', ['name' => 'Admin Boss']);
    $this->desk = userWithRole('helpdesk', ['name' => 'Desk One']);
    $this->data = fn (array $data = []) => $data + [
        'title' => 'เปลี่ยน Core Switch', 'type' => 'normal', 'risk' => 'high', 'reason' => 'PSU เสื่อม', 'impact' => 'เน็ตล่ม 30 นาที',
        'plan' => '1. ถอด 2. ใส่', 'rollback_plan' => 'ใส่ตัวเดิม', 'planned_start_at' => '2026-12-26T20:00', 'planned_end_at' => '2026-12-26T21:00',
        'implementer_id' => $this->desk->id,
    ];
    $this->make = function ($user = null, array $data = []) {
        $this->actingAs($user ?? $this->desk)->post('/changes', ($this->data)($data))->assertSessionHasNoErrors();

        return ChangeRequest::latest('id')->first();
    };
    $this->move = fn (ChangeRequest $change, string $action, $user, array $data = []) => $this->actingAs($user)
        ->post("/changes/{$change->ulid}/move", ['action' => $action] + $data);
    $this->finish = function (ChangeRequest $change, string $result) {
        ($this->move)($change, 'submit', $this->desk)->assertSessionHasNoErrors();
        ($this->move)($change, 'approve', $this->admin)->assertSessionHasNoErrors();
        ($this->move)($change, 'start', $this->desk)->assertSessionHasNoErrors();
        ($this->move)($change, 'finish', $this->desk, ['result' => $result, 'note' => 'ทำแล้ว'])->assertSessionHasNoErrors();
        ($this->move)($change, 'close', $this->admin, ['note' => 'ตรวจแล้ว'])->assertSessionHasNoErrors();
    };
    $this->problem = fn (string $status) => Problem::create([
        'problem_no' => 'PB-X-'.Problem::count(), 'title' => 'Switch ดับ', 'description' => 'x', 'status' => $status, 'root_cause' => 'PSU', 'created_by' => $this->desk->id,
    ]);
});

it('goes from a draft to closed, with who approved it', function () {
    $change = ($this->make)();
    expect($change->change_no)->toBe('CR-2569-00001')->and($change->status)->toBe('draft')
        ->and($change->planned_start_at->format('Y-m-d H:i'))->toBe('2026-12-26 20:00');
    ($this->finish)($change, 'success');

    $change->refresh();
    expect($change->status)->toBe('closed')->and($change->approved_by_name)->toBe('Admin Boss')->and($change->result)->toBe('success')
        ->and($change->events()->where('type', 'status')->pluck('to_status')->all())->toBe(['pending', 'approved', 'in_progress', 'review', 'closed']);
    $this->get("/changes/{$change->ulid}")->assertInertia(fn (Assert $page) => $page->component('Change/Show')->where('actions', []));
    ($this->move)($change, 'start', $this->desk)->assertSessionHasErrors('action');
});

it('needs every part of the plan', function () {
    $this->actingAs($this->desk)->post('/changes', [])->assertSessionHasErrors([
        'title', 'type', 'risk', 'reason', 'impact', 'plan', 'rollback_plan', 'planned_start_at', 'planned_end_at', 'implementer_id',
    ]);
    $this->post('/changes', ($this->data)(['planned_end_at' => '2026-12-26T19:00']))->assertSessionHasErrors('planned_end_at');
});

it('never lets anyone approve their own request, a superadmin neither', function () {
    $own = ($this->make)($this->admin);
    ($this->move)($own, 'submit', $this->admin)->assertSessionHasNoErrors();
    $this->get("/changes/{$own->ulid}")->assertInertia(fn (Assert $page) => $page->where('actions', ['cancel'])->where('waitsForOthers', true));
    ($this->move)($own, 'approve', $this->admin)->assertSessionHasErrors('action');
    ($this->move)($own, 'reject', $this->admin, ['note' => 'x'])->assertSessionHasErrors('action');
    // The helpdesk has no right to approve at all.
    ($this->move)($own, 'approve', $this->desk)->assertForbidden();
    expect($own->refresh()->status)->toBe('pending');

    ($this->move)($own, 'approve', userWithRole('admin_company'))->assertSessionHasNoErrors();
    expect($own->refresh()->status)->toBe('approved');

    $super = createSuperadmin();
    $own->update(['status' => 'pending', 'created_by' => $super->id]);
    $this->actingAs($super)->post('/platform/impersonation/'.app(TenantContext::class)->tenant()->ulid)->assertRedirect(route('dashboard'));
    $this->post("/changes/{$own->ulid}/move", ['action' => 'approve'])->assertSessionHasErrors('action');
    expect($own->refresh()->status)->toBe('pending');
});

it('sends a request turned down back to its author, and locks one that was sent', function () {
    $change = ($this->make)();
    ($this->move)($change, 'submit', $this->desk);
    $this->put("/changes/{$change->ulid}", ($this->data)(['title' => 'แอบแก้']))->assertSessionHasErrors('title');
    $this->get("/changes/{$change->ulid}/edit")->assertForbidden();

    ($this->move)($change, 'reject', $this->admin)->assertSessionHasErrors('note');
    ($this->move)($change, 'reject', $this->admin, ['note' => 'เลื่อนวัน'])->assertSessionHasNoErrors();
    expect($change->refresh()->status)->toBe('draft')->and($change->events()->latest('id')->first()->only(['type', 'body']))->toBe(['type' => 'rejected', 'body' => 'เลื่อนวัน']);
    $this->actingAs($this->desk)->put("/changes/{$change->ulid}", ($this->data)(['title' => 'แก้แล้ว']))->assertSessionHasNoErrors();
    expect($change->refresh()->title)->toBe('แก้แล้ว');
});

it('counts what waits for the approver on the menu, their own request left out', function () {
    $count = fn ($user) => app(MyOpenWorkCounts::class)->handle($user->fresh())['change.changes.index'] ?? 0;
    ($this->move)(($this->make)(), 'submit', $this->desk);
    ($this->move)(($this->make)($this->admin), 'submit', $this->admin);

    expect($count($this->admin))->toBe(1)->and($count($this->desk))->toBe(0);
});

it('moves the problem on when the change made for it succeeds', function () {
    $problem = ($this->problem)('known_error');
    $this->actingAs($this->desk)->get("/changes/create?problem={$problem->ulid}")->assertInertia(fn (Assert $page) => $page->where('problem.problem_no', $problem->problem_no));
    $change = ($this->make)(null, ['problem' => $problem->ulid]);
    expect($change->problem_id)->toBe($problem->id)->and($problem->refresh()->status)->toBe('pending_fix');
    $this->get("/problems/{$problem->ulid}")->assertInertia(fn (Assert $page) => $page->where('changes.0.change_no', $change->change_no));

    // Not cancelled while its change is running.
    $this->post("/problems/{$problem->ulid}/move", ['action' => 'cancel', 'note' => 'x'])->assertSessionHasErrors('action');

    ($this->finish)($change, 'success');
    $problem->refresh();
    expect($problem->status)->toBe('monitoring')->and($problem->monitor_until->toDateString())->toBe('2027-01-23')
        ->and($problem->resolution)->toBe("{$change->change_no}: ทำแล้ว");
});

it('brings up the problems with a known cause and no change running', function () {
    $suggestions = fn ($user) => array_column($this->actingAs($user)->get('/changes')->assertOk()->viewData('page')['props']['suggestions'], 'problem_no');
    ($this->problem)('open');
    $known = ($this->problem)('known_error');
    $waiting = ($this->problem)('pending_fix');
    $waiting->update(['priority' => 'critical']);
    expect($suggestions($this->desk))->toBe([$waiting->problem_no, $known->problem_no])
        // A technician only for their own problems.
        ->and($suggestions(userWithRole('technician')))->toBe([]);

    $change = ($this->make)(null, ['problem' => $known->ulid]);
    expect($suggestions($this->desk))->toBe([$waiting->problem_no]);
    ($this->finish)($change, 'failed');
    expect($suggestions($this->desk))->toBe([$waiting->problem_no, $known->problem_no])
        ->and($suggestions(userWithRole('admin_company', [], createTenant('other'))))->toBe([]);
});

it('leaves the problem waiting when the change fails, and takes none before the cause is known', function () {
    $problem = ($this->problem)('pending_fix');
    ($this->finish)(($this->make)(null, ['problem' => $problem->ulid]), 'rolled_back');
    expect($problem->refresh()->status)->toBe('pending_fix')->and($problem->events()->latest('id')->value('type'))->toBe('change_rolled_back');

    $this->actingAs($this->desk)->post('/changes', ($this->data)(['problem' => ($this->problem)('open')->ulid]))->assertSessionHasErrors('problem');
});

it('fills in a new change: templates, the problems to fix with the one that suits, the next working evening', function () {
    // Thursday 24 December 2026; the 25th is a holiday, then the weekend.
    Holiday::create(['date' => '2026-12-25', 'name' => 'x']);
    ($this->problem)('open');
    $problem = ($this->problem)('known_error');
    $problem->update(['root_cause' => 'firmware bug', 'owner_id' => $this->desk->id]);

    $this->actingAs($this->desk)->get('/changes/create')->assertInertia(fn (Assert $page) => $page
        ->where('startAt', '2026-12-28T18:00')
        ->has('problems', 1)
        ->where('problems.0.ulid', $problem->ulid)->where('problems.0.template', 'patch')->where('problems.0.owner_id', $this->desk->id)
        ->where('problems.0.reason', fn (string $text) => str_contains($text, 'firmware bug'))
        ->where('templates', fn ($templates) => collect($templates)->every(fn ($row) => in_array($row['type'], ChangeRequest::TYPES, true)
            && in_array($row['risk'], ChangeRequest::RISKS, true) && $row['hours'] > 0 && filled($row['impact']) && filled($row['plan']) && filled($row['rollback_plan']))));
});

it('lists changes with search, filters and sort', function () {
    ($this->make)(null, ['title' => 'Patch server', 'type' => 'standard', 'risk' => 'low', 'planned_start_at' => '2026-12-25T10:00']);
    ($this->make)();
    $names = fn (string $query) => array_column($this->actingAs($this->desk)->get("/changes?{$query}")->assertOk()->viewData('page')['props']['changes']['data'], 'title');

    expect($names('search=Patch'))->toBe(['Patch server'])
        ->and($names('type=normal'))->toBe(['เปลี่ยน Core Switch'])
        ->and($names('risk=low'))->toBe(['Patch server'])
        ->and($names('sort=planned_start_at&direction=asc'))->toBe(['Patch server', 'เปลี่ยน Core Switch'])
        ->and($names('status=closed'))->toBe([]);
});

it('is for staff only, and keeps the changes of another company out', function () {
    $change = ($this->make)();
    $customer = userWithRole('customer_it', ['customer_id' => createCustomer()->id]);
    grantTo('customer_it', ['changes.view']);
    $this->actingAs($customer)->get('/changes')->assertForbidden();

    $problem = ($this->problem)('known_error');
    $other = createTenant('other');
    $stranger = userWithRole('admin_company', [], $other);
    $this->actingAs($stranger)->get("/changes/{$change->ulid}")->assertNotFound();
    $this->put("/changes/{$change->ulid}", ($this->data)())->assertNotFound();
    $this->post("/changes/{$change->ulid}/move", ['action' => 'approve'])->assertNotFound();
    $this->get('/changes?status=all')->assertInertia(fn (Assert $page) => $page->where('changes.total', 0));
    $this->post('/changes', ($this->data)(['problem' => $problem->ulid]))->assertSessionHasErrors(['problem', 'implementer_id']);
    expect(asTenant($other, fn () => ChangeRequest::count()))->toBe(0);
});
