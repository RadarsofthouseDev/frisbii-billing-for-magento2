<?php

/**
 * Copyright © radarsofthouse.dk All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Radarsofthouse\BillwerkPlusSubscription\Controller\Standard;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Radarsofthouse\BillwerkPlusSubscription\Api\CustomerSubscriberRepositoryInterface;
use Radarsofthouse\BillwerkPlusSubscription\Api\CustomerSubscriptionRepositoryInterface;
use Radarsofthouse\BillwerkPlusSubscription\Api\Data\CustomerSubscriberInterfaceFactory;
use Radarsofthouse\BillwerkPlusSubscription\Api\Data\CustomerSubscriptionInterfaceFactory;
use Radarsofthouse\BillwerkPlusSubscription\Api\Data\SessionInterfaceFactory;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Charge;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Data;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Logger;
use Radarsofthouse\BillwerkPlusSubscription\Helper\MixedSubscription;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Payment;
use Radarsofthouse\BillwerkPlusSubscription\Helper\PaymentMethod;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Subscription;

class Accept extends Action
{

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var Http
     */
    protected $request;

    /**
     * @var UrlInterface
     */
    protected $url;

    /**
     * @var JsonFactory
     */
    protected $resultJsonFactory;

    /**
     * @var Data
     */
    protected $helper;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;

    /**
     * @var RedirectFactory
     */
    protected $resultRedirectFactory;

    /**
     * @var SessionInterfaceFactory
     */
    protected $sessionInterfaceFactory;

    /**
     * @var Subscription
     */
    protected $subscriptionHelper;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var CustomerSubscriberInterfaceFactory
     */
    protected $customerSubscriberFactory;

    /**
     * @var CustomerSubscriptionInterfaceFactory
     */
    protected $customerSubscriptionFactory;

    /**
     * @var CustomerSubscriberRepositoryInterface
     */
    protected $customerSubscriberRepository;

    /**
     * @var CustomerSubscriptionRepositoryInterface
     */
    protected $customerSubscriptionRepository;
    /**
     * @var Payment
     */
    protected $paymentHelper;

    /**
     * @var Charge
     */
    protected $chargeHelper;

    /**
     * @var PaymentMethod
     */
    protected $paymentMethodHelper;

    /**
     * @var LockManagerInterface
     */
    protected $lockManager;

    /**
     * @var MixedSubscription
     */
    protected $mixedSubscription;

    /**
     * @param Context $context
     * @param Http $request
     * @param JsonFactory $resultJsonFactory
     * @param RedirectFactory $resultRedirectFactory
     * @param Data $helper
     * @param Subscription $subscriptionHelper
     * @param Logger $logger
     * @param CheckoutSession $checkoutSession
     * @param SessionInterfaceFactory $sessionInterfaceFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param ProductRepositoryInterface $productRepository
     * @param CustomerSubscriberInterfaceFactory $customerSubscriberFactory
     * @param CustomerSubscriptionInterfaceFactory $customerSubscriptionFactory
     * @param CustomerSubscriberRepositoryInterface $customerSubscriberRepository
     * @param CustomerSubscriptionRepositoryInterface $customerSubscriptionRepository
     * @param Payment $paymentHelper
     * @param Charge $chargeHelper
     * @param PaymentMethod $paymentMethodHelper
     * @param LockManagerInterface $lockManager
     * @param MixedSubscription $mixedSubscription
     */
    public function __construct(
        Context $context,
        Http $request,
        JsonFactory $resultJsonFactory,
        RedirectFactory $resultRedirectFactory,
        Data $helper,
        Subscription $subscriptionHelper,
        Logger $logger,
        CheckoutSession $checkoutSession,
        SessionInterfaceFactory $sessionInterfaceFactory,
        OrderRepositoryInterface $orderRepository,
        ProductRepositoryInterface $productRepository,
        CustomerSubscriberInterfaceFactory $customerSubscriberFactory,
        CustomerSubscriptionInterfaceFactory $customerSubscriptionFactory,
        CustomerSubscriberRepositoryInterface $customerSubscriberRepository,
        CustomerSubscriptionRepositoryInterface $customerSubscriptionRepository,
        Payment $paymentHelper,
        Charge $chargeHelper,
        PaymentMethod $paymentMethodHelper,
        LockManagerInterface $lockManager,
        MixedSubscription $mixedSubscription
    ) {
        $this->request = $request;
        $this->url = $context->getUrl();
        $this->resultJsonFactory = $resultJsonFactory;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->helper = $helper;
        $this->subscriptionHelper = $subscriptionHelper;
        $this->logger = $logger;
        $this->checkoutSession = $checkoutSession;
        $this->sessionInterfaceFactory = $sessionInterfaceFactory;
        $this->orderRepository = $orderRepository;
        $this->productRepository = $productRepository;
        $this->customerSubscriberFactory = $customerSubscriberFactory;
        $this->customerSubscriptionFactory = $customerSubscriptionFactory;
        $this->customerSubscriberRepository = $customerSubscriberRepository;
        $this->customerSubscriptionRepository = $customerSubscriptionRepository;
        $this->paymentHelper = $paymentHelper;
        $this->chargeHelper = $chargeHelper;
        $this->paymentMethodHelper = $paymentMethodHelper;
        $this->lockManager = $lockManager;
        $this->mixedSubscription = $mixedSubscription;
        parent::__construct($context);
    }

    /**
     * Execute
     */
    public function execute()
    {
        $params = $this->request->getParams();
        $id = isset($params['id']) && is_scalar($params['id']) ? trim((string)$params['id']) : '';
        $invoice = isset($params['invoice']) && is_scalar($params['invoice']) ? trim((string)$params['invoice']) : '';
        $customerParam = isset($params['customer']) && is_scalar($params['customer'])
            ? trim((string)$params['customer'])
            : '';
        $paymentMethodParam = isset($params['payment_method']) && is_scalar($params['payment_method'])
            ? trim((string)$params['payment_method'])
            : '';
        $subscriptionParam = isset($params['subscription']) && is_scalar($params['subscription'])
            ? trim((string)$params['subscription'])
            : '';
        $isAjax = isset($params['_isAjax']) ? 1 : 0;

        // log only the known parameters, shortened: the request can contain anything
        $logParams = [];
        foreach (['id', 'invoice', 'customer', 'payment_method', 'subscription', 'error'] as $key) {
            if (isset($params[$key]) && is_scalar($params[$key])) {
                $logParams[$key] = substr((string)$params[$key], 0, 64);
            }
        }
        $this->logger->addDebug(__METHOD__, $logParams);

        if ($id === '') {
            return $this->rejectCallback($isAjax);
        }

        /** @var \Radarsofthouse\BillwerkPlusSubscription\Model\Session $session */
        $session = $this->sessionInterfaceFactory->create()->load($id, 'handle');
        $orderId = $session->getOrderId();
        $orderType = (string)$session->getOrderType();
        if (empty($orderId) || !in_array($orderType, ['subscription_order', 'mixed_order'], true)) {
            $this->logger->addError('Rejected accept callback with unknown payment session.');
            return $this->rejectCallback($isAjax);
        }

        // same lock as the webhook, so the subscription of a mixed order is created only once
        $lockName = $this->mixedSubscription->getLockName($orderId);
        if (!$this->lockManager->lock($lockName, 30)) {
            // another request is already processing this order
            $this->logger->addDebug('Accept callback is already being processed for the order.');
            return $this->successResult($isAjax);
        }

        try {
            try {
                $order = $this->orderRepository->get($orderId);
            } catch (NoSuchEntityException $exception) {
                return $this->rejectCallback($isAjax);
            }

            // the session row binds the handle to the order at place order time
            $sessionIncrementId = (string)$session->getOrderIncrementId();
            if ($sessionIncrementId !== '' && $sessionIncrementId !== (string)$order->getIncrementId()) {
                $this->logger->addError('Rejected accept callback: session does not match the order.');
                return $this->rejectCallback($isAjax);
            }

            $apiKey = $this->helper->getApiKey($order->getStoreId());

            if ($orderType === 'subscription_order') {
                $verified = $this->verifySubscriptionOrder($apiKey, $order, $subscriptionParam);
            } else {
                $verified = $this->verifyMixedOrder(
                    $apiKey,
                    $order,
                    $id,
                    $invoice,
                    $customerParam,
                    $paymentMethodParam
                );
            }
            if ($verified === null) {
                return $this->rejectCallback($isAjax);
            }
            // only values confirmed by the provider are used from here on
            $customerHandle = $verified['customer'];

            if ($orderType === 'subscription_order') {
                $this->mixedSubscription->saveCustomerSubscriber($order, $customerHandle);
                $subscriptionHandle = $verified['subscription'];
                $order->setBillwerkSubHandle($subscriptionHandle);
                $order->save();
                $this->mixedSubscription->saveCustomerSubscription($order, $customerHandle, $subscriptionHandle);
            } elseif ($verified['amount_error'] !== null) {
                // charged amount differs from the order total: the webhook holds the order for the
                // merchant, the paid customer still sees the success page instead of an empty cart
                $this->logger->addError('Accept callback: subscription not created, ' . $verified['amount_error']);
            } else {
                // mixed order: creates the subscription unless the webhook already did
                $subscriptionHandle = $this->mixedSubscription->createIfMissing(
                    $order,
                    $customerHandle,
                    $verified['payment_method']
                );
                if ($subscriptionHandle === null) {
                    return $this->rejectCallback($isAjax);
                }
            }
        } finally {
            $this->lockManager->unlock($lockName);
        }

        $this->checkoutSession->setLastOrderId($order->getId());
        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
        $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId());
        $this->checkoutSession->setLastQuoteId($order->getQuoteId());

        return $this->successResult($isAjax);
    }

    /**
     * Verify a subscription_order callback with the provider.
     *
     * @param string $apiKey
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $subscriptionHandle
     * @return array|null ['customer' => string, 'subscription' => string] or null when not verified
     */
    private function verifySubscriptionOrder($apiKey, $order, $subscriptionHandle)
    {
        if ($subscriptionHandle === '') {
            $this->logger->addError('Rejected accept callback: missing subscription handle.');
            return null;
        }

        $metadata = $this->subscriptionHelper->getMetadata($apiKey, $subscriptionHandle);
        if (!is_array($metadata)
            || !isset($metadata['magento']['orderId'])
            || (string)$metadata['magento']['orderId'] !== (string)$order->getId()
        ) {
            $this->logger->addError('Rejected accept callback: subscription does not belong to the order.');
            return null;
        }

        $subscription = $this->subscriptionHelper->get($apiKey, $subscriptionHandle);
        if (!is_array($subscription) || empty($subscription['customer'])) {
            $this->logger->addError('Rejected accept callback: unable to read subscription from the provider.');
            return null;
        }

        // Frisbii creates the subscription as pending when the checkout opens,
        // it is confirmed only when the customer has added a payment method (same check as Cancel)
        if (empty($subscription['payment_method_added'])) {
            $this->logger->addError('Rejected accept callback: no payment method added to the subscription.');
            return null;
        }

        return ['customer' => (string)$subscription['customer'], 'subscription' => $subscriptionHandle];
    }

    /**
     * Verify a mixed_order callback with the provider.
     *
     * @param string $apiKey
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $sessionHandle
     * @param string $invoice
     * @param string $customerHandle
     * @param string $paymentMethod
     * @return array|null ['customer' => string, 'payment_method' => string, 'amount_error' => string|null]
     *                    or null when not verified
     */
    private function verifyMixedOrder($apiKey, $order, $sessionHandle, $invoice, $customerHandle, $paymentMethod)
    {
        if ($invoice !== (string)$order->getIncrementId() || $customerHandle === '' || $paymentMethod === '') {
            $this->logger->addError('Rejected accept callback: invalid mixed order parameters.');
            return null;
        }

        try {
            $charge = $this->chargeHelper->get($apiKey, (string)$order->getIncrementId());
            $paymentMethodData = $this->paymentMethodHelper->get($apiKey, $paymentMethod);
        } catch (\Throwable $exception) {
            $this->logger->addError('Unable to verify accept callback with the provider.');
            return null;
        }

        $chargeState = is_array($charge) && isset($charge['state']) ? (string)$charge['state'] : '';
        if (!in_array($chargeState, ['authorized', 'settled'], true)) {
            $this->logger->addError('Rejected accept callback: charge state is ' . ($chargeState ?: 'unknown'));
            return null;
        }

        if (!is_array($paymentMethodData)
            || !isset($paymentMethodData['customer'])
            || (string)$paymentMethodData['customer'] !== $customerHandle
            || (isset($charge['customer']) && (string)$charge['customer'] !== $customerHandle)
            || (!empty($paymentMethodData['reference']) && (string)$paymentMethodData['reference'] !== $sessionHandle)
        ) {
            $this->logger->addError('Rejected accept callback: customer or payment method mismatch.');
            return null;
        }

        return [
            'customer' => (string)$paymentMethodData['customer'],
            'payment_method' => $paymentMethod,
            // the customer has paid, so the callback is accepted, but no subscription is created
            'amount_error' => $this->helper->getChargeAmountError($charge, $order),
        ];
    }

    /**
     * Success result (JSON for ajax, redirect otherwise).
     *
     * @param int $isAjax
     * @return \Magento\Framework\Controller\ResultInterface
     */
    private function successResult($isAjax)
    {
        if ($isAjax === 1) {
            return $this->resultJsonFactory->create()->setHeader(
                'Cache-Control',
                'no-store, no-cache, must-revalidate, max-age=0',
                true
            )->setData([
                'status' => 'success',
                'redirect_url' => $this->url->getUrl('checkout/onepage/success'),
            ]);
        }
        $this->logger->addDebug('Redirect to checkout/onepage/success');
        return $this->redirect('checkout/onepage/success');
    }

    /**
     * Reject a callback without revealing why.
     *
     * @param int $isAjax
     * @return \Magento\Framework\Controller\ResultInterface
     */
    private function rejectCallback($isAjax)
    {
        if ($isAjax !== 1) {
            return $this->redirect('checkout/cart');
        }

        return $this->resultJsonFactory->create()
            ->setHttpResponseCode(400)
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true)
            ->setData([
                'status' => 'error',
                'message' => 'Invalid payment session.',
            ]);
    }

    /**
     * Redirect
     *
     * @param string $path
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirect($path)
    {
        $resultPage = $this->resultRedirectFactory->create()->setPath($path);
        $resultPage->setHeader(
            'Cache-Control',
            'no-store, no-cache, must-revalidate, max-age=0',
            true
        );
        return $resultPage;
    }
}
