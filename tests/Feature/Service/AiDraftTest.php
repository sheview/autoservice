<?php

use App\Modules\Maintenance\Models\PmChecklist;
use App\Modules\Maintenance\Support\ChecklistItems;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\Ticket;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Activitylog\Models\Activity;

/*
 * AI drafts of a ticket and of a PM template: only for the companies switched on, from the user's own
 * company, and never saved by themselves.
 */

beforeEach(function () {
    config(['services.openai.key' => 'test-key']);
    Http::preventStrayRequests();
    Feature::for($this->tenant)->activate(Modules::feature('ai'));
    $this->desk = userWithRole('helpdesk');
    $this->answer = function (array $json, string $status = 'completed') {
        Http::fake(['api.openai.com/*' => Http::response(['status' => $status, 'model' => 'm', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            'output' => [['type' => 'reasoning'], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($json)]]]]])]);
    };
    $this->said = fn (array $data) => [...array_fill_keys(['customer', 'title', 'description', 'contact_name', 'contact_phone', 'device_name', 'device_brand',
        'device_model', 'device_serial', 'asset_code', 'device_location', 'device_ip', 'assignee', 'source'], null), ...$data];
});

it('drafts a ticket and looks up its customer, device and technician here, saving nothing', function () {
    $customer = createCustomer(['name' => 'บริษัท เอบีซีการค้า จำกัด']);
    createCustomer(['name' => 'บริษัท อื่น จำกัด']);
    $asset = createAsset(createAssetCategory(), ['name' => 'HP LaserJet', 'serial_number' => 'SN-777', 'customer_id' => $customer->id]);
    $tech = userWithRole('technician', ['name' => 'สมชาย ใจดี']);
    ($this->answer)(($this->said)(['customer' => 'เอบีซีการค้า', 'title' => 'กระดาษติด', 'description' => 'กระดาษติดทุกแผ่น', 'contact_name' => 'คุณหนึ่ง',
        'device_serial' => 'sn-777', 'device_ip' => 'not an ip', 'assignee' => 'สมชาย', 'source' => 'phone']));

    $this->actingAs($this->desk)->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์ของเอบีซีการค้ากระดาษติด'])->assertOk()
        ->assertJsonPath('customer.id', $customer->id)
        ->assertJsonPath('asset.id', $asset->id)
        ->assertJsonPath('assignee_id', $tech->id)
        ->assertJsonPath('fields.title', 'กระดาษติด')
        ->assertJsonPath('fields.device_ip', null);

    expect(Ticket::count())->toBe(0);
    // Sent: the text and the standard titles, nothing of the company; not kept there.
    Http::assertSent(fn ($request) => $request['store'] === false && ! str_contains($request->body(), json_encode('สมชาย')) && ! str_contains($request->body(), 'SN-777'));
    expect(Activity::where('event', 'ai_used')->sole()->properties->only(['feature', 'input_tokens'])->all())->toBe(['feature' => 'ticket_draft', 'input_tokens' => 10]);
});

it('offers instead of picking when the name or the device is not certain', function () {
    $a = createCustomer(['name' => 'บริษัท สยามพาณิชย์ สาขา 1 จำกัด']);
    createCustomer(['name' => 'บริษัท สยามพาณิชย์ สาขา 2 จำกัด']);
    ($this->answer)(($this->said)(['customer' => 'สยามพาณิชย์', 'device_name' => 'Printer']));
    $this->actingAs($this->desk)->postJson('/tickets/ai-draft', ['text' => 'สยามพาณิชย์แจ้งเครื่องเสีย'])->assertOk()
        ->assertJsonPath('customer', null)->assertJsonCount(2, 'customers')->assertJsonPath('asset', null);

    $one = createCustomer(['name' => 'โรงพยาบาลตัวอย่าง']);
    createAsset(createAssetCategory(), ['name' => 'Printer A', 'customer_id' => $one->id]);
    createAsset(createAssetCategory(), ['name' => 'Printer of another', 'customer_id' => $a->id]);
    Http::swap(new Factory);
    ($this->answer)(($this->said)(['customer' => 'โรงพยาบาลตัวอย่าง', 'device_name' => 'Printer']));
    $this->postJson('/tickets/ai-draft', ['text' => 'โรงพยาบาลตัวอย่างแจ้งเครื่องเสีย'])->assertOk()
        ->assertJsonPath('asset', null)->assertJsonCount(1, 'assets')->assertJsonPath('assets.0.name', 'Printer A');
});

it('never finds the customers or devices of another company', function () {
    $other = createTenant('other');
    asTenant($other, function () {
        $theirs = createCustomer(['name' => 'ลูกค้าลับเฉพาะ']);
        createAsset(createAssetCategory(), ['serial_number' => 'SECRET-1', 'customer_id' => $theirs->id]);
    });
    ($this->answer)(($this->said)(['customer' => 'ลูกค้าลับเฉพาะ', 'device_serial' => 'SECRET-1']));

    $this->actingAs($this->desk)->postJson('/tickets/ai-draft', ['text' => 'ลูกค้าลับเฉพาะแจ้งเสีย'])->assertOk()
        ->assertJsonPath('customer', null)->assertJsonPath('customers', [])->assertJsonPath('asset', null)->assertJsonPath('assets', []);
});

