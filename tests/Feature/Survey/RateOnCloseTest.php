<?php

use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Actions\MoveTicket;
use App\Modules\Service\Models\Ticket;
use App\Modules\Survey\Models\TicketSurvey;
use App\Modules\Survey\Notifications\SurveyInvitation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

beforeEach(function () {
    Notification::fake();
    Storage::fake('public');

    $this->admin = userWithRole('admin_company');
    $this->helpdesk = userWithRole('helpdesk');
    $this->tech = userWithRole('technician', ['name' => 'Tech One']);
    $this->acme = createCustomer(['code' => 'ACME', 'name' => 'Acme']);
    $this->client = userWithRole('customer_it', ['name' => 'Acme IT', 'customer_id' => $this->acme->id]);

    // A ticket of Acme left "resolved" (waiting for the customer to close it) from before closing
    // became one step: still closed with "approve".
    $this->resolved = function (): Ticket {
        $ticket = openTicket($this->client, ['title' => 'Printer jam', 'customer_id' => $this->acme->id]);
        app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);
        app(MoveTicket::class)->handle($ticket, 'start', $this->tech);
        $ticket->forceFill(['status' => Ticket::STATUS_RESOLVED, 'resolved_at' => now()])->save();

        return $ticket;
    };

    $this->signature = 'data:image/png;base64,'.base64_encode(UploadedFile::fake()->image('s.png', 10, 10)->getContent());
});

it('asks the customer closing the job for a score, and saves it with the close', function () {
    $ticket = ($this->resolved)();
    $url = "/tickets/{$ticket->ulid}";

    $this->actingAs($this->client)->get($url)->assertInertia(fn (Assert $page) => $page->where('can.rateOnClose', true));

    // no score, or out of range: not closed
    $this->actingAs($this->client)->post("{$url}/move", ['action' => 'approve'])->assertSessionHasErrors('score');
    $this->actingAs($this->client)->post("{$url}/move", ['action' => 'approve', 'score' => 6])->assertSessionHasErrors('score');
    // 1-2 stars need to say what was wrong
    $this->actingAs($this->client)->post("{$url}/move", ['action' => 'approve', 'score' => 2])->assertSessionHasErrors('rating_comment');
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_RESOLVED)->and(TicketSurvey::count())->toBe(0);

    $this->actingAs($this->client)->post("{$url}/move", ['action' => 'approve', 'score' => 2, 'rating_comment' => ' มาช้า '])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and(TicketSurvey::sole()->only(['ticket_id', 'score', 'comment', 'answered_by', 'answered_name', 'on_paper']))->toBe([
            'ticket_id' => $ticket->id, 'score' => 2, 'comment' => 'มาช้า', 'answered_by' => $this->client->id, 'answered_name' => 'Acme IT', 'on_paper' => false,
        ]);
    Notification::assertSentTimes(SurveyInvitation::class, 0);
});

it('lets staff close for the customer without a score: the survey waits for the customer', function () {
    $ticket = ($this->resolved)();

    $this->actingAs($this->admin)->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page->where('can.rateOnClose', false));
    // a score sent along by staff is not taken: they would be scoring themselves
    $this->actingAs($this->admin)->post("/tickets/{$ticket->ulid}/move", ['action' => 'approve', 'score' => 5])->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and(TicketSurvey::sole()->answered_at)->toBeNull();
    Notification::assertSentTo($this->client, SurveyInvitation::class);
});

it('does not ask for a score while the survey module is off', function () {
    Feature::for($this->tenant)->deactivate(Modules::feature('survey'));
    $ticket = ($this->resolved)();

    $this->actingAs($this->client)->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page->where('can.rateOnClose', false));
    $this->actingAs($this->client)->post("/tickets/{$ticket->ulid}/move", ['action' => 'approve'])->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED)->and(TicketSurvey::count())->toBe(0);
});

it('takes the customer\'s score on the technician\'s phone when they sign the job off', function () {
    $ticket = openTicket($this->helpdesk, ['customer_id' => $this->acme->id], warrantyChecked: false, reportFilled: false);
    app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);
    $close = fn (array $data) => $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/close", $data + [
        'symptoms' => ['ร้อนผิดปกติ'], 'solutions' => ['เปลี่ยนอะไหล่'], 'warranty_status' => 'out_of_warranty',
        'signer_name' => 'Khun A', 'tech_signature' => $this->signature, 'signature' => $this->signature,
    ]);

    $this->actingAs($this->tech)->get("/tickets/{$ticket->ulid}/close")->assertInertia(fn (Assert $page) => $page->where('asksRating', true));

    // signed on the screen: the score is required, and a reason for 1-2 stars
    $close([])->assertSessionHasErrors('score');
    $close(['score' => 1])->assertSessionHasErrors('rating_comment');
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    $close(['score' => 5, 'rating_comment' => 'ดีมาก'])->assertSessionHasNoErrors();

    // closed, keyed by the technician, rated by the customer who signed
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and(TicketSurvey::sole()->only(['ticket_id', 'score', 'comment', 'answered_by', 'answered_name', 'on_paper', 'assignee_id']))->toBe([
            'ticket_id' => $ticket->id, 'score' => 5, 'comment' => 'ดีมาก', 'answered_by' => $this->tech->id,
            'answered_name' => 'Khun A', 'on_paper' => false, 'assignee_id' => $this->tech->id,
        ]);

    // already answered: nobody is asked again
    Notification::assertSentTimes(SurveyInvitation::class, 0);
});

