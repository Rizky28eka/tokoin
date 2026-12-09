<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('BRG-####'),
            'name' => fake()->unique()->words(2, true),
            'base_unit_id' => fn () => Unit::firstOrCreate(['name' => 'pcs'])->id,
            'price' => fake()->numberBetween(5, 100) * 100,
            'cost' => fake()->numberBetween(3, 80) * 100,
        ];
    }
}
