<?php

declare(strict_types=1);

namespace Refberg\SyliusPayUPlugin\CommandHandler;

use LogicException;
use Psr\Log\LoggerInterface;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUException;
use Refberg\SyliusPayUPlugin\Api\Exception\PayUTransportException;
use Refberg\SyliusPayUPlugin\Api\Model\PayUOrder;
use Refberg\SyliusPayUPlugin\Api\PayUClientInterface;
use Refberg\SyliusPayUPlugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPayUPlugin\Config\InvalidConfigurationException;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_shift;
use function array_slice;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

/**
 * @property StateMachineInterface $stateMachine
 * @property LoggerInterface $logger
 */
trait PaymentRequestHandlerTrait
{
    /**
     * @param array<string, mixed> $responseData
     */
    private function completeRequest(PaymentRequestInterface $paymentRequest, array $responseData): void
    {
        $paymentRequest->setResponseData($responseData);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    private function failRequest(PaymentRequestInterface $paymentRequest, string $reason): void
    {
        $paymentRequest->setResponseData(['error' => $reason]);
        $this->transitionRequest($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    private function transitionRequest(PaymentRequestInterface $paymentRequest, string $transition): void
    {
        if ($this->stateMachine->can($paymentRequest, PaymentRequestTransitions::GRAPH, $transition)) {
            $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, $transition);
        }
    }

    /**
     * Sylius reuses a capture request that is not final, so a finished PayU order would send the customer back to a dead redirect URL.
     * Cancel requests that waited for PayU to confirm the cancellation are closed too.
     *
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param string|null $orderId null closes the capture requests of every PayU order with a final status; cancel requests are not limited to this order
     */
    private function closeCaptureRequests(?PaymentRequestRepositoryInterface $paymentRequestRepository, PaymentInterface $payment, ?string $orderId = null): void
    {
        if (!$paymentRequestRepository instanceof PaymentRequestRepositoryInterface) {
            return;
        }

        $details = PaymentDetails::of($payment);
        foreach ($paymentRequestRepository->findByPaymentIdAndStates($payment->getId(), [PaymentRequestInterface::STATE_PROCESSING]) as $openRequest) {
            if (PaymentRequestInterface::ACTION_CANCEL === $openRequest->getAction()) {
                $this->closeCancelRequest($openRequest, $details);

                continue;
            }

            $captureOrderId = $openRequest->getResponseData()['order_id'] ?? null;
            if (
                !is_string($captureOrderId) ||
                (null !== $orderId && $orderId !== $captureOrderId) ||
                !in_array($openRequest->getAction(), [PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::ACTION_AUTHORIZE], true)
            ) {
                continue;
            }

            $transition = match ($details->getOrderStatus($captureOrderId)) {
                PayUOrder::STATUS_COMPLETED => PaymentRequestTransitions::TRANSITION_COMPLETE,
                PayUOrder::STATUS_CANCELED => PaymentRequestTransitions::TRANSITION_FAIL,
                default => null,
            };
            if (null !== $transition) {
                $this->transitionRequest($openRequest, $transition);
            }
        }
    }

    private function closeCancelRequest(PaymentRequestInterface $cancelRequest, PaymentDetails $details): void
    {
        $responseData = $cancelRequest->getResponseData();
        $canceled = $responseData['canceled_order_ids'] ?? null;
        $unconfirmed = $responseData['unconfirmed_order_ids'] ?? null;
        if (!is_array($canceled) || !is_array($unconfirmed)) {
            return;
        }

        $open = false;
        foreach ($unconfirmed as $orderId) {
            $status = is_string($orderId) ? $details->getOrderStatus($orderId) : null;
            if (is_string($orderId) && PayUOrder::STATUS_COMPLETED === $status) {
                $this->failRequest($cancelRequest, sprintf('PayU order "%s" is "%s" after the cancel request.', $orderId, $status));

                return;
            }
            if (PayUOrder::STATUS_CANCELED !== $status) {
                $open = true;
            }
        }

        if (!$open) {
            $this->completeRequest($cancelRequest, ['canceled_order_ids' => [...$canceled, ...$unconfirmed]]);
        }
    }

    private function logUnconfirmedCancel(PaymentInterface $payment, string $orderId): void
    {
        $this->logger->warning('PayU accepted the cancel request but has not confirmed it yet; check the order in the PayU panel if it stays open.', [
            'payment_id' => $payment->getId(),
            'payu_order_id' => $orderId,
            'payu_status' => PayUOrder::STATUS_PENDING,
        ]);
    }

    /**
     * The method that created the PayU order; orders saved without its code fall back to the given method.
     *
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function orderMethod(?PaymentMethodRepositoryInterface $paymentMethodRepository, PaymentDetails $details, string $orderId, PaymentMethodInterface $fallback): PaymentMethodInterface
    {
        $code = $details->getOrderMethodCode($orderId);
        if (null === $code || $code === $fallback->getCode() || !$paymentMethodRepository instanceof PaymentMethodRepositoryInterface) {
            return $fallback;
        }

        $method = $paymentMethodRepository->findOneBy(['code' => $code]);

        return $method instanceof PaymentMethodInterface ? $method : $fallback;
    }

    // Refunds from Sylius use the payment's method, so it must be the PayU method that was paid.
    private function restorePaidMethod(PaymentInterface $payment, PaymentMethodInterface $method, string $orderId): void
    {
        if ($payment->getMethod() === $method) {
            return;
        }

        $previousMethod = $payment->getMethod();
        $payment->setMethod($method);

        // The applier saved its own details; a fresh read keeps completed_order_id.
        $completedDetails = PaymentDetails::of($payment);
        $completedDetails->addWarning(PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, $orderId);
        $completedDetails->save();
        $this->logger->warning('PayU paid the payment after the customer switched to another payment method; the PayU method was restored.', [
            'payment_id' => $payment->getId(),
            'payu_order_id' => $orderId,
            'switched_to_method' => $previousMethod?->getCode(),
        ]);
    }

    /**
     * CaptureCancelledListener cannot be relied on for these orders: what it can read depends on the Sylius encryption settings and on the order in which entities are loaded.
     *
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function cancelOtherOrders(PaymentSynchronizerInterface $synchronizer, ?PayUClientInterface $client, CredentialsResolverInterface $credentialsResolver, ?PaymentMethodRepositoryInterface $paymentMethodRepository, PaymentInterface $payment, PaymentMethodInterface $fallback): void
    {
        if (!$client instanceof PayUClientInterface) {
            return;
        }

        $uncheckedOrderIds = PaymentDetails::of($payment)->getOpenOrderIds();
        foreach (array_slice($uncheckedOrderIds, 0, 3) as $orderId) {
            array_shift($uncheckedOrderIds);
            $status = null;
            $reason = null;
            $unreachable = false;
            $unconfirmed = false;

            try {
                $credentials = $credentialsResolver->resolve($this->orderMethod($paymentMethodRepository, PaymentDetails::of($payment), $orderId, $fallback));
                $status = $client->retrieveOrder($credentials, $orderId)->status;
                if (!PayUOrder::isFinalStatus($status)) {
                    $client->cancelOrder($credentials, $orderId);
                    $status = $client->retrieveOrder($credentials, $orderId)->status;
                    $unconfirmed = PayUOrder::STATUS_PENDING === $status;
                }

                if (PayUOrder::STATUS_COMPLETED === $status) {
                    $synchronizer->synchronize($payment, $orderId, $credentials);
                } elseif (!$unconfirmed && PayUOrder::STATUS_CANCELED !== $status) {
                    $reason = sprintf('PayU order "%s" is "%s" after the cancel request.', $orderId, $status);
                }
            } catch (PayUException|InvalidConfigurationException $exception) {
                $reason = $exception->getMessage();
                $unreachable = $exception instanceof PayUTransportException;
            }

            if (null !== $status) {
                $details = PaymentDetails::of($payment);
                $details->recordOrderStatus($orderId, $status);
                $details->save();
            }
            if ($unconfirmed) {
                $this->logUnconfirmedCancel($payment, $orderId);
            }
            if (null === $reason) {
                continue;
            }

            $message = PayUOrder::STATUS_COMPLETED === $status
                ? 'Another PayU order of a paid payment is paid too, but it could not be verified; refund it manually in the PayU panel.'
                : 'Could not cancel another PayU order of a paid payment; check it in the PayU panel.';
            $this->logger->error($message, [
                'payment_id' => $payment->getId(),
                'payu_order_id' => $orderId,
                'payu_status' => $status,
                'reason' => $reason,
            ]);
            if ($unreachable) {
                break;
            }
        }

        if ([] !== $uncheckedOrderIds) {
            $this->logger->error('Other open PayU orders of a paid payment were not checked; check them in the PayU panel.', [
                'payment_id' => $payment->getId(),
                'payu_order_ids' => $uncheckedOrderIds,
            ]);
        }
    }

    private static function corePayment(PaymentRequestInterface $paymentRequest): PaymentInterface
    {
        $payment = $paymentRequest->getPayment();
        if (!$payment instanceof PaymentInterface) {
            throw new LogicException('PayU payment requests require a Sylius Core payment.');
        }

        return $payment;
    }
}
