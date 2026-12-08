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

namespace Tests\Feature\EInvoice\Montenegro;

use App\Events\Payment\PaymentWasCreated;
use App\Factory\PaymentFactory;
use App\Listeners\Payment\MontenegroPaymentFiscalization;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\MockAccountData;
use Tests\TestCase;
use App\Services\EDocument\Standards\Montenegro\Jobs\SendToCis;

/**
 * Cash invoices can be fiscalized when the first payment is applied instead of
 * when the invoice is emailed. This is opt-in through
 * montenegro_fiscalize_on_payment.
 */
class MontenegroPaymentFiscalizationTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testCashPaymentFiscalizesTheInvoiceWhenEnabled(): void
    {
        $this->enableMontenegro(fiscalize_on_payment: true, payment_method: 'CARD');

        $invoice = $this->invoice->fresh();
        $invoice->backup->guid = '';
        $invoice->saveQuietly();

        $payment = $this->paymentFor($invoice, 4);

        Bus::fake();

        (new MontenegroPaymentFiscalization())->handle(new PaymentWasCreated($payment, $this->company, []));

        Bus::assertDispatched(SendToCis::class);
    }

    public function testNonCashPaymentDoesNotFiscalizeOnPayment(): void
    {
        $this->enableMontenegro(fiscalize_on_payment: true, payment_method: 'ACCOUNT');

        $invoice = $this->invoice->fresh();
        $payment = $this->paymentFor($invoice, 4);

        Bus::fake();

        (new MontenegroPaymentFiscalization())->handle(new PaymentWasCreated($payment, $this->company, []));

        Bus::assertNotDispatched(SendToCis::class);
    }

    public function testPaymentFiscalizationIsSkippedWhenDisabled(): void
    {
        $this->enableMontenegro(fiscalize_on_payment: false, payment_method: 'CARD');

        $invoice = $this->invoice->fresh();
        $payment = $this->paymentFor($invoice, 4);

        Bus::fake();

        (new MontenegroPaymentFiscalization())->handle(new PaymentWasCreated($payment, $this->company, []));

        Bus::assertNotDispatched(SendToCis::class);
    }

    public function testPaymentFiscalizationIsSkippedForAnAlreadyFiscalizedInvoice(): void
    {
        $this->enableMontenegro(fiscalize_on_payment: true, payment_method: 'CARD');

        $invoice = $this->invoice->fresh();
        $invoice->backup->guid = 'c0ffee00-0000-4000-8000-000000000001';
        $invoice->saveQuietly();

        $payment = $this->paymentFor($invoice, 4);

        Bus::fake();

        (new MontenegroPaymentFiscalization())->handle(new PaymentWasCreated($payment, $this->company, []));

        Bus::assertNotDispatched(SendToCis::class);
    }

    public function testAnOpenFiscalRecordPreventsADuplicatePaymentDispatch(): void
    {
        $this->enableMontenegro(fiscalize_on_payment: true, payment_method: 'CARD');

        $invoice = $this->invoice->fresh();
        $invoice->backup->guid = '';
        $invoice->saveQuietly();

        \App\Models\MontenegroFiscalLog::create([
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'client_id' => $this->client->id,
            'kind' => \App\Models\MontenegroFiscalLog::KIND_CREATE,
            'status' => \App\Models\MontenegroFiscalLog::STATUS_PENDING,
            'iic' => '0E3CB8457E17AE9A4676E3227AAC86F8',
            'total' => 10,
            'request_state' => [],
        ]);

        $payment = $this->paymentFor($invoice, 4);

        Bus::fake();

        (new MontenegroPaymentFiscalization())->handle(new PaymentWasCreated($payment, $this->company, []));

        Bus::assertNotDispatched(SendToCis::class);
    }

    private function paymentFor(Invoice $invoice, float $amount): Payment
    {
        $payment = PaymentFactory::create($this->company->id, $this->user->id, $this->client->id);
        $payment->amount = $amount;
        $payment->status_id = Payment::STATUS_COMPLETED;
        $payment->saveQuietly();

        $payment->invoices()->attach($invoice->id, ['amount' => $amount]);

        return $payment->fresh();
    }

    private function enableMontenegro(bool $fiscalize_on_payment, string $payment_method): void
    {
        $settings = $this->company->settings;
        $settings->e_invoice_type = 'MONTENEGRO';
        $settings->montenegro_fiscalize_on_payment = $fiscalize_on_payment;
        $settings->montenegro_tin = '12345678';
        $settings->montenegro_tcr_code = 'nn825pg646';
        $settings->montenegro_business_unit_code = 'ro861ij638';
        $settings->montenegro_operator_code = 'ap514jz098';
        $settings->montenegro_software_code = 'gz434bv927';
        $settings->montenegro_test_mode = true;
        $settings->montenegro_payment_method = $payment_method;
        $settings->montenegro_require_buyer_tin = false;
        $this->company->settings = $settings;
        $this->company->save();

        $this->company = $this->company->fresh();
        $this->invoice = $this->invoice->fresh()->setRelation('company', $this->company);
    }
}
