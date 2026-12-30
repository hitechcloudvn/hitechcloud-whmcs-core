<p align="center"><img src="images/banner-en.png" alt="HiTechCloud Reseller Core for WHMCS"></p>

# HiTechCloud Reseller Core for WHMCS: showcase

**English** · [Tiếng Việt](SHOWCASE.vi.md) · [Back to README](../../README.md)

The WHMCS addon every HiTechCloud reseller module needs: credentials, import, sync.

Download: [PowerPoint](hitechcloud-whmcs-core-en.pptx) · [PDF](hitechcloud-whmcs-core-en.pdf)

## One place for token, prices and sync

| Before | With this project |
| --- | --- |
| Every module asks for its own token and settings | One encrypted token serves all HiTechCloud modules |
| Catalog and prices are copied into WHMCS by hand | Import creates hidden products with exchange rate and markup |
| WHMCS and the supplier disagree about a service | The daily sync reports status, due date and price changes |

## What the core addon provides

<img src="images/features-en.png" alt="Credentials; Product import; Daily sync; Production or OTE; API log; One order per service">

## From token to products on sale

<img src="images/flow-en.png" alt="Connect → Import → Sell → Sync">

## Where things are

| Part | What it does |
| --- | --- |
| modules/addons/hitechcloud/ | Addon entry point and the DailyCronJob hook |
| lib/Common/ | API client, orders, pricing, status map, domain logic shared with HostBill |
| lib/Whmcs/ | Admin pages, settings, product import, sync and the base for server modules |
| third_party/ | Vendored copy of the PHP SDK |
| tests/ + stubs/ | PHPUnit tests with a mocked API and SQLite |

## Set up the core addon

1. Unzip the release into the WHMCS root
2. Activate HiTechCloud Reseller and give your role access
3. Set environment ote, token, markup and currency
4. Install the service modules you sell, then import

```bash
unzip hitechcloud-whmcs-core-<version>.zip -d /path/to/whmcs

# System Settings > Addon Modules
#   activate HiTechCloud Reseller
# Addons > HiTechCloud Reseller > Settings
#   environment: ote, token: hbuat_...
# Import tab: products, group, module
```

## How the core behaves

- **No suspend route upstream.** Suspend is local; for servers it can also power the machine off
- **Terminate is a request.** HiTechCloud confirms the cancellation, at end of period or immediately
- **Requirements.** WHMCS 8.x, PHP 8.1 to 8.4 with curl, json and mbstring, HiTechCloud account with credit

## Deck preview

[<img src="images/deck-en.png" alt="Deck preview">](hitechcloud-whmcs-core-en.pdf)
