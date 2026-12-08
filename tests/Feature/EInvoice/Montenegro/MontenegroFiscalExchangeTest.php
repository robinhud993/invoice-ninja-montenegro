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
use App\Models\MontenegroFiscalExchange;
use App\Models\MontenegroFiscalLog;
use App\Services\EDocument\Standards\Montenegro\Certificate;
use App\Services\EDocument\Standards\Montenegro\Jobs\SendToCis;
use App\Services\EDocument\Standards\Montenegro\MontenegroExchangeExporter;
use App\Services\EDocument\Standards\Montenegro\Xml\Signer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;
use ZipArchive;

/**
 * Proof archive: the signed request and the raw CIS response are stored
 * byte-for-byte for the attempt that received the JIKR, and exported unchanged.
 */
class MontenegroFiscalExchangeTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private string $pemBundle = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
    }

    public function testSuccessfulFiscalizationStoresTheExactExchange(): void
    {
        $this->enableMontenegro();

        $captured = '';
        $requestUuid = '';
        $responseUuid = (string) Str::uuid();
        $jikr = (string) Str::uuid();
        $responseBody = '';

        Http::fake(function (Request $request) use (&$captured, &$requestUuid, &$responseBody, $responseUuid, $jikr) {
            $captured = $request->body();

            $document = new \DOMDocument();
            $document->loadXML($captured);
            $xpath = new \DOMXPath($document);
            $header = $xpath->query('//*[local-name()="Header"][@UUID]')->item(0);
            $requestUuid = $header instanceof \DOMElement ? $header->getAttribute('UUID') : '';

            $responseBody = $this->successResponse($requestUuid, $responseUuid, $jikr);

            return Http::response($responseBody, 200, ['Content-Type' => 'text/xml']);
        });

        $invoice = $this->invoice->fresh()->setRelation('company', $this->company);
        $job = new SendToCis($invoice->id, $this->company, 'create', null, null, null, null, 'invoice');
        $job->handle();

        $log = MontenegroFiscalLog::query()
            ->where('invoice_id', $invoice->id)
            ->whereNotNull('jikr')
            ->firstOrFail();

        $exchange = MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->firstOrFail();

        $requestBody = $this->innerRequest($captured);

        $this->assertSame($requestBody, $exchange->request_body);
        $this->assertSame($responseBody, $exchange->response_body);
        $this->assertSame(hash('sha256', $requestBody), $exchange->request_sha256);
        $this->assertSame(hash('sha256', $responseBody), $exchange->response_sha256);

        $this->assertStringStartsWith('<RegisterInvoiceRequest', $exchange->request_body);
        $this->assertStringContainsString('<ds:Signature', $exchange->request_body);
        $this->assertStringNotContainsString('SOAP-ENV:Envelope', $exchange->request_body);
        $this->assertStringContainsString('SOAP-ENV:Envelope', $exchange->response_body);

        $this->assertSame($requestUuid, $log->request_uuid);
        $this->assertSame($responseUuid, $exchange->response_uuid);
        $this->assertSame($jikr, $exchange->jikr);
        $this->assertSame($log->iic, $exchange->iic);

        $certificate = Certificate::fromBlob($this->pemBundle);
        $signer = new Signer('', $certificate->certificate);
        $signed = new \DOMDocument();
        $this->assertTrue($signed->loadXML($exchange->request_body));
        $this->assertTrue($signer->verifyEmbedded($signed));
    }

    public function testFailedFiscalizationStoresNoExchange(): void
    {
        $this->enableMontenegro();

        Http::fake(fn () => Http::response($this->faultResponse(), 200, ['Content-Type' => 'text/xml']));

        $invoice = $this->invoice->fresh()->setRelation('company', $this->company);
        $job = new SendToCis($invoice->id, $this->company, 'create', null, null, null, null, 'invoice');
        $job->handle();

        $log = MontenegroFiscalLog::query()
            ->where('invoice_id', $invoice->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNull($log->jikr);
        $this->assertSame(0, MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->count());
    }

    public function testRepeatedSuccessDoesNotOverwriteTheExchange(): void
    {
        $this->enableMontenegro();

        $responseUuid = (string) Str::uuid();
        $jikr = (string) Str::uuid();

        Http::fake(function (Request $request) use ($responseUuid, $jikr) {
            $document = new \DOMDocument();
            $document->loadXML($request->body());
            $xpath = new \DOMXPath($document);
            $header = $xpath->query('//*[local-name()="Header"][@UUID]')->item(0);
            $requestUuid = $header instanceof \DOMElement ? $header->getAttribute('UUID') : '';

            return Http::response(
                $this->successResponse($requestUuid, $responseUuid, $jikr),
                200,
                ['Content-Type' => 'text/xml']
            );
        });

        $invoice = $this->invoice->fresh()->setRelation('company', $this->company);
        (new SendToCis($invoice->id, $this->company, 'create', null, null, null, null, 'invoice'))->handle();

        $log = MontenegroFiscalLog::query()
            ->where('invoice_id', $invoice->id)
            ->whereNotNull('jikr')
            ->firstOrFail();

        $first = MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->firstOrFail();

        (new SendToCis($invoice->id, $this->company, 'create', null, null, $log->id, null, 'invoice'))->handle();

        $this->assertSame(1, MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->count());

        $this->assertSame($first->request_sha256, MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->firstOrFail()
            ->request_sha256);

        Http::assertSentCount(1);
    }

    public function testProofArchiveContainsExactBytes(): void
    {
        $this->enableMontenegro();

        $log = $this->createLog();
        $request = '<?xml version="1.0"?><RegisterInvoiceRequest Id="Request"><Body/></RegisterInvoiceRequest>';
        $response = '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Body/></SOAP-ENV:Envelope>';

        $this->createExchange($log, $request, $response);

        $result = (new MontenegroExchangeExporter($this->company->fresh()))->export();

        $this->assertSame(1, $result['exported']);
        $this->assertSame(0, $result['missing']);

        $base = '20261208120000_nn825pg646_' . str_repeat('A', 32);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($result['path']) === true);
        $this->assertSame($request, $zip->getFromName($base . '_request.xml'));
        $this->assertSame($response, $zip->getFromName($base . '_response.xml'));
        $this->assertNotFalse($zip->getFromName('manifest.txt'));
        $zip->close();

        @unlink($result['path']);
    }

    public function testProofExportEndpointDownloadsAZip(): void
    {
        $this->enableMontenegro();

        $log = $this->createLog();
        $this->createExchange($log, '<Request/>', '<Response/>');

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/einvoice/montenegro/export_proof');

        $response->assertStatus(200);
        $response->assertDownload();
    }

    public function testProofExportIsCompanyScoped(): void
    {
        $this->enableMontenegro();

        $log = $this->createLog();
        $this->createExchange($log, '<Request/>', '<Response/>');

        $otherLog = $this->createLog();
        $this->createExchange($otherLog, '<OtherRequest/>', '<OtherResponse/>', $this->company->id + 100000);

        $result = (new MontenegroExchangeExporter($this->company->fresh()))->export();

        $this->assertSame(1, $result['exported']);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($result['path']) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertContains('manifest.txt', $entries);
        $this->assertCount(3, $entries);

        @unlink($result['path']);
    }

    public function testProofArchiveSurvivesFiscalLogDeletion(): void
    {
        $this->enableMontenegro();

        $log = $this->createLog();
        $this->createExchange($log, '<Request/>', '<Response/>');

        $log->created_at = now()->subDays(MontenegroFiscalLog::retentionDays() + 10);
        $log->saveQuietly();

        MontenegroFiscalLog::query()->whereKey($log->id)->delete();

        $this->assertTrue(MontenegroFiscalExchange::query()
            ->where('montenegro_fiscal_log_id', $log->id)
            ->exists());
    }

    private function innerRequest(string $envelope): string
    {
        $start = strpos($envelope, '<RegisterInvoiceRequest');
        $end = strpos($envelope, '</RegisterInvoiceRequest>');

        if ($start === false || $end === false) {
            return '';
        }

        return substr($envelope, $start, $end - $start + strlen('</RegisterInvoiceRequest>'));
    }

    private function successResponse(string $requestUuid, string $responseUuid, string $jikr): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<SOAP-ENV:Header><Header xmlns="https://efi.tax.gov.me/fs/schema" RequestUUID="' . $requestUuid . '" UUID="' . $responseUuid . '" SendDateTime="2026-12-08T12:00:00+01:00"/></SOAP-ENV:Header>'
            . '<SOAP-ENV:Body><RegisterInvoiceResponse xmlns="https://efi.tax.gov.me/fs/schema"><FIC>' . $jikr . '</FIC></RegisterInvoiceResponse></SOAP-ENV:Body>'
            . '</SOAP-ENV:Envelope>';
    }

    private function faultResponse(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<SOAP-ENV:Body><SOAP-ENV:Fault><faultcode>SOAP-ENV:Client</faultcode><faultstring>Validation failed</faultstring>'
            . '<detail><code>11</code></detail></SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    private function createLog(): MontenegroFiscalLog
    {
        return MontenegroFiscalLog::create([
            'company_id' => $this->company->id,
            'invoice_id' => $this->invoice->id,
            'client_id' => $this->client->id,
            'kind' => MontenegroFiscalLog::KIND_CREATE,
            'status' => MontenegroFiscalLog::STATUS_SENT,
            'iic' => str_repeat('A', 32),
            'jikr' => (string) Str::uuid(),
            'request_uuid' => (string) Str::uuid(),
            'response_uuid' => (string) Str::uuid(),
            'total' => 10,
            'sent_at' => now(),
            'request_state' => [
                'tcr' => 'nn825pg646',
                'send_date_time' => '2026-12-08T12:00:00+01:00',
                'iic' => str_repeat('A', 32),
            ],
        ]);
    }

    private function createExchange(
        MontenegroFiscalLog $log,
        string $request,
        string $response,
        ?int $companyId = null,
    ): MontenegroFiscalExchange {
        return MontenegroFiscalExchange::create([
            'company_id' => $companyId ?? $this->company->id,
            'montenegro_fiscal_log_id' => $log->id,
            'invoice_id' => $this->invoice->id,
            'credit_id' => null,
            'kind' => $log->kind,
            'tcr_code' => 'nn825pg646',
            'iic' => $log->iic,
            'jikr' => $log->jikr,
            'request_uuid' => $log->request_uuid,
            'response_uuid' => $log->response_uuid,
            'send_date_time' => '2026-12-08T12:00:00+01:00',
            'sent_at' => now(),
            'request_body' => $request,
            'response_body' => $response,
            'request_sha256' => hash('sha256', $request),
            'response_sha256' => hash('sha256', $response),
        ]);
    }

    private function enableMontenegro(): void
    {
        $this->pemBundle = $this->certificateBundle();

        $settings = $this->company->settings;
        $settings->e_invoice_type = 'MONTENEGRO';
        $settings->montenegro_auto_fiscalize = false;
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
        $this->company->e_invoice_certificate = base64_encode($this->pemBundle);
        $this->company->save();

        $this->company = $this->company->fresh();

        $client = $this->client;
        $client->vat_number = '12345678';
        $client->saveQuietly();
    }

    private function certificateBundle(): string
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        $csr = openssl_csr_new(
            ['commonName' => 'Montenegro Proof Test', 'countryName' => 'ME', 'organizationName' => 'Invoice Ninja'],
            $resource,
            ['digest_alg' => 'sha256']
        );

        $certificate = openssl_csr_sign($csr, null, $resource, 365, ['digest_alg' => 'sha256']);

        openssl_pkey_export($resource, $keyPem);
        openssl_x509_export($certificate, $certPem);

        return $keyPem . "\n" . $certPem;
    }
}

