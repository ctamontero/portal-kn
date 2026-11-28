<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\ReadinessCheck;
use App\Http\Controllers\Controller;
use Illuminate\View\View;

/** 2.15 · Administración → Lista para producción (solo superusuario, solo lectura). */
class ReadinessController extends Controller
{
    public function __invoke(ReadinessCheck $check): View
    {
        return view('admin.readiness', ['items' => $check->run()]);
    }
}
