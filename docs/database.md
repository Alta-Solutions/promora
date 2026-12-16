# Database Notes

The schema is bootstrapped in `app/install/install.php`. Some services also run
schema guards for backwards compatibility.

## Tenant Rule

Most tables are tenant-scoped by `store_hash`. New queries should include
`store_hash` unless the table is global or the query is intentionally cross-store.

## Core Tables

### `bigcommerce_stores`

Stores BigCommerce credentials and app settings.

Key fields:

- `store_hash`
- `access_token`
- `context`
- `user_id`
- `user_email`
- `enable_omnibus`
- `currency`
- `settings`
- `updated_at`

`settings.promotion_price_target` is `variants` (default) or `parent` and is scoped
to the store. Parent mode needs a refreshed catalog cache before activation.

### `products_cache`

Local product and variant cache used by filtering, previews, sync, and Omnibus.

Key fields:

- `store_hash`
- `type`: `product` or `variant`
- `product_id`
- `variant_id`
- `price`
- `sale_price`
- `price_inherited`: nullable for old cache rows, 1 when a variant inherits the
  parent base price, 0 when it defines its own base price. A catalog refresh fills
  this field; unknown rows are ineligible for parent price writes.
- `variant_roster_verified`: blocks parent promotion selection while a reported
  missing variant awaits complete catalog verification.
- `cost_price`
- `tax_class_id`
- `tax_rate`
- `custom_fields`
- `images`
- `cached_at`

Use `variant_id IS NULL` for parent product rows. Use `variant_id <=> ?` in MySQL
when matching nullable variant IDs.

### `product_custom_field_index`

Search/filter index derived from cached custom fields. Keep it synchronized when
changing cache writes.

### `promotions`

Promotion definitions.

Key fields:

- `store_hash`
- `name`
- `custom_field_value`
- `discount_percent`
- `start_date`
- `end_date`
- `priority`
- `filters`
- `status`
- `color`
- `description`
- `category_assignment_enabled`
- `promotion_category_id`

The promotion category uses a pre-existing store category. Both values are
optional for existing promotions and default to disabled.

### `promotion_category_claims` and `promotion_category_assignments`

Claims record the active promotion/product/category relationship. Assignments
record whether the product was already in the category and the write state for
retry. Both tables are keyed by `store_hash` and product ID. Category membership
is product-level even when a variant owns the promotion price.

The `filters` JSON column stores `include_groups` as a list of groups with an
`operator` (`all` or `any`) and a list of `rules` with `type` and `value` keys.
The `exclude`, `_block_below_cost_price`, and `_manual_unblocked_items` keys
remain at the top level. An empty `include_groups` list matches the catalog
subject to exclusions.

The shared parser reads flat and grouped JSON. A form save converts each valid
legacy record in place without a schema migration. Reads and sync leave the
stored JSON as it is. An unrecognized legacy key raises a validation error
and the original record is preserved. Grouped archive text displays
parenthesized group operators. Existing archives retain their saved JSON and text.

### `promotion_products`

One row owns a store, product and variant. Migration 202611230004 maps a parent
to variant key zero in a generated column and enforces uniqueness on that key.
The price snapshot includes the last applied price and the previous sale price.
The prior_price_known flag distinguishes a verified empty sale price from a missing legacy snapshot.

Lifecycle fields:

- `first_applied_at`: first application time for the current owning promotion.
- `omnibus_reference_at`: locked Omnibus lifecycle reference for the current
  owning promotion. It is preserved across retries and audited corrections, and
  reset when another promotion takes ownership.

### `promotion_product_exclusions`

Store-scoped exclusion list used after an application correction. It prevents
the same promotion filters from re-selecting a product or variant that was
voided because it was incorrectly included.

Key fields:

- `store_hash`
- `promotion_id`
- `product_id`
- `variant_id`
- `correction_id`
- `reason`
- `created_at`

The unique key is scoped to `store_hash`, `promotion_id`, `product_id`, and
`variant_id`.

### `promotion_revisions`

Audit log for controlled edits that preserve an active promotion lifecycle.
Current rows use `change_type = active_discount_correction`.

Key fields:

