<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Services\DiditWebhookReceiver;

class DiditWebhookController extends Controller
{
    public function __invoke(Request $request, DiditWebhookReceiver $receiver): Response
    {
        $receiver->receive($request);

        return response()->noContent();
    }
}
