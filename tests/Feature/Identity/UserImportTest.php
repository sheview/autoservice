<?php

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Department;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const USER_HEADINGS = ['ชื่อ-นามสกุล', 'อีเมล', 'รหัสผ่าน', 'บทบาท', 'สาขา', 'ลูกค้า', 'รหัสพนักงาน', 'ตำแหน่ง', 'เบอร์โทรศัพท์'];

/**
 * An uploaded .xlsx file of accounts (first row = headings).
 */
function userSheetUpload(array $rows): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1', true);
    $path = tempnam(sys_get_temp_dir(), 'users').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'users.xlsx', null, null, true);
}

beforeEach(function () {
    $this->admin = userWithRole('admin_company');
    $this->branch = Branch::create(['code' => 'BKK', 'name' => 'สำนักงานใหญ่']);
});

it('creates staff and customer accounts and reports skipped and bad rows by row number', function () {
    $customer = createCustomer(['code' => 'CUST001', 'name' => 'ลูกค้า A']);
    userWithRole('helpdesk', ['email' => 'old@example.com']);

    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload([
        USER_HEADINGS,
        ['สมชาย ใจดี', 'Somchai@Example.com', 'Secret-123', 'เจ้าหน้าที่ Helpdesk', 'BKK', null, 'E001', 'Helpdesk', '0812345678'],
        ['ลูกค้า หนึ่ง', 'it@customer.test', 'Secret-123', 'customer_it', null, 'CUST001', null, null, null],
        ['บัญชีเดิม', 'old@example.com', 'Secret-123', 'helpdesk', null, null, null, null, null],
        ['รหัสง่าย', 'weak@example.com', 'password', 'helpdesk', null, null, null, null, null],
        ['ไม่มีบทบาท', 'norole@example.com', 'Secret-123', 'ผู้วิเศษ', 'XYZ', null, null, null, null],
        ['ลูกค้าผิดบทบาท', 'mixed@example.com', 'Secret-123', 'helpdesk', null, 'CUST001', null, null, null],
        [null, null, null, null, null, null, null, null, null],
    ])])->assertRedirect('/users/import');

    $somchai = User::where('email', 'somchai@example.com')->sole();
    expect($somchai->only(['name', 'branch_id', 'employee_code', 'phone', 'is_active']))
        ->toBe(['name' => 'สมชาย ใจดี', 'branch_id' => $this->branch->id, 'employee_code' => 'E001', 'phone' => '0812345678', 'is_active' => true])
        ->and($somchai->hasRole('helpdesk'))->toBeTrue()
        ->and(Hash::check('Secret-123', $somchai->password))->toBeTrue();

    $account = User::where('email', 'it@customer.test')->sole();
    expect($account->customer_id)->toBe($customer->id)
        ->and($account->hasRole('customer_it'))->toBeTrue();

    expect(User::whereIn('email', ['weak@example.com', 'norole@example.com', 'mixed@example.com'])->exists())->toBeFalse();

    $this->actingAs($this->admin)->get('/users/import')
        ->assertInertia(fn (Assert $page) => $page->component('Identity/Users/Import')
            ->where('result.total', 6)
            ->where('result.created', 2)
            ->where('result.skipped', 1)
            ->where('result.failed', 3)
            ->where('result.errors.0', ['row' => 4, 'messages' => ['ข้าม: มีบัญชีอีเมล old@example.com อยู่แล้ว']])
            ->where('result.errors.1.row', 5)
            ->where('result.errors.1.messages', fn ($messages) => collect($messages)->contains(fn ($m) => str_contains($m, 'ตัวพิมพ์ใหญ่')))
            ->where('result.errors.2.messages', ['ไม่พบบทบาท "ผู้วิเศษ"', 'ไม่พบสาขา "XYZ"'])
            ->where('result.errors.3.messages', ['บัญชีที่ผูกกับลูกค้าต้องใช้บทบาทบัญชีลูกค้าเท่านั้น']));

    // The result is shown once.
    $this->actingAs($this->admin)->get('/users/import')->assertInertia(fn (Assert $page) => $page->where('result', null));
});

