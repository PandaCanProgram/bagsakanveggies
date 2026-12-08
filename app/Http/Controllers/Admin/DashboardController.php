<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CustomerOrderWorkbook;
use App\Services\DailyOrderSummary;
use App\Services\PerPersonOrderSummary;
use App\Support\Format;
use App\Support\SimpleXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    /**
     * The day's orders, either added up per product (the default) or person by person (?view=people).
     */
    public function index(Request $request): View
    {
        $day = $this->requestedDay($request);
        $perPerson = $request->query('view') === 'people';
        $peopleSummary = PerPersonOrderSummary::for($day);

        return view('admin.dashboard.index', [
            'perPerson' => $perPerson,
            'summary' => $perPerson ? $peopleSummary : DailyOrderSummary::for($day),
            'exportSummary' => $peopleSummary,
            'today' => DailyOrderSummary::today(),
        ]);
    }

    /**
     * Download the day's order summary as an Excel file laid out like the dashboard.
     */
    public function export(Request $request): StreamedResponse
    {
        $day = $this->requestedDay($request);
        $people = $this->selectedPeople($request, PerPersonOrderSummary::for($day));
        $orderIds = collect($people)->flatMap(fn (array $person): array => array_column($person['orders'], 'id'))->all();
        $summary = DailyOrderSummary::for($day, $orderIds);

        $sheet = (new SimpleXlsx('Order summary', [36, 22]))
            ->addRow(['DAILY ORDER SUMMARY'], 'title')
            ->addRow([$summary->day->format('F j, Y')])
            ->addRow(['Orders received: '.$summary->orderCount])
            ->addRow()
            ->addRow(['Product', 'Total Qty Ordered'], ['header', 'header-right']);

        foreach ($summary->lines as $line) {
            $sheet->addRow([$line['product'], $line['quantity']], ['cell', 'cell-right']);

            foreach ($line['remarks'] as $remark) {
                $this->addRemarksRow($sheet, $remark['customer'].' · Order #'.$remark['order_id'].' · '.$remark['quantity'].' × '.$remark['unit'].' — Remarks: '.$remark['text'], 'B', 54);
            }
        }

        $sheet->addRow(['TOTAL', $summary->total], ['total', 'total-right']);

        return $this->download(CustomerOrderWorkbook::appendTo($sheet, $people, $day->format('F j, Y')), 'order-summary-'.$summary->day->toDateString().'.xlsx');
    }

    /**
     * Download the day's orders per person as an Excel file: one block per person, like the dashboard.
     */
    public function exportPerPerson(Request $request): StreamedResponse
    {
        $summary = PerPersonOrderSummary::for($this->requestedDay($request));
        $people = $this->selectedPeople($request, $summary);
        $personCount = count($people);
        $orderCount = array_sum(array_map(fn (array $person): int => count($person['orders']), $people));
        $total = array_sum(array_column($people, 'total'));
        $totalLabel = $personCount < count($summary->people) ? 'TOTAL FOR SELECTED PEOPLE' : 'TOTAL FOR THE DAY';

        $sheet = (new SimpleXlsx('Orders per person', [36, 16, 8, 14]))
            ->addRow(['ORDERS PER PERSON'], 'title')
            ->addRow([$summary->day->format('F j, Y')])
            ->addRow(['Orders received: '.$orderCount.' from '.$personCount.' '.Str::plural('person', $personCount)]);

        foreach ($people as $number => $person) {
            $sheet->addRow()
                ->addRow([($number + 1).'. '.$person['name']], 'bold')
                ->addRow(['CP or Viber: '.$person['contact_number']])
                ->addRow(['Address: '.implode(' | ', $person['addresses'])])
                ->addRow([Str::plural('Order', count($person['orders'])).': '.collect($person['orders'])->map(fn (array $order) => '#'.$order['id'].' ('.$order['time'].')')->implode(', ')])
                ->addRow(['Item', 'Size', 'Qty', 'Amount'], ['header', 'header', 'header-right', 'header-right']);

            foreach ($person['lines'] as $line) {
                $sheet->addRow([$line['product'], $line['size'], Format::qty($line['qty']), Format::peso($line['amount'])], ['cell', 'cell', 'cell-right', 'cell-right']);

                if ($line['remarks'] !== null && $line['remarks'] !== '') {
                    $this->addRemarksRow($sheet, 'Remarks: '.$line['remarks'], 'D', 70);
                }
            }

            if ($person['delivery_fee'] > 0) {
                $sheet->addRow(['Delivery fee', '', '', Format::peso($person['delivery_fee'])], ['cell', 'cell', 'cell', 'cell-right']);
            }

            $sheet->addRow(['TOTAL', '', '', Format::peso($person['total'])], ['total', 'total', 'total', 'total-right']);
        }

        $sheet->addRow()
            ->addRow([$totalLabel, '', '', Format::peso($total)], ['total', 'total', 'total', 'total-right']);

        $workbook = CustomerOrderWorkbook::appendTo($sheet, $people, $summary->day->format('F j, Y'), showPickingCurrency: false);

        return $this->download($workbook, 'orders-per-person-'.$summary->day->toDateString().'.xlsx');
    }

    private function addRemarksRow(SimpleXlsx $sheet, string $text, string $lastColumn, int $charactersPerLine): void
    {
        $row = $sheet->rowCount() + 1;
        $lines = array_sum(array_map(fn (string $line): int => max(1, (int) ceil(mb_strlen($line) / $charactersPerLine)), explode("\n", $text)));
        $sheet->addRow([$text], 'cell', min(409, max(24, $lines * 14 + 8)))
            ->merge('A'.$row.':'.$lastColumn.$row);
    }

    /** @return list<array<string, mixed>> */
    protected function selectedPeople(Request $request, PerPersonOrderSummary $summary): array
    {
        $personIds = array_map(fn (array $person): int => $person['orders'][0]['id'], $summary->people);
        $selection = $request->validate([
            'selection' => ['sometimes', Rule::in(['1'])],
            'people' => ['required_if:selection,1', 'array', 'min:1'],
            'people.*' => ['required', 'integer', 'distinct', Rule::in($personIds)],
        ], [
            'people.required_if' => 'Select at least one person to download.',
            'people.min' => 'Select at least one person to download.',
            'people.*.in' => 'A selected person is not on this day. Reload the dashboard and try again.',
        ]);
        $selectedIds = isset($selection['people']) ? array_map('intval', $selection['people']) : $personIds;

        return array_values(array_filter($summary->people, fn (array $person): bool => in_array($person['orders'][0]['id'], $selectedIds, true)));
    }

    protected function download(SimpleXlsx $sheet, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($sheet) {
            echo $sheet->toString();
        }, $filename, ['Content-Type' => SimpleXlsx::MIME_TYPE]);
    }

    /**
     * The day picked on the dashboard (?date=2026-10-01), or today.
     */
    protected function requestedDay(Request $request): CarbonImmutable
    {
        $date = $request->validate(
            ['date' => ['nullable', 'date_format:Y-m-d']],
            ['date.date_format' => 'Pick a day from the calendar.'],
        )['date'] ?? null;

        return $date ? CarbonImmutable::parse($date, DailyOrderSummary::TIMEZONE) : DailyOrderSummary::today();
    }
}
