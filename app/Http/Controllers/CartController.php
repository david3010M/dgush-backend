<?php

namespace App\Http\Controllers;

use App\Services\CartPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function quote(Request $request, CartPricingService $pricing): JsonResponse
    {
        $cart = $request->validate([
            'products' => ['present', 'array'],
            'products.*.id' => ['required', 'integer', 'min:1'],
            'products.*.color_id' => ['nullable', 'integer', 'min:1'],
            'products.*.size_id' => ['nullable', 'integer', 'min:1'],
            'products.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);

        return response()->json($pricing->quote($cart['products']));
    }
}
