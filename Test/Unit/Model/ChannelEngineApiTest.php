<?php

declare(strict_types=1);

namespace ChannelEngine\Magento2\Test\Unit\Model;

use ChannelEngine\Magento2\Model\ChannelEngineApi;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\TestCase;

class ChannelEngineApiTest extends TestCase
{
    private const NEW_QUOTE_COLUMNS = [
        'ce_shipping_tax_rate',
        'ce_shipping_tax_amount',
        'ce_price_includes_tax',
        'ce_shipping_price_includes_tax',
        'ce_is_business_order',
    ];

    /** @var Quote|\PHPUnit\Framework\MockObject\MockObject */
    private $quote;

    /** @var Item[] */
    private $items;

    /** @var ChannelEngineApi */
    private $api;

    /** @var OrderRepositoryInterface|\PHPUnit\Framework\MockObject\MockObject */
    private $orderRepo;

    protected function setUp(): void
    {
        $this->items = [456 => $this->createItem(456), 457 => $this->createItem(457), 458 => $this->createItem(458)];

        $this->quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllItems', 'save'])
            ->getMock();
        $this->quote->method('getAllItems')->willReturn(array_values($this->items));

        $mask = $this->getMockBuilder(QuoteIdMask::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->getMock();
        $mask->setData('quote_id', 1);
        $mask->method('load')->willReturnSelf();

        $maskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $maskFactory->method('create')->willReturn($mask);

        $quoteRepo = $this->createMock(CartRepositoryInterface::class);
        $quoteRepo->method('get')->with(1)->willReturn($this->quote);

        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback('json_encode');

        $this->orderRepo = $this->createMock(OrderRepositoryInterface::class);

        $this->api = new ChannelEngineApi(
            $this->orderRepo,
            $quoteRepo,
            $maskFactory,
            $serializer
        );
    }

    public function testFullPayloadIsStored(): void
    {
        $this->quote->expects($this->once())->method('save');

        $this->assertTrue($this->api->setQuotePrices('masked', $this->fullPayload()));

        $this->assertSame(123, $this->quote->getData('ce_id'));
        $this->assertSame('4.84', $this->quote->getExtShippingInfo());
        $this->assertSame(21.0, $this->quote->getData('ce_shipping_tax_rate'));
        $this->assertSame(0.84, $this->quote->getData('ce_shipping_tax_amount'));
        $this->assertSame(1, $this->quote->getData('ce_price_includes_tax'));
        $this->assertSame(0, $this->quote->getData('ce_shipping_price_includes_tax'));
        $this->assertSame(0, $this->quote->getData('ce_is_business_order'));

        $this->assertSame(12.10, $this->items[456]->getCustomPrice());
        $this->assertSame(21.0, $this->items[456]->getData('ce_tax_rate'));
        $this->assertSame(4.20, $this->items[456]->getData('ce_tax_amount'));
    }

    public function testZeroRateIsStoredAsZero(): void
    {
        $this->api->setQuotePrices('masked', $this->fullPayload());

        $this->assertSame(0.0, $this->items[457]->getData('ce_tax_rate'));
        $this->assertSame(0.0, $this->items[457]->getData('ce_tax_amount'));
    }

    public function testItemWithoutTaxFieldsIsLeftUntouched(): void
    {
        $this->api->setQuotePrices('masked', $this->fullPayload());

        $this->assertSame(8.00, $this->items[458]->getCustomPrice());
        $this->assertFalse($this->items[458]->hasData('ce_tax_rate'));
        $this->assertFalse($this->items[458]->hasData('ce_tax_amount'));
    }

    public function testLegacyPayloadStoresNoTaxData(): void
    {
        $this->api->setQuotePrices('masked', [
            'ce_id' => 123,
            'ce_channel_order_no' => 'AMZ-1',
            'ce_channel_name' => 'Amazon',
            'shipping_price' => 4.84,
            'items' => ['456' => ['price' => 12.10]],
        ]);

        foreach (self::NEW_QUOTE_COLUMNS as $column) {
            $this->assertFalse($this->quote->hasData($column), $column);
        }
        $this->assertSame(12.10, $this->items[456]->getCustomPrice());
        $this->assertFalse($this->items[456]->hasData('ce_tax_rate'));
    }

    /**
     * @dataProvider invalidPayloadProvider
     */
    public function testInvalidValuesAreRejected(callable $mutate): void
    {
        $payload = $this->fullPayload();
        $mutate($payload);

        $this->quote->expects($this->never())->method('save');
        $this->expectException(InputException::class);

        $this->api->setQuotePrices('masked', $payload);
    }

    public function invalidPayloadProvider(): array
    {
        return [
            'non-numeric item rate' => [function (&$p) { $p['items']['456']['tax_rate'] = 'abc'; }],
            'negative item amount' => [function (&$p) { $p['items']['456']['tax_amount'] = -1; }],
            'item rate above 100' => [function (&$p) { $p['items']['456']['tax_rate'] = 100.01; }],
            'negative shipping amount' => [function (&$p) { $p['shipping_tax_amount'] = -0.01; }],
            'shipping rate above 100' => [function (&$p) { $p['shipping_tax_rate'] = 101; }],
            'non-boolean shipping flag' => [function (&$p) { $p['shipping_price_includes_tax'] = 'maybe'; }],
            'boolean as amount' => [function (&$p) { $p['shipping_tax_amount'] = true; }],
        ];
    }

    public function testOrderPayloadIsStoredKeyedByOrderItemId(): void
    {
        $orderItems = [901 => $this->createOrderItem(901), 902 => $this->createOrderItem(902), 903 => $this->createOrderItem(903)];
        $order = $this->createOrder($orderItems);
        $order->expects($this->once())->method('save');

        $this->assertTrue($this->api->setOrderAttributes(100, $this->fullOrderPayload()));

        $this->assertSame(123, $order->getData('ce_id'));
        $this->assertSame(21.0, $order->getData('ce_shipping_tax_rate'));
        $this->assertSame(0.84, $order->getData('ce_shipping_tax_amount'));
        $this->assertSame(1, $order->getData('ce_price_includes_tax'));
        $this->assertSame(0, $order->getData('ce_shipping_price_includes_tax'));
        $this->assertSame(1, $order->getData('ce_is_business_order'));

        $this->assertSame(11, $orderItems[901]->getData('ce_id'));
        $this->assertSame(21.0, $orderItems[901]->getData('ce_tax_rate'));
        $this->assertSame(4.20, $orderItems[901]->getData('ce_tax_amount'));
        $this->assertSame(0.0, $orderItems[902]->getData('ce_tax_rate'));
        $this->assertSame(0.0, $orderItems[902]->getData('ce_tax_amount'));
        $this->assertSame(13, $orderItems[903]->getData('ce_id'));
        $this->assertFalse($orderItems[903]->hasData('ce_tax_rate'));
        $this->assertFalse($orderItems[903]->hasData('ce_tax_amount'));
    }

    public function testLegacyOrderPayloadStoresNoTaxData(): void
    {
        $orderItems = [901 => $this->createOrderItem(901)];
        $order = $this->createOrder($orderItems);

        $this->api->setOrderAttributes(100, [
            'ce_id' => 123,
            'ce_channel_order_no' => 'AMZ-1',
            'ce_channel_name' => 'Amazon',
            'items' => ['901' => ['ce_id' => 11]],
        ]);

        foreach (self::NEW_QUOTE_COLUMNS as $column) {
            $this->assertFalse($order->hasData($column), $column);
        }
        $this->assertSame(11, $orderItems[901]->getData('ce_id'));
        $this->assertFalse($orderItems[901]->hasData('ce_tax_rate'));
    }

    public function testInvalidOrderValuesAreRejected(): void
    {
        $order = $this->createOrder([901 => $this->createOrderItem(901)]);
        $payload = $this->fullOrderPayload();
        $payload['items']['901']['tax_rate'] = 101;

        $order->expects($this->never())->method('save');
        $this->expectException(InputException::class);

        $this->api->setOrderAttributes(100, $payload);
    }

    private function fullOrderPayload(): array
    {
        return [
            'ce_id' => 123,
            'ce_channel_order_no' => 'AMZ-1',
            'ce_channel_name' => 'Amazon',
            'items' => [
                '901' => ['ce_id' => 11, 'tax_rate' => 21, 'tax_amount' => 4.20],
                '902' => ['ce_id' => 12, 'tax_rate' => 0, 'tax_amount' => 0],
                '903' => ['ce_id' => 13],
            ],
            'shipping_tax_rate' => 21,
            'shipping_tax_amount' => 0.84,
            'price_includes_tax' => true,
            'shipping_price_includes_tax' => false,
            'is_business_order' => true,
        ];
    }

    /**
     * @param OrderItem[] $items
     * @return Order|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createOrder(array $items): Order
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllItems', 'save'])
            ->getMock();
        $order->method('getAllItems')->willReturn(array_values($items));
        $this->orderRepo->method('get')->with(100)->willReturn($order);

        return $order;
    }

    private function createOrderItem(int $id): OrderItem
    {
        $item = $this->getMockBuilder(OrderItem::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $item->method('getId')->willReturn($id);

        return $item;
    }

    private function fullPayload(): array
    {
        return [
            'ce_id' => 123,
            'ce_channel_order_no' => 'AMZ-1',
            'ce_channel_name' => 'Amazon',
            'shipping_price' => 4.84,
            'items' => [
                '456' => ['price' => 12.10, 'tax_rate' => 21, 'tax_amount' => 4.20],
                '457' => ['price' => 5.00, 'tax_rate' => 0, 'tax_amount' => 0],
                '458' => ['price' => 8.00],
            ],
            'shipping_tax_rate' => 21,
            'shipping_tax_amount' => 0.84,
            'price_includes_tax' => true,
            'shipping_price_includes_tax' => false,
            'is_business_order' => false,
        ];
    }

    private function createItem(int $id): Item
    {
        $item = $this->getMockBuilder(Item::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $item->method('getId')->willReturn($id);

        return $item;
    }
}
