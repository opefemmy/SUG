<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PaymentConfigController extends Controller
{
    protected $settingsService;

    public function __construct(SettingsService $settingsService)
    {
        $this->settingsService = $settingsService;
    }

    public function index(): View
    {
        $config = $this->settingsService->getGroup('payments');

        // Define the required keys for each gateway to ensure they appear in the form
        $defaultKeys = [
            'enabled_gateways' => 'paystack',
            'paystack_public_key' => '',
            'paystack_secret_key' => '',
            'paystack_logo' => '',
            'flutterwave_public_key' => '',
            'flutterwave_secret_key' => '',
            'flutterwave_logo' => '',
            'remita_merchant_id' => '',
            'remita_api_key' => '',
            'remita_logo' => '',
            'opay_merchant_id' => '',
            'opay_public_key' => '',
            'opay_secret_key' => '',
            'opay_base_url' => 'https://testapi.opaycheckout.com/api/v1/international',
            'opay_pay_method' => '',
            'opay_logo' => '',
            'quickteller_merchant_code' => '',
            'quickteller_payable_code' => '',
            'quickteller_client_id' => '',
            'quickteller_secret' => '',
            'quickteller_base_url' => 'https://sandbox.interswitchng.com/paymentgateway/api/v1',
            'quickteller_auth_url' => 'https://passport-sandbox.interswitchng.com/passport/oauth/token',
            'quickteller_verify_url' => 'https://sandbox.interswitchng.com/collections/api/v1/gettransaction.json',
            'quickteller_logo' => '',
        ];

        $config = array_merge($defaultKeys, $config);

        return view('admin.payments.config', compact('config'));
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'payments.enabled_gateways' => 'required|array',
            'payments.paystack_public_key' => 'nullable|string',
            'payments.paystack_secret_key' => 'nullable|string',
            'payments.paystack_logo' => 'nullable|image|max:2048',
            'payments.flutterwave_public_key' => 'nullable|string',
            'payments.flutterwave_secret_key' => 'nullable|string',
            'payments.flutterwave_logo' => 'nullable|image|max:2048',
            'payments.remita_merchant_id' => 'nullable|string',
            'payments.remita_api_key' => 'nullable|string',
            'payments.remita_logo' => 'nullable|image|max:2048',
            'payments.opay_merchant_id' => 'nullable|string',
            'payments.opay_public_key' => 'nullable|string',
            'payments.opay_secret_key' => 'nullable|string',
            'payments.opay_base_url' => 'nullable|string',
            'payments.opay_pay_method' => 'nullable|string',
            'payments.opay_logo' => 'nullable|image|max:2048',
            'payments.quickteller_merchant_code' => 'nullable|string',
            'payments.quickteller_payable_code' => 'nullable|string',
            'payments.quickteller_client_id' => 'nullable|string',
            'payments.quickteller_secret' => 'nullable|string',
            'payments.quickteller_base_url' => 'nullable|string',
            'payments.quickteller_auth_url' => 'nullable|url',
            'payments.quickteller_verify_url' => 'nullable|url',
            'payments.quickteller_logo' => 'nullable|image|max:2048',
        ]);

        foreach ($request->payments as $key => $value) {
            // Do not erase an existing secret when the masked password field
            // is intentionally left blank during an unrelated settings edit.
            if (in_array($key, ['paystack_secret_key', 'flutterwave_secret_key', 'opay_secret_key', 'quickteller_secret'], true)
                && $value === '') {
                continue;
            }

            $saveValue = $value;

            if ($key === 'enabled_gateways' && is_array($value)) {
                $saveValue = implode(',', $value);
            } elseif ($request->hasFile("payments.{$key}")) {
                $file = $request->file("payments.{$key}");
                $filename = time() . '_' . $file->getClientOriginalName();
                $saveValue = $file->storeAs('branding/payments', $filename, 'public');
            }

            $this->settingsService->set($key, $saveValue, 'payments');
        }

        return redirect()->back()->with('success', 'Payment configuration updated successfully.');
    }
}
