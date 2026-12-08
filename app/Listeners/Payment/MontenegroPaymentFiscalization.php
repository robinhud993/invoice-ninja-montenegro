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

namespace App\Listeners\Payment;

use App\Events\Payment\PaymentWasCreated;
use App\Libraries\MultiDB;
use App\Models\Payment;
use App\Services\EDocument\Standards\Montenegro\Enums\InvoiceType;
use App\Services\EDocument\Standards\Montenegro\FiscalSettings;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;

/**
 * MontenegroPaymentFiscalization
 *
 * When montenegro_fiscalize_on_payment is enabled, a CASH invoice is fiscalized
 * at the moment its first positive payment is applied. This moves the fiscal
 * timestamp from the email/send event to the cash receipt event.
 *
 * The invoice is fiscalized once. Later instalments find the existing fiscal
 * record or GUID and are left unchanged.
 */
class MontenegroPaymentFiscalization implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function handle(PaymentWasCreated $event): void
    {
        MultiDB::setDb($event->company->db);

        $payment = Payment::withTrashed()
            ->with(['invoices.company'])
            ->find($event->payment->id);

        if (! $payment || (float) $payment->amount <= 0) {
            return;
        }

        foreach ($payment->invoices as $invoice) {
            $applied = (float) ($invoice->pivot->amount ?? 0);

            if ($applied <= 0 || $invoice->is_deleted || $invoice->pivot->deleted_at) {
                continue;
            }

            $company = $invoice->company;

            if (! $company?->montenegroEnabled()) {
                continue;
            }

            $settings = new FiscalSettings($company, $invoice);

            if (! $settings->fiscalizeOnPayment()) {
                continue;
            }

            if ($settings->defaultPaymentMethod()->invoiceType() !== InvoiceType::CASH) {
                continue;
            }

            if (strlen((string) ($invoice->backup->guid ?? '')) > 0) {
                continue;
            }

            if ($invoice->montenegro_fiscal_logs()->whereNull('jikr')->exists()) {
                continue;
            }

            $invoice->service()->sendMontenegro();
        }
    }
}
