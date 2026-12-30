# Change history

## 1.3.0 · 2026-12-30

- Promoted the reviewed 1.3.0 runtime with EU Product Safety ^1.3 and Product Feed ^2.6. No runtime code or Composer dependency constraints changed in the promotion.
- Verified the published `pl_PL` synthetic profile and the offline Allegro preview, matching saved offer, and changed-warning response on a patched Magento Open Source 2.4.8-p5 fixture. Marketplace account reads and writes require separate qualification.

## 1.3.0-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
- Added direct seller checks for existing Allegro and eBay Inventory offers, with field-level diagnostics and an optional display of suggested corrections.
- Added scoped Allegro safety updates with a 15-minute plan, a committed single-use command reservation and independent verification after asynchronous processing.
- Added a dispatch journal and bounded catalog reads for offline Allegro comparisons. Existing offline commands retain their input and result formats.
- Requires KramKit EU Product Safety 1.3 in the 1.x series. Install the main module and Product Feed before enabling the adapter.

## 1.2.0 · 2026-12-29

- Added streaming batch comparison of saved Allegro offer responses against approved Magento safety revisions, with per-offer diagnostics and exit status for automation.
- Added validation of captured seller contact list pages and exact producer and responsible person ID membership.
- Added support for the producer ID object returned by the Allegro offer response while preserving compatibility with the explicit ID representation.

## 1.0.0

- Added offline Allegro safety previews for one exact store, locale, seller account, marketplace and SKU.
- Bound seller contact IDs to a merchant-approved, currently published safety profile revision.
- Added a separate comparison with operator-supplied seller and offer read-back data.
