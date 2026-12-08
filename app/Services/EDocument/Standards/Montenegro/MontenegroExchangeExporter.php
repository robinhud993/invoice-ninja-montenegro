<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\EDocument\Standards\Montenegro;

use App\Models\Company;
use App\Models\MontenegroFiscalExchange;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use ZipArchive;

/**
 * MontenegroExchangeExporter
 *
 * Exports the proof archive for every fiscal exchange that received a JIKR.
 * Each exchange becomes two files:
 *
 *   <yyyyMMddHHmmss>_<TCR>_<IIC>_request.xml
 *   <yyyyMMddHHmmss>_<TCR>_<IIC>_response.xml
 *
 * The request is the exact signed RegisterInvoiceRequest without the SOAP
 * envelope. The response is the exact HTTP body with the envelope included.
 * The exporter writes the stored bytes unchanged.
 */
class MontenegroExchangeExporter
{
    public function __construct(
        private Company $company,
        private ?CarbonInterface $from = null,
        private ?CarbonInterface $to = null,
        private ?int $invoiceId = null,
        private ?int $creditId = null,
        private int $limit = 1000,
    ) {}

    public function query(): Builder
    {
        return MontenegroFiscalExchange::query()
            ->where('company_id', $this->company->id)
            ->when($this->from, fn (Builder $query): Builder => $query->where('sent_at', '>=', $this->from))
            ->when($this->to, fn (Builder $query): Builder => $query->where('sent_at', '<=', $this->to))
            ->when($this->invoiceId, fn (Builder $query): Builder => $query->where('invoice_id', $this->invoiceId))
            ->when($this->creditId, fn (Builder $query): Builder => $query->where('credit_id', $this->creditId))
            ->orderBy('id');
    }

    /**
     * @return array{path: string, exported: int, missing: int, truncated: bool}
     */
    public function export(): array
    {
        $tcr = (new FiscalSettings($this->company))->tcrCode() ?: 'unknown';
        $path = storage_path('app/' . now()->format('YmdHis') . '_' . $this->safe($tcr) . '_proof.zip');

        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the proof archive.');
        }

        $limit = max(1, min(1000, $this->limit));
        $rows = $this->query()->limit($limit + 1)->cursor();

        $exported = 0;
        $missing = 0;
        $truncated = false;
        $seen = 0;
        $manifest = [];

        foreach ($rows as $exchange) {
            /** @var MontenegroFiscalExchange $exchange */
            $seen++;

            if ($seen > $limit) {
                $truncated = true;
                break;
            }

            $request = (string) $exchange->request_body;
            $response = (string) $exchange->response_body;

            if ($request === '' || $response === '') {
                $missing++;
                continue;
            }

            [$base, $stamp] = $this->fileBase($exchange);

            $zip->addFromString($base . '_request.xml', $request);
            $zip->addFromString($base . '_response.xml', $response);

            $manifest[] = implode(' ', [
                'exchange=' . $exchange->id,
                'iic=' . $exchange->iic,
                'jikr=' . $exchange->jikr,
                'sent=' . $stamp,
                'request_sha256=' . hash('sha256', $request),
                'response_sha256=' . hash('sha256', $response),
            ]);

            $exported++;
        }

        $zip->addFromString('manifest.txt', implode(PHP_EOL, array_merge([
            'created_at_utc=' . now()->toIso8601String(),
            'company=' . ($this->company->settings->name ?? $this->company->id),
            'exported=' . $exported,
            'missing=' . $missing,
            'limit=' . $limit,
            'truncated=' . ($truncated ? 'yes' : 'no'),
            'date_from=' . ($this->from?->toIso8601String() ?? ''),
            'date_to=' . ($this->to?->toIso8601String() ?? ''),
            'invoice_id=' . ($this->invoiceId ?? ''),
            'credit_id=' . ($this->creditId ?? ''),
        ], $manifest)) . PHP_EOL);

        $zip->close();

        return [
            'path' => $path,
            'exported' => $exported,
            'missing' => $missing,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function fileBase(MontenegroFiscalExchange $exchange): array
    {
        $stamp = $exchange->send_date_time
            ? \Carbon\Carbon::parse((string) $exchange->send_date_time)->format('YmdHis')
            : ($exchange->sent_at
                ? $exchange->sent_at->copy()->timezone($this->company->timezone()->name)->format('YmdHis')
                : now()->format('YmdHis'));

        $base = $stamp
            . '_' . $this->safe((string) $exchange->tcr_code)
            . '_' . $this->safe((string) $exchange->iic);

        return [$base, $stamp];
    }

    private function safe(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9\-_]/', '_', $value);

        return $value === '' ? 'unknown' : $value;
    }
}
