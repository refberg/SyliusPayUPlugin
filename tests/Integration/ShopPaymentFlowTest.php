<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\AdjustmentInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPayUPlugin\Support\FakePayU;
use function json_encode;
use function parse_url;
use function str_replace;
use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

final class ShopPaymentFlowTest extends IntegrationTestCase
{
    public function test_customer_is_redirected_to_payu_with_server_side_amount(): void
    {
        $payment = $this->createPlacedOrder();

        $redirect = $this->payInShop();

        $orderId = $this->payu->lastOrderId();
        self::assertSame('https://merch-prod.snd.payu.com/pay/?orderId=' . $orderId, $redirect);

        $order = $this->payu->order($orderId);
        self::assertSame('1500', $order['totalAmount']);
        self::assertSame('PLN', $order['currencyCode']);
        self::assertSame(FakePayU::POS_ID, $order['merchantPosId']);
        self::assertSame('http://localhost/payment-methods/PAYU', $order['notifyUrl']);
        self::assertMatchesRegularExpression('#^http://localhost/en_US/order/after-pay/[0-9a-f-]{36}$#', $order['continueUrl']);
        $paymentId = $payment->getId();
        self::assertIsInt($paymentId);
        self::assertMatchesRegularExpression('#^000000001-' . $paymentId . '-[0-9a-f]{12}$#', $order['extOrderId']);

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertSame($orderId, $this->details($payment)->getCurrentOrderId());
        self::assertSame(self::METHOD_CODE, $this->details($payment)->getOrderMethodCode($orderId));
    }

    public function test_opening_the_pay_page_again_reuses_the_payu_order(): void
    {
        $this->createPlacedOrder();

        $first = $this->payInShop();
        $second = $this->payInShop();

        self::assertSame($first, $second);
        self::assertCount(1, $this->payu->orderIds());
    }

