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

use App\DataMapper\InvoiceBackup;
use App\Models\Invoice;
use App\Models\MontenegroFiscalLog;
use App\Repositories\InvoiceRepository;
use App\Services\EDocument\Standards\Montenegro\Enums\DocumentKind;
use RuntimeException;

/**
 * AdvanceCorrection
 *
 * Creates the corrective document that reduces a fiscalized advance (avans)
 * invoice by the advance amount applied to a final invoice.
 *
 * The corrective is a negative replica of the final invoice. It references the
 * advance invoice through CorrectiveInv, so the CIS can match the reduction to
 * the original advance IIC. The final invoice keeps the id of the corrective so
 * the action is idempotent.
 */
class AdvanceCorrection
{
    public function __construct(private Invoice $final) {}

    public function run(): Invoice
    {
        $final = $this->final->fresh(['client', 'company']);

        if (! $final) {
            throw new RuntimeException('The final invoice could not be loaded.');
        }

        $advance_id = (string) ($final->backup->advance_invoice_id ?? '');
        $advance_iic = (string) ($final->backup->advance_iic ?? '');
        $applied = (float) ($final->backup->advance_amount ?? 0);

        if ($advance_id === '' || $advance_iic === '' || $applied <= 0) {
            throw new RuntimeException('The final invoice has no linked advance to correct.');
        }

        if (strlen((string) ($final->backup->guid ?? '')) === 0) {
            throw new RuntimeException('The final invoice must be fiscalized before the advance can be corrected.');
        }

        if ($existing = $this->existingCorrection($final)) {
            return $existing;
        }

        $advance_key = $final->decodePrimaryKey($advance_id, true);
        $advance = Invoice::withTrashed()->find($advance_key);

        if (! $advance) {
            throw new RuntimeException('The linked advance invoice could not be found.');
        }

        if ($advance->company_id !== $final->company_id || $advance->client_id !== $final->client_id) {
            throw new RuntimeException('The linked advance invoice belongs to a different company or client.');
        }

        $log = $advance->montenegro_fiscal_logs()
            ->whereNotNull('jikr')
            ->where('kind', MontenegroFiscalLog::KIND_ADVANCE)
            ->first();

        if ($log === null) {
            throw new RuntimeException('The linked advance invoice has not been fiscalized as an advance.');
        }

        $reference = $advance->montenegroCorrectiveReference();

        if ($reference === null) {
            throw new RuntimeException('The advance invoice has no fiscal identity to reference.');
        }

        $fiscal_total = (new InvoiceTotalsCalculator($final))->calculate()->total;

        if ($fiscal_total <= 0.0) {
            throw new RuntimeException('The final invoice has no positive fiscal total to correct.');
        }

        $ratio = min(1.0, $applied / $fiscal_total);

        $corrective = $this->negativeReplica($final, $advance, $ratio);

        $repository = new InvoiceRepository();
        $corrective = $repository->save([], $corrective);

        if (! $corrective) {
            throw new RuntimeException('The advance corrective invoice could not be saved.');
        }

        $corrective = $corrective->service()
            ->applyNumber()
            ->markSent()
            ->save();

        // A corrective is never emailed or reminded automatically.
        $corrective->next_send_date = null;
        $corrective->reminder_last_sent = null;
        $corrective->saveQuietly();

        $final->backup->advance_corrective_id = $corrective->hashed_id;
        $final->saveQuietly();

        $corrective->service()
            ->sendMontenegro(null, DocumentKind::CREDIT->value, $reference)
            ->save();

        return $corrective->fresh();
    }

    private function existingCorrection(Invoice $final): ?Invoice
    {
        $id = (string) ($final->backup->advance_corrective_id ?? '');

        if ($id === '') {
            return null;
        }

        $key = $final->decodePrimaryKey($id, true);

        return $key && $key !== 'Invalid Primary Key'
            ? Invoice::withTrashed()->find($key)
            : null;
    }

    private function negativeReplica(Invoice $final, Invoice $advance, float $ratio): Invoice
    {
        $corrective = $final->replicate();

        $corrective->status_id = Invoice::STATUS_DRAFT;
        $corrective->number = null;
        $corrective->date = now()->format('Y-m-d');
        $corrective->due_date = null;
        $corrective->partial = 0;
        $corrective->partial_due_date = null;
        $corrective->amount = 0;
        $corrective->balance = 0;
        $corrective->paid_to_date = 0;
        $corrective->discount = 0;
        $corrective->is_amount_discount = true;
        $corrective->custom_surcharge1 = 0;
        $corrective->custom_surcharge2 = 0;
        $corrective->custom_surcharge3 = 0;
        $corrective->custom_surcharge4 = 0;
        $corrective->next_send_date = null;
        $corrective->reminder_last_sent = null;
        $corrective->line_items = $this->negativeLineItems($final, $ratio);

        $backup = new InvoiceBackup();
        $backup->parent_invoice_id = $advance->hashed_id;
        $backup->parent_invoice_number = $advance->number;
        $backup->document_type = 'CREDIT';
        $backup->notes = 'Reduction of advance invoice ' . ($advance->number ?? $advance->hashed_id)
            . ' for final invoice ' . ($final->number ?? $final->hashed_id);

        $corrective->backup = $backup;

        return $corrective;
    }

    /**
     * @return array<int, object>
     */
    private function negativeLineItems(Invoice $final, float $ratio): array
    {
        $items = [];

        foreach (($final->line_items ?? []) as $item) {
            $quantity = (float) ($item->quantity ?? 0);
            $line_total = (float) ($item->line_total ?? (($item->cost ?? 0) * $quantity));
            $unit_net = $quantity != 0.0 ? abs($line_total / $quantity) : abs((float) ($item->cost ?? 0));

            $copy = clone $item;
            $copy->quantity = -1 * abs($quantity) * $ratio;
            $copy->cost = $unit_net;
            $copy->discount = 0;
            $copy->is_amount_discount = true;

            $items[] = $copy;
        }

        return $items;
    }
}
