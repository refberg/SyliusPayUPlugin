<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPayUPlugin\Unit\Payment;

use PHPUnit\Framework\TestCase;
use Refberg\SyliusPayUPlugin\Payment\PaymentDetails;
use Refberg\SyliusPayUPlugin\PayUGateway;
use Sylius\Component\Core\Model\Payment;

final class PaymentDetailsTest extends TestCase
{
    public function test_open_orders_are_listed_newest_first_without_final_ones(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addOrder('FIRST', 'ext-1', 1500, 'PLN');
        $details->addOrder('SECOND', 'ext-2', 1500, 'PLN');
        $details->addOrder('THIRD', 'ext-3', 1500, 'PLN');
        $details->recordOrderStatus('SECOND', 'CANCELED');

        self::assertSame(['THIRD', 'FIRST'], $details->getOpenOrderIds());
        self::assertSame('THIRD', $details->getCurrentOrderId());
    }

    /**
     * @deprecated
     */
    public function test_order_is_found_by_ext_order_id(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addOrder('FIRST', 'ext-1', 1500, 'PLN');
        $details->addOrder('SECOND', 'ext-2', 1500, 'PLN');

        self::assertSame('FIRST', $details->findOrderIdByExtOrderId('ext-1'));
        self::assertNull($details->findOrderIdByExtOrderId('ext-3'));
    }

    public function test_final_order_status_is_never_overwritten(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addOrder('ORDER', 'ext', 1500, 'PLN');
        $details->recordOrderStatus('ORDER', 'COMPLETED');
        $details->recordOrderStatus('ORDER', 'PENDING');
        $details->recordOrderStatus('UNKNOWN', 'COMPLETED');

        self::assertSame('COMPLETED', $details->getOrderStatus('ORDER'));
        self::assertNull($details->getOrderStatus('UNKNOWN'));
        self::assertFalse($details->hasOpenOrders());
    }

    public function test_order_keeps_the_code_of_the_method_that_created_it(): void
    {
        $payment = new Payment();
        $payment->setDetails([PayUGateway::DETAILS_KEY => ['orders' => ['NOT_STRING' => ['method_code' => 7]]]]);
        $details = PaymentDetails::of($payment);
        $details->addOrder('WITH_CODE', 'ext-1', 1500, 'PLN', 'PAYU');
        $details->addOrder('WITHOUT_CODE', 'ext-2', 1500, 'PLN');

        self::assertSame('PAYU', $details->getOrderMethodCode('WITH_CODE'));
        self::assertNull($details->getOrderMethodCode('WITHOUT_CODE'));
        self::assertNull($details->getOrderMethodCode('NOT_STRING'));
        self::assertNull($details->getOrderMethodCode('UNKNOWN'));
    }

    public function test_warnings_are_deduplicated_by_type_and_order(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addWarning('duplicate_payment', 'A');
        $details->addWarning('duplicate_payment', 'A');
        $details->addWarning('duplicate_payment', 'B');
        $details->addWarning('payment_completed_after_failure', 'A');

        self::assertSame([
            ['type' => 'duplicate_payment', 'order_id' => 'A'],
            ['type' => 'duplicate_payment', 'order_id' => 'B'],
            ['type' => 'payment_completed_after_failure', 'order_id' => 'A'],
        ], $details->warnings());
    }

    public function test_data_survives_saving_and_reloading(): void
    {
        $payment = new Payment();
        $payment->setDetails(['other_plugin' => 'kept']);

        $details = PaymentDetails::of($payment);
        $details->addOrder('ORDER', 'ext', 1500, 'PLN');
        $details->setCompletedOrderId('ORDER');
        $details->recordRefund('r-1', '501', 'PENDING', 1000, 'PLN');
        $details->recordRefund('r-2', '502', 'PENDING', 500, 'PLN');
        $details->save();

        $reloaded = PaymentDetails::of($payment);
        self::assertSame('kept', $payment->getDetails()['other_plugin']);
        self::assertSame('ORDER', $reloaded->getCompletedOrderId());
        self::assertCount(2, $reloaded->refunds());
        self::assertTrue($reloaded->hasActiveRefund());
    }

