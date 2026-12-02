<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckLoginController extends Controller
{
    public function checkLogin(Request $request)
    {
        // Auth::check() is the cookie session (browsers); the sanctum guard is the bearer token
        // (iOS app). Token requests start no session (StartSessionUnlessBearer, registered with
        // this route in bootstrap/app.php), so the default guard alone would reject them.
        if (Auth::check() || Auth::guard('sanctum')->check()) {
            return 'Yes';
        } else {
            abort(401);
        }

    }// end checkLogin()

}// end class
