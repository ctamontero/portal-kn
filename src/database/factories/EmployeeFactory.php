<?php

namespace Database\Factories;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Employee> */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            'code' => 'T-'.fake()->unique()->numerify('####'),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'document_type' => 'cedula',
            'document_number' => fake()->unique()->numerify('###########'),
            'phone' => '809-555-0100',
            'email' => fake()->unique()->safeEmail(),
            'address' => 'Calle Principal 1, Boca Chica',
            'position_title' => 'Técnico',
            'department' => 'Operativa',
            'hire_date' => '2025-01-15',
            'status' => 'active',
        ];
    }
}
