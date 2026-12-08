<?php

namespace Database\Factories;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Supplier> */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    public function definition(): array
    {
        return [
            'sup_code' => 'SUP'.fake()->unique()->numerify('#####'),
            'fname' => fake()->company(),
            'lname' => 'Distributors',
            'email' => fake()->unique()->companyEmail(),
            'phone' => '011'.fake()->unique()->numerify('#######'),
            'address' => fake()->streetAddress(),
            'city' => fake()->city(),
            'Taxcode' => 'VAT'.fake()->numerify('######'),
            'currentBalance' => 0,
            'is_active' => true,
            'lead_time_days' => 7,
            'payment_terms' => 'Net 30',
            'created_by' => User::factory()->admin(),
        ];
    }
}
