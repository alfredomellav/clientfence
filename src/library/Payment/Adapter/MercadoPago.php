<?php

declare(strict_types=1);

/**
 * ClientFence: Mercado Pago (Checkout Pro), for payments in Chilean pesos (CLP) and the other currencies Mercado Pago
 * takes. The client pays an invoice's balance on Mercado Pago's page: a payment preference is made through the API (its
 * external_reference and metadata name the invoice and this site) and the invoice page links to its address. Mercado Pago
 * sends the client back to ipn.php (back_urls, which then shows the invoice) and calls the same address with its payment
 * notification (notification_url). Either way the payment is always read back from the API with the access token, so only
 * this site's payments made here pay an invoice. A payment still pending (cash, transfers) is read back by the cron until
 * Mercado Pago settles it. Staff refunds and chargebacks go through the payments API. One-time payments only: saved cards
 * are not supported. Follows Mercado Pago's API documentation; not tested against a live Mercado Pago account yet.
 */
class Payment_Adapter_MercadoPago implements ClientFence\InjectionAwareInterface
{
    /** Currencies Mercado Pago takes (one per country of the seller's account). */
    private const CURRENCIES = ['CLP', 'ARS', 'BRL', 'COP', 'MXN', 'PEN', 'UYU'];

    protected ?Pimple\Container $di = null;

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public function __construct(private array $config)
    {
        if ($this->token() === '') {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Mercado Pago', ':missing' => ($this->testMode() ? 'test' : 'live') . ' access token'], 4001);
        }
    }

    public static function getConfig(): array
    {
        return [
            'title' => 'Mercado Pago',
            // The card icon on the payment method lists (Invoice/Receipts.php markLogo()): Mercado Pago's handshake.
            'mark' => 'mercadopago.svg',
            // Datandes: the line under the method's name when "client_note" is empty (Invoice/Receipts.php).
            'client_note' => 'Pay with Redcompra, a credit, debit or prepaid card, or your Mercado Pago account.',
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => __trans('Payments on Mercado Pago\'s payment page (Checkout Pro), with the payment methods turned on for your Mercado Pago account: cards, bank transfer and others. The invoice must be in the currency of your Mercado Pago account (CLP for Chile).'),
            'form' => [
                'access_token' => ['password', ['label' => __trans('Live access token:'), 'secret' => true, 'description' => __trans('Mercado Pago: Your integrations, your application, Production credentials, Access Token (it starts with APP_USR-).')]],
                'test_access_token' => ['password', ['label' => __trans('Test access token:'), 'secret' => true, 'description' => __trans('The access token of the test credentials of your application, or of a test seller account.')]],
                // Datandes: the line under the method's name on the payment method lists (Invoice/Receipts.php).
                'client_note' => ['text', ['label' => __trans('Payment methods shown to clients:'), 'required' => false, 'description' => __trans('Optional. The line under Mercado Pago on the invoice and checkout, e.g. "Redcompra, credit and debit cards or Mercado Pago balance". List only the payment methods your Mercado Pago account offers. Empty: "Pay with Redcompra, a credit, debit or prepaid card, or your Mercado Pago account."')]],
                'webhook_secret' => ['password', ['label' => __trans('Webhook secret signature:'), 'secret' => true, 'description' => __trans('Recommended. Mercado Pago: Your integrations, your application, Webhooks (not IPN), Secret signature. When set, notifications Mercado Pago sends without a valid signature are refused. Payments are always read back from Mercado Pago either way. Each payment page names its own notification address, so no URL needs to be set in the Webhooks form; if you set one there, add ?gateway_id=<the ID of this gateway> to it.')]],
            ],
        ];
    }

    public function gatewayId(): int
    {
        return (int) ($this->config['gateway_id'] ?? 0);
    }

    public function testMode(): bool
    {
        return !empty($this->config['test_mode']);
    }

    /** Refunds (Invoice ServiceSubscription::gatewayCan()) always go to Mercado Pago. */
    public function hasApiKeys(): bool
    {
        return true;
    }

