<?php
/**
 * Lightweight regression tests for the CMS-independent extraction layer.
 * Run with: php tests/run-extraction-tests.php
 */
define('ABSPATH', __DIR__ . '/');

class WP_Error {
    private $message;
    public function __construct($code = '', $message = '') { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function esc_url_raw($url, $protocols = null) { return (string) $url; }
function wp_http_validate_url($url) { return (bool) filter_var($url, FILTER_VALIDATE_URL); }
function trailingslashit($value) { return rtrim($value, '/') . '/'; }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string) $value)); }
function wp_kses_post($value) { return (string) $value; }
function wp_generate_uuid4() { static $i = 0; return 'test-' . (++$i); }
function wc_format_decimal($value) { return number_format((float) $value, 2, '.', ''); }

require dirname(__DIR__) . '/includes/class-uap50-data.php';

function check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
        exit(1);
    }
    echo "PASS: " . $message . PHP_EOL;
}

$html = <<<'HTML'
<!doctype html>
<html>
<head>
<meta property="og:title" content="Demo Jacket">
<meta property="og:description" content="Short product summary">
<meta property="article:published_time" content="2026-10-15T12:30:00+03:00">
<script type="application/ld+json">
{
  "@context":"https://schema.org",
  "@graph":[
    {
      "@type":"Product",
      "name":"Demo Jacket",
      "description":"Full product description",
      "sku":"JKT-001",
      "brand":{"@type":"Brand","name":"UA Demo"},
      "image":["/media/jacket-main.jpg","/media/jacket-back.jpg"],
      "offers":{"@type":"Offer","price":"1234.56","priceCurrency":"UAH","availability":"https://schema.org/InStock","inventoryLevel":{"value":7}},
      "additionalProperty":[{"@type":"PropertyValue","name":"Material","value":"Cotton"}]
    },
    {
      "@type":"ProductGroup",
      "name":"Demo Jacket",
      "variesBy":["https://schema.org/color","https://schema.org/size"],
      "hasVariant":[
        {"@type":"Product","sku":"JKT-RED-M","color":"Red","size":"M","offers":{"price":"1234.56"}},
        {"@type":"Product","sku":"JKT-BLUE-L","color":"Blue","size":"L","offers":{"price":"1299.00"}}
      ]
    }
  ]
}
</script>
<script type="application/json">{"product":{"options":[{"name":"Color"},{"name":"Size"}],"variants":[{"sku":"JKT-YELLOW-S","option1":"Yellow","option2":"S","price":"1200.00"}]}}</script>
</head>
<body>
<main>
  <div class="product-gallery">
    <img src="/media/jacket-main.jpg" width="800" height="800">
    <img data-src="/media/jacket-detail.jpg" width="800" height="800">
  </div>
  <select name="attribute_pa_size"><option value="M">M</option><option value="L">L</option></select>
  <form class="variations_form" data-product_variations="[{&quot;attributes&quot;:{&quot;attribute_pa_color&quot;:&quot;Green&quot;,&quot;attribute_pa_size&quot;:&quot;S&quot;},&quot;sku&quot;:&quot;JKT-GREEN-S&quot;,&quot;display_price&quot;:1111,&quot;image&quot;:{&quot;src&quot;:&quot;/media/green.jpg&quot;}}]"></form>
  <div data-attribute="pa_color"><button data-value="Red">Red</button><button data-value="Blue">Blue</button></div>
  <a href="/category/jackets/">Jackets</a>
  <time datetime="2026-10-15T12:30:00+03:00">15 Oct 2026</time>
</main>
</body>
</html>
HTML;

$item = UAP50_Data::extract($html, 'https://example.test/products/demo-jacket/');
check(!is_wp_error($item), 'HTML page is parsed without a source-CMS dependency');
check($item['title'] === 'Demo Jacket', 'title is extracted from Open Graph metadata');
check($item['content_type'] === 'product', 'Schema.org Product type is normalized for the UI');
check($item['short_description'] === 'Short product summary', 'short description is extracted');
check($item['published_at'] === '2026-10-15T12:30:00+03:00', 'publication date is extracted');
check($item['price_currency'] === 'UAH', 'price currency is extracted from structured offers');
check($item['availability'] === 'instock', 'stock availability is extracted from structured offers');
check($item['stock_quantity'] === 7, 'inventory quantity is extracted from structured offers');
check(count($item['images']) >= 2, 'multiple gallery images are collected');
check(isset($item['attributes']['sku']) && in_array('JKT-001', $item['attributes']['sku'], true), 'SKU is extracted from JSON-LD');
check(isset($item['attributes']['brand']) && in_array('UA Demo', $item['attributes']['brand'], true), 'brand is extracted from JSON-LD');
check(isset($item['attributes']['size']) && in_array('M', $item['attributes']['size'], true), 'WooCommerce size option values are normalized');
check(isset($item['attributes']['color']) && in_array('Red', $item['attributes']['color'], true), 'swatch color values are extracted');
check(count($item['variations']) === 4, 'ProductGroup, WooCommerce and Shopify-style variants are extracted');
check(isset($item['attributes']['color']) && in_array('Green', $item['attributes']['color'], true), 'embedded variation attributes are merged into product attributes');
check(isset($item['attributes']['color']) && in_array('Yellow', $item['attributes']['color'], true), 'Shopify-style option names are normalized to standard attributes');
check(count($item['links']) === 1, 'internal source links are collected');
check(UAP50_Data::is_safe_remote_url('http://127.0.0.1/private') === false, 'private IPv4 destinations are rejected');
check(UAP50_Data::is_safe_remote_url('http://[::1]/private') === false, 'private IPv6 destinations are rejected');

$price = new ReflectionMethod('UAP50_Data', 'price');
$price->setAccessible(true);
check($price->invoke(null, '1.234,56 грн') === '1234.56', 'European thousands and decimal separators are normalized');
check($price->invoke(null, '1,234.56 USD') === '1234.56', 'US thousands and decimal separators are normalized');
check($price->invoke(null, '1 234,56') === '1234.56', 'space thousands separator is normalized');

echo "All extraction regression tests passed." . PHP_EOL;
