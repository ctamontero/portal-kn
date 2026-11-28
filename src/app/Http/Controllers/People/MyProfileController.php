<?php

namespace App\Http\Controllers\People;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «Mi ficha»: cada persona ve su propia ficha (solo lectura). */
class MyProfileController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('people.my-profile', ['user' => $request->user(), 'employee' => $request->user()->employee]);
    }
}
