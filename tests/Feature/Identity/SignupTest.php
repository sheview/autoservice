<?php

use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\AccountRequestMail;
use App\Modules\Identity\Notifications\SignupCodeMail;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyCodes;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Asking for an account of a company: the e-mail is proven with a code first, and only then does the
 * page say whether there is an account already. Somebody with none sends a request, which an
 * administrator of that company approves or turns down.
 */

beforeEach(function () {
    CompanyCodes::forget();
    config(['app.url' => 'http://localhost', 'tenancy.public_links' => 'path']);
    Notification::fake();
    $this->tenant->update(['settings' => ['signup' => true]]);
    $this->admin = userWithRole('admin_company', ['email' => 'admin@default.test']);
    $this->url = '/t/'.$this->tenant->company_code.'/signup';

    $this->code = function (string $email): string {
        $code = null;
        Notification::assertSentOnDemand(SignupCodeMail::class, function (SignupCodeMail $mail, array $channels, AnonymousNotifiable $to) use ($email, &$code) {
            if ($to->routes['mail'] === $email) {
                $code = $mail->code;
            }

            return true;
        });

        return $code;
    };
    $this->prove = function (string $email, ?string $url = null): void {
        $url ??= $this->url;
        $this->post("{$url}/code", ['email' => $email])->assertSessionHasNoErrors()->assertRedirect($url);
        $this->post("{$url}/verify", ['pin' => ($this->code)(mb_strtolower($email))])->assertSessionHasNoErrors()->assertRedirect($url);
    };
    $this->form = ['name' => 'สมหญิง ใจดี', 'phone' => '081-234-5678', 'position' => 'ช่าง', 'consent' => '1'];
    $this->ask = function (string $email): AccountRequest {
        ($this->prove)($email);
        $this->post($this->url, $this->form)->assertSessionHasNoErrors();

        return AccountRequest::where('email', $email)->latest('id')->firstOrFail();
    };
    $this->state = fn (string $state) => $this->get($this->url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Identity/Signup')->where('step', 'account')->where('account.state', $state));
});

it('takes a new person from e-mail to a working account', function () {
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('step', 'email')->where('company', $this->tenant->name));
    ($this->prove)('New.Person@Example.com');
    ($this->state)('none');
    $this->post($this->url, $this->form)->assertSessionHasNoErrors();
    ($this->state)('pending');

    // sent again: still one request
    $this->post($this->url, $this->form);
    expect(AccountRequest::count())->toBe(1);
    Notification::assertSentTo($this->admin, AccountRequestMail::class, fn ($mail) => $mail->kind === 'submitted');

    $request = AccountRequest::sole();
    $branch = Branch::create(['code' => 'HQ', 'name' => 'HQ']);
    $this->actingAs($this->admin)->get('/account-requests')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('requests.data', 1)->where('requests.data.0.account', 'none'));
    $this->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician', 'branch_id' => $branch->id])->assertSessionHasNoErrors();

    $user = User::where('email', 'new.person@example.com')->sole();
    expect($user->hasRole('technician'))->toBeTrue()
        ->and($user->branch_id)->toBe($branch->id)
        ->and($user->tenant_id)->toBe($this->tenant->id)
        ->and($request->fresh()->status)->toBe('approved')
        ->and($request->fresh()->user_id)->toBe($user->id);

    $link = null;
    Notification::assertSentOnDemand(AccountRequestMail::class, function (AccountRequestMail $mail) use (&$link) {
        $link = $mail->url;

        return $mail->kind === 'approved';
    });
    $this->post('/logout');

    // the link leads to setting the password, and stops working once that is done
    $reset = $this->get($link)->assertRedirect()->headers->get('Location');
    expect($reset)->toContain('/reset-password/');
    parse_str(parse_url($reset, PHP_URL_QUERY), $query);
    $this->post('/reset-password', [
        'token' => basename(parse_url($reset, PHP_URL_PATH)), 'email' => $query['email'],
        'password' => 'Brand-New-1', 'password_confirmation' => 'Brand-New-1',
    ])->assertSessionHasNoErrors();
    expect(Hash::check('Brand-New-1', $user->fresh()->password))->toBeTrue();
    $this->get($link)->assertRedirect(route('password.request'));

    $this->post('/login', ['email' => 'new.person@example.com', 'password' => 'Brand-New-1']);
    $this->assertAuthenticatedAs($user);
});

