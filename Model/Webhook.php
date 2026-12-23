<?php
declare(strict_types=1);

namespace Atoa\AtoaPayment\Model;

use Atoa\AtoaPayment\Api\Data\StatusDetailsDataInterface;
use Atoa\AtoaPayment\Api\Data\StoreDetailsDataInterface;
use Atoa\AtoaPayment\Api\WebhookInterface;
use Atoa\AtoaPayment\Model\Payment\Atoa;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice as OrderInvoice;

class Webhook extends AbstractWebhook implements WebhookInterface
{
    /** API statuses meaning the payment is still in progress. */
    private const IN_PROGRESS_STATUSES = [
        Atoa::PAYMENT_STATUS_PENDING,
        Atoa::PAYMENT_STATUS_AWAITING_AUTHORIZATION,
    ];

    /**
     * Execute
     *
     * @param ?string $merchantId
     * @param ?string $customerId
     * @param ?string $consumerId
     * @param ?string $merchantName
     * @param ?string $paymentIdempotencyId
     * @param ?string $status
     * @param StatusDetailsDataInterface|null $statusDetails
     * @param ?string $paidAmount
     * @param ?string $tipAmount
     * @param ?string $currency
     * @param ?string $createdAt
     * @param ?string $updatedAt
     * @param ?string $taxAmount
     * @param ?string $serviceAmount
     * @param StoreDetailsDataInterface $storeDetails
     * @param ?string $orderId
     * @param ?string $paymentRequestId
     * @param mixed $redirectUrlParams
     * @param ?string $redirectUrl
     * @param ?string $signatureHash
     * @param ?string $errorDescription
     * @param ?string $eventType
     * @return WebhookInterface
     * @throws AlreadyExistsException
     * @throws LocalizedException
     */
    public function execute(
        ?string $merchantId,
        ?string $customerId,
        ?string $consumerId,
        ?string $merchantName,
        ?string $paymentIdempotencyId,
        ?string $status,
        ?\Atoa\AtoaPayment\Api\Data\StatusDetailsDataInterface $statusDetails,
        ?string $paidAmount,
        ?string $tipAmount,
        ?string $currency,
        ?string $createdAt,
        ?string $updatedAt,
        ?string $taxAmount,
        ?string $serviceAmount,
        \Atoa\AtoaPayment\Api\Data\StoreDetailsDataInterface $storeDetails,
        ?string $orderId,
        ?string $paymentRequestId,
        mixed $redirectUrlParams = null,
        ?string $redirectUrl = null,
        ?string $signatureHash = null,
        ?string $errorDescription = null,
        ?string $eventType = null
    ): WebhookInterface {
        $this->logger->info('*******************************************************************');
        $this->logger->info('[PROCESS_WEBHOOK_START]');
        $this->logger->info('[WEBHOOK_PARAMS]', [
            'merchant_id' => $merchantId,
            'customer_id' => $customerId,
            'consumer_id' => $consumerId,
            'merchant_name' => $merchantName,
            'payment_idempotency_id' => $paymentIdempotencyId,
            'status' => $status,
            'status_details' => [
                'status' => $statusDetails ? $statusDetails->getStatus() : '',
                'status_update_date' => $statusDetails ? $statusDetails->getStatusUpdateDate() : '',
                'iso_status' => [
                    'name' => $statusDetails ? $statusDetails->getIsoStatus()->getName() : '',
                    'code' => $statusDetails ? $statusDetails->getIsoStatus()->getCode() : ''
                ]
            ],
            'paid_amount' => $paidAmount,
            'tip_amount' => $tipAmount,
            'currency' => $currency,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'tax_amount' => $taxAmount,
            'service_amount' => $serviceAmount,
            'store_details' => [
                'id' => $storeDetails->getId(),
                'address' => $storeDetails->getAddress(),
                'location_name' => $storeDetails->getLocationName()
            ],
            'order_id' => $orderId,
            'payment_request_id' => $paymentRequestId,
            'signature_hash' => $signatureHash,
            'error_description' => $errorDescription,
            'redirect_url_params' => $redirectUrlParams,
            'redirect_url' => $redirectUrl
        ]);
        $this->logger->info('[WEBHOOK_PARAMS_END]');

        if (!$this->isMagentoPaymentWebhook($redirectUrlParams)) {
            $got = is_array($redirectUrlParams) ? (strtolower($redirectUrlParams['source'] ?? '') ?: 'none') : 'none';
            $this->message = sprintf('Webhook ignored: expected source "%s", received "%s".', Atoa::SOURCE, $got);
            $this->logger->info('[PROCESS_WEBHOOK_END] ' . $this->message);
            $this->logger->info('*******************************************************************');
            return $this;
        }

        if (!$this->validateRequest($orderId, $paymentRequestId, $signatureHash)) {
            $this->logger->info('[PROCESS_WEBHOOK_END]', ['signature hash not match']);
            $this->logger->info('*******************************************************************');
            return $this;
        }

        /** @var Order $order */
        $order = $this->collectionFactory->create()
            ->addFieldToFilter('increment_id', ['eq' => $orderId])
            ->addFieldToFilter('customer_email', ['eq' => $customerId])
            ->setPageSize(1)
            ->getFirstItem();

        $method = $order->getPayment() ? $order->getPayment()->getMethod() : null;
        if (!$order->getId() || !in_array($method, [Atoa::CODE, Atoa::CODE_CARD], true)) {
            $this->logger->info('[PROCESS_WEBHOOK_END]', ['order not found']);
            $this->logger->info('*******************************************************************');
            return $this;
        }

        $payment = $this->fetchVerifiedPayment((string)$paymentRequestId, $order);
        if ($payment === null) {
            $this->message = 'Payment does not belong to this merchant or order.';
            $this->logger->info('[PROCESS_WEBHOOK_END] ' . $this->message);
            return $this;
        }

        // A COMPLETED webhook the API can't confirm yet fails, so Atoa retries instead of the order staying unpaid.
        if ($status === Atoa::PAYMENT_STATUS_COMPLETED
            && in_array($payment['status'], self::IN_PROGRESS_STATUSES, true)
        ) {
            $this->logger->warning('[PROCESS_WEBHOOK_END] COMPLETED webhook not confirmed by the API yet', [
                'order_id' => $order->getIncrementId(),
                'payment_request_id' => $paymentRequestId,
                'api_status' => $payment['status'],
            ]);
            throw new LocalizedException(__('Atoa payment is not completed yet. Please retry.'));
        }

        // From here on, trust the Atoa API response, never the webhook body.
        $status = $payment['status'];
        $paidAmount = $payment['paidAmount'] ?? null;
        $currency = $payment['currency'] ?? null;

        if ($status === Atoa::PAYMENT_STATUS_PENDING) {
            $order->addCommentToStatusHistory(
                __(
                    'Authorized amount of %1 %2 online. Pay request ID: %3 ',
                    $paidAmount,
                    $currency,
                    $paymentRequestId
                )->__toString(),
                $this->configProvider->getConfig(Atoa::NEW_ORDER_STATUS)
            );
        }

        if ($status === Atoa::PAYMENT_STATUS_COMPLETED) {
            if ($this->isAlreadyPaid($order)) {
                $this->message = 'Order already paid, invoiced or on hold, nothing to do.';
                $this->logger->info('[PROCESS_WEBHOOK_END] ' . $this->message, ['order_id' => $order->getIncrementId()]);
                return $this;
            }
            if (!$this->isFullAmountPaid($payment, $order)) {
                $this->holdForAmountMismatch($payment, $order, (string)$paymentRequestId);
                return $this;
            }
            $order->addCommentToStatusHistory(
                __(
                    'Captured amount of %1 %2 online. Pay request ID: %3 ',
                    $paidAmount,
                    $currency,
                    $paymentRequestId
                )->__toString(),
                $this->configProvider->getConfig(Atoa::PAID_ORDER_STATUS)
            );
            if ($this->configProvider->getConfig(Atoa::CREATE_AUTO_INVOICE)) {
                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(OrderInvoice::CAPTURE_ONLINE);
                $invoice->register();
                $invoice->save();
                $transactionSave = $this->transaction->addObject(
                    $invoice
                )->addObject(
                    $invoice->getOrder()
                );
                $transactionSave->save();
                $this->invoiceService->notify((int)$invoice->getId());
            }
        }

        if ($status === Atoa::PAYMENT_STATUS_FAILED
            && $this->configProvider->getConfig(Atoa::CANCEL_ORDER_STATUS) === 'canceled'
            && $order->canCancel()
        ) {
            $order->cancel()
                ->addCommentToStatusHistory(
                    __('Canceled order. Pay request ID: %1 ', $paymentRequestId)->__toString()
                );
        }

        $this->resourceOrder->save($order);
        if ($order->getState() === Order::STATE_CANCELED) {
            try {
                $this->orderSender->send(
                    $order,
                    true,
                    __('Canceled order. Pay request ID: %1 ', $paymentRequestId)->__toString()
                );
            } catch (\Exception $e) {
                $this->logger->info('[PROCESS_WEBHOOK_END] Email send failed: ' . $e->getMessage());
            }
        }
        $this->logger->info('[PROCESS_WEBHOOK_END]', ['process order successfully']);
        $this->logger->info('*******************************************************************');
        return $this;
    }

