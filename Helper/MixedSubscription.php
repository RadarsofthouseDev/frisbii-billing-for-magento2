<?php
/**
 * Copyright © radarsofthouse.dk All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Radarsofthouse\BillwerkPlusSubscription\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Radarsofthouse\BillwerkPlusSubscription\Api\CustomerSubscriberRepositoryInterface;
use Radarsofthouse\BillwerkPlusSubscription\Api\CustomerSubscriptionRepositoryInterface;
use Radarsofthouse\BillwerkPlusSubscription\Api\Data\CustomerSubscriberInterfaceFactory;
use Radarsofthouse\BillwerkPlusSubscription\Api\Data\CustomerSubscriptionInterfaceFactory;
use Throwable;

/**
 * Creates the provider subscription of a mixed order exactly once,
 * from whichever of the accept page or the webhook arrives first.
 */
class MixedSubscription extends AbstractHelper
{
    /**
     * @var Data
     */
    protected $helper;

    /**
     * @var Payment
     */
    protected $paymentHelper;

    /**
     * @var Subscription
     */
    protected $subscriptionHelper;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var LockManagerInterface
     */
    protected $lockManager;

    /**
     * @var ResourceConnection
     */
    protected $resource;

    /**
     * @var CustomerSubscriberInterfaceFactory
     */
    protected $customerSubscriberFactory;

    /**
     * @var CustomerSubscriberRepositoryInterface
     */
    protected $customerSubscriberRepository;

    /**
     * @var CustomerSubscriptionInterfaceFactory
     */
    protected $customerSubscriptionFactory;

    /**
     * @var CustomerSubscriptionRepositoryInterface
     */
    protected $customerSubscriptionRepository;

    /**
     * @param Context $context
     * @param Data $helper
     * @param Payment $paymentHelper
     * @param Subscription $subscriptionHelper
     * @param Logger $logger
     * @param LockManagerInterface $lockManager
     * @param ResourceConnection $resource
     * @param CustomerSubscriberInterfaceFactory $customerSubscriberFactory
     * @param CustomerSubscriberRepositoryInterface $customerSubscriberRepository
     * @param CustomerSubscriptionInterfaceFactory $customerSubscriptionFactory
     * @param CustomerSubscriptionRepositoryInterface $customerSubscriptionRepository
     */
    public function __construct(
        Context $context,
        Data $helper,
        Payment $paymentHelper,
        Subscription $subscriptionHelper,
        Logger $logger,
        LockManagerInterface $lockManager,
        ResourceConnection $resource,
        CustomerSubscriberInterfaceFactory $customerSubscriberFactory,
        CustomerSubscriberRepositoryInterface $customerSubscriberRepository,
        CustomerSubscriptionInterfaceFactory $customerSubscriptionFactory,
        CustomerSubscriptionRepositoryInterface $customerSubscriptionRepository
    ) {
        parent::__construct($context);
        $this->helper = $helper;
        $this->paymentHelper = $paymentHelper;
        $this->subscriptionHelper = $subscriptionHelper;
        $this->logger = $logger;
        $this->lockManager = $lockManager;
        $this->resource = $resource;
        $this->customerSubscriberFactory = $customerSubscriberFactory;
        $this->customerSubscriberRepository = $customerSubscriberRepository;
        $this->customerSubscriptionFactory = $customerSubscriptionFactory;
        $this->customerSubscriptionRepository = $customerSubscriptionRepository;
    }

    /**
     * Lock name shared by the accept page and the webhook for one order.
     *
     * @param int|string $orderId
     * @return string
     */
    public function getLockName($orderId)
    {
        return 'billwerkplus_order_' . (int)$orderId;
    }

    /**
     * Webhook path: create the subscription from the charge read from the API.
     *
     * When it cannot be created, the order is put on hold with a comment so the
     * merchant does not ship it.
     *
     * @param Order $order
     * @param array|bool $chargeRes charge read from the API
     * @param string $event webhook event type, shown in the order history
     * @return bool true when the order has a subscription
     */
    public function ensureFromCharge($order, $chargeRes, $event)
    {
        $customerHandle = is_array($chargeRes) ? (string)($chargeRes['customer'] ?? '') : '';
        $paymentMethod = is_array($chargeRes) ? (string)($chargeRes['recurring_payment_method'] ?? '') : '';

        $lockName = $this->getLockName($order->getId());
        if (!$this->lockManager->lock($lockName, 30)) {
            $this->logger->addError('Unable to lock order #' . $order->getIncrementId() . ' to create subscription.');
            return false;
        }
        try {
            $handle = $this->createIfMissing($order, $customerHandle, $paymentMethod, $event . ' webhook');
        } finally {
            $this->lockManager->unlock($lockName);
        }

        return $handle !== null;
    }

