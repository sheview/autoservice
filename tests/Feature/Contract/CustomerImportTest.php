<?php

use App\Modules\Contract\Models\Customer;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->admin = userWithRole('admin_company');
});

const CUSTOMER_HEADINGS = ['รหัสลูกค้า', 'ชื่อลูกค้า', 'ชื่อย่อ', 'เลขประจำตัวผู้เสียภาษี', 'ผู้ติดต่อ', 'เบอร์โทรศัพท์', 'อีเมล'];

it('imports new customers, updates existing codes and reports bad rows by row number', function () {
    $existing = createCustomer(['code' => 'ACME', 'name' => 'Acme', 'address' => 'keep me', 'phone' => '021111111']);

    $this->actingAs($this->admin)->post('/customers/import', ['file' => xlsxUpload([
        CUSTOMER_HEADINGS,
        ['acme', 'Acme ใหม่', 'แอคมี', 105500012345, 'คุณเอ', '022222222', 'a@acme.test'],
        ['BETA', 'Beta', null, null, null, null, null],
        [null, 'ไม่มีรหัส', null, null, null, null, null],
        ['BAD CODE', null, null, null, null, null, 'not-an-email'],
        [null, null, null, null, null, null, null],
    ])])->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contract/Customers/Import')
        ->where('result.ok', true)
        ->where('result.total', 4)
        ->where('result.created', 2)
        ->where('result.updated', 1)
        ->where('result.failed', 1)
        ->where('result.errors.0.row', 5)
        ->where('result.errors.0.messages', fn ($messages) => count($messages) === 3));

    // updated in place: the code keeps its spelling, numbers become text, columns not in the file are kept
    expect($existing->fresh()->only(['code', 'name', 'short_name', 'tax_id', 'contact_name', 'phone', 'email', 'address']))->toBe([
        'code' => 'ACME', 'name' => 'Acme ใหม่', 'short_name' => 'แอคมี', 'tax_id' => '105500012345',
        'contact_name' => 'คุณเอ', 'phone' => '022222222', 'email' => 'a@acme.test', 'address' => 'keep me',
    ])
        ->and(Customer::where('name', 'ไม่มีรหัส')->value('code'))->toBe('CUST001')
        ->and(Customer::count())->toBe(3);
});

it('imports back what it exports and gives a template', function () {
    createCustomer(['code' => 'ACME', 'name' => 'Acme', 'contact_name' => 'คุณเอ']);

    $exported = $this->actingAs($this->admin)->get('/customers/export')->getFile()->getPathname();
    $rows = Excel::toCollection(null, $exported)->first()->toArray();
    $rows[1][1] = 'Acme แก้ไข';

    $this->actingAs($this->admin)->post('/customers/import', ['file' => xlsxUpload($rows)])
        ->assertInertia(fn (Assert $page) => $page->where('result.updated', 1)->where('result.failed', 0));
    expect(Customer::first()->only(['name', 'contact_name']))->toBe(['name' => 'Acme แก้ไข', 'contact_name' => 'คุณเอ']);

    $template = $this->actingAs($this->admin)->get('/customers/import/template')->assertOk()->getFile()->getPathname();
    expect(Excel::toCollection(null, $template)->first()->toArray()[0])->toContain('รหัสลูกค้า', 'ชื่อลูกค้า', 'หมายเหตุ');
});

it('rejects a file without the name heading and a deleted code', function () {
    createCustomer(['code' => 'GONE', 'name' => 'Gone'])->delete();

    $this->actingAs($this->admin)->post('/customers/import', ['file' => xlsxUpload([['foo', 'bar'], ['1', '2']])])
        ->assertInertia(fn (Assert $page) => $page->where('result.ok', false));

    $this->actingAs($this->admin)->post('/customers/import', ['file' => xlsxUpload([CUSTOMER_HEADINGS, ['gone', 'Again', null, null, null, null, null]])])
        ->assertInertia(fn (Assert $page) => $page->where('result.failed', 1)
            ->where('result.errors.0.messages.0', 'รหัสลูกค้า "gone" เป็นของลูกค้าที่ถูกลบไปแล้ว ใช้ซ้ำไม่ได้'));
});

it('requires customers.create or customers.update', function () {
    $user = userWithRole('user');

    $this->actingAs($user)->get('/customers/import')->assertForbidden();
    $this->actingAs($user)->post('/customers/import', ['file' => xlsxUpload([CUSTOMER_HEADINGS])])->assertForbidden();
    $this->actingAs($user)->get('/customers/import/template')->assertForbidden();
    $this->actingAs($this->admin)->get('/customers')->assertInertia(fn (Assert $page) => $page->where('can.import', true));
});

it('imports only into the own tenant', function () {
    $other = createTenant('other');
    asTenant($other, fn () => createCustomer(['code' => 'THEM', 'name' => 'Theirs']));

    $this->actingAs($this->admin)->post('/customers/import', ['file' => xlsxUpload([
        CUSTOMER_HEADINGS, ['THEM', 'Mine', null, null, null, null, null],
    ])])->assertInertia(fn (Assert $page) => $page->where('result.created', 1)->where('result.updated', 0));

    expect(Customer::pluck('name')->all())->toBe(['Mine']);
    asTenant($other, fn () => expect(Customer::pluck('name')->all())->toBe(['Theirs']));
});
