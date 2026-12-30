<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Inertia\Response;

class UiLibraryController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('ui-libarary', ['options' => Config::array('ui-library')]);
    }
}
