<?php

declare(strict_types=1);

/**
 * ClientFence: Mercado Pago (Payment_Adapter_MercadoPago): the payment preference, payments read back from the payments
 * API (the client's return and the notification), the notification signature, pending payments, chargebacks and refunds.
 * Mercado Pago's replies come from a mock HTTP client ("METHOD path" => reply), the tables from in-memory SQLite.
 */

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function mpModel(string $class, array $values): object
{
    $model = new $class();
    $model->loadBean(new Tests\Helpers\DummyBean());
    foreach ($values as $key => $value) {
        $model->{$key} = $value;
    }

    return $model;
}

/**
 * An adapter (gateway 3, test mode) whose API calls get $replies ("METHOD /path" => reply, a callable of the JSON body, or
 * [status, reply] for an error), recorded in $world->calls as [method path, body, authorization, headers]. Invoice #5 of
 * client #7 is in $currency with 12500 due.
 */
function mpWorld(array $replies, string $currency = 'CLP', array $config = []): object
{
    $world = new stdClass();
    $world->calls = [];
    $http = new MockHttpClient(function (string $method, string $url, array $options) use ($replies, $world): MockResponse {
        $key = $method . ' ' . parse_url($url, PHP_URL_PATH);
        $body = json_decode((string) ($options['body'] ?? ''), true);
        $world->calls[] = [$key, $body, $options['normalized_headers']['authorization'][0] ?? '', $options['normalized_headers'] ?? []];
        $reply = $replies[$key] ?? [404, ['message' => 'Unexpected', 'status' => 404]];
        $reply = is_callable($reply) ? $reply($body) : $reply;
        [$status, $reply] = is_int($reply[0] ?? null) && array_key_exists(1, $reply) ? $reply : [200, $reply];

        return new MockResponse((string) json_encode($reply), ['http_code' => $status]);
    });
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, txn_status TEXT, amount TEXT, currency TEXT, type TEXT, status TEXT, error TEXT, error_code INTEGER, note TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, client_id INTEGER, type TEXT, rel_id TEXT, amount REAL)');
    $world->db = $db;

    $invoices = Mockery::mock();
    $world->invoices = $invoices;
    $invoices->allows('getBalanceDue')->andReturn(12500.0)->byDefault();
    $invoices->allows('toApiArray')->andReturn(['serie_nr' => 'INV-00005']);
    $invoices->allows('getParamValue')->andReturn('Datandes');
    $invoices->allows('validatePaymentAmount')->andReturnUsing(fn (float $received) => $received < 12500 ? throw new ClientFence\Exception('Payment amount does not match') : null);
    $invoices->allows('isInvoiceTypeDeposit')->andReturn(false);
    $invoices->allows('chargeback')->andReturn('Charged back.');
    $world->invoice = mpModel(Model_Invoice::class, ['id' => 5, 'client_id' => 7, 'currency' => $currency, 'hash' => 'abc', 'status' => 'unpaid', 'approved' => 1]);
    $di = container();
    $di['dbal'] = $db;
    $di['http_client'] = $http;
    $di['cache'] = new ArrayAdapter();
    // ClientFence\Log takes sprintf arguments (the adapter logs "%s"), unlike the PSR logger of the test container.
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): object => $invoices);
    $di['db'] = Mockery::mock();
    $di['db']->allows('getExistingModelById')->andReturnUsing(fn (string $type, int $id): object => $type === 'Client'
        ? mpModel(Model_Client::class, ['id' => $id, 'first_name' => 'Test', 'last_name' => 'Client', 'email' => 'test@example.com'])
        : $world->invoice);
    $world->adapter = new Payment_Adapter_MercadoPago($config + ['gateway_id' => 3, 'test_mode' => true, 'test_access_token' => 'TEST-token']);
    $world->adapter->setDi($di);

    return $world;
}

