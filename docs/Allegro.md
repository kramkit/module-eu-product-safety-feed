# Direct Allegro safety updates

Use an authorized Allegro seller connection to compare or update safety fields on one existing offer. The workflow checks the account and base marketplace through `GET /me`, reads seller contacts by their approved IDs, and matches the offer ID, exact external SKU, offer language and base marketplace. It uses the published safety profile revision for the selected Magento store view. [Seller identity](https://developer.allegro.pl/documentation/#operation/meGET), [producer record](https://developer.allegro.pl/documentation/#operation/responsibleProducerGET), [responsible person record](https://developer.allegro.pl/documentation/#operation/responsiblePersonGET), [offer details](https://developer.allegro.pl/documentation/#operation/getProductOffer)

## Set up a sandbox connection

Use a seller user access token from the corresponding Allegro environment. The token needs to read the seller identity, offer and safety contact records. Applying a plan also requires the offer management scope `allegro:api:sale:offers:write`. Supply the token via the configured environment variable in the Magento CLI process. Keep OAuth credentials out of the mapping, command arguments and shared files. [Allegro OAuth and scopes](https://developer.allegro.pl/tutorials/uwierzytelnianie-i-autoryzacja-zlq9e75GdIR)

Add the connection under the `kramkit_safety_direct` key in `app/etc/env.php`. Replace these illustrative values with the exact seller and store details. Set `allow_writes` to `false` for a read-only connection.

```php
'kramkit_safety_direct' => [
    'workshop_pl' => [
        'enabled' => true,
        'allow_writes' => true,
        'channel' => 'allegro',
        'environment' => 'sandbox',
        'account' => '1001',
        'marketplace' => 'allegro-pl',
        'store' => 'polish',
        'locale' => 'pl_PL',
        'token_env' => 'KRAMKIT_ALLEGRO_SANDBOX_TOKEN',
    ],
],
```

Prepare one approval mapping for the offer. Confirm that the seller's producer and any responsible person records match the contact roles and details in the current published revision. Confirm that its warnings are suitable for this offer, then record the approval reference and pin that revision. Include the responsible person ID only if the published revision specifies that role.

```json
{
  "store": "polish",
  "locale": "pl_PL",
  "environment": "sandbox",
  "account": "1001",
  "marketplace": "allegro-pl",
  "sku": "FRAME-01",
  "offer_id": "100001",
  "profile_id": 2,
  "revision": 4,
  "approval_reference": "Catalog safety review 278",
  "text_only_reviewed": true,
  "responsible_producer_id": "11111111-2222-4333-a444-555555555555",
  "responsible_person_id": "22222222-3333-4444-a555-666666666666"
}
```

## Check, apply and verify

Run these commands from Magento's root with the mapping in a private local file. Replace `PLAN_ID` with the identifier returned by `plan`. If Allegro is still processing the command, repeat `observe` for that same plan.

```bash
allegro_target=(
  --channel=allegro --connection=workshop_pl --environment=sandbox
  --account=1001 --marketplace=allegro-pl --store=polish --locale=pl_PL
  --sku=FRAME-01 --offer-id=100001 --mapping=/tmp/allegro-offer.json
)
bin/magento kramkit:safety:direct check "${allegro_target[@]}"
bin/magento kramkit:safety:direct plan "${allegro_target[@]}"
bin/magento kramkit:safety:direct apply "${allegro_target[@]}" --plan=PLAN_ID --confirm
bin/magento kramkit:safety:direct observe "${allegro_target[@]}" --plan=PLAN_ID
```

`check` and `plan` read Allegro. `apply` checks the approved publication and the remote plan again before sending the command. `observe` checks the command summary and independently reads the offer to verify the resulting safety values and catalog product. Allegro's `201` acknowledges command registration. Wait for the verified readback before considering the update complete. [Offer modification command](https://developer.allegro.pl/documentation/#operation/modificationCommandUsingPUT), [command summary](https://developer.allegro.pl/documentation/#operation/batchOfferModificationCommandStatusUsingGET)

## Eligible offers and safety fields

- The offer must be active or inactive and contain exactly one catalog product identified by UUID. Direct updates cover its base marketplace in the exact `pl_PL`, `cs_CZ`, `sk_SK` or `hu_HU` locale. Offers configured for an additional marketplace need a separate review of safety language coverage. [Allegro safety text requirements](https://developer.allegro.pl/news/gpsr-umozliwiamy-dodanie-informacji-o-bezpieczenstwie-produktu-w-postaci-opisu-tekstowego-5L0rGGoZwH0)
- Direct updates use the approved producer ID, an approved responsible person ID when applicable, and reviewed plain-text warnings. Existing safety attachments, document-backed publications, an existing responsible person whose removal would be required, unknown safety data and offers claiming a GPSR exemption require manual review. A reviewed text value can replace a legacy `NO_SAFETY_INFORMATION` declaration. [Supported safety information types](https://developer.allegro.pl/news/gpsr-zmiany-w-obsludze-informacji-o-bezpieczenstwie-produktu-eKm1AyqwvUj), [GPSR exemption changes](https://developer.allegro.pl/news/gpsr-zmiany-w-obsludze-flagi-marketedbeforegpsrobligation-D7R59P9kdUR)
- The publisher sends only the changed `responsibleProducer`, `responsiblePerson` and `safetyInformation` fields through the isolated modification command. That command targets the one approved offer and Allegro applies these fields to its first product. A product-offer PATCH replaces the `productSet` array and may refresh unrelated catalog content. [GPSR fields in offer modification commands](https://developer.allegro.pl/tutorials/jak-zarzadzac-ofertami-7GzB2L37ase), [catalog refresh behavior](https://developer.allegro.pl/news/zarzadzanie-ofertami-usprawniliismy-aktualizacje-informacji-o-gpsr-6MO84lwMmTe)
- The API does not provide a documented conditional write for this command. Coordinate concurrent offer edits during the apply and observe window. If the command was accepted but the result is unclear, observe the same command before planning another write. [Offer modification command contract](https://developer.allegro.pl/documentation/#operation/modificationCommandUsingPUT)
