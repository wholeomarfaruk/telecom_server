<?php

namespace Database\Factories;

use App\Enums\Profile\Kind;
use App\Enums\Profile\Status;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    public function definition(): array
    {
        $first = fake()->firstName();
        $last = fake()->lastName();

        return [
            'kind' => Kind::INDIVIDUAL->value,
            'display_name' => "{$first} {$last}",
            'first_name' => $first,
            'last_name' => $last,
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('17########'),
            'city' => fake()->city(),
            'status' => Status::ACTIVE->value,
        ];
    }

    public function organization(): static
    {
        return $this->state(function () {
            $company = fake()->company();

            return [
                'kind' => Kind::ORGANIZATION->value,
                'display_name' => $company,
                'company_name' => $company,
                'first_name' => null,
                'last_name' => null,
            ];
        });
    }
}
