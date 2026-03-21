# Woo Thử Đồ – AI Virtual Try-On Plugin
**Version 1.0.0** | Yêu cầu: WordPress 6.0+, WooCommerce 7.0+, PHP 8.0+

---

## 📦 Cài đặt

1. **Upload plugin**
   - Vào **WordPress Admin → Plugins → Add New → Upload Plugin**
   - Chọn file `woo-thu-do.zip` và nhấn **Install Now** → **Activate**

2. **Cấu hình API Key**
   - Vào **Settings → Thử Đồ AI**
   - Dán OpenAI API Key của bạn (lấy tại https://platform.openai.com/api-keys)
   - Nhấn **Lưu cài đặt**

3. **Kiểm tra**
   - Mở bất kỳ trang sản phẩm WooCommerce nào
   - Nút **Thử Đồ** sẽ xuất hiện ngay dưới nút "Thêm vào giỏ hàng"

---

## ⚙️ Cấu hình size attribute sản phẩm

Plugin tự động đọc size từ **product attribute** có tên chứa: `size`, `kích`, hoặc `cỡ`.

**Cách thêm:**
1. Vào **Products → Attributes** → tạo attribute tên `pa_size` hoặc `Kích Cỡ`
2. Thêm các giá trị: `S`, `M`, `L`, `XL`
3. Assign attribute này vào từng sản phẩm

**Size chart mặc định được dùng nếu không tùy chỉnh:**

| Size | Ngực | Eo  | Hông | Vai |
|------|------|-----|------|-----|
| S    | 82   | 66  | 88   | 37  |
| M    | 88   | 72  | 94   | 39  |
| L    | 94   | 78  | 100  | 41  |
| XL   | 100  | 84  | 106  | 43  |

**Tùy chỉnh size chart theo sản phẩm:**
Thêm custom field `_wtd_size_chart` vào sản phẩm với JSON:
```json
{
  "S":  {"chest": 80, "waist": 64, "hip": 86, "shoulder": 36},
  "M":  {"chest": 86, "waist": 70, "hip": 92, "shoulder": 38},
  "L":  {"chest": 92, "waist": 76, "hip": 98, "shoulder": 40},
  "XL": {"chest": 98, "waist": 82, "hip": 104, "shoulder": 42}
}
```

---

## 🤖 Cách hoạt động

### Luồng "Lựa Chọn Size Đồ"
```
Chọn mode → Nhập số đo → AJAX → GPT-4o mini → Gợi ý size → Hiển thị kết quả
```

### Luồng "Mặc Thử Online"
```
Chọn mode → Chụp/Upload ảnh → Nhập số đo → AJAX → GPT-4o mini (size)
         → GPT-4o vision (mô tả người dùng) → DALL-E 3 (tạo hình) → Hiển thị kết quả
```

---

## 💡 Ghi chú kỹ thuật

- **GPT-4o mini** được dùng cho tư vấn size (rẻ và nhanh)
- **GPT-4o** (vision) được dùng để phân tích ảnh người dùng
- **DALL-E 3** tạo ảnh thử đồ tham khảo
- Hình thử đồ do AI tạo ra là hình **tham khảo**, không phải hình thực tế của người dùng mặc sản phẩm
- Nếu muốn virtual try-on chính xác hơn (ghép ảnh thực), cần tích hợp thêm API chuyên biệt như **Fashn.ai** hoặc **Replicate**

---

## 🔧 Chi phí API ước tính

| Tính năng          | Model         | Chi phí ước tính/lượt |
|--------------------|---------------|-----------------------|
| Gợi ý size         | GPT-4o mini   | ~$0.001               |
| Phân tích ảnh      | GPT-4o vision | ~$0.005               |
| Tạo hình thử đồ    | DALL-E 3      | ~$0.04                |
| **Tổng (try-on)**  |               | **~$0.046/lượt**      |

---

## ❓ Troubleshooting

**Nút Thử Đồ không hiển thị?**
- Kiểm tra WooCommerce đã active
- Đảm bảo đang ở trang product (is_product())
- Kiểm tra theme có gọi `do_action('woocommerce_after_add_to_cart_button')` không

**API trả lỗi?**
- Kiểm tra API Key còn hạn và có đủ credits
- Đảm bảo model `gpt-4o-mini` và `dall-e-3` được bật trong account

**Camera không hoạt động?**
- Trình duyệt cần HTTPS để truy cập camera
- Người dùng có thể dùng tính năng upload ảnh thay thế
