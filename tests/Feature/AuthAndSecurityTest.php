<?php

use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

describe('admin authentication', function () {
    it('logs an admin in and returns a token', function () {
        User::factory()->admin()->create(['email' => 'admin@beautyflow.lk', 'password' => 'Secret123']);

        $this->postJson('/api/admin/login', ['email' => 'ADMIN@beautyflow.lk', 'password' => 'Secret123'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.user_type', 'A')
            ->assertJsonStructure(['token']);
    });

    it('rejects wrong passwords and customer accounts', function () {
        User::factory()->admin()->create(['email' => 'admin@beautyflow.lk', 'password' => 'Secret123']);
        User::factory()->customer()->create(['email' => 'cust@x.lk', 'password' => 'Secret123']);

        $this->postJson('/api/admin/login', ['email' => 'admin@beautyflow.lk', 'password' => 'nope'])->assertUnauthorized();
        $this->postJson('/api/admin/login', ['email' => 'cust@x.lk', 'password' => 'Secret123'])->assertUnauthorized();
    });

    it('validates login input', function () {
        $this->postJson('/api/admin/login', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['email', 'password']);
    });

    it('throttles brute-force login attempts', function () {
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/admin/login', ['email' => 'x@y.lk', 'password' => 'bad'])->assertUnauthorized();
        }
        $this->postJson('/api/admin/login', ['email' => 'x@y.lk', 'password' => 'bad'])->assertStatus(429)->assertJsonPath('success', false);
    });

    it('no longer allows anonymous admin self-registration', function () {
        $this->postJson('/api/admin/register', ['name' => 'Evil', 'email' => 'evil@x.lk', 'password' => 'Password1', 'password_confirmation' => 'Password1'])
            ->assertUnauthorized();
        expect(User::where('email', 'evil@x.lk')->exists())->toBeFalse();
    });

    it('lets an existing admin create another admin', function () {
        $this->actingAsAdmin();
        $this->postJson('/api/admin/register', ['name' => 'Second', 'email' => 'second@x.lk', 'password' => 'Password1', 'password_confirmation' => 'Password1'])
            ->assertCreated();
        expect(User::where('email', 'second@x.lk')->value('user_type'))->toBe('A');
    });
});

describe('role based access control', function () {
    it('returns 401 for anonymous requests to admin endpoints', function () {
        $this->getJson('/api/admin/items')->assertUnauthorized()->assertJson(['success' => false, 'message' => 'Unauthenticated.']);
    });

    it('forbids customer tokens on admin endpoints', function (string $method, string $uri) {
        $this->actingAsCustomer();
        $this->json($method, $uri)->assertForbidden()->assertJsonPath('success', false);
    })->with([
        ['GET', '/api/admin/items'],
        ['GET', '/api/admin/orders'],
        ['POST', '/api/admin/category/create'],
        ['GET', '/api/admin/reports/sales'],
        ['POST', '/api/admin/inventory/adjust'],
    ]);

    it('forbids admin tokens on customer-only endpoints', function () {
        $this->actingAsAdmin();
        $this->getJson('/api/customer/orders')->assertForbidden();
    });

    it('returns JSON 404 without leaking internals', function () {
        $this->actingAsAdmin();
        $this->getJson('/api/admin/item/999999')->assertNotFound()->assertExactJson(['success' => false, 'message' => 'Resource not found.']);
    });

    it('adds security headers to API responses', function () {
        $this->getJson('/api/shop/categories')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    });
});

describe('customer accounts', function () {
    $payload = fn (array $o = []) => array_merge([
        'fname' => 'Nethmi', 'lname' => 'Perera', 'email' => 'nethmi@example.com', 'phone' => '0771234567',
        'password' => 'Password1', 'password_confirmation' => 'Password1', 'address' => '12 Galle Rd', 'city' => 'Colombo',
    ], $o);

    it('registers a customer, creates the profile and sends a verification e-mail', function () use ($payload) {
        Notification::fake();

        $this->postJson('/api/customer/register', $payload())
            ->assertCreated()
            ->assertJsonPath('user.customer.cus_code', 'CUS00001')
            ->assertJsonPath('user.email_verified', false)
            ->assertJsonStructure(['token']);

        $user = User::where('email', 'nethmi@example.com')->first();
        expect($user->user_type)->toBe('C')->and($user->customer)->not->toBeNull();
        Notification::assertSentTo($user, VerifyCustomerEmail::class);
    });

    it('enforces password policy, unique e-mail and phone format', function () use ($payload) {
        User::factory()->create(['email' => 'nethmi@example.com']);

        $this->postJson('/api/customer/register', $payload(['password' => 'short', 'password_confirmation' => 'short', 'phone' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password', 'phone']);
    });

    it('verifies the e-mail address through the signed link', function () {
        $user = User::factory()->customer()->unverified()->create();
        $url = URL::temporarySignedRoute('customer.verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

        $this->get($url)->assertRedirectContains('verified=1');
        expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    });

    it('rejects tampered verification links', function () {
        $user = User::factory()->customer()->unverified()->create();
        $url = URL::temporarySignedRoute('customer.verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

        $this->get($url.'x')->assertStatus(403);
        expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    });

    it('logs in and returns the customer profile', function () {
        User::factory()->customer()->create(['email' => 'c@x.lk', 'password' => 'Password1']);

        $this->postJson('/api/customer/login', ['email' => 'c@x.lk', 'password' => 'Password1'])
            ->assertOk()->assertJsonPath('user.email', 'c@x.lk')->assertJsonStructure(['token', 'user' => ['customer' => ['cus_code']]]);
    });

    it('blocks deactivated customers from logging in and from using existing tokens', function () {
        $user = User::factory()->customer()->create(['email' => 'c@x.lk', 'password' => 'Password1']);
        $user->customer->update(['is_active' => false]);

        $this->postJson('/api/customer/login', ['email' => 'c@x.lk', 'password' => 'Password1'])->assertForbidden();
        $this->actingAsCustomer($user);
        $this->getJson('/api/customer/profile')->assertForbidden();
    });

    it('updates the profile and changes the password', function () {
        $user = $this->actingAsCustomer(User::factory()->customer()->create(['password' => 'Password1']));

        $this->putJson('/api/customer/profile', ['fname' => 'New', 'lname' => 'Name', 'phone' => '0712223334', 'city' => 'Kandy'])
            ->assertOk()->assertJsonPath('user.customer.city', 'Kandy');

        $this->postJson('/api/customer/change-password', ['current_password' => 'wrong', 'password' => 'Newpass12', 'password_confirmation' => 'Newpass12'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson('/api/customer/change-password', ['current_password' => 'Password1', 'password' => 'Newpass12', 'password_confirmation' => 'Newpass12'])
            ->assertOk();
        expect(Hash::check('Newpass12', $user->fresh()->password))->toBeTrue();
    });
});
