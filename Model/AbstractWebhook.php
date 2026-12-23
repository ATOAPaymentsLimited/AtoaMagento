<?php

declare(strict_types=1);

namespace Atoa\AtoaPayment\Model;

use Atoa\AtoaPayment\Logger\AtoaPaymentLogger;
use Atoa\AtoaPayment\Model\Payment\Atoa;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\DB\Transaction;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderCommentSender;
use Magento\Sales\Model\ResourceModel\Order as ResourceOrder;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactoryInterface;
use Magento\Sales\Model\Service\InvoiceService;

abstract class AbstractWebhook
{
    private const STATUS_URL = 'https://api.atoa.me/api/payments/payment-status/%s?type=request';
    private const STATUS_TIMEOUT_SECONDS = 15;
    private const PAYMENT_NOT_INITIATED = 'PAYMENT_NOT_INITIATED';

    /**
     * @var ConfigProvider
     */
    protected ConfigProvider $configProvider;

    /**
     * @var AtoaPaymentLogger
     */
    protected AtoaPaymentLogger $logger;

    /**
     * @var CollectionFactoryInterface
     */
    protected CollectionFactoryInterface $collectionFactory;

    /**
     * @var ResourceOrder
     */
    protected ResourceOrder $resourceOrder;

    /**
     * @var InvoiceService
     */
    protected InvoiceService $invoiceService;

    /**
     * @var Transaction
     */
    protected Transaction $transaction;

    /**
     * @var OrderCommentSender
     */
    protected OrderCommentSender $orderSender;

    /**
     * @var Session
     */
    protected Session $checkoutSession;

    /**
     * @var HttpRequest
     */
    protected HttpRequest $request;

    /**
     * @var ?string
     */
    protected ?string $message = null;

    /** @var CurlFactory */
    protected CurlFactory $curlFactory;

    /**
     * Webhook construct.
     *
     * @param ConfigProvider $configProvider
     * @param AtoaPaymentLogger $logger
     * @param CollectionFactoryInterface $collectionFactory
     * @param ResourceOrder $resourceOrder
     * @param InvoiceService $invoiceService
     * @param Transaction $transaction
     * @param OrderCommentSender $orderSender
     * @param Session $checkoutSession
     * @param HttpRequest $request
     * @param CurlFactory $curlFactory
     */
    public function __construct(
        ConfigProvider $configProvider,
        AtoaPaymentLogger $logger,
        CollectionFactoryInterface $collectionFactory,
        ResourceOrder $resourceOrder,
        InvoiceService $invoiceService,
        Transaction $transaction,
        OrderCommentSender $orderSender,
        Session $checkoutSession,
        HttpRequest $request,
        CurlFactory $curlFactory,
    ) {
        $this->configProvider = $configProvider;
        $this->logger = $logger;
        $this->collectionFactory = $collectionFactory;
        $this->resourceOrder = $resourceOrder;
        $this->invoiceService = $invoiceService;
        $this->transaction = $transaction;
        $this->orderSender = $orderSender;
        $this->checkoutSession = $checkoutSession;
        $this->request = $request;
        $this->curlFactory = $curlFactory;
    }

    /**
     * Get response message.
     *
     * @return ?string
     */
    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * Returns true only if the webhook originated from this Magento plugin.
     * Compares redirectUrlParams['source'] (case-insensitive) against Atoa::SOURCE.
     *
     * @param mixed $redirectUrlParams
     * @return bool
     */
    protected function isMagentoPaymentWebhook(mixed $redirectUrlParams): bool
    {
        if (!is_array($redirectUrlParams)) {
            return false;
        }
        return strtolower($redirectUrlParams['source'] ?? '') === Atoa::SOURCE;
    }

    /**
     * Validate webhook request signature.
     * Tries V2 (X-Atoa-Signature header) first, falls back to V1 (signatureHash param).
     *
     * @param ?string $orderId
     * @param ?string $paymentRequestId
     * @param ?string $signatureHash
     * @return bool
     */
    protected function validateRequest(?string $orderId, ?string $paymentRequestId, ?string $signatureHash): bool
    {
        $signatureHeader = $this->request->getHeader('X-Atoa-Signature');

        if (is_string($signatureHeader) && $signatureHeader !== '') {
            $this->logger->info('[VALIDATE_REQUEST] V2 signature header detected');
            return $this->validateV2Signature($signatureHeader);
        }

        $this->logger->info('[VALIDATE_REQUEST] Using V1 signature verification');
        if (empty($orderId) || empty($paymentRequestId) || empty($signatureHash)) {
            $this->logger->info('[VALIDATE_REQUEST] No signature found');
            return false;
        }

        $accessToken = (string) $this->configProvider->getConfig(Atoa::ACCESS_TOKEN);
        $expected = hash_hmac('sha256', $orderId . '|' . $paymentRequestId, $accessToken);
        return hash_equals($expected, $signatureHash);
    }