it('takes a score ticked on the paper sheet if given, and none when the customer did not sign', function () {
    $open = function () {
        $ticket = openTicket($this->helpdesk, ['customer_id' => $this->acme->id], warrantyChecked: false, reportFilled: false);
        app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);

        return $ticket;
    };
    $base = ['warranty_status' => 'out_of_warranty'];

    $paper = $open();
    $this->actingAs($this->tech)->post("/tickets/{$paper->ulid}/close", $base + [
        'signer_name' => 'Khun B', 'signed_sheet' => UploadedFile::fake()->image('sheet.jpg'), 'score' => 4,
    ])->assertSessionHasNoErrors();
    expect(TicketSurvey::where('ticket_id', $paper->id)->sole()->only(['score', 'answered_name', 'on_paper']))
        ->toBe(['score' => 4, 'answered_name' => 'Khun B', 'on_paper' => true]);

    $paperNoScore = $open();
    $this->actingAs($this->tech)->post("/tickets/{$paperNoScore->ulid}/close", $base + [
        'signer_name' => 'Khun B', 'signed_sheet' => UploadedFile::fake()->image('sheet.jpg'),
    ])->assertSessionHasNoErrors();

    $unsigned = $open();
    $this->actingAs($this->tech)->post("/tickets/{$unsigned->ulid}/close", $base + [
        'solutions' => ['เปลี่ยนอะไหล่'], 'unsigned' => true, 'tech_signature' => $this->signature, 'score' => 5,
    ])->assertSessionHasNoErrors();

    // closed; with no score the survey waits for the customer
    expect($paperNoScore->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and($unsigned->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and(TicketSurvey::whereIn('ticket_id', [$paperNoScore->id, $unsigned->id])->whereNotNull('answered_at')->count())->toBe(0);
});

it('clears the sign-off score when the customer sends back a ticket left waiting from before', function () {
    $ticket = openTicket($this->client, ['customer_id' => $this->acme->id], warrantyChecked: false, reportFilled: false);
    app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->helpdesk);
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/close", [
        'solutions' => ['เปลี่ยนอะไหล่'], 'warranty_status' => 'out_of_warranty',
        'signer_name' => 'Khun A', 'tech_signature' => $this->signature, 'signature' => $this->signature, 'score' => 5,
    ])->assertSessionHasNoErrors();
    $ticket->refresh()->forceFill(['status' => Ticket::STATUS_RESOLVED, 'closed_at' => null])->save();

    $this->actingAs($this->client)->post("/tickets/{$ticket->ulid}/move", ['action' => 'reject', 'comment' => 'ยังเสียอยู่'])
        ->assertSessionHasNoErrors();

    $survey = TicketSurvey::sole();
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_IN_PROGRESS)
        ->and($survey->only(['score', 'comment', 'answered_by', 'answered_name']))->toBe(['score' => null, 'comment' => null, 'answered_by' => null, 'answered_name' => null])
        ->and($survey->answered_at)->toBeNull();

    // fixed again: closed, the same survey waits for the customer
    app(MoveTicket::class)->handle($ticket->fresh(), 'resolve', $this->tech);
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_CLOSED)
        ->and(TicketSurvey::sole()->answered_at)->toBeNull();
});

it('keeps scores to the company: a job of another company cannot be closed and scored', function () {
    $theirs = asTenant(createTenant('other'), function () {
        $helpdesk = userWithRole('helpdesk');
        $tech = userWithRole('technician');
        $ticket = openTicket($helpdesk, ['customer_id' => createCustomer(['code' => 'THEIRS'])->id]);
        app(AssignTicket::class)->handle($ticket, $tech->id, $helpdesk);
        app(MoveTicket::class)->handle($ticket, 'start', $tech);
        $ticket->forceFill(['status' => Ticket::STATUS_RESOLVED, 'resolved_at' => now()])->save();

        return $ticket;
    });

    $this->actingAs($this->client)->post("/tickets/{$theirs->ulid}/move", ['action' => 'approve', 'score' => 1, 'rating_comment' => 'x'])
        ->assertNotFound();
    $this->actingAs($this->admin)->post("/tickets/{$theirs->ulid}/move", ['action' => 'approve'])->assertNotFound();

    expect(Ticket::withoutGlobalScopes()->find($theirs->id)->status)->toBe(Ticket::STATUS_RESOLVED)
        ->and(TicketSurvey::withoutGlobalScopes()->count())->toBe(0);
});
