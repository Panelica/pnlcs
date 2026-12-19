<?php

namespace Modules\Gateways\Stapleport;

use App\Contracts\GatewayModuleInterface;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\PaymentFeeService;
use App\Services\PaymentService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class StapleportModule implements GatewayModuleInterface
{
    private const OK = ['success' => true, 'response' => 'success'];

    private const INVALID = ['success' => false, 'response' => 'fail', 'http_status' => 400];

    private const CONFLICT = ['success' => false, 'response' => 'fail', 'http_status' => 409];

    public function getModuleName(): string
    {
        return 'Stapleport Collect';
    }

    public function isTokenised(): bool
    {
        return false;
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'origin', 'label' => __('stapleport.origin'), 'type' => 'text', 'required' => true],
            ['name' => 'pid', 'label' => __('stapleport.pid'), 'type' => 'text', 'required' => true],
            ['name' => 'secret_key', 'label' => __('stapleport.key'), 'type' => 'password', 'required' => true],
            ['name' => 'sandbox', 'label' => __('stapleport.sandbox'), 'type' => 'yesno', 'default' => '1'],
        ];
    }

    public function capture(Invoice $invoice, float $amount, array $params = []): array
    {
        return ['success' => false, 'message' => __('stapleport.hosted')];
    }

    public function refund(string $transactionId, float $amount): array
    {
        return ['success' => false, 'message' => __('stapleport.refund')];
    }

    public function getPaymentForm(Invoice $invoice): string
    {
        $config = $this->settings();
        $money = $this->payableAmount($invoice);
        $notify = route('gateway.callback', 'stapleport');
        $return = route('client.invoices.index');
        if (! $config || ! $money || ! str_starts_with($notify, 'https://') || ! str_starts_with($return, 'https://')) {
            return e(__('stapleport.unavailable'));
        }

        $test = $config['sandbox'] === '1';
        $fields = $this->signed([
            'pid' => $config['pid'],
            'type' => $test ? 'usdsp' : 'usdt',
            'out_trade_no' => $this->reference($config, $invoice, $money),
            'name' => 'PNLCS invoice',
            'money' => $money,
            'notify_url' => $notify,
            'return_url' => $return,
        ], $config['secret_key']);

        $html = '<form method="post" action="'.e($config['origin']).'/submit.php">';
        foreach ($fields as $key => $value) {
            $html .= '<input type="hidden" name="'.$key.'" value="'.e($value).'">';
        }
        $label = $test ? __('stapleport.test', ['amount' => $money]) : __('stapleport.pay', ['amount' => $money]);

        return $html.'<button type="submit" class="btn btn-primary">'.e($label).'</button></form>';
    }

    public function processWebhook(array $data): array
    {
        $config = $this->settings();
        unset($data['_raw_payload'], $data['_headers']);
        if (! $config || $config['sandbox'] !== '0' || ! $this->validNotification($config, $data)) {
            return self::INVALID;
        }

        $id = explode('-', $data['out_trade_no'])[1];
        $invoice = Invoice::find($id);
        if (! $invoice || ! hash_equals($this->reference($config, $invoice, $data['money']), $data['out_trade_no'])) {
            return self::INVALID;
        }

        if (! $this->confirmed($config, $data)) {
            return ['success' => false, 'response' => 'fail', 'http_status' => 503];
        }

        $payment = Transaction::where('gateway', 'stapleport')->where('transaction_id', $data['trade_no'])->first();
        if ($payment) {
            return $payment->invoice_id === $invoice->id && $payment->client_id === $invoice->client_id
                && $payment->amount_in === $data['money'] ? self::OK : self::CONFLICT;
        }

        $invoice->refresh();
        if ($this->payableAmount($invoice) !== $data['money']
            || ! hash_equals($this->reference($config, $invoice, $data['money']), $data['out_trade_no'])) {
            return self::CONFLICT;
        }

        $amount = (float) $data['money'];
        $result = app(PaymentService::class)->applyPayment($invoice, 'stapleport', $data['trade_no'], $amount, [
            'require_payable' => true,
            'expected_balance' => $amount,
        ]);

        return $result['success'] ? self::OK : self::CONFLICT;
    }

    private function settings(): ?array
    {
        $settings = GatewaySettings::where('gateway', 'stapleport')->pluck('value', 'setting')->all();
        $origin = $settings['origin'] ?? '';
        if (($settings['active'] ?? '') !== '1' || ! in_array($settings['sandbox'] ?? '', ['0', '1'], true)
            || ! preg_match('~\Ahttps://[a-z0-9.-]+\.[a-z]{2,}\z~', $origin) || ! filter_var($origin, FILTER_VALIDATE_URL)
            || ! preg_match('/\A[1-9][0-9]{0,11}\z/', $settings['pid'] ?? '')
            || ! preg_match('/\A[!-~]{32,128}\z/', $settings['secret_key'] ?? '')) {
            return null;
        }

        return $settings;
    }

    private function payableAmount(Invoice $invoice): ?string
    {
        if ($invoice->source_currency !== 'USD' || ($invoice->billing_currency ?? 'USD') !== 'USD'
            || (float) ($invoice->exchange_rate ?? 1) !== 1.0
            || ! in_array(strtolower($invoice->status), ['unpaid', 'partially_paid', 'overdue'], true)
            || ($invoice->payment_method !== 'stapleport' && app(PaymentFeeService::class)->openLine($invoice))) {
            return null;
        }
        $due = $invoice->amountDue();

        return $due >= 0.01 && $due < 1e12 ? number_format($due, 2, '.', '') : null;
    }

    private function reference(array $config, Invoice $invoice, string $money): string
    {
        $order = implode('|', [$config['origin'], $config['pid'], $config['sandbox'], $invoice->id,
            $invoice->client_id, $invoice->getRawOriginal('created_at'), $money]);

        return 'pnlcs-'.$invoice->id.'-'.substr(hash_hmac('sha256', $order, $config['secret_key']), 0, 32);
    }

    private function signed(array $fields, string $key): array
    {
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $field => $value) {
            $pairs[] = $field.'='.$value;
        }

        return $fields + ['sign' => md5(implode('&', $pairs).$key), 'sign_type' => 'MD5'];
    }

    private function validNotification(array $config, array $data): bool
    {
        if (! request()->isMethod('GET') || count($data) !== 9 || ! $this->matchesQuery($data)
            || ($data['pid'] ?? null) !== $config['pid']
            || ($data['type'] ?? null) !== 'usdt' || ($data['name'] ?? null) !== 'PNLCS invoice'
            || ($data['trade_status'] ?? null) !== 'TRADE_SUCCESS' || ($data['sign_type'] ?? null) !== 'MD5') {
            return false;
        }

        $signature = $data['sign'] ?? '';
        unset($data['sign'], $data['sign_type']);

        return preg_match('/\A[0-9a-f]{32}\z/', $data['trade_no'] ?? '')
            && preg_match('/\Apnlcs-[1-9][0-9]{0,19}-[0-9a-f]{32}\z/', $data['out_trade_no'] ?? '')
            && preg_match('/\A(0|[1-9][0-9]{0,11})\.[0-9]{2}\z/', $data['money'] ?? '')
            && hash_equals($this->signed($data, $config['secret_key'])['sign'], $signature);
    }

    private function matchesQuery(array $remaining): bool
    {
        foreach (explode('&', request()->server('QUERY_STRING', '')) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (($remaining[$key] ?? null) !== urldecode($value)) {
                return false;
            }
            unset($remaining[$key]);
        }

        return $remaining === [];
    }

    private function confirmed(array $config, array $data): bool
    {
        $query = $this->signed([
            'act' => 'order',
            'pid' => $config['pid'],
            'out_trade_no' => $data['out_trade_no'],
            'trade_no' => $data['trade_no'],
        ], $config['secret_key']);

        try {
            $response = Http::asForm()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post($config['origin'].'/api.php', $query);
        } catch (ConnectionException) {
            return false;
        }

        $order = $response->json();
        if (! $response->ok() || ! is_array($order)) {
            return false;
        }

        $expected = [
            'code' => 1, 'pid' => (int) $config['pid'], 'status' => 1, 'collect_status' => 'paid',
            'type' => 'usdt', 'currency' => 'USDT', 'network' => 'bsc', 'name' => $data['name'],
            'out_trade_no' => $data['out_trade_no'], 'trade_no' => $data['trade_no'], 'money' => $data['money'],
        ];
        foreach ($expected as $key => $value) {
            if (($order[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