    /**
     * True when a completed payment can no longer be applied: the order is invoiced, on hold or closed, or already
     * carries the configured paid status (auto invoice off).
     *
     * @param Order $order
     * @return bool
     */
    private function isAlreadyPaid(Order $order): bool
    {
        if (!$order->canInvoice()) {
            return true;
        }
        $paidStatus = (string)$this->configProvider->getConfig(Atoa::PAID_ORDER_STATUS);
        return !$this->configProvider->getConfig(Atoa::CREATE_AUTO_INVOICE)
            && $paidStatus !== ''
            && $paidStatus !== (string)$this->configProvider->getConfig(Atoa::NEW_ORDER_STATUS)
            && $order->getStatus() === $paidStatus;
    }

    /**
     * Put the order on hold with a note when the paid amount or currency doesn't match. Not invoiced.
     *
     * @param array $payment
     * @param Order $order
     * @param string $paymentRequestId
     * @return void
     * @throws AlreadyExistsException
     */
    private function holdForAmountMismatch(array $payment, Order $order, string $paymentRequestId): void
    {
        if ($order->canHold()) {
            $order->hold();
        }
        $order->addCommentToStatusHistory(__(
            'Atoa amount mismatch. Paid %1 %2 (tip %3), expected %4 %5. Not invoiced. Pay request ID: %6',
            $payment['paidAmount'] ?? 0,
            $payment['currency'] ?? '',
            $payment['tipAmount'] ?? 0,
            $order->getGrandTotal(),
            $order->getOrderCurrencyCode(),
            $paymentRequestId
        )->__toString());
        $this->resourceOrder->save($order);
        $this->logger->warning('[PROCESS_WEBHOOK_END] amount or currency mismatch, order on hold', [
            'order_id' => $order->getIncrementId(),
            'payment_request_id' => $paymentRequestId,
        ]);
    }
}
