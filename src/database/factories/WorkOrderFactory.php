<?php

namespace Database\Factories;

use App\Models\WorkOrder;
use App\Models\WorkOrderType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WorkOrder> */
class WorkOrderFactory extends Factory
{
    protected $model = WorkOrder::class;

    public function definition(): array
    {
        return [
            'code' => 'OT-T'.Str::upper(Str::random(6)),
            'work_order_type_id' => fn () => WorkOrderType::where('slug', 'soporte')->value('id'),
            'source' => 'domisp',
            'domisp_order_id' => fake()->unique()->numberBetween(1000, 999999),
            'domisp_status' => 'pending',
            'nic' => 'NIC'.fake()->numerify('#####'),
            'client_name' => fake()->name(),
            'address' => 'Calle 1, Boca Chica',
            'title' => 'Sin servicio',
            'status' => 'pending',
            'opened_at' => now()->subHour(),
            'due_at' => now()->addHours(23),
        ];
    }
}