it('says there is an account only after the e-mail is proven, and takes no request then', function () {
    userWithRole('technician', ['email' => 'have@example.com']);

    // the same answer for an e-mail with and without an account
    foreach (['have@example.com', 'nobody@example.com'] as $email) {
        $this->post("{$this->url}/code", ['email' => $email])->assertSessionHasNoErrors()->assertRedirect($this->url);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('step', 'code')->where('account', null));
        // nothing can be sent without the code
        $this->post($this->url, $this->form);
    }
    expect(AccountRequest::count())->toBe(0);

    ($this->prove)('have@example.com');
    ($this->state)('active');
    $this->post($this->url, $this->form);
    expect(AccountRequest::count())->toBe(0);
});

it('sends a switched off or deleted account to the administrator', function () {
    userWithRole('technician', ['email' => 'off@example.com', 'is_active' => false]);
    userWithRole('technician', ['email' => 'gone@example.com'])->delete();

    foreach (['off@example.com', 'gone@example.com'] as $email) {
        ($this->prove)($email);
        ($this->state)('blocked');
        $this->post($this->url, $this->form);
    }
    expect(AccountRequest::count())->toBe(0);
});

it('lets somebody of another company in with the account they have', function () {
    $other = createTenant('other');
    $main = userWithRole('technician', ['email' => 'both@example.com'], $other);

    ($this->prove)('both@example.com');
    ($this->state)('other_company');
    $this->post($this->url, $this->form)->assertSessionHasNoErrors();
    $request = AccountRequest::sole();

    $this->actingAs($this->admin)->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician'])->assertSessionHasErrors('company_email');
    $this->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician', 'company_email' => 'both@example.com'])->assertSessionHasErrors('company_email');
    $this->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician', 'company_email' => 'both+001@example.com'])->assertSessionHasNoErrors();

    $row = User::where('email', 'both+001@example.com')->sole();
    expect($row->login_user_id)->toBe($main->id)->and($row->tenant_id)->toBe($this->tenant->id);
    Notification::assertSentOnDemand(AccountRequestMail::class, fn ($mail) => $mail->kind === 'linked' && $mail->loginEmail === 'both@example.com');

    $this->post('/logout');
    ($this->prove)('both@example.com');
    ($this->state)('active');
});

it('stops after five wrong codes, even with the right one', function () {
    $this->post("{$this->url}/code", ['email' => 'guess@example.com']);
    $code = ($this->code)('guess@example.com');
    $wrong = $code === '000000' ? '000001' : '000000';
    foreach (range(1, 5) as $try) {
        $this->post("{$this->url}/verify", ['pin' => $wrong])->assertSessionHasErrors('pin');
    }
    $this->post("{$this->url}/verify", ['pin' => $code])->assertSessionHasErrors('pin');
});

it('does not take an old code, and limits the codes sent to one e-mail', function () {
    $this->post("{$this->url}/code", ['email' => 'late@example.com']);
    $code = ($this->code)('late@example.com');
    $this->travel(11)->minutes();
    $this->post("{$this->url}/verify", ['pin' => $code])->assertSessionHasErrors('pin');

    foreach (range(1, 4) as $try) {
        $this->post("{$this->url}/code", ['email' => 'late@example.com'])->assertSessionHasNoErrors();
    }
    $this->post("{$this->url}/code", ['email' => 'late@example.com'])->assertSessionHasErrors('email');
});

