<?php
/**
 * Plugin Name: Woo Thử Đồ – AI Virtual Try-On
 * Description: Tích hợp tính năng thử đồ ảo và gợi ý size với AI cho WooCommerce.
 * Version: 2.0.0
 * Requires Plugins: woocommerce
 * Author: Your Store
 * Text Domain: woo-thu-do
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'WTD_VERSION',    '2.0.0' );
define( 'WTD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WTD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once WTD_PLUGIN_DIR . 'includes/class-wtd-product-metabox.php';
require_once WTD_PLUGIN_DIR . 'includes/class-wtd-outfit.php';

/* ─────────────────────────────────────────────────────────────
   Model Registry
───────────────────────────────────────────────────────────── */
function wtd_available_models() {
    return [
        'text' => [
            'gpt-4o-mini'   => 'GPT-4o Mini  (Nhanh · Rẻ · Khuyên dùng)',
            'gpt-4o'        => 'GPT-4o  (Mạnh hơn · Chậm hơn)',
            'gpt-4-turbo'   => 'GPT-4 Turbo',
            'gpt-3.5-turbo' => 'GPT-3.5 Turbo  (Rẻ nhất)',
        ],
    ];
}

/**
 * Virtual Try-On providers.
 * Mỗi provider nhận ảnh người thật + ảnh sản phẩm thật → ghép lại.
 */
function wtd_tryon_providers() {
    return [
        'fashn'     => 'Fashn.ai  (Chất lượng cao · Khuyên dùng · ~$0.013/ảnh)',
        'replicate' => 'Replicate IDM-VTON  (Mã nguồn mở · ~$0.008/ảnh)',
        'disabled'  => 'Tắt tính năng Mặc Thử Online',
    ];
}

/* ─────────────────────────────────────────────────────────────
   Main Class
───────────────────────────────────────────────────────────── */
class WooThuDo {

    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_footer',          [ $this, 'render_popup'   ] );

        // ── Button placement: đăng ký hooks theo vị trí đã chọn trong Settings ──
        $this->register_button_hooks();

        foreach ( [ 'wtd_get_size', 'wtd_virtual_tryon', 'wtd_poll_tryon' ] as $action ) {
            add_action( "wp_ajax_{$action}",        [ $this, "ajax_{$action}" ] );
            add_action( "wp_ajax_nopriv_{$action}", [ $this, "ajax_{$action}" ] );
        }

