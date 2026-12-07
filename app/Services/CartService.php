<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class CartService
{
    protected const SESSION_KEY = 'cart';

    public const MAX_REMARKS_LENGTH = 500;

    protected function raw(): array
    {
        return Session::get(self::SESSION_KEY, []);
    }

    protected function save(array $cart): void
    {
        Session::put(self::SESSION_KEY, $cart);
    }

    public function add(int $productId, int $variantIndex, float $qty, ?string $remarks = null): void
    {
        $cart = $this->raw();
        $remarks = trim($remarks ?? '');
        $remarks = $remarks === '' ? null : $remarks;
        $key = "{$productId}:{$variantIndex}";

        if ($remarks !== null) {
            $key .= ':'.hash('sha256', $remarks);
        }

        $qty = $this->normalize($productId, $variantIndex, $this->entryQty($cart[$key] ?? 0) + $qty);

        if ($qty > 0) {
            $cart[$key] = ['qty' => $qty, 'remarks' => $remarks];
            $this->save($cart);
        }
    }

    public function updateQty(int $productId, int $variantIndex, float $qty, ?string $key = null): void
    {
        $cart = $this->raw();
        $key = $this->resolveKey($productId, $variantIndex, $key);
        $qty = $this->normalize($productId, $variantIndex, $qty);

        if ($qty <= 0) {
            unset($cart[$key]);
        } else {
            $entry = $cart[$key] ?? null;
            $cart[$key] = ['qty' => $qty, 'remarks' => is_array($entry) ? $entry['remarks'] : null];
        }

        $this->save($cart);
    }

    /**
     * Round to the size's step (half kilos for per-kilo sizes, whole for bags); 0 for unknown products.
     */
    protected function normalize(int $productId, int $variantIndex, float $qty): float
    {
        $product = Product::find($productId);

        return $product?->variant($variantIndex) ? $product->normalizeQty($variantIndex, $qty) : 0.0;
    }

    public function remove(int $productId, int $variantIndex, ?string $key = null): void
    {
        $cart = $this->raw();
        unset($cart[$this->resolveKey($productId, $variantIndex, $key)]);
        $this->save($cart);
    }

    private function resolveKey(int $productId, int $variantIndex, ?string $key): string
    {
        $base = "{$productId}:{$variantIndex}";

        if ($key === null) {
            return $base;
        }

        if (! array_key_exists($key, $this->raw()) || ($key !== $base && ! str_starts_with($key, $base.':'))) {
            throw ValidationException::withMessages(['key' => 'This cart item is no longer available. Reload the page and try again.']);
        }

        return $key;
    }

    /** @param float|int|array{qty: float, remarks: string|null} $entry */
    private function entryQty(float|int|array $entry): float
    {
        return (float) (is_array($entry) ? $entry['qty'] : $entry);
    }

    public function clear(): void
    {
        Session::forget(self::SESSION_KEY);
    }

    /**
     * Resolved cart lines with product/variant data and computed totals.
     */
    public function lines(): array
    {
        $cart = $this->raw();

        if (empty($cart)) {
            return [];
        }

        $productIds = collect(array_keys($cart))
            ->map(fn ($key) => (int) explode(':', $key)[0])
            ->unique();

        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

        $lines = [];

        foreach ($cart as $key => $entry) {
            $qty = $this->entryQty($entry);
            [$productId, $variantIndex] = array_map('intval', explode(':', $key));
            $product = $products->get($productId);
            $variant = $product?->variant($variantIndex);

            if (! $product || ! $variant) {
                continue;
            }

            $lines[] = [
                'key' => $key,
                'product_id' => $productId,
                'variant_index' => $variantIndex,
                'name' => $product->name,
                'swatch' => $product->swatchColor(),
                'variant_label' => $variant['label'],
                'unit_price' => $variant['price'],
                'qty' => (float) $qty,
                'remarks' => is_array($entry) ? $entry['remarks'] : null,
                'min' => $product->minQty($variantIndex),
                'line_total' => round($variant['price'] * $qty, 2),
            ];
        }

        return $lines;
    }

    public function itemCount(): int
    {
        return count($this->raw());
    }

    public function totalQty(): float
    {
        return (float) array_sum(array_map($this->entryQty(...), $this->raw()));
    }

    public function subtotal(): float
    {
        return round(collect($this->lines())->sum('line_total'), 2);
    }

    public function deliveryFee(): float
    {
        return 0;
    }

    public function total(): float
    {
        return $this->subtotal() + $this->deliveryFee();
    }

    public function summary(): array
    {
        return [
            'item_count' => $this->itemCount(),
            'total_qty' => $this->totalQty(),
            'subtotal' => $this->subtotal(),
            'delivery_fee' => $this->deliveryFee(),
            'total' => $this->total(),
        ];
    }
}
