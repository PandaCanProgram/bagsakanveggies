<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    /**
     * @param  list<string>  $sizes
     */
    protected function makeProduct(string $name, array $sizes = ['10 kg bag', '1 kg']): Product
    {
        return Product::create([
            'name' => $name,
            'variants' => array_map(fn (string $size) => ['label' => $size, 'price' => 100], $sizes),
        ]);
    }

    /**
     * Place an order at the given Manila time, the way checkout saves it: every size costs ₱100.
     *
     * @param  list<array{0: Product, 1: string, 2: int|float}>  $lines  [product, size, qty] per line.
     * @param  array<string, string>  $customer  Name, number or address to use instead of Juan's.
     */
    protected function placeOrder(string $manilaTime, array $lines, array $customer = []): Order
    {
        $this->travelTo(CarbonImmutable::parse($manilaTime, 'Asia/Manila'));
        $total = array_sum(array_map(fn (array $line) => 100 * $line[2], $lines));

        $order = Order::create([
            'full_name' => 'Juan Dela Cruz',
            'contact_number' => '09171234567',
            'delivery_address' => 'Brgy 1',
            ...$customer,
            'payment_method' => 'GCash (via Messenger)',
            'subtotal' => $total,
            'delivery_fee' => 0,
            'total' => $total,
        ]);

        foreach ($lines as [$product, $size, $qty]) {
            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'variant_label' => $size,
                'unit_price' => 100,
                'qty' => $qty,
                'line_total' => 100 * $qty,
            ]);
        }

        $this->travelBack();

        return $order;
    }

    /**
     * The text of each row in the first sheet of an .xlsx file.
     *
     * @return list<list<string>>
     */
    protected function sheetRows(string $xlsx): array
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx);

        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = new SimpleXMLElement($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($path);

        $rows = [];

        foreach ($sheet->sheetData->row as $row) {
            $cells = [];

            foreach ($row->c as $cell) {
                $cells[] = (string) $cell->is->t;
            }

            $rows[] = $cells;
        }

        return $rows;
    }

    public function test_guests_are_sent_to_sign_in_instead_of_seeing_the_dashboard(): void
    {
        $this->get(route('admin.home'))->assertRedirect(route('admin.login'));
    }

    public function test_guests_cannot_download_the_order_summary(): void
    {
        $this->get(route('admin.order-summary.export'))->assertRedirect(route('admin.login'));
    }

    public function test_guests_cannot_download_the_orders_per_person(): void
    {
        $this->get(route('admin.orders-per-person.export'))->assertRedirect(route('admin.login'));
    }

    public function test_dashboard_adds_up_the_days_orders_per_product(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $repolyo = $this->makeProduct('Repolyo');
        $broccoli = $this->makeProduct('Broccoli');
        $calamansi = $this->makeProduct('Calamansi');
        $whiteOnions = $this->makeProduct('White Onions');
        $redOnions = $this->makeProduct('Red Onions');
        $this->placeOrder('2026-10-01 08:15', [[$sayote, '1 kg', 1], [$repolyo, '1 kg', 1], [$calamansi, '1 kg', 1]]);
        $this->placeOrder('2026-10-01 11:40', [[$sayote, '1 kg', 1], [$broccoli, '1 kg', 1], [$whiteOnions, '1 kg', 2]]);
        $this->placeOrder('2026-10-01 19:05', [[$sayote, '1 kg', 1], [$calamansi, '1 kg', 1], [$redOnions, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder([
            'October 1, 2026',
            'Orders received: 3',
            'Broccoli', '1 kg',
            'Calamansi', '2 kg',
            'Red Onions', '1 kg',
            'Repolyo', '1 kg',
            'Sayote', '3 kg',
            'White Onions', '2 kg',
            'TOTAL', '10 kg',
        ]);
    }

    public function test_each_product_shows_its_veggie_or_fruit_emoji(): void
    {
        $carrots = $this->makeProduct('Fresh Carrots');
        $orange = $this->makeProduct('Orange', ['1 piece']);
        $this->placeOrder('2026-10-01 08:00', [[$carrots, '1 kg', 1], [$orange, '1 piece', 2]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['🥕 Fresh Carrots', '1 kg', '🍊 Orange', '2 pcs']);
    }

    public function test_bags_and_gram_sizes_are_added_up_in_kilos(): void
    {
        $carrots = $this->makeProduct('Fresh Carrots');
        $siliLabuyo = $this->makeProduct('Fresh Sili Labuyo', ['10 kg bag', '1 kg', '100 grams']);
        $this->placeOrder('2026-10-01 08:00', [[$carrots, '10 kg bag', 4], [$carrots, '1 kg', 1.5]]);
        $this->placeOrder('2026-10-01 09:00', [[$carrots, '10 kg bag', 2], [$siliLabuyo, '100 grams', 3]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['Fresh Carrots', '61.5 kg', 'Fresh Sili Labuyo', '0.3 kg', 'TOTAL', '61.8 kg']);
    }

    public function test_pieces_are_counted_apart_from_kilos(): void
    {
        $orange = $this->makeProduct('Orange', ['1 piece']);
        $fujiApples = $this->makeProduct('Fuji Apples', ['1 piece']);
        $carrots = $this->makeProduct('Fresh Carrots');
        $this->placeOrder('2026-10-01 08:00', [[$orange, '1 piece', 3], [$fujiApples, '1 piece', 1], [$carrots, '1 kg', 2]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['Fresh Carrots', '2 kg', 'Fuji Apples', '1 pc', 'Orange', '3 pcs', 'TOTAL', '2 kg + 4 pcs']);
    }

    /**
     * Orders are saved in UTC: 7:00 AM Oct 1 Manila is still Sep 30 in UTC, and 12:30 AM Oct 2 is Oct 1.
     */
    public function test_a_day_runs_from_midnight_to_midnight_manila_time(): void
    {
        $okra = $this->makeProduct('Fresh Okra');
        $sayote = $this->makeProduct('Fresh Sayote');
        $this->placeOrder('2026-10-01 07:00', [[$okra, '1 kg', 1]]);
        $this->placeOrder('2026-10-02 00:30', [[$sayote, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['Orders received: 1', 'Fresh Okra'])
            ->assertDontSeeText('Fresh Sayote');
    }

    public function test_dashboard_shows_today_in_manila_when_no_day_is_picked(): void
    {
        $carrots = $this->makeProduct('Fresh Carrots');
        $this->placeOrder('2026-10-01 18:00', [[$carrots, '1 kg', 5]]);
        $this->placeOrder('2026-10-02 06:30', [[$carrots, '1 kg', 2]]);
        $this->travelTo(CarbonImmutable::parse('2026-10-02 07:00', 'Asia/Manila'));

        $response = $this->actingAs($this->admin)->get(route('admin.home'));

        $response->assertSeeTextInOrder(['October 2, 2026', 'Today', 'Orders received: 1', 'Fresh Carrots', '2 kg']);
    }

    public function test_a_product_renamed_during_the_day_stays_on_one_line(): void
    {
        $carrots = $this->makeProduct('Fresh Carrots');
        $this->placeOrder('2026-10-01 08:00', [[$carrots, '1 kg', 1]]);
        $carrots->update(['name' => 'Baguio Carrots']);
        $this->placeOrder('2026-10-01 09:00', [[$carrots, '1 kg', 2]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['Baguio Carrots', '3 kg'])
            ->assertDontSeeText('Fresh Carrots');
    }

    public function test_deleted_products_still_show_under_the_name_they_were_ordered_by(): void
    {
        $okra = $this->makeProduct('Fresh Okra');
        $this->placeOrder('2026-10-01 08:00', [[$okra, '1 kg', 1.5]]);
        $okra->delete();

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeTextInOrder(['Fresh Okra', '1.5 kg']);
    }

    public function test_a_day_without_orders_says_so_and_offers_nothing_to_download(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSeeText('No orders on this day')
            ->assertDontSeeText('Download Excel');
    }

    public function test_product_names_are_escaped_on_the_dashboard(): void
    {
        $product = $this->makeProduct('Okra <script>alert(1)</script>');
        $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01']));

        $response->assertSee('Okra &lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_an_invalid_date_shows_a_message_instead_of_a_summary(): void
    {
        $response = $this->actingAs($this->admin)
            ->from(route('admin.home'))
            ->followingRedirects()
            ->get(route('admin.home', ['date' => '2026-02-30']));

        $response->assertSeeText('Pick a day from the calendar.');
    }

    public function test_per_person_view_lists_what_each_person_ordered_and_owes(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $carrots = $this->makeProduct('Fresh Carrots');
        $orange = $this->makeProduct('Orange', ['1 piece']);
        $this->placeOrder('2026-10-01 08:15', [[$sayote, '1 kg', 1.5], [$carrots, '10 kg bag', 2]]);
        $this->placeOrder('2026-10-01 11:40', [[$orange, '1 piece', 3]], [
            'full_name' => 'Maria Santos',
            'contact_number' => '09281112222',
            'delivery_address' => 'Purok 5, Brgy San Jose',
        ]);
        $this->placeOrder('2026-10-02 00:30', [[$sayote, '1 kg', 1]], ['full_name' => 'Pedro Next Day', 'contact_number' => '09993334444']);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']));

        $response->assertOk()
            ->assertSeeTextInOrder([
                'Orders per person',
                'October 1, 2026',
                'Orders received: 2 from 2 people',
                '1. Juan Dela Cruz', '09171234567', 'Brgy 1', 'Order #1 · 8:15 AM',
                '🥕 Fresh Carrots', '10 kg bag', '2', '₱200',
                '🍐 Sayote', '1 kg', '1.5', '₱150',
                'TOTAL', '₱350',
                '2. Maria Santos', '09281112222', 'Purok 5, Brgy San Jose', 'Order #2 · 11:40 AM',
                '🍊 Orange', '1 piece', '3', '₱300',
                'TOTAL', '₱300',
                'TOTAL FOR THE DAY', '₱650',
            ])
            ->assertDontSeeText('Pedro Next Day')
            ->assertDontSeeText('Total Qty Ordered');
    }

    public function test_only_the_per_person_view_has_a_cancel_button_for_each_individual_order(): void
    {
        $product = $this->makeProduct('Sayote');
        $first = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $second = $this->placeOrder('2026-10-01 13:30', [[$product, '1 kg', 2]]);
        $tomorrow = $this->placeOrder('2026-10-02 08:00', [[$product, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertOk()
            ->assertSee('action="'.route('admin.orders.destroy', $first).'"', false)
            ->assertSee('action="'.route('admin.orders.destroy', $second).'"', false)
            ->assertDontSee('action="'.route('admin.orders.destroy', $tomorrow).'"', false)
            ->assertSee('name="_method" value="DELETE"', false)
            ->assertSeeText('Cancel order')
            ->assertSee('onsubmit="return confirm(', false)
            ->assertSee('This permanently deletes this order and its items. This cannot be undone.', false);

        $this->assertSame(2, substr_count($response->getContent(), 'class="a-order-cancel"'));
        $this->get(route('admin.home', ['date' => '2026-10-01']))
            ->assertDontSeeText('Cancel order');
    }

    public function test_admin_cancels_only_the_selected_order_and_its_items_and_totals_are_recalculated(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $okra = $this->makeProduct('Okra');
        $cancelled = $this->placeOrder('2026-10-01 08:00', [[$okra, '1 kg', 2], [$sayote, '1 kg', 1]]);
        $repeat = $this->placeOrder('2026-10-01 13:30', [[$sayote, '1 kg', 3]]);
        $other = $this->placeOrder('2026-10-01 14:00', [[$sayote, '1 kg', 1]], [
            'full_name' => 'Maria Santos', 'contact_number' => '09281112222',
        ]);
        $nextDay = $this->placeOrder('2026-10-02 08:00', [[$sayote, '1 kg', 1]]);
        $itemIds = $cancelled->items()->pluck('id');

        $this->actingAs($this->admin)->delete(route('admin.orders.destroy', $cancelled))
            ->assertRedirect(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertSessionHas('status', "Order #{$cancelled->id} has been cancelled and permanently deleted.");

        $this->assertDatabaseMissing('orders', ['id' => $cancelled->id]);
        foreach ($itemIds as $itemId) {
            $this->assertDatabaseMissing('order_items', ['id' => $itemId]);
        }
        foreach ([$repeat, $other, $nextDay] as $remaining) {
            $this->assertDatabaseHas('orders', ['id' => $remaining->id]);
            $this->assertDatabaseHas('order_items', ['order_id' => $remaining->id]);
        }
        $this->assertDatabaseCount('products', 2);
        $this->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertSeeText('Orders received: 2 from 2 people')
            ->assertSeeText('Maria Santos')
            ->assertDontSeeText('Okra')
            ->assertSeeTextInOrder(['TOTAL FOR THE DAY', '₱400']);
        $this->get(route('admin.home', ['date' => '2026-10-01']))
            ->assertSeeText('Orders received: 2')
            ->assertDontSeeText('Okra')
            ->assertSeeText('4 kg');
    }

    public function test_cancelling_the_last_order_shows_the_empty_day_and_repeated_deletion_is_not_found(): void
    {
        $product = $this->makeProduct('Sayote');
        $order = $this->placeOrder('2026-10-01 00:05', [[$product, '1 kg', 1]]);
        $url = route('admin.orders.destroy', $order);

        $this->actingAs($this->admin)->delete($url)
            ->assertRedirect(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']));
        $this->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertSeeText('No orders on this day')
            ->assertDontSeeText('Cancel order')
            ->assertDontSeeText('Download Excel');
        $this->delete($url)->assertNotFound();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_guests_and_non_admin_accounts_cannot_cancel_orders(): void
    {
        $product = $this->makeProduct('Sayote');
        $order = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $url = route('admin.orders.destroy', $order);

        $this->delete($url)->assertRedirect(route('admin.login'));
        $purchaser = User::factory()->purchaser()->create();
        $this->actingAs($purchaser, 'purchaser')->delete($url)->assertRedirect(route('admin.login'));
        $this->actingAs($purchaser, 'web')->delete($url)->assertForbidden();
        $this->actingAs(User::factory()->create(), 'web')->delete($url)->assertForbidden();

        $this->assertDatabaseHas('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('order_items', ['order_id' => $order->id]);
    }

    #[RequiresPhpExtension('zip')]
    public function test_cancelled_orders_are_removed_from_both_dashboard_excel_exports(): void
    {
        $okra = $this->makeProduct('Okra');
        $sayote = $this->makeProduct('Sayote');
        $cancelled = $this->placeOrder('2026-10-01 08:00', [[$okra, '1 kg', 2]]);
        $this->placeOrder('2026-10-01 09:00', [[$sayote, '1 kg', 1]]);

        $this->actingAs($this->admin)->delete(route('admin.orders.destroy', $cancelled))->assertRedirect();

        $summary = $this->get(route('admin.order-summary.export', ['date' => '2026-10-01']))->assertOk();
        $rows = $this->sheetRows($summary->streamedContent());
        $this->assertContains(['Orders received: 1'], $rows);
        $this->assertContains(['Sayote', '1 kg', ''], $rows);
        $this->assertStringNotContainsString('Okra', json_encode($rows));

        $people = $this->get(route('admin.orders-per-person.export', ['date' => '2026-10-01']))->assertOk();
        $rows = $this->sheetRows($people->streamedContent());
        $this->assertContains(['Orders received: 1 from 1 person'], $rows);
        $this->assertSame(['TOTAL FOR THE DAY', '', '', '₱100', ''], end($rows));
        $this->assertStringNotContainsString('Okra', json_encode($rows));
    }

    public function test_orders_from_the_same_name_and_number_are_packed_as_one_person(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $okra = $this->makeProduct('Fresh Okra');
        $this->placeOrder('2026-10-01 08:00', [[$sayote, '1 kg', 1]], ['full_name' => 'Juan Dela Cruz']);
        $this->placeOrder('2026-10-01 13:30', [[$sayote, '1 kg', 2], [$okra, '1 kg', 1]], ['full_name' => 'juan  dela cruz']);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']));

        $response->assertSeeTextInOrder([
            'Orders received: 2 from 1 person',
            '1. Juan Dela Cruz',
            'Order #1 · 8:00 AM', 'Order #2 · 1:30 PM',
            'Fresh Okra', '1 kg', '1', '₱100',
            'Sayote', '1 kg', '3', '₱300',
            'TOTAL', '₱400',
        ])->assertDontSeeText('juan dela cruz')->assertDontSeeText('2. ');
    }

    public function test_different_names_sharing_a_phone_number_have_separate_cards_and_export_checkboxes(): void
    {
        $product = $this->makeProduct('Sayote');
        $panda = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]], ['full_name' => 'Engr. Panda']);
        $anthony = $this->placeOrder('2026-10-01 09:00', [[$product, '1 kg', 2]], ['full_name' => 'anthony']);
        $repeat = $this->placeOrder('2026-10-01 10:00', [[$product, '1 kg', 3]], [
            'full_name' => '  ANTHONY  ', 'contact_number' => '0917-123-4567',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertOk()->assertSeeText('Orders received: 3 from 2 people')
            ->assertSeeText('1. Engr. Panda')->assertSeeText('2. anthony')
            ->assertSee('name="people[]" value="'.$panda->id.'"', false)
            ->assertSee('name="people[]" value="'.$anthony->id.'"', false)
            ->assertDontSee('name="people[]" value="'.$repeat->id.'"', false)
            ->assertDontSeeText('Engr. Panda / anthony');

        $this->assertSame(2, substr_count($response->getContent(), 'name="people[]"'));
    }

    public function test_switching_views_and_days_keeps_the_other_choice(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-02 09:00', 'Asia/Manila'));

        $this->actingAs($this->admin)
            ->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertSee('href="'.e(route('admin.home', ['date' => '2026-09-30', 'view' => 'people'])).'"', false)
            ->assertSee('href="'.e(route('admin.home', ['date' => '2026-10-02', 'view' => 'people'])).'"', false)
            ->assertSee('href="'.e(route('admin.home', ['date' => '2026-10-01'])).'"', false)
            ->assertSee('<input type="hidden" name="view" value="people">', false);

        // On today the switch leaves the date out, so a page left open still shows "today" tomorrow.
        $this->actingAs($this->admin)
            ->get(route('admin.home'))
            ->assertSee('href="'.e(route('admin.home', ['view' => 'people'])).'"', false)
            ->assertDontSee('name="view"', false);
    }

    public function test_per_person_view_on_a_day_without_orders_says_so(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']));

        $response->assertSeeText('No orders on this day')
            ->assertDontSeeText('Download Excel')
            ->assertDontSeeText('TOTAL FOR THE DAY');
    }

    public function test_customer_details_are_escaped_on_the_per_person_view(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $this->placeOrder('2026-10-01 08:00', [[$sayote, '1 kg', 1]], [
            'full_name' => '<script>alert(1)</script>',
            'delivery_address' => '<img src=x onerror=alert(2)>',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']));

        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x', false);
    }

    public function test_per_person_download_opens_a_checklist_for_only_the_displayed_day(): void
    {
        $product = $this->makeProduct('Sayote');
        $juan = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $repeat = $this->placeOrder('2026-10-01 09:00', [[$product, '1 kg', 1]], ['contact_number' => '0917-123-4567']);
        $maria = $this->placeOrder('2026-10-01 10:00', [[$product, '1 kg', 1]], [
            'full_name' => 'Maria Santos', 'contact_number' => '09281112222',
        ]);
        $tomorrow = $this->placeOrder('2026-10-02 08:00', [[$product, '1 kg', 1]], [
            'full_name' => 'Next Day Customer', 'contact_number' => '09991112222',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.home', ['date' => '2026-10-01', 'view' => 'people']))
            ->assertOk()->assertSee('id="person-export-dialog"', false)
            ->assertSeeText('Choose people to export')->assertSeeText('Select all')
            ->assertSee('name="date" value="2026-10-01"', false)
            ->assertSee('name="people[]" value="'.$juan->id.'"', false)
            ->assertSee('name="people[]" value="'.$maria->id.'"', false)
            ->assertDontSee('name="people[]" value="'.$repeat->id.'"', false)
            ->assertDontSee('name="people[]" value="'.$tomorrow->id.'"', false)
            ->assertDontSeeText('Next Day Customer');

        $this->assertSame(2, substr_count($response->getContent(), 'name="people[]"'));
        $this->get(route('admin.home', ['date' => '2026-10-01']))
            ->assertDontSee('id="person-export-dialog"', false)
            ->assertSee('href="'.e(route('admin.order-summary.export', ['date' => '2026-10-01'])).'"', false);
    }

    #[RequiresPhpExtension('zip')]
    public function test_selected_person_export_includes_all_their_orders_and_only_their_totals(): void
    {
        $product = $this->makeProduct('Sayote');
        $juan = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $juan->update(['delivery_fee' => 50, 'total' => 150]);
        $this->placeOrder('2026-10-01 09:00', [[$product, '1 kg', 2]], ['contact_number' => '0917-123-4567']);
        $this->placeOrder('2026-10-01 10:00', [[$product, '1 kg', 4]], [
            'full_name' => 'Juan Dela Cruz', 'contact_number' => '09281112222', 'delivery_address' => 'Other Address',
        ]);
        $this->placeOrder('2026-10-02 08:00', [[$product, '1 kg', 10]]);

        $response = $this->actingAs($this->admin)->get(route('admin.orders-per-person.export', [
            'date' => '2026-10-01', 'selection' => 1, 'people' => [$juan->id],
        ]))->assertDownload('orders-per-person-2026-10-01.xlsx');

        $rows = $this->sheetRows($response->streamedContent());
        $this->assertSame(['Orders received: 2 from 1 person'], $rows[2]);
        $this->assertContains(['1. Juan Dela Cruz'], $rows);
        $this->assertContains(['Sayote', '1 kg', '3', '₱300', ''], $rows);
        $this->assertContains(['Delivery fee', '', '', '₱50', ''], $rows);
        $this->assertSame(['TOTAL FOR SELECTED PEOPLE', '', '', '₱350', ''], end($rows));
        $this->assertStringNotContainsString('09281112222', json_encode($rows));
        $this->assertStringNotContainsString('Other Address', json_encode($rows));
    }

    #[RequiresPhpExtension('zip')]
    public function test_selecting_multiple_people_preserves_their_order_and_recalculates_counts(): void
    {
        $product = $this->makeProduct('Sayote');
        $juan = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $maria = $this->placeOrder('2026-10-01 09:00', [[$product, '1 kg', 2]], [
            'full_name' => 'Maria Santos', 'contact_number' => '09281112222',
        ]);
        $this->placeOrder('2026-10-01 10:00', [[$product, '1 kg', 4]], [
            'full_name' => 'Pedro Santos', 'contact_number' => '09991112222',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.orders-per-person.export', [
            'date' => '2026-10-01', 'selection' => 1, 'people' => [$maria->id, $juan->id],
        ]))->assertOk();

        $rows = $this->sheetRows($response->streamedContent());
        $this->assertSame(['Orders received: 2 from 2 people'], $rows[2]);
        $this->assertSame(['1. Juan Dela Cruz'], $rows[4]);
        $this->assertContains(['2. Maria Santos'], $rows);
        $this->assertSame(['TOTAL FOR SELECTED PEOPLE', '', '', '₱300', ''], end($rows));
        $this->assertStringNotContainsString('Pedro Santos', json_encode($rows));
    }

    public function test_person_selection_rejects_empty_invalid_and_other_day_choices(): void
    {
        $product = $this->makeProduct('Sayote');
        $juan = $this->placeOrder('2026-10-01 08:00', [[$product, '1 kg', 1]]);
        $tomorrow = $this->placeOrder('2026-10-02 08:00', [[$product, '1 kg', 1]]);
        $this->actingAs($this->admin);

        foreach ([
            ['selection' => 1],
            ['selection' => 1, 'people' => []],
            ['selection' => 1, 'people' => [$tomorrow->id]],
            ['selection' => 1, 'people' => [$juan->id, $juan->id]],
            ['selection' => 1, 'people' => 'all'],
            ['selection' => 1, 'people' => ['invalid']],
        ] as $query) {
            $this->getJson(route('admin.orders-per-person.export', ['date' => '2026-10-01', ...$query]))
                ->assertUnprocessable();
        }
    }

    #[RequiresPhpExtension('zip')]
    public function test_orders_per_person_download_as_an_excel_sheet_laid_out_like_the_dashboard(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $carrots = $this->makeProduct('Fresh Carrots');
        $this->placeOrder('2026-10-01 08:00', [[$sayote, '1 kg', 2], [$carrots, '10 kg bag', 1]]);
        $this->placeOrder('2026-10-01 10:00', [[$sayote, '1 kg', 0.5]], [
            'full_name' => 'Maria Santos',
            'contact_number' => '09281112222',
            'delivery_address' => 'Purok 5',
        ]);
        $this->placeOrder('2026-10-01 16:45', [[$carrots, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)->get(route('admin.orders-per-person.export', ['date' => '2026-10-01']));

        $response->assertDownload('orders-per-person-2026-10-01.xlsx')
            ->assertHeader('Content-Type', SimpleXlsx::MIME_TYPE);
        $this->assertSame([
            ['ORDERS PER PERSON'],
            ['October 1, 2026'],
            ['Orders received: 3 from 2 people'],
            [],
            ['1. Juan Dela Cruz'],
            ['CP or Viber: 09171234567'],
            ['Address: Brgy 1'],
            ['Orders: #1 (8:00 AM), #3 (4:45 PM)'],
            ['Item', 'Size', 'Qty', 'Amount', 'Remarks'],
            ['Fresh Carrots', '10 kg bag', '1', '₱100', ''],
            ['Fresh Carrots', '1 kg', '1', '₱100', ''],
            ['Sayote', '1 kg', '2', '₱200', ''],
            ['TOTAL', '', '', '₱400', ''],
            [],
            ['2. Maria Santos'],
            ['CP or Viber: 09281112222'],
            ['Address: Purok 5'],
            ['Order: #2 (10:00 AM)'],
            ['Item', 'Size', 'Qty', 'Amount', 'Remarks'],
            ['Sayote', '1 kg', '0.5', '₱50', ''],
            ['TOTAL', '', '', '₱50', ''],
            [],
            ['TOTAL FOR THE DAY', '', '', '₱450', ''],
        ], $this->sheetRows($response->streamedContent()));
    }

    #[RequiresPhpExtension('zip')]
    public function test_order_summary_downloads_as_an_excel_sheet_laid_out_like_the_dashboard(): void
    {
        $sayote = $this->makeProduct('Sayote');
        $carrots = $this->makeProduct('Fresh Carrots');
        $this->placeOrder('2026-10-01 08:00', [[$sayote, '1 kg', 2], [$carrots, '10 kg bag', 1]]);
        $this->placeOrder('2026-10-01 10:00', [[$sayote, '1 kg', 1]]);

        $response = $this->actingAs($this->admin)->get(route('admin.order-summary.export', ['date' => '2026-10-01']));

        $response->assertDownload('order-summary-2026-10-01.xlsx')
            ->assertHeader('Content-Type', SimpleXlsx::MIME_TYPE);
        $this->assertSame([
            ['DAILY ORDER SUMMARY'],
            ['October 1, 2026'],
            ['Orders received: 2'],
            [],
            ['Product', 'Total Qty Ordered', 'Remarks'],
            ['Fresh Carrots', '10 kg', ''],
            ['Sayote', '3 kg', ''],
            ['TOTAL', '13 kg', ''],
        ], $this->sheetRows($response->streamedContent()));
    }
}
