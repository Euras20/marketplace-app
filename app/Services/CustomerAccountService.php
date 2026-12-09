<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\GuestOrderClaim;
use App\Models\Order;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CustomerAccountService
{
    public function __construct(private StoreContext $storeContext) {}

    /**
     * Optional customer registration (store-scoped).
     */
    public function register(array $data): Customer
    {
        $store = $this->storeContext->get();

        $emailNormalized = strtolower(trim($data['email']));

        if (Customer::where('store_id', $store->id)->where('email_normalized', $emailNormalized)->exists()) {
            throw new \RuntimeException('An account with this email already exists in this store.');
        }

        $customer = Customer::create([
            'store_id' => $store->id,
            'email' => $data['email'],
            'email_normalized' => $emailNormalized,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'password' => Hash::make($data['password']),
            'account_status' => 'active',
        ]);

        return $customer;
    }

    public function issueVerification(Customer $customer): string
    {
        $code = (string) random_int(100000, 999999);
        $customer->update([
            'verification_code' => $code,
            'verification_expires_at' => now()->addMinutes(30),
        ]);

        $this->sendVerificationMail($customer, $code);
        return $code;
    }

    public function verify(Customer $customer, string $code): Customer
    {
        if (!$customer->verification_code || $customer->verification_code !== $code) {
            throw new \RuntimeException('Code invalide.');
        }
        if ($customer->verification_expires_at && now()->greaterThan($customer->verification_expires_at)) {
            throw new \RuntimeException('Code expiré.');
        }

        $promo = $customer->promo_code ?: ('JS-' . strtoupper(\Illuminate\Support\Str::random(6)));
        $customer->update([
            'email_verified_at' => now(),
            'verification_code' => null,
            'verification_expires_at' => null,
            'promo_code' => $promo,
        ]);

        return $customer->fresh();
    }

    /**
     * Start a guest-order claim. Sends a verification token (email).
     * Claim is only possible within the same store after email ownership is proven.
     */
    public function startGuestClaim(Order $order, string $email): GuestOrderClaim
    {
        $this->assertSameStore($order);

        $token = Str::random(64);

        return GuestOrderClaim::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'email' => $email,
            'claim_token_hash' => hash('sha256', $token),
        ]);

        // In production: queue email containing the plain token
    }

    /**
     * Complete claim after the customer proves email ownership.
     */
    public function completeGuestClaim(string $plainToken, Customer $customer): Order
    {
        $hash = hash('sha256', $plainToken);

        $claim = GuestOrderClaim::where('claim_token_hash', $hash)
            ->whereNull('claimed_at')
            ->firstOrFail();

        if ($claim->store_id !== $customer->store_id) {
            abort(403, 'Claim must stay within the same store.');
        }

        $order = $claim->order;

        $order->update(['customer_id' => $customer->id]);

        $claim->update([
            'claimed_at' => now(),
            'claimed_by_customer_id' => $customer->id,
        ]);

        return $order;
    }

    private function assertSameStore(Order $order): void
    {
        if ($order->store_id !== $this->storeContext->get()->id) {
            abort(404);
        }
    }

    public function sendVerificationMail(Customer $customer, string $code): void
    {
        $from = config('mail.from.address') ?: env('MAIL_FROM_ADDRESS', 'hello@jseurope.shop');
        $name = config('mail.from.name') ?: 'JS EUROPE';
        $key = env('RESEND_API_KEY');
        $who = e($customer->first_name ?: 'client');
        $safeCode = e($code);
        $html = '<div style="font-family:Arial,sans-serif;color:#1a1c1a;max-width:520px;margin:0 auto;padding:24px;">'
            . '<div style="color:#9d3e00;font-weight:700;letter-spacing:.08em;font-size:13px;">JS EUROPE</div>'
            . '<h1 style="font-size:22px;">Confirmez votre compte</h1>'
            . '<p>Bonjour ' . $who . ',</p>'
            . '<p>Voici votre code de vérification. Il est valable 30 minutes.</p>'
            . '<div style="font-size:32px;letter-spacing:8px;font-weight:700;color:#9d3e00;margin:18px 0;">' . $safeCode . '</div>'
            . '<p style="font-size:13px;color:#594238;">Si vous n’êtes pas à l’origine de cette demande, ignorez cet email.</p>'
            . '</div>';

        try {
            if ($key) {
                $response = \Illuminate\Support\Facades\Http::withToken($key)
                    ->post('https://api.resend.com/emails', [
                        'from' => $name . ' <' . $from . '>',
                        'to' => [$customer->email],
                        'subject' => 'Votre code de vérification JS EUROPE',
                        'html' => $html,
                    ]);
                if (!$response->successful()) {
                    throw new \RuntimeException('Resend ' . $response->status() . ': ' . $response->body());
                }
                return;
            }

            \Illuminate\Support\Facades\Mail::to($customer->email)->send(
                new \App\Mail\VerifyEmail($code, $customer->first_name ?: 'client')
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Verification email failed', [
                'customer' => $customer->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

}
