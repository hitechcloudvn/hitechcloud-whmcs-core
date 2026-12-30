<p align="center"><img src="docs/presentation/images/banner-vi.png" alt="HiTechCloud Reseller Core cho WHMCS: Addon WHMCS mà mọi module đại lý HiTechCloud đều cần: đăng nhập, nhập sản phẩm, đồng bộ"></p>

# HiTechCloud Reseller Core cho WHMCS

[English](README.md) · **Tiếng Việt**

Addon `hitechcloud` cho WHMCS 8.x. Addon giữ thông tin đăng nhập HiTechCloud, gọi User API công khai của [my.hitechcloud.vn](https://my.hitechcloud.vn) qua SDK PHP chính thức [hitechcloud-sdk](https://github.com/hitechcloudvn/hitechcloud-sdk), nhập sản phẩm theo markup và đồng bộ dịch vụ mỗi ngày. Các module cấp phát và registrar, mỗi nhóm dịch vụ một repo, đều cần addon này.

**Showcase**: [tính năng, luồng xử lý, thành phần](docs/presentation/SHOWCASE.vi.md) · **Bài giới thiệu**: [PowerPoint](docs/presentation/hitechcloud-whmcs-core-vi.pptx), [PDF](docs/presentation/hitechcloud-whmcs-core-vi.pdf)

<p align="center"><img src="docs/presentation/images/features-vi.png" alt="Addon lõi cung cấp những gì: Thông tin đăng nhập; Nhập sản phẩm; Đồng bộ hằng ngày; Production hoặc OTE; Nhật ký API; Mỗi dịch vụ một đơn"></p>

## Cách hoạt động

<p align="center"><img src="docs/presentation/images/flow-vi.png" alt="Kết nối → Nhập sản phẩm → Mở bán → Đồng bộ"></p>

## Chức năng

| Phần | Nội dung |
|---|---|
| Môi trường | Production `https://api.hitechcloud.vn/api` hoặc sandbox OTE `https://ote.hitechcloud.vn/api` (thao tác ghi được mô phỏng, không tính tiền) |
| Thông tin đăng nhập | Personal access token, hoặc email + mật khẩu kèm 2FA (mã email / TOTP), addon đổi lấy token. Lưu mã hoá bằng `encrypt()` của WHMCS trong bảng `mod_hitechcloud_settings` |
| Nhập sản phẩm | Đọc danh mục upstream, tạo sản phẩm WHMCS ẩn gắn đúng module, giá = giá vốn × tỷ giá × (1 + markup %) + markup cố định, làm tròn |
| Đồng bộ hằng ngày | Hook `DailyCronJob`: trạng thái upstream (mặc định chỉ báo cáo), ngày hết hạn (tuỳ chọn), cập nhật giá (tuỳ chọn), phản chiếu huỷ upstream (tuỳ chọn) |
| Nhật ký | Mọi lời gọi API vào module log của WHMCS (`logModuleCall`), token và mật khẩu được che |
| Ánh xạ trạng thái | `Active / Pending / Suspended / Terminated / Cancelled / Fraud` upstream → trạng thái dịch vụ WHMCS |

## Yêu cầu

1. WHMCS 8.x, PHP 8.1 đến 8.4, có `curl`, `json`, `mbstring`.
2. Tài khoản khách hàng HiTechCloud có số dư và personal access token: my.hitechcloud.vn →
   **API & MCP** → tạo token (`hbuat_…`). Khi thử nghiệm dùng sandbox OTE.

## Cài đặt

1. Tải `hitechcloud-whmcs-core-<version>.zip` ở mục
   [releases](https://github.com/hitechcloudvn/hitechcloud-whmcs-core/releases), giải nén vào thư
   mục gốc WHMCS. Gói chứa `modules/addons/hitechcloud/` kèm SDK và thư viện phụ thuộc trong
   `vendor/`.
2. WHMCS admin → System Settings → Addon Modules → **HiTechCloud Reseller** → Activate, cấp quyền
   cho nhóm quản trị.
3. Addons → HiTechCloud Reseller → **Settings**: chọn môi trường (nên bắt đầu với `ote`), dán token
   hoặc dùng tab **Login**, đặt markup, tỷ giá, tiền tệ.
4. Cài các module nhóm dịch vụ cần bán và module tên miền (`hitechcloud-whmcs-domains`).
5. Tab **Import**: chọn sản phẩm upstream, nhóm sản phẩm và module rồi nhập. Sản phẩm được tạo ở
   trạng thái ẩn: rà mô tả và giá rồi mới bật hiển thị.

Từ mã nguồn: `composer install` ở thư mục gốc repository sẽ cài vào
`modules/addons/hitechcloud/vendor` (SDK là bản sao trong `third_party/`, cập nhật bằng
`bin/fetch-sdk.sh <commit>`).

## Module nhóm dịch vụ

| Repository | Module | Nhóm upstream |
|---|---|---|
| hitechcloud-whmcs-cloud-server | `hitechcloud_cloudserver` | Cloud Server / VPS |
| hitechcloud-whmcs-dedicated | `hitechcloud_dedicated` | Máy chủ riêng / bare metal |
| hitechcloud-whmcs-gpu | `hitechcloud_gpu` | Cloud GPU |
| hitechcloud-whmcs-storage | `hitechcloud_storage` | Lưu trữ đối tượng (S3) |
| hitechcloud-whmcs-hosting-email | `hitechcloud_hostingemail` | Hosting & email |
| hitechcloud-whmcs-ssl | `hitechcloud_ssl` | Chứng chỉ SSL |
| hitechcloud-whmcs-dns | `hitechcloud_dns` | DNS hosting |
| hitechcloud-whmcs-licenses | `hitechcloud_licenses` | Bản quyền phần mềm |
| hitechcloud-whmcs-services | `hitechcloud_services` | Mọi sản phẩm đặt được khác (chung) |
| hitechcloud-whmcs-domains | registrar `hitechcloud` | Tên miền |

## Cách lõi xử lý

User API là API của khách hàng, không phải hệ thống quản trị đại lý. Module không bao giờ báo
thành công cho việc không xảy ra:

1. Không có route tạm ngưng: tạm ngưng chỉ ở WHMCS, có thể kèm tắt máy upstream.
2. Huỷ dịch vụ là gửi yêu cầu huỷ (cuối kỳ hoặc ngay), nhà cung cấp xác nhận.
3. Đơn hàng được trả bằng số dư HiTechCloud; thanh toán lỗi thì thao tác WHMCS báo lỗi, chạy lại
   chỉ trả đúng hoá đơn cũ (không đặt đơn thứ hai).
4. Lỗi trả về HTTP 200 kèm khoá `error` vẫn được coi là lỗi.

## Phát triển

```
composer install
modules/addons/hitechcloud/vendor/bin/phpunit
modules/addons/hitechcloud/vendor/bin/phpstan analyse
```

Test chạy với HTTP handler giả lập và SQLite, không cần mạng.

## Giấy phép

MIT, xem [LICENSE](LICENSE).

## Tài liệu dự án

[Giấy phép](LICENSE) · [Chính sách bảo mật](SECURITY.md) · [Đóng góp](CONTRIBUTING.md) · [Quy tắc ứng xử](CODE_OF_CONDUCT.md) · [Hỗ trợ](SUPPORT.md) · [Nhật ký thay đổi](CHANGELOG.md)
