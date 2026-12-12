<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Item> */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    public function definition(): array
    {
        $cost = fake()->randomFloat(2, 200, 3000);

        return [
            'item_code' => 'ITEM'.fake()->unique()->numerify('#####'),
            'item_name' => ucfirst(fake()->unique()->words(3, true)),
            'description' => fake()->sentence(12),
            'category_id' => Category::factory(),
            'cost_price' => $cost,
            'avg_price' => $cost,
            'list_price' => round($cost * 1.6, 2),
            'unit_of_measure' => 'pcs',
            'status' => true,
            'stock_qty' => 0,
            'reorder_level' => 5,
            'track_expiry' => true,
            'created_by' => User::factory()->admin(),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => false]);
    }
}