/** GET /v1/payments/987654321 as Mercado Pago answers it for a payment made here for invoice #5. */
function mpPayment(string $status = 'approved', array $more = []): array
{
    return $more + [
        'id' => 987654321, 'status' => $status, 'status_detail' => $status === 'approved' ? 'accredited' : 'cc_rejected_other_reason',
        'transaction_amount' => 12500, 'currency_id' => 'CLP', 'external_reference' => 'cf5',
        'metadata' => ['clientfence' => 'pay', 'invoice_id' => 5, 'client_id' => 7, 'site' => INSTANCE_ID],
    ];
}

/** ipn.php's data for Mercado Pago's notification of payment 987654321 (JSON body), or for the client's return. */
function mpNotice(string $kind = 'webhook', array $server = []): array
{
    return match ($kind) {
        'return' => ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5', 'payment_id' => '987654321', 'status' => 'approved', 'collection_id' => '987654321'], 'post' => [], 'server' => $server, 'http_raw_post_data' => ''],
        default => ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5'], 'post' => [], 'server' => $server, 'http_raw_post_data' => json_encode(['action' => 'payment.updated', 'type' => 'payment', 'data' => ['id' => '987654321']])],
    };
}

test('needs the access token of the current mode', function (): void {
    expect(fn () => new Payment_Adapter_MercadoPago(['test_mode' => true, 'access_token' => 'live-only']))->toThrow(Payment_Exception::class)
        ->and(fn () => new Payment_Adapter_MercadoPago(['test_mode' => false, 'test_access_token' => 'test-only']))->toThrow(Payment_Exception::class);
    expect(Payment_Adapter_MercadoPago::getConfig())->toMatchArray(['supports_one_time_payments' => true, 'supports_subscriptions' => false]);
});

test('the preference names the invoice and this site, in whole pesos', function (): void {
    $world = mpWorld([]);
    $fields = $world->adapter->preference($world->invoice);
    expect($fields['items'])->toBe([['id' => 'invoice-5', 'title' => 'Invoice INV-00005', 'quantity' => 1, 'currency_id' => 'CLP', 'unit_price' => 12500]])
        ->and(json_encode($fields['items'][0]['unit_price']))->toBe('12500')
        ->and($fields['external_reference'])->toBe('cf5')
        ->and($fields['metadata'])->toBe(['clientfence' => 'pay', 'invoice_id' => 5, 'client_id' => 7, 'site' => INSTANCE_ID])
        // Test mode sends no payer: the client's address is usually a real Mercado Pago user, which a test payment refuses.
        ->and($fields)->not->toHaveKey('payer')
        ->and(mpWorld([], 'CLP', ['test_mode' => false, 'access_token' => 'APP_USR-live'])->adapter->preference($world->invoice)['payer'])->toBe(['email' => 'test@example.com', 'name' => 'Test', 'surname' => 'Client'])
        ->and($fields['back_urls']['success'])->toBe(SYSTEM_URL . 'ipn.php?gateway_id=3&invoice_id=5&invoice_hash=abc&redirect=1')
        ->and($fields['back_urls']['failure'])->toBe($fields['back_urls']['success']);
});

