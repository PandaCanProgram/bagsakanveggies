<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Support\SimpleXlsx;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CustomerOrderWorkbook
{
    /**
     * @param  list<array{name: string, orders: list<array{id: int, time: string}>}>  $people
     */
    public static function appendTo(SimpleXlsx $workbook, array $people, string $period, bool $showPickingCurrency = true): SimpleXlsx
    {
        if ($people === []) {
            return $workbook;
        }

        $customers = self::customers($people, $period);
        $matrix = [];
        $pricedLines = [];
        $hasRemarks = false;

        foreach ($customers as $customer) {
            $id = $customer['id'];

            foreach ($customer['lines'] as $line) {
                $hasRemarks = $hasRemarks || $line['remarks'] !== null;
                $key = json_encode([$line['productKey'], Str::lower(Str::squish($line['unit'])), $line['remarks']]);
                $matrix[$key] ??= ['product' => $line['product'], 'unit' => $line['unit'], 'remarks' => $line['remarks'], 'quantities' => []];
                $matrix[$key]['quantities'][$id] = ($matrix[$key]['quantities'][$id] ?? 0) + $line['thousandths'];
                $priceKey = $key.'|'.$line['priceCents'];
                $pricedLines[$priceKey] ??= ['product' => $line['product'], 'unit' => $line['unit'], 'remarks' => $line['remarks'], 'priceCents' => $line['priceCents'], 'thousandths' => 0, 'totalCents' => 0];
                $pricedLines[$priceKey]['thousandths'] += $line['thousandths'];
                $pricedLines[$priceKey]['totalCents'] += $line['totalCents'];
            }
        }

        uasort($pricedLines, fn (array $a, array $b): int => strnatcasecmp($a['product'].' '.$a['unit'], $b['product'].' '.$b['unit']) ?: $a['priceCents'] <=> $b['priceCents']);
        uasort($matrix, fn (array $a, array $b): int => strnatcasecmp($a['product'].' '.$a['unit'], $b['product'].' '.$b['unit']));
        $singlePage = array_sum(array_map(self::lineHeight(...), $pricedLines)) <= 540;
        $pickingLastColumn = $hasRemarks ? 'F' : 'E';
        $picking = (new SimpleXlsx('Unified picking list', [29, 10, 15, 14, 16, ...($hasRemarks ? [32] : [])]))->forPrint(9, $singlePage, 4)
            ->addRow(['UNIFIED PICKING LIST'], 'template-title', 24)->merge('A1:'.$pickingLastColumn.'1')
            ->addRow([$period], 'bold', 22)->merge('A2:'.$pickingLastColumn.'2')
            ->addRow([$hasRemarks ? 'Customer order prices. Different sizes, unit prices and remarks stay on separate rows.' : 'Customer order prices. Different sizes and unit prices stay on separate rows.'], 'default', 32)->merge('A3:'.$pickingLastColumn.'3')
            ->addRow(['ITEM', 'QTY', 'UNIT', 'Unit Price', 'Total Price', ...($hasRemarks ? ['REMARKS'] : [])], 'template-header', 24);
        $summaries = [];
        $customerReferences = [];

        foreach (array_chunk($customers, 4) as $batchIndex => $batch) {
            $name = 'Packing summary'.($batchIndex ? ' '.($batchIndex + 1) : '');
            $lastColumn = SimpleXlsx::columnName(3 + count($batch));
            $titleLastColumn = SimpleXlsx::columnName(3 + count($batch) + ($hasRemarks ? 1 : 0));
            $headerHeight = max(40, ...array_map(fn (array $customer): int => (int) ceil(mb_strlen($customer['name']) / 15) * 14, $batch));
            $sheet = (new SimpleXlsx($name, [27, 9, 15, ...array_fill(0, count($batch), 16), ...($hasRemarks ? [32] : [])]))->forPrint(9, $singlePage, 4)
                ->addRow(['PACKING SUMMARY'], 'template-title', 24)->merge('A1:'.$titleLastColumn.'1')
                ->addRow([$period], 'bold', 22)->merge('A2:'.$titleLastColumn.'2')
                ->addRow()
                ->addRow(['ITEM', 'QTY', 'UNIT', ...array_column($batch, 'name'), ...($hasRemarks ? ['REMARKS'] : [])], 'template-header', $headerHeight);
            $batchIds = array_map(fn (array $customer): int => $customer['id'], $batch);

            foreach ($matrix as $line) {
                $quantities = array_intersect_key($line['quantities'], array_flip($batchIds));

                if ($quantities === []) {
                    continue;
                }

                $row = $sheet->rowCount() + 1;
                $total = array_sum($quantities) / 1000;
                $cells = [$line['product'], SimpleXlsx::formula('SUM(D'.$row.':'.$lastColumn.$row.')', $total), $line['unit']];

                foreach ($batch as $index => $customer) {
                    $id = $customer['id'];
                    $qty = $quantities[$id] ?? null;
                    $cells[] = $qty === null ? '' : $qty / 1000;

                    if ($qty !== null) {
                        $customerReferences[$id][] = [
                            'product' => $line['product'], 'unit' => $line['unit'], 'qty' => $qty / 1000,
                            'remarks' => $line['remarks'],
                            'reference' => "'".$name."'!".SimpleXlsx::columnName($index + 4).$row,
                        ];
                    }
                }

                if ($hasRemarks) {
                    $cells[] = $line['remarks'];
                }

                $sheet->addRow($cells, ['cell', 'quantity', 'unit', ...array_fill(0, count($batch), 'quantity'), ...($hasRemarks ? ['cell'] : [])], self::lineHeight($line));
            }

            $summaries[] = $sheet;
        }

        $priceStyle = $showPickingCurrency ? 'money' : 'cell-right';
        $totalStyle = $showPickingCurrency ? 'money-total' : 'total-right';

        foreach ($pricedLines as $line) {
            $picking->addRow([
                $line['product'], $line['thousandths'] / 1000, $line['unit'], $line['priceCents'] / 100,
                $line['totalCents'] / 100,
                ...($hasRemarks ? [$line['remarks']] : []),
            ], ['cell', 'quantity', 'unit', $priceStyle, $priceStyle, ...($hasRemarks ? ['cell'] : [])], self::lineHeight($line));
        }

        $last = $picking->rowCount();
        $picking->addRow(['TOTAL', '', '', '', $last >= 5
            ? SimpleXlsx::formula('SUM(E5:E'.$last.')', array_sum(array_column($pricedLines, 'totalCents')) / 100) : 0], ['total', 'total', 'total', 'total', $totalStyle], 24);

        $workbook->addSheet($picking);

        foreach ($summaries as $summary) {
            $workbook->addSheet($summary);
        }

        foreach ($customers as $customer) {
            $lines = $customerReferences[$customer['id']] ?? [];

            if ($lines === []) {
                continue;
            }

            $nameHeight = max(28, self::wrappedLines($customer['name'], 98) * 14 + 6);
            $packing = (new SimpleXlsx('Packing - '.$customer['name'], [68, 12, 22]))->forPrint(paperSize: 14, singlePage: true)
                ->addRow(['PACKING LIST'], 'template-title', 24)->merge('A1:C1')
                ->addRow([$customer['name']], 'bold', $nameHeight)->merge('A2:C2')
                ->addRow([$customer['date']], 'default', 22)->merge('A3:C3')
                ->addRow(['ITEM', 'QTY', 'UNIT'], 'template-header', 24);

            foreach ($lines as $line) {
                $item = self::packingItem($line);
                $height = min(409, max(18, self::wrappedLines($item, 64) * 14 + 4, self::wrappedLines($line['unit'], 18) * 14 + 4));
                $packing->addRow([$item, SimpleXlsx::formula($line['reference'], $line['qty']), $line['unit']], ['cell', 'quantity', 'unit'], $height);
            }

            $workbook->addSheet($packing);
        }

        return $workbook;
    }

    /**
     * @param  list<array{name: string, orders: list<array{id: int, time: string}>}>  $people
     * @return list<array{id: int, name: string, date: string, lines: list<array{productKey: int|string, product: string, unit: string, remarks: string|null, thousandths: int, priceCents: int, totalCents: int}>}>
     */
    private static function customers(array $people, string $period): array
    {
        $orderIds = collect($people)->flatMap(fn (array $person): array => array_column($person['orders'], 'id'))->all();
        $items = OrderItem::with('product:id,name')->whereIn('order_id', $orderIds)->get()->groupBy('order_id');

        return array_map(function (array $person) use ($items, $period): array {
            $lines = collect($person['orders'])->flatMap(fn (array $order): Collection => $items->get($order['id'], collect()))
                ->map(fn (OrderItem $item): array => [
                    'productKey' => $item->product_id ?? 'deleted: '.$item->product_name,
                    'product' => $item->product?->name ?? $item->product_name,
                    'unit' => $item->variant_label,
                    'remarks' => $item->remarks === '' ? null : $item->remarks,
                    'thousandths' => (int) round($item->qty * 1000),
                    'priceCents' => (int) round((float) $item->unit_price * 100),
                    'totalCents' => (int) round($item->line_total * 100),
                ])->all();

            return ['id' => $person['orders'][0]['id'], 'name' => $person['name'], 'date' => $period, 'lines' => $lines];
        }, $people);
    }

    /** @param array{product: string, remarks: string|null} $line */
    private static function packingItem(array $line): string
    {
        return $line['product'].($line['remarks'] !== null ? "\nRemarks: ".$line['remarks'] : '');
    }

    /** @param array{product: string, unit: string, remarks: string|null} $line */
    private static function lineHeight(array $line): int
    {
        return min(409, max(24, self::wrappedLines($line['product'], 24) * 14, self::wrappedLines($line['unit'], 12) * 14, self::wrappedLines($line['remarks'] ?? '', 30) * 14));
    }

    private static function wrappedLines(string $text, int $width): int
    {
        return array_sum(array_map(fn (string $line): int => max(1, (int) ceil(mb_strlen($line) / $width)), explode("\n", $text)));
    }
}
