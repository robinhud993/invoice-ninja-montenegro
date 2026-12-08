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

use App\Models\Invoice;
use App\Models\Client;
use App\Models\MontenegroFiscalLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\MockAccountData;
use Tests\TestCase;
use App\Services\EDocument\Standards\Montenegro\AdvanceCorrection;
use App\Services\EDocument\Standards\Montenegro\Montenegro;
use App\Services\EDocument\Standards\Montenegro\Enums\DocumentKind;
use App\Services\EDocument\Standards\Montenegro\Jobs\SendToCis;

/**
 * An advance (avans) already paid is reported on the final invoice as a
 * separate ADVANCE PayMethod, with the remainder settled by the configured
 * method.
 */
class MontenegroAdvanceTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testAdvanceIsReportedAsASeparatePayMethod(): void
    {
        $this->enableMontenegro();

        $client = $this->client;
        $client->vat_number = '12345678';
        $client->saveQuietly();

        // The advance invoice, fiscalized separately for 40.00.
        $advance = $this->invoice;
        $advance->amount = 40.00;
        $advance->backup->guid = 'c0ffee00-0000-4000-8000-000000000040';
        $advance->saveQuietly();

        MontenegroFiscalLog::create([
            'company_id' => $this->company->id,
            'invoice_id' => $advance->id,
            'client_id' => $this->client->id,
            'kind' => MontenegroFiscalLog::KIND_ADVANCE,
            'status' => MontenegroFiscalLog::STATUS_SENT,
            'iic' => '0E3CB8457E17AE9A4676E3227AAC86F8',
            'jikr' => 'c0ffee00-0000-4000-8000-000000000040',
            'total' => 40.00,
            'sent_at' => now(),
            'request_state' => [
                'inv_num' => '7/2026/nn825pg646',
                'ordinal' => 7,
                'mode' => 'TEST',
                'tcr' => 'nn825pg646',
                'operator' => 'ap514jz098',
                'total' => 40.00,
                'issue_date_time' => now()->format('Y-m-d\TH:i:sP'),
            ],
        ]);

        // The final invoice which applies the advance.
        $final = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
        ]);

        $final = $final->fresh();
        $final->service()->linkMontenegroAdvance($advance->fresh());

        $final = $final->fresh();
        $this->assertSame('0E3CB8457E17AE9A4676E3227AAC86F8', $final->backup->advance_iic);
        $this->assertSame(40.0, $final->backup->advance_amount);
        $this->assertSame($advance->hashed_id, $final->backup->advance_invoice_id);

        $montenegro = new Montenegro($final->setRelation('company', $this->company));
        $montenegro->run();

        $xml = (string) $montenegro->getEnvelope();

        $total = $montenegro->getTotals()->total;
        $this->assertGreaterThan(40.0, $total);

        $remaining = number_format($total - 40.0, 2, '.', '');

        $this->assertSame(2, substr_count($xml, '<PayMethod '));
        $this->assertStringContainsString('Type="ADVANCE"', $xml);
        $this->assertStringContainsString('Amt="40.00"', $xml);
        $this->assertStringContainsString('Type="ACCOUNT"', $xml);
        $this->assertStringContainsString('Amt="' . $remaining . '"', $xml);
    }

    public function testLinkingAnUnfiscalizedAdvanceIsRejected(): void
    {
        $this->enableMontenegro();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has not been fiscalized');

        $this->invoice->service()->linkMontenegroAdvance($this->invoice);
    }

    public function testAdvanceInvoiceUsesTheConfiguredPaymentMethod(): void
    {
        $this->enableMontenegro();

        $advance = $this->invoice->fresh();

        $items = $advance->line_items;
        $items[0]->quantity = 1;
        $items[0]->cost = 40;
        $items[0]->line_total = 40;
        $items[0]->gross_line_total = 40;
        $items[0]->tax_amount = 0;
        $items[0]->tax_rate1 = 0;
        $items[0]->tax_rate2 = 0;
        $items[0]->tax_rate3 = 0;
        $advance->line_items = $items;
        $advance->amount = 40;
        $advance->balance = 0;
        $advance->paid_to_date = 40;
        $advance->saveQuietly();

        $montenegro = new Montenegro($advance->fresh()->setRelation('company', $this->company));
        $montenegro->run(DocumentKind::ADVANCE);

        $xml = (string) $montenegro->getEnvelope();

        $this->assertStringContainsString('InvType="ADVANCE"', $xml);
        $this->assertStringContainsString('TypeOfInv="NONCASH"', $xml);
        $this->assertStringContainsString('<PayMethod Type="ACCOUNT"', $xml);
        $this->assertStringNotContainsString('<PayMethod Type="ADVANCE"', $xml);
    }

    public function testPartiallyPaidAdvanceInvoiceFiscalizesTheReceivedAmount(): void
    {
        $this->enableMontenegro();

        $advance = $this->invoice->fresh();
        $advance->custom_value1 = 'ADVANCE';
        $advance->paid_to_date = 4;
        $advance->balance = 6;
        $advance->backup->advance_fiscal_amount = 4;
        $advance->saveQuietly();

        $montenegro = new Montenegro($advance->fresh()->setRelation('company', $this->company));
        $montenegro->run(DocumentKind::ADVANCE);

        $xml = (string) $montenegro->getEnvelope();

        $this->assertStringContainsString('InvType="ADVANCE"', $xml);
        $this->assertStringContainsString('TotPrice="4.00"', $xml);
        $this->assertStringContainsString('TotPriceWoVAT="4.00"', $xml);
        $this->assertStringNotContainsString('TotPriceToPay', $xml);
        $this->assertStringContainsString('<PayMethod Type="ACCOUNT" Amt="4.00"', $xml);
        $this->assertStringContainsString('Q="0.4"', $xml);
        $this->assertStringContainsString('UPB="10.00"', $xml);
        $this->assertStringContainsString('PB="4.00"', $xml);
    }

    public function testAdvanceFiscalAmountSnapshotWinsOverALaterPayment(): void
    {
        $this->enableMontenegro();

        $advance = $this->invoice->fresh();
        $advance->custom_value1 = 'ADVANCE';
        $advance->paid_to_date = 7;
        $advance->balance = 3;
        $advance->backup->advance_fiscal_amount = 4;
        $advance->saveQuietly();

        $montenegro = new Montenegro($advance->fresh()->setRelation('company', $this->company));
        $montenegro->run(DocumentKind::ADVANCE);

        $xml = (string) $montenegro->getEnvelope();

        // The document keeps the amount that was current when it was queued,
        // even if another payment arrived before the job ran.
        $this->assertStringContainsString('TotPrice="4.00"', $xml);
        $this->assertStringContainsString('<PayMethod Type="ACCOUNT" Amt="4.00"', $xml);
    }

    public function testFiscalizeActionWithoutKindDetectsAnAdvanceInvoice(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $invoice = $this->invoice->fresh();
        $invoice->custom_value1 = 'ADVANCE';
        $invoice->paid_to_date = 4;
        $invoice->balance = 6;
        $invoice->saveQuietly();

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/invoices/{$invoice->hashed_id}/fiscalize")
            ->assertStatus(200);

        Bus::assertDispatched(SendToCis::class, function (SendToCis $job): bool {
            $kind = new \ReflectionProperty($job, 'kind');
            $kind->setAccessible(true);

            return $kind->getValue($job) === 'advance';
        });
    }

    public function testFiscalizeActionWithoutKindUsesCreateForANormalInvoice(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $invoice = $this->invoice->fresh();
        $invoice->custom_value1 = 'not-an-advance';
        $invoice->paid_to_date = 4;
        $invoice->balance = 6;
        $invoice->saveQuietly();

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/invoices/{$invoice->hashed_id}/fiscalize")
            ->assertStatus(200);

        Bus::assertDispatched(SendToCis::class, function (SendToCis $job): bool {
            $kind = new \ReflectionProperty($job, 'kind');
            $kind->setAccessible(true);

            return $kind->getValue($job) === 'create';
        });
    }

    public function testFiscalizeActionRejectsAnUnpaidAdvanceInvoice(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $invoice = $this->invoice->fresh();
        $invoice->custom_value1 = 'ADVANCE';
        $invoice->paid_to_date = 0;
        $invoice->balance = 10;
        $invoice->saveQuietly();

        $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/invoices/{$invoice->hashed_id}/fiscalize")
            ->assertStatus(400);

        Bus::assertNotDispatched(SendToCis::class);
    }

    public function testLinkingAnAdvanceFiscalizedAsARegularInvoiceIsRejected(): void
    {
        $this->enableMontenegro();

        $advance = $this->newInvoice();
        $this->fiscalize($advance, 40, MontenegroFiscalLog::KIND_CREATE);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fiscalized as an advance');

        $this->invoice->service()->linkMontenegroAdvance($advance->fresh());
    }

    public function testLinkingAnAdvanceFromAnotherClientIsRejected(): void
    {
        $this->enableMontenegro();

        $other_client = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
        ]);

        $advance = $this->newInvoice($other_client->id);
        $this->fiscalize($advance, 40);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('different client');

        $this->invoice->service()->linkMontenegroAdvance($advance->fresh());
    }

    public function testLinkingAnAdvanceAfterTheFinalInvoiceIsFiscalizedIsRejected(): void
    {
        $this->enableMontenegro();

        $advance = $this->newInvoice();
        $this->fiscalize($advance, 40);

        $this->invoice->backup->guid = 'c0ffee00-0000-4000-8000-000000000099';
        $this->invoice->saveQuietly();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already fiscalized');

        $this->invoice->service()->linkMontenegroAdvance($advance->fresh());
    }

    public function testLinkingTheSameInvoiceIsRejected(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $this->fiscalize($invoice, 40);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot use itself');

        $invoice->service()->linkMontenegroAdvance($invoice->fresh());
    }

    public function testTheAppliedAdvanceIsCappedAtTheInvoiceTotal(): void
    {
        $this->enableMontenegro();

        $advance = $this->newInvoice();
        $this->fiscalize($advance, 40);

        $final = $this->invoice->fresh();
        $final->service()->linkMontenegroAdvance($advance->fresh());
        $final = $final->fresh();

        // The final invoice amount is 10.00, so only 10.00 of the 40.00 advance
        // can be applied here.
        $this->assertSame(10.0, $final->backup->advance_amount);
        $this->assertSame($advance->hashed_id, $final->backup->advance_invoice_id);
    }

    public function testAnAdvanceAmountWithoutAnAdvanceIicIsRejected(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $invoice->backup->advance_amount = 4;
        $invoice->backup->advance_iic = '';
        $invoice->saveQuietly();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no advance IIC');

        (new Montenegro($invoice->setRelation('company', $this->company)))->run();
    }

    public function testCorrectAdvanceCreatesANegativeCorrectiveForTheAdvance(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $advance = $this->newInvoice();
        $final = $this->invoice->fresh();
        $this->linkAdvanceToFinal($final, $advance, 10);

        $corrective = (new AdvanceCorrection($final->fresh()))->run();

        $this->assertLessThan(0, (float) $corrective->amount);
        $this->assertSame('CREDIT', $corrective->backup->document_type);
        $this->assertSame($advance->hashed_id, $corrective->backup->parent_invoice_id);
        $this->assertLessThan(0, (float) $corrective->line_items[0]->quantity);
        $this->assertSame($corrective->hashed_id, $final->fresh()->backup->advance_corrective_id);

        Bus::assertDispatched(SendToCis::class, function (SendToCis $job): bool {
            $kind = new \ReflectionProperty($job, 'kind');
            $kind->setAccessible(true);
            $reference = new \ReflectionProperty($job, 'corrective');
            $reference->setAccessible(true);
            $corrective = $reference->getValue($job);

            return $kind->getValue($job) === 'credit'
                && ($corrective['iic'] ?? null) === '0E3CB8457E17AE9A4676E3227AAC86F8';
        });
    }

    public function testCorrectAdvanceIsIdempotent(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $advance = $this->newInvoice();
        $final = $this->invoice->fresh();
        $this->linkAdvanceToFinal($final, $advance, 10);

        $first = (new AdvanceCorrection($final->fresh()))->run();
        $second = (new AdvanceCorrection($final->fresh()))->run();

        $this->assertSame($first->id, $second->id);
        Bus::assertDispatchedTimes(SendToCis::class, 1);
    }

    public function testCorrectAdvanceRequiresAFiscalizedFinalInvoice(): void
    {
        $this->enableMontenegro();

        $advance = $this->newInvoice();
        $log = $this->fiscalize($advance, 10);

        $final = $this->invoice->fresh();
        $final->backup->advance_iic = (string) $log->iic;
        $final->backup->advance_amount = 10;
        $final->backup->advance_invoice_id = $advance->hashed_id;
        $final->saveQuietly();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be fiscalized');

        (new AdvanceCorrection($final->fresh()))->run();
    }

    public function testCorrectAdvanceRequiresALinkedAdvance(): void
    {
        $this->enableMontenegro();

        $final = $this->invoice->fresh();
        $final->backup->guid = (string) \Illuminate\Support\Str::uuid();
        $final->saveQuietly();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no linked advance');

        (new AdvanceCorrection($final->fresh()))->run();
    }

    public function testCorrectAdvanceActionCreatesTheCorrective(): void
    {
        $this->enableMontenegro();
        Bus::fake();

        $advance = $this->newInvoice();
        $final = $this->invoice->fresh();
        $this->linkAdvanceToFinal($final, $advance, 10);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/invoices/{$final->hashed_id}/correct_advance");

        $response->assertStatus(200);
        Bus::assertDispatched(SendToCis::class);
    }

    private function linkAdvanceToFinal(Invoice $final, Invoice $advance, float $amount): void
    {
        $log = $this->fiscalize($advance, $amount);

        $final->backup->guid = (string) \Illuminate\Support\Str::uuid();
        $final->backup->advance_iic = (string) $log->iic;
        $final->backup->advance_amount = $amount;
        $final->backup->advance_invoice_id = $advance->hashed_id;
        $final->saveQuietly();
    }

    private function newInvoice(?int $client_id = null): Invoice
    {
        return Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $client_id ?? $this->client->id,
        ])->fresh();
    }

    private function fiscalize(Invoice $invoice, float $total, string $kind = MontenegroFiscalLog::KIND_ADVANCE): MontenegroFiscalLog
    {
        $invoice->amount = $total;
        $invoice->balance = $total;
        $invoice->backup->guid = (string) \Illuminate\Support\Str::uuid();
        $invoice->saveQuietly();

        return MontenegroFiscalLog::create([
            'company_id' => $invoice->company_id,
            'invoice_id' => $invoice->id,
            'client_id' => $invoice->client_id,
            'kind' => $kind,
            'status' => MontenegroFiscalLog::STATUS_SENT,
            'iic' => '0E3CB8457E17AE9A4676E3227AAC86F8',
            'jikr' => (string) \Illuminate\Support\Str::uuid(),
            'total' => $total,
            'sent_at' => now(),
            'request_state' => [
                'iic' => '0E3CB8457E17AE9A4676E3227AAC86F8',
                'total' => $total,
                'issue_date_time' => now()->format('Y-m-d\TH:i:sP'),
                'invoice_type' => 'NONCASH',
                'payment_method' => 'ACCOUNT',
            ],
        ]);
    }

    private function enableMontenegro(): void
    {
        $settings = $this->company->settings;
        $settings->e_invoice_type = 'MONTENEGRO';
        $settings->montenegro_tin = '12345678';
        $settings->montenegro_tcr_code = 'nn825pg646';
        $settings->montenegro_business_unit_code = 'ro861ij638';
        $settings->montenegro_operator_code = 'ap514jz098';
        $settings->montenegro_software_code = 'gz434bv927';
        $settings->montenegro_test_mode = true;
        $settings->montenegro_require_buyer_tin = true;
        $settings->montenegro_invoice_type = 'NONCASH';
        $settings->montenegro_payment_method = 'ACCOUNT';
        // The invoice under test carries VAT, so the issuer is in the VAT system.
        $settings->montenegro_is_in_vat = true;
        $this->company->settings = $settings;
        $this->company->e_invoice_certificate = base64_encode($this->pemBundle());
        $this->company->save();

        $this->company = $this->company->fresh();

        $client = $this->client;
        $client->vat_number = '12345678';
        $client->saveQuietly();
    }

    private function pemBundle(): string
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        $csr = openssl_csr_new(
            ['commonName' => 'Montenegro Advance Test', 'countryName' => 'ME', 'organizationName' => 'Invoice Ninja'],
            $resource,
            ['digest_alg' => 'sha256']
        );

        $certificate = openssl_csr_sign($csr, null, $resource, 365, ['digest_alg' => 'sha256']);

        openssl_pkey_export($resource, $keyPem);
        openssl_x509_export($certificate, $certPem);

        return $keyPem . "\n" . $certPem;
    }
}