it('skips accounts already in the file or in another company on a second run', function () {
    $other = createTenant('other');
    userWithRole('helpdesk', ['email' => 'taken@example.com'], $other);
    $rows = [
        USER_HEADINGS,
        ['ใหม่', 'new@example.com', 'Secret-123', 'helpdesk'],
        ['ซ้ำในไฟล์', 'NEW@example.com', 'Secret-123', 'helpdesk'],
        ['บริษัทอื่น', 'taken@example.com', 'Secret-123', 'helpdesk'],
    ];

    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload($rows)]);
    $this->actingAs($this->admin)->get('/users/import')
        ->assertInertia(fn (Assert $page) => $page->where('result.created', 1)->where('result.skipped', 2));

    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload($rows)]);
    $this->actingAs($this->admin)->get('/users/import')
        ->assertInertia(fn (Assert $page) => $page->where('result.created', 0)->where('result.skipped', 3));

    expect(User::where('email', 'new@example.com')->sole()->tenant_id)->toBe($this->admin->tenant_id);
});

it('rejects a file without the required headings', function () {
    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload([['ชื่อ', 'อีเมล'], ['x', 'x@example.com']])]);

    $this->actingAs($this->admin)->get('/users/import')
        ->assertInertia(fn (Assert $page) => $page->where('result.total', 0)->where('result.errors.0.row', null));
    expect(User::where('email', 'x@example.com')->exists())->toBeFalse();
});

it('downloads the template and needs users.manage', function () {
    $this->actingAs($this->admin)->get('/users/import/template')->assertOk()->assertDownload('user-import-template.xlsx');

    $helpdesk = userWithRole('helpdesk');
    $this->actingAs($helpdesk)->get('/users/import')->assertForbidden();
    $this->actingAs($helpdesk)->get('/users/import/template')->assertForbidden();
    $this->actingAs($helpdesk)->post('/users/import', ['file' => userSheetUpload([USER_HEADINGS])])->assertForbidden();
});

it('lets a manager limited to their branch import only into that branch', function () {
    $other = Branch::create(['code' => 'CNX', 'name' => 'เชียงใหม่']);
    grantTo('helpdesk', ['users.view', 'users.manage'], 'branch');
    $manager = userWithRole('helpdesk', ['branch_id' => $this->branch->id]);

    $this->actingAs($manager)->post('/users/import', ['file' => userSheetUpload([
        USER_HEADINGS,
        ['ในสาขา', 'mine@example.com', 'Secret-123', 'helpdesk', 'BKK'],
        ['สาขาอื่น', 'theirs@example.com', 'Secret-123', 'helpdesk', 'CNX'],
    ])]);

    expect(User::where('email', 'mine@example.com')->value('branch_id'))->toBe($this->branch->id)
        ->and(User::where('email', 'theirs@example.com')->exists())->toBeFalse();
});

it('only finds branches, roles and customers of the current company', function () {
    $other = createTenant('other');
    asTenant($other, function () {
        Branch::create(['code' => 'FAR', 'name' => 'ไกล']);
        createCustomer(['code' => 'THEIRS', 'name' => 'ลูกค้าบริษัทอื่น']);
    });

    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload([
        USER_HEADINGS,
        ['สาขาอื่น', 'a@example.com', 'Secret-123', 'helpdesk', 'FAR'],
        ['ลูกค้าอื่น', 'b@example.com', 'Secret-123', 'customer_it', null, 'THEIRS'],
    ])]);

    $this->actingAs($this->admin)->get('/users/import')
        ->assertInertia(fn (Assert $page) => $page->where('result.created', 0)->where('result.failed', 2)
            ->where('branches', [['code' => 'BKK', 'name' => 'สำนักงานใหญ่']]));
    expect(asTenant($other, fn () => User::count()))->toBe(0);
});

const FULL_USER_HEADINGS = ['ชื่อ-นามสกุล', 'อีเมล', 'อีเมลบัญชีหลัก', 'รหัสผ่าน', 'บทบาท', 'สาขา', 'แผนก', 'ลูกค้า',
    'รหัสพนักงาน', 'ตำแหน่ง', 'เบอร์โทรศัพท์', 'สายงานบริการ', 'สถานะบัญชี'];

/** The rows of a downloaded .xlsx file. */
function userSheetRows($response): array
{
    return Excel::toCollection(null, $response->assertOk()->baseResponse->getFile()->getPathname())->first()->toArray();
}

