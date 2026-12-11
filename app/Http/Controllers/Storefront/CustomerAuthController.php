<?php

namespace App\Http\Controllers\Storefront;

use App\Services\CustomerAccountService;
use App\Services\StoreContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CustomerAuthController
{
    public function __construct(
        private StoreContext $storeContext,
        private CustomerAccountService $accounts
    ) {}

    public function register(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string|min:8',
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
        ]);

        $customer = $this->accounts->register($validated);
        $mailError = null;
        try {
            $this->accounts->issueVerification($customer);
        } catch (\Throwable $e) {
            $mailError = $e->getMessage();
        }

        return response()->json([
            'customer' => $customer->only(['public_id', 'email', 'first_name', 'last_name']),
            'mail_sent' => $mailError === null,
            'mail_error' => $mailError,
        ], 201);
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $store = $this->storeContext->get();
        $emailNormalized = strtolower(trim($validated['email']));

        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('email_normalized', $emailNormalized)
            ->first();

        if (!$customer || !Hash::check($validated['password'], $customer->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        // In production: issue token
        return response()->json([
            'customer' => $customer->only(['public_id', 'email', 'first_name', 'last_name']),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'public_id' => 'required|string',
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
        ]);

        $store = $this->storeContext->get();
        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('public_id', $validated['public_id'])
            ->firstOrFail();

        $customer->update([
            'first_name' => $validated['first_name'] ?? $customer->first_name,
            'last_name' => $validated['last_name'] ?? $customer->last_name,
            'phone' => $validated['phone'] ?? $customer->phone,
        ]);

        return response()->json([
            'customer' => $customer->only(['public_id', 'email', 'first_name', 'last_name', 'phone']),
        ]);
    }

    public function orders(Request $request)
    {
        $store = $this->storeContext->get();
        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('public_id', $request->query('public_id'))
            ->first();
        if (!$customer) return response()->json(['orders' => []]);
        $orders = \App\Models\Order::where('store_id', $store->id)
            ->where('customer_id', $customer->id)
            ->orderByDesc('created_at')
            ->get(['order_number', 'public_id', 'status', 'grand_total', 'created_at']);
        return response()->json(['orders' => $orders]);
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'public_id' => 'required|string',
            'current_password' => 'required|string',
            'password' => 'required|string|min:8',
        ]);

        $store = $this->storeContext->get();
        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('public_id', $validated['public_id'])
            ->firstOrFail();

        if (!Hash::check($validated['current_password'], $customer->password)) {
            return response()->json(['message' => 'Mot de passe actuel incorrect.'], 422);
        }

        $customer->update(['password' => Hash::make($validated['password'])]);

        return response()->json(['ok' => true]);
    }

    public function verify(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'code' => 'required|string|min:4',
        ]);

        $store = $this->storeContext->get();
        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('email_normalized', strtolower(trim($validated['email'])))
            ->firstOrFail();

        try {
            $customer = $this->accounts->verify($customer, $validated['code']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'customer' => $customer->only(['public_id', 'email', 'first_name', 'last_name', 'phone', 'promo_code']),
            'verified' => true,
        ]);
    }

    public function resend(Request $request)
    {
        $validated = $request->validate(['email' => 'required|email']);
        $store = $this->storeContext->get();
        $customer = \App\Models\Customer::where('store_id', $store->id)
            ->where('email_normalized', strtolower(trim($validated['email'])))
            ->firstOrFail();

        $this->accounts->issueVerification($customer);
        return response()->json(['ok' => true]);
    }

    public function previewPromo(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string',
            'email' => 'required|email',
            'subtotal' => 'required|numeric|min:0',
        ]);
        $store = $this->storeContext->get();
        $code = strtoupper(trim($validated['code']));
        $owner = \App\Models\Customer::where('store_id', $store->id)
            ->where('promo_code', $code)
            ->whereNotNull('email_verified_at')
            ->first();
        $email = strtolower(trim($validated['email']));
        if (!$owner || strtolower($owner->email_normalized) !== $email) {
            return response()->json(['valid' => false, 'message' => 'Code invalide pour cet email.'], 422);
        }
        $discount = round(((float) $validated['subtotal']) * 0.10, 2);
        return response()->json(['valid' => true, 'discount' => $discount, 'percent' => 10]);
    }
}
