<?php

declare(strict_types=1);

namespace ChannelEngine\Magento2\Model;

use ChannelEngine\Magento2\NoAttributesException;
use Magento\Framework\Exception\InputException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Framework\Serialize\SerializerInterface;
use ChannelEngine\Magento2\Api\ChannelEngineApiInterface;

class ChannelEngineApi implements ChannelEngineApiInterface
{
    private const ITEM_TAX_FIELDS = [
        'tax_rate' => ['ce_tax_rate', 'rate'],
        'tax_amount' => ['ce_tax_amount', 'amount'],
    ];

    private const DOCUMENT_TAX_FIELDS = [
        'shipping_tax_rate' => ['ce_shipping_tax_rate', 'rate'],
        'shipping_tax_amount' => ['ce_shipping_tax_amount', 'amount'],
        'price_includes_tax' => ['ce_price_includes_tax', 'bool'],
        'shipping_price_includes_tax' => ['ce_shipping_price_includes_tax', 'bool'],
        'is_business_order' => ['ce_is_business_order', 'bool'],
    ];

    private $orderRepo;
    private $quoteRepo;

    /**
     * @var SerializerInterface
     */
    private $_serializer;
    /**
     * @var QuoteIdMaskFactory $quoteIdMaskFactory
     */
    private $quoteIdMaskFactory;

    /**
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepo
     * @param \Magento\Quote\Api\CartRepositoryInterface $quoteRepo
     * @param QuoteIdMaskFactory $quoteIdMaskFactory
     */
    public function __construct(
        OrderRepositoryInterface $orderRepo,
        CartRepositoryInterface $quoteRepo,
        QuoteIdMaskFactory $quoteIdMaskFactory,
        SerializerInterface $serializer
    ) {
        $this->orderRepo = $orderRepo;
        $this->quoteRepo = $quoteRepo;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->_serializer = $serializer;
    }

    /**
     * Updates the specified quote with the specified CE prices because the magento API does not support posting custom prices
     *
     * @api
     * @param string $cartId
     * @param mixed $prices
     * @return mixed $result
     */
    public function setQuotePrices($cartId, $prices = null)
    {
        $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, 'masked_id');
        $quote = $this->quoteRepo->get($quoteIdMask->getQuoteId());

        if(isset($prices['ce_id']))
        {
            $quote->setData('ce_id', $prices['ce_id']);
            $quote->setData('ce_channel_order_no', $prices['ce_channel_order_no']);
            $quote->setData('ce_channel_name', $prices['ce_channel_name']);
        }

        $cartItems = $quote->getAllItems();
        foreach($cartItems as $item) {
            if(isset($prices['items'][$item->getId()])) {
                $attrs = $prices['items'][$item->getId()];

                $price = $attrs['price'];

                $item->setCustomPrice($price);
                $item->setOriginalCustomPrice($price);

                $this->applyTaxData($item, $attrs, self::ITEM_TAX_FIELDS);
            }
        }

        $shippingPrice = $prices['shipping_price'];

        $quote->setExtShippingInfo($this->_serializer->serialize($shippingPrice));

        $this->applyTaxData($quote, $prices, self::DOCUMENT_TAX_FIELDS);

        $quote->save();

        return true;
    }

    /**
     * Updates the specified order with the specified CE attributes.
     *
     * @api
     * @param int $orderId
     * @param mixed $attributes
     * @return boolean
     */
    public function setOrderAttributes($orderId, $attributes = null)
    {
        if ($attributes === null) {
            throw new NoAttributesException();
        }

        $order = $this->orderRepo->get($orderId);

        $order->setData('ce_id', $attributes['ce_id']);
        $order->setData('ce_channel_order_no', $attributes['ce_channel_order_no']);
        $order->setData('ce_channel_name', $attributes['ce_channel_name']);
        $orderItems = $order->getAllItems();

        foreach($orderItems as $item) {
            if(isset($attributes['items'][$item->getId()])) {
                $attrs = $attributes['items'][$item->getId()];
                $item->setData('ce_id', $attrs['ce_id']);
                $this->applyTaxData($item, $attrs, self::ITEM_TAX_FIELDS);
            }
        }

        $this->applyTaxData($order, $attributes, self::DOCUMENT_TAX_FIELDS);

        $order->save();

        return true;
    }

    /**
     * Copies the optional CE tax fields to the target. Absent or null fields are left untouched.
     *
     * @param \Magento\Framework\DataObject $target
     * @param mixed $data
     * @param array $fields Payload key => [column, type]
     * @throws InputException
     */
    private function applyTaxData($target, $data, array $fields)
    {
        if (!is_array($data)) {
            return;
        }

        foreach ($fields as $key => [$column, $type]) {
            if (!array_key_exists($key, $data) || $data[$key] === null) {
                continue;
            }

            $target->setData($column, $this->normalizeTaxValue($key, $data[$key], $type));
        }
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param string $type
     * @return float|int
     * @throws InputException
     */
    private function normalizeTaxValue($key, $value, $type)
    {
        if ($type === 'bool') {
            $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool === null) {
                throw new InputException(__('"%1" must be a boolean.', $key));
            }

            return (int) $bool;
        }

        $number = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($number === false || $number < 0 || ($type === 'rate' && $number > 100)) {
            throw new InputException(__('"%1" must be a valid non-negative number.', $key));
        }

        return $number;
    }
}