it('keeps a proven e-mail to the company it was proven for', function () {
    $other = createTenant('other');
    $other->update(['settings' => ['signup' => true]]);
    ($this->prove)('one@example.com');

    $this->get("/t/{$other->company_code}/signup")->assertInertia(fn (Assert $page) => $page->where('step', 'email'));
    $this->post("/t/{$other->company_code}/signup", $this->form);
    expect(asTenant($other, fn () => AccountRequest::count()))->toBe(0);
});

it('does not approve when an account was made meanwhile, nor answer twice', function () {
    $request = ($this->ask)('race@example.com');
    userWithRole('technician', ['email' => 'race@example.com']);

    $this->actingAs($this->admin)->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician'])->assertSessionHasErrors('request');
    $this->post("/account-requests/{$request->ulid}/reject", ['reason' => 'มีบัญชีแล้ว'])->assertSessionHasNoErrors();
    $this->post("/account-requests/{$request->ulid}/reject", ['reason' => 'อีกครั้ง'])->assertSessionHasErrors('request');

    expect($request->fresh()->reject_reason)->toBe('มีบัญชีแล้ว');
    Notification::assertSentOnDemand(AccountRequestMail::class, fn ($mail) => $mail->kind === 'rejected');
});

it('lets a person who was turned down ask again', function () {
    $request = ($this->ask)('again@example.com');
    $this->actingAs($this->admin)->post("/account-requests/{$request->ulid}/reject", ['reason' => 'ข้อมูลไม่ครบ']);
    $this->post('/logout');

    expect(($this->ask)('again@example.com')->id)->not->toBe($request->id);
});

it('is off until the company switches it on, and never for SSO only or the training company', function () {
    $this->tenant->update(['settings' => []]);
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('step', 'not_found')->where('company', null));
    $this->post("{$this->url}/code", ['email' => 'a@example.com'])->assertNotFound();
    $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('signup', false));

    $this->actingAs($this->admin)->put('/account-requests/settings', ['enabled' => true])->assertSessionHasNoErrors();
    $this->post('/logout');
    $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('signup', true));
    $this->get('/signup')->assertInertia(fn (Assert $page) => $page->where('step', 'company'));
    $this->get('http://default.localhost/signup')->assertInertia(fn (Assert $page) => $page->where('step', 'email'));

    $this->tenant->refresh()->update(['auth_mode' => Tenant::AUTH_SSO_ONLY]);
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('step', 'not_found'));
    $this->tenant->update(['auth_mode' => Tenant::AUTH_PASSWORD]);
    $this->tenant->forceFill(['is_sample' => true])->save();
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('step', 'not_found'));
});

it('is answered only by who manages users, with a staff role', function () {
    $request = ($this->ask)('staff@example.com');
    $technician = userWithRole('technician');

    $this->actingAs($technician)->get('/account-requests')->assertForbidden();
    $this->post("/account-requests/{$request->ulid}/approve", ['role' => 'admin_company'])->assertForbidden();
    $this->post("/account-requests/{$request->ulid}/reject", ['reason' => 'x'])->assertForbidden();
    $this->put('/account-requests/settings', ['enabled' => false])->assertForbidden();

    $this->actingAs($this->admin)->post("/account-requests/{$request->ulid}/approve", ['role' => 'customer_it'])->assertSessionHasErrors('role');
    expect($request->fresh()->status)->toBe('pending');
});

it('hides the requests of one company from another', function () {
    $request = ($this->ask)('mine@example.com');
    $other = createTenant('other');
    $stranger = userWithRole('admin_company', [], $other);

    $this->actingAs($stranger)->get('/account-requests')->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
    $this->post("/account-requests/{$request->ulid}/approve", ['role' => 'technician'])->assertNotFound();
    $this->post("/account-requests/{$request->ulid}/reject", ['reason' => 'x'])->assertNotFound();
    expect($request->fresh()->status)->toBe('pending');
});
