# magento2
ChannelEngine extension for Magento 2

## Order export API

ChannelEngine creates marketplace orders in your Magento store through the standard guest-cart REST flow, plus two endpoints provided by this module. These endpoints are only called by ChannelEngine, using the token of the ChannelEngine integration that is created when the module is installed. You do not need to call them yourself.

### `POST /rest/V1/guest-carts/{cartId}/channelengine`

ChannelEngine calls this endpoint once per order, while the order is being created through a guest cart: after the items were added to the cart and before the cart is converted to an order. The module sets the marketplace prices on the quote and stores the marketplace VAT data (if present).

```json
{
  "prices": {
    "ce_id": 123,
    "ce_channel_order_no": "AMZ-1",
    "ce_channel_name": "Amazon",
    "shipping_price": 4.84,
    "items": {
      "456": { "price": 12.10, "tax_rate": 21, "tax_amount": 4.20 },
      "457": { "price": 5.00, "tax_rate": 0, "tax_amount": 0 },
      "458": { "price": 8.00 }
    },
    "shipping_tax_rate": 21,
    "shipping_tax_amount": 0.84,
    "price_includes_tax": true,
    "shipping_price_includes_tax": true,
    "is_business_order": false
  }
}
```

`items` is keyed by the Magento quote item ID. The response is `true` on success.

| Field | Level | Type | Description |
|---|---|---|---|
| `ce_id`, `ce_channel_order_no`, `ce_channel_name` | prices | int / string | ChannelEngine order identifiers. |
| `shipping_price` | prices | number | Shipping price, used by the ChannelEngine carrier. |
| `price` | item | number | Unit price, set as the custom price of the quote item. |
| `tax_rate` | item | number, 0-100 | VAT percentage determined on the marketplace (`21`, not `0.21`). |
| `tax_amount` | item | number >= 0 | Total tax for the whole quantity of the quote item. |
| `shipping_tax_rate` | prices | number, 0-100 | Shipping VAT percentage. |
| `shipping_tax_amount` | prices | number >= 0 | Total shipping tax. |
| `price_includes_tax` | prices | boolean | `true` if the item `price` values include VAT. |
| `shipping_price_includes_tax` | prices | boolean | `true` if `shipping_price` includes VAT. |
| `is_business_order` | prices | boolean | `true` for business (B2B) orders. |

All tax fields are optional and additive. What to expect:

- `tax_rate` / `tax_amount` and `shipping_tax_rate` / `shipping_tax_amount` arrive as pairs, or not at all.
- A missing field means ChannelEngine has no tax data for that item or for shipping. The module then stores nothing for it, and Magento calculates tax as it normally does. ChannelEngine never sends `null`.
- A rate of `0` is real data (0% VAT) and is stored as `0`.
- The three booleans (`price_includes_tax`, `shipping_price_includes_tax`, `is_business_order`) are only present when the tax export is enabled in ChannelEngine. When absent, the behavior is unchanged.
- The two price flags are independent: `price_includes_tax` applies to the item prices, `shipping_price_includes_tax` to the shipping price.
- Invalid values (non-numeric, negative, a rate above 100, a non-boolean flag) are rejected with HTTP 400 and the quote is not modified.
- Older module versions ignore the new keys, so the order is still placed.
- Items with the same SKU are merged by Magento into one quote item, which can only hold a single rate. `tax_amount` is the total tax for the whole quantity of that quote item.

**What the module does with the VAT data:** it stores the values in these columns:

| Table | Columns | Filled by |
|---|---|---|
| `quote` | `ce_shipping_tax_rate`, `ce_shipping_tax_amount`, `ce_price_includes_tax`, `ce_shipping_price_includes_tax`, `ce_is_business_order` | `POST /rest/V1/guest-carts/{cartId}/channelengine` |
| `quote_item` | `ce_tax_rate`, `ce_tax_amount` | `POST /rest/V1/guest-carts/{cartId}/channelengine` |
| `sales_order` | `ce_shipping_tax_rate`, `ce_shipping_tax_amount`, `ce_price_includes_tax`, `ce_shipping_price_includes_tax`, `ce_is_business_order` | `POST /rest/V1/orders/{orderId}/channelengine` |
| `sales_order_item` | `ce_tax_rate`, `ce_tax_amount` | `POST /rest/V1/orders/{orderId}/channelengine` |

The module does not copy the values from the quote to the order. The order columns are filled by the order endpoint below.

The values do not change how Magento calculates tax; that is still done by the Magento tax module. The columns are created by the `AddTaxColumns` schema patch during `setup:upgrade`.

### `POST /rest/V1/orders/{orderId}/channelengine`

ChannelEngine calls this endpoint once per order, after the order was placed and invoiced. The module stores the ChannelEngine identifiers and the marketplace VAT data (if present) on the order and its items.

```json
{
  "attributes": {
    "ce_id": 123,
    "ce_channel_order_no": "AMZ-1",
    "ce_channel_name": "Amazon",
    "items": {
      "901": { "ce_id": 11, "tax_rate": 21, "tax_amount": 4.20 },
      "902": { "ce_id": 12, "tax_rate": 0, "tax_amount": 0 },
      "903": { "ce_id": 13 }
    },
    "shipping_tax_rate": 21,
    "shipping_tax_amount": 0.84,
    "price_includes_tax": true,
    "shipping_price_includes_tax": true,
    "is_business_order": false
  }
}
```

`items` is keyed by the Magento **order** item ID. `ce_id` on an item is the ChannelEngine order line ID. The response is `true` on success.

The tax fields have the same meaning and rules as on the guest cart endpoint. ChannelEngine sends the same values that the guest cart endpoint already accepted for that order. Invalid values are rejected with HTTP 400 and the order is not modified.