    /**
     * Create the subscription when the order has none yet.
     *
     * The caller must hold the lock from getLockName().
     *
     * @param Order|\Magento\Sales\Api\Data\OrderInterface $order
     * @param string $customerHandle
     * @param string $paymentMethod
     * @param string $source where the subscription is created from, shown in the order history
     * @return string|null subscription handle, null when it could not be created
     */
    public function createIfMissing($order, $customerHandle, $paymentMethod, $source = 'accept page')
    {
        // read the handle from the database: the other path may have created it meanwhile
        $connection = $this->resource->getConnection();
        $existing = (string)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('sales_order'), 'billwerk_sub_handle')
                ->where('entity_id = ?', (int)$order->getId())
        );
        if ($existing !== '') {
            $order->setBillwerkSubHandle($existing);
            return $existing;
        }

        if ($customerHandle === '' || $paymentMethod === '') {
            $this->logger->addError('No customer or payment method to create the subscription of order #'
                . $order->getIncrementId());
            return null;
        }

        try {
            $handle = $this->createSubscription($order, $customerHandle, $paymentMethod);
        } catch (Throwable $e) {
            $this->logger->addError('Create subscription exception: ' . $e->getMessage());
            $handle = null;
        }
        if ($handle === null) {
            return null;
        }

        $this->saveCustomerSubscriber($order, $customerHandle);
        $this->saveCustomerSubscription($order, $customerHandle, $handle);
        $order->setBillwerkSubHandle($handle);
        $order->addStatusHistoryComment(__('Frisbii: subscription %1 created from the %2.', $handle, $source));
        // the order may have been put on hold by the webhook before the accept page created it
        if ($order->getState() === Order::STATE_HOLDED && $order->canUnhold()) {
            $order->unhold();
            $order->addStatusHistoryComment(__('Frisbii: order released from hold.'));
        }
        $order->save();

        return $handle;
    }

    /**
     * Put the order on hold for review, by default because its subscription is missing.
     *
     * @param Order $order
     * @param \Magento\Framework\Phrase|string|null $comment
     * @return void
     */
    public function holdOrder($order, $comment = null)
    {
        if ($order->canHold()) {
            $order->hold();
        }
        $order->addStatusHistoryComment(
            $comment
            ?? __('Frisbii: the subscription for this mixed order could not be created. Do not ship before it exists.')
        );
        $order->save();
    }

    /**
     * Save the customer handle of the Magento customer.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $customerHandle
     * @return void
     */
    public function saveCustomerSubscriber($order, $customerHandle)
    {
        try {
            $customerSubscriber = $this->customerSubscriberRepository->get($order->getCustomerId());
        } catch (NoSuchEntityException $exception) {
            $customerSubscriber = $this->customerSubscriberFactory->create();
            $customerSubscriber->setCustomerId((int)$order->getCustomerId());
        }
        $customerSubscriber->setCustomerHandle($customerHandle);
        $customerSubscriber->setSubscriptionActive(1);
        try {
            $this->customerSubscriberRepository->save($customerSubscriber);
        } catch (Throwable $e) {
            $this->logger->addDebug($e->getMessage());
        }
    }

    /**
     * Save the local subscription row when it does not exist yet.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $customerHandle
     * @param string $subscriptionHandle
     * @return void
     */
    public function saveCustomerSubscription($order, $customerHandle, $subscriptionHandle)
    {
        $customerSubscription = $this->customerSubscriptionFactory->create();
        $customerSubscription->load($subscriptionHandle, 'subscription_handle');
        if ($customerSubscription->getEntityId()) {
            return;
        }
        $customerSubscription->setCustomerHandle($customerHandle);
        $customerSubscription->setCustomerId($order->getCustomerId());
        $customerSubscription->setSubscriptionHandle($subscriptionHandle);
        $customerSubscription->setOrderId($order->getId());
        $customerSubscription->setStatus('active');
        try {
            $this->customerSubscriptionRepository->save($customerSubscription);
        } catch (Throwable $e) {
            $this->logger->addDebug($e->getMessage());
        }
    }

    /**
     * Create the provider subscription of a mixed order.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     * @param string $customerHandle
     * @param string $paymentMethod
     * @return string|null subscription handle
     */
    private function createSubscription($order, $customerHandle, $paymentMethod)
    {
        ['plan' => $plan, 'qty' => $qty, 'addOns' => $addOns] =
            $this->paymentHelper->getSubscriptionPlanWithAddons($order);
        ['couponCode' => $couponCode, 'discountHandles' => $discountHandles] =
            $this->paymentHelper->getCouponAndDiscounts($order, $plan, $customerHandle);
        $subscription = [
            'customer' => $customerHandle,
            'plan' => $plan,
            'quantity' => (int)$qty,
            'source' => $paymentMethod,
            'signup_method' => 'source',
            'generate_handle' => true,
            'metadata' => [
                'magento' => [
                    'module' => 'subscription',
                    'orderId' => $order->getId(),
                    'orderType' => 'Mixed',
                    'orderIncrementId' => $order->getIncrementId(),
                    'customerId' => $order->getCustomerId(),
                ]
            ]
        ];
        if ($this->helper->getConfig('api_key_type', $order->getStoreId()) == '0') {
            $subscription['test'] = true;
        }
        if ($addOns) {
            $subscription['add_ons'] = $addOns;
        }
        if (!empty($couponCode)) {
            $subscription['coupon_codes'] = [$couponCode];
        }
        if (!empty($discountHandles)) {
            foreach ($discountHandles as $discountHandle) {
                $subscription['subscription_discounts'][] = [
                    'handle' => "{$order->getIncrementId()}_$discountHandle",
                    'discount' => $discountHandle,
                ];
            }
        }
        $this->logger->addDebug(__METHOD__, $subscription);
        $apiKey = $this->helper->getApiKey($order->getStoreId());
        $created = $this->subscriptionHelper->create($apiKey, $subscription);
        if (!is_array($created) || empty($created['handle'])) {
            $this->logger->addError('Unable to create the subscription for the mixed order.');
            return null;
        }

        return (string)$created['handle'];
    }
}
