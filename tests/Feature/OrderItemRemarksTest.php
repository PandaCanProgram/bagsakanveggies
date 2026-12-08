<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\DailyOrderSummary;
use App\Services\PerPersonOrderSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderItemRemarksTest extends TestCase
{
    use RefreshDatabase;

    public function test_cart_accepts_missing_blank_and_present_remarks_without_changing_prices(): void
    {
        $product = $this->product();
        $this->postJson(route('cart.add'), $this->addPayload($product))
            ->assertOk()->assertJsonPath('lines.0.remarks', null)->assertJsonPath('summary.total', 100);
        $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => '   '])
            ->assertOk()->assertJsonPath('lines.0.qty', 2)->assertJsonPath('summary.item_count', 1);
        $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => "  Firm and fresh\nNo cuts  "])
            ->assertOk()->assertJsonPath('lines.1.remarks', "Firm and fresh\nNo cuts")
            ->assertJsonPath('summary.item_count', 2)->assertJsonPath('summary.total_qty', 3)->assertJsonPath('summary.total', 300);
    }

    public function test_different_remarks_keep_cart_lines_separate_and_quantity_changes_do_not_overwrite_notes(): void
    {
        $product = $this->product();
        $base = $this->addPayload($product);
        $this->postJson(route('cart.add'), [...$base, 'remarks' => 'Ripe'])->assertOk();
        $response = $this->postJson(route('cart.add'), [...$base, 'remarks' => 'Unripe'])->assertOk();
        [$ripe, $unripe] = $response->json('lines');
        $this->assertNotSame($ripe['key'], $unripe['key']);
        $this->postJson(route('cart.add'), [...$base, 'remarks' => 'Ripe'])
            ->assertJsonPath('lines.0.qty', 2)->assertJsonPath('summary.item_count', 2);
        $update = ['product_id' => $product->id, 'variant_index' => 0, 'key' => $ripe['key'], 'qty' => 0.5];
        $this->postJson(route('cart.update'), $update)->assertOk()
            ->assertJsonPath('lines.0.remarks', 'Ripe')->assertJsonPath('lines.0.qty', 0.5)
            ->assertJsonPath('lines.1.remarks', 'Unripe')->assertJsonPath('lines.1.qty', 1)
            ->assertJsonPath('summary.total', 150);
        $this->postJson(route('cart.remove'), $update)->assertOk()
            ->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.key', $unripe['key']);
        $this->postJson(route('cart.update'), [...$update, 'key' => $unripe['key'], 'qty' => 0])->assertOk()
            ->assertJsonCount(0, 'lines')->assertJsonPath('summary.total', 0);
    }

    public function test_invalid_remarks_do_not_partially_change_the_cart(): void
    {
        $product = $this->product();
        foreach ([str_repeat('x', CartService::MAX_REMARKS_LENGTH + 1), ['not a string']] as $invalid) {
            $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('remarks');
        }
        $this->assertSame(0, app(CartService::class)->itemCount());
        $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => '0'])
            ->assertOk()->assertJsonPath('lines.0.remarks', '0');
    }

    public function test_a_cart_key_cannot_modify_a_different_product_or_nonexistent_line(): void
    {
        $product = $this->product();
        $line = $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => 'Ripe'])->json('lines.0');
        $other = $this->product('Onions');
        foreach (['cart.update', 'cart.remove'] as $route) {
            $this->postJson(route($route), [
                'product_id' => $other->id, 'variant_index' => 0, 'key' => $line['key'], 'qty' => 99,
            ])->assertUnprocessable()->assertJsonValidationErrors('key');
            $this->postJson(route($route), [
                'product_id' => $product->id, 'variant_index' => 0, 'key' => $product->id.':0:missing', 'qty' => 99,
            ])->assertUnprocessable();
        }
        $this->assertSame(1.0, app(CartService::class)->lines()[0]['qty']);
    }

    public function test_existing_carts_without_remarks_still_load_and_update(): void
    {
        $product = $this->product();
        $this->withSession(['cart' => [$product->id.':0' => 1.5]])
            ->postJson(route('cart.update'), ['product_id' => $product->id, 'variant_index' => 0, 'qty' => 2])
            ->assertOk()->assertJsonPath('lines.0.remarks', null)->assertJsonPath('summary.total_qty', 2);
        $this->postJson(route('cart.add'), $this->addPayload($product))->assertOk()->assertJsonPath('lines.0.qty', 3);
    }

    public function test_remarks_are_saved_on_each_order_item_and_shown_safely_in_customer_and_admin_views(): void
    {
        $product = $this->product();
        $remark = '<script>alert(1)</script> Firm & fresh';
        $this->postJson(route('cart.add'), [...$this->addPayload($product), 'remarks' => $remark])->assertOk();
        $this->postJson(route('cart.add'), $this->addPayload($product))->assertOk();
        $this->get(route('checkout.index'))->assertOk()->assertSee('line.remarks', false);
        $response = $this->postJson(route('orders.store'), $this->customer())->assertOk();
        $order = Order::with('items')->firstOrFail();
        $this->assertSame([$remark, null], $order->items->pluck('remarks')->all());
        $this->assertSame(200.0, $order->total);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id, 'remarks' => $remark]);
        $this->assertStringContainsString('Remarks: '.$remark, $order->messengerText());
        $this->get($response->json('confirmation_url'))->assertOk()->assertSee(e($remark), false)->assertDontSee($remark, false);
        $this->assertSame(0, app(CartService::class)->itemCount());
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (['people', ''] as $view) {
            $response = $this->actingAs($admin)->get(route('admin.home', ['view' => $view]))
                ->assertOk()->assertSee(e($remark), false)->assertDontSee($remark, false);

            if ($view === 'people') {
                $response->assertSeeText('Juan Dela Cruz')->assertSeeText('Order #'.$order->id);
            } else {
                $response->assertDontSeeText('Juan Dela Cruz')->assertDontSeeText('Order #'.$order->id)
                    ->assertDontSeeText('1 × 1 kg')->assertSeeText('Remarks: '.$remark);
            }
        }
        $perPerson = PerPersonOrderSummary::for(DailyOrderSummary::today());
        $this->assertCount(2, $perPerson->people[0]['lines']);
        $daily = DailyOrderSummary::for(DailyOrderSummary::today());
        $this->assertSame('2 kg', $daily->lines[0]['quantity']);
        $this->assertSame($remark, $daily->lines[0]['remarks'][0]['text']);
    }

    public function test_checkout_without_remarks_saves_null_and_old_orders_still_render(): void
    {
        $this->postJson(route('cart.add'), $this->addPayload($this->product()))->assertOk();
        $this->postJson(route('orders.store'), $this->customer())->assertOk();
        $this->assertDatabaseHas('order_items', ['remarks' => null]);
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.home', ['view' => 'people']))->assertOk()->assertDontSeeText('Remarks:');
    }

    private function product(string $name = 'Tomatoes'): Product
    {
        return Product::create(['name' => $name, 'variants' => [['label' => '1 kg', 'price' => 100]]]);
    }

    /** @return array{product_id: int, items: list<array{variant_index: int, qty: int}>} */
    private function addPayload(Product $product): array
    {
        return ['product_id' => $product->id, 'items' => [['variant_index' => 0, 'qty' => 1]]];
    }

    /** @return array{full_name: string, contact_number: string, delivery_address: string} */
    private function customer(): array
    {
        return ['full_name' => 'Juan Dela Cruz', 'contact_number' => '09171234567', 'delivery_address' => 'Brgy 1'];
    }
}