    public function test_returning_from_payu_does_not_pay_the_order_by_itself(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        // The return URL can be opened by anyone and PayU may append "?error=501": it is not proof of payment.
        $this->client->request('GET', parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH) . '?error=501');

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->payu->requests('GET', '#^/api/v2_1/orders/#'));
    }

    public function test_returning_while_payu_is_processing_shows_thank_you_page_and_keeps_payment_unpaid(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'PENDING');

        $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));

        self::assertStringContainsString('/order/thank-you', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('processing', $this->reloadPayment($payment)->getState());
    }

    public function test_returning_after_payu_completed_the_payment_marks_it_paid(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');

        $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));

        self::assertStringContainsString('/order/thank-you', (string) $this->client->getResponse()->headers->get('Location'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
    }

    public function test_signed_completed_notification_pays_the_order(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');

        $response = $this->notifyOrder($orderId);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertSame($orderId, PaymentDetails::of($payment)->getCompletedOrderId());
    }

    public function test_duplicated_notifications_are_accepted_and_change_nothing(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertCount(3, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    public function test_notification_with_wrong_signature_is_rejected_and_not_stored(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $body = $this->payu->orderNotificationBody($orderId);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($body, FakePayU::signatureHeader($body, 'attacker-key'))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($body, null)->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($body, 'sender=checkout;signature=abc;algorithm=MD5')->getStatusCode());

        $tampered = str_replace('"status":"COMPLETED"', '"status":"CANCELED"', $body);
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($tampered, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertCount(0, $this->payu->requests('GET', '#^/api/v2_1/orders/#'));
    }

    public function test_notification_for_an_unknown_payu_order_is_rejected(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $extOrderId = $this->payu->order($orderId)['extOrderId'];

        $body = json_encode(['order' => ['orderId' => 'FOREIGNORDER', 'extOrderId' => $extOrderId, 'status' => 'COMPLETED']], JSON_THROW_ON_ERROR);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        $body = json_encode(['order' => ['orderId' => $orderId, 'extOrderId' => 'other-999-abcdef012345', 'status' => 'COMPLETED']], JSON_THROW_ON_ERROR);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_notification_for_a_method_without_credentials_returns_503_so_payu_retries(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->createPayUMethod('PAYU2', FakePayU::POS_ID, FakePayU::SECOND_KEY)->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $this->em()->flush();
        $body = $this->payu->orderNotificationBody($orderId);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->notify($body, FakePayU::signatureHeader($body), 'PAYU2')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mismatches(): iterable
    {
        yield 'amount' => ['totalAmount', '1'];
        yield 'currency' => ['currencyCode', 'EUR'];
        yield 'ext order id' => ['extOrderId', 'tampered-1-abcdef012345'];
        yield 'pos' => ['merchantPosId', '999999'];
    }

    #[DataProvider('mismatches')]
    public function test_order_that_does_not_match_the_payment_never_pays_it(string $field, string $value): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $body = $this->payu->orderNotificationBody($orderId, 'COMPLETED');

        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->payu->overrideOrder($orderId, $field, $value);

        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_notification_body_status_is_not_trusted(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        // Correctly signed, claims COMPLETED, but PayU API still reports NEW.
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'COMPLETED')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_late_pending_and_canceled_notifications_do_not_undo_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->notifyOrder($orderId);

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'PENDING')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'CANCELED')->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_canceled_payu_order_fails_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'CANCELED');

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        self::assertSame('failed', $this->reloadPayment($payment)->getState());
    }

    public function test_two_paid_payu_orders_never_pay_the_sylius_order_twice(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $firstOrderId = $this->payu->lastOrderId();

        // The first attempt is abandoned; the customer starts a new one.
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $secondOrderId = $this->payu->lastOrderId();
        self::assertNotSame($firstOrderId, $secondOrderId);

        $this->payu->setOrderStatus($secondOrderId, 'COMPLETED');
        $this->notifyOrder($secondOrderId);
        $this->payu->setOrderStatus($firstOrderId, 'COMPLETED');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($firstOrderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($secondOrderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $firstOrderId]], $details->warnings());
    }

    public function test_transient_payu_error_returns_5xx_so_payu_retries(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->payu->failNextRequest(503);

        $this->client->catchExceptions(true);
        self::assertGreaterThanOrEqual(500, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    #[TestWith([401])]
    #[TestWith([403])]
    public function test_payu_api_rejecting_the_plugin_credentials_returns_5xx_so_payu_retries(int $httpStatus): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->payu->failNextRequest($httpStatus, 'UNAUTHORIZED');
        if (401 === $httpStatus) {
            // The client retries a 401 once with a fresh token.
            $this->payu->failNextRequest($httpStatus, 'UNAUTHORIZED');
        }

        $this->client->catchExceptions(true);
        self::assertGreaterThanOrEqual(500, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_payment_made_in_payu_after_the_customer_switched_payment_method_completes_it_with_a_warning(string $confirmedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $bankTransfer = $this->factory('payment_method')->createNew();
        self::assertInstanceOf(PaymentMethodInterface::class, $bankTransfer);
        $bankTransfer->setCode('BANK_TRANSFER');
        $bankTransfer->setCurrentLocale('en_US');
        $bankTransfer->setFallbackLocale('en_US');
        $bankTransfer->setName('Bank transfer');
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($bankTransfer);
        $this->em()->persist($bankTransfer);
        $this->em()->flush();

        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $continuePath = (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH);
        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
            $this->client->request('GET', $continuePath);
            self::assertTrue($this->client->getResponse()->isRedirect());
        } else {
            $this->client->request('GET', $continuePath);
            self::assertTrue($this->client->getResponse()->isRedirect());
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        $details = PaymentDetails::of($payment);
        self::assertSame($orderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $orderId]], $details->warnings());

        // The restored PayU method lets an admin refund reach PayU.
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');
        $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();

        self::assertCount(1, $this->payu->requests('POST', '#/orders/' . $orderId . '/refunds$#'));
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_pending_payu_order_after_the_customer_switched_payment_method_keeps_the_new_method(string $checkedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $bankTransfer = $this->factory('payment_method')->createNew();
        self::assertInstanceOf(PaymentMethodInterface::class, $bankTransfer);
        $bankTransfer->setCode('BANK_TRANSFER');
        $bankTransfer->setCurrentLocale('en_US');
        $bankTransfer->setFallbackLocale('en_US');
        $bankTransfer->setName('Bank transfer');
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($bankTransfer);
        $this->em()->persist($bankTransfer);
        $this->em()->flush();

        $this->payu->setOrderStatus($orderId, 'PENDING');
        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        } else {
            $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));
            self::assertTrue($this->client->getResponse()->isRedirect());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('new', $payment->getState());
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_payment_made_in_the_old_payu_order_after_switching_to_another_payu_method_is_refunded_with_the_paid_method(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createPayUMethod('PAYU2', '999999', 'other-second-key'));
        $this->em()->flush();

        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));
        self::assertTrue($this->client->getResponse()->isRedirect());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $orderId]], PaymentDetails::of($payment)->warnings());

        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');
        $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();

        self::assertSame(self::METHOD_CODE, $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND)[0]->getMethod()->getCode());
        self::assertCount(1, $this->payu->requests('POST', '#/orders/' . $orderId . '/refunds$#'));
    }

    #[TestWith([FakePayU::POS_ID, FakePayU::SECOND_KEY])]
    #[TestWith(['999999', 'other-second-key'])]
    public function test_returning_from_the_order_of_another_payu_method_checks_the_old_order_with_the_method_that_created_it(string $posId, string $secondKey): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $firstOrderId = $this->payu->lastOrderId();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createPayUMethod('PAYU2', $posId, $secondKey));
        $this->em()->flush();
        $this->payInShop();
        $secondOrderId = $this->payu->lastOrderId();
        self::assertNotSame($firstOrderId, $secondOrderId);

        $this->payu->setOrderStatus($firstOrderId, 'COMPLETED');
        $this->client->request('GET', (string) parse_url($this->payu->order($secondOrderId)['continueUrl'], PHP_URL_PATH));
        self::assertTrue($this->client->getResponse()->isRedirect());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $firstOrderId]], PaymentDetails::of($payment)->warnings());
    }

    public function test_notification_for_another_payu_method_never_pays_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->createPayUMethod('PAYU2', '999999', 'other-second-key');
        $this->em()->flush();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $body = $this->payu->orderNotificationBody($orderId);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($body, FakePayU::signatureHeader($body), 'PAYU2')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body, 'other-second-key'), 'PAYU2')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_capture_request_is_completed_when_payu_completes_the_order(string $confirmedBy): void
    {
        $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');

        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        } else {
            $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));
            self::assertTrue($this->client->getResponse()->isRedirect());
        }

        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $captures[0]->getState());
        self::assertSame($orderId, $captures[0]->getResponseData()['order_id'] ?? null);
    }

    public function test_paying_again_after_payu_canceled_the_order_creates_a_new_payu_order(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $firstOrderId = $this->payu->lastOrderId();
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $canceledOrderId = $this->payu->lastOrderId();

        // The first PayU order is still open, so the payment stays new.
        $this->payu->setOrderStatus($canceledOrderId, 'CANCELED');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($canceledOrderId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        foreach ($this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE) as $capture) {
            self::assertSame(PaymentRequestInterface::STATE_FAILED, $capture->getState());
        }

        $redirect = $this->payInShop();

        $newOrderId = $this->payu->lastOrderId();
        self::assertNotContains($newOrderId, [$firstOrderId, $canceledOrderId]);
        self::assertSame('https://merch-prod.snd.payu.com/pay/?orderId=' . $newOrderId, $redirect);
    }

    public function test_customer_cannot_switch_payment_method_or_pay_again_while_payu_processes_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->createBankTransferMethod($this->reloadPayment($payment));
        $this->em()->flush();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'PENDING');
        $this->client->request('GET', (string) parse_url($this->payu->order($orderId)['continueUrl'], PHP_URL_PATH));

        $crawler = $this->client->request('GET', '/en_US/order/order-token');
        self::assertCount(1, $crawler->filterXPath('//form[@name="sylius_checkout_select_payment"]'));
        self::assertCount(0, $crawler->filterXPath('//select[@name="sylius_checkout_select_payment[payments][0][method]"] | //input[@name="sylius_checkout_select_payment[payments][0][method]"]'));

        $this->client->request('GET', '/en_US/order/order-token/pay');

        self::assertStringContainsString('/order/thank-you', (string) $this->client->getResponse()->headers->get('Location'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('processing', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([$orderId], $this->payu->orderIds());
        self::assertSame([], $this->payu->requests('DELETE'));
    }

    public function test_paying_again_after_payu_canceled_a_processing_payment_creates_a_new_payment_and_payu_order(): void
    {
        $payment = $this->createPlacedOrder();
        // Sylius adds a new payment only to an order with a non-zero total.
        $adjustment = $this->factory('adjustment')->createNew();
        self::assertInstanceOf(AdjustmentInterface::class, $adjustment);
        $adjustment->setType(AdjustmentInterface::SHIPPING_ADJUSTMENT);
        $adjustment->setLabel('Shipping');
        $adjustment->setAmount(1500);
        $this->reloadPayment($payment)->getOrder()?->addAdjustment($adjustment);
        $this->em()->flush();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'PENDING');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('processing', $this->reloadPayment($payment)->getState());

        $this->payu->setOrderStatus($orderId, 'CANCELED');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('failed', $payment->getState());
        $newPayment = $payment->getOrder()?->getLastPayment(PaymentInterface::STATE_NEW);
        self::assertInstanceOf(PaymentInterface::class, $newPayment);
        self::assertNotSame($payment->getId(), $newPayment->getId());

        $redirect = $this->payInShop();

        $newOrderId = $this->payu->lastOrderId();
        self::assertNotSame($orderId, $newOrderId);
        self::assertSame('https://merch-prod.snd.payu.com/pay/?orderId=' . $newOrderId, $redirect);
        self::assertSame($newOrderId, $this->details($newPayment)->getCurrentOrderId());
    }

    public function test_switching_payment_method_asks_payu_to_cancel_the_new_order_without_recording_it(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $orderId . '$#'));
        self::assertSame('NEW', $this->details($payment)->getOrderStatus($orderId));
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_payu_error_while_cancelling_the_new_order_does_not_block_the_payment_method_switch(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $captureResponse = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getResponseData();
        $this->payu->failNextRequest(503);

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $orderId . '$#'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame('new', $payment->getState());
        self::assertSame('NEW', PaymentDetails::of($payment)->getOrderStatus($orderId));
        $capture = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0];
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $capture->getState());
        self::assertSame($captureResponse, $capture->getResponseData());
        self::assertSame('NEW', $this->payu->order($orderId)['status']);
    }

    public function test_switching_payment_method_does_not_cancel_a_payu_order_that_is_not_new(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'PENDING');
        $this->notifyOrder($orderId);

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertSame([], $this->payu->requests('DELETE'));
    }

    public function test_canceled_payu_order_after_the_customer_switched_payment_method_keeps_the_payment_new(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createBankTransferMethod($payment));
        $this->em()->flush();

        $this->payu->setOrderStatus($orderId, 'CANCELED');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('new', $payment->getState());
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame('CANCELED', PaymentDetails::of($payment)->getOrderStatus($orderId));
    }

    #[TestWith(['another method', 'notification'])]
    #[TestWith(['another method', 'return'])]
    #[TestWith(['another method', 'status'])]
    #[TestWith(['same method after a switch', 'notification'])]
    #[TestWith(['same method after a switch', 'return'])]
    #[TestWith(['same method after a switch', 'status'])]
    #[TestWith(['same method', 'notification'])]
    #[TestWith(['same method', 'status'])]
    public function test_paid_order_cancels_the_other_open_payu_order_of_the_payment(string $secondOrder, string $confirmedBy): void
    {
        [$payment, $paidOrderId, $otherOrderId] = $this->createPaymentWithTwoPayUOrders($secondOrder);
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');

        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());
        } elseif ('return' === $confirmedBy) {
            $this->client->request('GET', (string) parse_url($this->payu->order($otherOrderId)['continueUrl'], PHP_URL_PATH));
            self::assertTrue($this->client->getResponse()->isRedirect());
        } else {
            $this->postPaymentRequest(['paymentId' => $payment->getId(), 'paymentMethodCode' => self::METHOD_CODE, 'action' => 'status']);
            self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        }

        self::assertSame('CANCELED', $this->payu->order($otherOrderId)['status']);
        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $otherOrderId . '$#'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame('CANCELED', $details->getOrderStatus($otherOrderId));
        self::assertSame(
            'another method' === $secondOrder ? [['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $paidOrderId]] : [],
            $details->warnings(),
        );
    }

    public function test_return_from_payu_completes_the_payment_paid_with_the_older_order_when_reading_the_newer_one_fails(): void
    {
        [$payment, $paidOrderId, $newerOrderId] = $this->createPaymentWithTwoPayUOrders('same method after a switch');
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');
        $this->payu->failNextRequest(503, pathPattern: '#/orders/' . $newerOrderId . '$#', method: 'GET');

        $this->client->request('GET', (string) parse_url($this->payu->order($newerOrderId)['continueUrl'], PHP_URL_PATH));

        self::assertTrue($this->client->getResponse()->isRedirect());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame('CANCELED', $details->getOrderStatus($newerOrderId));
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_STATUS)[0]->getState());
    }

    #[TestWith(['PENDING'])]
    #[TestWith(['WAITING_FOR_CONFIRMATION'])]
    public function test_paid_order_cancels_the_other_payu_order_in_progress(string $otherOrderStatus): void
    {
        [$payment, $paidOrderId, $otherOrderId] = $this->createPaymentWithTwoPayUOrders('another method');
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');
        $this->payu->setOrderStatus($otherOrderId, $otherOrderStatus);

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $otherOrderId . '$#'));
        if ('PENDING' === $otherOrderStatus) {
            self::assertSame('PENDING', $this->details($payment)->getOrderStatus($otherOrderId));
            $this->payu->setOrderStatus($otherOrderId, 'CANCELED');
            $body = $this->payu->orderNotificationBody($otherOrderId);
            self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body, 'other-second-key'), 'PAYU2')->getStatusCode());
        }
        self::assertSame('CANCELED', $this->details($payment)->getOrderStatus($otherOrderId));
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_other_payu_order_that_is_already_paid_is_not_cancelled_but_recorded_as_a_duplicate_payment(): void
    {
        [$payment, $paidOrderId, $otherOrderId] = $this->createPaymentWithTwoPayUOrders('same method');
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');
        $this->payu->setOrderStatus($otherOrderId, 'COMPLETED');

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());

        self::assertSame([], $this->payu->requests('DELETE'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $otherOrderId]], $details->warnings());
    }

    public function test_other_paid_payu_order_with_another_amount_is_not_cancelled_when_restoring_the_paid_method(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $failingOrderId = $this->payu->lastOrderId();
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $paidOrderId = $this->payu->lastOrderId();
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createPayUMethod('PAYU2', '999999', 'other-second-key'));
        $this->em()->flush();
        $this->payInShop();
        $otherOrderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');
        $this->payu->setOrderStatus($otherOrderId, 'COMPLETED');
        $this->payu->overrideOrder($otherOrderId, 'totalAmount', '1400');
        $this->payu->failNextRequest(503, pathPattern: '#/orders/' . $failingOrderId . '$#');

        $this->postPaymentRequest(['paymentId' => $payment->getId(), 'paymentMethodCode' => self::METHOD_CODE, 'action' => 'status']);

        self::assertSame([], $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $otherOrderId . '$#'));
        self::assertSame('CANCELED', $this->payu->order($failingOrderId)['status']);
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame('COMPLETED', $details->getOrderStatus($otherOrderId));
    }

    #[TestWith(['GET'])]
    #[TestWith(['DELETE'])]
    public function test_payu_error_for_the_other_order_does_not_block_the_paid_payment(string $failedHttpMethod): void
    {
        [$payment, $paidOrderId, $otherOrderId] = $this->createPaymentWithTwoPayUOrders('another method');
        $this->payu->setOrderStatus($paidOrderId, 'COMPLETED');
        $this->payu->failNextRequest(503, pathPattern: '#/orders/' . $otherOrderId . '$#', method: $failedHttpMethod);

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame('NEW', PaymentDetails::of($payment)->getOrderStatus($otherOrderId));
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY)[0]->getState());

        $this->payu->setOrderStatus($otherOrderId, 'COMPLETED');
        $body = $this->payu->orderNotificationBody($otherOrderId);
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body, 'other-second-key'), 'PAYU2')->getStatusCode());

        $details = $this->details($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertContains(['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $otherOrderId], $details->warnings());
    }

    /**
     * @return array{PaymentInterface, string, string} the payment and its two PayU orders, the older one first
     */
    private function createPaymentWithTwoPayUOrders(string $secondOrder): array
    {
        $payment = $this->createPlacedOrder();
        $payu = $payment->getMethod();
        self::assertNotNull($payu);

        if ('same method' === $secondOrder) {
            foreach ([1, 2] as $ignored) {
                $this->postPaymentRequest(['paymentId' => $payment->getId(), 'paymentMethodCode' => self::METHOD_CODE, 'payload' => ['continue_url' => 'https://app.example/payment/return']]);
            }
        } else {
            $this->payInShop();
            $payment = $this->reloadPayment($payment);
            $payment->setMethod('another method' === $secondOrder ? $this->createPayUMethod('PAYU2', '999999', 'other-second-key') : $this->createBankTransferMethod($payment));
            $this->em()->flush();
            if ('another method' !== $secondOrder) {
                $payment = $this->reloadPayment($payment);
                $payment->setMethod($this->em()->find($payu::class, $payu->getId()));
                $this->em()->flush();
            }
            $this->payInShop();
        }

        $orderIds = $this->payu->orderIds();
        self::assertCount(2, $orderIds);

        return [$payment, $orderIds[0], $orderIds[1]];
    }

    private function finalizeCaptureRequests(string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        foreach ($this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE) as $request) {
            if ($stateMachine->can($request, PaymentRequestTransitions::GRAPH, $transition)) {
                $stateMachine->apply($request, PaymentRequestTransitions::GRAPH, $transition);
            }
        }
        $this->em()->flush();
    }
}
