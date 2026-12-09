<?php

namespace App\Services;

use App\Mail\OrderMail;
use App\Models\AdminUser;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\StorePaymentSetting;
use App\Models\StoreSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class NotificationService
{
    public function sendOrderEmail(Order $order, string $templateKey, string $recipient): ?EmailLog
    {
        $order->loadMissing('items');

        $log = EmailLog::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'recipient' => $recipient,
            'template_key' => $templateKey,
            'status' => EmailLog::STATUS_QUEUED,
        ]);

        try {
            $this->sendViaResend($order, $templateKey, $recipient);
            $this->markSent($log);
        } catch (\Throwable $e) {
            $this->markFailed($log, $e->getMessage());
            Log::warning('Order email failed', [
                'order' => $order->id,
                'template' => $templateKey,
                'error' => $e->getMessage(),
            ]);
        }

        return $log;
    }

    public function notifyCustomer(Order $order, string $templateKey): void
    {
        if (!$order->contact_email) {
            return;
        }
        $this->sendOrderEmail($order, $templateKey, $order->contact_email);
    }

    public function notifyAdminNewOrder(Order $order): void
    {
        $admin = AdminUser::query()->value('email');
        if (!$admin) {
            return;
        }
        $this->sendOrderEmail($order, 'admin_new_order', $admin);
    }

    private function company(Order $order): array
    {
        $store = $order->store ?? \App\Models\Store::find($order->store_id);
        $settings = StoreSetting::where('store_id', $order->store_id)->pluck('value', 'key');

        return [
            'name' => $store->name ?? 'Marketplace',
            'tagline' => $settings->get('tagline') ?? 'Votre commande',
            'support' => $settings->get('support_email') ?? $settings->get('email') ?? 'support@example.com',
            'phone' => $settings->get('phone') ?? '',
            'address' => $settings->get('address') ?? '',
        ];
    }

    private function paymentInfo(Order $order): array
    {
        $setting = StorePaymentSetting::where('store_id', $order->store_id)
            ->where('is_enabled', true)
            ->orderBy('id')
            ->first();

        $details = $setting?->account_details ?? [];

        return [
            'beneficiary' => $details['beneficiary'] ?? null,
            'iban' => $details['iban'] ?? null,
            'bic' => $details['bic'] ?? null,
            'instructions' => $setting?->instructions,
        ];
    }

    public function queueOrderEmail(Order $order, string $templateKey, string $recipient): EmailLog
    {
        return $this->sendOrderEmail($order, $templateKey, $recipient) ?? EmailLog::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'recipient' => $recipient,
            'template_key' => $templateKey,
            'status' => EmailLog::STATUS_FAILED,
        ]);
    }

    public function markSent(EmailLog $log, ?string $providerMessageId = null): void
    {
        $log->update([
            'status' => EmailLog::STATUS_SENT,
            'provider_message_id' => $providerMessageId,
            'sent_at' => now(),
        ]);
    }

    public function markFailed(EmailLog $log, string $reason): void
    {
        $log->update([
            'status' => EmailLog::STATUS_FAILED,
            'failure_reason' => $reason,
        ]);
    }

    private function sendViaResend(Order $order, string $templateKey, string $recipient): void
    {
        $key = env('RESEND_API_KEY') ?: env('MAIL_PASSWORD');
        if (!$key) {
            throw new \RuntimeException('Resend key missing.');
        }
        $from = env('MAIL_FROM_ADDRESS', 'hello@jseurope.shop');
        $fromName = env('MAIL_FROM_NAME', 'JS EUROPE');
        $company = $this->company($order);
        $payment = $this->paymentInfo($order);
        $titles = [
            'invoice' => 'Votre facture',
            'pending_verification' => 'Paiement en vérification',
            'receipt' => 'Merci, paiement confirmé',
            'admin_new_order' => 'Nouvelle commande',
        ];
        $heading = $titles[$templateKey] ?? 'Commande';
        $rows = '';
        foreach ($order->items as $item) {
            $rows .= '<tr><td style="padding:6px 0;">' . e($item->product_name_snapshot) . '</td><td>' . e($item->quantity) . '</td><td style="text-align:right;">' . e($item->line_total) . ' €</td></tr>';
        }
        $html = '<div style="font-family:Arial,sans-serif;color:#1a1c1a;max-width:560px;margin:0 auto;padding:24px;">'
            . '<div style="color:#9d3e00;font-weight:700;">' . e($company['name'] ?? 'JS EUROPE') . '</div>'
            . '<h1 style="font-size:22px;">' . e($heading) . '</h1>'
            . '<p>Commande <strong>' . e($order->order_number) . '</strong></p>'
            . '<table style="width:100%;border-collapse:collapse;">' . $rows . '</table>'
            . '<p>Total : <strong>' . e($order->grand_total) . ' ' . e($order->currency_code) . '</strong></p>'
            . '<p>IBAN : ' . e($payment['iban'] ?? '') . '<br>BIC : ' . e($payment['bic'] ?? '') . '</p>'
            . '<p style="font-size:13px;color:#594238;">Support : ' . e($company['support'] ?? '') . '</p>'
            . '</div>';

        $response = \Illuminate\Support\Facades\Http::withToken($key)->timeout(8)->post('https://api.resend.com/emails', [
            'from' => $fromName . ' <' . $from . '>',
            'to' => [$recipient],
            'subject' => $heading . ' – ' . $order->order_number,
            'html' => $html,
        ]);
        if (!$response->successful()) {
            throw new \RuntimeException('Resend ' . $response->status() . ': ' . $response->body());
        }
    }
}
