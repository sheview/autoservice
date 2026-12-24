<?php

use App\Modules\Platform\Support\Modules;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Models\Ticket;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/*
 * The problem form filled in from its tickets: counted here for everyone, and by AI where it is
 * switched on. Neither saves anything.
 */

beforeEach(function () {
    config(['services.openai.key' => 'test-key']);
    Http::preventStrayRequests();
    $this->desk = userWithRole('helpdesk');
    $this->tech = userWithRole('technician');
    $asset = createAsset(createAssetCategory(), ['name' => 'Switch 3F', 'serial_number' => 'SECRET-SN']);
    // Three jobs of one switch, ten days apart; the cause noted twice is the likely one.
    $this->tickets = collect([['2026-12-01', 'พัดลมเสีย'], ['2026-12-11', 'PSU เสื่อม'], ['2026-12-21', 'PSU เสื่อม']])->map(function (array $job) use ($asset) {
        $this->travelTo("{$job[0]} 09:00");
        $ticket = openTicket($this->desk, ['asset_id' => $asset->id, 'title' => 'Switch ดับ', 'description' => 'โทร 081-234-5678 หรือ a@b.co IP 10.0.0.5']);
        $ticket->update(['cause' => $job[1], 'status' => Ticket::STATUS_CLOSED, 'assignee_id' => $this->tech->id]);
        $ticket->events()->create(['type' => 'status', 'from_status' => 'in_progress', 'to_status' => 'resolved', 'body' => "แก้วันที่ {$job[0]}"]);

        return $ticket->refresh();
    });
    $this->ulids = $this->tickets->pluck('ulid')->all();
});

it('fills in the form from the tickets', function () {
    $this->actingAs($this->desk)->get("/problems/create?ticket={$this->ulids[2]}")->assertInertia(fn (Assert $page) => $page
        ->has('presetTickets', 3)
        ->where('summary.title', 'Switch ดับ เกิดซ้ำ 3 ครั้ง')
        ->where('summary.root_cause', 'PSU เสื่อม')
        ->where('summary.workaround', 'แก้วันที่ 2026-12-21')
        // Three times: at least high. Whoever worked on it last looks into it.
        ->where('summary.priority', 'high')
        ->where('summary.owner_id', $this->tech->id)
        ->where('summary.description', fn (string $text) => str_contains($text, 'มีใบงาน 3 ใบ ตั้งแต่ 01/12/2026 ถึง 21/12/2026')
            && str_contains($text, 'เกิดเฉลี่ยทุก 10 วัน') && str_contains($text, 'PSU เสื่อม (2 ครั้ง), พัดลมเสีย')));

    $this->postJson('/problems/summary', ['tickets' => [$this->ulids[0]]])->assertOk()
        ->assertJsonPath('title', 'Switch ดับ')->assertJsonPath('root_cause', 'พัดลมเสีย');
    $this->post('/problems', ['title' => 'x', 'description' => 'x', 'priority' => 'high', 'tickets' => $this->ulids,
        'root_cause' => 'PSU เสื่อม', 'workaround' => 'รีบูต', 'analysis_method' => 'five_whys', 'five_whys' => ['ไฟไม่เข้า', '']])->assertSessionHasNoErrors();
    expect(Problem::sole()->only(['status', 'root_cause', 'workaround', 'five_whys', 'known_error_at']))
        ->toBe(['status' => 'open', 'root_cause' => 'PSU เสื่อม', 'workaround' => 'รีบูต', 'five_whys' => ['ไฟไม่เข้า'], 'known_error_at' => null]);
});

it('has the AI look for the cause, without contacts, saving nothing', function () {
    Feature::for($this->tenant)->activate(Modules::feature('ai'));
    Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
        'text' => json_encode(['title' => 'Switch ดับซ้ำ', 'description' => ' ', 'root_cause' => 'PSU', 'workaround' => null, 'five_whys' => ['ไฟไม่เข้า', '', 'PSU เสื่อม']])]]]]])]);

    $this->actingAs($this->desk)->postJson('/problems/ai-analysis', ['tickets' => $this->ulids])->assertOk()
        ->assertExactJson(['title' => 'Switch ดับซ้ำ', 'description' => null, 'root_cause' => 'PSU', 'workaround' => null,
            'analysis_method' => 'five_whys', 'five_whys' => ['ไฟไม่เข้า', 'PSU เสื่อม']]);
    Http::assertSent(function ($request) {
        $sent = $request['input'][0]['content'][0]['text'];

        return str_contains($sent, 'PSU เสื่อม') && ! str_contains($sent, '081-234') && ! str_contains($sent, 'a@b.co')
            && ! str_contains($sent, '10.0.0.5') && ! str_contains($sent, 'SECRET-SN') && $request['store'] === false;
    });
    expect(Problem::count())->toBe(0);
});

it('sends nothing when AI is off, and nothing of another company', function () {
    Http::fake();
    Feature::for($this->tenant)->deactivate(Modules::feature('ai'));
    $this->actingAs($this->desk)->get('/problems/create')->assertInertia(fn (Assert $page) => $page->where('can.ai', false)->where('summary', null));
    $this->postJson('/problems/ai-analysis', ['tickets' => $this->ulids])->assertNotFound();

    $other = createTenant('other');
    Feature::for($other)->activate(Modules::feature('ai'));
    $this->actingAs(userWithRole('admin_company', [], $other));
    $this->postJson('/problems/ai-analysis', ['tickets' => $this->ulids])->assertJsonValidationErrors('tickets');
    $this->postJson('/problems/summary', ['tickets' => $this->ulids])->assertOk()->assertExactJson([]);
    Http::assertNothingSent();

    $this->actingAs(userWithRole('customer_it', ['customer_id' => createCustomer()->id]))
        ->postJson('/problems/summary', ['tickets' => $this->ulids])->assertForbidden();
});