    public function test_refund_statuses_and_finalized_amount(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->recordRefund('r-1', '501', 'PENDING', 1000, 'PLN');
        $details->recordRefund('r-2', '502', 'PENDING', 500, 'PLN');

        self::assertTrue($details->updateRefundStatus('501', null, 'FINALIZED'));
        self::assertTrue($details->updateRefundStatus('unknown', 'r-2', 'CANCELED'));
        self::assertFalse($details->updateRefundStatus('999', 'r-9', 'FINALIZED'));
        // A final refund status is kept.
        self::assertTrue($details->updateRefundStatus('501', null, 'CANCELED'));

        self::assertSame(1000, $details->finalizedRefundAmount());
        self::assertTrue($details->hasActiveRefund());

        self::assertTrue($details->recordExternalRefund('700', 'FINALIZED', 300, 'PLN'));
        self::assertFalse($details->recordExternalRefund('700', 'FINALIZED', 300, 'PLN'));
        self::assertSame(1300, $details->finalizedRefundAmount());
    }

    public function test_refunds_made_in_the_payu_panel_are_not_an_active_sylius_refund(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->recordExternalRefund('700', 'PENDING', 500, 'PLN');

        self::assertFalse($details->hasActiveRefund());

        $details->recordRefund('r-1', '501', 'PENDING', 1000, 'PLN');

        self::assertTrue($details->hasActiveRefund());
    }

    public function test_active_refund_amount_skips_canceled_refunds(): void
    {
        $details = PaymentDetails::of(new Payment());
        self::assertSame(0, $details->activeRefundAmount());

        $details->recordRefund('r-1', '501', 'PENDING', 1000, 'PLN');
        $details->recordExternalRefund('700', 'FINALIZED', 300, 'PLN');
        $details->recordExternalRefund('701', 'CANCELED', 200, 'PLN');

        self::assertSame(1300, $details->activeRefundAmount());
    }

    public function test_only_canceled_refunds_are_inactive(): void
    {
        $details = PaymentDetails::of(new Payment());
        self::assertFalse($details->hasActiveRefund());

        $details->recordRefund('r-1', '501', 'PENDING', 1000, 'PLN');
        $details->updateRefundStatus('501', null, 'CANCELED');

        self::assertFalse($details->hasActiveRefund());
    }

    public function test_numeric_order_id_stays_a_string(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->addOrder('123', 'ext', 1500, 'PLN');

        self::assertSame(['123'], $details->getOpenOrderIds());
    }

    public function test_refund_status_found_by_numeric_ext_refund_id(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->recordRefund('42', '501', 'PENDING', 1000, 'PLN');

        self::assertTrue($details->updateRefundStatus('unknown', '42', 'FINALIZED'));
        self::assertSame(1000, $details->finalizedRefundAmount());
    }

    public function test_external_refund_is_keyed_with_payu_prefix(): void
    {
        $details = PaymentDetails::of(new Payment());
        $details->recordRefund('700', '501', 'PENDING', 1000, 'PLN');
        $details->recordExternalRefund('700', 'FINALIZED', 300, 'PLN');

        $refunds = $details->refunds();
        self::assertCount(2, $refunds);
        self::assertSame('501', $refunds['700']['refund_id'] ?? null);
        self::assertSame('700', $refunds['payu-700']['refund_id'] ?? null);
    }

    public function test_refund_without_amount_adds_nothing(): void
    {
        $payment = new Payment();
        $payment->setDetails([PayUGateway::DETAILS_KEY => ['refunds' => ['r-1' => ['refund_id' => '501', 'status' => 'FINALIZED']]]]);

        $details = PaymentDetails::of($payment);

        self::assertSame(0, $details->finalizedRefundAmount());
        self::assertSame(0, $details->activeRefundAmount());
    }
}
