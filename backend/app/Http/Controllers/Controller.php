<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/** Every action calls $this->authorize() first, except the routes tests/Arch/PolicyTest.php names (SB-02). */
abstract class Controller
{
    use AuthorizesRequests;
}
