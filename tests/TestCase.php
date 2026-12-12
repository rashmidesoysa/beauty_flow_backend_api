<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Safety net: RefreshDatabase drops every table. Refuse to run against
        // anything that is not a dedicated *_TEST / *_testing database.
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! preg_match('/(_test|_testing|:memory:)$/i', $database)) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]. Use a dedicated *_TEST database.");
        }
    }

    protected function actingAsAdmin(?User $admin = null): User
    {
        $admin ??= User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    protected function actingAsCustomer(?User $customer = null): User
    {
        $customer ??= User::factory()->customer()->create();
        Sanctum::actingAs($customer->load('customer'));

        return $customer;
    }
}