    /**
     * Verify V2 signature: HMAC-SHA256 of raw request body with signing secret.
     * Header format: "v1=<hex>", Secret format: "whsec_<base64>"
     *
     * @param string $signatureHeader
     * @return bool
     */
    private function validateV2Signature(string $signatureHeader): bool
    {
        $signingSecret = (string) $this->configProvider->getConfig(Atoa::WEBHOOK_SIGNING_SECRET);
        if (empty($signingSecret)) {
            $this->logger->info('[VALIDATE_REQUEST] No signing secret configured');
            return false;
        }

        $parts = explode('_', $signingSecret, 2);
        if (count($parts) < 2 || $parts[1] === '') {
            $this->logger->info('[VALIDATE_REQUEST] Invalid signing secret format');
            return false;
        }

        $secret = base64_decode($parts[1]);
        if ($secret === '' || $secret === false) {
            $this->logger->info('[VALIDATE_REQUEST] Failed to decode signing secret');
            return false;
        }

        $rawBody = (string) $this->request->getContent();
        $expected = 'v1=' . hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, $signatureHeader);
    }

    /**
     * Ask Atoa for the real payment. Returns it only when it belongs to this merchant and this order.
     * Throws when the API can't confirm it yet, so the webhook fails and Atoa retries.
     *
     * @param string $paymentRequestId
     * @param Order $order
     * @return array|null Null when the payment is for another merchant or order.
     * @throws LocalizedException
     */
    protected function fetchVerifiedPayment(string $paymentRequestId, Order $order): ?array
    {
        $context = ['order_id' => $order->getIncrementId(), 'payment_request_id' => $paymentRequestId];
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::STATUS_TIMEOUT_SECONDS);
        try {
            $curl->get($this->getStatusUrl($paymentRequestId));
        } catch (\Exception $e) {
            $this->logger->error('[PAYMENT_CHECK_FAILED] status API unreachable: ' . $e->getMessage(), $context);
            throw new LocalizedException(__('Atoa payment status is not available yet. Please retry.'));
        }
        $payment = json_decode((string)$curl->getBody(), true);

        if ($curl->getStatus() !== 200
            || !is_array($payment)
            || empty($payment['status'])
            || $payment['status'] === self::PAYMENT_NOT_INITIATED
        ) {
            $this->logger->warning('[PAYMENT_CHECK_FAILED] status not available, HTTP ' . $curl->getStatus(), $context);
            throw new LocalizedException(__('Atoa payment status is not available yet. Please retry.'));
        }

        $merchantId = $this->getMerchantIdFromKey();
        if ($merchantId === null) {
            $this->logger->error('[PAYMENT_CHECK_FAILED] API key could not be decoded', $context);
            return null;
        }
        if ((string)($payment['merchantId'] ?? '') !== $merchantId
            || (string)($payment['orderId'] ?? '') !== (string)$order->getIncrementId()
        ) {
            $this->logger->warning('[PAYMENT_CHECK_FAILED] payment is not for this merchant or order', $context);
            return null;
        }

        return $payment;
    }

    /**
     * Status API URL for a payment request; sandbox keys must be checked against the sandbox.
     *
     * @param string $paymentRequestId
     * @return string
     */
    private function getStatusUrl(string $paymentRequestId): string
    {
        $url = sprintf(self::STATUS_URL, rawurlencode($paymentRequestId));
        if ($this->configProvider->getConfig(Atoa::IS_SANDBOX)) {
            $url .= '&env=sandbox';
        }
        return $url;
    }

    /**
     * True when the paid amount minus tip equals the grand total (in pennies) and the currency matches.
     *
     * @param array $payment
     * @param Order $order
     * @return bool
     */
    protected function isFullAmountPaid(array $payment, Order $order): bool
    {
        $paid = $this->toPennies($payment['paidAmount'] ?? 0) - $this->toPennies($payment['tipAmount'] ?? 0);
        return $paid === $this->toPennies($order->getGrandTotal())
            && ($payment['currency'] ?? '') === $order->getOrderCurrencyCode();
    }

    /**
     * Money as whole pennies, so float rounding can't break the comparison.
     *
     * @param mixed $amount
     * @return int
     */
    private function toPennies($amount): int
    {
        return (int)round((float)$amount * 100);
    }

    /**
     * Our merchant ID from our own API key: base64("merchantId:secret").
     *
     * @return string|null Null when the key can't be decoded.
     */
    private function getMerchantIdFromKey(): ?string
    {
        $decoded = base64_decode((string)$this->configProvider->getConfig(Atoa::ACCESS_TOKEN), true);
        if ($decoded === false || strpos($decoded, ':') === false) {
            return null;
        }
        return explode(':', $decoded, 2)[0];
    }
}