        add_action( 'admin_menu',            [ $this, 'admin_menu' ] );
        add_action( 'wtd_delete_temp_photo', [ $this, 'delete_temp_photo' ], 10, 1 );
        add_action( 'admin_init', [ $this, 'admin_init' ] );
    }

    /* ── Register Button Hooks (position-aware) ───────────── */

    /**
     * Đăng ký tất cả hooks cần thiết để nút Thử Đồ luôn hiển thị,
     * dù theme/plugin tắt Add-to-Cart.
     *
     * Vị trí có thể chọn trong Settings:
     *   auto          — thử lần lượt từ trên xuống, chọn hook đầu tiên fire
     *   after_cart    — sau nút Add-to-Cart (mặc định WooCommerce)
     *   after_meta    — sau Price/SKU/Categories
     *   after_summary — bên dưới toàn bộ summary
     *   shortcode     — không tự thêm, dùng [wtd_button] trong content
     */
    private function register_button_hooks() {
        $pos = get_option( 'wtd_btn_position', 'auto' );

        if ( $pos === 'shortcode' ) {
            add_shortcode( 'wtd_button', [ $this, 'add_button_once' ] );
            return;
        }

        // "auto": đăng ký tất cả hooks + static flag đảm bảo chỉ render 1 lần.
        // Hooks được ưu tiên từ trên xuống dưới (priority nhỏ = chạy trước).
        if ( $pos === 'auto' || $pos === 'after_cart' ) {
            add_action( 'woocommerce_after_add_to_cart_button', [ $this, 'add_button_once' ], 10 );
        }
        if ( $pos === 'auto' || $pos === 'after_cart' ) {
            add_action( 'woocommerce_after_add_to_cart_form',   [ $this, 'add_button_once' ], 10 );
        }
        if ( $pos === 'auto' || $pos === 'after_meta' ) {
            add_action( 'woocommerce_product_meta_end',         [ $this, 'add_button_once' ], 10 );
        }
        if ( $pos === 'auto' || $pos === 'after_summary' ) {
            add_action( 'woocommerce_after_single_product_summary', [ $this, 'add_button_once' ], 5 );
        }
    }

    /* ── Assets ────────────────────────────────────────────── */

    public function enqueue_assets() {
        if ( ! is_product() ) return;
        global $post;
        $product = wc_get_product( $post->ID );
        if ( ! $product ) return;
        if ( get_post_meta( $post->ID, '_wtd_enabled', true ) === '0' ) return;

        wp_enqueue_style(  'wtd-style',  WTD_PLUGIN_URL . 'assets/css/thu-do.css',  [], WTD_VERSION );
        wp_enqueue_script( 'wtd-script', WTD_PLUGIN_URL . 'assets/js/thu-do.js', [ 'jquery' ], WTD_VERSION, true );

        wp_localize_script( 'wtd-script', 'WTD', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'wtd_nonce' ),
            'product' => $this->get_product_data( $product ),
        ] );
    }

    /* ── Product Data (reads meta box values) ──────────────── */

    private function get_product_data( $product ) {
        $id    = $product->get_id();
        $sizes = get_post_meta( $id, '_wtd_sizes',        true );
        $chart = get_post_meta( $id, '_wtd_size_chart',   true );
        $gtype = get_post_meta( $id, '_wtd_garment_type', true ) ?: 'top';

        if ( empty( $sizes ) || ! is_array( $sizes ) ) {
            $sizes = $this->get_sizes_from_attributes( $product );
        }
        if ( empty( $chart ) || ! is_array( $chart ) ) {
            $chart = $this->get_default_chart( $gtype );
        }

        return [
            'id'           => $id,
            'name'         => $product->get_name(),
            'description'  => wp_strip_all_tags( $product->get_short_description() ?: $product->get_description() ),
            'image'        => wp_get_attachment_url( $product->get_image_id() ) ?: '',
            'category'     => $this->get_category( $product ),
            'garment_type' => $gtype,
            'sizes'        => array_values( (array) $sizes ),
            'size_chart'   => $chart,
        ];
    }

    private function get_category( $product ) {
        $terms = get_the_terms( $product->get_id(), 'product_cat' );
        return ( $terms && ! is_wp_error( $terms ) ) ? $terms[0]->name : 'Quần áo';
    }

    private function get_sizes_from_attributes( $product ) {
        $sizes = [];
        foreach ( $product->get_attributes() as $attr ) {
            if ( preg_match( '/size|kích|cỡ/i', $attr->get_name() ) ) {
                foreach ( $attr->get_terms() ?? [] as $t ) $sizes[] = $t->name;
            }
        }
        if ( empty( $sizes ) && $product->is_type( 'variable' ) ) {
            foreach ( $product->get_available_variations() as $v ) {
                foreach ( $v['attributes'] as $k => $val ) {
                    if ( preg_match( '/size|kích|cỡ/i', $k ) ) $sizes[] = $val;
                }
            }
            $sizes = array_unique( $sizes );
        }
        return empty( $sizes ) ? [ 'S', 'M', 'L', 'XL' ] : array_values( $sizes );
    }

    private function get_default_chart( $type ) {
        $d = [
            'top' => [
                'S'  => [ 'chest' => 84, 'waist' => 66, 'hip' => 88,  'shoulder' => 37, 'length' => 62 ],
                'M'  => [ 'chest' => 88, 'waist' => 70, 'hip' => 92,  'shoulder' => 38, 'length' => 63 ],
                'L'  => [ 'chest' => 92, 'waist' => 74, 'hip' => 96,  'shoulder' => 39, 'length' => 64 ],
                'XL' => [ 'chest' => 96, 'waist' => 78, 'hip' => 100, 'shoulder' => 40, 'length' => 65 ],
            ],
            'bottom' => [
                'S'  => [ 'waist' => 64, 'hip' => 88,  'inseam' => 72, 'outseam' => 98,  'thigh' => 52 ],
                'M'  => [ 'waist' => 68, 'hip' => 92,  'inseam' => 73, 'outseam' => 99,  'thigh' => 54 ],
                'L'  => [ 'waist' => 72, 'hip' => 96,  'inseam' => 74, 'outseam' => 100, 'thigh' => 56 ],
                'XL' => [ 'waist' => 76, 'hip' => 100, 'inseam' => 75, 'outseam' => 101, 'thigh' => 58 ],
            ],
            'dress' => [
                'S'  => [ 'chest' => 82, 'waist' => 64, 'hip' => 88,  'shoulder' => 36, 'length' => 88 ],
                'M'  => [ 'chest' => 86, 'waist' => 68, 'hip' => 92,  'shoulder' => 37, 'length' => 90 ],
                'L'  => [ 'chest' => 90, 'waist' => 72, 'hip' => 96,  'shoulder' => 38, 'length' => 92 ],
                'XL' => [ 'chest' => 94, 'waist' => 76, 'hip' => 100, 'shoulder' => 39, 'length' => 94 ],
            ],
            'outer' => [
                'S'  => [ 'chest' => 90,  'waist' => 72, 'shoulder' => 39, 'sleeve' => 58, 'length' => 68 ],
                'M'  => [ 'chest' => 96,  'waist' => 78, 'shoulder' => 41, 'sleeve' => 59, 'length' => 69 ],
                'L'  => [ 'chest' => 102, 'waist' => 84, 'shoulder' => 43, 'sleeve' => 60, 'length' => 70 ],
                'XL' => [ 'chest' => 108, 'waist' => 90, 'shoulder' => 45, 'sleeve' => 61, 'length' => 71 ],
            ],
        ];
        return $d[ $type ] ?? $d['top'];
    }

    /* ── Button & Popup ────────────────────────────────────── */

    /**
     * Render nút Thử Đồ — chỉ render đúng 1 lần dù nhiều hooks chạy.
     * Static flag tránh duplicate khi nhiều fallback hooks cùng fire.
     */
    public function add_button_once() {
        static $rendered = false;
        if ( $rendered ) return;
        if ( ! is_product() ) return;

        global $post;
        if ( get_post_meta( $post->ID, '_wtd_enabled', true ) === '0' ) return;

        $rendered = true;
        echo '<div class="wtd-btn-wrapper">
                <button type="button" id="wtd-open-btn" class="wtd-btn">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18">
                    <path d="M12 2C8 2 5 5.5 5 9c0 5 7 13 7 13s7-8 7-13c0-3.5-3-7-7-7z"/>
                    <circle cx="12" cy="9" r="2.5"/>
                  </svg>
                  Thử Đồ
                </button>
              </div>';
    }

    public function render_popup() {
        if ( ! is_product() ) return;
        global $post;
        if ( get_post_meta( $post->ID, '_wtd_enabled', true ) === '0' ) return;
        include WTD_PLUGIN_DIR . 'templates/popup.php';
    }

    /* ── AJAX: Size Recommendation ─────────────────────────── */

    public function ajax_wtd_get_size() {
        check_ajax_referer( 'wtd_nonce', 'nonce' );
        $api_key = get_option( 'wtd_openai_key', '' );
        if ( empty( $api_key ) ) wp_send_json_error( [ 'message' => 'Chưa cài OpenAI API Key.' ] );

        $d = [
            'gender'    => sanitize_text_field( $_POST['gender']    ?? '' ),
            'height'    => intval( $_POST['height']  ?? 0 ),
            'weight'    => intval( $_POST['weight']  ?? 0 ),
            'chest'     => sanitize_text_field( $_POST['chest']     ?? '' ),
            'hip'       => sanitize_text_field( $_POST['hip']       ?? '' ),
            'comfort'   => sanitize_text_field( $_POST['comfort']   ?? '' ),
            'prod_name' => sanitize_text_field( $_POST['prod_name'] ?? '' ),
            'prod_cat'  => sanitize_text_field( $_POST['prod_cat']  ?? '' ),
            'gtype'     => sanitize_text_field( $_POST['gtype']     ?? 'top' ),
            'chart'     => $_POST['chart']  ?? [],
            'avail'     => $_POST['avail']  ?? [],
        ];

        $model  = get_option( 'wtd_model_text', 'gpt-4o-mini' );
        $result = $this->openai_text( $api_key, $model, $this->build_size_prompt( $d ) );

        is_wp_error( $result )
            ? wp_send_json_error( [ 'message' => $result->get_error_message() ] )
            : wp_send_json_success( $result );
    }

    private function build_size_prompt( $d ) {
        $meas_label = [
            'chest' => 'Ngực', 'waist' => 'Eo', 'hip' => 'Hông', 'shoulder' => 'Vai',
            'length' => 'Dài', 'inseam' => 'Dài trong', 'outseam' => 'Dài ngoài',
            'thigh' => 'Đùi', 'sleeve' => 'Dài tay',
        ];
        $range_keys = [ 'height_m_min','height_m_max','weight_m_min','weight_m_max',
                        'height_f_min','height_f_max','weight_f_min','weight_f_max' ];

        $chart_lines = '';
        foreach ( (array) $d['chart'] as $sz => $m ) {
            if ( ! is_array( $m ) ) continue;

            // Measurement fields
            $meas_parts = [];
            foreach ( $m as $k => $v ) {
                if ( in_array( $k, $range_keys ) ) continue;
                if ( $v > 0 ) $meas_parts[] = ( $meas_label[$k] ?? $k ) . " {$v}cm";
            }

            // Body range for the customer's gender
            $gender_lower = strtolower( $d['gender'] );
            $is_male      = in_array( $gender_lower, [ 'nam', 'male', 'man' ] );
            $pfx          = $is_male ? 'm' : 'f';

            $h_min = $m["height_{$pfx}_min"] ?? 0;
            $h_max = $m["height_{$pfx}_max"] ?? 0;
            $w_min = $m["weight_{$pfx}_min"] ?? 0;
            $w_max = $m["weight_{$pfx}_max"] ?? 0;

            $range_str = '';
            if ( $h_min && $h_max ) $range_str .= " | Cao {$h_min}–{$h_max}cm";
            if ( $w_min && $w_max ) $range_str .= ", Nặng {$w_min}–{$w_max}kg";

            $chart_lines .= "  - Size $sz: " . implode( ', ', $meas_parts ) . $range_str . "\n";
        }

        $comfort_map = [ 'fit' => 'ôm sát (muốn nhỏ hơn)', 'vừa' => 'vừa vặn', 'rộng' => 'rộng thoải mái (muốn lớn hơn)' ];
        $gtype_vn    = [ 'top' => 'Áo', 'bottom' => 'Quần', 'dress' => 'Váy/Đầm', 'outer' => 'Áo khoác' ];

        return "Bạn là chuyên gia tư vấn size quần áo Việt Nam. Gợi ý size phù hợp nhất.\n\n"
             . "THÔNG TIN KHÁCH HÀNG:\n"
             . "  - Giới tính: {$d['gender']}\n"
             . "  - Chiều cao: {$d['height']} cm  |  Cân nặng: {$d['weight']} kg\n"
             . "  - Vòng ngực (cảm nhận): {$d['chest']}\n"
             . "  - Vòng hông (cảm nhận): {$d['hip']}\n"
             . "  - Kiểu mặc: " . ( $comfort_map[ strtolower( $d['comfort'] ) ] ?? $d['comfort'] ) . "\n\n"
             . "SẢN PHẨM: {$d['prod_name']} — " . ( $gtype_vn[ $d['gtype'] ] ?? $d['gtype'] ) . " / {$d['prod_cat']}\n"
             . "Bảng size (bao gồm chiều cao/cân nặng được khuyến nghị cho {$d['gender']}):\n"
             . $chart_lines
             . "Size có sẵn: " . implode( ', ', (array) $d['avail'] ) . "\n\n"
             . "QUY TẮC GỢI Ý:\n"
             . "  1. Ưu tiên so khớp chiều cao và cân nặng với range được định nghĩa sẵn trong bảng size.\n"
             . "  2. Nếu chiều cao/cân nặng rơi đúng vào range của một size → chọn size đó.\n"
             . "  3. Nếu nằm giữa 2 size → dựa thêm vào kiểu mặc (fit/vừa/rộng) và vòng ngực/hông để quyết định.\n"
             . "  4. Chỉ gợi ý size có trong danh sách 'Size có sẵn'.\n\n"
             . 'Trả về JSON: {"recommended_size":"M","confidence":"cao","reason":"Lý do ngắn gọn dưới 40 từ","note":"Lưu ý thêm hoặc để trống"}';
    }

    private function openai_text( $api_key, $model, $prompt ) {
        $resp = wp_remote_post( 'https://api.openai.com/v1/chat/completions', [
            'headers' => [ 'Authorization' => "Bearer $api_key", 'Content-Type' => 'application/json' ],
            'body'    => json_encode( [
                'model'           => $model,
                'messages'        => [ [ 'role' => 'user', 'content' => $prompt ] ],
                'response_format' => [ 'type' => 'json_object' ],
                'max_tokens'      => 300,
            ] ),
            'timeout' => 30,
        ] );
        if ( is_wp_error( $resp ) ) return $resp;
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( isset( $body['error'] ) ) return new WP_Error( 'openai', $body['error']['message'] );
        return json_decode( $body['choices'][0]['message']['content'] ?? '{}', true );
    }

    /* ── AJAX: Virtual Try-On – SUBMIT (returns job_id immediately) ── */

    /**
     * Bước 1: Submit job tới Fashn.ai hoặc Replicate.
     * Trả về {job_id, provider} ngay lập tức — KHÔNG poll ở đây.
     * JS sẽ poll qua wtd_poll_tryon sau mỗi 4 giây.
     */
    public function ajax_wtd_virtual_tryon() {
        check_ajax_referer( 'wtd_nonce', 'nonce' );

        $debug = [];   // Accumulated debug info — shown on error

        $provider = get_option( 'wtd_tryon_provider', 'fashn' );
        $debug['01_provider']       = $provider;
        $debug['02_fashn_key_set']  = ! empty( get_option('wtd_fashn_key') );
        $debug['03_php_post_max']   = ini_get('post_max_size');

        if ( $provider === 'disabled' ) {
            wp_send_json_error( [ 'message' => 'Tính năng Mặc Thử Online đã bị tắt trong cài đặt.', 'debug' => $debug ] );
        }

        $photo_raw    = $_POST['photo']      ?? '';
        $prod_img_url = esc_url_raw( $_POST['prod_image'] ?? '' );
        $gtype        = sanitize_key( $_POST['gtype'] ?? 'top' );

        $debug['04_photo_bytes']    = strlen( $photo_raw );
        $debug['05_photo_prefix_ok']= ( strpos( $photo_raw, 'base64,' ) !== false );
        $debug['06_garment_url']    = $prod_img_url ?: '(trống)';
        $debug['07_gtype']          = $gtype;

        if ( empty( $photo_raw ) ) {
            wp_send_json_error( [ 'message' => 'Chưa có ảnh người dùng.', 'debug' => $debug ] );
        }
        if ( empty( $prod_img_url ) ) {
            wp_send_json_error( [
                'message' => '❌ Sản phẩm chưa có ảnh thử đồ. Vào Admin → Products → Edit → mục "Thử Đồ AI" → chọn ảnh sản phẩm (flat-lay).',
                'debug'   => $debug,
            ] );
        }

        // ── Step A: Save base64 photo as temp public URL ──
        $photo_url = $this->save_temp_photo( $photo_raw );
        if ( is_wp_error( $photo_url ) ) {
            $debug['step'] = 'save_temp_photo_failed';
            wp_send_json_error( [ 'message' => '❌ Lỗi lưu ảnh tạm: ' . $photo_url->get_error_message(), 'debug' => $debug ] );
        }
        $debug['photo_temp_url'] = $photo_url;
        $debug['step'] = 'photo_saved_ok';

        // ── Step B: Validate garment image is reachable ──
        $garment_check = wp_remote_head( $prod_img_url, [ 'timeout' => 5, 'redirection' => 3 ] );
        $debug['garment_http_code'] = is_wp_error( $garment_check )
            ? 'ERROR: ' . $garment_check->get_error_message()
            : wp_remote_retrieve_response_code( $garment_check );

        $cat_map     = [ 'top' => 'tops', 'bottom' => 'bottoms', 'dress' => 'one-pieces', 'outer' => 'tops' ];  // 'auto' also valid in v1.6
        $garment_cat = $cat_map[ $gtype ] ?? 'tops';
        $debug['garment_cat'] = $garment_cat;
        $debug['step']        = 'submitting_to_' . $provider;

        if ( $provider === 'fashn' ) {
            $result = $this->submit_fashn( $photo_url, $prod_img_url, $garment_cat );
        } else {
            $result = $this->submit_replicate( $photo_url, $prod_img_url, $garment_cat );
        }

        // Cleanup temp photo after 10 minutes
        if ( ! is_wp_error( $result ) ) {
            $upload_dir = wp_upload_dir();
            $rel_path   = str_replace( $upload_dir['baseurl'], $upload_dir['basedir'], $photo_url );
            wp_schedule_single_event( time() + 600, 'wtd_delete_temp_photo', [ $rel_path ] );
            $debug['step'] = 'job_submitted_ok';
        }

        if ( is_wp_error( $result ) ) {
            $debug['step'] = 'submit_failed';
            wp_send_json_error( [
                'message' => $result->get_error_message(),
                'debug'   => $debug,
            ] );
        }

        wp_send_json_success( array_merge( $result, [ 'provider' => $provider, 'debug' => $debug ] ) );
    }

    /* ── AJAX: Debug info (no-op if called directly) ─────────── */
    public function ajax_wtd_debug_tryon() {
        check_ajax_referer( 'wtd_nonce', 'nonce' );
        $upload_dir = wp_upload_dir();
        $temp_dir   = $upload_dir['basedir'] . '/wtd-temp';
        wp_send_json_success( [
            'upload_basedir' => $upload_dir['basedir'],
            'upload_baseurl' => $upload_dir['baseurl'],
            'temp_dir'       => $temp_dir,
            'temp_dir_exists'  => file_exists( $temp_dir ),
            'temp_dir_writable'=> is_writable( $temp_dir ) || ( ! file_exists( $temp_dir ) && is_writable( $upload_dir['basedir'] ) ),
            'php_post_max_size'=> ini_get('post_max_size'),
            'php_upload_max'   => ini_get('upload_max_filesize'),
            'fashn_key_set'    => ! empty( get_option('wtd_fashn_key') ),
            'tryon_provider'   => get_option('wtd_tryon_provider', 'fashn'),
        ] );
    }

    /**
     * Decode base64 data-URI photo → save as temp file in wp-content/uploads/wtd-temp/
     * Returns the public URL of the saved file, or WP_Error.
     */
    private function save_temp_photo( $data_uri ) {
        // Strip the data:image/...;base64, prefix
        if ( strpos( $data_uri, 'base64,' ) === false ) {
            return new WP_Error( 'photo', 'Định dạng ảnh không hợp lệ (cần base64 data-URI).' );
        }
        [ , $b64 ] = explode( 'base64,', $data_uri, 2 );
        $binary    = base64_decode( $b64, true );
        if ( $binary === false || strlen( $binary ) < 1000 ) {
            return new WP_Error( 'photo', 'Không decode được ảnh (ảnh quá nhỏ hoặc bị hỏng).' );
        }

        $upload_dir = wp_upload_dir();
        $temp_dir   = $upload_dir['basedir'] . '/wtd-temp';

        // Ensure temp directory exists and is protected
        if ( ! file_exists( $temp_dir ) ) {
            wp_mkdir_p( $temp_dir );
            file_put_contents( $temp_dir . '/.htaccess', "Options -Indexes
" );
        }

        $filename = 'user-' . wp_generate_password( 12, false ) . '.jpg';
        $filepath = $temp_dir . '/' . $filename;

        if ( file_put_contents( $filepath, $binary ) === false ) {
            return new WP_Error( 'photo', 'Không ghi được file ảnh tạm vào server.' );
        }

        return $upload_dir['baseurl'] . '/wtd-temp/' . $filename;
    }

    /* ── AJAX: Poll status (JS calls every 4s) ──────────────── */

    public function ajax_wtd_poll_tryon() {
        check_ajax_referer( 'wtd_nonce', 'nonce' );

        $job_id   = sanitize_text_field( $_POST['job_id']   ?? '' );
        $provider = sanitize_key(        $_POST['provider'] ?? 'fashn' );

        if ( empty( $job_id ) ) wp_send_json_error( [ 'message' => 'Thiếu job_id.' ] );

        if ( $provider === 'fashn' ) {
            $result = $this->poll_fashn( $job_id );
        } else {
            $result = $this->poll_replicate( $job_id );
        }

        is_wp_error( $result )
            ? wp_send_json_error( [ 'message' => $result->get_error_message() ] )
            : wp_send_json_success( $result );
    }

    /* ── Fashn.ai – Submit ───────────────────────────────────── */

    private function submit_fashn( $photo_url, $garment_url, $category ) {
        $api_key = get_option( 'wtd_fashn_key', '' );
        if ( empty( $api_key ) ) return new WP_Error( 'fashn', 'Chưa cài Fashn.ai API Key trong Settings → Thử Đồ AI.' );

        // Fashn.ai API v1.6 — new format: model_name + inputs wrapper
        $resp = wp_remote_post( 'https://api.fashn.ai/v1/run', [
            'headers' => [
                'Authorization' => "Bearer $api_key",
                'Content-Type'  => 'application/json',
            ],
            'body'    => json_encode( [
                'model_name' => 'tryon-v1.6',
                'inputs'     => [
                    'model_image'        => $photo_url,
                    'garment_image'      => $garment_url,
                    'category'           => $category,    // tops | bottoms | one-pieces | auto
                    'mode'               => 'balanced',   // performance | balanced | quality
                    'garment_photo_type' => 'auto',       // flat-lay | model | auto
                ],
            ] ),
            'timeout' => 20,
        ] );

        if ( is_wp_error( $resp ) ) return $resp;

        $http_code = wp_remote_retrieve_response_code( $resp );
        $raw_body  = wp_remote_retrieve_body( $resp );
        $body      = json_decode( $raw_body, true );

        if ( $http_code >= 400 ) {
            $err_msg = $body['error']   ?? ( $body['detail'] ?? $raw_body );
            if ( is_array( $err_msg ) ) $err_msg = json_encode( $err_msg );
            return new WP_Error( 'fashn', "Fashn.ai lỗi {$http_code}: {$err_msg}" );
        }
        if ( empty( $body['id'] ) ) return new WP_Error( 'fashn', 'Fashn.ai không trả về job ID. Response: ' . $raw_body );

        return [ 'job_id' => $body['id'] ];
    }

    /* ── Fashn.ai – Poll ─────────────────────────────────────── */

    private function poll_fashn( $job_id ) {
        $api_key = get_option( 'wtd_fashn_key', '' );
        if ( empty( $api_key ) ) return new WP_Error( 'fashn', 'Thiếu API Key.' );

        $resp = wp_remote_get( "https://api.fashn.ai/v1/status/{$job_id}", [
            'headers' => [ 'Authorization' => "Bearer $api_key" ],
            'timeout' => 10,
        ] );

        if ( is_wp_error( $resp ) ) return $resp;
        $body   = json_decode( wp_remote_retrieve_body( $resp ), true );
        $status = $body['status'] ?? 'unknown';

        if ( $status === 'completed' ) {
            $output = $body['output'] ?? [];
            $url    = is_array( $output ) ? ( $output[0] ?? '' ) : $output;
            if ( empty( $url ) ) return new WP_Error( 'fashn', 'Fashn.ai hoàn thành nhưng không có URL ảnh.' );
            return [ 'status' => 'completed', 'image_url' => $url ];
        }
        if ( $status === 'failed' ) {
            $err = $body['error'] ?? 'unknown error';
            return new WP_Error( 'fashn', 'Fashn.ai thất bại: ' . ( is_array($err) ? json_encode($err) : $err ) );
        }

        // starting | processing → still working
        return [ 'status' => $status ];
    }

    /* ── Replicate – Submit ──────────────────────────────────── */

    private function submit_replicate( $photo_url, $garment_url, $category ) {
        $api_key = get_option( 'wtd_replicate_key', '' );
        if ( empty( $api_key ) ) return new WP_Error( 'replicate', 'Chưa cài Replicate API Token trong Settings → Thử Đồ AI.' );

        $resp = wp_remote_post( 'https://api.replicate.com/v1/predictions', [
            'headers' => [
                'Authorization' => "Token $api_key",
                'Content-Type'  => 'application/json',
            ],
            'body' => json_encode( [
                'version' => 'c871bb9b046607b680449ecbae55fd8c6d945e0a1948644bf2361b3d021d3ff4',
                'input'   => [
                    'human_img'       => $photo_url,
                    'garm_img'        => $garment_url,
                    'garment_des'     => $category,
                    'is_checked'      => true,
                    'is_checked_crop' => false,
                    'denoise_steps'   => 30,
                    'seed'            => 42,
                ],
            ] ),
            'timeout' => 20,
        ] );

        if ( is_wp_error( $resp ) ) return $resp;

        $http_code = wp_remote_retrieve_response_code( $resp );
        $raw_body  = wp_remote_retrieve_body( $resp );
        $body      = json_decode( $raw_body, true );

        if ( $http_code >= 400 ) {
            $err_msg = $body['detail'] ?? $raw_body;
            return new WP_Error( 'replicate', "Replicate lỗi {$http_code}: {$err_msg}" );
        }
        $poll_url = $body['urls']['get'] ?? '';
        if ( empty( $poll_url ) ) return new WP_Error( 'replicate', 'Replicate không trả về polling URL.' );

        return [ 'job_id' => $poll_url ];   // store the full poll URL as job_id
    }

    /* ── Replicate – Poll ────────────────────────────────────── */

    private function poll_replicate( $job_id ) {
        $api_key = get_option( 'wtd_replicate_key', '' );
        if ( empty( $api_key ) ) return new WP_Error( 'replicate', 'Thiếu API Token.' );

        // job_id is the full poll URL for Replicate
        $resp = wp_remote_get( $job_id, [
            'headers' => [ 'Authorization' => "Token $api_key" ],
            'timeout' => 10,
        ] );

        if ( is_wp_error( $resp ) ) return $resp;
        $body   = json_decode( wp_remote_retrieve_body( $resp ), true );
        $status = $body['status'] ?? 'unknown';

        if ( $status === 'succeeded' ) {
            $output = $body['output'] ?? [];
            $url    = is_array( $output ) ? ( $output[0] ?? '' ) : $output;
            if ( empty( $url ) ) return new WP_Error( 'replicate', 'Replicate hoàn thành nhưng không có URL ảnh.' );
            return [ 'status' => 'completed', 'image_url' => $url ];
        }
        if ( $status === 'failed' || $status === 'canceled' ) {
            return new WP_Error( 'replicate', 'Replicate thất bại: ' . ( $body['error'] ?? 'unknown' ) );
        }

        return [ 'status' => $status ];   // starting | processing
    }

    /* ── Temp photo cleanup ────────────────────────────────── */

    public function delete_temp_photo( $filepath ) {
        if ( $filepath && strpos( $filepath, 'wtd-temp' ) !== false && file_exists( $filepath ) ) {
            @unlink( $filepath );
        }
    }

    /* ── Admin ─────────────────────────────────────────────── */

    public function admin_menu() {
        add_options_page( 'Thử Đồ AI – Cài đặt', '✦ Thử Đồ AI', 'manage_options', 'woo-thu-do', [ $this, 'settings_page' ] );
    }

    public function admin_init() {
        foreach ( [ 'wtd_openai_key' => 'sanitize_text_field', 'wtd_model_text' => 'sanitize_key', 'wtd_btn_position' => 'sanitize_key', 'wtd_tryon_provider' => 'sanitize_key', 'wtd_fashn_key' => 'sanitize_text_field', 'wtd_replicate_key' => 'sanitize_text_field', 'wtd_removebg_key' => 'sanitize_text_field' ] as $k => $fn ) {
            register_setting( 'wtd_settings_group', $k, [ 'sanitize_callback' => $fn ] );
        }
    }

    public function settings_page() {
        $models = wtd_available_models(); ?>
        <div class="wrap">
            <h1>✦ Thử Đồ AI – Cài đặt</h1>
            <form method="post" action="options.php">
                <?php settings_fields( 'wtd_settings_group' ); ?>

                <h2 class="title">🔑 OpenAI API</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="wtd_openai_key">API Secret Key</label></th>
                        <td>
                            <input type="password" id="wtd_openai_key" name="wtd_openai_key"
                                value="<?php echo esc_attr( get_option('wtd_openai_key') ); ?>"
                                class="regular-text" autocomplete="new-password" placeholder="sk-..." />
                            <p class="description">Lấy tại <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com/api-keys</a></p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">🤖 Model AI Tư Vấn Size</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="wtd_model_text">Model GPT</label></th>
                        <td>
                            <select id="wtd_model_text" name="wtd_model_text">
                                <?php foreach ( $models['text'] as $val => $name ) : ?>
                                    <option value="<?php echo esc_attr($val); ?>" <?php selected( get_option('wtd_model_text','gpt-4o-mini'), $val ); ?>><?php echo esc_html($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Dùng để phân tích số đo và gợi ý size phù hợp.</p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">👗 Mặc Thử Online – Virtual Try-On API</h2>
                <p style="max-width:700px;color:#555;margin-bottom:16px">
                    Tính năng này ghép <strong>ảnh người thật</strong> (do khách tải lên) với <strong>ảnh sản phẩm thật</strong> (từ WooCommerce) — 
                    không tái tạo lại bằng AI. Cần đăng ký API riêng bên dưới.
                </p>
                <table class="form-table">
                    <!-- Provider selector -->
                    <tr>
                        <th><label>Provider</label></th>
                        <td>
                            <?php
                            $cur_provider = get_option( 'wtd_tryon_provider', 'fashn' );
                            foreach ( wtd_tryon_providers() as $val => $label ) : ?>
                                <label style="display:block;margin-bottom:10px;cursor:pointer">
                                    <input type="radio" name="wtd_tryon_provider" value="<?php echo esc_attr($val); ?>"
                                        <?php checked($cur_provider,$val); ?> class="wtd-provider-radio" />
                                    &nbsp;<strong><?php echo esc_html($label); ?></strong>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>

                    <!-- Fashn.ai key -->
                    <tr class="wtd-provider-row wtd-row-fashn" <?php echo $cur_provider !== 'fashn' ? 'style="display:none"' : ''; ?>>
                        <th><label for="wtd_fashn_key">Fashn.ai API Key</label></th>
                        <td>
                            <input type="password" id="wtd_fashn_key" name="wtd_fashn_key"
                                value="<?php echo esc_attr( get_option('wtd_fashn_key') ); ?>"
                                class="regular-text" autocomplete="new-password" placeholder="fa-..." />
                            <p class="description">
                                Đăng ký tại <a href="https://fashn.ai" target="_blank">fashn.ai</a> → Dashboard → API Keys.<br>
                                Miễn phí 50 credits khi đăng ký. ~$0.013/ảnh sau đó.
                            </p>
                        </td>
                    </tr>

                    <!-- Replicate key -->
                    <tr class="wtd-provider-row wtd-row-replicate" <?php echo $cur_provider !== 'replicate' ? 'style="display:none"' : ''; ?>>
                        <th><label for="wtd_replicate_key">Replicate API Token</label></th>
                        <td>
                            <input type="password" id="wtd_replicate_key" name="wtd_replicate_key"
                                value="<?php echo esc_attr( get_option('wtd_replicate_key') ); ?>"
                                class="regular-text" autocomplete="new-password" placeholder="r8_..." />
                            <p class="description">
                                Đăng ký tại <a href="https://replicate.com/account/api-tokens" target="_blank">replicate.com</a>.<br>
                                Dùng model <strong>IDM-VTON</strong> (mã nguồn mở). ~$0.008/ảnh.
                            </p>
                        </td>
                    </tr>
                </table>

                <script>
                document.querySelectorAll('.wtd-provider-radio').forEach(function(radio) {
                    radio.addEventListener('change', function() {
                        document.querySelectorAll('.wtd-provider-row').forEach(function(row) { row.style.display = 'none'; });
                        var sel = '.wtd-row-' + this.value;
                        var row = document.querySelector(sel);
                        if (row) row.style.display = '';
                    });
                });
                </script>

                <h2 class="title">📍 Vị trí hiển thị nút Thử Đồ</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="wtd_btn_position">Vị trí nút</label></th>
                        <td>
                            <?php
                            $cur_pos = get_option( 'wtd_btn_position', 'auto' );
                            $positions = [
                                'auto'          => '🤖 Tự động — thử nhiều vị trí, hiển thị ở chỗ đầu tiên có thể (khuyên dùng)',
                                'after_cart'    => '🛒 Sau nút Add-to-Cart — vị trí mặc định WooCommerce',
                                'after_meta'    => '🏷️ Sau thông tin sản phẩm (giá, SKU, danh mục)',
                                'after_summary' => '📄 Bên dưới toàn bộ summary sản phẩm',
                                'shortcode'     => '📌 Dùng shortcode [wtd_button] — tự đặt trong content/theme',
                            ];
                            foreach ( $positions as $val => $label ) : ?>
                                <label style="display:block;margin-bottom:8px;cursor:pointer">
                                    <input type="radio" name="wtd_btn_position" value="<?php echo esc_attr($val); ?>" <?php checked($cur_pos,$val); ?> />
                                    &nbsp;<?php echo esc_html($label); ?>
                                </label>
                            <?php endforeach; ?>
                            <p class="description" style="margin-top:8px;padding:10px;background:#fff8e1;border-left:3px solid #f59e0b;border-radius:4px">
                                ⚠️ <strong>Nếu theme của bạn tắt Add-to-Cart:</strong> chọn <strong>"Tự động"</strong> hoặc <strong>"Sau thông tin sản phẩm"</strong> để nút luôn hiển thị.
                            </p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">🖼 Xoá Nền Sản Phẩm (Remove.bg)</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="wtd_removebg_key">Remove.bg API Key</label></th>
                        <td>
                            <input type="password" id="wtd_removebg_key" name="wtd_removebg_key"
                                value="<?php echo esc_attr( get_option('wtd_removebg_key') ); ?>"
                                class="regular-text" autocomplete="new-password" placeholder="..." />
                            <p class="description">
                                Đăng ký tại <a href="https://www.remove.bg/api" target="_blank">remove.bg/api</a> — 50 ảnh/tháng miễn phí.<br>
                                Nếu có key, ảnh sản phẩm trong <strong>Phối Đồ</strong> sẽ được tự động xoá nền trắng trước khi ghép lên nhân vật.<br>
                                Nếu không có key, plugin dùng CSS <code>mix-blend-mode: multiply</code> (hoạt động tốt với nền trắng).
                            </p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">💰 Chi phí ước tính / lượt</h2>
                <table class="widefat striped" style="max-width:620px">
                    <thead><tr><th>Tính năng</th><th>API</th><th>Chi phí</th></tr></thead>
                    <tbody>
                        <tr><td>Tư vấn size</td><td>OpenAI GPT-4o Mini</td><td>~$0.001</td></tr>
                        <tr><td>🆕 Virtual Try-On (ghép ảnh)</td><td>Fashn.ai</td><td>~$0.013</td></tr>
                        <tr><td>🆕 Virtual Try-On (ghép ảnh)</td><td>Replicate IDM-VTON</td><td>~$0.008</td></tr>
                        <tr style="font-weight:700"><td>Tổng (Try-on + Size)</td><td>Fashn.ai</td><td>~$0.014/lượt</td></tr>
                    </tbody>
                </table>
                <p style="color:#666;font-size:13px;max-width:600px">
                    ✅ Giảm từ ~$0.046 → ~$0.014/lượt so với phiên bản cũ dùng DALL-E 3.<br>
                    ✅ Ảnh người dùng và sản phẩm được giữ nguyên 100%, không tái tạo.
                </p><br>

                <?php submit_button( '💾 Lưu cài đặt' ); ?>
            </form>

            <hr>
            <h2>📖 Cách cài size cho từng sản phẩm</h2>
            <ol>
                <li>Vào <strong>Products → Edit sản phẩm</strong></li>
                <li>Tìm meta box <strong>"✦ Thử Đồ AI – Bảng Size Sản Phẩm"</strong></li>
                <li>Chọn loại trang phục, thêm size, điền số đo từng size</li>
                <li>Dùng nút <strong>"Điền nhanh"</strong> để tự động điền chuẩn VN rồi chỉnh lại nếu cần</li>
                <li>Nhấn <strong>Update</strong> để lưu</li>
            </ol>
        </div>
        <?php
    }
}

new WooThuDo();
