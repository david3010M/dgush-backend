<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

class CartPricingService
{
    public function quote(array $items, string $productColumn = 'server_id', string $itemField = 'id'): array
    {
        $productIds = array_unique(array_column($items, $itemField));
        $products = Product::whereIn($productColumn, $productIds)
            ->when($productColumn === 'server_id', fn ($query) => $query->where('status_server', 1))
            ->get()
            ->keyBy($productColumn);

        $quantity = 0;
        $wholesaleQuantity = 0;
        foreach ($items as $index => $item) {
            $product = $products->get($item[$itemField]);
            if (!$product) {
                throw ValidationException::withMessages([
                    "products.$index.$itemField" => 'El producto indicado no está disponible.',
                ]);
            }

            $quantity += (int) $item['quantity'];
            if (!$product->liquidacion && !$this->hasOffer($product)) {
                $wholesaleQuantity += (int) $item['quantity'];
            }
        }

        $subtotal = 0;
        foreach ($items as $index => $item) {
            $product = $products->get($item[$itemField]);
            $price = $this->unitPrice($product, $wholesaleQuantity);
            $items[$index]['price'] = $price;
            $subtotal += $price * $item['quantity'];
        }

        return [
            'products' => $items,
            'subtotal' => round($subtotal, 2),
            'quantity' => $quantity,
            'wholesale_quantity' => $wholesaleQuantity,
        ];
    }

    private function hasOffer(Product $product): bool
    {
        return $product->status === 'onsale' && $product->priceOferta > 0;
    }

    private function unitPrice(Product $product, int $wholesaleQuantity): float
    {
        return match (true) {
            $product->liquidacion => (float) ($product->priceLiquidacion > 0 ? $product->priceLiquidacion : $product->price1),
            $this->hasOffer($product) => (float) $product->priceOferta,
            $wholesaleQuantity >= 12 && $product->price12 > 0 => (float) $product->price12,
            $wholesaleQuantity >= 3 && $product->price2 > 0 => (float) $product->price2,
            default => (float) $product->price1,
        };
    }
}