test('the invoice page links to the page Mercado Pago made, once an hour for the same balance', function (): void {
    $world = mpWorld(['POST /checkout/preferences' => ['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.cl/checkout/v1/redirect?pref_id=pref-1', 'sandbox_init_point' => 'https://sandbox.mercadopago.cl/checkout/v1/redirect?pref_id=pref-1']]);
    $html = $world->adapter->getHtml(null, 5, false);
    expect($html)->toContain('href="https://sandbox.mercadopago.cl/checkout/v1/redirect?pref_id=pref-1"')
        ->and($world->calls[0][0])->toBe('POST /checkout/preferences')
        ->and($world->calls[0][2])->toBe('Authorization: Bearer TEST-token');
    $world->adapter->getHtml(null, 5, false);
    expect($world->calls)->toHaveCount(1);

    $live = mpWorld(['POST /checkout/preferences' => ['init_point' => 'https://www.mercadopago.cl/checkout/v1/redirect?pref_id=pref-2', 'sandbox_init_point' => 'https://sandbox.mercadopago.cl/x']], 'CLP', ['test_mode' => false, 'access_token' => 'APP_USR-live']);
    expect($live->adapter->getHtml(null, 5, false))->toContain('href="https://www.mercadopago.cl/checkout/v1/redirect?pref_id=pref-2"');
    // A test seller account's token (APP_USR-…) in test mode: Mercado Pago opens its test preference at init_point.
    $seller = mpWorld(['POST /checkout/preferences' => ['init_point' => 'https://www.mercadopago.cl/checkout/v1/redirect?pref_id=pref-3', 'sandbox_init_point' => 'https://sandbox.mercadopago.cl/y']], 'CLP', ['test_access_token' => 'APP_USR-test-seller']);
    expect($seller->adapter->getHtml(null, 5, false))->toContain('href="https://www.mercadopago.cl/checkout/v1/redirect?pref_id=pref-3"')
        ->and($seller->calls[0][2])->toBe('Authorization: Bearer APP_USR-test-seller');
});

test('shows no button for a currency Mercado Pago does not take, or when it did not start the payment', function (): void {
    expect(mpWorld([], 'USD')->adapter->getHtml(null, 5, false))->toContain('does not take payments in USD')->not->toContain('<a ');
    $refused = mpWorld(['POST /checkout/preferences' => [400, ['message' => 'invalid items', 'status' => 400]]]);
    expect($refused->adapter->getHtml(null, 5, false))->toContain('not available right now')->not->toContain('<a ');
});

test('refuses an access token Mercado Pago does not accept', function (): void {
    $ok = mpWorld(['GET /users/me' => ['id' => 1, 'site_id' => 'MLC']]);
    $ok->adapter->testConnection();
    $bad = mpWorld(['GET /users/me' => [401, ['message' => 'invalid_token', 'status' => 401]]]);
    expect(fn () => $bad->adapter->testConnection())->toThrow(ClientFence\InformationException::class, 'invalid_token');
});

test('records a payment read back from Mercado Pago on its invoice; the notice alone never pays', function (string $kind, array $payment, string $currency, ?string $error, string $rowStatus, bool $applied): void {
    $world = mpWorld(['GET /v1/payments/987654321' => $payment], $currency);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->times($applied ? 1 : 0)->with(Mockery::subset(['id' => 7, 'amount' => 12500.0, 'type' => 'MercadoPago', 'rel_id' => '987654321']));
    $api->shouldReceive('invoice_pay_with_credits')->times($applied ? 1 : 0)->with(['id' => 5]);

    $run = fn () => $world->adapter->processTransaction($api, 40, mpNotice($kind), 3);
    $error === null ? $run() : expect($run)->toThrow(Exception::class, $error);
    expect($world->db->fetchOne('SELECT status FROM `transaction` WHERE id = 40'))->toBe($rowStatus);
    if ($applied) {
        expect($world->db->fetchAssociative('SELECT txn_id, txn_status, amount, currency, type FROM `transaction` WHERE id = 40'))->toBe(['txn_id' => '987654321', 'txn_status' => 'Completed', 'amount' => '12500', 'currency' => 'CLP', 'type' => 'mercadopago']);
    }
})->with([
    'paid, by the notification' => ['webhook', mpPayment(), 'CLP', null, 'processed', true],
    'paid, by the return' => ['return', mpPayment(), 'CLP', null, 'processed', true],
    'rejected' => ['webhook', mpPayment('rejected'), 'CLP', null, 'error', false],
    'still pending' => ['webhook', mpPayment('pending'), 'CLP', null, 'received', false],
    'another site on the same account' => ['webhook', mpPayment('approved', ['metadata' => ['clientfence' => 'pay', 'invoice_id' => 5, 'client_id' => 7, 'site' => 'other-install']]), 'CLP', 'is not for a ClientFence invoice', 'received', false],
    'another shop\'s payment' => ['webhook', mpPayment('approved', ['metadata' => [], 'external_reference' => 'ORDER-1001']), 'CLP', 'is not for a ClientFence invoice', 'received', false],
    'a reference that does not match the invoice' => ['webhook', mpPayment('approved', ['external_reference' => 'cf6']), 'CLP', 'is not for a ClientFence invoice', 'received', false],
    'a payment in another currency' => ['webhook', mpPayment('approved', ['currency_id' => 'ARS']), 'CLP', 'is in ARS, the invoice in CLP', 'received', false],
    'less than the balance' => ['webhook', mpPayment('approved', ['transaction_amount' => 5000]), 'CLP', 'Payment amount does not match', 'received', false],
    'not found at Mercado Pago' => ['webhook', ['message' => 'Payment not found', 'status' => 404], 'CLP', 'was not found', 'received', false],
]);

