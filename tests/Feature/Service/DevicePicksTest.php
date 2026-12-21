<?php

use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->helpdesk = userWithRole('helpdesk');
});

it('offers the common device kinds and brands on a new ticket when the company has typed none yet', function () {
    $this->actingAs($this->helpdesk)->get('/tickets/create')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Service/Tickets/Create')
            ->where('devicePicks.names', __('service.device_picks.names'))
            ->where('devicePicks.brands', __('service.device_picks.brands'))
            ->where('devicePicks.models', []));
});

it('puts the company\'s most used names and brands first, without repeating a common one', function () {
    foreach ([['Printer สี', 'Pantum'], ['Printer สี', 'Pantum'], ['printer', 'hp'], ['เครื่องชั่ง', '-']] as [$name, $brand]) {
        openTicket($this->helpdesk, ['device_name' => $name, 'device_brand' => $brand, 'device_model' => 'M1']);
    }

    $picks = $this->actingAs($this->helpdesk)->get('/tickets/create')->inertiaProps('devicePicks');

    expect(array_slice($picks['names'], 0, 3))->toBe(['Printer สี', 'printer', 'เครื่องชั่ง'])
        ->and($picks['names'])->not->toContain('Printer')->toHaveCount(12)
        ->and(array_slice($picks['brands'], 0, 2))->toBe(['Pantum', 'hp'])
        // "-" (not known) is a button of its own on the form, never a brand to offer.
        ->and($picks['brands'])->not->toContain('HP')->not->toContain('-');
});

it('offers models by brand, most used first, without "-"', function () {
    foreach ([['HP', 'M404'], ['HP', 'M404'], ['HP', 'M15w'], ['Dell', 'OptiPlex'], ['HP', '-']] as [$brand, $model]) {
        openTicket($this->helpdesk, ['device_name' => 'PC', 'device_brand' => $brand, 'device_model' => $model]);
    }

    expect($this->actingAs($this->helpdesk)->get('/tickets/create')->inertiaProps('devicePicks.models'))->toBe([
        ['brand' => 'HP', 'model' => 'M404'],
        ['brand' => 'HP', 'model' => 'M15w'],
        ['brand' => 'Dell', 'model' => 'OptiPlex'],
    ]);
});

it('takes "-" as a serial not known when correcting the device', function () {
    $ticket = openTicket($this->helpdesk, ['device_name' => 'เครื่องชั่ง', 'device_brand' => 'A', 'device_model' => 'B', 'device_serial' => 'SN1']);

    $this->actingAs($this->helpdesk)->get("/tickets/{$ticket->ulid}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('devicePicks.names.0', 'เครื่องชั่ง'));

    $this->actingAs($this->helpdesk)->put("/tickets/{$ticket->ulid}", [
        'title' => $ticket->title, 'source' => 'phone', 'contact_name' => 'X',
        'device_name' => 'เครื่องชั่ง', 'device_brand' => 'A', 'device_model' => 'B', 'device_serial' => '-',
    ])->assertSessionHasNoErrors();

    expect($ticket->fresh()->only(['device_serial', 'device_serial_unknown']))->toBe(['device_serial' => null, 'device_serial_unknown' => true]);
});

it('never offers another company\'s device names, brands or models', function () {
    asTenant(createTenant('other'), fn () => openTicket(userWithRole('helpdesk'), [
        'device_name' => 'เครื่องลับ', 'device_brand' => 'ยี่ห้อลับ', 'device_model' => 'รุ่นลับ',
    ]));

    $picks = $this->actingAs($this->helpdesk)->get('/tickets/create')->inertiaProps('devicePicks');

    expect($picks['names'])->not->toContain('เครื่องลับ')
        ->and($picks['brands'])->not->toContain('ยี่ห้อลับ')
        ->and($picks['models'])->toBe([]);
});
