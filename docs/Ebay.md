# eBay Inventory API read-back

Use `kramkit:safety:direct check` to compare an active eBay Inventory listing with the approved, currently published Magento safety revision. Each check uses one store view, locale, seller, marketplace, SKU, offer ID and listing ID. An approved listing ID prevents a republished offer with the same offer ID from passing an earlier listing's check.

The adapter reads the authenticated `userId` from the Identity API and validates the offer ID, SKU, marketplace, published offer status, active listing status and listing ID from the Inventory API. It also reads the SKU's stored Inventory locale and checks it against the selected marketplace and Magento store view. eBay's `getOffer` response has no independent listing language field. The check verifies the stored Inventory locale and compares the approved listing fields. Shopper-side display and translations require separate review. [Identity API getUser](https://www.developer.ebay.com/develop/api/sell/identity_api/user/getUser) · [Inventory API OpenAPI contract](https://developer.ebay.com/api-docs/master/sell/inventory/openapi/3/sell_inventory_v1_oas3.json) · [eBay marketplace locales and REST headers](https://developer.ebay.com/develop/guides/sell/using-ebay-restful-apis)

## Sandbox connection

Configure an enabled connection in the `kramkit_safety_direct` section of Magento's `app/etc/env.php`. Give the process a seller-authorized eBay User access token through the environment variable named by `token_env`. The token needs the `https://api.ebay.com/oauth/api_scope/commerce.identity.readonly` and `https://api.ebay.com/oauth/api_scope/sell.inventory.readonly` scopes. Use the value of `userId` as `account`. Keep credentials in the configured environment. [eBay Identity authorization](https://www.developer.ebay.com/develop/api/sell/identity_api/user/getUser) · [Inventory API security scopes](https://developer.ebay.com/api-docs/master/sell/inventory/openapi/3/sell_inventory_v1_oas3.json)

The Sandbox connection calls `apiz.sandbox.ebay.com` for Identity and `api.sandbox.ebay.com` for Inventory. The corresponding production hosts are `apiz.ebay.com` and `api.ebay.com`. Start with an existing, active, Inventory-managed Sandbox offer whose marketplace and language are available to your Sandbox user. The Inventory API recognizes listings managed in its own inventory model. [eBay REST API environments](https://developer.ebay.com/develop/guides/sell/using-ebay-restful-apis) · [eBay Inventory item coverage](https://developer.ebay.com/support/knowledge-base/5210)

Example Sandbox connection for an existing Irish offer.

```php
'kramkit_safety_direct' => [
    'workshop_ie' => [
        'enabled' => true,
        'channel' => 'ebay',
        'environment' => 'sandbox',
        'account' => 'seller-synthetic-01',
        'marketplace' => 'EBAY_IE',
        'store' => 'irish',
        'locale' => 'en_IE',
        'token_env' => 'KRAMKIT_EBAY_SANDBOX_TOKEN',
    ],
],
```

## Approved listing mapping

Pin the safety profile and revision, the eBay offer ID and the corresponding eBay listing ID. Transcribe each approved public postal address into eBay's address fields. Include the exact `published_address` from Magento alongside the structured address so the mapping is bound to the approved source text. The adapter uses company name, country and email directly from the published Magento contact. Supply `ebay_responsible_address` when the Magento revision includes an EU responsible person. Supply `addressLine2` and `stateOrProvince` only as needed.

When the listing uses standardized statements or pictograms, review the eBay codes and their meanings in the marketplace language before approving `ebay_product_safety`. Pin the exact Magento `published_warnings` and `published_pictogram` values in this section. The optional `component` can carry the exact published warning when it fits within eBay's limit and the listing also has an approved statement or pictogram code. Free-form warnings without a reviewed eBay equivalent remain unresolved. [eBay safety statement and pictogram guidance](https://developer.ebay.com/api-docs/sell/static/metadata/feature-productsafety.html) · [Inventory API ProductSafety limits](https://developer.ebay.com/api-docs/master/sell/inventory/openapi/3/sell_inventory_v1_oas3.json)

Example approved mapping with an Irish manufacturer, no published responsible person and a standardized warning.

```json
{
  "store": "irish",
  "locale": "en_IE",
  "environment": "sandbox",
  "account": "seller-synthetic-01",
  "marketplace": "EBAY_IE",
  "sku": "SAFETY-FIXTURE",
  "offer_id": "123456789",
  "ebay_listing_id": "234567890",
  "profile_id": 2,
  "revision": 4,
  "approval_reference": "merchant-review-482",
  "ebay_manufacturer_address": {
    "published_address": "12 Example Road\nDublin D01 X000",
    "addressLine1": "12 Example Road",
    "city": "Dublin",
    "postalCode": "D01 X000"
  },
  "ebay_product_safety": {
    "published_warnings": "Not suitable for children under 3 years old.",
    "published_pictogram": "",
    "statements": ["EBPSS101"]
  }
}
```

```bash
bin/magento kramkit:safety:direct check --channel=ebay --connection=workshop_ie \
  --store=irish --locale=en_IE --environment=sandbox --account=seller-synthetic-01 \
  --marketplace=EBAY_IE --sku=SAFETY-FIXTURE --offer-id=123456789 \
  --mapping=/secure/marketplace/ebay-review.json
```

The default report gives field paths for missing, different or unverifiable values. If the published revision or the eBay offer has regulatory documents, the report flags their association for separate verification. A document ID alone cannot establish that the stored contents match the published Magento document. [eBay Inventory document handling](https://developer.ebay.com/api-docs/sell/static/inventory/managing-document-media.html)

Add `--show-fields` to `check` or `plan` to display the approved eBay regulatory fragment for manual review. The fragment can be partial when some fields require separate verification. Apply approved corrections in the listing's managing integration and rerun `check`. The eBay path is read-only because `updateOffer` replaces the entire offer, including commercial fields. eBay's Listing API directs Inventory-managed listings back to the Inventory API. [eBay updateOffer](https://edp.ebay.com/develop/api/sell/inventory_api/offer/updateOffer) · [eBay Listing API scope](https://developer.ebay.com/develop/api/sell/listing)