test('the return and the notification of one payment credit it once', function (): void {
    $world = mpWorld(['GET /v1/payments/987654321' => mpPayment()]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $world->db->insert('`transaction`', ['id' => 41, 'gateway_id' => 3, 'status' => 'received']);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once();
    $api->shouldReceive('invoice_pay_with_credits')->once();

    $world->adapter->processTransaction($api, 40, mpNotice('return'), 3);
    $world->adapter->processTransaction($api, 41, mpNotice('webhook'), 3);
    expect($world->db->fetchOne('SELECT note FROM `transaction` WHERE id = 41'))->toBe('Payment 987654321 was already recorded on transaction #40.');
});

test('a pending payment waits on its row until the cron reads it back as approved', function (): void {
    $pending = mpWorld(['GET /v1/payments/987654321' => mpPayment('in_process')]);
    $pending->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $pending->adapter->processTransaction(Mockery::mock(), 40, mpNotice(), 3);
    expect($pending->db->fetchAssociative('SELECT status, txn_status, amount FROM `transaction` WHERE id = 40'))->toBe(['status' => 'received', 'txn_status' => 'processing', 'amount' => '12500']);

    $world = mpWorld(['GET /v1/payments/987654321' => mpPayment()]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'invoice_id' => 5, 'type' => 'mercadopago', 'txn_id' => '987654321', 'amount' => '12500.0', 'txn_status' => 'processing', 'status' => 'received']);
    $world->db->insert('`transaction`', ['id' => 41, 'gateway_id' => 3, 'status' => 'received']);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once();
    $api->shouldReceive('invoice_pay_with_credits')->once();
    $world->adapter->processTransaction($api, 41, mpNotice(), 3);
    expect($world->db->fetchOne('SELECT status FROM `transaction` WHERE id = 40'))->toBe('processed')
        ->and($world->db->fetchOne("SELECT COUNT(*) FROM `transaction` WHERE amount IS NOT NULL AND status = 'processed' AND txn_status = 'Completed'"))->toEqual(1);
});

