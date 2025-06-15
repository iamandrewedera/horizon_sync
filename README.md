# Horizon Sync

Two-way integration between **Horizon ERP** and WooCommerce over Horizon's REST API. Products and stock are **pulled** from Horizon into WooCommerce; completed orders are **pushed** back to Horizon.

> Main file: `horizon-sync.php` · Text domain: `horizon-sync` · Singleton via `Horizon_Sync_Main::instance()`

## What's included

| Service | Direction | Trigger |
|---|---|---|
| **Product sync** | Horizon → WC | Daily midnight + manual |
| **Stock sync** | Horizon → WC | Hourly + manual |
| **Order sync** | WC → Horizon | On checkout (`woocommerce_thankyou`) + manual per-order |

Product and stock syncs page through the API in Action Scheduler batches, tracking progress in options so the admin can show a live progress bar and cancel a run. Orders are pushed individually as async actions.

## Requirements

- **WooCommerce**
- **Action Scheduler** (`ActionScheduler` class) — batching + scheduled runs

Both are checked on load; if either is missing an admin notice lists them and the plugin does not initialise.

## Configuration

Credentials are entered under **Horizon Sync → Credentials** and stored in the option `horizon_sync_credentials` (`username`, `password`). They authenticate every API call via HTTP Basic auth. The REST base path (`/REST_H34773620/`) is set in `Horizon_Sync_API`.

## API client

`Horizon_Sync_API` wraps `wp_remote_request` with:
- HTTP Basic auth header from the saved credentials
- JSON request/response (`Accept: application/json`; body JSON-encoded unless a different content type is passed — order sync sends XML)
- Up to **5 retries** with exponential backoff (5s, 10s, 20s, …), 60s timeout
- 2xx responses are `json_decode`d to an array; anything else returns a `WP_Error`

## Product sync (Horizon → WooCommerce)

- **Source**: parent products only — `N.PRIORITY eq 99 and ISNULL(N.PK_PARENT)` from `TNdmNomSar`
- **Pagination**: keyset by primary key — `orderby N.PK_NOM ASC`, `limit 50`, then `N.PK_NOM gt {last}` for the next page (batch 50)
- **Per product** it makes several calls: stock (`TNdmNatlSL`, warehouse `NOL.KODS 003`), price (`TdmNCenTabSar`, active price types), and the full entity (`TNdmNom`) for name, dimensions, and properties
- **Properties** map to WooCommerce attributes: `Tilpums → Volume`, `Krasa → Color`; the `Piegade` property drives the `_no_parcel_shipping` flag
- **Variations**: children (`N.PK_PARENT eq {id}`) turn the product into a **variable** product; the parent's own SKU gets a `-p` suffix and each child becomes a variation. Products with no children are **simple**.
- **Change detection**: prices, dimensions, stock, and attributes are each compared before saving, so unchanged products aren't rewritten. Type changes (simple↔variable, variation→product) are handled by conversion or delete-and-recreate.
- **Draft cleanup**: at the end of a run, `handle_missing_products()` finds published products whose `_horizon_sync_last_processed` ≠ the current run ID — variations are deleted, main products are set to **draft**. Draft products that reappear in the API are restored to **publish**.

### Post meta written

| Key | Meaning |
|---|---|
| `_horizon_product_id` | Horizon REST id (used to match orders back to products) |
| `_no_parcel_shipping` | `yes`/`no` parcel-shipping flag from the `Piegade` property |
| `_horizon_sync_last_processed` | Sync run ID that last touched the product |
| `_horizon_sync_last_processed_date` | Timestamp of last processing |
| `_horizon_sync_draft_reason` / `_horizon_sync_drafted_date` | Set when a product is drafted for going missing from the API |

## Stock sync (Horizon → WooCommerce)

Walks **all** priority-99 products (`limit 100`, same keyset pagination), looks up each SKU's warehouse `003` quantity, matches the WooCommerce product by SKU, and updates quantity + stock status **only when the value or status changed**.

## Order sync (WooCommerce → Horizon)

On `woocommerce_thankyou`, an async `horizon_sync_single_order_sync` action is enqueued. Processing:

1. A 5-minute transient lock plus an existing `_horizon_sync_id` meta prevent duplicate sends
2. Only orders in **`processing`** status are synced
3. Line items are built from each product's `_horizon_product_id` (items without one are skipped); a shipping row is appended when shipping applies
4. An XML document (`docType PIEPRw`) is POSTed to `TLgPiepDBL` under the fixed Horizon client id **`0850`**, using the shipping address (falling back to billing)
5. On success the returned Horizon sale id is stored as `_horizon_sync_id` and added as an order note

**Manual resync**: `admin.php?action=horizon_sync_order&order_id={id}&force=1` (requires `manage_woocommerce`) clears the sync id and re-runs a single order.

A `woocommerce_tax_round` filter rounds tax to 3 decimals, half-up.

## Admin

Top-level **Horizon Sync** menu with two tabs:
- **General** — manual Product / Stock sync cards with last-sync time, progress bar, and cancel; the page auto-reloads every 5s while a sync is processing
- **Credentials** — username / password form

## Progress options

Per pull service (`product`, `stock`): `horizon_sync_{type}_is_processing`, `_total`, `_processed`, `_stop`, `_last_item_href`, `_last_sync`. The product sync also stores `horizon_sync_current_run_id` for the draft-cleanup pass. All are cleaned up on finish, cancel, and deactivation.

## Scheduling

Activation schedules a daily product sync (next midnight) and an hourly stock sync in the `horizon-sync` Action Scheduler group. If Action Scheduler isn't ready at activation, a `horizon_sync_needs_schedule_setup` flag defers setup to the next `admin_init`.

## Logging

`WDM_Logger` appends to `wp-content/logs/horizon_sync.log`.

## File overview

```
horizon_sync/
├── horizon-sync.php                          # Bootstrap: deps, WDM_Logger, scheduling, tax filter
├── README.md
├── includes/
│   ├── class-horizon-sync-api.php            # REST client (Basic auth, retry)
│   ├── class-horizon-sync-product-sync.php   # Product/variation upsert + draft cleanup
│   ├── class-horizon-sync-stock-sync.php     # Hourly stock update
│   └── class-horizon-sync-orders-sync.php    # WC → Horizon order push (XML)
└── admin/
    ├── class-horizon-sync-admin.php          # Menu + tab router
    └── tabs/
        ├── general.php                       # Manual sync cards + handlers
        └── credentials.php                   # Credentials settings form
```
