<p align="center"><img src="docs/presentation/images/banner-en.png" alt="HiTechCloud Reseller Core for WHMCS: The WHMCS addon every HiTechCloud reseller module needs: credentials, import, sync"></p>

# HiTechCloud Reseller Core for WHMCS

**English** · [Tiếng Việt](README.vi.md)

Addon module `hitechcloud` for WHMCS 8.x. It keeps your HiTechCloud credentials, talks to the public User API of [my.hitechcloud.vn](https://my.hitechcloud.vn) through the official PHP SDK [hitechcloud-sdk](https://github.com/hitechcloudvn/hitechcloud-sdk), imports products with your markup and syncs services every day. The provisioning and registrar modules, one repository per service group, need this addon.

**Showcase**: [features, flow, components](docs/presentation/SHOWCASE.md) · **Overview deck**: [PowerPoint](docs/presentation/hitechcloud-whmcs-core-en.pptx), [PDF](docs/presentation/hitechcloud-whmcs-core-en.pdf)

<p align="center"><img src="docs/presentation/images/features-en.png" alt="What the core addon provides: Credentials; Product import; Daily sync; Production or OTE; API log; One order per service"></p>

## How it works

<p align="center"><img src="docs/presentation/images/flow-en.png" alt="Connect → Import → Sell → Sync"></p>

## Features

| Area | What it does |
|---|---|
| Environment | Production `https://api.hitechcloud.vn/api` or the OTE sandbox `https://ote.hitechcloud.vn/api` (writes simulated, nothing billed) |
| Credentials | Personal access token, or e-mail + password with 2FA (e-mail / TOTP code) that the addon exchanges for a token. Stored encrypted with WHMCS `encrypt()` in `mod_hitechcloud_settings` |
| Product import | Reads the upstream catalogue, creates hidden WHMCS products bound to the right module, prices = cost × exchange rate × (1 + markup %) + fixed markup, rounded |
| Daily sync | WHMCS `DailyCronJob` hook: upstream status (report only by default), next due date (optional), price refresh (optional), mirror upstream cancellation (optional) |
| Log | Every API call goes to the WHMCS module log (`logModuleCall`) with tokens and passwords masked |
| Status map | Upstream `Active / Pending / Suspended / Terminated / Cancelled / Fraud` → WHMCS service status |

## Requirements

1. WHMCS 8.x on PHP 8.1 to 8.4, with `curl`, `json`, `mbstring`.
2. A HiTechCloud customer account with credit, and a personal access token: my.hitechcloud.vn →
   **API & MCP** → create token (`hbuat_…`). For testing use the OTE sandbox.

## Installation

1. Download `hitechcloud-whmcs-core-<version>.zip` from the
   [releases](https://github.com/hitechcloudvn/hitechcloud-whmcs-core/releases) and unzip it into
   the WHMCS root. It contains `modules/addons/hitechcloud/` with the SDK and its dependencies
   already in `vendor/`.
2. WHMCS admin → System Settings → Addon Modules → **HiTechCloud Reseller** → Activate, give your
   admin role access.
3. Addons → HiTechCloud Reseller → **Settings**: choose the environment (start with `ote`), paste
   the token or use the **Login** tab, set markup, exchange rate and currency.
4. Install the service group modules you sell and the domain registrar
   (`hitechcloud-whmcs-domains`).
5. **Import** tab: pick upstream products, a product group and the module, then import. Products
   are created hidden: review description and price, then make them visible.

From source: `composer install` in the repository root installs into
`modules/addons/hitechcloud/vendor` (the SDK is a vendored copy under `third_party/`, refresh with
`bin/fetch-sdk.sh <commit>`).

## Service group modules

| Repository | Module | Upstream group |
|---|---|---|
| hitechcloud-whmcs-cloud-server | `hitechcloud_cloudserver` | Cloud Server / VPS |
| hitechcloud-whmcs-dedicated | `hitechcloud_dedicated` | Dedicated / bare metal |
| hitechcloud-whmcs-gpu | `hitechcloud_gpu` | Cloud GPU |
| hitechcloud-whmcs-storage | `hitechcloud_storage` | Object storage (S3) |
| hitechcloud-whmcs-hosting-email | `hitechcloud_hostingemail` | Hosting & e-mail |
| hitechcloud-whmcs-ssl | `hitechcloud_ssl` | SSL certificates |
| hitechcloud-whmcs-dns | `hitechcloud_dns` | DNS hosting |
| hitechcloud-whmcs-licenses | `hitechcloud_licenses` | Software licences |
| hitechcloud-whmcs-services | `hitechcloud_services` | Any other orderable product (generic) |
| hitechcloud-whmcs-domains | registrar `hitechcloud` | Domains |

## How the core behaves

The User API is a customer API, not a reseller back office. The modules never report success for
something that did not happen:

1. There is no suspend route: suspend is local, optionally powering the service off upstream.
2. Terminate sends a cancellation request (end of period or immediate); the provider confirms it.
3. Orders are paid from your HiTechCloud credit; if the payment fails the WHMCS action fails and a
   retry pays the same invoice (never a second order).
4. Errors returned with HTTP 200 and an `error` key are treated as errors.

## Development

```
composer install
modules/addons/hitechcloud/vendor/bin/phpunit
modules/addons/hitechcloud/vendor/bin/phpstan analyse
```

Tests run against a mocked HTTP handler and SQLite; no network access.

## License

MIT, see [LICENSE](LICENSE).

## Project documents

[License](LICENSE) · [Security policy](SECURITY.md) · [Contributing](CONTRIBUTING.md) · [Code of conduct](CODE_OF_CONDUCT.md) · [Support](SUPPORT.md) · [Changelog](CHANGELOG.md)