it('drafts the fields of a PM template that can be saved as they are', function () {
    $item = fn (array $data) => ['section' => null, 'label' => 'x', 'type' => 'pass_fail', 'required' => false, 'unit' => null, 'min' => null, 'max' => null,
        'options' => [], 'rows' => [], 'columns' => [], 'source' => null, ...$data];
    ($this->answer)(['name' => 'PM UPS', 'service_line' => 'datacenter', 'items' => [
        $item(['label' => 'Serial', 'type' => 'readonly_from_asset', 'source' => 'serial_number']),
        $item(['label' => 'แรงดันออก', 'type' => 'number', 'unit' => 'V', 'min' => 210, 'max' => 240, 'required' => true]),
        $item(['label' => 'แบตเตอรี่', 'type' => 'measure_table', 'rows' => ['ก้อน 1', 'ก้อน 2'], 'columns' => ['V']]),
        $item(['label' => 'ตัวเลือกว่าง', 'type' => 'select']), // cannot be saved: left out
        $item(['label' => ' ']),
    ]]);
    $admin = userWithRole('admin_company');
    $draft = $this->actingAs($admin)->postJson('/pm-checklists/ai-draft', ['text' => 'PM ของ UPS 10 kVA'])->assertOk()->json();

    expect($draft['items'])->toHaveCount(3)->and(ChecklistItems::schemaErrors($draft['items']))->toBe([])->and(PmChecklist::where('name', 'PM UPS')->exists())->toBeFalse();
    $this->post('/pm-checklists', ['code' => 'UPS-AI', 'layout' => 'per_asset', ...$draft])->assertSessionHasNoErrors();
    expect(PmChecklist::where('code', 'UPS-AI')->sole()->items[1])->toMatchArray(['label' => 'แรงดันออก', 'min' => 210, 'max' => 240]);
});

it('is only for companies switched on, a key set, and staff who may open tickets', function () {
    Http::fake();
    $ask = fn ($user) => $this->actingAs($user)->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์เสีย']);
    $offered = fn (bool $is) => $this->actingAs($this->desk)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('can.aiDraft', $is));
    $offered(true);
    $ask(userWithRole('customer_it', ['customer_id' => createCustomer()->id]))->assertForbidden();
    $this->actingAs(userWithRole('technician'))->postJson('/pm-checklists/ai-draft', ['text' => 'PM ของ UPS'])->assertForbidden();

    config(['services.openai.key' => '']);
    $offered(false);
    $ask($this->desk)->assertForbidden();

    config(['services.openai.key' => 'test-key']);
    Feature::for($this->tenant)->deactivate(Modules::feature('ai'));
    $offered(false);
    $ask($this->desk)->assertNotFound();
    Http::assertNothingSent();
});

it('reads pictures, with or without words, and refuses other files', function () {
    ($this->answer)(($this->said)(['title' => 'จอฟ้า']));
    $post = fn (array $data) => $this->actingAs($this->desk)->post('/tickets/ai-draft', $data, ['Accept' => 'application/json']);
    $post(['text' => '', 'images' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.jpg')]])->assertOk()->assertJsonPath('fields.title', 'จอฟ้า');
    Http::assertSent(function ($request) {
        $content = collect($request['input'][0]['content']);

        return $content->pluck('type')->all() === ['input_text', 'input_image', 'input_image']
            && str_starts_with($content[1]['image_url'], 'data:image/png;base64,') && str_starts_with($content[2]['image_url'], 'data:image/jpeg;base64,');
    });
    expect(Activity::where('event', 'ai_used')->sole()->properties['images'])->toBe(2);

    $post(['text' => ''])->assertJsonValidationErrors('text');
    $post(['images' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]])->assertJsonValidationErrors('images.0');
    $post(['images' => [UploadedFile::fake()->image('big.jpg')->size(3000)]])->assertJsonValidationErrors('images.0');
    $post(['images' => array_fill(0, 5, UploadedFile::fake()->image('a.png'))])->assertJsonValidationErrors('images');
    Http::assertSentCount(1);
});

it('is on for every company, a new one too', function () {
    expect(app(Modules::class)->enabled('ai', createTenant('brand-new')))->toBeTrue();
});

it('says so when the AI gives no answer', function () {
    ($this->answer)([], 'incomplete');
    $this->actingAs($this->desk)->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์เสีย'])->assertStatus(503)->assertJsonPath('message', __('ui.ai.unavailable'));
    Http::swap(new Factory);
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'secret detail']], 401)]);
    $this->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์เสีย'])->assertStatus(503)->assertDontSee('secret detail');
});

it('limits how often one person asks', function () {
    ($this->answer)(($this->said)([]));
    foreach (range(1, 10) as $i) {
        $this->actingAs($this->desk)->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์เสีย'])->assertOk();
    }
    $this->postJson('/tickets/ai-draft', ['text' => 'เครื่องพิมพ์เสีย'])->assertTooManyRequests();
});
