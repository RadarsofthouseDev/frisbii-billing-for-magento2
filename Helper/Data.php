<?php

/**
 * Copyright © radarsofthouse.dk All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Radarsofthouse\BillwerkPlusSubscription\Helper;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\PaymentException;
use Magento\Framework\Pricing\Helper\Data as PriceHelper;
use Magento\Sales\Api\Data\TransactionInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Radarsofthouse\BillwerkPlusSubscription\Model\StatusFactory;
use Magento\Catalog\Model\Product;
use Radarsofthouse\BillwerkPlusSubscription\Model\Cache;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Plan as PlanHelper;

class Data extends AbstractHelper
{
    public const CONFIG_PATH = 'payment/billwerkplus_subscription/';

    public const PAYMENT_METHODS = [
        'billwerkplus_subscription',
    ];

    public const TERMS_AND_CONDITIONS_NAME = 'frisbii_billing_terms_and_conditions';

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var BuilderInterface
     */
    protected $transactionBuilder;

    /**
     * @var PriceHelper
     */
    protected $priceHelper;

    /**
     * @var StatusFactory
     */
    protected $orderStatusFactory;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var SerializerInterface
     */
    private $serializer;

    /**
     * @var PlanHelper
     */
    private $planHelper;

    /**
     * @param Context $context
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param StoreManagerInterface $storeManager
     * @param ProductRepositoryInterface $productRepository
     * @param BuilderInterface $transactionBuilder
     * @param PriceHelper $priceHelper
     * @param StatusFactory $orderStatusFactory
     * @param CacheInterface $cache
     * @param SerializerInterface $serializer
     * @param PlanHelper $planHelper
     */
    public function __construct(
        Context                    $context,
        ScopeConfigInterface       $scopeConfig,
        EncryptorInterface         $encryptor,
        StoreManagerInterface      $storeManager,
        ProductRepositoryInterface $productRepository,
        BuilderInterface           $transactionBuilder,
        PriceHelper                $priceHelper,
        StatusFactory              $orderStatusFactory,
        CacheInterface             $cache,
        SerializerInterface        $serializer,
        PlanHelper                 $planHelper
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->storeManager = $storeManager;
        $this->productRepository = $productRepository;
        $this->transactionBuilder = $transactionBuilder;
        $this->priceHelper = $priceHelper;
        $this->orderStatusFactory = $orderStatusFactory;
        $this->cache = $cache;
        $this->serializer = $serializer;
        $this->planHelper = $planHelper;
    }

    /**
     * Get module configuration
     *
     * @param string $code
     * @param int|string|null $storeId
     * @return mixed
     */
    public function getConfig(string $code, $storeId = null)
    {
        return $this->scopeConfig->getValue(self::CONFIG_PATH . $code, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Get private api key from backend configuration
     *
     * @param integer|null $storeId
     * @return string $apiKey
     * @throws NoSuchEntityException
     */
    public function getApiKey($storeId = null)
    {

        if ($storeId === null) {
            $storeId = $this->storeManager->getStore()->getId();
        }

        $keyType = $this->getConfig('api_key_type', $storeId) == 1
            ? 'private_key'
            : 'private_key_test';

        return $this->getConfiguredApiKey($keyType, $storeId);
    }

    /**
     * Get a configured API key by environment.
     *
     * @param string $keyType
     * @param int|string|null $storeId
     * @return string
     */
    public function getConfiguredApiKey(string $keyType, $storeId = null)
    {
        if (!in_array($keyType, ['private_key', 'private_key_test'], true)) {
            return '';
        }

        return $this->decryptConfigValue($this->getConfig($keyType, $storeId));
    }

    /**
     * Get the webhook secret for the configured API key environment.
     *
     * @param int|string|null $storeId
     * @return string
     */
    public function getWebhookSecret($storeId = null)
    {
        $secretField = $this->getConfig('api_key_type', $storeId) == 1
            ? 'webhook_secret'
            : 'webhook_secret_test';

        return $this->decryptConfigValue($this->getConfig($secretField, $storeId));
    }

    /**
     * Decrypt a Magento encrypted configuration value while retaining support for plaintext values.
     *
     * @param mixed $value
     * @return string
     */
    private function decryptConfigValue($value)
    {
        $value = trim((string)$value);
        if ($value !== '' && preg_match('/^\d+:\d+:/', $value)) {
            try {
                $decryptedValue = $this->encryptor->decrypt($value);
                if ($decryptedValue !== '') {
                    return trim($decryptedValue);
                }
            } catch (\Exception $exception) {
                return '';
            }
        }

        return $value;
    }

    /**
     * Get customer data from order
     *
     * @param Order $order
     * @return array (customer data)
     */
    public function getCustomerData($order)
    {
        $testModeConfig = $this->getConfig('api_key_type', $order->getStoreId());
        $testMode = true;
        if ($testModeConfig == 1) {
            $testMode = false;
        }

        $address1 = $order->getBillingAddress()->getStreet(1);
        $address2 = $order->getBillingAddress()->getStreet(2);

        $vatId = '';
        if (!empty($order->getBillingAddress()->getVatId())) {
            $vatId = $order->getBillingAddress()->getVatId();
        }

        return [
            'email' => $order->getBillingAddress()->getEmail(),
            'first_name' => $order->getBillingAddress()->getFirstname(),
            'last_name' => $order->getBillingAddress()->getLastname(),
            'address' => $address1[0],
            'address2' => $address2[0],
            'city' => $order->getBillingAddress()->getCity(),
            'country' => $order->getBillingAddress()->getCountryId(),
            'phone' => $order->getBillingAddress()->getTelephone(),
            'company' => $order->getBillingAddress()->getCompany(),
            'postal_code' => $order->getBillingAddress()->getPostcode(),
            'vat' => $vatId,
            'test' => $testMode,
            'generate_handle' => true,
        ];
    }

    /**
     * Get billing address from order
     *
     * @param Order $order
     * @return array (billing address data)
     */
    public function getOrderBillingAddress($order)
    {
        if (null !== $order->getBillingAddress()) {
            $address1 = $order->getBillingAddress()->getStreetLine(1);
            $address2 = $order->getBillingAddress()->getStreetLine(2);

            $vatId = '';
            if (!empty($order->getBillingAddress()->getVatId())) {
                $vatId = $order->getBillingAddress()->getVatId();
            }

            return [
                'company' => $order->getBillingAddress()->getCompany(),
                'vat' => $vatId,
                'attention' => '',
                'address' => $address1,
                'address2' => $address2,
                'city' => $order->getBillingAddress()->getCity(),
                'country' => $order->getBillingAddress()->getCountryId(),
                'email' => $order->getBillingAddress()->getEmail(),
                'phone' => $order->getBillingAddress()->getTelephone(),
                'first_name' => $order->getBillingAddress()->getFirstname(),
                'last_name' => $order->getBillingAddress()->getLastname(),
                'postal_code' => $order->getBillingAddress()->getPostcode(),
                'state_or_province' => $order->getBillingAddress()->getRegion(),
            ];
        }
        return [
            'company' => '',
            'vat' => '',
            'attention' => '',
            'address' => '',
            'address2' => '',
            'city' => '',
            'country' => '',
            'email' => '',
            'phone' => '',
            'first_name' => '',
            'last_name' => '',
            'postal_code' => '',
            'state_or_province' => '',
        ];
    }

    /**
     * Get shipping address from order
     *
     * @param Order $order
     * @return array (shipping address data)
     */
    public function getOrderShippingAddress($order)
    {
        if (null === $order->getShippingAddress()) {
            return $this->getOrderBillingAddress($order);
        }

        $address1 = $order->getShippingAddress()->getStreetLine(1);
        $address2 = $order->getShippingAddress()->getStreetLine(2);

        $vatId = '';
        if (!empty($order->getShippingAddress()->getVatId())) {
            $vatId = $order->getShippingAddress()->getVatId();
        }

        return [
            'company' => $order->getShippingAddress()->getCompany(),
            'vat' => $vatId,
            'attention' => '',
            'address' => $address1,
            'address2' => $address2,
            'city' => $order->getShippingAddress()->getCity(),
            'country' => $order->getShippingAddress()->getCountryId(),
            'email' => $order->getShippingAddress()->getEmail(),
            'phone' => $order->getShippingAddress()->getTelephone(),
            'first_name' => $order->getShippingAddress()->getFirstname(),
            'last_name' => $order->getShippingAddress()->getLastname(),
            'postal_code' => $order->getShippingAddress()->getPostcode(),
            'state_or_province' => $order->getShippingAddress()->getRegion(),
        ];
    }

    /**
     * Get order lines data from order
     *
     * @param Order $order
     * @return array $orderLines
     */
    public function getOrderLines($order)
    {
        $orderTotalDue = $order->getTotalDue() * 100;
        $orderTotalDue = $this->toInt($orderTotalDue);
        $total = 0;
        $orderLines = [];

        /** @var \Magento\Sales\Model\Order\Item[] $orderitems */
        $orderitems = $order->getAllVisibleItems();

        /** @var \Magento\Sales\Model\Order\Item $orderitem */
        foreach ($orderitems as $orderitem) {
            try {
                $product = $this->productRepository->getById($orderitem->getProductId());
                $subEnabledAttribute = $product->getCustomAttribute('billwerk_sub_enabled');
                $subEnabled = null !== $subEnabledAttribute ? $subEnabledAttribute->getValue() : 0;
                $subPlanAttribute = $product->getCustomAttribute('billwerk_sub_plan');
                $subPlan = null !== $subPlanAttribute ? $subPlanAttribute->getValue() : '';
                if ($subEnabled && !empty($subPlan)) {
                    $line = [
                        'ordertext' => $orderitem->getName(),
                        'amount' => 0,
                        'quantity' => $this->toInt($orderitem->getQtyOrdered()),
                        'vat' => 0,
                        'amount_incl_vat' => "true",
                    ];
                    $orderLines[] = $line;
                    continue;
                }
            } catch (NoSuchEntityException $exception) {
                continue;
            }

            $amount = $orderitem->getPriceInclTax() * 100;
            $amount = round($amount);

            $qty = $orderitem->getQtyOrdered();

            $line = [
                'ordertext' => $orderitem->getProduct()->getName(),
                'amount' => $this->toInt($amount),
                'quantity' => $this->toInt($qty),
                'vat' => $orderitem->getTaxPercent() / 100,
                'amount_incl_vat' => "true",
            ];
            $orderLines[] = $line;

            $total = $total + $this->toInt($amount) * $this->toInt($qty);
        }

        // shipping
        $shippingAmount = ($order->getShippingInclTax() * 100);
        if ($shippingAmount != 0) {
            $line = [
                'ordertext' => !empty($order->getShippingDescription()) ? $order->getShippingDescription() :
                    __('Shipping')->render(),
                'amount' => $this->toInt($shippingAmount),
                'quantity' => 1,
            ];
            if ($order->getShippingTaxAmount() > 0) {
                $line['vat'] = $order->getShippingTaxAmount() / $order->getShippingAmount();
                $line['amount_incl_vat'] = "true";
            } else {
                $line['vat'] = 0;
                $line['amount_incl_vat'] = "true";
            }
            $orderLines[] = $line;
            $total = $total + $this->toInt($shippingAmount);
        }

        // discount
        $discountAmount = ($order->getDiscountAmount() * 100);
        if ($discountAmount != 0) {
            $line = [
                'ordertext' => !empty($order->getDiscountDescription()) ?
                    __('Discount: %1', $order->getDiscountDescription())->render() : __('Discount')->render(),
                'amount' => $this->toInt($discountAmount),
                'quantity' => 1,
                'vat' => 0,
                'amount_incl_vat' => "true",
            ];
            $orderLines[] = $line;
            $total = $total + $this->toInt($discountAmount);
        }

        // other: totals that are not lines (rounding, fees, ...), so the charge equals the order total
        if ($total != $orderTotalDue) {
            $amount = $orderTotalDue - $total;
            $line = [
                'ordertext' => __('Other')->render(),
                'amount' => $this->toInt($amount),
                'quantity' => 1,
                'vat' => 0,
                'amount_incl_vat' => "true",
            ];
            $orderLines[] = $line;
        }

        return $orderLines;
    }

    /**
     * Get allowed payment from backend configuration
     *
     * @param Order $order
     * @return array $paymentMethods
     */
    public function getPaymentMethods(Order $order)
    {
        $allowedPaymentConfig = $this->getConfig('allowwed_payment', $order->getStoreId());
        $paymentMethods = explode(',', $allowedPaymentConfig);
        if (strpos($allowedPaymentConfig, 'vipps_recurring') !== false) {
            $currencyCode = $order->getOrderCurrencyCode();
            if (!in_array($currencyCode, ['DKK', 'EUR', 'NOK'])) {
                unset($paymentMethods[array_search('vipps_recurring', $paymentMethods)]);
            }
        }
        return $paymentMethods;
    }

    /**
     * Prepare payment data
     *
     * @param array $paymentData
     * @return array $paymentData
     */
    public function preparePaymentData(array $paymentData)
    {

        if (array_key_exists('order_lines', $paymentData)) {
            unset($paymentData['order_lines']);
        }
        if (array_key_exists('billing_address', $paymentData)) {
            unset($paymentData['billing_address']);
        }
        if (array_key_exists('shipping_address', $paymentData)) {
            unset($paymentData['shipping_address']);
        }
        if (array_key_exists('amount', $paymentData) && $paymentData['amount'] > 0) {
            $paymentData['amount'] = $paymentData['amount'] / 100;
        }
        if (array_key_exists('refunded_amount', $paymentData) && $paymentData['refunded_amount'] > 0) {
            $paymentData['refunded_amount'] = $paymentData['refunded_amount'] / 100;
        }
        if (array_key_exists('authorized_amount', $paymentData) && $paymentData['authorized_amount'] > 0) {
            $paymentData['authorized_amount'] = $paymentData['authorized_amount'] / 100;
        }
        if (array_key_exists('source', $paymentData)) {
            if (!empty($paymentData['source'])) {
                foreach ($paymentData['source'] as $key => $value) {
                    $paymentData['source_' . $key] = $value;
                }
            }
            unset($paymentData['source']);
        }
        return $paymentData;
    }

    /**
     * Add transaction to order
     *
     * @param \Magento\Sales\Model\Order $order
     * @param array $paymentData
     * @return string TransactionId
     * @throws PaymentException
     */
    public function addTransactionToOrder($order, $paymentData = [])
    {
        try {
            $paymentData = $this->preparePaymentData($paymentData);

            $state = '';
            $isClosed = 0;
            if ($paymentData['state'] == 'authorized') {
                $state = \Magento\Sales\Model\Order\Payment\Transaction::TYPE_AUTH;
                $isClosed = 0;
            } elseif ($paymentData['state'] == 'settled') {
                $state = \Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE;
                $isClosed = 1;
            }

            $payment = $order->getPayment();
            $payment->setLastTransId($paymentData['transaction']);
            $payment->setTransactionId($paymentData['transaction']);
            $payment->setAdditionalInformation([\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS =>
            (array)$paymentData]);

            // show the amount the provider authorized (already in major units), not the order total
            $authorizedAmount = $paymentData['amount'] ?? $order->getGrandTotal();
            $formatedPrice = $order->getOrderCurrency()->formatTxt($authorizedAmount);

            $transaction = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($paymentData['transaction'])
                ->setAdditionalInformation([\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS =>
                (array)$paymentData])
                ->setFailSafe(true)
                ->build($state)
                ->setIsClosed($isClosed);

            // Add transaction to payment
            $payment->addTransactionCommentsToOrder(
                $transaction,
                __('The authorized amount is %1.', $formatedPrice)
            );
            $payment->setParentTransactionId(null);

            // Save payment, transaction and order
            $payment->save();
            $order->save();
            $transaction->save();

            $orderStatusAfterPayment = $this->getConfig('order_status_after_payment', $order->getStoreId());
            if (!empty($orderStatusAfterPayment)) {
                $order->setState($orderStatusAfterPayment, true);
                $order->setStatus($orderStatusAfterPayment);
                $order->addStatusToHistory(
                    $order->getStatus(),
                    'Frisbii : The authorized amount is ' . $formatedPrice
                );
                $order->save();
            }

            return $transaction->getTransactionId();
        } catch (\Exception $e) {
            throw new \Magento\Framework\Exception\PaymentException(
                __('addTransactionToOrder() Exception : ' . $e->getMessage())
            );
        }
    }

    /**
     * Convert integer amount to 2 decimal places
     *
     * @param int $amount
     * @return string
     */
    public function convertAmount(int $amount)
    {
        return number_format((float)($amount / 100), 2, '.', '');
    }

    /**
     * Compare the charge read from the API with the order total.
     *
     * @param array|bool $charge
     * @param Order $order
     * @return string|null error message, null when the charge matches the order
     */
    public function getChargeAmountError($charge, $order)
    {
        $expected = $this->toInt(round($order->getGrandTotal() * 100));
        $amount = is_array($charge) && isset($charge['amount']) ? (int)$charge['amount'] : null;
        $currency = is_array($charge) ? ($charge['currency'] ?? null) : null;

        if ($currency !== $order->getOrderCurrencyCode() || $amount !== $expected) {
            return sprintf(
                'charge %s %s does not match the order total %s %s.',
                $amount === null ? '-' : $this->convertAmount($amount),
                $currency ?? '-',
                $this->convertAmount($expected),
                $order->getOrderCurrencyCode()
            );
        }

        return null;
    }

    /**
     * Prepare capture transaction data
     *
     * @param array $transactionData
     * @return array $transactionData
     */
    public function prepareCaptureTransactionData(array $transactionData)
    {
        if (array_key_exists('amount', $transactionData)) {
            $transactionData['amount'] = $this->convertAmount((int)$transactionData['amount']);
        }

        if (array_key_exists('card_transaction', $transactionData)) {
            $cardTransaction = $transactionData['card_transaction'];
            $transactionData['card_transaction_ref_transaction'] =
                array_key_exists('ref_transaction', $cardTransaction) ? $cardTransaction['ref_transaction'] : '';
            $transactionData['card_transaction_fingerprint'] = array_key_exists('fingerprint', $cardTransaction) ?
                $cardTransaction['fingerprint'] : '';
            $transactionData['card_transaction_card_type'] = array_key_exists('card_type', $cardTransaction) ?
                $cardTransaction['card_type'] : '';
            $transactionData['card_transaction_exp_date'] = array_key_exists('exp_date', $cardTransaction) ?
                $cardTransaction['exp_date'] : '';
            $transactionData['card_transaction_masked_card'] = array_key_exists('masked_card', $cardTransaction) ?
                $cardTransaction['masked_card'] : '';
            unset($transactionData['card_transaction']);
        }

        return $transactionData;
    }

    /**
     * Create capture transaction
     *
     * @param Order $order
     * @param array $transactionData
     * @param array $chargeRes
     * @param null|string $authorizationTxnId
     * @return null|int (Magento Transaction ID)
     * @throws PaymentException
     */
    public function addCaptureTransactionToOrder(
        Order $order,
        array $transactionData = [],
        array $chargeRes = [],
        $authorizationTxnId = null
    ) {
        try {
            // prepare transaction data
            $transactionData = $this->prepareCaptureTransactionData($transactionData);

            // prepare payment data from Charge
            $paymentData = $this->preparePaymentData($chargeRes);

            //get payment object from order object
            $payment = $order->getPayment();
            $payment->setLastTransId($transactionData['id']);
            $payment->setTransactionId($transactionData['id']);
            $payment->setAdditionalInformation([Transaction::RAW_DETAILS => $paymentData]);
            $payment->setParentTransactionId($authorizationTxnId);

            $formatedPrice = $order->getBaseCurrency()->formatTxt($transactionData['amount']);
            $message = __('Frisbii : Captured amount of %1 by the webhook.', $formatedPrice);

            $transaction = $this->transactionBuilder->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($transactionData['id'])
                ->setAdditionalInformation([Transaction::RAW_DETAILS => $transactionData])
                ->setFailSafe(true)
                ->build(TransactionInterface::TYPE_CAPTURE);

            $payment->addTransactionCommentsToOrder($transaction, $message);
            $payment->save();
            $order->save();

            $transactionId = $transaction->save()->getTransactionId();

            if ($order->getBillwerkOrderType() === 'Mixed') {
                $orderStatusAfterPayment = $this->getConfig('order_status_after_payment', $order->getStoreId());
                $autoCapture = $this->getConfig('auto_capture', $order->getStoreId());
            } else {
                $orderStatusAfterPayment = 'complete';
                $autoCapture = true;
            }

            if (!empty($orderStatusAfterPayment) && $autoCapture) {
                $totalDue = $this->priceHelper->currency($order->getTotalDue(), true, false);
                $order->setState($orderStatusAfterPayment, true);
                $order->setStatus($orderStatusAfterPayment);
                $order->save();
            }
            return $transactionId;
        } catch (\Exception $e) {
            throw new \Magento\Framework\Exception\PaymentException(
                __('addCaptureTransactionToOrder() Exception : ' . $e->getMessage())
            );
        }
    }

    /**
     * Prepare refund transaction data
     *
     * @param array $transactionData
     * @return array $transactionData
     */
    public function prepareRefundTransactionData(array $transactionData)
    {
        if (isset($transactionData['amount'])) {
            $transactionData['amount'] = $this->convertAmount($transactionData['amount']);
        }

        if (isset($transactionData['card_transaction'])) {
            $cardTransaction = $transactionData['card_transaction'];
            unset($transactionData['card_transaction']);
            $transactionData['card_transaction_ref_transaction'] = $cardTransaction['ref_transaction'];
        }

        return $transactionData;
    }

    /**
     * Create refund transaction
     *
     * @param Order $order
     * @param array $transactionData
     * @param array $chargeRes
     * @return int (Magento Transaction ID)
     * @throws PaymentException
     */
    public function addRefundTransactionToOrder(Order $order, array $transactionData = [], array $chargeRes = [])
    {
        try {
            // prepare transaction data
            $transactionData = $this->prepareRefundTransactionData($transactionData);

            // prepare payment data from Charge
            $paymentData = $this->preparePaymentData($chargeRes);

            //get payment object from order object
            $payment = $order->getPayment();
            $payment->setLastTransId($transactionData['id']);
            $payment->setTransactionId($transactionData['id']);
            $payment->setAdditionalInformation([Transaction::RAW_DETAILS => $paymentData]);

            $formatedPrice = $order->getBaseCurrency()->formatTxt($transactionData['amount']);
            $message = __('Frisbii : Refunded amount of %1 by the webhook.', $formatedPrice);

            $transaction = $this->transactionBuilder
                ->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($transactionData['id'])
                ->setAdditionalInformation([Transaction::RAW_DETAILS => (array)$transactionData])
                ->setFailSafe(true)
                ->build(TransactionInterface::TYPE_REFUND);

            $payment->addTransactionCommentsToOrder($transaction, $message);
            $payment->setParentTransactionId(null);
            $payment->save();
            $order->save();

            return $transaction->save()->getTransactionId();
        } catch (\Exception $e) {
            throw new \Magento\Framework\Exception\PaymentException(
                __('addRefundTransactionToOrder() Exception : ' . $e->getMessage())
            );
        }
    }

    /**
     * Check is Frisbii payment method
     *
     * @param string $method
     * @return bool
     */
    public function isOurPaymentMethod($method = '')
    {
        if (in_array($method, self::PAYMENT_METHODS, true)) {
            return true;
        }
        return false;
    }

    /**
     * Convert variable to integer
     *
     * @param float|string $number
     * @return int
     */
    public function toInt($number)
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        if (gettype($number) == "double") {
            $number = round($number);
        }
        return (int)($number . "");
    }

    /**
     * Set Frisbii payment state to radarsofthouse_reepay_status
     *
     * @param \Magento\Sales\Model\Order\Payment $payment
     * @param string $state
     * @return void
     * @throws LocalizedException
     * @throws \Exception
     */
    public function setReepayPaymentState(Order\Payment $payment, $state)
    {
        $_additionalInfo = $payment->getAdditionalInformation();
        $_additionalInfo['raw_details_info']['state'] = $state;
        $payment->setAdditionalInformation($_additionalInfo);
        $payment->save();

        $orderId = $payment->getOrder()->getIncrementId();
        $orderStatus = $this->orderStatusFactory->create()->load($orderId, 'order_increment_id');
        if ($orderStatus->getStatusId()) {
            $orderStatus->setStatus($state);
            $orderStatus->save();
        }
    }

    /**
     * Check order is mixed order.
     *
     * @param Order $order
     * @return bool
     */
    public function isMixedOrder($order)
    {
        $currentOrderType = $order->getBillwerkOrderType();
        if (!empty($currentOrderType)) {
            return $currentOrderType === 'Mixed';
        }
        $isNormal = false;
        $isSubscription = false;
        foreach ($order->getItems() as $item) {
            try {
                $product = $this->productRepository->get($item->getSku());
                $subEnabledAttribute = $product->getCustomAttribute('billwerk_sub_enabled');
                $subEnabled = null !== $subEnabledAttribute ? $subEnabledAttribute->getValue() : 0;
                $subPlanAttribute = $product->getCustomAttribute('billwerk_sub_plan');
                $subPlan = null !== $subPlanAttribute ? $subPlanAttribute->getValue() : '';
                if (!$subEnabled || empty($subPlan)) {
                    $isSubscription = true;
                } else {
                    $isNormal = true;
                }
            } catch (NoSuchEntityException $noSuchEntityException) {
                continue;
            }
        }
        return ($isNormal && $isSubscription);
    }

    /**
     * Return true if the product is Frisbii subscription product
     *
     * @param Product $product
     * @return bool
     */
    public function isBillwerkSubscriptionProduct(Product $product)
    {
        return $product->getBillwerkSubEnabled() && $product->getBillwerkSubPlan()
            && !empty($product->getBillwerkSubPlan());
    }

    /**
     * Return true if the product is Frisbii subscription product by ID
     *
     * @param int $productId
     * @return bool
     */
    public function isBillwerkSubscriptionProductById($productId)
    {
        try {
            $product = $this->productRepository->getById($productId);
            $subEnabledAttribute = $product->getCustomAttribute('billwerk_sub_enabled');
            $subEnabled = null !== $subEnabledAttribute ? $subEnabledAttribute->getValue() : 0;
            $subPlanAttribute = $product->getCustomAttribute('billwerk_sub_plan');
            $subPlan = null !== $subPlanAttribute ? $subPlanAttribute->getValue() : '';
            if ($subEnabled && !empty($subPlan)) {
                return true;
            }
        } catch (NoSuchEntityException $e) {
            return false;
        }
        return false;
    }

    /**
     * Return true if the product is Frisbii subscription product by SKU
     *
     * @param string $sku
     * @return bool
     */
    public function isBillwerkSubscriptionProductBySku($sku)
    {
        try {
            $product = $this->productRepository->get($sku);
            $subEnabledAttribute = $product->getCustomAttribute('billwerk_sub_enabled');
            $subEnabled = null !== $subEnabledAttribute ? $subEnabledAttribute->getValue() : 0;
            $subPlanAttribute = $product->getCustomAttribute('billwerk_sub_plan');
            $subPlan = null !== $subPlanAttribute ? $subPlanAttribute->getValue() : '';
            if ($subEnabled && !empty($subPlan)) {
                return true;
            }
        } catch (NoSuchEntityException $e) {
            return false;
        }
        return false;
    }

    /**
     * Prepare subscription data.
     *
     * @param  array $plan
     * @return string
     */
    public function getPlanSchedule($plan)
    {
        $result = '';

        if (!empty($plan['schedule_type'])) {
            $type = $plan['schedule_type'];
            if (
                !empty($plan['schedule_fixed_day']) && !empty($plan['interval_length'])
                && $plan['schedule_type'] == 'month_fixedday'
            ) {
                if ($plan['schedule_fixed_day'] == 28) {
                    $type = 'ultimo';
                } elseif ($plan['schedule_fixed_day'] == 1) {
                    if ($plan['interval_length'] == 3) {
                        $type = 'primo';
                    } elseif ($plan['interval_length'] == 6) {
                        $type = 'half_yearly';
                    } elseif ($plan['interval_length'] == 12) {
                        $type = 'month_startdate_12';
                    }
                }
            }
            $scheduleText = $this->planScheduleTypeText($type);
            if (!empty($scheduleText)) {
                $result = '/' . ($plan['interval_length'] > 1 ?
                    "{$plan['interval_length']} {$scheduleText}s" : "$scheduleText");
            }
        }

        return $result;
    }

    /**
     *  Map schedule type to Text
     *
     * @param string $type
     * @return mixed|string
     */
    public function planScheduleTypeText($type)
    {
        $scheduleTypeText = [
            'daily' => __('Day', 'Radarsofthouse_BillwerkPlusSubscription'),
            'month_startdate' => __('Month', 'Radarsofthouse_BillwerkPlusSubscription'),
            'month_fixedday' => __('Month', 'Radarsofthouse_BillwerkPlusSubscription'),
            'month_lastday' => __('Month', 'Radarsofthouse_BillwerkPlusSubscription'),
            'primo' => __('Quarter', 'Radarsofthouse_BillwerkPlusSubscription'),
            'ultimo' => __('Quarter', 'Radarsofthouse_BillwerkPlusSubscription'),
            'half_yearly' => __('Half-year', 'Radarsofthouse_BillwerkPlusSubscription'),
            'month_startdate_12' => __('Year', 'Radarsofthouse_BillwerkPlusSubscription'),
            'weekly_fixedday' => __('Week', 'Radarsofthouse_BillwerkPlusSubscription'),
        ];
        return $scheduleTypeText[$type] ?? '';
    }

    /**
     * Get plan label.
     *
     * @param Product $product
     * @return mixed|string
     */
    public function getLabel($product)
    {
        $planHandle = $product->getData('billwerk_sub_plan');
        if ($product->getData('billwerk_sub_enabled') && $planHandle) {
            try {
                $storeId = $this->storeManager->getStore()->getId();
                $data = $this->loadPlansFromCache($storeId);
                if (empty($data)) {
                    $data = $this->createPlansCache($storeId);
                }
                if ($data && isset($data[$planHandle])) {
                    return $data[$planHandle];
                }
            } catch (NoSuchEntityException $e) {
                return '';
            }
        }

        return '';
    }

    /**
     * Load Cache
     *
     * @param int $storeId
     * @return array
     */
    private function loadPlansFromCache($storeId = null)
    {
        $data = [];
        $cacheKey = Cache::TYPE_IDENTIFIER;
        $serialize = $this->cache->load($cacheKey);
        if (!empty($serialize)) {
            $unSerialize = $this->serializer->unserialize($serialize);
            $data = $storeId ? ($unSerialize[$storeId] ?? []) : $unSerialize;
        }
        return $data;
    }

    /**
     * Refresh cache
     *
     * @param int $storeId
     * @return array
     */
    private function createPlansCache($storeId)
    {
        try {
            $apiKey = $this->getApiKey($storeId);
            $plans = $this->planHelper->getList($apiKey);
        } catch (NoSuchEntityException $e) {
            return [];
        }

        $cacheData = [];
        if (!empty($plans)) {
            foreach ($plans as $plan) {
                $cacheData[$plan['handle']] = '';
                $converted = $this->getPlanSchedule($plan);
                if (!empty($converted)) {
                    $cacheData[$plan['handle']] = $converted;
                }
            }
            $cacheKey = Cache::TYPE_IDENTIFIER;
            $cacheTag = Cache::CACHE_TAG;
            $currentCacheData = $this->loadPlansFromCache();
            $currentCacheData[$storeId] = $cacheData;
            $this->cache->save(
                $this->serializer->serialize($currentCacheData),
                $cacheKey,
                [$cacheTag],
                86400
            );
        }
        return $cacheData;
    }

    /**
     * Check if order requires age verification
     *
     * @param Order $order
     * @return bool|int
     */
    public function getAgeVerification($order): bool|int
    {
        $storeId = $order->getStoreId();
        $ageVerificationEnabled = $this->getConfig('age_verification_enabled', $storeId);
        if ($ageVerificationEnabled) {
            $ageVerificationNumber = 0;
            foreach ($order->getAllItems() as $item) {
                try {
                    $product = $this->productRepository->getById($item->getProductId());
                } catch (NoSuchEntityException $e) {
                    continue;
                }
                $isEnabled = $product->getData('frisbii_age_verification_enabled');
                if ($isEnabled) {
                    $attribute = $product->getCustomAttribute('frisbii_minimum_user_age');
                    if ($attribute && $attribute->getValue() > $ageVerificationNumber) {
                        $ageVerificationNumber = (int)$attribute->getValue();
                    }
                } elseif ($item->getParentItem()) {
                    try {
                        $product = $this->productRepository->getById($item->getParentItem()->getProductId());
                    } catch (NoSuchEntityException $e) {
                        continue;
                    }
                    $isEnabled = $product->getData('frisbii_age_verification_enabled');
                    if ($isEnabled) {
                        $attribute = $product->getCustomAttribute('frisbii_minimum_user_age');
                        if ($attribute && $attribute->getValue() > $ageVerificationNumber) {
                            $ageVerificationNumber = (int)$attribute->getValue();
                        }
                    }
                }
            }
            return $ageVerificationNumber > 0 ? $ageVerificationNumber : false;
        }
        return false;
    }
}
