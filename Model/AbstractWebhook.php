<?php

declare(strict_types=1);

namespace Atoa\AtoaPayment\Model;

use Atoa\AtoaPayment\Logger\AtoaPaymentLogger;
use Atoa\AtoaPayment\Model\Payment\Atoa;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\DB\Transaction;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Email\Sender\OrderCommentSender;
use Magento\Sales\Model\ResourceModel\Order as ResourceOrder;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactoryInterface;
use Magento\Sales\Model\Service\InvoiceService;

abstract class AbstractWebhook
{
    private END_POINT = 'https://api.atoa.me/api/payments/payment-status/:id?type=request';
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

    private function validate($paymentRequestId, $merchantId, $orderId, $currency, $paidAmount, $tipAmount, $status) {
        END_POINT.str_replace(':id', $paymentRequestId);
        $curl = $this->curlFactory->create();
        $curl->setHeaders([
            'Authorization' => 'Bearer ' . $this->_request->getParam('access_token'),
            'Content-Type' => 'application/json'
        ]);
        $curl->post(self::END_POINT);
        $response = json_decode($curl->getBody(), true);

        $accessToken = (string) $this->configProvider->getConfig(Atoa::ACCESS_TOKEN);
        $merchantIdFromAccessToken = explode(':', base64_decode($accessToken))[0];

        if ($merchantIdFromAccessToken != $response['merchantId']) {
            throw new LocalizedException(__('Merchant Id Not Found'));
        }
        if ($orderId != $response['orderId']) {
            throw new LocalizedException(__('Order Id Not Found'));
        }
        if ($response['status'] != $status) {
            throw new LocalizedException(__('Payment Status Not Found'));
        }
        if ($response['currency'] != $currency) {
            throw new LocalizedException(__('Currency Not Found'));
        }
        if ($response['paidAmount'] != $paidAmount) {
            throw new LocalizedException(__('The payment amount entered does not match the total due.'));
        }
        if ($response['tipAmount'] != $tipAmount) {
            throw new LocalizedException(__('The tip amount entered does not match the total due.'));
        }
    }
}