test('notices of other things than payments are noted and ignored, a notice with no payment is refused', function (): void {
    $world = mpWorld([]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $order = ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5', 'topic' => 'merchant_order', 'id' => '555'], 'post' => [], 'server' => [], 'http_raw_post_data' => ''];
    $world->adapter->processTransaction(Mockery::mock(), 40, $order, 3);
    expect($world->db->fetchAssociative('SELECT status, txn_status FROM `transaction` WHERE id = 40'))->toBe(['status' => 'processed', 'txn_status' => 'merchant_order'])
        ->and($world->calls)->toBe([]);

    $none = ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5', 'payment_id' => 'null'], 'post' => [], 'server' => [], 'http_raw_post_data' => ''];
    expect(fn () => $world->adapter->processTransaction(Mockery::mock(), 40, $none, 3))->toThrow(Payment_Exception::class, 'names no payment');
});

test('with a secret signature set, a notification must carry Mercado Pago\'s signature', function (): void {
    $sign = fn (string $secret, string $ts = '1700000000'): array => ['HTTP_X_REQUEST_ID' => 'req-1', 'HTTP_X_SIGNATURE' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', 'id:987654321;request-id:req-1;ts:' . $ts . ';', $secret)];
    $world = mpWorld(['GET /v1/payments/987654321' => mpPayment('rejected')], 'CLP', ['webhook_secret' => 'SECRET']);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);

    foreach ([[], $sign('OTHER'), ['HTTP_X_REQUEST_ID' => 'req-1', 'HTTP_X_SIGNATURE' => 'v1=abc']] as $server) {
        expect(fn () => $world->adapter->processTransaction(Mockery::mock(), 40, mpNotice('webhook', $server), 3))->toThrow(Payment_Exception::class, 'is not signed');
    }
    expect($world->calls)->toBe([]);

    $world->adapter->processTransaction(Mockery::mock(), 40, mpNotice('webhook', $sign('SECRET')), 3);
    expect($world->calls)->toHaveCount(1);
    // The client's return carries no signature: the payment is read back all the same.
    $world->adapter->processTransaction(Mockery::mock(), 40, mpNotice('return'), 3);
    expect($world->calls)->toHaveCount(2);
});

test('takes back a chargeback of a recorded payment once', function (): void {
    $world = mpWorld(['GET /v1/payments/987654321' => mpPayment('charged_back')]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'invoice_id' => 5, 'type' => 'mercadopago', 'txn_id' => '987654321', 'amount' => '12500.0', 'txn_status' => 'Completed', 'status' => 'processed']);
    $world->db->insert('`transaction`', ['id' => 41, 'gateway_id' => 3, 'status' => 'received']);
    $world->db->insert('`transaction`', ['id' => 42, 'gateway_id' => 3, 'status' => 'received']);
    $world->adapter->processTransaction(Mockery::mock(), 41, mpNotice(), 3);
    $world->adapter->processTransaction(Mockery::mock(), 42, mpNotice(), 3);
    expect($world->db->fetchAssociative('SELECT type, txn_status, status FROM `transaction` WHERE id = 41'))->toBe(['type' => 'mercadopago_chargeback', 'txn_status' => 'charged_back', 'status' => 'processed'])
        ->and($world->db->fetchOne("SELECT COUNT(*) FROM `transaction` WHERE type = 'mercadopago_chargeback'"))->toEqual(1);
});

test('refunds a payment with a new idempotency key each time', function (): void {
    $world = mpWorld(['POST /v1/payments/987654321/refunds' => ['id' => 1234, 'payment_id' => 987654321, 'amount' => 5000]]);
    expect($world->adapter->refundPayment('987654321', 5000.0, 'CLP'))->toBe('1234')
        ->and($world->calls[0][1])->toBe(['amount' => 5000])
        ->and($world->calls[0][3]['x-idempotency-key'][0])->toMatch('/^X-Idempotency-Key: [0-9a-f]{32}$/');
    $world->adapter->refundPayment('987654321', 1000.0, 'CLP');
    expect($world->calls[1][3]['x-idempotency-key'][0])->not->toBe($world->calls[0][3]['x-idempotency-key'][0]);

    $refused = mpWorld(['POST /v1/payments/987654321/refunds' => [400, ['message' => 'Amount exceeds the payment', 'status' => 400]]]);
    expect(fn () => $refused->adapter->refundPayment('987654321', 99999.0, 'CLP'))->toThrow(ClientFence\InformationException::class, 'Amount exceeds')
        ->and(fn () => $refused->adapter->refundPayment('not-a-payment', 1.0, 'CLP'))->toThrow(ClientFence\InformationException::class)
        ->and($refused->calls)->toHaveCount(1);

    $silent = mpWorld(['POST /v1/payments/987654321/refunds' => fn () => throw new RuntimeException('timeout')]);
    expect(fn () => $silent->adapter->refundPayment('987654321', 5.0, 'CLP'))->toThrow(Payment_Exception::class);
});

