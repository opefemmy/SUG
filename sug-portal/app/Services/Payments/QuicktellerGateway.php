<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Models\Payment;
use App\Services\SettingsService;

class QuicktellerGateway extends PaymentGatewayInterface
{
    protected $settings;
    protected $baseUrl;

    public function __construct(SettingsService $settings)
    {
        $this->settings = $settings;
        // Environment configuration takes precedence over database settings,
        // which prevents stale sandbox credentials from being used in live.
        $this->baseUrl = config('services.quickteller.base_url')
            ?: $this->settings->get('quickteller_base_url', 'https://sandbox.interswitchng.com/paymentgateway/api/v1');
    }

    /**
     * Get and cache an OAuth access token. The client secret never leaves the
     * server and is never written to the application log.
     */
    protected function accessToken(): string
    {
        $clientId = config('services.quickteller.client_id') ?: $this->settings->get('quickteller_client_id');
        $secret = config('services.quickteller.secret') ?: $this->settings->get('quickteller_secret');

        if (!$clientId || !$secret) {
            throw new \App\Exceptions\Payments\ConfigurationException(
                'Quickteller Client ID and Secret are not configured in settings.'
            );
        }

        $authUrl = config('services.quickteller.auth_url')
            ?: $this->settings->get('quickteller_auth_url', 'https://passport-sandbox.interswitchng.com/passport/oauth/token');
        $cacheKey = 'quickteller.access_token.' . sha1($authUrl . '|' . $clientId);

        return Cache::remember($cacheKey, now()->addMinutes(55), function () use ($authUrl, $clientId, $secret) {
            $response = Http::asForm()
                ->connectTimeout(10)
                ->timeout(20)
                ->withBasicAuth($clientId, $secret)
                ->acceptJson()
                ->post($authUrl, [
                    'grant_type' => 'client_credentials',
                    'scope' => 'profile',
                ]);

            if (!$response->successful() || !$response->json('access_token')) {
                Log::error('Quickteller OAuth token request failed.', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);
                throw new \App\Exceptions\Payments\PaymentGatewayException(
                    'Quickteller authentication failed. Check the environment and credentials.',
                    $response->status(),
                    $response->body()
                );
            }

            return $response->json('access_token');
        });
    }

    /**
     * Initialize a payment process using the API-First (Pay Bill) integration.
     */
    public function initializePayment(array $data): array
    {
        $merchantCode = config('services.quickteller.merchant_code') ?: $this->settings->get('quickteller_merchant_code');
        $payableCode = config('services.quickteller.payable_code') ?: $this->settings->get('quickteller_payable_code');

        if (!$merchantCode || !$payableCode) {
            throw new \App\Exceptions\Payments\ConfigurationException("Quickteller credentials (Merchant Code/Payable Code) are not configured in settings.");
        }

        // Interswitch requires amount in minor currency (kobo)
        $amountInKobo = (int)($data['amount'] * 100);

        $payload = [
            'merchantCode' => $merchantCode,
            'payableCode' => $payableCode,
            'amount' => (string) $amountInKobo,
            'redirectUrl' => $data['callback_url'] . '?reference=' . $data['reference'],
            'customerId' => $data['reference'],
            'currencyCode' => '566', // NGN
            'customerEmail' => $data['email'] ?? 'student@example.com',
            'transactionReference' => $data['reference'],
        ];

        try {
            Log::info("Quickteller: Initiating API-First payment for reference {$data['reference']}");

            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->accessToken(),
            ])->connectTimeout(10)->timeout(30)->post($this->baseUrl . '/paybill', $payload);

            if ($response->successful()) {
                $resData = $response->json();
                $paymentUrl = $resData['paymentUrl'] ?? null;

                if ($paymentUrl) {
                    return [
                        'payment_url' => $paymentUrl,
                        'reference' => $data['reference'],
                    ];
                }
                Log::error('Quickteller API response did not include a payment URL.', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);
                throw new \App\Exceptions\Payments\PaymentGatewayException(
                    'Quickteller did not return a payment link. Please try again later.',
                    $response->status(),
                    $response->body()
                );
            }

            Log::error('Quickteller payment-link request failed.', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
            throw new \App\Exceptions\Payments\PaymentGatewayException(
                'Quickteller payment initialization failed. Please try again later.',
                $response->status(),
                $response->body()
            );

        } catch (\App\Exceptions\Payments\PaymentGatewayException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new \App\Exceptions\Payments\PaymentGatewayException(
                "Quickteller Connection Exception: " . $e->getMessage(),
                500,
                null
            );
        }
    }

    /**
     * Verify a transaction using the official GetTransaction endpoint.
     * Returns 'success', 'failed', or 'pending'.
     */
    public function verifyTransaction(string $reference): string
    {
        $merchantCode = config('services.quickteller.merchant_code') ?: $this->settings->get('quickteller_merchant_code');

        try {
            // Official verification endpoint for collections
            $verifyUrl = config('services.quickteller.verify_url')
                ?: $this->settings->get('quickteller_verify_url', 'https://sandbox.interswitchng.com/collections/api/v1/gettransaction.json');

            $payment = Payment::where('transaction_ref', $reference)->first();
            if (!$payment) {
                Log::warning('Quickteller verification requested for unknown reference.', ['reference' => $reference]);
                return 'failed';
            }

            // Quickteller verification requires merchantcode, transactionreference and amount
            // Note: Since we don't have the amount here, we typically fetch it from the Payment model
            // However, based on the interface, we attempt verification with provided reference
            $response = Http::connectTimeout(10)->timeout(20)->get($verifyUrl, [
                'merchantcode' => $merchantCode,
                'transactionreference' => $reference,
                'amount' => (int) round(((float) $payment->amount) * 100),
            ]);

            if ($response->successful()) {
                $resData = $response->json();
                // Per documentation: ResponseCode "00" indicates success
                $responseCode = (string) ($resData['ResponseCode'] ?? $resData['data']['ResponseCode'] ?? '');
                $returnedReference = (string) ($resData['MerchantReference'] ?? $resData['data']['MerchantReference'] ?? '');
                $returnedAmount = (int) ($resData['Amount'] ?? $resData['data']['Amount'] ?? 0);
                $expectedAmount = (int) round(((float) $payment->amount) * 100);

                if ($responseCode === '00' && ($returnedReference !== $reference || $returnedAmount !== $expectedAmount)) {
                    Log::error('Quickteller verification mismatch.', [
                        'reference' => $reference,
                        'returned_reference' => $returnedReference,
                        'expected_amount' => $expectedAmount,
                        'returned_amount' => $returnedAmount,
                    ]);
                    return 'failed';
                }

                if ($responseCode === '00') {
                    return 'success';
                }

                if (in_array($responseCode, ['01', '02', '03'])) {
                    return 'failed';
                }

                return 'pending';
            }

            Log::error("Quickteller Verification API failed with status: " . $response->status() . " Body: " . $response->body());
        } catch (\Exception $e) {
            Log::error("Quickteller Verification Exception: " . $e->getMessage());
        }

        return 'pending';
    }

    /**
     * Handle Quickteller webhook notifications.
     */
    public function handleWebhook(array $payload, string $signature): bool
    {
        // Basic status check as per standard Interswitch webhook payloads
        return isset($payload['status']) && in_array(strtolower($payload['status']), ['successful', 'success']);
    }
}
