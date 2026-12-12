<?php

namespace Database\Factories;

use App\Models\Brand;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Brand> */
class BrandFactory extends Factory
{
    protected $model = Brand::class;

    public function definition(): array
    {
        return [
            'sub_category_id' => SubCategory::factory(),
            'category_id' => fn (array $attrs) => SubCategory::find($attrs['sub_category_id'])->category_id,
            'name' => ucfirst(fake()->unique()->word()).' Beauty',
            'description' => fake()->sentence(),
            'created_by' => User::factory()->admin(),
        ];
    }
}
