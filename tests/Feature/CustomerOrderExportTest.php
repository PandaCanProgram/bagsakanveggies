<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\DailyOrderSummary;
use Carbon\CarbonImmutable;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

#[RequiresPhpExtension('zip')]
class CustomerOrderExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_exports_use_only_selected_customers_and_include_the_three_fulfillment_forms(): void
    {
        $carrots = $this->product('Carrots');
        $okra = $this->product('Okra');
        $first = $this->order('Juan', '09171234567', [[$carrots, 'kg', 1, 100]]);
        $first->update(['delivery_fee' => 50, 'total' => 150]);
        $this->order('Juan', '0917-123-4567', [[$carrots, 'kg', 2, 100]]);
        $this->order('Maria excluded', '09281234567', [[$okra, 'kg', 4, 100]]);
        $this->order('Tomorrow excluded', '09991234567', [[$okra, 'kg', 10, 100]], '2026-11-06 00:01');
        PurchaseOrder::factory()->hasItems(1, ['particulars' => 'PO item excluded'])->create(['purchase_date' => '2026-11-05']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['admin.order-summary.export', 'admin.orders-per-person.export'] as $route) {
            $response = $this->get(route($route, ['date' => '2026-11-05', 'selection' => 1, 'people' => [$first->id]]))->assertOk();
            $parts = $this->parts($response->streamedContent());
            $book = new SimpleXMLElement($parts['xl/workbook.xml']);
            $names = array_map(fn ($sheet): string => (string) $sheet['name'], iterator_to_array($book->sheets->sheet, false));
            $this->assertSame([$route === 'admin.order-summary.export' ? 'Order summary' : 'Orders per person', 'Unified picking list', 'Packing summary', 'Packing - Juan'], $names);
            foreach (['Maria excluded', 'Tomorrow excluded', 'Okra', 'PO item excluded', 'Purchase details'] as $excluded) {
                $this->assertStringNotContainsString($excluded, implode('', $parts));
            }
            $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
            $this->assertSame(3.0, (float) $picking->sheetData->row[4]->c[1]->v);
            $this->assertSame(300.0, (float) $picking->sheetData->row[5]->c[4]->v);
            $styles = new SimpleXMLElement($parts['xl/styles.xml']);
            $priceFormat = $route === 'admin.order-summary.export' ? '165' : '0';
            foreach ([$picking->sheetData->row[4]->c[3], $picking->sheetData->row[4]->c[4], $picking->sheetData->row[5]->c[4]] as $cell) {
                $this->assertSame($priceFormat, (string) $styles->cellXfs->xf[(int) $cell['s']]['numFmtId']);
                $this->assertTrue(isset($cell->v));
            }
            $matrix = new SimpleXMLElement($parts['xl/worksheets/sheet3.xml']);
            $this->assertSame('Juan', (string) $matrix->sheetData->row[3]->c[3]->is->t);
            $this->assertSame(3.0, (float) $matrix->sheetData->row[4]->c[3]->v);
            $this->assertStringContainsString('Juan', $parts['xl/worksheets/sheet4.xml']);
            $this->assertDoesNotMatchRegularExpression('/[\x{1F300}-\x{1FAFF}]/u', implode('', $parts));
        }
    }

    public function test_customers_sharing_a_phone_can_be_selected_independently_in_every_export_sheet(): void
    {
        $pandaItem = $this->product('Panda item');
        $anthonyItem = $this->product('Anthony item');
        $panda = $this->order('Engr. Panda', '09171234567', [[$pandaItem, 'kg', 1, 100]]);
        $anthony = $this->order('anthony', '09171234567', [[$anthonyItem, 'kg', 2, 100]]);
        $this->order(' ANTHONY ', '0917-123-4567', [[$anthonyItem, 'kg', 3, 100]]);
        $this->order('anthony', '09991234567', [[$this->product('Other phone item'), 'kg', 10, 100]]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['admin.order-summary.export', 'admin.orders-per-person.export'] as $route) {
            foreach ([[$panda, 'Panda item', 'Anthony item', 1.0], [$anthony, 'Anthony item', 'Panda item', 5.0]] as [$selected, $included, $excluded, $qty]) {
                $response = $this->get(route($route, ['date' => '2026-11-05', 'selection' => 1, 'people' => [$selected->id]]))->assertOk();
                $parts = $this->parts($response->streamedContent());
                foreach ([2, 3, 4] as $sheet) {
                    $this->assertStringContainsString($included, $parts['xl/worksheets/sheet'.$sheet.'.xml']);
                }
                $this->assertStringNotContainsString($excluded, implode('', $parts));
                $this->assertStringNotContainsString('Other phone item', implode('', $parts));
                $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
                $this->assertSame($qty, (float) $picking->sheetData->row[4]->c[1]->v);
                $this->assertSame($qty * 100, (float) $picking->sheetData->row[5]->c[4]->v);
            }
        }
    }

    public function test_all_customers_need_no_po_and_the_export_respects_the_store_day(): void
    {
        $product = $this->product('Sayote');
        $this->order('Yesterday', '09000000001', [[$product, 'kg', 50, 100]], '2026-11-04 23:59');
        $this->order('Early customer', '09000000002', [[$product, 'kg', 1, 100]], '2026-11-05 00:01');
        $this->order('Late customer', '09000000003', [[$product, 'kg', 2, 100]], '2026-11-05 23:59');
        $this->order('Tomorrow', '09000000004', [[$product, 'kg', 50, 100]], '2026-11-06 00:01');
        $response = $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.order-summary.export', ['date' => '2026-11-05']))->assertDownload('order-summary-2026-11-05.xlsx');
        $parts = $this->parts($response->streamedContent());
        $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
        $this->assertSame(3.0, (float) $picking->sheetData->row[4]->c[1]->v);
        $this->assertStringContainsString('Early customer', $parts['xl/worksheets/sheet3.xml']);
        $this->assertStringContainsString('Late customer', $parts['xl/worksheets/sheet3.xml']);
        $this->assertStringNotContainsString('Yesterday', implode('', $parts));
        $this->assertStringNotContainsString('Tomorrow', implode('', $parts));
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_cancelled_orders_disappear_from_all_fulfillment_sheets_and_stale_selection_is_rejected(): void
    {
        $cancelled = $this->order('Cancelled customer', '09000000001', [[$this->product('Cancelled item'), 'kg', 2, 100]]);
        $this->order('Remaining customer', '09000000002', [[$this->product('Remaining item'), 'kg', 1, 100]]);
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->delete(route('admin.orders.destroy', $cancelled))->assertRedirect();
        $parts = $this->parts($this->get(route('admin.order-summary.export', ['date' => '2026-11-05']))->assertOk()->streamedContent());
        $this->assertStringNotContainsString('Cancelled customer', implode('', $parts));
        $this->assertStringNotContainsString('Cancelled item', implode('', $parts));
        foreach ([2, 3, 4] as $sheet) {
            $this->assertStringContainsString('Remaining item', $parts['xl/worksheets/sheet'.$sheet.'.xml']);
        }
        $this->getJson(route('admin.order-summary.export', ['date' => '2026-11-05', 'selection' => 1, 'people' => [$cancelled->id]]))
            ->assertUnprocessable();
    }

    public function test_prices_and_sizes_stay_separate_and_packing_combines_repeat_orders(): void
    {
        $product = $this->product('Carrots');
        $this->order('Juan', '09171234567', [[$product, '1 kg', 1.5, 100]]);
        $this->order('Juan', '09171234567', [[$product, '1 kg', 2, 120], [$product, '10 kg bag', 1, 700]]);
        $product->update(['name' => 'Baguio Carrots', 'variants' => [['label' => '1 kg', 'price' => 999]]]);
        $parts = $this->exportParts();
        $sheet = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
        $prices = [];
        foreach ($sheet->sheetData->row as $row) {
            if ((string) ($row->c[0]->is->t ?? '') === 'Baguio Carrots') {
                $prices[(string) $row->c[2]->is->t][] = [(float) $row->c[1]->v, (float) $row->c[3]->v, (float) $row->c[4]->v];
            }
        }
        $this->assertSame([[1.5, 100.0, 150.0], [2.0, 120.0, 240.0]], $prices['1 kg']);
        $this->assertSame([[1.0, 700.0, 700.0]], $prices['10 kg bag']);
        $this->assertSame(1090.0, (float) $sheet->sheetData->row[count($sheet->sheetData->row) - 1]->c[4]->v);
        $matrix = new SimpleXMLElement($parts['xl/worksheets/sheet3.xml']);
        $quantities = [];
        foreach ($matrix->sheetData->row as $row) {
            if ((string) ($row->c[0]->is->t ?? '') === 'Baguio Carrots') {
                $quantities[(string) $row->c[2]->is->t] = (float) $row->c[3]->v;
            }
        }
        $this->assertSame(['1 kg' => 3.5, '10 kg bag' => 1.0], $quantities);
    }

    public function test_only_per_person_opens_customer_selection_and_invalid_export_choices_are_rejected(): void
    {
        $product = $this->product('Sayote');
        $first = $this->order('Juan', '09171234567', [[$product, 'kg', 1, 100]]);
        $repeat = $this->order('Juan', '09171234567', [[$product, 'kg', 2, 100]]);
        $otherDay = $this->order('Tomorrow', '09991234567', [[$product, 'kg', 10, 100]], '2026-11-06 00:01');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (['' => 'admin.order-summary.export', 'people' => 'admin.orders-per-person.export'] as $view => $route) {
            $response = $this->get(route('admin.home', ['date' => '2026-11-05', 'view' => $view]))->assertOk();
            if ($view === 'people') {
                $response->assertSee('action="'.route($route).'"', false)
                    ->assertSee('name="people[]" value="'.$first->id.'"', false)
                    ->assertDontSee('name="people[]" value="'.$repeat->id.'"', false)->assertDontSeeText('Tomorrow');
            } else {
                $response->assertSee('href="'.e(route($route, ['date' => '2026-11-05'])).'"', false)
                    ->assertDontSee('id="person-export-dialog"', false)
                    ->assertDontSee('name="people[]"', false);
            }
            foreach ([[], ['people' => []], ['people' => [$first->id, $first->id]], ['people' => [$repeat->id]], ['people' => [$otherDay->id]], ['people' => 'all']] as $selection) {
                $this->getJson(route($route, ['date' => '2026-11-05', 'selection' => 1, ...$selection]))->assertUnprocessable();
            }
        }
    }

    public function test_all_orders_downloads_every_customer_with_their_own_packing_sheet(): void
    {
        $this->order('Engr. Panda', '09171234567', [[$this->product('Carrots'), 'kg', 1, 100]]);
        $this->order('anthony', '09171234567', [[$this->product('Okra'), 'kg', 2, 100]]);
        $response = $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.order-summary.export', ['date' => '2026-11-05']))
            ->assertDownload('order-summary-2026-11-05.xlsx');
        $parts = $this->parts($response->streamedContent());
        $matrix = new SimpleXMLElement($parts['xl/worksheets/sheet3.xml']);
        $this->assertSame('Engr. Panda', (string) $matrix->sheetData->row[3]->c[3]->is->t);
        $this->assertSame('anthony', (string) $matrix->sheetData->row[3]->c[4]->is->t);
        $this->assertSame(1.0, (float) $matrix->sheetData->row[4]->c[3]->v);
        $this->assertSame(2.0, (float) $matrix->sheetData->row[5]->c[4]->v);
        $panda = $this->assertSinglePagePacking($parts, 4, 'Engr. Panda', 1);
        $anthony = $this->assertSinglePagePacking($parts, 5, 'anthony', 1);
        $this->assertSame('Carrots', (string) $panda->sheetData->row[4]->c[0]->is->t);
        $this->assertSame('Okra', (string) $anthony->sheetData->row[4]->c[0]->is->t);
        $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
        $this->assertSame(300.0, (float) $picking->sheetData->row[6]->c[4]->v);
    }

    public function test_many_customers_have_one_long_bond_packing_page_each_with_valid_summary_links(): void
    {
        $product = $this->product('Carrots');
        for ($index = 0; $index < 6; $index++) {
            $this->order('Customer '.$index, '0900000000'.$index, [[$product, 'kg', 2, 100]]);
        }
        $parts = $this->exportParts();
        $book = new SimpleXMLElement($parts['xl/workbook.xml']);
        $this->assertCount(10, $book->sheets->sheet);
        $this->assertSame('Packing summary 2', (string) $book->sheets->sheet[3]['name']);
        foreach (range(0, 5) as $index) {
            $packing = $this->assertSinglePagePacking($parts, $index + 5, 'Customer '.$index, 1);
            $summaryName = $index < 4 ? 'Packing summary' : 'Packing summary 2';
            $column = chr(ord('D') + $index % 4);
            $this->assertSame("'".$summaryName."'!".$column.'5', (string) $packing->sheetData->row[4]->c[1]->f);
            $this->assertSame(2.0, (float) $packing->sheetData->row[4]->c[1]->v);
        }
    }

    public function test_each_packing_sheet_has_no_empty_table_and_preserves_quantity_format(): void
    {
        $carrots = $this->product('Carrots');
        $okra = $this->product('Okra');
        $this->order('First', '09000000001', [[$carrots, 'kg', 3.997, 100], [$okra, 'bag', 1, 100]]);
        $this->order('Second', '09000000002', [[$carrots, 'kg', 1, 100]]);
        $this->order('Third', '09000000003', [[$okra, 'bag', 2, 100]]);
        $okra->delete();
        $parts = $this->exportParts();
        $styles = new SimpleXMLElement($parts['xl/styles.xml']);
        foreach ([['First', 2], ['Second', 1], ['Third', 1]] as $index => [$name, $count]) {
            $packing = $this->assertSinglePagePacking($parts, $index + 4, $name, $count);
            foreach ($packing->sheetData->row as $row) {
                foreach ($row->c as $cell) {
                    if (isset($cell->v)) {
                        $style = $styles->cellXfs->xf[(int) $cell['s']];
                        $this->assertSame('center', (string) $style->alignment['horizontal']);
                        $this->assertSame('0', (string) $style['numFmtId']);
                    }
                }
            }
        }
        $this->assertStringContainsString('<v>3.997</v>', $parts['xl/worksheets/sheet4.xml']);
        $this->assertStringContainsString('Okra', $parts['xl/worksheets/sheet2.xml']);
    }

    public function test_a_long_customer_keeps_all_items_on_one_page_between_other_customers_in_both_exports(): void
    {
        $short = $this->product('Short item');
        $this->order('First hotel', '09000000001', [[$short, 'kg', 1, 100]]);
        $lines = [];
        for ($index = 0; $index < 35; $index++) {
            $lines[] = [$this->product('Hotel item '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)), 'kg', 1, 100];
        }
        $this->order('Long hotel', '09000000002', $lines);
        $this->order('Next hotel', '09000000003', [[$short, 'kg', 2, 100]]);
        foreach (['admin.order-summary.export', 'admin.orders-per-person.export'] as $route) {
            $parts = $this->exportParts($route);
            $this->assertSinglePagePacking($parts, 4, 'First hotel', 1);
            $packing = $this->assertSinglePagePacking($parts, 5, 'Long hotel', 35);
            $this->assertSinglePagePacking($parts, 6, 'Next hotel', 1);
            $items = [];
            foreach ($packing->sheetData->row as $row) {
                $value = (string) ($row->c[0]->is->t ?? '');
                if (str_starts_with($value, 'Hotel item ')) {
                    $items[] = $value;
                    $this->assertSame(1.0, (float) $row->c[1]->v);
                }
            }
            $this->assertCount(35, $items);
            $this->assertCount(35, array_unique($items));
            $this->assertSame('Hotel item 00', $items[0]);
            $this->assertSame('Hotel item 34', $items[34]);
        }
    }

    public function test_multiple_long_lists_each_have_their_own_complete_single_page(): void
    {
        foreach ([35, 40, 1] as $customer => $count) {
            $lines = [];
            for ($index = 0; $index < $count; $index++) {
                $lines[] = [$this->product('C'.$customer.' item '.str_pad((string) $index, 2, '0', STR_PAD_LEFT)), 'kg', 1, 100];
            }
            $this->order('Hotel '.$customer, '0900000000'.$customer, $lines);
        }
        $parts = $this->exportParts();
        $items = [];
        foreach ([35, 40, 1] as $customer => $count) {
            $packing = $this->assertSinglePagePacking($parts, $customer + 4, 'Hotel '.$customer, $count);
            foreach ($packing->sheetData->row as $row) {
                $value = (string) ($row->c[0]->is->t ?? '');
                if (str_starts_with($value, 'C'.$customer.' item ')) {
                    $items[] = $value;
                }
            }
        }
        $this->assertCount(76, $items);
        $this->assertCount(76, array_unique($items));
    }

    public function test_long_customer_lists_fit_one_page_without_losing_items_and_keep_text_safe(): void
    {
        $lines = [];
        for ($index = 0; $index < 35; $index++) {
            $lines[] = [$this->product('Item '.$index.' '.str_repeat('long name ', 8)), 'kg', 1, 100];
        }
        $this->order('=Customer & One', '09000000001', $lines);
        $parts = $this->exportParts();
        $packing = $this->assertSinglePagePacking($parts, 4, '=Customer & One', 35);
        $items = 0;
        foreach ($packing->sheetData->row as $row) {
            if (str_starts_with((string) ($row->c[0]->is->t ?? ''), 'Item ')) {
                $items++;
            }
            foreach ($row->c as $cell) {
                $this->assertMatchesRegularExpression('/^[ABC]\d+$/', (string) $cell['r']);
            }
        }
        $this->assertSame(35, $items);
        $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
        $this->assertSame('0', (string) $picking->pageSetup['fitToHeight']);
        $this->assertSame('inlineStr', (string) $packing->sheetData->row[1]->c[0]['t']);
        foreach ($parts as $part) {
            $this->assertTrue((new DOMDocument)->loadXML($part));
        }
    }

    public function test_both_downloads_include_remarks_with_the_correct_quantities_in_every_sheet(): void
    {
        $carrots = $this->product('Carrots');
        $cut = 'Cut small & keep <fresh>';
        $this->order('Juan', '09000000001', [
            [$carrots, 'kg', 1, 100, $cut],
            [$carrots, 'kg', 2, 100, 'Whole'],
            [$carrots, 'kg', 3, 100],
        ]);
        $this->order('Juan', '09000000001', [[$carrots, 'kg', 4, 100, $cut]]);
        $this->order('Maria', '09000000002', [[$carrots, 'kg', 6, 100, 'Whole']]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['admin.order-summary.export', 'admin.orders-per-person.export'] as $route) {
            $parts = $this->parts($this->get(route($route, ['date' => '2026-11-05']))->assertOk()->streamedContent());
            foreach ([1, 2, 3, 4] as $sheetNumber) {
                $xml = new SimpleXMLElement($parts['xl/worksheets/sheet'.$sheetNumber.'.xml']);
                $texts = array_map(fn (SimpleXMLElement $text): string => (string) $text, $xml->xpath('//*[local-name()="t"]'));
                $this->assertStringContainsString($cut, implode("\n", $texts));
                $this->assertStringContainsString('Whole', implode("\n", $texts));
            }

            $summary = new SimpleXMLElement($parts['xl/worksheets/sheet1.xml']);
            if ($route === 'admin.order-summary.export') {
                $text = implode("\n", array_map(fn (SimpleXMLElement $cell): string => (string) $cell, $summary->xpath('//*[local-name()="t"]')));
                $this->assertSame('Remarks', (string) $summary->sheetData->row[4]->c[2]->is->t);
                $this->assertSame('16 kg', (string) $summary->sheetData->row[5]->c[1]->is->t);
                $this->assertSame($cut."\nWhole", (string) $summary->sheetData->row[5]->c[2]->is->t);
                $this->assertCount(7, $summary->sheetData->row);
                foreach (['Juan', 'Maria', 'Order #', 'Remarks:'] as $excluded) {
                    $this->assertStringNotContainsString($excluded, $text);
                }
            } else {
                $lines = [];
                foreach ($summary->sheetData->row as $row) {
                    if ((string) ($row->c[0]->is->t ?? '') === 'Item') {
                        $this->assertSame('Remarks', (string) $row->c[4]->is->t);
                    } elseif ((string) ($row->c[0]->is->t ?? '') === 'Carrots') {
                        $lines[] = [(string) $row->c[2]->is->t, (string) $row->c[4]->is->t];
                    }
                }
                $this->assertSame([['5', $cut], ['2', 'Whole'], ['3', ''], ['6', 'Whole']], $lines);
            }

            $picking = new SimpleXMLElement($parts['xl/worksheets/sheet2.xml']);
            $this->assertSame('REMARKS', (string) $picking->sheetData->row[3]->c[5]->is->t);
            $quantities = [];
            foreach ($picking->sheetData->row as $row) {
                if ((string) ($row->c[0]->is->t ?? '') === 'Carrots') {
                    $quantities[(string) $row->c[5]->is->t] = (float) $row->c[1]->v;
                    $this->assertSame(100.0, (float) $row->c[3]->v);
                    $this->assertSame((float) $row->c[1]->v * 100, (float) $row->c[4]->v);
                }
            }
            $this->assertCount(3, $quantities);
            $this->assertSame(5.0, $quantities[$cut]);
            $this->assertSame(8.0, $quantities['Whole']);
            $this->assertSame(3.0, $quantities['']);
            $this->assertSame(1600.0, (float) $picking->sheetData->row[7]->c[4]->v);
            $this->assertSame('SUM(E5:E7)', (string) $picking->sheetData->row[7]->c[4]->f);
            $styles = new SimpleXMLElement($parts['xl/styles.xml']);
            $this->assertSame($route === 'admin.order-summary.export' ? '165' : '0', (string) $styles->cellXfs->xf[(int) $picking->sheetData->row[4]->c[3]['s']]['numFmtId']);

            $matrix = new SimpleXMLElement($parts['xl/worksheets/sheet3.xml']);
            $this->assertSame('REMARKS', (string) $matrix->sheetData->row[3]->c[5]->is->t);
            foreach ($matrix->sheetData->row as $row) {
                if ((string) ($row->c[0]->is->t ?? '') !== 'Carrots') {
                    continue;
                }
                $this->assertSame('SUM(D'.$row['r'].':E'.$row['r'].')', (string) $row->c[1]->f);
                if ((string) $row->c[5]->is->t === $cut) {
                    $this->assertSame(5.0, (float) $row->c[3]->v);
                    $this->assertSame('', (string) $row->c[4]->is->t);
                } elseif ((string) $row->c[5]->is->t === 'Whole') {
                    $this->assertSame(2.0, (float) $row->c[3]->v);
                    $this->assertSame(6.0, (float) $row->c[4]->v);
                }
            }

            $packing = new SimpleXMLElement($parts['xl/worksheets/sheet4.xml']);
            $this->assertSame("Carrots\nRemarks: ".$cut, (string) $packing->sheetData->row[4]->c[0]->is->t);
            $this->assertSame(5.0, (float) $packing->sheetData->row[4]->c[1]->v);
            $maria = $this->assertSinglePagePacking($parts, 5, 'Maria', 1);
            $this->assertSame("Carrots\nRemarks: Whole", (string) $maria->sheetData->row[4]->c[0]->is->t);
            $this->assertSame(6.0, (float) $maria->sheetData->row[4]->c[1]->v);
        }
    }

    public function test_remarks_respect_customer_selection_and_day_filters_in_both_downloads(): void
    {
        $product = $this->product('Carrots');
        $selected = $this->order('Selected customer', '09000000001', [[$product, 'kg', 2, 100, '0']]);
        $this->order('Excluded customer', '09000000002', [[$product, 'kg', 10, 100, 'Exclude this remark']]);
        $this->order('Selected customer', '09000000001', [[$product, 'kg', 10, 100, 'Tomorrow remark']], '2026-11-06 09:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['admin.order-summary.export', 'admin.orders-per-person.export'] as $route) {
            $parts = $this->parts($this->get(route($route, ['date' => '2026-11-05', 'selection' => 1, 'people' => [$selected->id]]))->assertOk()->streamedContent());
            $this->assertStringNotContainsString('Exclude this remark', implode('', $parts));
            $this->assertStringNotContainsString('Tomorrow remark', implode('', $parts));
            $summary = new SimpleXMLElement($parts['xl/worksheets/sheet1.xml']);
            $remarksColumn = $route === 'admin.order-summary.export' ? 'C' : 'E';
            $remarks = $summary->xpath('//*[local-name()="c" and starts-with(@r, "'.$remarksColumn.'")]/*[local-name()="is"]/*[local-name()="t" and text()="0"]');
            $this->assertCount(1, $remarks);
            foreach ([2, 3] as $sheetNumber) {
                $sheet = new SimpleXMLElement($parts['xl/worksheets/sheet'.$sheetNumber.'.xml']);
                $row = $sheet->sheetData->row[4];
                $this->assertSame(2.0, (float) $row->c[1]->v);
                $this->assertSame('0', (string) $row->c[count($row->c) - 1]->is->t);
            }
            $this->assertStringContainsString('Remarks: 0', $parts['xl/worksheets/sheet4.xml']);
        }
    }

    public function test_long_multiline_remarks_wrap_and_stay_on_one_packing_page_without_losing_data(): void
    {
        $remarks = '=Keep <fresh> & dry'."\n".str_repeat('x', 480);
        $this->order('Juan', '09000000001', [
            [$this->product('Carrots'), 'kg', 1, 100, $remarks],
            [$this->product('Okra'), 'kg', 2, 100, $remarks],
        ]);
        $parts = $this->exportParts();
        foreach ([1, 2, 3, 4] as $sheetNumber) {
            $sheet = new SimpleXMLElement($parts['xl/worksheets/sheet'.$sheetNumber.'.xml']);
            $remarkRows = 0;
            foreach ($sheet->sheetData->row as $row) {
                foreach ($row->c as $cell) {
                    if (str_contains((string) ($cell->is->t ?? ''), $remarks)) {
                        $remarkRows++;
                        $this->assertSame('inlineStr', (string) $cell['t']);
                        $this->assertFalse(isset($cell->f));
                        $this->assertGreaterThan(24, (float) $row['ht']);
                        $this->assertLessThanOrEqual(409, (float) $row['ht']);
                    }
                }
            }
            $this->assertSame(2, $remarkRows);
        }
        $packing = $this->assertSinglePagePacking($parts, 4, 'Juan', 2);
        foreach ($packing->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $this->assertMatchesRegularExpression('/^[ABC]\d+$/', (string) $cell['r']);
                if (isset($cell->f)) {
                    $this->assertStringStartsWith("'Packing summary'!D", (string) $cell->f);
                }
            }
        }
        foreach ($parts as $part) {
            $this->assertTrue((new DOMDocument)->loadXML($part));
        }
    }

    public function test_long_duplicate_and_special_customer_names_have_distinct_valid_packing_tabs_and_print_areas(): void
    {
        $prefix = "O'Brien / [Client]: ".str_repeat('Shared name ', 4);
        $names = [$prefix.'First', $prefix.'Second', $prefix.'First'];
        $product = $this->product('Carrots');
        foreach ($names as $index => $name) {
            $this->order($name, '0900000000'.$index, [[$product, 'kg', $index + 1, 100]]);
        }

        $parts = $this->exportParts();
        $book = new SimpleXMLElement($parts['xl/workbook.xml']);
        $tabNames = [];
        foreach ($names as $index => $name) {
            $packing = $this->assertSinglePagePacking($parts, $index + 4, $name, 1);
            $tabName = (string) $book->sheets->sheet[$index + 3]['name'];
            $this->assertLessThanOrEqual(31, mb_strlen($tabName));
            foreach (['\\', '/', '?', '*', '[', ']', ':'] as $invalid) {
                $this->assertStringNotContainsString($invalid, $tabName);
            }
            $tabNames[] = $tabName;
            $this->assertSame((float) $index + 1, (float) $packing->sheetData->row[4]->c[1]->v);
            $this->assertSame('inlineStr', (string) $packing->sheetData->row[1]->c[0]['t']);
        }
        $this->assertCount(3, array_unique($tabNames));
        foreach ($parts as $part) {
            $this->assertTrue((new DOMDocument)->loadXML($part));
        }
    }

    /** @param array<string, string> $parts */
    private function assertSinglePagePacking(array $parts, int $sheetNumber, string $customer, int $itemCount): SimpleXMLElement
    {
        $packing = new SimpleXMLElement($parts['xl/worksheets/sheet'.$sheetNumber.'.xml']);
        $this->assertSame('PACKING LIST', (string) $packing->sheetData->row[0]->c[0]->is->t);
        $this->assertSame($customer, (string) $packing->sheetData->row[1]->c[0]->is->t);
        $this->assertSame('November 5, 2026', (string) $packing->sheetData->row[2]->c[0]->is->t);
        $this->assertSame('14', (string) $packing->pageSetup['paperSize']);
        $this->assertSame('portrait', (string) $packing->pageSetup['orientation']);
        $this->assertSame('1', (string) $packing->sheetPr->pageSetUpPr['fitToPage']);
        $this->assertSame('1', (string) $packing->pageSetup['fitToWidth']);
        $this->assertSame('1', (string) $packing->pageSetup['fitToHeight']);
        $this->assertFalse(isset($packing->pageSetup['scale']));
        $this->assertFalse(isset($packing->rowBreaks));
        $this->assertCount($itemCount + 4, $packing->sheetData->row);
        $this->assertCount(3, $packing->cols->col);
        $this->assertStringNotContainsString('(continued)', $parts['xl/worksheets/sheet'.$sheetNumber.'.xml']);
        foreach ($packing->sheetData->row as $row) {
            $this->assertGreaterThan(0, count($row->c));
            foreach ($row->c as $cell) {
                $this->assertMatchesRegularExpression('/^[ABC]\d+$/', (string) $cell['r']);
            }
        }

        $book = new SimpleXMLElement($parts['xl/workbook.xml']);
        $sheetName = (string) $book->sheets->sheet[$sheetNumber - 1]['name'];
        $this->assertStringStartsWith('Packing - ', $sheetName);
        $areas = [];
        foreach ($book->definedNames->definedName as $name) {
            if ((string) $name['name'] === '_xlnm.Print_Area' && (int) $name['localSheetId'] === $sheetNumber - 1) {
                $areas[] = (string) $name;
            }
        }
        $this->assertSame(["'".str_replace("'", "''", $sheetName)."'!\$A\$1:\$C\$".($itemCount + 4)], $areas);

        return $packing;
    }

    /** @return array<string, string> */
    private function exportParts(string $exportRoute = 'admin.orders-per-person.export'): array
    {
        return $this->parts($this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route($exportRoute, ['date' => '2026-11-05']))->assertOk()->streamedContent());
    }

    private function product(string $name): Product
    {
        return Product::create(['name' => $name, 'variants' => [['label' => '1 kg', 'price' => 100]]]);
    }

    /** @param list<array{0: Product, 1: string, 2: float|int, 3: int, 4?: string|null}> $lines */
    private function order(string $name, string $phone, array $lines, string $time = '2026-11-05 09:00'): Order
    {
        $total = array_sum(array_map(fn (array $line): float => round($line[2] * $line[3], 2), $lines));
        $createdAt = CarbonImmutable::parse($time, DailyOrderSummary::TIMEZONE)->setTimezone(config('app.timezone'));
        $order = Order::create([
            'full_name' => $name, 'contact_number' => $phone, 'delivery_address' => 'Test address',
            'payment_method' => 'GCash', 'subtotal' => $total, 'delivery_fee' => 0, 'total' => $total,
        ]);
        $order->forceFill(['created_at' => $createdAt])->save();
        foreach ($lines as $line) {
            [$product, $size, $quantity, $price] = $line;
            $order->items()->create([
                'product_id' => $product->id, 'product_name' => $product->name, 'variant_label' => $size,
                'qty' => $quantity, 'unit_price' => $price, 'line_total' => round($quantity * $price, 2),
                'remarks' => $line[4] ?? null,
            ]);
        }

        return $order;
    }

    /** @return array<string, string> */
    private function parts(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'customer-export');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $parts[$zip->getNameIndex($index)] = $zip->getFromIndex($index);
        }
        $zip->close();
        unlink($path);

        return $parts;
    }
}
