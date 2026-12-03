<?php

declare(strict_types=1);

namespace ChannelEngine\Magento2\Setup\Patch\Schema;

use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\SchemaPatchInterface;
use Magento\Quote\Setup\QuoteSetupFactory;
use Magento\Sales\Setup\SalesSetupFactory;

/**
 * Adds the columns storing the marketplace VAT data sent by ChannelEngine to the quote, order and their items.
 */
class AddTaxColumns implements SchemaPatchInterface
{
    private const DECIMAL = ['type' => Table::TYPE_DECIMAL, 'visible' => false, 'required' => false];

    private const FLAG = ['type' => Table::TYPE_SMALLINT, 'unsigned' => true, 'visible' => false, 'required' => false];

    private const DOCUMENT_COLUMNS = [
        'ce_shipping_tax_rate' => self::DECIMAL + ['label' => 'CE Shipping Tax Rate'],
        'ce_shipping_tax_amount' => self::DECIMAL + ['label' => 'CE Shipping Tax Amount'],
        'ce_price_includes_tax' => self::FLAG + ['label' => 'CE Price Includes Tax'],
        'ce_shipping_price_includes_tax' => self::FLAG + ['label' => 'CE Shipping Price Includes Tax'],
        'ce_is_business_order' => self::FLAG + ['label' => 'CE Is Business Order'],
    ];

    private const ITEM_COLUMNS = [
        'ce_tax_rate' => self::DECIMAL + ['label' => 'CE Tax Rate'],
        'ce_tax_amount' => self::DECIMAL + ['label' => 'CE Tax Amount'],
    ];

    /**
     * @var ModuleDataSetupInterface
     */
    private $setup;

    /**
     * @var SalesSetupFactory
     */
    private $salesSetupFactory;

    /**
     * @var QuoteSetupFactory
     */
    private $quoteSetupFactory;

    /**
     * @param ModuleDataSetupInterface $setup
     * @param SalesSetupFactory $salesSetupFactory
     * @param QuoteSetupFactory $quoteSetupFactory
     */
    public function __construct(
        ModuleDataSetupInterface $setup,
        SalesSetupFactory $salesSetupFactory,
        QuoteSetupFactory $quoteSetupFactory
    ) {
        $this->setup = $setup;
        $this->salesSetupFactory = $salesSetupFactory;
        $this->quoteSetupFactory = $quoteSetupFactory;
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $this->setup->startSetup();

        $salesSetup = $this->salesSetupFactory->create(['resourceName' => 'sales_setup', 'setup' => $this->setup]);
        $quoteSetup = $this->quoteSetupFactory->create(['setup' => $this->setup]);

        foreach (self::DOCUMENT_COLUMNS as $column => $config) {
            $quoteSetup->addAttribute('quote', $column, $config);
            $salesSetup->addAttribute('order', $column, $config);
        }

        foreach (self::ITEM_COLUMNS as $column => $config) {
            $quoteSetup->addAttribute('quote_item', $column, $config);
            $salesSetup->addAttribute('order_item', $column, $config);
        }

        $this->setup->endSetup();

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [ChannelEngine::class];
    }
}
