<?php
if (!defined('ABSPATH')) exit;

/**
 * Universal source adapter. Source HTML is parsed independently of the CMS
 * that generated it. Destination-specific code is kept in publish_woocommerce().
 */
final class UAP50_Data {
    private static function text($value) {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES, 'UTF-8')));
    }

    private static function absolute($value, $base) {
        $value = trim((string) $value);
        if ($value === '' || preg_match('#^(data|javascript|mailto):#i', $value)) return '';
        if (strpos($value, '//') === 0) return (wp_parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $value;
        if (preg_match('#^https?://#i', $value)) return esc_url_raw($value);
        $p = wp_parse_url($base);
        if (!$p || empty($p['host'])) return '';
        $origin = (isset($p['scheme']) ? $p['scheme'] : 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '');
        if (strpos($value, '/') === 0) return $origin . $value;
        return $origin . trailingslashit(dirname(isset($p['path']) ? $p['path'] : '/')) . $value;
    }

    private static function add_value(&$attrs, $name, $value) {
        $name = sanitize_text_field((string) $name);
        $name_key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $name));
        $standard_names = array('color'=>'color','colour'=>'color','size'=>'size','material'=>'material','brand'=>'brand','sku'=>'sku','gtin'=>'gtin','gtin13'=>'gtin13','mpn'=>'mpn','model'=>'model');
        if (isset($standard_names[$name_key])) $name = $standard_names[$name_key];
        $value = self::text($value);
        if ($name === '' || $value === '') return;
        if (!isset($attrs[$name])) $attrs[$name] = array();
        foreach (preg_split('/\s*[|;,]\s*/u', $value) as $part) {
            $part = sanitize_text_field($part);
            if ($part !== '' && !in_array($part, $attrs[$name], true)) $attrs[$name][] = $part;
        }
    }

    private static function css_xpath($selector) {
        $selector = trim((string)$selector);
        if ($selector === '' || strpos($selector, ',') !== false || strpos($selector, ':') !== false) return '';
        $parts = preg_split('/\s+/', $selector);
        $path = '';
        foreach ($parts as $part) {
            if (!preg_match('/^([a-zA-Z][\w-]*)?(?:#([\w-]+))?((?:\.[\w-]+)*)$/', $part, $m)) return '';
            $step = '//' . (!empty($m[1]) ? $m[1] : '*');
            if (!empty($m[2])) $step .= '[@id="' . esc_attr($m[2]) . '"]';
            if (!empty($m[3])) {
                preg_match_all('/\.([\w-]+)/', $m[3], $classes);
                foreach ($classes[1] as $class) $step .= '[contains(concat(" ",normalize-space(@class)," ")," ' . esc_attr($class) . ' ")]';
            }
            $path .= $step;
        }
        return $path;
    }

    private static function json_nodes($value, &$out) {
        if (!is_array($value)) return;
        if (isset($value['@graph']) && is_array($value['@graph'])) foreach ($value['@graph'] as $v) self::json_nodes($v, $out);
        if (isset($value['@type'])) $out[] = $value;
        foreach ($value as $k => $v) if (is_array($v) && $k !== '@graph') self::json_nodes($v, $out);
    }

    private static function image_from_node($node, $base) {
        if ($node instanceof DOMAttr) $raw = $node->value;
        elseif ($node instanceof DOMElement) {
            $raw = $node->getAttribute('data-zoom-image') ?: $node->getAttribute('data-large_image') ?: $node->getAttribute('data-src') ?: $node->getAttribute('data-lazy-src') ?: $node->getAttribute('data-original') ?: $node->getAttribute('src');
            if (!$raw && $node->tagName === 'a') $raw = $node->getAttribute('href');
            if (!$raw && ($node->tagName === 'source' || $node->tagName === 'img')) $raw = $node->getAttribute('srcset');
        } else $raw = '';
        if (strpos($raw, ',') !== false) $raw = trim(explode(',', $raw)[0]);
        if (strpos($raw, ' ') !== false) $raw = trim(explode(' ', $raw)[0]);
        return self::absolute($raw, $base);
    }

    /**
     * Read embedded variant JSON used by WooCommerce, Shopify and similar stores.
     * This supplements Schema.org ProductGroup data when the source exposes it.
     */
    private static function collect_embedded_variants($value, &$variants, &$attrs, $depth = 0) {
        if (!is_array($value) || $depth > 8 || count($variants) >= 200) return;
        $option_names = array();
        if (!empty($value['options']) && is_array($value['options'])) {
            foreach ($value['options'] as $index => $option) {
                if (is_array($option)) $option_names[$index] = isset($option['name']) ? self::text($option['name']) : (isset($option['label']) ? self::text($option['label']) : 'Option ' . ($index + 1));
                elseif (is_scalar($option)) $option_names[$index] = self::text($option);
            }
        }
        if (!empty($value['variants']) && is_array($value['variants'])) {
            foreach ($value['variants'] as $variant) {
                if (!is_array($variant) || count($variants) >= 200) continue;
                $variant_attrs = array();
                if (!empty($variant['attributes']) && is_array($variant['attributes'])) {
                    foreach ($variant['attributes'] as $key => $attribute_value) {
                        if (is_array($attribute_value)) {
                            $key = isset($attribute_value['name']) ? $attribute_value['name'] : $key;
                            $attribute_value = isset($attribute_value['option']) ? $attribute_value['option'] : (isset($attribute_value['value']) ? $attribute_value['value'] : '');
                        }
                        if (!is_scalar($attribute_value)) continue;
                        $label = preg_replace('/^(?:attribute_|pa_)+/i', '', self::text($key));
                        $value_text = self::text($attribute_value);
                        if ($label !== '' && $value_text !== '') $variant_attrs[$label] = $value_text;
                    }
                }
                if (!$variant_attrs && !empty($variant['options']) && is_array($variant['options'])) {
                    foreach ($variant['options'] as $index => $option_value) {
                        $label = isset($option_names[$index]) ? $option_names[$index] : 'Option ' . ($index + 1);
                        if (is_scalar($option_value) && self::text($option_value) !== '') $variant_attrs[$label] = self::text($option_value);
                    }
                }
                if (!$variant_attrs) {
                    for ($i = 1; $i <= 3; $i++) {
                        $option_value = isset($variant['option' . $i]) ? self::text($variant['option' . $i]) : '';
                        if ($option_value === '' || strtolower($option_value) === 'default title') continue;
                        $label = isset($option_names[$i - 1]) && $option_names[$i - 1] !== '' ? $option_names[$i - 1] : 'Option ' . $i;
                        $variant_attrs[$label] = $option_value;
                    }
                }
                if (!$variant_attrs) continue;
                foreach ($variant_attrs as $name => $variant_value) self::add_value($attrs, $name, $variant_value);
                $offer_price = isset($variant['display_price']) ? $variant['display_price'] : (isset($variant['price']) ? $variant['price'] : (isset($variant['regular_price']) ? $variant['regular_price'] : ''));
                $image = '';
                if (isset($variant['image'])) {
                    if (is_array($variant['image'])) $image = isset($variant['image']['full_src']) ? $variant['image']['full_src'] : (isset($variant['image']['src']) ? $variant['image']['src'] : (isset($variant['image']['url']) ? $variant['image']['url'] : ''));
                    elseif (is_scalar($variant['image'])) $image = (string) $variant['image'];
                }
                if (!$image && isset($variant['featured_image'])) {
                    $image = is_array($variant['featured_image']) ? (isset($variant['featured_image']['src']) ? $variant['featured_image']['src'] : '') : (is_scalar($variant['featured_image']) ? (string) $variant['featured_image'] : '');
                }
                $record = array(
                    'attributes' => $variant_attrs,
                    'sku' => isset($variant['sku']) ? self::text($variant['sku']) : '',
                    'price' => is_scalar($offer_price) ? self::text($offer_price) : '',
                    'image' => $image
                );
                $fingerprint = sha1(serialize($record));
                $exists = false;
                foreach ($variants as $existing_variant) if (sha1(serialize($existing_variant)) === $fingerprint) { $exists = true; break; }
                if (!$exists) $variants[] = $record;
            }
        }
        foreach ($value as $key => $child) {
            if ($key === 'variants' || !is_array($child)) continue;
            self::collect_embedded_variants($child, $variants, $attrs, $depth + 1);
        }
    }

    public static function extract($html, $url, $selectors = array()) {
        $old = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $ok = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        if (!$ok) return new WP_Error('uap_html', 'Не вдалося розібрати HTML.');
        $xp = new DOMXPath($dom);
        $json = array();
        foreach ($xp->query('//script[@type="application/ld+json"]') as $script) {
            $decoded = json_decode(trim($script->textContent), true);
            if (is_array($decoded)) self::json_nodes($decoded, $json);
        }
        $product = array(); $product_group = array(); $article = array();
        foreach ($json as $node) {
            $types = (array) (isset($node['@type']) ? $node['@type'] : array());
            if (!$product && in_array('Product', $types, true)) $product = $node;
            if (!$product_group && in_array('ProductGroup', $types, true)) $product_group = $node;
            if (!$article && array_intersect($types, array('Article','NewsArticle','BlogPosting'))) $article = $node;
        }
        $structured = $product ?: ($product_group ?: $article);
        $get = function($key, $queries) use ($xp, $selectors) {
            if (!empty($selectors[$key])) {
                $selector_xpath = self::css_xpath($selectors[$key]);
                if ($selector_xpath) {
                    $selected = @$xp->query($selector_xpath)->item(0);
                    if ($selected) return self::text($selected instanceof DOMAttr ? $selected->value : ($selected instanceof DOMElement && $selected->hasAttribute('content') ? $selected->getAttribute('content') : $selected->textContent));
                }
            }
            foreach ($queries as $query) {
                $n = @$xp->query($query)->item(0);
                if ($n) return self::text($n instanceof DOMAttr ? $n->value : ($n instanceof DOMElement && $n->hasAttribute('content') ? $n->getAttribute('content') : $n->textContent));
            }
            return '';
        };
        $title = $get('title', array('//meta[@property="og:title"]/@content','//*[@itemprop="name"]','//h1','//meta[@name="twitter:title"]/@content','//title'));
        if (!$title) $title = self::text(isset($structured['name']) ? $structured['name'] : (isset($structured['headline']) ? $structured['headline'] : ''));
        $description = $get('description', array('//meta[@property="og:description"]/@content','//meta[translate(@name,"DESCRIPTION","description")="description"]/@content','//*[@itemprop="description"]','//article','//main'));
        if (!$description && !empty($structured['description'])) $description = self::text($structured['description']);
        $short_description = $get('short_description', array('//meta[@property="og:description"]/@content','//meta[translate(@name,"DESCRIPTION","description")="description"]/@content','//*[@itemprop="description"]'));
        if (!$short_description && $description) $short_description = function_exists('mb_substr') ? mb_substr($description, 0, 320) : substr($description, 0, 320);
        $published_at = $get('published_at', array('//meta[@property="article:published_time"]/@content','//meta[@name="date"]/@content','//time[@datetime]/@datetime','//time[@content]/@content'));
        if (!$published_at && !empty($structured['datePublished'])) $published_at = self::text($structured['datePublished']);
        $price = $get('price', array('//*[@itemprop="price"]/@content','//*[@itemprop="price"]','//meta[@property="product:price:amount"]/@content','//*[contains(translate(@class,"PRICE","price"),"price")]'));
        $offers = isset($structured['offers']) ? $structured['offers'] : array();
        $primary_offer = isset($offers[0]) ? $offers[0] : $offers;
        $price_currency = is_array($primary_offer) && !empty($primary_offer['priceCurrency']) ? sanitize_text_field($primary_offer['priceCurrency']) : '';
        $availability_raw = $get('availability', array('//*[@itemprop="availability"]/@href','//*[@itemprop="availability"]/@content','//link[@itemprop="availability"]/@href'));
        if (!$availability_raw && is_array($primary_offer) && !empty($primary_offer['availability'])) $availability_raw = self::text($primary_offer['availability']);
        $availability = '';
        if (stripos($availability_raw, 'InStock') !== false || stripos($availability_raw, 'LimitedAvailability') !== false) $availability = 'instock';
        elseif (stripos($availability_raw, 'OutOfStock') !== false || stripos($availability_raw, 'SoldOut') !== false) $availability = 'outofstock';
        $stock_raw = $get('stock_quantity', array('//*[@itemprop="inventoryLevel"]/@content','//*[@itemprop="inventoryLevel"]','//*[@itemprop="quantity"]/@content'));
        if ($stock_raw === '' && is_array($primary_offer) && isset($primary_offer['inventoryLevel'])) {
            $stock_value = $primary_offer['inventoryLevel'];
            $stock_raw = is_array($stock_value) ? (isset($stock_value['value']) ? $stock_value['value'] : '') : $stock_value;
        }
        $stock_quantity = is_numeric($stock_raw) ? max(0, (int) $stock_raw) : '';
        if (!$price && $offers) {
            $offer = isset($offers[0]) ? $offers[0] : $offers;
            if (is_array($offer) && isset($offer['price'])) $price = self::text($offer['price'] . (!empty($offer['priceCurrency']) ? ' ' . $offer['priceCurrency'] : ''));
        }
        if ($price_currency === '') {
            $price_text = html_entity_decode(wp_strip_all_tags((string) $price), ENT_QUOTES, 'UTF-8');
            if (preg_match('/\\b(UAH|USD|EUR|GBP|PLN|CHF|JPY|KZT|MDL|BYN)\\b/i', $price_text, $currency_match)) $price_currency = strtoupper($currency_match[1]);
            elseif (strpos($price_text, 'грн') !== false || strpos($price_text, '₴') !== false) $price_currency = 'UAH';
            elseif (strpos($price_text, '
        $add_image = function($raw) use (&$images, $url) {
            $image = self::absolute($raw, $url);
            if ($image && !in_array($image, $images, true) && count($images) < 50) $images[] = $image;
        };
        if (!empty($structured['image'])) foreach ((array) $structured['image'] as $im) {
            if (is_array($im)) $im = isset($im['url']) ? $im['url'] : (isset($im['contentUrl']) ? $im['contentUrl'] : '');
            $add_image($im);
        }
        foreach ($xp->query('//meta[@property="og:image" or @name="twitter:image"]/@content | //meta[@property="og:image:secure_url"]/@content') as $node) $add_image(self::image_from_node($node, $url));
        // Prefer actual product/article gallery containers over unrelated header/footer images.
        $gallery_query = '//*[contains(translate(@class,"GALLERY","gallery"),"gallery") or contains(translate(@id,"GALLERY","gallery"),"gallery") or contains(translate(@class,"PRODUCT-IMAGES","product-images"),"product-images") or contains(translate(@class,"PRODUCT-THUMBNAILS","product-thumbnails"),"product-thumbnails")]//img[@src or @srcset or @data-src or @data-lazy-src or @data-original or @data-large_image] | //a[contains(translate(@class,"GALLERY","gallery"),"gallery")][@href]';
        foreach ($xp->query($gallery_query) as $node) $add_image(self::image_from_node($node, $url));
        foreach ($xp->query('//*[@itemprop="image"] | //main//img[@src or @srcset or @data-src or @data-lazy-src or @data-original] | //article//img[@src or @srcset or @data-src or @data-lazy-src or @data-original] | //picture/source[@srcset]') as $node) $add_image(self::image_from_node($node, $url));
        if (count($images) < 2) {
            foreach ($xp->query('//img[@src or @data-src or @data-lazy-src or @data-original][not(ancestor::header or ancestor::footer or ancestor::nav)]') as $node) {
                if ($node instanceof DOMElement) {
                    $w = (int)$node->getAttribute('width'); $h = (int)$node->getAttribute('height');
                    if (($w && $w < 80) || ($h && $h < 80)) continue;
                }
                $add_image(self::image_from_node($node, $url));
                if (count($images) >= 20) break;
            }
        }
        if (!empty($selectors['image'])) {
            $image_xpath = self::css_xpath($selectors['image']);
            if ($image_xpath) foreach (@$xp->query($image_xpath) as $node) $add_image(self::image_from_node($node, $url));
        }
        $attrs = array();
        if (!empty($structured['sku'])) self::add_value($attrs, 'sku', $structured['sku']);
        if (!empty($structured['mpn'])) self::add_value($attrs, 'mpn', $structured['mpn']);
        if (!empty($structured['brand'])) {
            $brand = is_array($structured['brand']) && isset($structured['brand']['name']) ? $structured['brand']['name'] : $structured['brand'];
            if (is_scalar($brand)) self::add_value($attrs, 'brand', $brand);
        }
        foreach (array('brand'=>'brand','sku'=>'sku','color'=>'color','size'=>'size','material'=>'material','attribute'=>'характеристика') as $field=>$label) {
            if (empty($selectors[$field])) continue;
            $selector_xpath = self::css_xpath($selectors[$field]);
            if (!$selector_xpath) continue;
            foreach (@$xp->query($selector_xpath) as $selected_node) {
                $selected_value = $selected_node instanceof DOMElement
                    ? ($selected_node->getAttribute('content') ?: $selected_node->getAttribute('data-value') ?: $selected_node->getAttribute('aria-label') ?: $selected_node->getAttribute('title') ?: $selected_node->textContent)
                    : $selected_node->nodeValue;
                self::add_value($attrs, $label, $selected_value);
            }
        }
        foreach (array('sku'=>'sku','brand'=>'brand','color'=>'color','size'=>'size','material'=>'material','gtin13'=>'gtin13','mpn'=>'mpn','model'=>'model') as $prop=>$label) {
            foreach ($xp->query('//*[@itemprop="' . $prop . '"]') as $node) self::add_value($attrs, $label, $node->getAttribute('content') ?: $node->textContent);
            if (isset($structured[$prop])) {
                $v = $structured[$prop];
                if (is_array($v) && isset($v['name'])) $v = $v['name'];
                if (is_scalar($v)) self::add_value($attrs, $label, $v);
            }
        }
        if (!empty($structured['additionalProperty']) && is_array($structured['additionalProperty'])) {
            foreach ($structured['additionalProperty'] as $prop) if (is_array($prop)) self::add_value($attrs, isset($prop['name']) ? $prop['name'] : 'Характеристика', isset($prop['value']) ? $prop['value'] : '');
        }
        // Read all values from native selectors, swatches and labeled option groups.
        foreach ($xp->query('//select[@name or @id]') as $select) {
            $label = self::text($select->getAttribute('aria-label') ?: $select->getAttribute('name') ?: $select->getAttribute('id'));
            $label = preg_replace('/^(?:attribute_|pa_)+/i', '', $label);
            if ($label === '') continue;
            foreach ($xp->query('.//option[@value and not(@disabled)]', $select) as $option) {
                $v = self::text($option->getAttribute('data-value') ?: $option->getAttribute('value') ?: $option->textContent);
                if ($v !== '' && !preg_match('/^(choose|select|оберіть|виберіть|select an option)/iu', $v)) self::add_value($attrs, $label, $v);
            }
        }
        foreach ($xp->query('//*[@data-attribute or @data-attribute_name or @data-option or @data-value or @aria-label][self::button or self::a or self::li or self::span or self::div]') as $node) {
            $label = $node->getAttribute('data-attribute') ?: $node->getAttribute('data-attribute_name');
            if (!$label) {
                $context = $node->parentNode;
                $label = $context instanceof DOMElement ? ($context->getAttribute('data-attribute') ?: $context->getAttribute('data-attribute_name') ?: $context->getAttribute('aria-label')) : '';
            }
            if (!$label) continue;
            $value = $node->getAttribute('data-value') ?: $node->getAttribute('data-option') ?: $node->getAttribute('aria-label') ?: $node->getAttribute('title') ?: $node->textContent;
            self::add_value($attrs, preg_replace('/^(?:attribute_|pa_)+/i', '', $label), $value);
        }
        $variants = array();
        $variant_nodes = array();
        if (!empty($product_group['hasVariant'])) $variant_nodes = (array) $product_group['hasVariant'];
        if (!empty($product_group['variesBy'])) foreach ((array) $product_group['variesBy'] as $by) self::add_value($attrs, 'Варіант', $by);
        foreach ($variant_nodes as $variant) {
            if (!is_array($variant)) continue;
            $va = array();
            foreach (array('color'=>'color','size'=>'size','material'=>'material') as $k=>$label) if (!empty($variant[$k])) { self::add_value($attrs, $label, is_array($variant[$k]) && isset($variant[$k]['name']) ? $variant[$k]['name'] : $variant[$k]); $va[$label] = is_array($variant[$k]) && isset($variant[$k]['name']) ? self::text($variant[$k]['name']) : self::text($variant[$k]); }
            if (!empty($variant['additionalProperty']) && is_array($variant['additionalProperty'])) {
                foreach ($variant['additionalProperty'] as $prop) {
                    if (is_array($prop) && !empty($prop['name']) && isset($prop['value'])) {
                        self::add_value($attrs, $prop['name'], $prop['value']);
                        $va[sanitize_key($prop['name'])] = self::text($prop['value']);
                    }
                }
            }
            $vo = isset($variant['offers']) ? $variant['offers'] : array();
            if (isset($vo[0])) $vo = $vo[0];
            $variant_image = isset($variant['image']) ? $variant['image'] : '';
            if (is_array($variant_image)) $variant_image = isset($variant_image['url']) ? $variant_image['url'] : reset($variant_image);
            $variants[] = array('attributes'=>$va,'sku'=>isset($variant['sku']) ? self::text($variant['sku']) : '', 'price'=>is_array($vo) && isset($vo['price']) ? self::text($vo['price']) : '', 'image'=>$variant_image);
        }
        // WooCommerce commonly embeds the complete variation matrix in a data attribute.
        foreach ($xp->query('//*[@data-product_variations or @data-product-variations]') as $variation_node) {
            $raw_variations = $variation_node->getAttribute('data-product_variations') ?: $variation_node->getAttribute('data-product-variations');
            $decoded_variations = json_decode(html_entity_decode($raw_variations, ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded_variations)) self::collect_embedded_variants(array('variants' => $decoded_variations), $variants, $attrs);
        }
        // Shopify and other storefronts expose product JSON in application/json scripts.
        foreach ($xp->query('//script[@type="application/json"]') as $json_script) {
            $embedded = json_decode(trim($json_script->textContent), true);
            if (is_array($embedded)) self::collect_embedded_variants($embedded, $variants, $attrs);
        }
        $categories = array();
        foreach ($xp->query('//*[@itemprop="category"] | //meta[@property="article:section"]/@content') as $n) {
            $v = self::text($n instanceof DOMAttr ? $n->value : $n->textContent);
            if ($v && !in_array($v, $categories, true)) $categories[] = sanitize_text_field($v);
            if (count($categories) >= 20) break;
        }
        $tags = array();
        foreach ($xp->query('//*[@rel="tag"] | //meta[@property="article:tag"]/@content') as $n) {
            $v = self::text($n instanceof DOMAttr ? $n->value : $n->textContent);
            if ($v && !in_array($v, $tags, true)) $tags[] = sanitize_text_field($v);
            if (count($tags) >= 40) break;
        }
        $canonical = $xp->query('//link[@rel="canonical"]/@href')->item(0);
        $source = $canonical ? self::absolute($canonical->nodeValue, $url) : $url;
        $links = array();
        foreach ($xp->query('//a[@href]/@href') as $linkNode) {
            $link = self::absolute($linkNode->nodeValue, $url);
            if ($link && wp_parse_url($link, PHP_URL_HOST) === wp_parse_url($url, PHP_URL_HOST) && !in_array($link, $links, true)) $links[] = esc_url_raw($link);
            if (count($links) >= 80) break;
        }
        return array(
            'id'=>wp_generate_uuid4(), 'source_url'=>esc_url_raw($source), 'title'=>sanitize_text_field($title),
            'description'=>wp_kses_post($description), 'short_description'=>wp_kses_post($short_description), 'published_at'=>sanitize_text_field($published_at), 'price'=>sanitize_text_field($price), 'price_currency'=>$price_currency, 'availability'=>$availability, 'stock_quantity'=>$stock_quantity,
            'images'=>array_values(array_unique($images)), 'attributes'=>$attrs, 'variations'=>$variants,
            'categories'=>$categories, 'tags'=>$tags, 'links'=>$links,
            'content_type'=>!empty($structured['@type']) ? sanitize_key(is_array($structured['@type']) ? reset($structured['@type']) : $structured['@type']) : 'page'
        );
    }

    /**
     * Reject local/private/reserved destinations for source requests and image imports.
     * Every DNS answer is checked so a mixed public/private DNS response is not accepted.
     */
    public static function is_safe_remote_url($url) {
        $url = esc_url_raw((string) $url, array('http', 'https'));
        if (!$url || !wp_http_validate_url($url)) return false;
        $host = strtolower(trim((string) wp_parse_url($url, PHP_URL_HOST), '[]'));
        if (!$host || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -10) === '.localhost') return false;
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($host, FILTER_VALIDATE_IP)) return filter_var($host, FILTER_VALIDATE_IP, $flags) !== false;
        $addresses = array();
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) $addresses[] = $record['ip'];
                    if (!empty($record['ipv6'])) $addresses[] = $record['ipv6'];
                }
            }
        }
        if (!$addresses) {
            $ipv4 = gethostbyname($host);
            if ($ipv4 !== $host) $addresses[] = $ipv4;
        }
        if (!$addresses) return false;
        foreach (array_unique($addresses) as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, $flags)) return false;
        }
        return true;
    }

    private static function safe_remote_image($url) {
        return self::is_safe_remote_url($url);
    }

    private static function sideload($url, $post_id) {
        if (!self::safe_remote_image($url)) return 0;
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $id = media_sideload_image(esc_url_raw($url), $post_id, null, 'id');
        return is_wp_error($id) ? 0 : (int) $id;
    }

    private static function price($raw) {
        $value = html_entity_decode(wp_strip_all_tags((string) $raw), ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/[^0-9,.\\-]/u', '', $value);
        if ($value === '' || $value === '-') return '';
        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');
        if ($comma !== false && $dot !== false) {
            if ($comma > $dot) {
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif ($comma !== false) {
            $parts = explode(',', $value);
            if (count($parts) === 2 && strlen(end($parts)) <= 2) $value = str_replace(',', '.', $value);
            else $value = str_replace(',', '', $value);
        } elseif ($dot !== false && substr_count($value, '.') > 1) {
            $parts = explode('.', $value);
            $decimal = array_pop($parts);
            $value = implode('', $parts) . (strlen($decimal) <= 2 ? '.' . $decimal : $decimal);
        }
        return is_numeric($value) ? wc_format_decimal($value) : '';
    }
    public static function publish_woocommerce($item, $status) {
        if (!class_exists('WooCommerce')) return new WP_Error('uap_wc', 'WooCommerce не активований.');
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        $source_currency = !empty($item['price_currency']) ? strtoupper(sanitize_text_field($item['price_currency'])) : '';
        $store_currency = function_exists('get_woocommerce_currency') ? strtoupper(get_woocommerce_currency()) : '';
        if ($source_currency && $store_currency && $source_currency !== $store_currency) return new WP_Error('uap_currency_mismatch', 'Валюта джерела (' . $source_currency . ') не збігається з валютою магазину (' . $store_currency . '). Змініть ціну та валюту вручну перед публікацією.');
        $existing = get_posts(array('post_type'=>'product','post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
        if ($existing) return array('duplicate'=>true,'id'=>(int)$existing[0]);
        $attributes = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
        $variations = isset($item['variations']) && is_array($item['variations']) ? $item['variations'] : array();
        $is_variable = count($variations) > 0;
        $product = $is_variable ? new WC_Product_Variable() : new WC_Product_Simple();
        $product->set_name(sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви'));
        $product->set_status($status);
        $product->set_description(wp_kses_post(isset($item['description']) ? $item['description'] : ''));
        if (method_exists($product, 'set_short_description')) $product->set_short_description(wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''));
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $product->set_date_created(gmdate('Y-m-d H:i:s', strtotime($item['published_at'])));
        $price = self::price(isset($item['price']) ? $item['price'] : '');
        if (!$is_variable && $price !== '') $product->set_regular_price($price);
        if (isset($item['availability']) && in_array($item['availability'], array('instock', 'outofstock'), true)) $product->set_stock_status($item['availability']);
        if (isset($item['stock_quantity']) && $item['stock_quantity'] !== '' && is_numeric($item['stock_quantity'])) { $product->set_manage_stock(true); $product->set_stock_quantity(max(0, (int) $item['stock_quantity'])); }
        $product->update_meta_data('_uap50_source_url', $source);
        $variation_attribute_keys = array();
        foreach ($variations as $variant_row) if (!empty($variant_row['attributes']) && is_array($variant_row['attributes'])) foreach (array_keys($variant_row['attributes']) as $variant_key) $variation_attribute_keys[] = sanitize_title($variant_key);
        $variation_attribute_keys = array_values(array_unique($variation_attribute_keys));
        $wc_attributes = array(); $position = 0;
        foreach ($attributes as $name=>$values) {
            if (strtolower($name) === 'sku') continue;
            $values = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array)$values))));
            if (!$values) continue;
            $a = new WC_Product_Attribute();
            $a->set_id(0); $a->set_name(sanitize_text_field($name)); $a->set_options($values);
            $a->set_position($position++); $a->set_visible(true); $a->set_variation($is_variable && in_array(sanitize_title($name), $variation_attribute_keys, true));
            $wc_attributes[] = $a;
            $product->update_meta_data('uap50_' . sanitize_key($name), implode(' | ', $values));
        }
        if ($wc_attributes) $product->set_attributes($wc_attributes);
        if (!empty($attributes['sku'][0]) && !wc_get_product_id_by_sku($attributes['sku'][0])) $product->set_sku(sanitize_text_field($attributes['sku'][0]));
        if (!empty($item['categories'])) {
            $ids = array();
            foreach ((array)$item['categories'] as $name) {
                $term = term_exists($name, 'product_cat');
                if (!$term) $term = wp_insert_term($name, 'product_cat');
                if (!is_wp_error($term)) $ids[] = (int)(is_array($term) ? $term['term_id'] : $term);
            }
            if ($ids) $product->set_category_ids(array_values(array_unique($ids)));
        }
        try { $id = $product->save(); } catch (Throwable $e) { return new WP_Error('uap_product_save', 'WooCommerce не зберіг товар: ' . $e->getMessage()); }
        if (!$id) return new WP_Error('uap_product', 'Не вдалося створити товар.');
        if (!empty($item['tags'])) wp_set_object_terms($id, array_map('sanitize_text_field',(array)$item['tags']), 'product_tag', false);
        $gallery_ids = array();
        foreach (array_slice(array_values(array_unique((array)(isset($item['images'])?$item['images']:array()))), 0, 30) as $image_url) {
            $attachment = self::sideload($image_url, $id);
            if ($attachment) $gallery_ids[] = $attachment;
        }
        $image_count = count($gallery_ids);
        if ($gallery_ids) {
            set_post_thumbnail($id, array_shift($gallery_ids));
            if ($gallery_ids) update_post_meta($id, '_product_image_gallery', implode(',', $gallery_ids));
        }
        $saved_variations = 0;
        $variation_errors = array();
        if ($is_variable) {
            foreach ($variations as $variant) {
                if (!is_array($variant) || empty($variant['attributes'])) continue;
                $variation = new WC_Product_Variation();
                $variation->set_parent_id($id);
                $variation->set_status($status === 'publish' ? 'publish' : 'private');
                $vattrs = array();
                foreach ((array)$variant['attributes'] as $key=>$value) $vattrs[sanitize_title($key)] = sanitize_text_field($value);
                $variation->set_attributes($vattrs);
                $vp = self::price(isset($variant['price']) ? $variant['price'] : '');
                if ($vp !== '') $variation->set_regular_price($vp);
                if (!empty($variant['sku']) && !wc_get_product_id_by_sku($variant['sku'])) $variation->set_sku(sanitize_text_field($variant['sku']));
                if (!empty($variant['image'])) {
                    $vid = self::sideload(self::absolute($variant['image'], $source), $id);
                    if ($vid) $variation->set_image_id($vid);
                }
                try { $variation_id = $variation->save(); if ($variation_id) $saved_variations++; }
                catch (Throwable $e) { $variation_errors[] = $e->getMessage(); }
            }
            WC_Product_Variable::sync($id);
        }
        return array('id'=>(int)$id,'title'=>$product->get_name(),'images'=>$image_count,'variations'=>$saved_variations,'variation_errors'=>$variation_errors,'duplicate'=>false);
    }
}
) !== false) $price_currency = 'USD';
            elseif (strpos($price_text, '€') !== false) $price_currency = 'EUR';
            elseif (strpos($price_text, '£') !== false) $price_currency = 'GBP';
        }
        $images = array();
        $add_image = function($raw) use (&$images, $url) {
            $image = self::absolute($raw, $url);
            if ($image && !in_array($image, $images, true) && count($images) < 50) $images[] = $image;
        };
        if (!empty($structured['image'])) foreach ((array) $structured['image'] as $im) {
            if (is_array($im)) $im = isset($im['url']) ? $im['url'] : (isset($im['contentUrl']) ? $im['contentUrl'] : '');
            $add_image($im);
        }
        foreach ($xp->query('//meta[@property="og:image" or @name="twitter:image"]/@content | //meta[@property="og:image:secure_url"]/@content') as $node) $add_image(self::image_from_node($node, $url));
        // Prefer actual product/article gallery containers over unrelated header/footer images.
        $gallery_query = '//*[contains(translate(@class,"GALLERY","gallery"),"gallery") or contains(translate(@id,"GALLERY","gallery"),"gallery") or contains(translate(@class,"PRODUCT-IMAGES","product-images"),"product-images") or contains(translate(@class,"PRODUCT-THUMBNAILS","product-thumbnails"),"product-thumbnails")]//img[@src or @srcset or @data-src or @data-lazy-src or @data-original or @data-large_image] | //a[contains(translate(@class,"GALLERY","gallery"),"gallery")][@href]';
        foreach ($xp->query($gallery_query) as $node) $add_image(self::image_from_node($node, $url));
        foreach ($xp->query('//*[@itemprop="image"] | //main//img[@src or @srcset or @data-src or @data-lazy-src or @data-original] | //article//img[@src or @srcset or @data-src or @data-lazy-src or @data-original] | //picture/source[@srcset]') as $node) $add_image(self::image_from_node($node, $url));
        if (count($images) < 2) {
            foreach ($xp->query('//img[@src or @data-src or @data-lazy-src or @data-original][not(ancestor::header or ancestor::footer or ancestor::nav)]') as $node) {
                if ($node instanceof DOMElement) {
                    $w = (int)$node->getAttribute('width'); $h = (int)$node->getAttribute('height');
                    if (($w && $w < 80) || ($h && $h < 80)) continue;
                }
                $add_image(self::image_from_node($node, $url));
                if (count($images) >= 20) break;
            }
        }
        if (!empty($selectors['image'])) {
            $image_xpath = self::css_xpath($selectors['image']);
            if ($image_xpath) foreach (@$xp->query($image_xpath) as $node) $add_image(self::image_from_node($node, $url));
        }
        $attrs = array();
        if (!empty($structured['sku'])) self::add_value($attrs, 'sku', $structured['sku']);
        if (!empty($structured['mpn'])) self::add_value($attrs, 'mpn', $structured['mpn']);
        if (!empty($structured['brand'])) {
            $brand = is_array($structured['brand']) && isset($structured['brand']['name']) ? $structured['brand']['name'] : $structured['brand'];
            if (is_scalar($brand)) self::add_value($attrs, 'brand', $brand);
        }
        foreach (array('brand'=>'brand','sku'=>'sku','color'=>'color','size'=>'size','material'=>'material','attribute'=>'характеристика') as $field=>$label) {
            if (empty($selectors[$field])) continue;
            $selector_xpath = self::css_xpath($selectors[$field]);
            if (!$selector_xpath) continue;
            foreach (@$xp->query($selector_xpath) as $selected_node) {
                $selected_value = $selected_node instanceof DOMElement
                    ? ($selected_node->getAttribute('content') ?: $selected_node->getAttribute('data-value') ?: $selected_node->getAttribute('aria-label') ?: $selected_node->getAttribute('title') ?: $selected_node->textContent)
                    : $selected_node->nodeValue;
                self::add_value($attrs, $label, $selected_value);
            }
        }
        foreach (array('sku'=>'sku','brand'=>'brand','color'=>'color','size'=>'size','material'=>'material','gtin13'=>'gtin13','mpn'=>'mpn','model'=>'model') as $prop=>$label) {
            foreach ($xp->query('//*[@itemprop="' . $prop . '"]') as $node) self::add_value($attrs, $label, $node->getAttribute('content') ?: $node->textContent);
            if (isset($structured[$prop])) {
                $v = $structured[$prop];
                if (is_array($v) && isset($v['name'])) $v = $v['name'];
                if (is_scalar($v)) self::add_value($attrs, $label, $v);
            }
        }
        if (!empty($structured['additionalProperty']) && is_array($structured['additionalProperty'])) {
            foreach ($structured['additionalProperty'] as $prop) if (is_array($prop)) self::add_value($attrs, isset($prop['name']) ? $prop['name'] : 'Характеристика', isset($prop['value']) ? $prop['value'] : '');
        }
        // Read all values from native selectors, swatches and labeled option groups.
        foreach ($xp->query('//select[@name or @id]') as $select) {
            $label = self::text($select->getAttribute('aria-label') ?: $select->getAttribute('name') ?: $select->getAttribute('id'));
            $label = preg_replace('/^(?:attribute_|pa_)+/i', '', $label);
            if ($label === '') continue;
            foreach ($xp->query('.//option[@value and not(@disabled)]', $select) as $option) {
                $v = self::text($option->getAttribute('data-value') ?: $option->getAttribute('value') ?: $option->textContent);
                if ($v !== '' && !preg_match('/^(choose|select|оберіть|виберіть|select an option)/iu', $v)) self::add_value($attrs, $label, $v);
            }
        }
        foreach ($xp->query('//*[@data-attribute or @data-attribute_name or @data-option or @data-value or @aria-label][self::button or self::a or self::li or self::span or self::div]') as $node) {
            $label = $node->getAttribute('data-attribute') ?: $node->getAttribute('data-attribute_name');
            if (!$label) {
                $context = $node->parentNode;
                $label = $context instanceof DOMElement ? ($context->getAttribute('data-attribute') ?: $context->getAttribute('data-attribute_name') ?: $context->getAttribute('aria-label')) : '';
            }
            if (!$label) continue;
            $value = $node->getAttribute('data-value') ?: $node->getAttribute('data-option') ?: $node->getAttribute('aria-label') ?: $node->getAttribute('title') ?: $node->textContent;
            self::add_value($attrs, preg_replace('/^(?:attribute_|pa_)+/i', '', $label), $value);
        }
        $variants = array();
        $variant_nodes = array();
        if (!empty($product_group['hasVariant'])) $variant_nodes = (array) $product_group['hasVariant'];
        if (!empty($product_group['variesBy'])) foreach ((array) $product_group['variesBy'] as $by) self::add_value($attrs, 'Варіант', $by);
        foreach ($variant_nodes as $variant) {
            if (!is_array($variant)) continue;
            $va = array();
            foreach (array('color'=>'color','size'=>'size','material'=>'material') as $k=>$label) if (!empty($variant[$k])) { self::add_value($attrs, $label, is_array($variant[$k]) && isset($variant[$k]['name']) ? $variant[$k]['name'] : $variant[$k]); $va[$label] = is_array($variant[$k]) && isset($variant[$k]['name']) ? self::text($variant[$k]['name']) : self::text($variant[$k]); }
            if (!empty($variant['additionalProperty']) && is_array($variant['additionalProperty'])) {
                foreach ($variant['additionalProperty'] as $prop) {
                    if (is_array($prop) && !empty($prop['name']) && isset($prop['value'])) {
                        self::add_value($attrs, $prop['name'], $prop['value']);
                        $va[sanitize_key($prop['name'])] = self::text($prop['value']);
                    }
                }
            }
            $vo = isset($variant['offers']) ? $variant['offers'] : array();
            if (isset($vo[0])) $vo = $vo[0];
            $variant_image = isset($variant['image']) ? $variant['image'] : '';
            if (is_array($variant_image)) $variant_image = isset($variant_image['url']) ? $variant_image['url'] : reset($variant_image);
            $variants[] = array('attributes'=>$va,'sku'=>isset($variant['sku']) ? self::text($variant['sku']) : '', 'price'=>is_array($vo) && isset($vo['price']) ? self::text($vo['price']) : '', 'image'=>$variant_image);
        }
        // WooCommerce commonly embeds the complete variation matrix in a data attribute.
        foreach ($xp->query('//*[@data-product_variations or @data-product-variations]') as $variation_node) {
            $raw_variations = $variation_node->getAttribute('data-product_variations') ?: $variation_node->getAttribute('data-product-variations');
            $decoded_variations = json_decode(html_entity_decode($raw_variations, ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded_variations)) self::collect_embedded_variants(array('variants' => $decoded_variations), $variants, $attrs);
        }
        // Shopify and other storefronts expose product JSON in application/json scripts.
        foreach ($xp->query('//script[@type="application/json"]') as $json_script) {
            $embedded = json_decode(trim($json_script->textContent), true);
            if (is_array($embedded)) self::collect_embedded_variants($embedded, $variants, $attrs);
        }
        $categories = array();
        foreach ($xp->query('//*[@itemprop="category"] | //meta[@property="article:section"]/@content') as $n) {
            $v = self::text($n instanceof DOMAttr ? $n->value : $n->textContent);
            if ($v && !in_array($v, $categories, true)) $categories[] = sanitize_text_field($v);
            if (count($categories) >= 20) break;
        }
        $tags = array();
        foreach ($xp->query('//*[@rel="tag"] | //meta[@property="article:tag"]/@content') as $n) {
            $v = self::text($n instanceof DOMAttr ? $n->value : $n->textContent);
            if ($v && !in_array($v, $tags, true)) $tags[] = sanitize_text_field($v);
            if (count($tags) >= 40) break;
        }
        $canonical = $xp->query('//link[@rel="canonical"]/@href')->item(0);
        $source = $canonical ? self::absolute($canonical->nodeValue, $url) : $url;
        $links = array();
        foreach ($xp->query('//a[@href]/@href') as $linkNode) {
            $link = self::absolute($linkNode->nodeValue, $url);
            if ($link && wp_parse_url($link, PHP_URL_HOST) === wp_parse_url($url, PHP_URL_HOST) && !in_array($link, $links, true)) $links[] = esc_url_raw($link);
            if (count($links) >= 80) break;
        }
        return array(
            'id'=>wp_generate_uuid4(), 'source_url'=>esc_url_raw($source), 'title'=>sanitize_text_field($title),
            'description'=>wp_kses_post($description), 'short_description'=>wp_kses_post($short_description), 'published_at'=>sanitize_text_field($published_at), 'price'=>sanitize_text_field($price), 'price_currency'=>$price_currency, 'availability'=>$availability, 'stock_quantity'=>$stock_quantity,
            'images'=>array_values(array_unique($images)), 'attributes'=>$attrs, 'variations'=>$variants,
            'categories'=>$categories, 'tags'=>$tags, 'links'=>$links,
            'content_type'=>!empty($structured['@type']) ? sanitize_key(is_array($structured['@type']) ? reset($structured['@type']) : $structured['@type']) : 'page'
        );
    }

    /**
     * Reject local/private/reserved destinations for source requests and image imports.
     * Every DNS answer is checked so a mixed public/private DNS response is not accepted.
     */
    public static function is_safe_remote_url($url) {
        $url = esc_url_raw((string) $url, array('http', 'https'));
        if (!$url || !wp_http_validate_url($url)) return false;
        $host = strtolower(trim((string) wp_parse_url($url, PHP_URL_HOST), '[]'));
        if (!$host || $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -10) === '.localhost') return false;
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($host, FILTER_VALIDATE_IP)) return filter_var($host, FILTER_VALIDATE_IP, $flags) !== false;
        $addresses = array();
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) $addresses[] = $record['ip'];
                    if (!empty($record['ipv6'])) $addresses[] = $record['ipv6'];
                }
            }
        }
        if (!$addresses) {
            $ipv4 = gethostbyname($host);
            if ($ipv4 !== $host) $addresses[] = $ipv4;
        }
        if (!$addresses) return false;
        foreach (array_unique($addresses) as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, $flags)) return false;
        }
        return true;
    }

    private static function safe_remote_image($url) {
        return self::is_safe_remote_url($url);
    }

    private static function sideload($url, $post_id) {
        if (!self::safe_remote_image($url)) return 0;
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $id = media_sideload_image(esc_url_raw($url), $post_id, null, 'id');
        return is_wp_error($id) ? 0 : (int) $id;
    }

    private static function price($raw) {
        $value = html_entity_decode(wp_strip_all_tags((string) $raw), ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/[^0-9,.\\-]/u', '', $value);
        if ($value === '' || $value === '-') return '';
        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');
        if ($comma !== false && $dot !== false) {
            if ($comma > $dot) {
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif ($comma !== false) {
            $parts = explode(',', $value);
            if (count($parts) === 2 && strlen(end($parts)) <= 2) $value = str_replace(',', '.', $value);
            else $value = str_replace(',', '', $value);
        } elseif ($dot !== false && substr_count($value, '.') > 1) {
            $parts = explode('.', $value);
            $decimal = array_pop($parts);
            $value = implode('', $parts) . (strlen($decimal) <= 2 ? '.' . $decimal : $decimal);
        }
        return is_numeric($value) ? wc_format_decimal($value) : '';
    }
    public static function publish_woocommerce($item, $status) {
        if (!class_exists('WooCommerce')) return new WP_Error('uap_wc', 'WooCommerce не активований.');
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        $existing = get_posts(array('post_type'=>'product','post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
        if ($existing) return array('duplicate'=>true,'id'=>(int)$existing[0]);
        $attributes = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
        $variations = isset($item['variations']) && is_array($item['variations']) ? $item['variations'] : array();
        $is_variable = count($variations) > 0;
        $product = $is_variable ? new WC_Product_Variable() : new WC_Product_Simple();
        $product->set_name(sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви'));
        $product->set_status($status);
        $product->set_description(wp_kses_post(isset($item['description']) ? $item['description'] : ''));
        if (method_exists($product, 'set_short_description')) $product->set_short_description(wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''));
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $product->set_date_created(gmdate('Y-m-d H:i:s', strtotime($item['published_at'])));
        $price = self::price(isset($item['price']) ? $item['price'] : '');
        if (!$is_variable && $price !== '') $product->set_regular_price($price);
        if (isset($item['availability']) && in_array($item['availability'], array('instock', 'outofstock'), true)) $product->set_stock_status($item['availability']);
        if (isset($item['stock_quantity']) && $item['stock_quantity'] !== '' && is_numeric($item['stock_quantity'])) { $product->set_manage_stock(true); $product->set_stock_quantity(max(0, (int) $item['stock_quantity'])); }
        $product->update_meta_data('_uap50_source_url', $source);
        $variation_attribute_keys = array();
        foreach ($variations as $variant_row) if (!empty($variant_row['attributes']) && is_array($variant_row['attributes'])) foreach (array_keys($variant_row['attributes']) as $variant_key) $variation_attribute_keys[] = sanitize_title($variant_key);
        $variation_attribute_keys = array_values(array_unique($variation_attribute_keys));
        $wc_attributes = array(); $position = 0;
        foreach ($attributes as $name=>$values) {
            if (strtolower($name) === 'sku') continue;
            $values = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array)$values))));
            if (!$values) continue;
            $a = new WC_Product_Attribute();
            $a->set_id(0); $a->set_name(sanitize_text_field($name)); $a->set_options($values);
            $a->set_position($position++); $a->set_visible(true); $a->set_variation($is_variable && in_array(sanitize_title($name), $variation_attribute_keys, true));
            $wc_attributes[] = $a;
            $product->update_meta_data('uap50_' . sanitize_key($name), implode(' | ', $values));
        }
        if ($wc_attributes) $product->set_attributes($wc_attributes);
        if (!empty($attributes['sku'][0]) && !wc_get_product_id_by_sku($attributes['sku'][0])) $product->set_sku(sanitize_text_field($attributes['sku'][0]));
        if (!empty($item['categories'])) {
            $ids = array();
            foreach ((array)$item['categories'] as $name) {
                $term = term_exists($name, 'product_cat');
                if (!$term) $term = wp_insert_term($name, 'product_cat');
                if (!is_wp_error($term)) $ids[] = (int)(is_array($term) ? $term['term_id'] : $term);
            }
            if ($ids) $product->set_category_ids(array_values(array_unique($ids)));
        }
        $id = $product->save();
        if (!$id) return new WP_Error('uap_product', 'Не вдалося створити товар.');
        if (!empty($item['tags'])) wp_set_object_terms($id, array_map('sanitize_text_field',(array)$item['tags']), 'product_tag', false);
        $gallery_ids = array();
        foreach (array_slice(array_values(array_unique((array)(isset($item['images'])?$item['images']:array()))), 0, 30) as $image_url) {
            $attachment = self::sideload($image_url, $id);
            if ($attachment) $gallery_ids[] = $attachment;
        }
        $image_count = count($gallery_ids);
        if ($gallery_ids) {
            set_post_thumbnail($id, array_shift($gallery_ids));
            if ($gallery_ids) update_post_meta($id, '_product_image_gallery', implode(',', $gallery_ids));
        }
        $saved_variations = 0;
        if ($is_variable) {
            foreach ($variations as $variant) {
                if (!is_array($variant) || empty($variant['attributes'])) continue;
                $variation = new WC_Product_Variation();
                $variation->set_parent_id($id);
                $variation->set_status($status === 'publish' ? 'publish' : 'private');
                $vattrs = array();
                foreach ((array)$variant['attributes'] as $key=>$value) $vattrs[sanitize_title($key)] = sanitize_text_field($value);
                $variation->set_attributes($vattrs);
                $vp = self::price(isset($variant['price']) ? $variant['price'] : '');
                if ($vp !== '') $variation->set_regular_price($vp);
                if (!empty($variant['sku']) && !wc_get_product_id_by_sku($variant['sku'])) $variation->set_sku(sanitize_text_field($variant['sku']));
                if (!empty($variant['image'])) {
                    $vid = self::sideload(self::absolute($variant['image'], $source), $id);
                    if ($vid) $variation->set_image_id($vid);
                }
                $variation_id = $variation->save();
                if ($variation_id) $saved_variations++;
            }
            WC_Product_Variable::sync($id);
        }
        return array('id'=>(int)$id,'title'=>$product->get_name(),'images'=>$image_count,'variations'=>$saved_variations,'duplicate'=>false);
    }
}
