<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Integration;

use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\Attributes\TestWith;
use Refberg\SyliusPayUPlugin\Api\Model\RefundCreated;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusPayUPlugin\Support\FakePayU;
use function array_column;
use function count;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class CancelAndExternalRefundTest extends IntegrationTestCase
{
    public function test_cancelling_the_payment_in_sylius_cancels_the_open_payu_order(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $retrievals = count($this->payu->requests('GET', '#^/api/v2_1/orders/' . $orderId . '$#'));

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $orderId . '$#'));
        self::assertCount($retrievals + 1, $this->payu->requests('GET', '#^/api/v2_1/orders/' . $orderId . '$#'));
        self::assertSame('CANCELED', $this->payu->order($orderId)['status']);
        self::assertSame('cancelled', $this->reloadPayment($payment)->getState());
        self::assertSame('CANCELED', $this->details($payment)->getOrderStatus($orderId));

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());

        // The late CANCELED notification changes nothing.
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('cancelled', $this->reloadPayment($payment)->getState());
    }

    /**
     * @param list<string> $warnings
     */
    #[TestWith(['notification', 'CANCELED', PaymentRequestInterface::STATE_COMPLETED, []])]
    #[TestWith(['notification', 'COMPLETED', PaymentRequestInterface::STATE_FAILED, [PaymentDetails::WARNING_LATE_PAYMENT]])]
    #[TestWith(['status', 'CANCELED', PaymentRequestInterface::STATE_COMPLETED, []])]
    public function test_cancel_of_a_pending_payu_order_is_closed_when_payu_finishes_the_order(string $checkedBy, string $finalStatus, string $expectedState, array $warnings): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'PENDING');
        $this->notifyOrder($orderId);

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $orderId . '$#'));
        self::assertSame('PENDING', $this->details($payment)->getOrderStatus($orderId));
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL)[0]->getState());

        $this->payu->setOrderStatus($orderId, $finalStatus);
        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        } else {
            $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_STATUS);
        }

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame($expectedState, $requests[0]->getState());
        $payment = $this->reloadPayment($payment);
        self::assertSame('cancelled', $payment->getState());
        self::assertSame($finalStatus, PaymentDetails::of($payment)->getOrderStatus($orderId));
        self::assertSame($warnings, array_column(PaymentDetails::of($payment)->warnings(), 'type'));
    }

    public function test_cancel_request_for_a_payment_that_was_not_cancelled_in_sylius_keeps_the_payu_order_open(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();

        $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_CANCEL);

        self::assertSame([], $this->payu->requests('DELETE'));
        self::assertSame('NEW', $this->payu->order($orderId)['status']);
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_payment_completed_before_the_cancel_reached_payu_is_flagged(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        // Paid at PayU, notification not delivered yet.
        $this->payu->setOrderStatus($orderId, 'COMPLETED');

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        self::assertCount(1, $this->payu->requests('DELETE', '#^/api/v2_1/orders/' . $orderId . '$#'));
        self::assertNotSame('CANCELED', $this->details($payment)->getOrderStatus($orderId));
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertIsString(self::at($requests[0]->getResponseData(), 'error'));
        self::assertStringContainsString('COMPLETED', self::at($requests[0]->getResponseData(), 'error'));

        $this->notifyOrder($orderId);
        $payment = $this->reloadPayment($payment);
        self::assertSame('cancelled', $payment->getState());
        self::assertSame(PaymentDetails::WARNING_LATE_PAYMENT, PaymentDetails::of($payment)->warnings()[0]['type'] ?? null);
    }

    public function test_cancel_in_sylius_racing_a_completed_notification_does_not_overwrite_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $stale = $this->reloadPayment($payment);
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_COMPLETED, $orderId);

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_CANCEL);
            self::fail('The stale cancel transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_COMPLETED, $this->storedState($stale));
        self::assertSame([], $this->payu->requests('DELETE'));
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL));
    }

    public function test_refund_in_sylius_racing_a_panel_refund_notification_does_not_overwrite_the_payment(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $stale = $this->reloadPayment($payment);
        $refundId = $this->payu->createPanelRefund($orderId, 1500);
        $this->payu->setRefundStatus($refundId, 'FINALIZED');
        // Only the narrow window: the notification is stored after the listener looked for an existing refund request.
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_REFUNDED, externalRefundId: $refundId);

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_REFUND);
            self::fail('The stale refund transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_REFUNDED, $this->storedState($stale));
        self::assertSame([], $this->payu->requests('POST', '#/refunds$#'));
        // The refund request a real notification completes is not recreated here: none may come from the stale transition.
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND));
    }

    public function test_full_refund_made_in_payu_panel_marks_the_payment_refunded(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $refundId = $this->payu->createPanelRefund($orderId, 1500);

        $body = $this->payu->refundNotificationBody($orderId, $refundId, 'FINALIZED');
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        // Sylius must not ask PayU for a second refund.
        self::assertSame([], $this->payu->requests('POST', '#/refunds$#'));
        self::assertSame(1500, $this->details($payment)->finalizedRefundAmount());
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertTrue(self::at($requests[0]->getResponseData(), 'covered_by_payu_panel_refunds'));
    }

    public function test_partial_refund_made_in_payu_panel_is_only_recorded(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $refundId = $this->payu->createPanelRefund($orderId, 500);

        $body = $this->payu->refundNotificationBody($orderId, $refundId, 'FINALIZED');
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame(500, $this->details($payment)->finalizedRefundAmount());

        $second = $this->payu->createPanelRefund($orderId, 1000);
        $body = $this->payu->refundNotificationBody($orderId, $second, 'FINALIZED');
        $this->notify($body, FakePayU::signatureHeader($body));

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->payu->requests('POST', '#/refunds$#'));
    }

    public function test_panel_refund_finalized_after_a_pending_notification_marks_the_payment_refunded(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $refundId = $this->payu->createPanelRefund($orderId, 1500);

        $pending = $this->payu->refundNotificationBody($orderId, $refundId, 'PENDING');
        self::assertSame(Response::HTTP_OK, $this->notify($pending, FakePayU::signatureHeader($pending))->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        $finalized = $this->payu->refundNotificationBody($orderId, $refundId, 'FINALIZED');
        self::assertSame(Response::HTTP_OK, $this->notify($finalized, FakePayU::signatureHeader($finalized))->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($finalized, FakePayU::signatureHeader($finalized))->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame(1500, $this->details($payment)->finalizedRefundAmount());
        self::assertSame([], $this->payu->requests('POST', '#/refunds$#'));
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertTrue(self::at($requests[0]->getResponseData(), 'covered_by_payu_panel_refunds'));
    }

    public function test_canceled_panel_refund_does_not_change_the_payment(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $refundId = $this->payu->createPanelRefund($orderId, 1500);

        $body = $this->payu->refundNotificationBody($orderId, $refundId, 'CANCELED');
        $this->notify($body, FakePayU::signatureHeader($body));

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame(0, $this->details($payment)->finalizedRefundAmount());
    }

    public function test_finalized_refund_notification_ahead_of_the_payu_api_is_retried_until_the_api_shows_it(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->payu->lastOrderId();
        $refundId = $this->payu->createPanelRefund($orderId, 1500);

        // Correctly signed, claims FINALIZED, but the PayU API still lists the refund as PENDING.
        $body = $this->payu->refundNotificationBody($orderId, $refundId, 'FINALIZED');
        $this->payu->setRefundStatus($refundId, 'PENDING');
        $this->client->catchExceptions(true);
        self::assertGreaterThanOrEqual(500, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->details($payment)->refunds());

        $this->payu->setRefundStatus($refundId, 'FINALIZED');
        self::assertSame(Response::HTTP_OK, $this->notify($body, FakePayU::signatureHeader($body))->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame(1500, $this->details($payment)->finalizedRefundAmount());
    }

    private function paidPayment(): PaymentInterface
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->payu->lastOrderId();
        $this->payu->setOrderStatus($orderId, 'COMPLETED');
        $this->notifyOrder($orderId);
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        return $payment;
    }

    /**
     * Writes the payment the way a concurrent notification would, behind the back of the entity manager.
     */
    private function storeInAnotherProcess(PaymentInterface $stale, string $state, ?string $completedOrderId = null, ?string $externalRefundId = null): void
    {
        $stored = new Payment();
        $stored->setDetails($stale->getDetails());
        if (null !== $completedOrderId) {
            $details = PaymentDetails::of($stored);
            $details->recordOrderStatus($completedOrderId, 'COMPLETED');
            $details->setCompletedOrderId($completedOrderId);
            $details->save();
        }
        if (null !== $externalRefundId) {
            $details = PaymentDetails::of($stored);
            $details->recordExternalRefund($externalRefundId, RefundCreated::STATUS_FINALIZED, (int) $stale->getAmount(), (string) $stale->getCurrencyCode());
            $details->save();
        }

        $this->em()->getConnection()->update(
            $this->em()->getClassMetadata($stale::class)->getTableName(),
            ['state' => $state, 'details' => json_encode($stored->getDetails(), JSON_THROW_ON_ERROR)],
            ['id' => $stale->getId()],
        );
    }

    private function applyStaleTransition(PaymentInterface $stale, string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($stale, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }

    // DBAL, because the entity manager is closed after the failed transaction.
    private function storedState(PaymentInterface $payment): mixed
    {
        return $this->em()->getConnection()->fetchOne(
            'SELECT state FROM ' . $this->em()->getClassMetadata($payment::class)->getTableName() . ' WHERE id = ?',
            [$payment->getId()],
        );
    }

    private function applyTransition(PaymentInterface $payment, string $transition): void
    {
        $payment = $this->reloadPayment($payment);
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($payment, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }
}