test('a webhook of another topic that names its own object in data.id is ignored, not read as a payment', function (): void {
    $world = mpWorld([]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $chargeback = ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5', 'data_id' => '777', 'type' => 'topic_chargebacks_wh'], 'post' => [], 'server' => [], 'http_raw_post_data' => json_encode(['action' => 'chargebacks.created', 'type' => 'topic_chargebacks_wh', 'data' => ['id' => '777']])];
    $world->adapter->processTransaction(Mockery::mock(), 40, $chargeback, 3);
    expect($world->db->fetchAssociative('SELECT status, txn_status FROM `transaction` WHERE id = 40'))->toBe(['status' => 'processed', 'txn_status' => 'topic_chargebacks_wh'])
        ->and($world->calls)->toBe([]);
});

test('the client\'s return without a payment is noted, not a failed payment', function (): void {
    $world = mpWorld([]);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    foreach ([['payment_id' => 'null', 'status' => 'null', 'collection_id' => 'null'], []] as $back) {
        $world->db->update('`transaction`', ['status' => 'received', 'txn_status' => null], ['id' => 40]);
        $return = ['source' => 'ipn', 'get' => $back + ['gateway_id' => '3', 'invoice_id' => '5', 'invoice_hash' => 'abc', 'redirect' => '1'], 'post' => [], 'server' => [], 'http_raw_post_data' => ''];
        $world->adapter->processTransaction(Mockery::mock(), 40, $return, 3);
        expect($world->db->fetchAssociative('SELECT status, txn_status FROM `transaction` WHERE id = 40'))->toBe(['status' => 'processed', 'txn_status' => 'abandoned']);
    }
    expect($world->calls)->toBe([]);
});

test('a peso balance with decimals is charged rounded up to whole pesos, so the payment covers it', function (): void {
    $world = mpWorld([]);
    $world->invoices->allows('getBalanceDue')->andReturn(11888.1);
    $fields = $world->adapter->preference($world->invoice);
    expect($fields['items'][0]['unit_price'])->toBe(11889)
        ->and(json_encode($fields['items'][0]['unit_price']))->toBe('11889');

    // A currency with decimals keeps them.
    $ars = mpWorld([], 'ARS');
    $ars->invoices->allows('getBalanceDue')->andReturn(1234.5);
    expect($ars->adapter->preference($ars->invoice)['items'][0]['unit_price'])->toBe(1234.5);
});

test('the signature is checked over the data.id of the address, which Mercado Pago signs', function (): void {
    $sign = fn (string $id, string $ts = '1700000000'): array => ['HTTP_X_REQUEST_ID' => 'req-1', 'HTTP_X_SIGNATURE' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', 'id:' . $id . ';request-id:req-1;ts:' . $ts . ';', 'SECRET')];
    $world = mpWorld(['GET /v1/payments/987654321' => mpPayment('rejected')], 'CLP', ['webhook_secret' => 'SECRET']);
    $world->db->insert('`transaction`', ['id' => 40, 'gateway_id' => 3, 'status' => 'received']);
    $notice = fn (array $server): array => ['source' => 'ipn', 'get' => ['gateway_id' => '3', 'invoice_id' => '5', 'data_id' => '987654321', 'type' => 'payment'], 'post' => [], 'server' => $server, 'http_raw_post_data' => json_encode(['type' => 'payment', 'data' => ['id' => '111']])];

    // Signed for the address's id: accepted, and that payment is read back (not the body's).
    $world->adapter->processTransaction(Mockery::mock(), 40, $notice($sign('987654321')), 3);
    expect($world->calls)->toHaveCount(1)->and($world->calls[0][0])->toBe('GET /v1/payments/987654321');
    // Signed for another id: refused before anything is read.
    expect(fn () => $world->adapter->processTransaction(Mockery::mock(), 40, $notice($sign('111')), 3))->toThrow(Payment_Exception::class, 'is not signed')
        ->and($world->calls)->toHaveCount(1);
});
