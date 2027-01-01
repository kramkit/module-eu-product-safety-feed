# KramKit EU Product Safety Feed Adapter

> [Guide](https://kramkit.com/extensions/eu-product-safety/#KramKit_EuProductSafetyFeed) · [Installation](https://github.com/kramkit/module-eu-product-safety-feed/blob/v1.3.0/README.md#install-and-upgrade) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/)

**1.3.0**

Check existing marketplace offers against a reviewed Magento safety publication. Choose [Allegro](docs/Allegro.md) for a direct comparison and an optional safety-only correction or [eBay Inventory](docs/Ebay.md) for direct verification and a suggested regulatory fragment. The offline Allegro tools remain available without seller credentials.

## Install and upgrade

Install Magento and create its default website before enabling Product Feed. Version 1.3.0 requires a stable release of EU Product Safety ^1.3 and Product Feed ^2.6. Install the parent and Product Feed before enabling the adapter. Use the installation guide for the audited dependency lock and security updates supported by your Magento installation. Back up code, configuration and database together before upgrading. Replace the module files and run setup to create the dispatch journal. Keep the journal when moving an installation and settle outstanding seller commands before any database rollback. Restoring a database cannot undo an accepted marketplace change.

From the Magento root, install the exact tagged package through Composer after the parent is available. For an archive installation, extract the adapter under `app/code/KramKit/EuProductSafetyFeed`. Use one installation method.

```sh
composer require kramkit/module-eu-product-safety-feed:1.3.0
```

Run the Magento installation checks from the Magento root.

```sh
php bin/magento module:enable KramKit_EuProductSafetyFeed
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento kramkit:safety:feed --help
php bin/magento kramkit:safety:direct --help
```

## Qualified offline workflow

The offline Allegro workflow was verified on an isolated Magento Open Source 2.4.8-p5 installation with Adobe security updates, `magento/magento-jwt-framework` 2.0.3, PHP 8.4.29, MariaDB 11.8.10 and OpenSearch 3.10.1 over verified TLS. The exact runtime was exercised before promotion with EU Product Safety 1.3 and Product Feed 2.6.0.

A synthetic product in the `pl_PL` store view used the saved, reviewed publication at profile 1, revision 3. Preview emitted the exact synthetic producer ID and approved warning. The matching saved offer returned exit 0 with no differences. The changed saved warning returned exit 1 and identified only `safety_information`. The fixture used synthetic saved responses without credentials or marketplace traffic.

## Direct seller checks

Direct Allegro and eBay account operations require independent validation with the intended authorized account and environment. The offline qualification covers saved-response comparison and does not establish acceptance for remote seller changes.

Set up a named connection and an approved mapping for one offer following the [Allegro guide](docs/Allegro.md) or [eBay guide](docs/Ebay.md). Use a seller user token issued for the selected environment. The adapter reads the current token from the configured environment variable at execution time. Manage OAuth consent and refresh in your credential service. Store mapping files outside public and media directories. Never put access tokens in files or CLI flags.

Every operation uses the same connection name, channel, seller, store, locale, environment, marketplace, SKU, offer ID and local mapping. A direct mapping includes the exact string `offer_id`. The existing offline mappings do not need that addition. Restrict shell access to authorized operators. Only configure `allow_writes` for the intended Allegro connection.

| Operation | Behavior |
| --- | --- |
| `check` | Read the seller and offer. Report differences by field name. Use `--show-fields` to display supported proposed public values, including contact details where applicable. |
| `plan` | Recheck the offer. Eligible Allegro differences reserve a plan for 15 minutes. An identical request reuses it. eBay suggestions never reserve a write. |
| `apply --plan=UUID --confirm` | Revalidate the same mapping, publication, contact records and remote state. Submit the single reviewed Allegro command at most once. |
| `observe --plan=UUID` | Check the authenticated command summary. After one reported success, verify the seller offer independently. |
| `status --plan=UUID` | Read the local state without contacting the seller. |
| `cancel --plan=UUID` | Release an unsent plan locally. Cancellation cannot withdraw a dispatched command. |

Plans are bound to the original mapping, including the approval reference and field order. Retain the original file for observation. The journal stores command IDs, state, time and fingerprints. It omits raw tokens, approval notes, contact records and response bodies. The unique active key prevents two stores or workers from dispatching competing plans on the same seller offer. Pending commands have no automatic retry. Keep the journal with the installation and monitor its size.

**Direct command exit codes**

- `0` indicates a match, a saved plan, a verified update or a cancelled plan. Check the JSON status before treating an offer as verified.
- `1` indicates field differences.
- `2` requires operator review. Resolve blocked or rejected requests. If a completed command reports `review_required`, check the current offer and revision before preparing another correction.
- `3` indicates a reserved handoff or pending marketplace processing. Run `observe` with the same ID.

A lost response can leave the command `uncertain` or `dispatching`. Observe the same ID and check the seller's command history. Avoid submitting a replacement during an unresolved handoff. If the marketplace cannot confirm the command, retain the reservation for investigation. A final `verified` status records the checks at that time. Run a fresh check to detect later drift. The journal does not schedule periodic work.

## Prepare an offline Allegro mapping

Choose the seller's actual base marketplace and the Magento store in that locale. Supported pairs are `allegro-pl` with `pl_PL`, `allegro-cz` with `cs_CZ`, `allegro-sk` with `sk_SK`, and `allegro-hu` with `hu_HU`. Use the exact SKU that the Product Feed listing sends as `external.id`.

In the target seller account and environment, confirm the producer and any responsible person records against the currently published safety profile. Record the merchant approval reference and confirm that the published plain text is suitable for the offer. Save one JSON mapping object per SKU. The account and seller contact IDs in the example are illustrative.

```json
{
  "store": "polish",
  "locale": "pl_PL",
  "environment": "sandbox",
  "account": "1001",
  "marketplace": "allegro-pl",
  "sku": "FRAME-01",
  "profile_id": 2,
  "revision": 4,
  "approval_reference": "Merchant safety review 42",
  "text_only_reviewed": true,
  "responsible_producer_id": "11111111-2222-4333-a444-555555555555",
  "responsible_person_id": "22222222-3333-4444-a555-666666666666"
}
```

Include `responsible_person_id` when the published revision names an EU responsible person. Omit it otherwise. The adapter checks the live revision and current catalog coverage before preparing the mapping. Resolve any catalog, coverage or translation issues. A newer draft can coexist with the pinned publication. When the published revision changes, review the seller mappings again and update the pin.

## Preview and compare

```sh
php bin/magento kramkit:safety:feed preview \
  --store=polish --locale=pl_PL --environment=sandbox \
  --account=1001 --marketplace=allegro-pl --sku=FRAME-01 \
  --mapping=/tmp/safety-mapping.json
```

Review the `listing` object in the output with the operator who manages the Product Feed listing. It contains `responsible_producer_id`, `responsible_person_id` when applicable, and `safety_information` when the published product has warnings. These keys match the Allegro listing configuration. Use the existing Product Feed approval workflow for any seller-side action.

For a comparison, acquire a separate read of the seller identity and offer from an authorized test-account workflow. Wrap the response data in a local file with `environment`, `seller` and `offer`. Use the seller identity's original `id` and `baseMarketplace.id`, and the offer's original `id`, `external.id`, `language`, `publication.marketplaces.base.id` and single `productSet` item. Preserve the original contents and types. The adapter compares the item's `responsibleProducer`, `responsiblePerson` and `safetyInformation` with the pinned preview. It accepts the producer ID in Allegro's offer response and the existing explicit `type: ID` representation. Keep credentials out of both files.

```sh
php bin/magento kramkit:safety:feed compare \
  --store=polish --locale=pl_PL --environment=sandbox \
  --account=1001 --marketplace=allegro-pl --sku=FRAME-01 \
  --mapping=/tmp/safety-mapping.json --offer-id=100001 \
  --readback=/tmp/allegro-readback.json
```

| Exit | Meaning |
| --- | --- |
| 0 | Preview produced or observed safety fields matched. |
| 1 | The destination matched and the listed safety fields differed. |
| 2 | Input, identity or revision could not be verified. |

The comparison evaluates the supplied files and Magento's current data. The offline command writes no seller listing or Product Feed configuration. Its scope is Allegro's plain-text safety information and seller contact references. Attachments, legacy `NO_SAFETY_INFORMATION` declarations, and producer references by name cannot satisfy the plain-text and exact-ID comparison. Review the [Allegro safety information update](https://developer.allegro.pl/news/gpsr-zmiany-w-obsludze-informacji-o-bezpieczenstwie-produktu-eKm1AyqwvUj) when planning seller-side changes.

## Check saved offers in a batch

From the same authorized seller account and environment, save the successful response bodies for the identity, contact list pages and individual product offers. Record the expected offer ID and SKU independently from the merchant's listings. The operator verifies that all captures came from that seller and environment. The API offer and contact pages do not carry the account or environment metadata needed to establish that provenance offline.

- Use the original seller ID and base marketplace from [`GET /me`](https://developer.allegro.pl/documentation/#operation/meGET).
- Save at least one page from [`GET /sale/responsible-producers`](https://developer.allegro.pl/documentation/#operation/responsibleProducersGET). Save pages from [`GET /sale/responsible-persons`](https://developer.allegro.pl/documentation/#operation/responsiblePersonsGET) when any mapping requires a responsible person. Include the applicable contact IDs in their original role. A page preserves the API's list key, `count`, and `totalCount`. You can save only the relevant pages. A missing ID means the supplied evidence cannot verify the mapping.
- Use a separate response from [`GET /sale/product-offers/{offerId}`](https://developer.allegro.pl/documentation/#operation/getProductOffer) for each listing. The offer must have a single product, the expected external SKU and the exact base marketplace and language.

Create a UTF-8 JSON Lines file with one seller header, followed by one compact object per offer. The header has `environment`, `seller`, `responsible_producers`, and optionally `responsible_persons`. Contact pages are arrays of response objects. Each row has `sku`, `offer_id` (a string), `mapping` (the approved mapping object), and `offer` (the response object).

The commands below assemble captures for the illustrative `FRAME-01` mapping above. The files `producers.json` and `persons.json` each contain one or more saved response objects. For another offer, repeat the append command with its own ID, SKU and files. Work in a private directory and keep OAuth credentials and unrelated personal details out of the captures.

```sh
jq -cn --slurpfile seller me.json --slurpfile producers producers.json \
  --slurpfile persons persons.json \
  '{environment:"sandbox",seller:$seller[0],responsible_producers:$producers,responsible_persons:$persons}' \
  > allegro-batch.jsonl

jq -cn --arg sku FRAME-01 --arg offer_id 100001 \
  --slurpfile mapping safety-mapping.json --slurpfile offer offer-100001.json \
  '{sku:$sku,offer_id:$offer_id,mapping:$mapping[0],offer:$offer[0]}' \
  >> allegro-batch.jsonl

php bin/magento kramkit:safety:feed compare-batch \
  --store=polish --locale=pl_PL --environment=sandbox \
  --account=1001 --marketplace=allegro-pl --readback=allegro-batch.jsonl
```

Standard output contains one JSON object per processed row and a final `summary` object with status and counts. Each row identifies its input line and reports the differing field names or the error. Invalid rows and repeated offer IDs are blocked while later rows still run. An invalid header or a file limit error stops the batch and identifies the line in the summary. Limits are 1,000 offer rows, 5 MiB per line and 64 MiB per file. Keep each JSON object on one line and omit blank lines. Catalog and publication checks share a window of up to 50 offers or 512 KiB of input. Larger individual records run in their own window. Results retain source line order.

| Exit | Meaning |
| --- | --- |
| 0 | Every offer matched the approved Magento safety fields. |
| 1 | At least one offer differed and all offers could be compared. |
| 2 | An offer was blocked or the batch could not be completed. |

A match confirms consistency with the captured data and pinned Magento publication. Seller-side acceptance depends on the actual destination and publication workflow.

## Verify in a disposable Magento installation

1. Publish one eligible product in a Magento store view that uses a supported locale. Capture the product's exact SKU, profile ID and live revision.
2. Preview a matching mapping and confirm the output contains only the expected listing keys. Try another store or account and expect a blocked result.
3. Compare with a distinct captured test offer. Verify an exact match and then a separate copy with a modified safety description. The second comparison should report `safety_information`.
4. Publish a new revision in the same store. Verify that the old pinned mapping now blocks.
5. Assemble a batch with a matched offer, another offer that differs, and a row with a missing seller contact ID. Check the row diagnostics and exit status. Retain the unmodified captures separately if needed for the merchant's review.

Run included unit checks from a Magento root with test dependencies installed. For a source checkout next to the main safety module, set `MODULE` to the adapter directory.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$MODULE/Test/bootstrap.php" "$MODULE/Test/Unit"
```

[Change history](CHANGELOG.md) · [License](LICENSE)
