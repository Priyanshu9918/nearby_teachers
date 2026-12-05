<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\NotificationPreferencesController;
use Illuminate\Http\Request;

final class EmailUnsubscribeController extends Controller
{
    public function show(Request $request)
    {
        return view('emails.unsubscribe');
    }

    public function unsubscribe(Request $request, int $user)
    {
        NotificationPreferencesController::save($user, false);
        return response('You have unsubscribed from Nearby Teacher marketing emails.');
    }
}
