<?php

use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Models\Ticket;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Problem management: opened from tickets that keep coming back, analysed, its workaround shown to
 * the technicians on the tickets, fixed for good, watched, and closed once it did not come back.
 */

beforeEach(function () {
    $this->travelTo('2026-12-24 09:00');
    $this->desk = userWithRole('helpdesk', ['name' => 'Desk One']);
    $this->open = function ($user = null, array $data = []) {
        $this->actingAs($user ?? $this->desk)->post('/problems', $data + [
            'title' => 'Switch ดับซ้ำ', 'description' => 'ดับทุกสัปดาห์', 'priority' => 'high', 'owner_id' => null, 'tickets' => [],
        ])->assertSessionHasNoErrors();

        return Problem::latest('id')->first();
    };
    $this->move = fn (Problem $problem, string $action, array $data = [], $user = null) => $this->actingAs($user ?? $this->desk)
        ->post("/problems/{$problem->ulid}/move", ['action' => $action] + $data);
    $this->known = function (?Problem $problem = null) {
        $problem ??= ($this->open)();
        ($this->move)($problem, 'known_error', ['root_cause' => 'PSU เสื่อม', 'workaround' => 'ถอดปลั๊ก 10 วินาที'])->assertSessionHasNoErrors();

        return $problem->refresh();
    };
    // Tickets of one device, each closed before the next is opened.
    $this->repeat = function (int $count) {
        $asset = createAsset(createAssetCategory(), ['name' => 'Switch 3F']);

        return collect(range(1, $count))->map(function () use ($asset) {
            Ticket::query()->update(['status' => Ticket::STATUS_CLOSED]);

            return openTicket($this->desk, ['asset_id' => $asset->id, 'title' => 'Switch down'])->refresh();
        });
    };
});

it('opens a problem with its tickets, numbered by the Buddhist year', function () {
    $tickets = ($this->repeat)(2);
    $problem = ($this->open)(null, ['tickets' => $tickets->pluck('ulid')->all()]);

    expect($problem->problem_no)->toBe('PB-2569-00001')->and($problem->status)->toBe('open')
        ->and($problem->ticketLinks()->orderBy('ticket_id')->pluck('ticket_id')->all())->toBe($tickets->pluck('id')->all())
        ->and(($this->open)()->problem_no)->toBe('PB-2569-00002');

    $this->get("/problems/{$problem->ulid}")->assertInertia(fn (Assert $page) => $page->component('Problem/Show')
        ->has('tickets', 2)->where('hiddenTickets', 0)->where('can.update', true)->where('actions', ['investigate', 'known_error', 'cancel']));

    $this->delete("/problems/{$problem->ulid}/tickets/{$tickets[0]->ulid}")->assertSessionHasNoErrors();
    expect($problem->ticketLinks()->count())->toBe(1);
    // Tied twice: once.
    $this->post("/problems/{$problem->ulid}/tickets", ['ticket' => $tickets[1]->ulid])->assertSessionHasNoErrors();
    expect($problem->ticketLinks()->count())->toBe(1);
});

