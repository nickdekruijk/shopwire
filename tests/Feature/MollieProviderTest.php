<?php

use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetEnabledMethodsRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Laravel\Facades\Mollie as MollieFacade;
use NickDeKruijk\Shopwire\PaymentProviders\Mollie;

// Mollie::fake() exists since laravel-mollie 4 (mollie-api-php 3). On laravel-mollie 3 these tests can't fake the client.
beforeEach(function () {
    if (!method_exists(MollieFacade::class, 'fake')) {
        $this->markTestSkipped('Mollie::fake() needs mollie/laravel-mollie 4 or newer');
    }
});

function molliePaymentResponse(array $overrides = []): array
{
    return array_replace_recursive([
        'resource' => 'payment',
        'id' => 'tr_WDqYK6vllg',
        'mode' => 'test',
        'createdAt' => '2026-12-16T12:00:00+00:00',
        'amount' => ['value' => '10.00', 'currency' => 'EUR'],
        'description' => 'Order 1001',
        'method' => 'ideal',
        'metadata' => null,
        'status' => 'open',
        'isCancelable' => false,
        'expiresAt' => '2026-12-16T12:15:00+00:00',
        'profileId' => 'pfl_QkEhN94Ba',
        'sequenceType' => 'oneoff',
        'redirectUrl' => 'https://shop.test/verify',
        'webhookUrl' => 'https://shop.test/webhook',
        '_links' => [
            'self' => ['href' => 'https://api.mollie.com/v2/payments/tr_WDqYK6vllg', 'type' => 'application/hal+json'],
            'checkout' => ['href' => 'https://www.mollie.com/checkout/select-method/WDqYK6vllg', 'type' => 'text/html'],
        ],
    ], $overrides);
}

function createPaymentOptions(array $overrides = []): array
{
    return array_merge([
        'currency' => 'EUR',
        'amount' => 10,
        'description' => 'Order 1001',
        'webhookUrl' => 'https://shop.test/webhook',
        'redirectUrl' => 'https://shop.test/verify',
        'method' => 'kbc',
        'issuer' => 'kbc',
    ], $overrides);
}

it('creates a payment with the amount as a string with two decimals', function ($amount, $expected) {
    $sent = null;

    MollieFacade::fake([
        CreatePaymentRequest::class => function (PendingRequest $request) use (&$sent, $expected) {
            $sent = json_decode((string) $request->createPsrRequest()->getBody(), true);

            return MockResponse::created(molliePaymentResponse(['amount' => ['value' => $expected]]));
        },
    ]);

    $payment = (new Mollie)->create(createPaymentOptions(['amount' => $amount]));

    expect($sent['amount'])->toBe(['currency' => 'EUR', 'value' => $expected])
        ->and($sent['description'])->toBe('Order 1001')
        ->and($sent['webhookUrl'])->toBe('https://shop.test/webhook')
        ->and($sent['redirectUrl'])->toBe('https://shop.test/verify')
        ->and($sent['method'])->toBe('kbc')
        ->and($sent['issuer'])->toBe('kbc')
        ->and($payment->id)->toBe('tr_WDqYK6vllg')
        ->and($payment->amount)->toBe($expected)
        ->and($payment->checkoutUrl)->toBe('https://www.mollie.com/checkout/select-method/WDqYK6vllg');
})->with([
    'whole euros' => [10, '10.00'],
    'one decimal' => [9.5, '9.50'],
    'float drift' => [0.1 + 0.2, '0.30'],
    'numeric string' => ['12.3', '12.30'],
]);

it('converts a paid payment', function () {
    MollieFacade::fake([
        GetPaymentRequest::class => MockResponse::ok(molliePaymentResponse([
            'status' => 'paid',
            'paidAt' => '2026-12-16T12:05:00+00:00',
        ])),
    ]);

    $payment = (new Mollie)->payment('tr_WDqYK6vllg');

    expect($payment->id)->toBe('tr_WDqYK6vllg')
        ->and($payment->paid)->toBeTrue()
        ->and($payment->status)->toBe('paid')
        ->and($payment->amount)->toBe('10.00')
        ->and($payment->currency)->toBe('EUR')
        ->and($payment->description)->toBe('Order 1001')
        ->and($payment->webhookUrl)->toBe('https://shop.test/webhook')
        ->and($payment->redirectUrl)->toBe('https://shop.test/verify');
});

it('returns the status of an unpaid payment as a plain string', function ($status) {
    MollieFacade::fake([
        GetPaymentRequest::class => MockResponse::ok(molliePaymentResponse(['status' => $status])),
    ]);

    $payment = (new Mollie)->payment('tr_WDqYK6vllg');

    // PaymentController puts the status in a log line and a translation key
    expect($payment->paid)->toBeFalse()
        ->and($payment->status)->toBe($status);
})->with(['failed', 'canceled', 'expired', 'open']);

it('lists the enabled methods with their issuers, except for iDEAL', function () {
    $method = fn(string $id, string $description, ?array $issuers = null) => array_filter([
        'resource' => 'method',
        'id' => $id,
        'description' => $description,
        'minimumAmount' => ['value' => '0.01', 'currency' => 'EUR'],
        'maximumAmount' => ['value' => '50000.00', 'currency' => 'EUR'],
        'image' => ['size1x' => 'https://www.mollie.com/external/icons/payment-methods/' . $id . '.png'],
        'status' => 'activated',
        'issuers' => $issuers,
        '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/methods/' . $id, 'type' => 'application/hal+json']],
    ], fn($value) => $value !== null);

    $issuer = fn(string $id, string $name) => ['resource' => 'issuer', 'id' => $id, 'name' => $name];

    $sent = null;

    MollieFacade::fake([
        GetEnabledMethodsRequest::class => function (PendingRequest $request) use (&$sent, $method, $issuer) {
            parse_str($request->createPsrRequest()->getUri()->getQuery(), $sent);

            return MockResponse::ok([
                'count' => 4,
                '_embedded' => ['methods' => [
                    $method('ideal', 'iDEAL', [$issuer('ideal_ABNANL2A', 'ABN AMRO')]),
                    $method('kbc', 'KBC/CBC Payment Button', [$issuer('cbc', 'CBC'), $issuer('kbc', 'KBC')]),
                    $method('giftcard', 'Gift cards', [$issuer('webshopgiftcard', 'Webshop Giftcard'), $issuer('boekenbon', 'Boekenbon')]),
                    $method('creditcard', 'Card'),
                ]],
                '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/methods', 'type' => 'application/hal+json']],
            ]);
        },
    ]);

    $methods = (new Mollie)->methods();

    // Mollie only returns the issuers when the request asks for them
    expect($sent['include'] ?? null)->toBe('issuers');

    expect($methods)->toBe([
        'ideal' => ['id' => 'ideal', 'description' => 'iDEAL'],
        'kbc' => ['id' => 'kbc', 'description' => 'KBC/CBC Payment Button', 'issuers' => ['cbc' => 'CBC', 'kbc' => 'KBC']],
        'giftcard' => ['id' => 'giftcard', 'description' => 'Gift cards', 'issuers' => ['boekenbon' => 'Boekenbon', 'webshopgiftcard' => 'Webshop Giftcard']],
        'creditcard' => ['id' => 'creditcard', 'description' => 'Card'],
    ]);
});
