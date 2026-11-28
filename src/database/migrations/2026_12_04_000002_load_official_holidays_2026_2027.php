<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2.15 · Feriados oficiales (Ministerio de Trabajo, Ley 139-97): lo que queda de 2026 y el calendario de 2027 publicado
 * el 1/11/2026, con los días ya trasladados. Solo agrega los que falten; la oficina puede corregirlos en
 * Asistencia → Configuración. Sin feriados, las vacaciones y la asistencia los cuentan como laborables.
 */
return new class extends Migration
{
    private const DAYS = [
        '2026-12-25' => 'Navidad',
        '2027-01-01' => 'Año Nuevo',
        '2027-01-04' => 'Día de los Santos Reyes (trasladado del miércoles 6)',
        '2027-01-21' => 'Día de Nuestra Señora de la Altagracia',
        '2027-01-25' => 'Día de Duarte (trasladado del martes 26)',
        '2027-02-27' => 'Día de la Independencia Nacional',
        '2027-03-26' => 'Viernes Santo',
        '2027-05-01' => 'Día del Trabajo',
        '2027-05-27' => 'Corpus Christi',
        '2027-08-16' => 'Día de la Restauración',
        '2027-09-24' => 'Día de Nuestra Señora de las Mercedes',
        '2027-11-06' => 'Día de la Constitución',
        '2027-12-25' => 'Navidad',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::DAYS as $date => $name) {
            DB::table('holidays')->insertOrIgnore(['date' => $date, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // se dejan: pueden haberse editado
    }
};