- `store_hash`
- `promotion_id`
- `reason`
- `actor_source`
- `actor_user_id`
- `actor_email`
- `actor_is_owner`
- `old_discount_percent`
- `new_discount_percent`
- `old_terms`
- `new_terms`
- `created_at`

### `promotion_application_corrections`

Audit table for SKU-level void corrections where a product or variant was
incorrectly included in an active promotion.

Key fields:

- `store_hash`
- `promotion_id`
- `product_id`
- `variant_id`
- `sku_snapshot`
- `operation`
- `status`
- `reason`
- `visibility_confirmed`
- `actor_source`
- `actor_user_id`
- `actor_email`
- `before_state`
- `after_state`
- `ignored_history_row_ids`
- `replacement_promotion_id`
- `error_message`
- `created_at`
- `applied_at`

A pending correction and its recovery job are created together. The recorded
remote result, ownership change and exclusion commit together. History adjustments,
the Omnibus job and the final applied status share a second transaction. Recovery
can resume either stage. An operator decision to keep a manual price can close a
pending correction that has yet to commit its remote result.

### `promotion_archives`

Immutable header snapshot for promotions that have finished or are manually
deleted after being active. It is tenant-scoped and keyed by `store_hash` plus
`promotion_id`.

Key fields:

- `store_hash`
- `promotion_id`
- `name`
- `discount_percent`
- `start_date`
- `end_date`
- `filters`
- `filters_text`
- `archived_at`
- `cleanup_completed_at`
- `product_count`
- `backfill_status`

### `promotion_product_history`

Searchable interval history for products and variants that were successfully
covered by a promotion. Unlike `promotion_products`, rows are not deleted during
cleanup; they are closed with `removed_at` and `removal_reason`.

Key fields:

- `store_hash`
- `promotion_id`
- `archive_id`
- `product_id`
- `variant_id`
- `product_name`
- `sku`
- `original_price`
- `promo_price`
- `discount_percent`
- `applied_at`
- `last_seen_at`
- `removed_at`
- `removal_reason`

### `sync_jobs`

Queue table consumed by `bin/worker.php`.

Common `job_type` values:

- `webhook_event`
- `sync_promotion`
- `single_sync`
- `cleanup`
- `cleanup_single`
- `omnibus_sync`
- `omnibus_sync_products`

`payload` is nullable JSON text used by targeted jobs. For `webhook_event`, it
may contain a legacy `webhook_event_id` value and a batched `webhook_event_ids`
list. For `omnibus_sync_products`, it contains normalized parent product IDs and
source metadata, for example:

```json
{"product_ids":[10625,11839],"source":"sync_promotion","promotion_id":113,"source_job_id":9775}
```

Scheduler-created targeted Omnibus jobs use `source = scheduler_incremental`
and may include `day_start`, `cache_dirty_count`, `history_dirty_count`,
`ignored_history_dirty_count`, and `total_dirty_count`.

### `sync_log`

Operational log for sync and worker results.

### `product_price_history`

Omnibus price history.

Key fields:

- `store_hash`
- `product_id`
- `variant_id`
- `price`
- `currency`
- `recorded_at`
- `ignored_at`
- `ignored_reason`
- `ignored_by_correction_id`

The lookup index includes `store_hash`, `product_id`, `variant_id`, `currency`,
and `recorded_at`.
Parent promotion price observations also record `parent_promotion_id` and
`parent_promotion_started_at`. `promotion_inherited_variants` records the
variants verified for a parent promotion lifecycle.

Omnibus queries must filter out ignored rows with `ignored_at IS NULL`.
Application corrections mark rows ignored instead of deleting them so the
original accidental sale price remains audit-visible.

### `webhooks`, `webhook_events`, `webhook_suppressions`

Webhook registration, received event audit, and short-lived suppression markers
used to avoid loops after app-originated BigCommerce writes.

`webhooks` also tracks monitor state for BigCommerce-side deactivation:

- `last_checked_at`
- `last_reactivated_at`
- `reactivation_attempts`
- `last_error`

## Migration Caution

This project does not use a full migration framework. Schema changes are usually
implemented in `app/install/install.php` and sometimes guarded in services. If
adding columns or indexes, keep old installations in mind and add compatibility
checks where needed.
