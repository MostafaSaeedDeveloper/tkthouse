<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\IssuedTicket;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => UserResource::make($user)->resolve($request) + [
                'stats' => [
                    'orders' => Order::query()->ownedByCustomer($user)->count(),
                    'tickets' => IssuedTicket::query()->ownedByCustomer($user)->count(),
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