    /** On saving the gateway: Mercado Pago accepts the access token (it answers for the account's user). */
    public function testConnection(): void
    {
        $reply = $this->call('GET', '/users/me');
        if (isset($reply['http'])) {
            throw new ClientFence\InformationException('Mercado Pago refused the access token: :error', [':error' => $this->error($reply)]);
        }
    }

    /** The button that sends the client to Mercado Pago's page to pay the invoice's balance. */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $invoice_id, 'Invoice not found');
        $text = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (!in_array(strtoupper((string) $invoice->currency), self::CURRENCIES, true)) {
            return '<p>' . $text(__trans('Mercado Pago does not take payments in :currency.', [':currency' => (string) $invoice->currency])) . '</p>';
        }

        try {
            $url = $this->checkoutUrl($invoice);
        } catch (Throwable $e) {
            $this->di['logger']->warning('Mercado Pago: the payment page was not started: %s', $e->getMessage());

            return '<p>' . $text(__trans('Mercado Pago is not available right now. Please try again later.')) . '</p>';
        }
        $html = '<p><a class="btn btn-primary" href="' . $text($url) . '" id="mercadopago_pay">' . $text(__trans('Pay with Mercado Pago')) . '</a></p>';
        if (!empty($this->config['auto_redirect'])) {
            $html .= '<script nonce="' . ClientFence\Csp::nonce() . '">document.addEventListener("DOMContentLoaded", function () { location.assign(document.getElementById("mercadopago_pay").href); });</script>';
        }

        return $html;
    }

    /**
     * Mercado Pago's page for paying an invoice's balance: its address. The preference is kept for an hour for the same
     * balance, so showing the invoice again does not make a new one each time.
     */
    public function checkoutUrl(Model_Invoice $invoice): string
    {
        $fields = $this->preference($invoice);
        $key = 'clientfence_mercadopago_' . md5($this->gatewayId() . '|' . (int) $this->testMode() . '|' . json_encode($fields));
        $item = $this->di['cache']->getItem($key);
        if ($item->isHit()) {
            return (string) $item->get();
        }
        $reply = $this->call('POST', '/checkout/preferences', $fields);
        // Only an application's test credentials (TEST-…) open the sandbox page. A test seller account's token is an
        // APP_USR-… one: its preference is a test one already and Mercado Pago opens it at init_point, as a live one.
        $url = (string) (str_starts_with($this->token(), 'TEST-') ? ($reply['sandbox_init_point'] ?? '') : ($reply['init_point'] ?? ''));
        if ($url === '' || !str_starts_with($url, 'https://')) {
            throw new ClientFence\InformationException('Mercado Pago did not start the payment: :error', [':error' => $this->error($reply)]);
        }
        $item->set($url);
        $item->expiresAfter(3600);
        $this->di['cache']->save($item);

        return $url;
    }

    /** The payment preference of an invoice's balance: external_reference and metadata name the invoice and this site. */
    public function preference(Model_Invoice $invoice): array
    {
        $service = $this->di['mod_service']('Invoice');
        $client = $this->di['db']->getExistingModelById('Client', (int) $invoice->client_id, 'Client not found');
        $currency = strtoupper((string) $invoice->currency);
        $site = ClientFence\Site::current($this->di)->url;
        // Back to ipn.php, which records the payment and then shows the invoice (Mercado Pago adds payment_id and status).
        $back = $site . 'ipn.php?' . http_build_query(['gateway_id' => $this->gatewayId(), 'invoice_id' => (int) $invoice->id, 'invoice_hash' => $invoice->hash, 'redirect' => 1]);
        $fields = [
            'items' => [[
                'id' => 'invoice-' . (int) $invoice->id,
                'title' => mb_substr(__trans('Invoice :number', [':number' => (string) $service->toApiArray($invoice)['serie_nr']]), 0, 250),
                'quantity' => 1,
                'currency_id' => $currency,
                'unit_price' => $this->amount($service->getBalanceDue($invoice), $currency),
            ]],
            // Not in test mode: the client's address is usually a real Mercado Pago user, and a test payment between a test
            // seller and a real buyer fails ("Una de las partes con la que intentas hacer el pago es de prueba").
            'payer' => $this->testMode() ? [] : array_filter([
                'email' => (string) $client->email,
                'name' => mb_substr((string) $client->first_name, 0, 100),
                'surname' => mb_substr((string) $client->last_name, 0, 100),
            ]),
            'external_reference' => 'cf' . (int) $invoice->id,
            'metadata' => ['clientfence' => 'pay', 'invoice_id' => (int) $invoice->id, 'client_id' => (int) $invoice->client_id, 'site' => INSTANCE_ID],
            'back_urls' => ['success' => $back, 'pending' => $back, 'failure' => $back],
            'statement_descriptor' => mb_substr((string) ($this->di['mod_service']('system')->getParamValue('company_name') ?: 'ClientFence'), 0, 22),
        ];
        if ($fields['payer'] === []) {
            unset($fields['payer']);
        }
        // Mercado Pago sends the client back by itself after an approved payment only to an HTTPS address it can reach.
        if (self::reachable($site) && str_starts_with($site, 'https://')) {
            $fields['auto_return'] = 'approved';
            $fields['notification_url'] = $site . 'ipn.php?' . http_build_query(['gateway_id' => $this->gatewayId(), 'invoice_id' => (int) $invoice->id]);
        }

        return $fields;
    }

    /** Whether Mercado Pago can call this address: not localhost, .localhost or a private IP. */
    public static function reachable(string $url): bool
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        return $host !== 'localhost' && !str_ends_with($host, '.localhost')
            && (filter_var($host, FILTER_VALIDATE_IP) === false || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
    }

    /** Sends money of a payment back (staff refunds): Mercado Pago's refund ID. */
    public function refundPayment(string $transactionId, float $amount, string $currency): string
    {
        if (preg_match('/^\d{1,20}$/', $transactionId) !== 1) {
            throw new ClientFence\InformationException('Mercado Pago refunds only its own payments.');
        }
        // The idempotency key is new for each request, so a refund asked for twice is made twice.
        $reply = $this->call('POST', '/v1/payments/' . $transactionId . '/refunds', ['amount' => $this->amount($amount, $currency)], ['X-Idempotency-Key' => bin2hex(random_bytes(16))]);
        if (empty($reply['id'])) {
            throw new ClientFence\InformationException('Mercado Pago did not make the refund: :error', [':error' => $this->error($reply)]);
        }

        return (string) $reply['id'];
    }

    /**
     * The client's return (get.payment_id) or Mercado Pago's notification to ipn.php (JSON body data.id, or data.id in the
     * address). The payment is read back from Mercado Pago and recorded on its invoice. Notices of other things than
     * payments (merchant orders) are noted and ignored.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $body = json_decode((string) ($data['http_raw_post_data'] ?? ''), true);
        $body = is_array($body) ? $body : [];
        $get = array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', (array) ($data['get'] ?? []));
        $type = (string) ($body['type'] ?? $get['type'] ?? $get['topic'] ?? '');
        // Notices of other things than payments (merchant orders, chargebacks, claims: topic_*_wh) name their own
        // object in data.id, never a payment: noted and ignored, whatever they carry.
        if ($type !== '' && $type !== 'payment') {
            $this->di['dbal']->update('`transaction`', ['txn_status' => mb_substr($type, 0, 255), 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'Mercado Pago notice of ' . $type . ' ignored.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => (int) $id]);

            return;
        }
        // The notification's data.id: the address first (PHP reads "data.id" as data_id), as Mercado Pago signs it; the
        // JSON body carries the same id. Mercado Pago's older IPN notices name the payment in "id".
        $notified = (string) ($get['data_id'] ?? $get['data.id'] ?? $body['data']['id'] ?? ($type === 'payment' ? ($get['id'] ?? '') : ''));
        $returned = (string) ($get['payment_id'] ?? $get['collection_id'] ?? '');
        $paymentId = $notified !== '' ? $notified : $returned;
        // The client's return without a payment ("null": they left Mercado Pago's page without paying, or a failed try
        // on the failure address): nothing to record, and no failed-payment notice to staff for it.
        if ($notified === '' && isset($get['redirect']) && preg_match('/^\d{1,20}$/', $paymentId) !== 1) {
            $this->di['dbal']->update('`transaction`', ['txn_status' => 'abandoned', 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'The client came back from Mercado Pago without a payment.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => (int) $id]);

            return;
        }
        if (preg_match('/^\d{1,20}$/', $paymentId) !== 1) {
            throw new Payment_Exception('Mercado Pago notice names no payment');
        }
        if ($notified !== '' && !$this->signed($data, $notified)) {
            throw new Payment_Exception('Mercado Pago notice is not signed with this secret signature');
        }
        $this->recordPayment($api_admin, (int) $id, $paymentId);
    }

    /**
     * Whether a notification carries Mercado Pago's signature (x-signature: ts=..,v1=hmac-sha256 of
     * "id:<data.id>;request-id:<x-request-id>;ts:<ts>;" with the secret signature). Always true without a secret set.
     */
    private function signed(array $data, string $paymentId): bool
    {
        $secret = trim((string) ($this->config['webhook_secret'] ?? ''));
        if ($secret === '') {
            return true;
        }
        $server = (array) ($data['server'] ?? []);
        $header = (string) ($server['HTTP_X_SIGNATURE'] ?? '');
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$name] = $value;
        }
        if (($parts['ts'] ?? '') === '' || ($parts['v1'] ?? '') === '') {
            return false;
        }
        $manifest = 'id:' . strtolower($paymentId) . ';' . (($server['HTTP_X_REQUEST_ID'] ?? '') !== '' ? 'request-id:' . $server['HTTP_X_REQUEST_ID'] . ';' : '') . 'ts:' . $parts['ts'] . ';';

        return hash_equals(hash_hmac('sha256', $manifest, $secret), strtolower($parts['v1']));
    }

    /** A payment as Mercado Pago reports it: recorded on transaction $id and applied to its invoice once. */
    private function recordPayment($api_admin, int $id, string $paymentId): void
    {
        $payment = $this->call('GET', '/v1/payments/' . $paymentId);
        if ((string) ($payment['id'] ?? '') !== $paymentId) {
            throw new Payment_Exception('Mercado Pago payment :id was not found: :error', [':id' => $paymentId, ':error' => $this->error($payment)]);
        }
        // Only payments made by this install name an invoice: one of another shop on the same Mercado Pago account pays nothing.
        $invoiceId = (int) ($payment['metadata']['invoice_id'] ?? 0);
        if (($payment['metadata']['clientfence'] ?? '') !== 'pay' || $invoiceId < 1 || ($payment['metadata']['site'] ?? '') !== INSTANCE_ID || ($payment['external_reference'] ?? '') !== 'cf' . $invoiceId) {
            throw new Payment_Exception('Mercado Pago payment :id is not for a ClientFence invoice', [':id' => $paymentId]);
        }
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoiceId, 'Invoice not found');
        if ((int) ($payment['metadata']['client_id'] ?? 0) !== (int) $invoice->client_id) {
            throw new Payment_Exception('Mercado Pago payment :id is not for a ClientFence invoice', [':id' => $paymentId]);
        }
        $amount = round((float) ($payment['transaction_amount'] ?? 0), 2);
        $currency = strtoupper((string) ($payment['currency_id'] ?? ''));
        $status = (string) ($payment['status'] ?? '');
        $db = $this->di['dbal'];
        $row = ['invoice_id' => $invoice->id, 'txn_id' => $paymentId, 'type' => 'mercadopago', 'amount' => $amount, 'currency' => $currency, 'updated_at' => date('Y-m-d H:i:s')];
        // The client's return, Mercado Pago's notification and the cron may handle the same payment at once: one at a time.
        ClientFence\Tools::withLock($this->di, 'cf:mercadopago-payment:' . $paymentId, function () use ($api_admin, $id, $paymentId, $invoice, $amount, $currency, $row, $status, $payment, $db): void {
            // A payment that was clearing stays on, and is settled on, the one row that waited for it, so it counts once.
            $pending = $db->fetchOne("SELECT id FROM `transaction` WHERE txn_id = ? AND gateway_id = ? AND status = ? AND txn_status = 'processing' AND id <> ? ORDER BY id LIMIT 1", [$paymentId, $this->gatewayId(), Model_Transaction::STATUS_RECEIVED, $id]);
            if ($pending !== false) {
                $db->update('`transaction`', ['txn_id' => $paymentId, 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'Payment ' . $paymentId . ': transaction #' . $pending . '.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
                $id = (int) $pending;
            }
            if (in_array($status, ['pending', 'in_process', 'authorized'], true)) {
                // The cron reads it back until Mercado Pago settles it. Only on a row still waiting: a stale answer never
                // turns a recorded payment back into a pending one.
                $db->update('`transaction`', $row + ['txn_status' => 'processing', 'status' => Model_Transaction::STATUS_RECEIVED, 'error' => 'Mercado Pago payment is ' . $status], ['id' => $id, 'status' => Model_Transaction::STATUS_RECEIVED]);

                return;
            }
            if ($status === 'charged_back') {
                $this->chargeback($id, $paymentId, $invoice, $amount);

                return;
            }
            if (!in_array($status, ['approved', 'refunded'], true)) {
                $db->update('`transaction`', $row + ['txn_status' => $status, 'status' => Model_Transaction::STATUS_ERROR, 'error' => 'Mercado Pago payment not completed: ' . $this->error($payment)], ['id' => $id, 'status' => Model_Transaction::STATUS_RECEIVED]);

                return;
            }
            if ($status === 'refunded') {
                // Refunded at Mercado Pago (a staff refund here, or on its dashboard): nothing is applied again.
                $db->update('`transaction`', ['txn_id' => $paymentId, 'txn_status' => 'refunded', 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'Mercado Pago payment ' . $paymentId . ' is refunded.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id, 'status' => Model_Transaction::STATUS_RECEIVED]);

                return;
            }
            $this->applyPayment($api_admin, $id, $paymentId, $invoice, $amount, $currency, $row);
        });
    }

    /** A chargeback of a payment recorded here: taken back on its invoice once (as Stripe's disputes), noted on transaction $id. */
    private function chargeback(int $id, string $paymentId, Model_Invoice $invoice, float $charged): void
    {
        $db = $this->di['dbal'];
        $recorded = $db->fetchAssociative("SELECT id, amount FROM `transaction` WHERE txn_id = ? AND type = 'mercadopago' AND status = ? AND txn_status = 'Completed' ORDER BY id LIMIT 1", [$paymentId, Model_Transaction::STATUS_PROCESSED]);
        // Mercado Pago calls the notification again for later changes of the payment: the chargeback counts once.
        if ($recorded === false || (int) $recorded['id'] === $id
            || $db->fetchOne("SELECT 1 FROM `transaction` WHERE txn_id = ? AND type = 'mercadopago_chargeback' AND status = ?", [$paymentId, Model_Transaction::STATUS_PROCESSED]) !== false) {
            return;
        }
        $note = $this->di['mod_service']('Invoice')->chargeback($invoice, min($charged, (float) $recorded['amount']), sprintf('Mercado Pago chargeback of payment %s.', $paymentId));
        $db->update('`transaction`', ['invoice_id' => $invoice->id, 'txn_id' => $paymentId, 'type' => 'mercadopago_chargeback', 'txn_status' => 'charged_back', 'status' => Model_Transaction::STATUS_PROCESSED, 'error' => null, 'note' => $note, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    /** Applies an approved payment to its invoice, never twice. */
    private function applyPayment($api_admin, int $id, string $paymentId, Model_Invoice $invoice, float $amount, string $currency, array $row): void
    {
        $db = $this->di['dbal'];
        // Applied already ("Process again", the return after the notification, another Mercado Pago gateway): never twice.
        $done = $db->fetchOne("SELECT id FROM `transaction` WHERE txn_id = ? AND type = 'mercadopago' AND status = ? AND txn_status = ? ORDER BY id LIMIT 1", [$paymentId, Model_Transaction::STATUS_PROCESSED, 'Completed']);
        if ($done !== false) {
            if ((int) $done !== $id) {
                // amount null: a row that waited for this payment must not count it in the paid totals again.
                $db->update('`transaction`', ['txn_id' => $paymentId, 'amount' => null, 'status' => Model_Transaction::STATUS_PROCESSED, 'note' => 'Payment ' . $paymentId . ' was already recorded on transaction #' . $done . '.', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
            }

            return;
        }
        if ($currency !== strtoupper((string) $invoice->currency)) {
            throw new Payment_Exception('Mercado Pago payment :id is in :currency, the invoice in :invoice', [':id' => $paymentId, ':currency' => $currency, ':invoice' => $invoice->currency]);
        }
        $service = $this->di['mod_service']('Invoice');
        $service->validatePaymentAmount($amount, $service->getBalanceDue($invoice), $invoice);
        $db->update('`transaction`', $row + ['txn_status' => 'Completed'], ['id' => $id]);
        // As PayPal: the payment goes to the client's credit, which then pays the invoice.
        // A retry after a try that failed once the payment was credited.
        if (!ClientFence\Mod\Client\Service::hasGatewayCredit($db, 'MercadoPago', $paymentId)) {
            $api_admin->client_balance_add_funds(['id' => $invoice->client_id, 'amount' => $amount, 'description' => 'Mercado Pago payment ' . $paymentId, 'type' => 'MercadoPago', 'rel_id' => $paymentId]);
        }
        if ($service->isInvoiceTypeDeposit($invoice)) {
            $service->markAsPaid($invoice);
        } else {
            if (!$invoice->approved) {
                $service->approveInvoice($invoice, ['use_credits' => false]);
            }
            $api_admin->invoice_pay_with_credits(['id' => $invoice->id]);
        }
        $db->update('`transaction`', ['status' => Model_Transaction::STATUS_PROCESSED, 'error' => null, 'error_code' => null, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    /**
     * Mercado Pago's amount: a number with the currency's decimals, a whole number for CLP (Mercado Pago takes no
     * decimals in pesos). An invoice balance with more decimals than the currency (CLP 11888,10 after tax) is rounded
     * up, so the payment always covers the balance; the few pesos over stay as the client's credit.
     */
    private function amount(float $amount, string $currency): int|float
    {
        $digits = Symfony\Component\Intl\Currencies::exists($currency) ? Symfony\Component\Intl\Currencies::getFractionDigits($currency) : 2;
        // round() first: a float balance such as 11888.10 may be 11888.0999..., and ceil() would otherwise take it right.
        $amount = ceil(round($amount * 10 ** $digits, 6)) / 10 ** $digits;

        return $digits === 0 ? (int) $amount : round($amount, $digits);
    }

    /** Mercado Pago's API with the access token of the current mode: the reply (http: the status of a refused call). No answer throws Payment_Exception. */
    private function call(string $method, string $path, array $fields = [], array $headers = []): array
    {
        try {
            $response = $this->di['http_client']->request($method, 'https://api.mercadopago.com' . $path, [
                'timeout' => 60,
                'auth_bearer' => $this->token(),
                'headers' => $headers,
            ] + ($fields === [] ? [] : ['json' => $fields]));
            $status = $response->getStatusCode();
            $reply = (json_decode($response->getContent(false), true) ?: []) + ($status >= 400 ? ['http' => $status] : []);
        } catch (Throwable $e) {
            throw new Payment_Exception('Mercado Pago did not answer :path: :error', [':path' => $path, ':error' => $e->getMessage()]);
        }

        return $reply;
    }

    /** Mercado Pago's answer: an error's message, else a payment's status detail, with the HTTP status of a refused call. */
    private function error(array $reply): string
    {
        $text = $reply['message'] ?? $reply['error'] ?? $reply['status_detail'] ?? $reply['status'] ?? 'unknown error';

        return trim((string) (is_scalar($text) ? $text : 'unknown error') . (isset($reply['http']) ? ' (HTTP ' . $reply['http'] . ')' : ''));
    }

    private function token(): string
    {
        return trim((string) ($this->config[$this->testMode() ? 'test_access_token' : 'access_token'] ?? ''));
    }
}
