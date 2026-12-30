<p align="center"><img src="images/banner-vi.png" alt="HiTechCloud Reseller Core cho WHMCS"></p>

# Showcase: HiTechCloud Reseller Core cho WHMCS

[English](SHOWCASE.md) · **Tiếng Việt** · [Về README](../../README.vi.md)

Addon WHMCS mà mọi module đại lý HiTechCloud đều cần: đăng nhập, nhập sản phẩm, đồng bộ.

Tải về: [PowerPoint](hitechcloud-whmcs-core-vi.pptx) · [PDF](hitechcloud-whmcs-core-vi.pdf)

## Token, giá và đồng bộ ở một chỗ

| Trước đây | Với dự án này |
| --- | --- |
| Module nào cũng đòi token và cấu hình riêng | Một token mã hoá dùng chung cho mọi module HiTechCloud |
| Danh mục và giá phải chép tay vào WHMCS | Import tạo sản phẩm ẩn, đã tính tỷ giá và markup |
| WHMCS và nhà cung cấp lệch nhau về một dịch vụ | Đồng bộ hằng ngày báo trạng thái, ngày hết hạn, thay đổi giá |

## Addon lõi cung cấp những gì

<img src="images/features-vi.png" alt="Thông tin đăng nhập; Nhập sản phẩm; Đồng bộ hằng ngày; Production hoặc OTE; Nhật ký API; Mỗi dịch vụ một đơn">

## Từ token đến sản phẩm mở bán

<img src="images/flow-vi.png" alt="Kết nối → Nhập sản phẩm → Mở bán → Đồng bộ">

## Mỗi phần nằm ở đâu

| Thành phần | Nhiệm vụ |
| --- | --- |
| modules/addons/hitechcloud/ | Điểm vào của addon và hook DailyCronJob |
| lib/Common/ | API client, đặt đơn, tính giá, ánh xạ trạng thái, xử lý tên miền dùng chung với HostBill |
| lib/Whmcs/ | Trang quản trị, cấu hình, nhập sản phẩm, đồng bộ và lớp gốc cho server module |
| third_party/ | Bản sao SDK PHP đi kèm |
| tests/ + stubs/ | Test PHPUnit với API giả lập và SQLite |

## Cài addon lõi

1. Giải nén bản phát hành vào thư mục gốc WHMCS
2. Kích hoạt HiTechCloud Reseller và cấp quyền cho nhóm quản trị
3. Đặt môi trường ote, token, markup và tiền tệ
4. Cài các module dịch vụ bạn bán, rồi nhập sản phẩm

```bash
unzip hitechcloud-whmcs-core-<version>.zip -d /path/to/whmcs

# System Settings > Addon Modules
#   activate HiTechCloud Reseller
# Addons > HiTechCloud Reseller > Settings
#   environment: ote, token: hbuat_...
# Import tab: products, group, module
```

## Cách lõi xử lý

- **Không có route tạm ngưng.** Tạm ngưng chỉ ở WHMCS; với máy chủ có thể tắt luôn máy
- **Terminate là yêu cầu huỷ.** HiTechCloud xác nhận việc huỷ, cuối kỳ hoặc ngay
- **Yêu cầu.** WHMCS 8.x, PHP 8.1 đến 8.4 có curl, json, mbstring, tài khoản HiTechCloud có số dư

## Xem trước bài giới thiệu

[<img src="images/deck-vi.png" alt="Xem trước bài giới thiệu">](hitechcloud-whmcs-core-vi.pdf)
