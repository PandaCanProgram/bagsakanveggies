<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductRequest;
use App\Http\Requests\Admin\UpdatePricesRequest;
use App\Http\Requests\Admin\UpdateProductOrderRequest;
use App\Models\Product;
use App\Services\DailyOrderSummary;
use App\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    /**
     * Folder on the public disk where product photos are stored.
     */
    protected const IMAGE_DIRECTORY = 'products';

    /**
     * The Veggies or Fruits list (?category=fruit).
     */
    public function index(Request $request): View
    {
        $category = $this->requestedCategory($request);
        $products = $this->productsIn($category);

        return view('admin.products.index', [
            'category' => $category,
            'products' => $products,
            'lastUpdatedAt' => $products->max('updated_at'),
        ]);
    }

    /**
     * A category or every category as sheets to print or download as a PDF.
     */
    public function print(Request $request): View
    {
        $allCategories = $request->query('category') === 'all';
        $category = $allCategories ? 'all' : $this->requestedCategory($request);
        $pageName = $allCategories ? 'All categories' : Product::CATEGORIES[$category];
        $products = $allCategories
            ? Product::whereIn('category', array_keys(Product::CATEGORIES))->orderBy('sort_order')->orderBy('id')->get()
            : $this->productsIn($category);
        $date = DailyOrderSummary::today()->toDateString();

        return view('admin.products.print', [
            'category' => $category,
            'products' => $products,
            'printCategories' => $allCategories ? Product::CATEGORIES : [$category => $pageName],
            'hasProducts' => $products->isNotEmpty() || Product::whereIn('category', array_keys(Product::CATEGORIES))->exists(),
            'pdfTitle' => "Bagsakan Veggies Phils — {$pageName}",
            'pdfFilename' => 'price-list-'.Str::slug($pageName).'-'.$date.'.pdf',
            'allPdfFilename' => 'price-list-all-categories-'.$date.'.pdf',
        ]);
    }

    public function exportPriceList(Request $request): StreamedResponse
    {
        $allCategories = $request->query('category') === 'all';
        $category = $allCategories ? 'all' : $this->requestedCategory($request);
        $pageName = $allCategories ? 'All categories' : Product::CATEGORIES[$category];
        $products = $allCategories
            ? Product::whereIn('category', array_keys(Product::CATEGORIES))->get()
            : $this->productsIn($category);
        $date = DailyOrderSummary::today()->toDateString();
        $sheet = (new SimpleXlsx('Price list', [38, 22, 17, 17, 24]))
            ->addRow(['PRICE LIST — '.$pageName], 'template-title', 25)->merge('A1:E1')
            ->addRow(['Blank cells indicate no recorded price change for that unit.'], 'default', 22)->merge('A2:E2')
            ->addRow(['Item name', 'Unit', 'Current price', 'Previous price', 'Last price update'], 'template-header', 24);

        foreach ($products->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE) as $product) {
            foreach ($product->variants as $variant) {
                $change = $product->priceChangeForUnit($variant['label']);
                $lastUpdate = $change === null ? '' : CarbonImmutable::parse($change['changed_at'])
                    ->setTimezone(DailyOrderSummary::TIMEZONE)->toDateString();

                $sheet->addRow([
                    $product->name, $variant['label'], (int) $variant['price'], $change['previous_price'] ?? '', $lastUpdate,
                ], ['cell', 'unit', 'money', 'money', 'cell'], max(23, ceil(mb_strlen($product->name) / 34) * 15, ceil(mb_strlen($variant['label']) / 18) * 15));
            }
        }

        return response()->streamDownload(function () use ($sheet): void {
            echo $sheet->toString();
        }, 'price-list-'.Str::slug($pageName).'-'.$date.'.xlsx', ['Content-Type' => SimpleXlsx::MIME_TYPE]);
    }

    public function create(Request $request): View
    {
        return view('admin.products.create', [
            'product' => new Product([
                'category' => $this->requestedCategory($request),
                'variants' => [
                    ['label' => '10 kg bag', 'price' => null],
                    ['label' => '1 kg', 'price' => null],
                ],
            ]),
        ]);
    }

    public function store(SaveProductRequest $request): RedirectResponse
    {
        // New veggies go first: everything else moves down one place.
        $product = new Product([
            ...$request->productAttributes(),
            'sort_order' => 0,
        ]);

        $this->applyImage($request, $product);

        DB::transaction(function () use ($product) {
            Product::query()->increment('sort_order');
            $product->save();
        });

        return redirect(Product::adminListUrl($product->category))
            ->with('status', "{$product->name} is now live on the store.");
    }

    public function edit(Product $product): View
    {
        return view('admin.products.edit', ['product' => $product]);
    }

    public function update(SaveProductRequest $request, Product $product): RedirectResponse
    {
        [$product, $replacedImagePath] = DB::transaction(function () use ($request, $product): array {
            $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $product->fill($request->productAttributes());
            $replacedImagePath = $this->applyImage($request, $product);
            $product->save();

            return [$product, $replacedImagePath];
        });

        if ($replacedImagePath) {
            Storage::disk('public')->delete($replacedImagePath);
        }

        return redirect(Product::adminListUrl($product->category))
            ->with('status', "Saved changes to {$product->name}.");
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();

        if ($product->image_path) {
            Storage::disk('public')->delete($product->image_path);
        }

        return redirect(Product::adminListUrl($product->category))
            ->with('status', "{$product->name} was deleted and is no longer on the store.");
    }

    /**
     * Save every changed price from the price list in one go.
     */
    public function updatePrices(UpdatePricesRequest $request): RedirectResponse
    {
        /** @var array<int, array<int, string>> $prices */
        $prices = $request->validated('prices');

        $updatedCount = DB::transaction(function () use ($prices): int {
            $updatedCount = 0;

            foreach (Product::whereKey(array_keys($prices))->orderBy('id')->lockForUpdate()->get() as $product) {
                $variants = $product->variants;

                foreach ($prices[$product->id] as $index => $price) {
                    if (isset($variants[$index])) {
                        $variants[$index]['price'] = (int) $price;
                    }
                }

                if ($variants !== $product->variants) {
                    $product->update(['variants' => $variants]);
                    $updatedCount++;
                }
            }

            return $updatedCount;
        });

        // Back to the list the prices were saved from, Veggies or Fruits.
        $category = $request->validated('category') ?? Product::CATEGORY_VEGETABLE;
        $name = Product::ADMIN_NAMES[$category];

        return redirect(Product::adminListUrl($category))->with('status', match ($updatedCount) {
            0 => 'No price changes to save.',
            1 => "Updated prices for 1 {$name}. The store shows them now.",
            default => "Updated prices for {$updatedCount} ".Str::plural($name).'. The store shows them now.',
        });
    }

    /**
     * A category's products in the order the store shows them.
     *
     * @return Collection<int, Product>
     */
    protected function productsIn(string $category): Collection
    {
        return Product::where('category', $category)->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Save the order the Veggies or Fruits list was dragged into; the store shows products in this order.
     */
    public function updateOrder(UpdateProductOrderRequest $request): JsonResponse
    {
        /** @var list<int> $ids */
        $ids = array_map('intval', $request->validated('ids'));

        // Moving a product isn't a change to it, so its "Last changed" time stays as it was.
        Product::withoutTimestamps(fn () => DB::transaction(function () use ($ids) {
            $products = Product::whereKey($ids)->get()->keyBy('id');

            foreach ($ids as $position => $id) {
                $products[$id]->update(['sort_order' => $position]);
            }
        }));

        return response()->json(['message' => 'New order saved. The store shows it now.']);
    }

    /**
     * The category picked with ?category=fruit, Veggies by default. Anything else is not a page.
     */
    protected function requestedCategory(Request $request): string
    {
        $category = $request->query('category', Product::CATEGORY_VEGETABLE);

        abort_unless(is_string($category) && array_key_exists($category, Product::CATEGORIES), 404);

        return $category;
    }

    /**
     * Store a newly uploaded photo or clear a removed one, returning the path of any photo it replaces.
     */
    protected function applyImage(SaveProductRequest $request, Product $product): ?string
    {
        $previousPath = $product->image_path;

        if ($request->hasFile('image')) {
            $product->image_path = $request->file('image')->store(self::IMAGE_DIRECTORY, 'public');
        } elseif ($request->boolean('remove_image')) {
            $product->image_path = null;
        }

        return $previousPath !== $product->image_path ? $previousPath : null;
    }
}
