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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\MockAccountData;
use Tests\TestCase;
use App\Services\EDocument\Standards\Montenegro\Montenegro;

/**
 * A partially paid invoice keeps its full TotPrice and PayMethods. The amount
 * the buyer still has to pay is reported through the informative TotPriceToPay
 * attribute, which is derived from the outstanding balance.
 */
class MontenegroPartialPaymentTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testPartiallyPaidInvoiceReportsTotPriceToPayAndFullPayMethods(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $invoice->paid_to_date = 4;
        $invoice->balance = 6;
        $invoice->saveQuietly();

        $xml = $this->build($invoice);

        $this->assertStringContainsString('TotPrice="10.00"', $xml);
        $this->assertStringContainsString('TotPriceToPay="6.00"', $xml);
        $this->assertSame(1, substr_count($xml, '<PayMethod '));
        $this->assertStringContainsString('<PayMethod Type="ACCOUNT" Amt="10.00"', $xml);
    }

    public function testFullyPaidInvoiceOmitsTotPriceToPay(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $invoice->paid_to_date = 10;
        $invoice->balance = 0;
        $invoice->saveQuietly();

        $xml = $this->build($invoice);

        $this->assertStringNotContainsString('TotPriceToPay', $xml);
    }

    public function testOverpaidInvoiceOmitsTotPriceToPay(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $invoice->paid_to_date = 12;
        $invoice->balance = -2;
        $invoice->saveQuietly();

        $xml = $this->build($invoice);

        // TotPriceToPay is a non-negative decimal in the EFI schema.
        $this->assertStringNotContainsString('TotPriceToPay', $xml);
    }

    public function testTotPriceToPayFallsBackToTheArithmeticValueWhenTheBalanceIsStale(): void
    {
        $this->enableMontenegro();

        $invoice = $this->invoice->fresh();
        $invoice->paid_to_date = 4;
        $invoice->balance = 0;
        $invoice->saveQuietly();

        $xml = $this->build($invoice);

        $this->assertStringContainsString('TotPriceToPay="6.00"', $xml);
    }

    private function build(Invoice $invoice): string
    {
        $montenegro = new Montenegro($invoice->setRelation('company', $this->company));
        $montenegro->run();

        return (string) $montenegro->getEnvelope();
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
            ['commonName' => 'Montenegro Partial Test', 'countryName' => 'ME', 'organizationName' => 'Invoice Ninja'],
            $resource,
            ['digest_alg' => 'sha256']
        );

        $certificate = openssl_csr_sign($csr, null, $resource, 365, ['digest_alg' => 'sha256']);

        openssl_pkey_export($resource, $keyPem);
        openssl_x509_export($certificate, $certPem);

        return $keyPem . "\n" . $certPem;
    }
}
