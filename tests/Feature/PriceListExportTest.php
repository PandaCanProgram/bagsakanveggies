<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

class PriceListExportTest extends TestCase
{
    use RefreshDatabase;

    #[RequiresPhpExtension('zip')]
    public function test_admin_downloads_an_alphabetical_price_list_for_the_selected_category(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 00:15', 'Asia/Manila'));
        $this->product('Zucchini');
        $carrots = $this->product('carrots');
        $this->product('Apples')->update(['category' => Product::CATEGORY_FRUIT]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->patch(route('admin.products.prices.update'), ['prices' => [$carrots->id => [0 => 125]]])->assertRedirect();
        $url = route('admin.products.print.excel', ['category' => 'vegetable']);
        $this->get(route('admin.products.print'))->assertOk()->assertSee($url)->assertSeeText('Download Excel');
        $response = $this->get($url)->assertDownload('price-list-vegetables-2026-11-11.xlsx')
            ->assertHeader('Content-Type', SimpleXlsx::MIME_TYPE);
        $path = tempnam(sys_get_temp_dir(), 'price-list');
        file_put_contents($path, $response->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        try {
            $sheet = new SimpleXMLElement($zip->getFromName('xl/worksheets/sheet1.xml'));
            $styles = new SimpleXMLElement($zip->getFromName('xl/styles.xml'));
        } finally {
            $zip->close();
            unlink($path);
        }

        $rows = $sheet->sheetData->row;
        $values = array_map(fn (SimpleXMLElement $row): array => array_map(
            fn (SimpleXMLElement $cell): string => (string) ($cell->v ?? $cell->is->t),
            iterator_to_array($row->c, false),
        ), iterator_to_array($rows, false));
        $this->assertSame([
            ['Item name', 'Unit', 'Current price', 'Previous price', 'Last price update'],
            ['carrots', '1 kg', '125', '100', '2026-11-11'],
            ['carrots', '10 kg bag', '700', '', ''],
            ['Zucchini', '1 kg', '100', '', ''],
            ['Zucchini', '10 kg bag', '700', '', ''],
        ], array_slice($values, 2));
        $this->assertSame('165', (string) $styles->cellXfs->xf[(int) $rows[3]->c[2]['s']]['numFmtId']);
        $this->assertSame('165', (string) $styles->cellXfs->xf[(int) $rows[3]->c[3]['s']]['numFmtId']);
    }

    public function test_price_history_tracks_each_unit_through_bulk_and_full_product_edits(): void
    {
        $product = $this->product('Carrots');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->assertNull($product->priceChangeForUnit('1 kg'));

        $this->travelTo(CarbonImmutable::parse('2026-11-11 09:00', 'Asia/Manila'));
        $this->patch(route('admin.products.prices.update'), ['prices' => [$product->id => [0 => 125]]])->assertRedirect();
        $firstChange = $product->refresh()->priceChangeForUnit('1 kg');
        $this->assertSame(100, $firstChange['previous_price']);
        $this->assertNull($product->priceChangeForUnit('10 kg bag'));

        $this->travel(1)->day();
        $payload = [
            'name' => 'Baguio Carrots', 'note' => 'Updated note', 'category' => 'vegetable',
            'variants' => [
                ['label' => '10 kg bag', 'price' => 750],
                ['label' => '1 KG', 'price' => 125],
                ['label' => '1 tray', 'price' => 85],
            ],
        ];
        $this->put(route('admin.products.update', $product), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertSame($firstChange, $product->priceChangeForUnit('1 KG'));
        $this->assertSame(700, $product->priceChangeForUnit('10 kg bag')['previous_price']);
        $this->assertNull($product->priceChangeForUnit('1 tray'));

        $this->travel(1)->day();
        $this->patch(route('admin.products.prices.update'), ['prices' => [$product->id => [1 => 150]]])->assertRedirect();
        $secondChange = $product->refresh()->priceChangeForUnit('1 kg');
        $this->assertSame(125, $secondChange['previous_price']);
        $this->assertNotSame($firstChange['changed_at'], $secondChange['changed_at']);

        $this->travel(1)->day();
        $this->patch(route('admin.products.prices.update'), ['prices' => [$product->id => [1 => 150]]])->assertRedirect();
        $this->assertSame($secondChange, $product->refresh()->priceChangeForUnit('1 kg'));
    }

    public function test_price_list_download_requires_admin_access_and_a_valid_category(): void
    {
        $url = route('admin.products.print.excel');
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.products.print.excel', ['category' => 'invalid']))->assertNotFound();
    }

    private function product(string $name): Product
    {
        return Product::create([
            'name' => $name,
            'variants' => [['label' => '1 kg', 'price' => 100], ['label' => '10 kg bag', 'price' => 700]],
        ]);
    }
}
