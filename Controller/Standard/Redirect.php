<?php
/**
 * Copyright © radarsofthouse.dk All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Radarsofthouse\BillwerkPlusSubscription\Controller\Standard;

use GuzzleHttp\Exception\GuzzleException;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session\SuccessValidator;
use Magento\Checkout\Model\Type\Onepage;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Data;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Logger;
use Radarsofthouse\BillwerkPlusSubscription\Helper\Payment;
use Radarsofthouse\BillwerkPlusSubscription\Model\ResourceModel\Session\CollectionFactory as SessionCollectionFactory;

class Redirect extends Action
{

    /**
     * @var PageFactory
     */
    protected $resultPageFactory;

    /**
     * @var RedirectFactory
     */
    protected $resultRedirectFactory;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var Payment
     */
    protected $paymentHelper;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var Data
     */
    protected $helper;

    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var OrderManagementInterface
     */
    protected $orderManagement;

    /**
     * @var SessionCollectionFactory
     */
    protected $sessionCollectionFactory;

    /**
     * A reload or the back button within this time reuses the payment session (seconds)
     */
    private const SESSION_REUSE_SECONDS = 1800;

    /**
     * @param Context $context
     * @param PageFactory $resultPageFactory
     * @param RedirectFactory $resultRedirectFactory
     * @param ScopeConfigInterface $scopeConfig
     * @param Data $helper
     * @param Payment $paymentHelper
     * @param Logger $logger
     * @param ProductRepositoryInterface $productRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderManagementInterface $orderManagement
     * @param SessionCollectionFactory $sessionCollectionFactory
     */
    public function __construct(
        Context                                     $context,
        PageFactory                                 $resultPageFactory,
        RedirectFactory                             $resultRedirectFactory,
        ScopeConfigInterface                        $scopeConfig,
        Data                                        $helper,
        Payment                                     $paymentHelper,
        Logger                                      $logger,
        ProductRepositoryInterface                  $productRepository,
        OrderRepositoryInterface                    $orderRepository,
        OrderManagementInterface $orderManagement,
        SessionCollectionFactory $sessionCollectionFactory
    ) {
        parent::__construct($context);
        $this->resultPageFactory = $resultPageFactory;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->helper = $helper;
        $this->paymentHelper = $paymentHelper;
        $this->messageManager = $context->getMessageManager();
        $this->logger = $logger;
        $this->scopeConfig = $scopeConfig;
        $this->productRepository = $productRepository;
        $this->orderManagement = $orderManagement;
        $this->sessionCollectionFactory = $sessionCollectionFactory;
    }

    /**
     * Execute
     *
     * @return \Magento\Framework\Controller\Result\Redirect|ResultInterface|Page
     * @throws GuzzleException
     */
    public function execute()
    {
        $resultPage = $this->resultPageFactory->create();
        try {
            $this->logger->addDebug(__METHOD__, []);
            if (!$this->_objectManager->get(SuccessValidator::class)->isValid()) {
                return $this->redirect();
            }

            $checkoutOnePageSession = $this->_objectManager->get(Onepage::class)->getCheckout();
            $orderId = $checkoutOnePageSession->getLastOrderId();
            $order = $this->_objectManager->create(Order::class)->load($orderId);

            if (!$order->getId()) {
                return $this->redirect();
            }

            // a paid or cancelled order must not get a new payment session
            if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)) {
                $this->logger->addDebug('Order #' . $order->getIncrementId() . ' is not waiting for payment.');
                return $this->redirect();
            }

            $isMixedOrder = $this->helper->isMixedOrder($order);
            $paymentTransactionId = $this->getRecentSessionHandle(
                $order,
                $isMixedOrder ? 'mixed_order' : 'subscription_order'
            );

            if ($isMixedOrder) {
                $paymentTransactionId = $paymentTransactionId ?? $this->paymentHelper->createCheckoutSession($order);
                if (empty($order->getBillwerkOrderType())) {
                    $order->setBillwerkOrderType('Mixed');
                }
                $this->logger->addDebug('DISPLAY_WINDOW_CHECKOUT');
                $template = 'Radarsofthouse_BillwerkPlusSubscription::standard/window/checkout.phtml';
            } else {
                $paymentTransactionId = $paymentTransactionId
                    ?? $this->paymentHelper->createSubscriptionSession($order);
                if (empty($order->getBillwerkOrderType())) {
                    $order->setBillwerkOrderType('Subscription');
                }
                $this->logger->addDebug('DISPLAY_WINDOW_SUBSCRIPTION');
                $template = 'Radarsofthouse_BillwerkPlusSubscription::standard/window/subscription.phtml';
            }
            $order->save();

            $this->logger->addDebug('$paymentTransactionId : ' . $paymentTransactionId);

            $pageTitleConfig = $this->helper->getConfig('title', $order->getStoreId());
            $resultPage->getConfig()->getTitle()->set($pageTitleConfig);

            $resultPage->getLayout()
                ->getBlock('billwerkplussubscription_standard_redirect')
                ->setTemplate($template)
                ->setLogoUrl($this->getLogoUrl())
                ->setPaymentTransactionId($paymentTransactionId);

        } catch (\Exception $e) {
            $this->logger->addError(__METHOD__ . " Exception : " . $e->getMessage());
            $this->messageManager->addExceptionMessage($e, __('Something went wrong, please try again later'));
            return $this->redirect();
        }
        $resultPage->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        return $resultPage;
    }

    /**
     * Payment session created for the order in the last minutes, so a reload does not create a new one
     *
     * @param Order $order
     * @param string $orderType
     * @return string|null session handle
     */
    private function getRecentSessionHandle($order, $orderType)
    {
        $session = $this->sessionCollectionFactory->create()
            ->addFieldToFilter('order_id', (int)$order->getId())
            ->addFieldToFilter('order_type', $orderType)
            // created is saved with date(), Magento runs PHP in UTC
            ->addFieldToFilter('created', ['gteq' => date('Y-m-d H:i:s', time() - self::SESSION_REUSE_SECONDS)])
            ->setOrder('session_id', 'DESC')
            ->setPageSize(1)
            ->getFirstItem();

        $handle = (string)$session->getHandle();
        if ($handle === '') {
            return null;
        }
        $this->logger->addDebug('Reuse payment session for order #' . $order->getIncrementId());

        return $handle;
    }

    /**
     * Redirect
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirect()
    {
        $resultPage = $this->resultRedirectFactory->create()->setPath('checkout/cart');
        $resultPage->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        return $resultPage;
    }

    /**
     * Get logo URL
     *
     * @return string|null
     */
    protected function getLogoUrl()
    {
        $folderName = \Magento\Config\Model\Config\Backend\Image\Logo::UPLOAD_DIR;
        $storeLogoPath = $this->scopeConfig->getValue(
            'design/header/logo_src',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
        $path = $folderName . '/' . $storeLogoPath;
        if ($storeLogoPath !== null) {
            return $path;
        }
        return null;
    }
}