it('warns on the ticket of a device that keeps breaking down, and brings its tickets to the new problem', function () {
    [$first, $second] = ($this->repeat)(2)->all();
    $this->actingAs($this->desk)->get("/tickets/{$second->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('problems.suggest', false)->where('problems.repeats', 2));

    Ticket::query()->update(['status' => Ticket::STATUS_CLOSED]);
    $third = openTicket($this->desk, ['asset_id' => $first->asset_id])->refresh();
    $this->get("/tickets/{$third->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('problems.suggest', true)->where('problems.repeats', 3)->where('problems.can_create', true));
    $this->get("/problems/create?ticket={$third->ulid}")->assertInertia(fn (Assert $page) => $page->has('presetTickets', 3));

    // Older than 90 days: not counted.
    Ticket::whereKey($first->id)->update(['created_at' => now()->subDays(91)]);
    $this->get("/tickets/{$third->ulid}")->assertInertia(fn (Assert $page) => $page->where('problems.suggest', false));
});

it('shows the workaround to the technician on the ticket, and offers the running problem on the next one', function () {
    $ticket = ($this->repeat)(1)->first();
    $problem = ($this->known)(($this->open)(null, ['tickets' => [$ticket->ulid]]));

    $tech = userWithRole('technician');
    $ticket->update(['status' => Ticket::STATUS_CLOSED, 'assignee_id' => $tech->id]);
    $this->actingAs($tech)->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('problems.linked.0.problem_no', $problem->problem_no)->where('problems.linked.0.workaround', 'ถอดปลั๊ก 10 วินาที'));

    $next = openTicket($this->desk, ['asset_id' => $ticket->asset_id])->refresh();
    $this->actingAs($this->desk)->get("/tickets/{$next->ulid}")->assertInertia(fn (Assert $page) => $page
        ->has('problems.linked', 0)->where('problems.related.0.ulid', $problem->ulid)->where('problems.related.0.can_link', true)
        ->where('problems.suggest', false));
});

it('keeps the 5 whys and the fishbone, without the empty answers', function () {
    $problem = ($this->open)();
    $this->put("/problems/{$problem->ulid}/analysis", [
        'analysis_method' => 'five_whys', 'five_whys' => ['ไฟไม่เข้า', '', 'PSU เสีย', null, ''],
        'fishbone' => ['equipment' => 'PSU เก่า', 'people' => ''], 'root_cause' => '', 'workaround' => 'รีบูต',
    ])->assertSessionHasNoErrors();

    $problem->refresh();
    expect($problem->five_whys)->toBe(['ไฟไม่เข้า', 'PSU เสีย'])->and($problem->fishbone)->toBe(['equipment' => 'PSU เก่า'])
        ->and($problem->events()->latest('id')->value('type'))->toBe('workaround');

    $this->put("/problems/{$problem->ulid}/analysis", ['analysis_method' => 'guess', 'five_whys' => [], 'fishbone' => ['luck' => 'x']])
        ->assertSessionHasErrors(['analysis_method', 'fishbone']);

    // A known error keeps its cause.
    ($this->known)($problem);
    $this->put("/problems/{$problem->ulid}/analysis", ['five_whys' => [], 'fishbone' => [], 'root_cause' => ''])->assertSessionHasErrors('root_cause');
});

it('goes from open to closed only step by step, and only when it is confirmed not to come back', function () {
    $problem = ($this->open)();
    ($this->move)($problem, 'monitor', ['resolution' => 'x', 'monitor_until' => '2027-01-24'])->assertSessionHasErrors('action');
    ($this->move)($problem, 'investigate')->assertSessionHasNoErrors();
    ($this->move)($problem, 'known_error')->assertSessionHasErrors('root_cause');
    ($this->known)($problem);
    ($this->move)($problem, 'monitor', ['resolution' => '', 'monitor_until' => '2026-12-01'])->assertSessionHasErrors(['resolution', 'monitor_until']);
    ($this->move)($problem, 'monitor', ['resolution' => 'เปลี่ยน PSU', 'monitor_until' => '2027-01-24'])->assertSessionHasNoErrors();
    ($this->move)($problem, 'close', ['note' => 'ปกติ'])->assertSessionHasErrors('confirmed');
    ($this->move)($problem, 'close', ['note' => 'ปกติ', 'confirmed' => true])->assertSessionHasNoErrors();

    $problem->refresh();
    expect($problem->status)->toBe('closed')->and($problem->closed_at)->not->toBeNull()
        ->and($problem->events()->where('type', 'status')->pluck('to_status')->all())->toBe(['investigating', 'known_error', 'monitoring', 'closed']);
    $this->put("/problems/{$problem->ulid}/analysis", ['five_whys' => [], 'fishbone' => [], 'root_cause' => 'x'])->assertForbidden();

    // It came back after all.
    ($this->move)($problem, 'recur', ['note' => 'ดับอีก'])->assertSessionHasNoErrors();
    expect($problem->refresh()->status)->toBe('investigating')->and($problem->closed_at)->toBeNull();
});

it('lists problems with search, filters and sort', function () {
    ($this->known)(($this->open)(null, ['title' => 'Printer jam', 'priority' => 'low', 'owner_id' => $this->desk->id]));
    ($this->open)(null, ['title' => 'WiFi drop', 'priority' => 'critical']);

    $titles = fn (string $query) => $this->actingAs($this->desk)->get("/problems?{$query}")->assertOk()->viewData('page')['props']['problems']['data'];
    $names = fn (string $query) => array_column($titles($query), 'title');
    expect($names('search=PSU'))->toBe(['Printer jam'])
        ->and($names('status=known'))->toBe(['Printer jam'])
        ->and($names('priority=critical'))->toBe(['WiFi drop'])
        ->and($names('owner=me'))->toBe(['Printer jam'])
        ->and($names('sort=priority&direction=desc'))->toBe(['WiFi drop', 'Printer jam'])
        ->and($names('sort=priority&direction=asc'))->toBe(['Printer jam', 'WiFi drop'])
        ->and($names('status=closed'))->toBe([]);
});

it('brings up devices that keep breaking down and critical tickets, until they have a problem', function () {
    $suggestions = fn ($user = null) => $this->actingAs($user ?? $this->desk)->get('/problems')->assertOk()->viewData('page')['props']['suggestions'];

    ($this->repeat)(2);
    expect($suggestions())->toBe([]);
    $asset = Ticket::first()->asset_id;
    Ticket::query()->update(['status' => Ticket::STATUS_CLOSED]);
    $third = openTicket($this->desk, ['asset_id' => $asset]);
    $critical = openTicket($this->desk, ['title' => 'Server down', 'priority' => 'critical'])->refresh();

    $found = $suggestions();
    expect(array_column($found, 'kind'))->toBe(['repeat', 'critical'])->and(array_column($found, 'count'))->toBe([3, 1])
        ->and(array_column(array_column($found, 'ticket'), 'id'))->toBe([$third->id, $critical->id]);

    // The device has a problem running: one of its tickets tied is enough.
    $problem = ($this->open)(null, ['tickets' => [$third->refresh()->ulid]]);
    expect(array_column($suggestions(), 'kind'))->toBe(['critical']);
    // That one was cancelled: brought up again.
    $problem->update(['status' => 'cancelled']);
    expect($suggestions())->toHaveCount(2);
    // Closed: its two other tickets alone are not enough to start over.
    $problem->update(['status' => 'closed']);
    expect(array_column($suggestions(), 'kind'))->toBe(['critical']);

    expect($suggestions(userWithRole('admin_company', [], createTenant('other'))))->toBe([]);
});

it('lets technicians see every problem but change only their own, and customers none', function () {
    $tech = userWithRole('technician');
    $problem = ($this->open)();
    $this->actingAs($tech)->get("/problems/{$problem->ulid}")->assertOk();
    $this->post("/problems/{$problem->ulid}/comments", ['body' => 'เจอที่หน้างาน'])->assertSessionHasNoErrors();
    ($this->move)($problem, 'investigate', [], $tech)->assertForbidden();
    ($this->move)(($this->open)($tech), 'investigate', [], $tech)->assertSessionHasNoErrors();

    $ticket = ($this->repeat)(1)->first();
    $customer = userWithRole('customer_it', ['customer_id' => createCustomer()->id]);
    grantTo('customer_it', ['problems.view']);
    $this->actingAs($customer)->get('/problems')->assertForbidden();
    $this->get("/problems/{$problem->ulid}")->assertForbidden();
    $ticket->update(['customer_id' => $customer->customer_id]);
    $this->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page->where('problems', null));
});

it('keeps the problems and tickets of another company out', function () {
    $problem = ($this->open)();
    $ticket = ($this->repeat)(1)->first();
    $other = createTenant('other');
    $stranger = userWithRole('admin_company', [], $other);

    $this->actingAs($stranger)->get("/problems/{$problem->ulid}")->assertNotFound();
    $this->put("/problems/{$problem->ulid}", ['title' => 'x', 'description' => 'x', 'priority' => 'low'])->assertNotFound();
    $this->post("/problems/{$problem->ulid}/move", ['action' => 'investigate'])->assertNotFound();
    $this->get('/problems?status=all')->assertInertia(fn (Assert $page) => $page->where('problems.total', 0));
    // Nor can a ticket of ours be tied to theirs, or our people own it.
    $data = ['title' => 'x', 'description' => 'x', 'priority' => 'low'];
    $this->post('/problems', $data + ['tickets' => [$ticket->ulid]])->assertSessionHasErrors('tickets');
    $this->post('/problems', $data + ['owner_id' => $this->desk->id])->assertSessionHasErrors('owner_id');
    expect(asTenant($other, fn () => Problem::count()))->toBe(0);
});