it('imports every field of the user form', function () {
    $department = Department::create(['name' => 'ช่างเทคนิค']);
    $main = userWithRole('helpdesk', ['email' => 'main@example.com'], createTenant('other'));

    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload([
        FULL_USER_HEADINGS,
        ['ครบ', 'full@example.com', null, 'Secret-123', 'helpdesk', 'BKK', 'ช่างเทคนิค', null, 'E9', 'ช่าง', '0811111111', 'Network, Data Center', 'ปิดใช้งาน'],
        ['หลายบริษัท', 'linked@example.com', 'Main@example.com', null, 'helpdesk', null, null, null, null, null, null, null, null],
        ['คนเดิม', 'linked2@example.com', 'main@example.com', null, 'helpdesk', null, null, null, null, null, null, null, null],
        ['ปิดด้วย FALSE', 'off@example.com', null, 'Secret-123', 'helpdesk', null, null, null, null, null, null, 'pc', false],
        ['ผิด', 'bad@example.com', 'nobody@example.com', null, 'helpdesk', null, 'ไม่มี', null, null, null, null, 'Cloud', 'อาจจะ'],
    ])]);

    $full = User::where('email', 'full@example.com')->sole();
    expect($full->only(['branch_id', 'department_id', 'employee_code', 'position', 'phone', 'service_lines', 'is_active', 'login_user_id']))->toBe([
        'branch_id' => $this->branch->id, 'department_id' => $department->id, 'employee_code' => 'E9', 'position' => 'ช่าง',
        'phone' => '0811111111', 'service_lines' => ['network', 'datacenter'], 'is_active' => false, 'login_user_id' => null,
    ])->and(User::where('email', 'linked@example.com')->sole()->only(['login_user_id', 'is_active']))->toBe(['login_user_id' => $main->id, 'is_active' => true])
        ->and(User::where('email', 'off@example.com')->sole()->is_active)->toBeFalse()
        ->and(User::whereIn('email', ['linked2@example.com', 'bad@example.com'])->exists())->toBeFalse();

    $this->actingAs($this->admin)->get('/users/import')->assertInertia(fn (Assert $page) => $page
        ->where('departments', ['ช่างเทคนิค'])
        ->where('result.created', 3)->where('result.skipped', 1)->where('result.failed', 1)
        ->where('result.errors.1.messages', fn ($messages) => count($messages) === 4));
});

it('exports the filtered users with the import columns, and skips them all when imported again', function () {
    $department = Department::create(['name' => 'ช่างเทคนิค']);
    $main = userWithRole('helpdesk', ['email' => 'main@example.com'], $other = createTenant('other'));
    $customer = createCustomer(['code' => 'CUST001', 'name' => 'ลูกค้า A']);
    userWithRole('helpdesk', ['name' => 'ครบ', 'email' => 'full@example.com', 'login_user_id' => $main->id, 'branch_id' => $this->branch->id,
        'department_id' => $department->id, 'employee_code' => 'E9', 'position' => 'ช่าง', 'phone' => '0811111111',
        'service_lines' => ['network', 'pc'], 'is_active' => false]);
    userWithRole('customer_it', ['email' => 'it@customer.test', 'customer_id' => $customer->id]);

    $rows = userSheetRows($this->actingAs($this->admin)->get('/users/export?search=full'));
    expect($rows)->toBe([FULL_USER_HEADINGS, ['ครบ', 'full@example.com', 'main@example.com', null, 'เจ้าหน้าที่ Helpdesk', 'BKK', 'ช่างเทคนิค',
        null, 'E9', 'ช่าง', '0811111111', 'Network, PC', 'ปิดใช้งาน']]);

    // Everyone of this company and nobody of the other one.
    $rows = userSheetRows($this->actingAs($this->admin)->get('/users/export'));
    expect(array_column(array_slice($rows, 1), 1))->toEqualCanonicalizing(User::pluck('email')->all())->not->toContain('main@example.com')
        ->and(collect($rows)->firstWhere(1, 'it@customer.test')[7])->toBe('CUST001');

    // The exported file with one person added: only that one is new.
    $before = User::count();
    $rows[] = ['ใหม่', 'new@example.com', null, 'Secret-123', 'helpdesk'];
    $this->actingAs($this->admin)->post('/users/import', ['file' => userSheetUpload($rows)]);
    $this->actingAs($this->admin)->get('/users/import')->assertInertia(fn (Assert $page) => $page
        ->where('result.created', 1)->where('result.skipped', $before)->where('result.failed', 0));
});

it('exports only within users.manage', function () {
    $this->actingAs(userWithRole('helpdesk'))->get('/users/export')->assertForbidden();

    $far = Branch::create(['code' => 'CNX', 'name' => 'เชียงใหม่']);
    userWithRole('technician', ['email' => 'far@example.com', 'branch_id' => $far->id]);
    grantTo('helpdesk', ['users.view'], 'all');
    grantTo('helpdesk', ['users.manage'], 'branch');
    $manager = userWithRole('helpdesk', ['email' => 'manager@example.com', 'branch_id' => $this->branch->id]);

    expect(array_column(userSheetRows($this->actingAs($manager)->get('/users/export')), 1))
        ->toContain('manager@example.com')->not->toContain('far@example.com');
});
