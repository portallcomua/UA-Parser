<?php
if (!defined('ABSPATH')) exit;

/**
 * Advanced collection layer: visual selector, resumable queue, CMS export profiles.
 */
final class UAP50_Advanced {
    const NONCE = 'uap50_nonce';
    const QUEUE = 'uap50_queue_';
    const ITEMS = 'uap50_items_';
    const PUBLISH = 'uap50_publish_';
    private $last_fetched_url = '';

    public function __construct() {
        add_action('wp_ajax_uap50_preview', array($this, 'preview'));
        add_action('wp_ajax_uap50_selector_extract', array($this, 'selector_extract'));
        add_action('wp_ajax_uap50_queue_start', array($this, 'queue_start'));
        add_action('wp_ajax_uap50_queue_status', array($this, 'queue_status'));
        add_action('wp_ajax_uap50_queue_step', array($this, 'queue_step'));
        add_action('wp_ajax_uap50_profile_save', array($this, 'profile_save'));
        add_action('wp_ajax_uap50_profile_list', array($this, 'profile_list'));
        add_action('wp_ajax_uap50_items_update', array($this, 'items_update'));
        add_action('wp_ajax_uap50_export_profile', array($this, 'export_profile'));
        add_action('wp_ajax_uap50_publish_advanced', array($this, 'publish_advanced'));
        add_action('wp_ajax_uap50_publish_start', array($this, 'publish_start'));
        add_action('wp_ajax_uap50_publish_step', array($this, 'publish_step'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
    }

    public function assets($hook) {
        if ($hook !== 'toplevel_page_ua-parser') return;
        wp_enqueue_script('uap50-advanced', plugin_dir_url(dirname(__FILE__)) . 'assets/advanced.js', array('jquery', 'uap50'), '5.0.0-beta.9', true);
    }

    private function auth() {
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        check_ajax_referer(self::NONCE, 'nonce');
    }

    private function valid_url($url) {
        $url = esc_url_raw(trim((string) $url), array('http', 'https'));
        if (!$url || !UAP50_Data::is_safe_remote_url($url)) {
            return new WP_Error('uap50_unsafe_url', 'Адреса некоректна або веде на приватну/зарезервовану мережу.');
        }
        return $url;
    }

    /**
     * Fetch public HTML/XML/text and follow a small number of validated redirects.
     * Redirect targets are revalidated before every request.
     */
    private function fetch($url) {
        $target = $url;
        $visited = array();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $safe = $this->valid_url($target);
            if (is_wp_error($safe)) return $safe;
            if (isset($visited[$safe])) return new WP_Error('uap50_redirect_loop', 'Виявлено цикл перенаправлень.');
            $visited[$safe] = true;
            $response = wp_safe_remote_get($safe, array(
                'timeout' => 20,
                'redirection' => 0,
                'limit_response_size' => 2500000,
                'headers' => array('User-Agent' => 'UA-Parser/5.0 (+WordPress)')
            ));
            if (is_wp_error($response)) return $response;
            $code = (int) wp_remote_retrieve_response_code($response);
            if (in_array($code, array(301, 302, 303, 307, 308), true)) {
                $location = wp_remote_retrieve_header($response, 'location');
                if (!$location) return new WP_Error('uap50_redirect', 'Сайт повернув перенаправлення без адреси.');
                $target = $this->absolute($location, $safe);
                if (!$target) return new WP_Error('uap50_redirect', 'Некоректна адреса перенаправлення.');
                continue;
            }
            if ($code < 200 || $code > 299) return new WP_Error('uap50_http', 'Сайт повернув HTTP ' . $code . '.');
            $body = (string) wp_remote_retrieve_body($response);
            if ($body === '') return new WP_Error('uap50_empty', 'Сайт повернув порожню відповідь.');
            $this->last_fetched_url = $safe;
            return $body;
        }
        return new WP_Error('uap50_redirect_limit', 'Перевищено ліміт перенаправлень (4).');
    }

    private function dom($html) {
        $old = libxml_use_internal_errors(true);
        $d = new DOMDocument();
        $ok = $d->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        libxml_clear_errors(); libxml_use_internal_errors($old);
        return $ok ? array($d, new DOMXPath($d)) : false;
    }

    private function absolute($value, $base) {
        $value = trim((string) $value);
        if ($value === '' || preg_match('#^(data|javascript|mailto|tel):#i', $value)) return '';
        if (class_exists('WP_Http') && method_exists('WP_Http', 'make_absolute_url')) {
            $absolute = WP_Http::make_absolute_url($value, $base);
            return $absolute ? esc_url_raw($absolute, array('http', 'https')) : '';
        }
        if (strpos($value, '//') === 0) return (wp_parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $value;
        if (preg_match('#^https?://#i', $value)) return esc_url_raw($value, array('http', 'https'));
        $parts = wp_parse_url($base);
        if (!$parts || empty($parts['host'])) return '';
        $origin = (isset($parts['scheme']) ? $parts['scheme'] : 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        if (strpos($value, '/') === 0) return $origin . $value;
        return $origin . trailingslashit(dirname(isset($parts['path']) ? $parts['path'] : '/')) . $value;
    }

    private function extract_item($html, $url, $selectors = array()) {
        return UAP50_Data::extract($html, $url, $selectors);
        $parsed = $this->dom($html); if (!$parsed) return new WP_Error('html','HTML не розібрано.');
        list($dom,$xp) = $parsed;
        $pick = function($selector, $fallback) use ($dom,$xp) {
            if ($selector && preg_match('/^[a-zA-Z0-9_#\.\[\]="\'\- >:+~*]+$/', $selector)) {
                $xpath = $this->css_to_xpath($selector);
                if ($xpath) { $n=$xp->query($xpath)->item(0); if ($n) return trim(preg_replace('/\s+/u',' ',($n instanceof DOMAttr)?$n->value:$n->textContent)); }
            }
            $n=$xp->query($fallback)->item(0); return $n ? trim(preg_replace('/\s+/u',' ',($n instanceof DOMAttr)?$n->value:$n->textContent)) : '';
        };
        $title = $pick(isset($selectors['title'])?$selectors['title']:'', '//h1 | //meta[@property="og:title"]/@content | //title');
        $description = $pick(isset($selectors['description'])?$selectors['description']:'', '//meta[@name="description"]/@content | //article | //main');
        $price = $pick(isset($selectors['price'])?$selectors['price']:'', '//*[@itemprop="price"] | //*[contains(@class,"price") or contains(@class,"Price")]');

        // Structured data is more reliable than guessing from visual CSS classes.
        $attrs = array();
        $structured = array();
        foreach ($xp->query('//script[@type="application/ld+json"]') as $jsonNode) {
            $decoded = json_decode(trim($jsonNode->textContent), true);
            if (is_array($decoded)) {
                $stack = array($decoded);
                while ($stack) {
                    $candidate = array_pop($stack);
                    if (!is_array($candidate)) continue;
                    if (isset($candidate['@graph']) && is_array($candidate['@graph'])) foreach ($candidate['@graph'] as $graphNode) $stack[] = $graphNode;
                    $types = isset($candidate['@type']) ? (array) $candidate['@type'] : array();
                    if (!$structured && array_intersect($types, array('Product','ProductGroup','Article','NewsArticle','BlogPosting','WebPage'))) $structured = $candidate;
                    if (isset($candidate[0]) && is_array($candidate[0])) foreach ($candidate as $child) $stack[] = $child;
                }
            }
        }
        if (!$title && !empty($structured['name'])) $title = is_string($structured['name']) ? $structured['name'] : '';
        if (!$title && !empty($structured['headline'])) $title = (string) $structured['headline'];
        if (!$description && !empty($structured['description'])) $description = (string) $structured['description'];
        if (!$price && !empty($structured['offers'])) {
            $offers = isset($structured['offers'][0]) ? $structured['offers'][0] : $structured['offers'];
            if (is_array($offers) && isset($offers['price'])) $price = (string) $offers['price'] . (!empty($offers['priceCurrency']) ? ' ' . $offers['priceCurrency'] : '');
        }
        if (!empty($structured['sku'])) $attrs['sku'] = sanitize_text_field((string) $structured['sku']);
        if (!empty($structured['brand'])) $attrs['brand'] = sanitize_text_field(is_array($structured['brand']) ? (isset($structured['brand']['name']) ? $structured['brand']['name'] : '') : $structured['brand']);
        $images = array();
        if (!empty($structured['image'])) {
            foreach ((array) $structured['image'] as $structuredImage) {
                $imageUrl = is_array($structuredImage) ? (isset($structuredImage['url']) ? $structuredImage['url'] : (isset($structuredImage['contentUrl']) ? $structuredImage['contentUrl'] : '')) : $structuredImage;
                $absoluteImage = $this->absolute($imageUrl, $url);
                if ($absoluteImage) $images[] = $absoluteImage;
            }
        }
        if (!empty($selectors['image'])) { $ix=$this->css_to_xpath($selectors['image']); if ($ix) foreach ($xp->query($ix) as $im) { $v=($im instanceof DOMElement)?($im->getAttribute('src')?:$im->getAttribute('data-src')):$im->nodeValue; $u=$this->absolute($v,$url); if ($u) $images[]=$u; } }
        $queries = array('//meta[@property="og:image"]/@content','//meta[@name="twitter:image"]/@content','//img[@src]/@src','//img[@data-src]/@data-src','//img[@data-lazy-src]/@data-lazy-src','//img[@data-original]/@data-original','//img[@srcset]/@srcset','//a[contains(@class,"gallery")]/@href');
        foreach ($queries as $q) foreach ($xp->query($q) as $n) {
            $rawImage = trim((string) $n->nodeValue); if (strpos($rawImage, ',') !== false && strpos($rawImage, ' ') !== false) $rawImage = trim(strtok($rawImage, ',')); if (strpos($rawImage, ' ') !== false) $rawImage = strtok($rawImage, ' '); $u=$this->absolute($rawImage,$url); if ($u && !in_array($u,$images,true)) $images[]=$u;
            if (count($images)>=30) break 2;
        }
        foreach ($xp->query('//*[@itemprop="brand"] | //*[@itemprop="sku"] | //*[@itemprop="color"] | //*[@itemprop="size"] | //*[@itemprop="gtin13"]') as $n) {
            $key = $n->getAttribute('itemprop'); $val = trim($n->getAttribute('content') ?: $n->textContent);
            if ($key && $val) $attrs[$key] = sanitize_text_field($val);
        }
        foreach (array('brand','sku','color','attribute') as $field) {
            if (!empty($selectors[$field])) { $sx=$this->css_to_xpath($selectors[$field]); if ($sx) { $sn=$xp->query($sx)->item(0); if ($sn) { $sv=($sn instanceof DOMAttr)?$sn->value:(($sn instanceof DOMElement && $sn->tagName==='img')?$sn->getAttribute('alt'):$sn->textContent); if (trim($sv)!=='') $attrs[$field]=sanitize_text_field(trim($sv)); } } }
        }
        $categories=array(); foreach ($xp->query('//*[@itemprop="category"] | //*[@itemprop="name" and ancestor::*[contains(@itemtype,"BreadcrumbList")]]') as $cn) { $cv=trim($cn->textContent); if ($cv && !in_array($cv,$categories,true)) $categories[]=sanitize_text_field($cv); if (count($categories)>=8) break; }
        $tags=array(); foreach ($xp->query('//*[@rel="tag"] | //meta[@property="article:tag"]/@content') as $tn) { $tv=trim($tn instanceof DOMAttr ? $tn->value : $tn->textContent); if ($tv && !in_array($tv,$tags,true)) $tags[]=sanitize_text_field($tv); if (count($tags)>=20) break; }
        $canonical=$xp->query('//link[@rel="canonical"]/@href')->item(0);
        return array('id'=>wp_generate_uuid4(),'source_url'=>$canonical?$this->absolute($canonical->nodeValue,$url):$url,
            'title'=>sanitize_text_field($title),'description'=>wp_kses_post($description),'price'=>sanitize_text_field($price),
            'images'=>array_values(array_unique($images)),'attributes'=>$attrs,'categories'=>$categories,'tags'=>$tags,
            'content_type'=>!empty($structured['@type']) ? sanitize_key(is_array($structured['@type']) ? reset($structured['@type']) : $structured['@type']) : 'page');
    }


    /**
     * Extract multiple repeated product/article cards from category and listing pages.
     * Returns an empty array when the page is a detail page or no reliable cards are found.
     */
    private function extract_listing_items($html, $url, $selectors = array()) {
        $parsed = $this->dom($html);
        if (!$parsed) return array();
        list($dom, $xp) = $parsed;
        $cards = $xp->query('//*[@itemtype and contains(@itemtype,"Product")] | //li[contains(concat(" ",normalize-space(@class)," ")," product ")] | //li[contains(concat(" ",normalize-space(@class)," ")," post ")] | //li[contains(concat(" ",normalize-space(@class)," ")," article ")] | //div[contains(concat(" ",normalize-space(@class)," ")," product-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," product-item ")] | //div[contains(concat(" ",normalize-space(@class)," ")," product-layout ")] | //div[contains(concat(" ",normalize-space(@class)," ")," article-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," post-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," news-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," blog-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," listing-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," ad-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," property-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," business-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," company-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," service-card ")] | //div[contains(concat(" ",normalize-space(@class)," ")," event-card ")] | //article');
        if (!$cards || !$cards->length) return array();
        $results = array();
        $seen = array();
        foreach ($cards as $card) {
            if (!$card instanceof DOMElement) continue;
            $card_class = strtolower($card->getAttribute('class'));
            $card_type = 'listing';
            if (strpos($card->getAttribute('itemtype'), 'Product') !== false || preg_match('/\\b(product|product-card|product-item|product-layout)\\b/', $card_class)) $card_type = 'product';
            elseif ($card->tagName === 'article' || preg_match('/\\b(article|post|news|blog)\\b/', $card_class)) $card_type = 'article';
            elseif (preg_match('/\\b(business|company|service)\\b/', $card_class)) $card_type = 'business';
            elseif (preg_match('/\\b(ad|advert|property|real-estate)\\b/', $card_class)) $card_type = 'ad';
            // Ignore nested matching wrappers when an outer product card already exists.
            $parent = $card->parentNode;
            $nested = false;
            while ($parent instanceof DOMElement) {
                $cls = ' ' . strtolower($parent->getAttribute('class')) . ' ';
                if (strpos($cls, ' product ') !== false || strpos($cls, ' product-card ') !== false || strpos($cls, ' product-item ') !== false || strpos($cls, ' product-layout ') !== false) { $nested = true; break; }
                $parent = $parent->parentNode;
            }
            if ($nested) continue;
            $q = new DOMXPath($dom);
            $titleParts = !empty($selectors['title']) ? preg_split('/\s+/', trim($selectors['title'])) : array();
            $customTitle = $titleParts ? '.' . $this->css_to_xpath(end($titleParts)) : '';
            $titleNode = $customTitle !== '.' ? $q->query($customTitle, $card)->item(0) : null;
            if (!$titleNode) $titleNode = $q->query('.//*[@itemprop="name"] | .//h1 | .//h2 | .//h3 | .//a[contains(@class,"product")]', $card)->item(0);
            $title = $titleNode ? trim(preg_replace('/\s+/u', ' ', $titleNode->textContent)) : '';
            $linkNode = $q->query('.//a[@href]', $card)->item(0);
            $source = $linkNode ? $this->absolute($linkNode->getAttribute('href'), $url) : '';
            if (!$title && $linkNode) $title = trim(preg_replace('/\s+/u', ' ', $linkNode->textContent));
            if (!$title || !$source || !wp_http_validate_url($source)) continue;
            $safe_source = $this->valid_url($source);
            if (is_wp_error($safe_source)) continue;
            $source_host = strtolower((string) wp_parse_url($safe_source, PHP_URL_HOST));
            $page_host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            if (!$source_host || !$page_host || $source_host !== $page_host) continue;
            $priceParts = !empty($selectors['price']) ? preg_split('/\s+/', trim($selectors['price'])) : array();
            $customPrice = $priceParts ? '.' . $this->css_to_xpath(end($priceParts)) : '';
            $priceNode = $customPrice !== '.' ? $q->query($customPrice, $card)->item(0) : null;
            if (!$priceNode) $priceNode = $q->query('.//*[@itemprop="price"] | .//*[contains(translate(@class,"PRICE","price"),"price")]', $card)->item(0);
            $price = '';
            if ($priceNode) $price = $priceNode->getAttribute('content') ?: trim($priceNode->textContent);
            $descriptionParts = !empty($selectors['description']) ? preg_split('/\s+/', trim($selectors['description'])) : array();
            $customDescription = $descriptionParts ? '.' . $this->css_to_xpath(end($descriptionParts)) : '';
            $descNode = $customDescription !== '.' ? $q->query($customDescription, $card)->item(0) : null;
            if (!$descNode) $descNode = $q->query('.//*[@itemprop="description"] | .//p', $card)->item(0);
            $description = $descNode ? trim(preg_replace('/\s+/u', ' ', $descNode->textContent)) : '';
            $published_node = $q->query('.//time[@datetime]/@datetime | .//*[@itemprop="datePublished"]/@content', $card)->item(0);
            $published_at = $published_node ? trim($published_node->nodeValue) : '';
            $currency_node = $q->query('.//*[@itemprop="priceCurrency"]/@content | .//*[@itemprop="priceCurrency"]', $card)->item(0);
            $price_currency = $currency_node ? sanitize_text_field(trim($currency_node->nodeValue ?: $currency_node->textContent)) : '';
            $availability_node = $q->query('.//*[@itemprop="availability"]/@href | .//*[@itemprop="availability"]/@content', $card)->item(0);
            $availability_raw = $availability_node ? $availability_node->nodeValue : '';
            $availability = stripos($availability_raw, 'InStock') !== false ? 'instock' : (stripos($availability_raw, 'OutOfStock') !== false ? 'outofstock' : '');
            $stock_node = $q->query('.//*[@itemprop="inventoryLevel"]/@content | .//*[@itemprop="inventoryLevel"]', $card)->item(0);
            $stock_quantity = $stock_node && is_numeric($stock_node->nodeValue ?: $stock_node->textContent) ? max(0, (int) ($stock_node->nodeValue ?: $stock_node->textContent)) : '';
            $images = array();
            $imageParts = !empty($selectors['image']) ? preg_split('/\s+/', trim($selectors['image'])) : array();
            $customImage = $imageParts ? '.' . $this->css_to_xpath(end($imageParts)) : '';
            $imageNodes = $customImage !== '.' ? $q->query($customImage, $card) : $q->query('.//img[@src or @data-src or @data-lazy-src or @data-original]', $card);
            foreach ($imageNodes as $img) {
                $raw = $img->getAttribute('data-src') ?: $img->getAttribute('data-lazy-src') ?: $img->getAttribute('data-original') ?: $img->getAttribute('src');
                if (strpos($raw, ' ') !== false) $raw = strtok($raw, ' ');
                $image = $this->absolute($raw, $url);
                if ($image && !in_array($image, $images, true)) $images[] = $image;
                if (count($images) >= 8) break;
            }
            $attrs = array();
            foreach ($q->query('.//*[@itemprop="sku" or @itemprop="brand" or @itemprop="color" or @itemprop="gtin13"]', $card) as $node) {
                $key = $node->getAttribute('itemprop');
                $value = trim($node->getAttribute('content') ?: $node->textContent);
                if ($key && $value) {
                    if (!isset($attrs[$key])) $attrs[$key] = array();
                    $attrs[$key][] = sanitize_text_field($value);
                }
            }
            // Apply the visual selector to every repeated card, not only the first
            // matching node on the listing page.
            foreach (array('brand', 'sku', 'color', 'size', 'material', 'attribute') as $field) {
                if (empty($selectors[$field])) continue;
                $selector_parts = preg_split('/\\s+/', trim($selectors[$field]));
                $selector_xpath = $selector_parts ? $this->css_to_xpath(end($selector_parts)) : '';
                if (!$selector_xpath) continue;
                $selected_node = $q->query('.' . $selector_xpath, $card)->item(0);
                if (!$selected_node) continue;
                if ($selected_node instanceof DOMAttr) $selected_value = $selected_node->value;
                elseif ($selected_node instanceof DOMElement) $selected_value = $selected_node->getAttribute('content') ?: $selected_node->getAttribute('data-value') ?: $selected_node->getAttribute('aria-label') ?: $selected_node->getAttribute('title') ?: ($selected_node->tagName === 'img' ? $selected_node->getAttribute('alt') : $selected_node->textContent);
                else $selected_value = $selected_node->textContent;
                $selected_value = sanitize_text_field(trim((string) $selected_value));
                if ($selected_value !== '') {
                    if (!isset($attrs[$field])) $attrs[$field] = array();
                    if (!in_array($selected_value, $attrs[$field], true)) $attrs[$field][] = $selected_value;
                }
            }
            $categories = array();
            foreach ($q->query('.//*[@itemprop="category"] | .//*[@class and contains(translate(@class,"BREADCRUMB","breadcrumb"),"breadcrumb")]//a', $card) as $category_node) {
                $category_value = sanitize_text_field(trim($category_node->textContent));
                if ($category_value !== '' && !in_array($category_value, $categories, true)) $categories[] = $category_value;
                if (count($categories) >= 8) break;
            }
            $tags = array();
            foreach ($q->query('.//*[@rel="tag"] | .//meta[@property="article:tag"]/@content', $card) as $tag_node) {
                $tag_value = sanitize_text_field(trim($tag_node instanceof DOMAttr ? $tag_node->value : $tag_node->textContent));
                if ($tag_value !== '' && !in_array($tag_value, $tags, true)) $tags[] = $tag_value;
                if (count($tags) >= 20) break;
            }
            $canonical = untrailingslashit($source);
            if (isset($seen[$canonical])) continue;
            $seen[$canonical] = true;
            $results[] = array(
                'id' => wp_generate_uuid4(),
                'source_url' => esc_url_raw($source),
                'title' => sanitize_text_field($title),
                'description' => wp_kses_post($description),
                'short_description' => wp_kses_post($description),
                'published_at' => sanitize_text_field($published_at),
                'price' => sanitize_text_field($price),
                'price_currency' => $price_currency,
                'availability' => $availability,
                'stock_quantity' => $stock_quantity,
                'images' => $images,
                'attributes' => $attrs,
                'categories' => $categories,
                'tags' => $tags,
                'content_type' => $card_type
            );
            if (count($results) >= 100) break;
        }
        return $results;
    }

private function css_to_xpath($css) {
        $css=trim($css); if (!$css || strpos($css,',')!==false || strpos($css,':')!==false) return '';
        $parts=preg_split('/\\s+/', $css); $out=array();
        foreach ($parts as $part) {
            if (!preg_match('/^([a-zA-Z][\\w-]*)?(?:#([\\w-]+))?((?:\\.[\\w-]+)*)$/',$part,$m)) return '';
            $tag=!empty($m[1])?$m[1]:'*'; $expr='//'.$tag;
            if (!empty($m[2])) $expr.='[@id="'.esc_attr($m[2]).'"]';
            if (!empty($m[3])) { preg_match_all('/\\.([\\w-]+)/',$m[3],$classes); foreach ($classes[1] as $cl) $expr.='[contains(concat(" ",normalize-space(@class)," ")," '.$cl.' ")]'; }
            $out[]=$expr;
        }
        return implode('', $out);
    }

    public function preview() {
        $this->auth(); $url=isset($_POST['url'])?wp_unslash($_POST['url']):''; $html=$this->fetch($url);
        if (is_wp_error($html)) wp_send_json_error(array('message'=>$html->get_error_message()),400);
        $parsed=$this->dom($html); if (!$parsed) wp_send_json_error(array('message'=>'HTML не розібрано.'),400);
        list($dom,$xp)=$parsed;
        foreach ($xp->query('//script | //iframe | //object | //embed | //form') as $node) $node->parentNode->removeChild($node);
        foreach ($xp->query('//*') as $node) {
            if (!$node->hasAttributes()) continue;
            $remove=array(); foreach ($node->attributes as $a) if (stripos($a->name,'on')===0 || $a->name==='srcdoc') $remove[]=$a->name;
            foreach ($remove as $name) $node->removeAttribute($name);
        }
        $base=$dom->createElement('base'); $base->setAttribute('href',esc_url($this->last_fetched_url ? $this->last_fetched_url : $url));
        $head=$dom->getElementsByTagName('head')->item(0); if ($head) $head->insertBefore($base,$head->firstChild);
        $scriptCode = <<<'UAP50JS'
(function(){
 function selectorFor(el){
  var parts=[],node=el;
  while(node&&node.nodeType===1&&node!==document.body){
   var part=node.tagName.toLowerCase();
   if(node.id){part+='#'+node.id;parts.unshift(part);break;}
   if(typeof node.className==='string'){
    var classes=node.className.trim().split(/\s+/).filter(function(c){return /^[a-zA-Z_][\w-]*$/.test(c)&&!/^js-|^is-|^active$/.test(c);}).slice(0,2);
    if(classes.length)part+='.'+classes.join('.');
   }
   parts.unshift(part);
   var selector=parts.join(' ');
   try{if(document.querySelectorAll(selector).length===1)break;}catch(e){}
   node=node.parentElement;
  }
  return parts.join(' ');
 }
 function classify(el){
  var chain=[],n=el;
  while(n&&n.nodeType===1&&n!==document.body&&chain.length<7){chain.push(n);n=n.parentElement;}
  for(var i=0;i<chain.length;i++){
   var e=chain[i],tag=e.tagName.toLowerCase(),meta=((e.getAttribute('itemprop')||'')+' '+(e.getAttribute('class')||'')+' '+(e.getAttribute('id')||'')+' '+(e.getAttribute('aria-label')||'')).toLowerCase();
   if(tag==='img'||tag==='picture')return {element:tag==='picture'?(e.querySelector('img')||e):e,field:'image'};
   if(/\b(price|amount|cost|regular-price|sale-price)\b/.test(meta)||e.getAttribute('itemprop')==='price')return {element:e,field:'price'};
   if(/\b(product-title|entry-title|post-title|title|headline)\b/.test(meta)||e.getAttribute('itemprop')==='name'||/^h[1-3]$/.test(tag))return {element:e,field:'title'};
   if(/\b(description|excerpt|summary|short-description|product-description)\b/.test(meta)||e.getAttribute('itemprop')==='description'||tag==='p')return {element:e,field:'description'};
   if(/\bbrand\b/.test(meta)||e.getAttribute('itemprop')==='brand')return {element:e,field:'brand'};
   if(/\bsku|article-number|product-code\b/.test(meta)||e.getAttribute('itemprop')==='sku')return {element:e,field:'sku'};
   if(/\b(color|colour|колір|цвет|swatch)\b/.test(meta))return {element:e,field:'color'};
   if(/\b(size|розмір|размер)\b/.test(meta))return {element:e,field:'size'};
   if(/\b(material|fabric|матеріал|материал)\b/.test(meta))return {element:e,field:'material'};
  }
  return {element:el,field:'description'};
 }
 document.addEventListener('click',function(ev){
  var target=ev.target;
  if(!target||!target.closest)return;
  var picked=classify(target.closest('img')||target);
  ev.preventDefault();ev.stopPropagation();
  parent.postMessage({uap50Selector:{selector:selectorFor(picked.element),text:(picked.element.innerText||picked.element.alt||picked.element.getAttribute('content')||'').trim().slice(0,500),tag:picked.element.tagName.toLowerCase(),image:picked.element.tagName==='IMG'?(picked.element.currentSrc||picked.element.src):'',suggestedField:picked.field}},'*');
 },true);
})();
UAP50JS;
        $body=$dom->getElementsByTagName('body')->item(0); if ($body) { $script=$dom->createElement('script'); $script->appendChild($dom->createTextNode($scriptCode)); $body->appendChild($script); }
        wp_send_json_success(array('html'=>$dom->saveHTML(),'url'=>esc_url_raw($url)));
    }

    public function selector_extract() {
        $this->auth(); $url=isset($_POST['url'])?wp_unslash($_POST['url']):''; $selector=isset($_POST['selector'])?sanitize_text_field(wp_unslash($_POST['selector'])):'';
        $html=$this->fetch($url); if (is_wp_error($html)) wp_send_json_error(array('message'=>$html->get_error_message()),400);
        $parsed=$this->dom($html); if (!$parsed) wp_send_json_error(array('message'=>'HTML не розібрано.'),400);
        $xpath=$this->css_to_xpath($selector); if (!$xpath) wp_send_json_error(array('message'=>'Не підтримується цей CSS-селектор. Оберіть простий елемент без псевдокласів.'),400);
        $nodes=$parsed[1]->query($xpath); $values=array(); foreach ($nodes as $n) { $v=trim(preg_replace('/\s+/u',' ',$n->textContent)); if ($n instanceof DOMAttr) $v=$n->value; if ($n instanceof DOMElement && $n->tagName==='img') $v=$n->getAttribute('data-src') ?: $n->getAttribute('data-lazy-src') ?: $n->getAttribute('data-original') ?: $n->getAttribute('src'); if ($v!=='') $values[]=$v; if (count($values)>=100) break; }
        wp_send_json_success(array('selector'=>$selector,'count'=>count($values),'values'=>$values));
    }

    public function queue_start() {
        $this->auth(); $url=isset($_POST['url'])?wp_unslash($_POST['url']):''; $safe=$this->valid_url($url);
        if (is_wp_error($safe)) wp_send_json_error(array('message'=>$safe->get_error_message()),400);
        $uid=get_current_user_id(); $key=self::QUEUE.$uid;
        $selectors=isset($_POST['selectors'])?json_decode(wp_unslash($_POST['selectors']),true):array(); if (!is_array($selectors)) $selectors=array();
        $seed_queue = array($safe);
        $parts = wp_parse_url($safe);
        $origin = (isset($parts['scheme'])?$parts['scheme']:'https').'://'.$parts['host'].(isset($parts['port'])?':'.(int)$parts['port']:'');
        $sitemaps = array($origin.'/sitemap.xml');
        $robots = $this->fetch($origin.'/robots.txt');
        if (!is_wp_error($robots) && preg_match_all('/^\s*Sitemap:\s*(\S+)/im',$robots,$matches)) {
            foreach ($matches[1] as $map_url) $sitemaps[] = $map_url;
        }
        $sitemaps = array_values(array_unique(array_slice($sitemaps,0,5)));
        $map_seen = array();
        for ($depth=0; $depth<2 && $sitemaps; $depth++) {
            $next_maps = array();
            foreach ($sitemaps as $map_url) {
                $map_safe = $this->valid_url($map_url);
                if (is_wp_error($map_safe) || isset($map_seen[$map_safe])) continue;
                $map_seen[$map_safe] = true;
                $xml = $this->fetch($map_safe);
                if (is_wp_error($xml)) continue;
                $old_errors = libxml_use_internal_errors(true);
                $map_dom = new DOMDocument();
                $loaded = $map_dom->loadXML($xml, LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
                libxml_clear_errors(); libxml_use_internal_errors($old_errors);
                if (!$loaded) continue;
                $map_xp = new DOMXPath($map_dom);
                foreach ($map_xp->query('//*[local-name()="loc"]') as $loc) {
                    $loc_url = trim($loc->textContent);
                    if (!$loc_url) continue;
                    if (preg_match('/sitemap/i',$loc_url) && $depth===0) { $next_maps[]=$loc_url; continue; }
                    $candidate = $this->valid_url($loc_url);
                    if (is_wp_error($candidate) || strtolower((string)wp_parse_url($candidate,PHP_URL_HOST)) !== strtolower((string)$parts['host'])) continue;
                    if (!in_array($candidate,$seed_queue,true) && count($seed_queue)<200) $seed_queue[]=$candidate;
                }
            }
            $sitemaps = array_slice(array_values(array_unique($next_maps)),0,5);
        }
        set_transient($key,array('queue'=>$seed_queue,'seen'=>array(),'scanned'=>0,'added'=>0,'errors'=>array(),'done'=>false,'selectors'=>$selectors,'start_url'=>$safe),DAY_IN_SECONDS);
        wp_send_json_success(array('started'=>true,'queued'=>count($seed_queue),'sitemaps'=>count($map_seen)));
    }

    public function queue_status() {
        $this->auth(); $q=get_transient(self::QUEUE.get_current_user_id());
        if (!is_array($q)) wp_send_json_success(array('active'=>false));
        wp_send_json_success(array('active'=>empty($q['done']),'scanned'=>(int)$q['scanned'],'remaining'=>count($q['queue']),'added'=>(int)$q['added'],'url'=>isset($q['start_url'])?$q['start_url']:''));
    }

    public function queue_step() {
        $this->auth(); $uid=get_current_user_id(); $key=self::QUEUE.$uid; $q=get_transient($key);
        if (!is_array($q)) wp_send_json_error(array('message'=>'Чергу не запущено.'),400);
        $limit=isset($_POST['batch'])?min(5,max(1,(int)$_POST['batch'])):1; $items=get_transient(self::ITEMS.$uid); if (!is_array($items)) $items=array();
        for ($i=0;$i<$limit && !empty($q['queue']);$i++) {
            $url=array_shift($q['queue']); if (isset($q['seen'][$url])) continue; $q['seen'][$url]=1;
            $html=$this->fetch($url); $q['scanned']++;
            if (is_wp_error($html)) { $q['errors'][]=$url.' — '.$html->get_error_message(); continue; }
            $page_url = $this->last_fetched_url ? $this->last_fetched_url : $url;
            $pageSelectors = isset($q['selectors']) ? $q['selectors'] : array();
            $listingItems = $this->extract_listing_items($html, $page_url, $pageSelectors);
            if ($listingItems) {
                foreach ($listingItems as $item) {
                    $exists = false;
                    foreach ($items as $old) if (!empty($old['source_url']) && untrailingslashit($old['source_url']) === untrailingslashit($item['source_url'])) { $exists = true; break; }
                    if (!$exists) { $items[] = $item; $q['added']++; }
                }
            } else {
                $item = $this->extract_item($html, $page_url, $pageSelectors);
                if (is_wp_error($item)) { $q['errors'][] = $url . ' — помилка HTML'; continue; }
                $exists = false;
                foreach ($items as $old) if (!empty($old['source_url']) && untrailingslashit($old['source_url']) === untrailingslashit($item['source_url'])) { $exists = true; break; }
                if (!$exists && !empty($item['title'])) { $items[] = $item; $q['added']++; }
            }
            $parsed=$this->dom($html); if ($parsed) {
                $xp=$parsed[1]; $baseHost=strtolower((string)wp_parse_url($page_url,PHP_URL_HOST));
                $next=$xp->query('//link[contains(concat(" ",normalize-space(@rel)," ")," next ")]/@href')->item(0);
                if ($next) { $n=$this->absolute($next->nodeValue,$page_url); if ($n && strtolower((string)wp_parse_url($n,PHP_URL_HOST))===$baseHost && empty($q['seen'][$n])) $q['queue'][]=$n; }
                foreach ($xp->query('//a[@href]') as $a) {
                    $href=$this->absolute($a->getAttribute('href'),$page_url); if (!$href || strtolower((string)wp_parse_url($href,PHP_URL_HOST))!==$baseHost || isset($q['seen'][$href])) continue;
                    $label=strtolower(trim($a->textContent)); $path=(string)wp_parse_url($href,PHP_URL_PATH); $query=(string)wp_parse_url($href,PHP_URL_QUERY); $parentClass=$a->parentNode instanceof DOMElement ? strtolower($a->parentNode->getAttribute('class')) : '';
                    $inProductCard = preg_match('/(product|item-product|product-card|product-item)/i', $parentClass);
                    $paginationLink = preg_match('/(page|pagina|страниц|next|наступ|older|›|»|page=|paged=|offset=|pagination)/iu', $label.' '.$path.' '.$query.' '.$parentClass);
                    $categoryLink = preg_match('/(category|catalog|collection|subcategory|sub-category|product-category|shop-category|категор|каталог|колекц)/iu', $label.' '.$path.' '.$parentClass);
                    if (($paginationLink || ($categoryLink && !$inProductCard)) && count($q['seen'])+count($q['queue'])<500) $q['queue'][]=$href;
                }
            }
        }
        $q['queue']=array_values(array_unique(array_slice($q['queue'],0,500)));
        $q['done']=empty($q['queue']) || $q['scanned']>=500;
        set_transient($key,$q,DAY_IN_SECONDS); set_transient(self::ITEMS.$uid,$items,DAY_IN_SECONDS);
        wp_send_json_success(array('scanned'=>$q['scanned'],'added'=>$q['added'],'remaining'=>count($q['queue']),'done'=>$q['done'],'errors'=>count($q['errors']),'error_messages'=>array_slice($q['errors'],-10),'items'=>$items));
    }

    public function profile_save() {
        $this->auth(); $name=isset($_POST['name'])?sanitize_text_field(wp_unslash($_POST['name'])):''; $data=isset($_POST['data'])?json_decode(wp_unslash($_POST['data']),true):array();
        if (!$name || !is_array($data)) wp_send_json_error(array('message'=>'Вкажіть назву та параметри профілю.'),400);
        $encoded = wp_json_encode($data);
        if (!$encoded || strlen($encoded) > 50000) wp_send_json_error(array('message'=>'Профіль завеликий або має некоректний формат.'),400);
        $profiles=get_option('uap50_profiles',array()); if (!is_array($profiles)) $profiles=array();
        if (count($profiles) >= 100 && !isset($profiles[sanitize_key($name)])) wp_send_json_error(array('message'=>'Досягнуто ліміту 100 профілів.'),400);
        $id=sanitize_key($name); if ($id === '') $id = 'profile-' . substr(md5($name),0,8);
        $profiles[$id]=array('name'=>$name,'data'=>$data,'updated'=>current_time('mysql')); update_option('uap50_profiles',$profiles,false);
        wp_send_json_success(array('id'=>$id,'profiles'=>$profiles));
    }

    public function profile_list() {
        $this->auth(); $profiles=get_option('uap50_profiles',array()); wp_send_json_success(array('profiles'=>is_array($profiles)?$profiles:array()));
    }

    public function items_update() {
        $this->auth();
        $raw = isset($_POST['items']) ? wp_unslash($_POST['items']) : '';
        $incoming = json_decode($raw, true);
        if (!is_array($incoming) || count($incoming) > 1000) wp_send_json_error(array('message'=>'Некоректний набір даних.'),400);
        $current = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($current)) $current = array();
        $by_id = array();
        foreach ($incoming as $row) {
            if (!is_array($row) || empty($row['id'])) continue;
            $id = sanitize_text_field($row['id']);
            $images = array();
            foreach (array_slice((array)(isset($row['images'])?$row['images']:array()),0,50) as $image) {
                $image = $this->valid_url($image);
                if (!is_wp_error($image) && !in_array($image,$images,true)) $images[] = esc_url_raw($image);
            }
            $attributes = array();
            foreach ((array)(isset($row['attributes'])?$row['attributes']:array()) as $name=>$values) {
                $name = sanitize_text_field($name);
                if ($name === '') continue;
                $clean_values = array(); foreach ((array)$values as $value) if (is_scalar($value)) { $value = sanitize_text_field((string)$value); if ($value !== '') $clean_values[] = $value; } $attributes[$name] = array_values(array_unique($clean_values));
            }
            $row['title'] = sanitize_text_field(isset($row['title'])?$row['title']:'');
            $row['description'] = wp_kses_post(isset($row['description'])?$row['description']:'');
            $row['short_description'] = wp_kses_post(isset($row['short_description'])?$row['short_description']:'');
            $row['categories'] = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) (isset($row['categories']) ? $row['categories'] : array())))));
            $row['tags'] = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) (isset($row['tags']) ? $row['tags'] : array())))));
            $row['price'] = sanitize_text_field(isset($row['price'])?$row['price']:'');
            $row['price_currency'] = strtoupper(sanitize_text_field(isset($row['price_currency'])?$row['price_currency']:''));
            $variations = array();
            foreach (array_slice((array)(isset($row['variations'])?$row['variations']:array()),0,200) as $variant) {
                if (!is_array($variant)) continue;
                $variant_attributes = array();
                foreach ((array)(isset($variant['attributes'])?$variant['attributes']:array()) as $key=>$value) if (is_scalar($value)) $variant_attributes[sanitize_text_field($key)] = sanitize_text_field((string)$value);
                if (!$variant_attributes) continue;
                $variant_image = '';
                if (!empty($variant['image'])) {
                    $checked_image = $this->valid_url($variant['image']);
                    if (!is_wp_error($checked_image)) $variant_image = esc_url_raw($checked_image);
                }
                $variations[] = array(
                    'attributes'=>$variant_attributes,
                    'sku'=>isset($variant['sku'])?sanitize_text_field($variant['sku']):'',
                    'price'=>isset($variant['price'])?sanitize_text_field($variant['price']):'',
                    'image'=>$variant_image
                );
            }
            $by_id[$id] = array(
                'id' => $id,
                'title' => $row['title'],
                'description' => $row['description'],
                'short_description' => $row['short_description'],
                'categories' => $row['categories'],
                'tags' => $row['tags'],
                'price' => $row['price'],
                'price_currency' => $row['price_currency'],
                'images' => $images,
                'attributes' => $attributes,
                'variations' => $variations
            );
        }
        $saved = 0;
        foreach ($current as $index=>$old) {
            if (!empty($old['id']) && isset($by_id[$old['id']])) {
                $current[$index] = array_merge($old,$by_id[$old['id']]);
                $saved++;
            }
        }
        set_transient(self::ITEMS . get_current_user_id(),$current,DAY_IN_SECONDS);
        wp_send_json_success(array('saved'=>$saved,'items'=>$current));
    }

    private function csv_price($raw) {
        $value = preg_replace('/[^0-9,.\-]/u', '', html_entity_decode(wp_strip_all_tags((string) $raw), ENT_QUOTES, 'UTF-8'));
        if ($value === '' || $value === '-') return '';
        $comma = strrpos($value, ',');
        $dot = strrpos($value, '.');
        if ($comma !== false && $dot !== false) {
            if ($comma > $dot) $value = str_replace(',', '.', str_replace('.', '', $value));
            else $value = str_replace(',', '', $value);
        } elseif ($comma !== false) {
            $parts = explode(',', $value);
            $value = count($parts) === 2 && strlen(end($parts)) <= 2 ? str_replace(',', '.', $value) : str_replace(',', '', $value);
        } elseif ($dot !== false && substr_count($value, '.') > 1) {
            $parts = explode('.', $value);
            $decimal = array_pop($parts);
            $value = implode('', $parts) . (strlen($decimal) <= 2 ? '.' . $decimal : $decimal);
        }
        return is_numeric($value) ? $value : '';
    }

    public function export_profile() {
        $this->auth();
        $profile = isset($_POST['profile']) ? sanitize_key($_POST['profile']) : 'csv';
        $allowed = array('prom','rozetka','woocommerce','opencart','virtuemart','joomshopping','wordpress');
        if (!in_array($profile, $allowed, true)) wp_send_json_error(array('message'=>'Невідомий профіль експорту.'),400);
        $items = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($items)) $items = array();
        if (isset($_POST['selected_json'])) {
            $selected = json_decode(wp_unslash($_POST['selected_json']), true);
            if (!is_array($selected) || !$selected) wp_send_json_error(array('message'=>'Оберіть хоча б один матеріал для експорту.'),400);
            $items = array_values(array_filter($items, function($item) use ($selected) {
                return !empty($item['id']) && in_array($item['id'], $selected, true);
            }));
            if (!$items) wp_send_json_error(array('message'=>'Вибрані матеріали не знайдено.'),400);
        }
        if (!$items) wp_send_json_error(array('message'=>'Немає матеріалів для експорту.'),400);
        $delimiter = isset($_POST['delimiter']) ? substr(sanitize_text_field(wp_unslash($_POST['delimiter'])),0,1) : ';';
        if ($delimiter === '') $delimiter = ';';

        if ($profile === 'prom') {
            $attribute_names = array();
            foreach ($items as $item) foreach ((array)(isset($item['attributes'])?$item['attributes']:array()) as $name=>$values) {
                if (in_array(strtolower((string)$name),array('sku','brand','gtin','gtin13','mpn'),true)) continue;
                if (!in_array((string)$name,$attribute_names,true) && count($attribute_names)<20) $attribute_names[]=(string)$name;
            }
            $header = array('Код_товару','Назва_позиції','Назва_позиції_укр','Опис','Опис_укр','Тип_товару','Ціна','Валюта','Посилання_зображення','Кількість','Наявність','Виробник','Код_маркування_(GTIN)','Номер_пристрою_(MPN)','Ідентифікатор_товару','Унікальний_ідентифікатор','ID_групи_різновидів','Номер_групи','Назва_групи','Посилання_підрозділу');
            foreach ($attribute_names as $unused) { $header[]='Назва_Характеристики'; $header[]='Одиниця_виміру_Характеристики'; $header[]='Значення_Характеристики'; }
            nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-prom.csv');
            $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,$header,$delimiter);
            foreach ($items as $item) {
                $attrs=isset($item['attributes'])&&is_array($item['attributes'])?$item['attributes']:array();
                $variants=isset($item['variations'])&&is_array($item['variations'])&&$item['variations']?$item['variations']:array(null);
                $source=isset($item['source_url'])?$item['source_url']:'';
                $product_id='uap-'.substr(sha1($source),0,16);
                $group_id=!empty($item['variations'])?(string)(hexdec(substr(sha1($source),0,7))%999999999+1):'';
                $parent_skus=isset($attrs['sku'])?(array)$attrs['sku']:array();
                foreach ($variants as $variant_index=>$variant) {
                    $variant_attrs=is_array($variant)&&!empty($variant['attributes'])?(array)$variant['attributes']:array();
                    $sku=is_array($variant)&&!empty($variant['sku'])?$variant['sku']:(!empty($parent_skus[0])?$parent_skus[0]:$product_id);
                    if ($variant_index>0 && (!is_array($variant)||empty($variant['sku'])) && !empty($parent_skus[0])) $sku=$parent_skus[0].'-'.($variant_index+1);
                    $sku=function_exists('mb_substr')?mb_substr(sanitize_text_field($sku),0,25):substr(sanitize_text_field($sku),0,25);
                    $raw_price=is_array($variant)&&isset($variant['price'])&&$variant['price']!==''?$variant['price']:(isset($item['price'])?$item['price']:'');
                    $price_text=html_entity_decode(wp_strip_all_tags((string)$raw_price),ENT_QUOTES,'UTF-8');
                    $currency=!empty($item['price_currency'])?strtoupper($item['price_currency']):'';
                    if (!$currency && preg_match('/\b(UAH|USD|EUR|GBP|PLN|CHF|JPY|KZT|MDL|BYN)\b/i',$price_text,$m)) $currency=strtoupper($m[1]);
                    elseif (!$currency && (strpos($price_text,'грн')!==false || strpos($price_text,'₴')!==false)) $currency='UAH';
                    elseif (!$currency && strpos($price_text,'$')!==false) $currency='USD';
                    elseif (!$currency && strpos($price_text,'€')!==false) $currency='EUR';
                    elseif (!$currency && strpos($price_text,'£')!==false) $currency='GBP';
                    $numeric=preg_replace('/[^0-9,.\-]/u','',$price_text); $comma=strrpos($numeric,','); $dot=strrpos($numeric,'.');
                    if ($comma!==false && $dot!==false) $numeric=$comma>$dot?str_replace(',','.',str_replace('.','',$numeric)):str_replace(',','',$numeric);
                    elseif ($comma!==false) { $p=explode(',',$numeric); $numeric=count($p)===2&&strlen(end($p))<=2?str_replace(',','.',$numeric):str_replace(',','',$numeric); }
                    elseif ($dot!==false && substr_count($numeric,'.')>1) { $p=explode('.',$numeric); $d=array_pop($p); $numeric=implode('',$p).(strlen($d)<=2?'.'.$d:$d); }
                    $images=(array)(isset($item['images'])?$item['images']:array()); if (is_array($variant)&&!empty($variant['image'])) array_unshift($images,$variant['image']);
                    $brand=isset($attrs['brand'])?implode('|',(array)$attrs['brand']):'';
                    $gtin=isset($attrs['gtin13'])?implode('|',(array)$attrs['gtin13']):(isset($attrs['gtin'])?implode('|',(array)$attrs['gtin']):'');
                    $mpn=isset($attrs['mpn'])?implode('|',(array)$attrs['mpn']):'';
                    $row=array($sku,isset($item['title'])?$item['title']:'',isset($item['title'])?$item['title']:'',
                        isset($item['description'])?wp_strip_all_tags($item['description']):'',isset($item['description'])?wp_strip_all_tags($item['description']):'',
                        'r',is_numeric($numeric)?$numeric:'',$currency,implode(', ',array_values(array_unique($images))),
                        isset($item['stock_quantity'])&&$item['stock_quantity']!==''?(int)$item['stock_quantity']:'',
                        isset($item['availability'])&&$item['availability']==='instock'?'+':(isset($item['availability'])&&$item['availability']==='outofstock'?'-':''),
                        $brand,$gtin,$mpn,$product_id.'-'.($variant_index+1),'',$group_id,'',
                        !empty($item['categories'][0])?$item['categories'][0]:'','');
                    foreach ($attribute_names as $name) {
                        $values=isset($attrs[$name])?(array)$attrs[$name]:array();
                        foreach ($variant_attrs as $variant_name=>$variant_value) if (sanitize_key($variant_name)===sanitize_key($name)) { $values=(array)$variant_value; break; }
                        $row[]=$name; $row[]=''; $row[]=implode(' | ',$values);
                    }
                    fputcsv($out,$row,$delimiter);
                }
            }
            fclose($out); exit;
        }

        if ($profile === 'rozetka') {
            nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-rozetka-external-excel.csv');
            $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF");
            fputcsv($out,array('Категорія','Назва товару','Ціна','Валюта','Наявність','Кількість','Артикул','Бренд','Фото','Опис','Характеристики','Посилання_джерела'),$delimiter);
            foreach ($items as $item) {
                $attrs=isset($item['attributes'])&&is_array($item['attributes'])?$item['attributes']:array();
                $variants=isset($item['variations'])&&is_array($item['variations'])&&$item['variations']?$item['variations']:array(null);
                foreach ($variants as $variant) {
                    $variant_attrs=is_array($variant)&&!empty($variant['attributes'])?(array)$variant['attributes']:array();
                    $sku_values=isset($attrs['sku'])?(array)$attrs['sku']:array();
                    $sku=is_array($variant)&&!empty($variant['sku'])?$variant['sku']:(!empty($sku_values[0])?$sku_values[0]:'');
                    $raw_price=is_array($variant)&&isset($variant['price'])&&$variant['price']!==''?$variant['price']:(isset($item['price'])?$item['price']:'');
                    $price_text=html_entity_decode(wp_strip_all_tags((string)$raw_price),ENT_QUOTES,'UTF-8');
                    $currency=!empty($item['price_currency'])?$item['price_currency']:'';
                    if (!$currency && preg_match('/\b(UAH|USD|EUR|GBP|PLN|CHF)\b/i',$price_text,$m)) $currency=strtoupper($m[1]);
                    elseif (!$currency && (strpos($price_text,'грн')!==false || strpos($price_text,'₴')!==false)) $currency='UAH';
                    elseif (!$currency && strpos($price_text,'$')!==false) $currency='USD';
                    elseif (!$currency && strpos($price_text,'€')!==false) $currency='EUR';
                    $numeric=preg_replace('/[^0-9,.\-]/u','',$price_text); $comma=strrpos($numeric,','); $dot=strrpos($numeric,'.');
                    if ($comma!==false && $dot!==false) $numeric=$comma>$dot?str_replace(',','.',str_replace('.','',$numeric)):str_replace(',','',$numeric);
                    elseif ($comma!==false) { $p=explode(',',$numeric); $numeric=count($p)===2&&strlen(end($p))<=2?str_replace(',','.',$numeric):str_replace(',','',$numeric); }
                    $images=(array)(isset($item['images'])?$item['images']:array()); if (is_array($variant)&&!empty($variant['image'])) array_unshift($images,$variant['image']);
                    $characteristics=array();
                    foreach ($attrs as $name=>$values) {
                        if (in_array(strtolower((string)$name),array('sku','brand'),true)) continue;
                        $value=(array)$values;
                        foreach ($variant_attrs as $variant_name=>$variant_value) if (sanitize_key($variant_name)===sanitize_key($name)) { $value=(array)$variant_value; break; }
                        if ($value) $characteristics[]=$name.': '.implode(' / ',$value);
                    }
                    $row=array(!empty($item['categories'][0])?$item['categories'][0]:'',isset($item['title'])?$item['title']:'',
                        is_numeric($numeric)?$numeric:'',$currency,
                        isset($item['availability'])&&$item['availability']==='instock'?'В наявності':(isset($item['availability'])&&$item['availability']==='outofstock'?'Немає в наявності':''),
                        isset($item['stock_quantity'])&&$item['stock_quantity']!==''?(int)$item['stock_quantity']:'',
                        $sku,isset($attrs['brand'])?implode('|',(array)$attrs['brand']):'',implode(';',array_values(array_unique($images))),
                        isset($item['description'])?wp_strip_all_tags($item['description']):'',implode('; ',$characteristics),isset($item['source_url'])?$item['source_url']:'');
                    fputcsv($out,$row,$delimiter);
                }
            }
            fclose($out); exit;
        }

        if ($profile === 'woocommerce') {
            $attribute_names=array();
            foreach ($items as $item) foreach ((array)(isset($item['attributes'])?$item['attributes']:array()) as $name=>$values) {
                if (strtolower((string)$name)==='sku') continue;
                if (!in_array((string)$name,$attribute_names,true)&&count($attribute_names)<10) $attribute_names[]=(string)$name;
            }
            $header=array('Type','SKU','Name','Published','Short description','Description','Regular price','Categories','Tags','Images','Parent');
            foreach ($attribute_names as $i=>$name) { $n=$i+1; $header[]='Attribute '.$n.' name'; $header[]='Attribute '.$n.' value(s)'; $header[]='Attribute '.$n.' visible'; $header[]='Attribute '.$n.' global'; $header[]='Attribute '.$n.' default'; }
            nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-woocommerce.csv');
            $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,$header,$delimiter);
            foreach ($items as $item) {
                $attrs=isset($item['attributes'])&&is_array($item['attributes'])?$item['attributes']:array();
                $sku_values=isset($attrs['sku'])?(array)$attrs['sku']:array();
                $parent_sku=!empty($sku_values[0])?sanitize_text_field($sku_values[0]):'UAP-'.strtoupper(substr(hash('sha256',isset($item['source_url'])?$item['source_url']:wp_json_encode($item)),0,12));
                $variations=isset($item['variations'])&&is_array($item['variations'])?$item['variations']:array();
                $images=implode(', ',(array)(isset($item['images'])?$item['images']:array()));
                $categories=implode(', ',(array)(isset($item['categories'])?$item['categories']:array()));
                $tags=implode(', ',(array)(isset($item['tags'])?$item['tags']:array()));
                $base=array(count($variations)?'variable':'simple',$parent_sku,isset($item['title'])?$item['title']:'',0,
                    isset($item['short_description'])?wp_strip_all_tags($item['short_description']):'',
                    isset($item['description'])?wp_strip_all_tags($item['description']):'',
                    count($variations)?'':$this->csv_price(isset($item['price'])?$item['price']:''),
                    $categories,$tags,$images,'');
                foreach ($attribute_names as $name) { $values=isset($attrs[$name])?(array)$attrs[$name]:array(); $base[]=$name; $base[]=implode(', ',$values); $base[]=1; $base[]=0; $base[]=isset($values[0])?$values[0]:''; }
                fputcsv($out,$base,$delimiter);
                foreach ($variations as $index=>$variant) {
                    if (!is_array($variant)) continue;
                    $variant_attrs=isset($variant['attributes'])&&is_array($variant['attributes'])?$variant['attributes']:array();
                    $variant_sku=!empty($variant['sku'])?sanitize_text_field($variant['sku']):$parent_sku.'-'.($index+1);
                    $row=array('variation',$variant_sku,'',0,'','',$this->csv_price(isset($variant['price'])?$variant['price']:''),'','',!empty($variant['image'])?$variant['image']:'',$parent_sku);
                    foreach ($attribute_names as $name) {
                        $value='';
                        foreach ($variant_attrs as $key=>$candidate) if (sanitize_title($key)===sanitize_title($name)) { $value=$candidate; break; }
                        $row[]=$name; $row[]=is_array($value)?implode(', ',$value):(string)$value; $row[]=1; $row[]=0; $row[]='';
                    }
                    fputcsv($out,$row,$delimiter);
                }
            }
            fclose($out); exit;
        }

        $maps=array(
            'opencart'=>array('product_name'=>'title','description'=>'description','price'=>'price','image'=>'images','sku'=>'sku','attributes'=>'attributes','variations'=>'variations','source_url'=>'source_url'),
            'virtuemart'=>array('product_sku'=>'sku','product_name'=>'title','product_desc'=>'description','product_price'=>'price','file_url'=>'images','attributes'=>'attributes','variations'=>'variations','source_url'=>'source_url'),
            'joomshopping'=>array('product_name'=>'title','description'=>'description','product_price'=>'price','image'=>'images','product_ean'=>'sku','attributes'=>'attributes','variations'=>'variations','source_url'=>'source_url'),
            'wordpress'=>array('post_title'=>'title','post_content'=>'description','post_status'=>'status','post_type'=>'type','featured_image'=>'images','categories'=>'categories','attributes'=>'attributes','source_url'=>'source_url')
        );
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-'.$profile.'.csv');
        $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,array_keys($maps[$profile]),$delimiter);
        foreach ($items as $item) {
            $row=array();
            foreach ($maps[$profile] as $field) {
                $value='';
                if ($field==='sku') { $sku=isset($item['attributes']['sku'])?$item['attributes']['sku']:''; $value=is_array($sku)?implode('|',$sku):$sku; }
                elseif ($field==='attributes'||$field==='variations') $value=wp_json_encode(isset($item[$field])?$item[$field]:array(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                elseif ($field==='categories') $value=implode('|',(array)(isset($item['categories'])?$item['categories']:array()));
                elseif ($field==='images') $value=implode('|',(array)(isset($item['images'])?$item['images']:array()));
                elseif ($field==='description') $value=wp_strip_all_tags(isset($item['description'])?$item['description']:'');
                elseif ($field==='type') $value=!empty($item['variations'])?'variable':'simple';
                elseif ($field==='published') $value=0;
                elseif ($field==='status') $value='draft';
                elseif ($field==='source_url') $value=isset($item['source_url'])?$item['source_url']:'';
                elseif (isset($item[$field])) $value=$item[$field];
                $row[]=$value;
            }
            fputcsv($out,$row,$delimiter);
        }
        fclose($out); exit;
    }
    /**
     * Start a resumable publisher. Only the selected IDs are stored; source records
     * remain in the per-user collection transient to keep job state small.
     */
    public function publish_start() {
        $this->auth();
        $items = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($items) || !$items) wp_send_json_error(array('message' => 'Немає зібраних матеріалів.'), 400);
        $selected = isset($_POST['selected_json']) ? json_decode(wp_unslash($_POST['selected_json']), true) : null;
        if (!is_array($selected) || !$selected) wp_send_json_error(array('message' => 'Оберіть хоча б один матеріал для публікації.'), 400);
        $selected = array_values(array_unique(array_map('sanitize_text_field', $selected)));
        $available = array();
        foreach ($items as $item) if (!empty($item['id'])) $available[$item['id']] = true;
        $selected = array_values(array_filter($selected, function($id) use ($available) { return isset($available[$id]); }));
        if (!$selected) wp_send_json_error(array('message' => 'Вибрані матеріали не знайдено. Оновіть результати та спробуйте ще раз.'), 400);
        $type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $status = isset($_POST['post_status']) ? sanitize_key($_POST['post_status']) : 'draft';
        if (!in_array($type, array('product', 'post', 'page'), true)) wp_send_json_error(array('message' => 'Непідтримуваний тип публікації.'), 400);
        if ($type === 'product' && !class_exists('WooCommerce')) wp_send_json_error(array('message' => 'Для публікації товарів потрібен активний WooCommerce.'), 400);
        if (!in_array($status, array('draft', 'publish'), true)) $status = 'draft';
        $job = array(
            'ids' => $selected,
            'index' => 0,
            'type' => $type,
            'status' => $status,
            'created' => array(),
            'duplicates' => 0,
            'errors' => array(),
            'started' => time()
        );
        set_transient(self::PUBLISH . get_current_user_id(), $job, DAY_IN_SECONDS);
        wp_send_json_success(array('started' => true, 'total' => count($selected), 'type' => $type, 'status' => $status));
    }

    /**
     * Process one selected item per AJAX request so large imports do not time out
     * and the UI can display real progress and per-item errors.
     */
    public function publish_step() {
        $this->auth();
        $uid = get_current_user_id();
        $key = self::PUBLISH . $uid;
        $job = get_transient($key);
        if (!is_array($job) || empty($job['ids'])) wp_send_json_error(array('message' => 'Немає активного завдання публікації.'), 400);
        $items = get_transient(self::ITEMS . $uid);
        if (!is_array($items)) $items = array();
        $total = count($job['ids']);
        $last = null;
        if ($job['index'] < $total) {
            $wanted = $job['ids'][$job['index']];
            $item = null;
            foreach ($items as $candidate) if (!empty($candidate['id']) && $candidate['id'] === $wanted) { $item = $candidate; break; }
            if (!$item) {
                $job['errors'][] = array('id' => $wanted, 'title' => '', 'message' => 'Матеріал більше не знайдено у наборі.');
                $last = array('status' => 'error', 'title' => '', 'message' => 'Матеріал не знайдено.');
            } else {
                $result = $this->publish_one($item, $job['type'], $job['status']);
                if (is_wp_error($result)) {
                    $message = $result->get_error_message();
                    $job['errors'][] = array('id' => $wanted, 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                    $last = array('status' => 'error', 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                } elseif (!empty($result['duplicate'])) {
                    $job['duplicates']++;
                    $last = array('status' => 'duplicate', 'title' => isset($item['title']) ? $item['title'] : '');
                } else {
                    $job['created'][] = $result;
                    $last = array('status' => 'created', 'title' => $result['title'], 'id' => $result['id'], 'images' => isset($result['images']) ? $result['images'] : 0, 'variations' => isset($result['variations']) ? $result['variations'] : 0, 'variation_errors' => isset($result['variation_errors']) ? $result['variation_errors'] : array());
                }
            }
            $job['index']++;
            set_transient($key, $job, DAY_IN_SECONDS);
        }
        $done = $job['index'] >= $total;
        if ($done) delete_transient($key);
        wp_send_json_success(array(
            'processed' => $job['index'],
            'total' => $total,
            'percent' => $total ? (int) floor(($job['index'] / $total) * 100) : 100,
            'done' => $done,
            'last' => $last,
            'created' => $done ? $job['created'] : array(),
            'duplicates' => $job['duplicates'],
            'errors' => $done ? $job['errors'] : array(),
            'error_count' => count($job['errors'])
        ));
    }

    private function publish_one($item, $type, $status) {
        if ($type === 'product') {
            $result = UAP50_Data::publish_woocommerce($item, $status);
            if (is_wp_error($result) || !empty($result['duplicate'])) return $result;
            return array('id' => $result['id'], 'title' => $result['title'], 'images' => $result['images'], 'variations' => $result['variations'], 'variation_errors' => isset($result['variation_errors']) ? $result['variation_errors'] : array());
        }
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        if (!$source) return new WP_Error('uap50_source', 'У матеріалу немає коректного URL джерела.');
        $existing = get_posts(array(
            'post_type' => $type,
            'post_status' => 'any',
            'meta_key' => '_uap50_source_url',
            'meta_value' => $source,
            'fields' => 'ids',
            'numberposts' => 1
        ));
        if ($existing) return array('duplicate' => true, 'id' => (int) $existing[0]);
        $title = sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви');
        $post_date = current_time('mysql');
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $post_date = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
        $post_id = wp_insert_post(array(
            'post_type' => $type,
            'post_status' => $status,
            'post_title' => $title,
            'post_content' => wp_kses_post(isset($item['description']) ? $item['description'] : ''),
            'post_excerpt' => wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''),
            'post_date' => $post_date,
            'post_date_gmt' => get_gmt_from_date($post_date),
            'meta_input' => array(
                '_uap50_source_url' => $source,
                '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
            )
        ), true);
        if (is_wp_error($post_id) || !$post_id) return is_wp_error($post_id) ? $post_id : new WP_Error('uap50_insert', 'WordPress не створив матеріал.');
        if (!empty($item['categories']) && is_object_in_taxonomy($type, 'category')) {
            $term_ids = array();
            foreach ((array) $item['categories'] as $name) {
                $name = sanitize_text_field($name);
                if ($name === '') continue;
                $term = term_exists($name, 'category');
                if (!$term) $term = wp_insert_term($name, 'category');
                if (!is_wp_error($term) && $term) $term_ids[] = (int) (is_array($term) ? $term['term_id'] : $term);
            }
            if ($term_ids) wp_set_post_categories($post_id, array_values(array_unique($term_ids)), false);
        }
        if (!empty($item['tags']) && is_object_in_taxonomy($type, 'post_tag')) wp_set_post_tags($post_id, array_map('sanitize_text_field', (array) $item['tags']), false);
        $image_ids = array();
        foreach (array_slice((array) (isset($item['images']) ? $item['images'] : array()), 0, 15) as $image_url) {
            if (!UAP50_Data::is_safe_remote_url($image_url)) continue;
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment = media_sideload_image(esc_url_raw($image_url), $post_id, null, 'id');
            if (!is_wp_error($attachment) && $attachment) $image_ids[] = (int) $attachment;
        }
        $image_count = count($image_ids);
        if ($image_ids) set_post_thumbnail($post_id, array_shift($image_ids));
        return array('id' => (int) $post_id, 'title' => $title, 'images' => $image_count, 'variations' => 0);
    }

    public function publish_advanced() {
        $this->auth();
        $items=get_transient(self::ITEMS.get_current_user_id()); if (!is_array($items)) $items=array();
        $selected=isset($_POST['selected_json'])?json_decode(wp_unslash($_POST['selected_json']),true):(isset($_POST['selected'])?(array)wp_unslash($_POST['selected']):array()); if (!is_array($selected)||!$selected) wp_send_json_error(array('message'=>'Оберіть хоча б один матеріал для публікації.'),400); $items=array_values(array_filter($items,function($it)use($selected){return in_array($it['id'],$selected,true);}));
        $type=isset($_POST['post_type'])?sanitize_key($_POST['post_type']):'product'; $status=isset($_POST['post_status'])?sanitize_key($_POST['post_status']):'draft';
        if (!in_array($type,array('product','post','page'),true)) wp_send_json_error(array('message'=>'Непідтримуваний тип.'),400); if ($type==='product' && !class_exists('WooCommerce')) wp_send_json_error(array('message'=>'Для публікації товарів потрібен WooCommerce.'),400);
        if (!in_array($status,array('draft','publish'),true)) $status='draft';
        $created=array(); $dupes=0;
        if ($type === 'product') {
            foreach ($items as $item) {
                $published = UAP50_Data::publish_woocommerce($item, $status);
                if (is_wp_error($published)) {
                    $created[] = array('id'=>0,'title'=>isset($item['title'])?$item['title']:'','error'=>$published->get_error_message());
                } elseif (!empty($published['duplicate'])) {
                    $dupes++;
                } else {
                    $created[] = array('id'=>$published['id'],'title'=>$published['title'],'images'=>$published['images'],'variations'=>$published['variations']);
                }
            }
            wp_send_json_success(array('created'=>$created,'count'=>count(array_filter($created,function($x){return !empty($x['id']);})),'duplicates'=>$dupes));
        }
        foreach ($items as $item) {
            $source=esc_url_raw(isset($item['source_url'])?$item['source_url']:''); if (!$source) continue;
            $found=get_posts(array('post_type'=>$type==='product'?'product':$type,'post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
            if ($found) {$dupes++;continue;}
            $title=sanitize_text_field(isset($item['title'])?$item['title']:'Без назви'); $desc=wp_kses_post(isset($item['description'])?$item['description']:''); $excerpt=wp_kses_post(isset($item['short_description'])?$item['short_description']:'');
            if ($type==='product') {
                $p=new WC_Product_Simple(); $p->set_name($title); $p->set_status($status); $p->set_description($desc);
                $raw=preg_replace('/[^0-9,.]/u','',isset($item['price'])?$item['price']:''); if (substr_count($raw,',')===1 && strpos($raw,'.')===false) $raw=str_replace(',','.',$raw); else $raw=str_replace(',','',$raw);
                if ($raw!=='' && is_numeric($raw)) $p->set_regular_price(wc_format_decimal($raw));
                $p->update_meta_data('_uap50_source_url',$source);
                if (!empty($item['categories']) && is_array($item['categories'])) { $cat_ids=array(); foreach ($item['categories'] as $cat_name) { $term=term_exists($cat_name,'product_cat'); if (!$term) $term=wp_insert_term($cat_name,'product_cat'); if (!is_wp_error($term)) $cat_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($cat_ids) $p->set_category_ids(array_values(array_unique($cat_ids))); }
                if (!empty($item['tags']) && is_array($item['tags'])) wp_set_object_terms($p->get_id(), array_map('sanitize_text_field', $item['tags']), 'product_tag', false);
                if (!empty($item['attributes']) && is_array($item['attributes'])) {
                    $wcattrs=array(); $pos=0;
                    foreach ($item['attributes'] as $k=>$v) {
                        $k=sanitize_text_field($k); $v=sanitize_text_field($v); $p->update_meta_data('uap50_'.sanitize_key($k),$v); if ($k==='sku') continue;
                        if (class_exists('WC_Product_Attribute')) { $a=new WC_Product_Attribute(); $a->set_id(0); $a->set_name($k); $a->set_options(array($v)); $a->set_position($pos++); $a->set_visible(true); $a->set_variation(false); $wcattrs[]=$a; }
                    }
                    if ($wcattrs) $p->set_attributes($wcattrs);
                    if (!empty($item['attributes']['sku']) && !wc_get_product_id_by_sku($item['attributes']['sku'])) $p->set_sku(sanitize_text_field($item['attributes']['sku']));
                }
                $id=$p->save();
            } else {
                $post_data = array(
                    'post_type' => $type,
                    'post_status' => $status,
                    'post_title' => $title,
                    'post_content' => $desc,
                    'post_excerpt' => $excerpt,
                    'meta_input' => array(
                        '_uap50_source_url' => $source,
                        '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
                    )
                );
                if (!empty($item['published_at']) && strtotime($item['published_at'])) {
                    $post_data['post_date'] = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
                    $post_data['post_date_gmt'] = get_gmt_from_date($post_data['post_date']);
                }
                $id = wp_insert_post($post_data, true);
            }
            if (is_wp_error($id) || !$id) continue;
            if ($type !== 'product' && !empty($item['categories']) && is_array($item['categories'])) { $term_ids=array(); foreach ($item['categories'] as $term_name) { $term=term_exists($term_name,'category'); if (!$term) $term=wp_insert_term($term_name,'category'); if (!is_wp_error($term)) $term_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($term_ids) wp_set_post_categories($id,array_values(array_unique($term_ids)),false); }
            if ($type !== 'product' && !empty($item['tags']) && is_array($item['tags'])) wp_set_post_tags($id,$item['tags'],false);
            $gallery=array(); foreach ((array)(isset($item['images'])?$item['images']:array()) as $idx=>$img) {
                if ($idx>=15) break; if (!UAP50_Data::is_safe_remote_url($img)) continue;
                require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/image.php';
                $att=media_sideload_image(esc_url_raw($img),$id,null,'id'); if (!is_wp_error($att) && $att) $gallery[]=(int)$att;
            }
            $imageCount = count($gallery);
            if ($gallery) { set_post_thumbnail($id,array_shift($gallery)); if ($type==='product' && $gallery) update_post_meta($id,'_product_image_gallery',implode(',',$gallery)); }
            $created[]=array('id'=>(int)$id,'title'=>$title,'images'=>$imageCount);
        }
        wp_send_json_success(array('created'=>$created,'count'=>count($created),'duplicates'=>$dupes));
    }

}
new UAP50_Advanced();
) !== false) $currency = 'USD';
                    elseif (strpos($price_text, '€') !== false) $currency = 'EUR';
                    elseif (strpos($price_text, '£') !== false) $currency = 'GBP';
                    if ($currency === '' && !empty($item['price_currency'])) $currency = sanitize_text_field($item['price_currency']);
                    $numeric_price = preg_replace('/[^0-9,.\-]/u', '', $price_text);
                    $comma_pos = strrpos($numeric_price, ','); $dot_pos = strrpos($numeric_price, '.');
                    if ($comma_pos !== false && $dot_pos !== false) {
                        if ($comma_pos > $dot_pos) $numeric_price = str_replace(',', '.', str_replace('.', '', $numeric_price));
                        else $numeric_price = str_replace(',', '', $numeric_price);
                    } elseif ($comma_pos !== false) {
                        $parts = explode(',', $numeric_price);
                        $numeric_price = count($parts) === 2 && strlen(end($parts)) <= 2 ? str_replace(',', '.', $numeric_price) : str_replace(',', '', $numeric_price);
                    }
                    $brand = isset($attrs['brand']) ? implode('|', (array) $attrs['brand']) : '';
                    $gtin = isset($attrs['gtin13']) ? implode('|', (array) $attrs['gtin13']) : (isset($attrs['gtin']) ? implode('|', (array) $attrs['gtin']) : '');
                    $mpn = isset($attrs['mpn']) ? implode('|', (array) $attrs['mpn']) : '';
                    $images = (array) (isset($item['images']) ? $item['images'] : array());
                    if (is_array($variant) && !empty($variant['image'])) array_unshift($images, $variant['image']);
                    $images = implode(', ', array_values(array_unique($images)));
                    $row = array(
                        $sku,
                        isset($item['title']) ? $item['title'] : '',
                        isset($item['title']) ? $item['title'] : '',
                        isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                        isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                        'r',
                        is_numeric($numeric_price) ? $numeric_price : '',
                        $currency,
                        $images,
                        isset($item['stock_quantity']) && $item['stock_quantity'] !== '' ? (int) $item['stock_quantity'] : '',
                        isset($item['availability']) && $item['availability'] === 'instock' ? '+' : (isset($item['availability']) && $item['availability'] === 'outofstock' ? '-' : ''),
                        $brand,
                        $gtin,
                        $mpn,
                        $product_id . '-' . ($variant_index + 1),
                        '',
                        $group_id,
                        '',
                        !empty($item['categories'][0]) ? $item['categories'][0] : '',
                        ''
                    );
                    foreach ($attribute_names as $name) {
                        $value = isset($attrs[$name]) ? (array) $attrs[$name] : array();
                        if ($variant_attrs) {
                            foreach ($variant_attrs as $variant_name => $variant_value) {
                                if (sanitize_key($variant_name) === sanitize_key($name)) {
                                    $value = (array) $variant_value;
                                    break;
                                }
                            }
                        }
                        $row[] = $name;
                        $row[] = '';
                        $row[] = implode(' | ', $value);
                    }
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        if ($profile === 'woocommerce') {
            $attribute_names = array();
            foreach ($items as $item) {
                foreach ((array) (isset($item['attributes']) ? $item['attributes'] : array()) as $name => $values) {
                    if (strtolower((string) $name) === 'sku') continue;
                    if (!in_array((string) $name, $attribute_names, true) && count($attribute_names) < 10) $attribute_names[] = (string) $name;
                }
            }
            $header = array('Type','SKU','Name','Published','Short description','Description','Regular price','Categories','Tags','Images','Parent');
            foreach ($attribute_names as $index => $name) {
                $n = $index + 1;
                $header[] = 'Attribute ' . $n . ' name';
                $header[] = 'Attribute ' . $n . ' value(s)';
                $header[] = 'Attribute ' . $n . ' visible';
                $header[] = 'Attribute ' . $n . ' global';
                $header[] = 'Attribute ' . $n . ' default';
            }
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=ua-parser-woocommerce.csv');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, $delimiter);
            foreach ($items as $item) {
                $attrs = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
                $sku_values = isset($attrs['sku']) ? (array) $attrs['sku'] : array();
                $parent_sku = !empty($sku_values[0]) ? sanitize_text_field($sku_values[0]) : 'UAP-' . strtoupper(substr(hash('sha256', isset($item['source_url']) ? $item['source_url'] : wp_json_encode($item)), 0, 12));
                $variations = isset($item['variations']) && is_array($item['variations']) ? $item['variations'] : array();
                $image_list = implode(', ', (array) (isset($item['images']) ? $item['images'] : array()));
                $categories = implode(', ', (array) (isset($item['categories']) ? $item['categories'] : array()));
                $tags = implode(', ', (array) (isset($item['tags']) ? $item['tags'] : array()));
                $base = array(
                    count($variations) ? 'variable' : 'simple',
                    $parent_sku,
                    isset($item['title']) ? $item['title'] : '',
                    0,
                    isset($item['short_description']) ? wp_strip_all_tags($item['short_description']) : '',
                    isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                    count($variations) ? '' : (isset($item['price']) ? $item['price'] : ''),
                    $categories,
                    $tags,
                    $image_list,
                    ''
                );
                foreach ($attribute_names as $name) {
                    $values = isset($attrs[$name]) ? (array) $attrs[$name] : array();
                    $base[] = $name;
                    $base[] = implode('|', $values);
                    $base[] = 1;
                    $base[] = 0;
                    $base[] = isset($values[0]) ? $values[0] : '';
                }
                fputcsv($out, $base, $delimiter);
                foreach ($variations as $vindex => $variant) {
                    if (!is_array($variant)) continue;
                    $variant_attrs = isset($variant['attributes']) && is_array($variant['attributes']) ? $variant['attributes'] : array();
                    $variant_sku = !empty($variant['sku']) ? sanitize_text_field($variant['sku']) : $parent_sku . '-' . ($vindex + 1);
                    $row = array('variation', $variant_sku, '', 0, '', '', isset($variant['price']) ? $variant['price'] : '', '', '', !empty($variant['image']) ? $variant['image'] : '', $parent_sku);
                    foreach ($attribute_names as $name) {
                        $value = '';
                        foreach ($variant_attrs as $key => $candidate) if (sanitize_title($key) === sanitize_title($name)) { $value = $candidate; break; }
                        $row[] = $name;
                        $row[] = is_array($value) ? implode('|', $value) : (string) $value;
                        $row[] = 1;
                        $row[] = 0;
                        $row[] = '';
                    }
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-'.$profile.'.csv');
        $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,array_keys($maps[$profile]),$delimiter);
        foreach ($items as $item) {
            $row=array();
            foreach ($maps[$profile] as $field) {
                $v='';
                if ($field==='sku') { $sku=isset($item['attributes']['sku'])?$item['attributes']['sku']:''; $v=is_array($sku)?implode('|',$sku):$sku; }
                elseif ($field==='attributes' || $field==='variations') $v=wp_json_encode(isset($item[$field])?$item[$field]:array(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                elseif ($field==='categories') $v=implode('|',(array)(isset($item['categories'])?$item['categories']:array()));
                elseif ($field==='images') $v=implode('|',(array)(isset($item['images'])?$item['images']:array()));
                elseif ($field==='description') $v=wp_strip_all_tags(isset($item['description'])?$item['description']:'');
                elseif ($field==='type') $v=!empty($item['variations'])?'variable':'simple';
                elseif ($field==='published') $v=0;
                elseif ($field==='status') $v='draft';
                elseif ($field==='source_url') $v=isset($item['source_url'])?$item['source_url']:'';
                elseif (isset($item[$field])) $v=$item[$field];
                $row[]=$v;
            }
            fputcsv($out,$row,$delimiter);
        }
        fclose($out); exit;
    }

    /**
     * Start a resumable publisher. Only the selected IDs are stored; source records
     * remain in the per-user collection transient to keep job state small.
     */
    public function publish_start() {
        $this->auth();
        $items = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($items) || !$items) wp_send_json_error(array('message' => 'Немає зібраних матеріалів.'), 400);
        $selected = isset($_POST['selected_json']) ? json_decode(wp_unslash($_POST['selected_json']), true) : null;
        if (!is_array($selected) || !$selected) wp_send_json_error(array('message' => 'Оберіть хоча б один матеріал для публікації.'), 400);
        $selected = array_values(array_unique(array_map('sanitize_text_field', $selected)));
        $available = array();
        foreach ($items as $item) if (!empty($item['id'])) $available[$item['id']] = true;
        $selected = array_values(array_filter($selected, function($id) use ($available) { return isset($available[$id]); }));
        if (!$selected) wp_send_json_error(array('message' => 'Вибрані матеріали не знайдено. Оновіть результати та спробуйте ще раз.'), 400);
        $type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $status = isset($_POST['post_status']) ? sanitize_key($_POST['post_status']) : 'draft';
        if (!in_array($type, array('product', 'post', 'page'), true)) wp_send_json_error(array('message' => 'Непідтримуваний тип публікації.'), 400);
        if ($type === 'product' && !class_exists('WooCommerce')) wp_send_json_error(array('message' => 'Для публікації товарів потрібен активний WooCommerce.'), 400);
        if (!in_array($status, array('draft', 'publish'), true)) $status = 'draft';
        $job = array(
            'ids' => $selected,
            'index' => 0,
            'type' => $type,
            'status' => $status,
            'created' => array(),
            'duplicates' => 0,
            'errors' => array(),
            'started' => time()
        );
        set_transient(self::PUBLISH . get_current_user_id(), $job, DAY_IN_SECONDS);
        wp_send_json_success(array('started' => true, 'total' => count($selected), 'type' => $type, 'status' => $status));
    }

    /**
     * Process one selected item per AJAX request so large imports do not time out
     * and the UI can display real progress and per-item errors.
     */
    public function publish_step() {
        $this->auth();
        $uid = get_current_user_id();
        $key = self::PUBLISH . $uid;
        $job = get_transient($key);
        if (!is_array($job) || empty($job['ids'])) wp_send_json_error(array('message' => 'Немає активного завдання публікації.'), 400);
        $items = get_transient(self::ITEMS . $uid);
        if (!is_array($items)) $items = array();
        $total = count($job['ids']);
        $last = null;
        if ($job['index'] < $total) {
            $wanted = $job['ids'][$job['index']];
            $item = null;
            foreach ($items as $candidate) if (!empty($candidate['id']) && $candidate['id'] === $wanted) { $item = $candidate; break; }
            if (!$item) {
                $job['errors'][] = array('id' => $wanted, 'title' => '', 'message' => 'Матеріал більше не знайдено у наборі.');
                $last = array('status' => 'error', 'title' => '', 'message' => 'Матеріал не знайдено.');
            } else {
                $result = $this->publish_one($item, $job['type'], $job['status']);
                if (is_wp_error($result)) {
                    $message = $result->get_error_message();
                    $job['errors'][] = array('id' => $wanted, 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                    $last = array('status' => 'error', 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                } elseif (!empty($result['duplicate'])) {
                    $job['duplicates']++;
                    $last = array('status' => 'duplicate', 'title' => isset($item['title']) ? $item['title'] : '');
                } else {
                    $job['created'][] = $result;
                    $last = array('status' => 'created', 'title' => $result['title'], 'id' => $result['id'], 'images' => isset($result['images']) ? $result['images'] : 0, 'variations' => isset($result['variations']) ? $result['variations'] : 0);
                }
            }
            $job['index']++;
            set_transient($key, $job, DAY_IN_SECONDS);
        }
        $done = $job['index'] >= $total;
        if ($done) delete_transient($key);
        wp_send_json_success(array(
            'processed' => $job['index'],
            'total' => $total,
            'percent' => $total ? (int) floor(($job['index'] / $total) * 100) : 100,
            'done' => $done,
            'last' => $last,
            'created' => $done ? $job['created'] : array(),
            'duplicates' => $job['duplicates'],
            'errors' => $done ? $job['errors'] : array(),
            'error_count' => count($job['errors'])
        ));
    }

    private function publish_one($item, $type, $status) {
        if ($type === 'product') {
            $result = UAP50_Data::publish_woocommerce($item, $status);
            if (is_wp_error($result) || !empty($result['duplicate'])) return $result;
            return array('id' => $result['id'], 'title' => $result['title'], 'images' => $result['images'], 'variations' => $result['variations']);
        }
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        if (!$source) return new WP_Error('uap50_source', 'У матеріалу немає коректного URL джерела.');
        $existing = get_posts(array(
            'post_type' => $type,
            'post_status' => 'any',
            'meta_key' => '_uap50_source_url',
            'meta_value' => $source,
            'fields' => 'ids',
            'numberposts' => 1
        ));
        if ($existing) return array('duplicate' => true, 'id' => (int) $existing[0]);
        $title = sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви');
        $post_date = current_time('mysql');
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $post_date = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
        $post_id = wp_insert_post(array(
            'post_type' => $type,
            'post_status' => $status,
            'post_title' => $title,
            'post_content' => wp_kses_post(isset($item['description']) ? $item['description'] : ''),
            'post_excerpt' => wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''),
            'post_date' => $post_date,
            'post_date_gmt' => get_gmt_from_date($post_date),
            'meta_input' => array(
                '_uap50_source_url' => $source,
                '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
            )
        ), true);
        if (is_wp_error($post_id) || !$post_id) return is_wp_error($post_id) ? $post_id : new WP_Error('uap50_insert', 'WordPress не створив матеріал.');
        if (!empty($item['categories']) && is_object_in_taxonomy($type, 'category')) {
            $term_ids = array();
            foreach ((array) $item['categories'] as $name) {
                $name = sanitize_text_field($name);
                if ($name === '') continue;
                $term = term_exists($name, 'category');
                if (!$term) $term = wp_insert_term($name, 'category');
                if (!is_wp_error($term) && $term) $term_ids[] = (int) (is_array($term) ? $term['term_id'] : $term);
            }
            if ($term_ids) wp_set_post_categories($post_id, array_values(array_unique($term_ids)), false);
        }
        if (!empty($item['tags']) && is_object_in_taxonomy($type, 'post_tag')) wp_set_post_tags($post_id, array_map('sanitize_text_field', (array) $item['tags']), false);
        $image_ids = array();
        foreach (array_slice((array) (isset($item['images']) ? $item['images'] : array()), 0, 15) as $image_url) {
            if (!UAP50_Data::is_safe_remote_url($image_url)) continue;
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment = media_sideload_image(esc_url_raw($image_url), $post_id, null, 'id');
            if (!is_wp_error($attachment) && $attachment) $image_ids[] = (int) $attachment;
        }
        $image_count = count($image_ids);
        if ($image_ids) set_post_thumbnail($post_id, array_shift($image_ids));
        return array('id' => (int) $post_id, 'title' => $title, 'images' => $image_count, 'variations' => 0);
    }

    public function publish_advanced() {
        $this->auth();
        $items=get_transient(self::ITEMS.get_current_user_id()); if (!is_array($items)) $items=array();
        $selected=isset($_POST['selected_json'])?json_decode(wp_unslash($_POST['selected_json']),true):(isset($_POST['selected'])?(array)wp_unslash($_POST['selected']):array()); if (!is_array($selected)||!$selected) wp_send_json_error(array('message'=>'Оберіть хоча б один матеріал для публікації.'),400); $items=array_values(array_filter($items,function($it)use($selected){return in_array($it['id'],$selected,true);}));
        $type=isset($_POST['post_type'])?sanitize_key($_POST['post_type']):'product'; $status=isset($_POST['post_status'])?sanitize_key($_POST['post_status']):'draft';
        if (!in_array($type,array('product','post','page'),true)) wp_send_json_error(array('message'=>'Непідтримуваний тип.'),400); if ($type==='product' && !class_exists('WooCommerce')) wp_send_json_error(array('message'=>'Для публікації товарів потрібен WooCommerce.'),400);
        if (!in_array($status,array('draft','publish'),true)) $status='draft';
        $created=array(); $dupes=0;
        if ($type === 'product') {
            foreach ($items as $item) {
                $published = UAP50_Data::publish_woocommerce($item, $status);
                if (is_wp_error($published)) {
                    $created[] = array('id'=>0,'title'=>isset($item['title'])?$item['title']:'','error'=>$published->get_error_message());
                } elseif (!empty($published['duplicate'])) {
                    $dupes++;
                } else {
                    $created[] = array('id'=>$published['id'],'title'=>$published['title'],'images'=>$published['images'],'variations'=>$published['variations']);
                }
            }
            wp_send_json_success(array('created'=>$created,'count'=>count(array_filter($created,function($x){return !empty($x['id']);})),'duplicates'=>$dupes));
        }
        foreach ($items as $item) {
            $source=esc_url_raw(isset($item['source_url'])?$item['source_url']:''); if (!$source) continue;
            $found=get_posts(array('post_type'=>$type==='product'?'product':$type,'post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
            if ($found) {$dupes++;continue;}
            $title=sanitize_text_field(isset($item['title'])?$item['title']:'Без назви'); $desc=wp_kses_post(isset($item['description'])?$item['description']:''); $excerpt=wp_kses_post(isset($item['short_description'])?$item['short_description']:'');
            if ($type==='product') {
                $p=new WC_Product_Simple(); $p->set_name($title); $p->set_status($status); $p->set_description($desc);
                $raw=preg_replace('/[^0-9,.]/u','',isset($item['price'])?$item['price']:''); if (substr_count($raw,',')===1 && strpos($raw,'.')===false) $raw=str_replace(',','.',$raw); else $raw=str_replace(',','',$raw);
                if ($raw!=='' && is_numeric($raw)) $p->set_regular_price(wc_format_decimal($raw));
                $p->update_meta_data('_uap50_source_url',$source);
                if (!empty($item['categories']) && is_array($item['categories'])) { $cat_ids=array(); foreach ($item['categories'] as $cat_name) { $term=term_exists($cat_name,'product_cat'); if (!$term) $term=wp_insert_term($cat_name,'product_cat'); if (!is_wp_error($term)) $cat_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($cat_ids) $p->set_category_ids(array_values(array_unique($cat_ids))); }
                if (!empty($item['tags']) && is_array($item['tags'])) wp_set_object_terms($p->get_id(), array_map('sanitize_text_field', $item['tags']), 'product_tag', false);
                if (!empty($item['attributes']) && is_array($item['attributes'])) {
                    $wcattrs=array(); $pos=0;
                    foreach ($item['attributes'] as $k=>$v) {
                        $k=sanitize_text_field($k); $v=sanitize_text_field($v); $p->update_meta_data('uap50_'.sanitize_key($k),$v); if ($k==='sku') continue;
                        if (class_exists('WC_Product_Attribute')) { $a=new WC_Product_Attribute(); $a->set_id(0); $a->set_name($k); $a->set_options(array($v)); $a->set_position($pos++); $a->set_visible(true); $a->set_variation(false); $wcattrs[]=$a; }
                    }
                    if ($wcattrs) $p->set_attributes($wcattrs);
                    if (!empty($item['attributes']['sku']) && !wc_get_product_id_by_sku($item['attributes']['sku'])) $p->set_sku(sanitize_text_field($item['attributes']['sku']));
                }
                $id=$p->save();
            } else {
                $post_data = array(
                    'post_type' => $type,
                    'post_status' => $status,
                    'post_title' => $title,
                    'post_content' => $desc,
                    'post_excerpt' => $excerpt,
                    'meta_input' => array(
                        '_uap50_source_url' => $source,
                        '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
                    )
                );
                if (!empty($item['published_at']) && strtotime($item['published_at'])) {
                    $post_data['post_date'] = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
                    $post_data['post_date_gmt'] = get_gmt_from_date($post_data['post_date']);
                }
                $id = wp_insert_post($post_data, true);
            }
            if (is_wp_error($id) || !$id) continue;
            if ($type !== 'product' && !empty($item['categories']) && is_array($item['categories'])) { $term_ids=array(); foreach ($item['categories'] as $term_name) { $term=term_exists($term_name,'category'); if (!$term) $term=wp_insert_term($term_name,'category'); if (!is_wp_error($term)) $term_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($term_ids) wp_set_post_categories($id,array_values(array_unique($term_ids)),false); }
            if ($type !== 'product' && !empty($item['tags']) && is_array($item['tags'])) wp_set_post_tags($id,$item['tags'],false);
            $gallery=array(); foreach ((array)(isset($item['images'])?$item['images']:array()) as $idx=>$img) {
                if ($idx>=15) break; if (!UAP50_Data::is_safe_remote_url($img)) continue;
                require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/image.php';
                $att=media_sideload_image(esc_url_raw($img),$id,null,'id'); if (!is_wp_error($att) && $att) $gallery[]=(int)$att;
            }
            $imageCount = count($gallery);
            if ($gallery) { set_post_thumbnail($id,array_shift($gallery)); if ($type==='product' && $gallery) update_post_meta($id,'_product_image_gallery',implode(',',$gallery)); }
            $created[]=array('id'=>(int)$id,'title'=>$title,'images'=>$imageCount);
        }
        wp_send_json_success(array('created'=>$created,'count'=>count($created),'duplicates'=>$dupes));
    }

}
new UAP50_Advanced();
) !== false) $currency = 'USD';
                    elseif (!$currency && strpos($price_text, '€') !== false) $currency = 'EUR';
                    $numeric_price = preg_replace('/[^0-9,.\-]/u', '', $price_text);
                    $comma = strrpos($numeric_price, ','); $dot = strrpos($numeric_price, '.');
                    if ($comma !== false && $dot !== false) {
                        if ($comma > $dot) $numeric_price = str_replace(',', '.', str_replace('.', '', $numeric_price));
                        else $numeric_price = str_replace(',', '', $numeric_price);
                    } elseif ($comma !== false) {
                        $parts = explode(',', $numeric_price);
                        $numeric_price = count($parts) === 2 && strlen(end($parts)) <= 2 ? str_replace(',', '.', $numeric_price) : str_replace(',', '', $numeric_price);
                    }
                    $images = (array) (isset($item['images']) ? $item['images'] : array());
                    if (is_array($variant) && !empty($variant['image'])) array_unshift($images, $variant['image']);
                    $images = implode(';', array_values(array_unique($images)));
                    $characteristics = array();
                    foreach ($attrs as $name => $values) {
                        if (in_array(strtolower((string) $name), array('sku','brand'), true)) continue;
                        $value = (array) $values;
                        foreach ($variant_attrs as $variant_name => $variant_value) if (sanitize_key($variant_name) === sanitize_key($name)) $value = (array) $variant_value;
                        if ($value) $characteristics[] = $name . ': ' . implode(' / ', $value);
                    }
                    $row = array(
                        !empty($item['categories'][0]) ? $item['categories'][0] : '',
                        isset($item['title']) ? $item['title'] : '',
                        is_numeric($numeric_price) ? $numeric_price : '',
                        $currency,
                        isset($item['availability']) && $item['availability'] === 'instock' ? 'В наявності' : (isset($item['availability']) && $item['availability'] === 'outofstock' ? 'Немає в наявності' : ''),
                        isset($item['stock_quantity']) && $item['stock_quantity'] !== '' ? (int) $item['stock_quantity'] : '',
                        $sku,
                        isset($attrs['brand']) ? implode('|', (array) $attrs['brand']) : '',
                        $images,
                        isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                        implode('; ', $characteristics),
                        isset($item['source_url']) ? $item['source_url'] : ''
                    );
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        if ($profile === 'prom') {
            $attribute_names = array();
            foreach ($items as $item) foreach ((array) (isset($item['attributes']) ? $item['attributes'] : array()) as $name => $values) {
                if (in_array(strtolower((string) $name), array('sku','brand','gtin','gtin13','mpn'), true)) continue;
                if (!in_array((string) $name, $attribute_names, true) && count($attribute_names) < 20) $attribute_names[] = (string) $name;
            }
            $header = array('Код_товару','Назва_позиції','Назва_позиції_укр','Опис','Опис_укр','Тип_товару','Ціна','Валюта','Посилання_зображення','Кількість','Наявність','Виробник','Код_маркування_(GTIN)','Номер_пристрою_(MPN)','Ідентифікатор_товару','Унікальний_ідентифікатор','ID_групи_різновидів','Номер_групи','Назва_групи','Посилання_підрозділу');
            foreach ($attribute_names as $unused_name) {
                $header[] = 'Назва_Характеристики';
                $header[] = 'Одиниця_виміру_Характеристики';
                $header[] = 'Значення_Характеристики';
            }
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=ua-parser-prom.csv');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, $delimiter);
            foreach ($items as $item) {
                $attrs = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
                $variants = isset($item['variations']) && is_array($item['variations']) && $item['variations'] ? $item['variations'] : array(null);
                $source = isset($item['source_url']) ? $item['source_url'] : '';
                $product_id = 'uap-' . substr(sha1($source), 0, 16);
                $group_id = !empty($item['variations']) ? (string) (hexdec(substr(sha1($source), 0, 7)) % 999999999 + 1) : '';
                $parent_sku_values = isset($attrs['sku']) ? (array) $attrs['sku'] : array();
                foreach ($variants as $variant_index => $variant) {
                    $variant_attrs = is_array($variant) && !empty($variant['attributes']) ? (array) $variant['attributes'] : array();
                    $sku = is_array($variant) && !empty($variant['sku']) ? $variant['sku'] : (!empty($parent_sku_values[0]) ? $parent_sku_values[0] : $product_id);
                    if ($variant_index > 0 && (!is_array($variant) || empty($variant['sku'])) && !empty($parent_sku_values[0])) $sku = $parent_sku_values[0] . '-' . ($variant_index + 1);
                    $sku = function_exists('mb_substr') ? mb_substr(sanitize_text_field($sku), 0, 25) : substr(sanitize_text_field($sku), 0, 25);
                    $raw_price = is_array($variant) && isset($variant['price']) && $variant['price'] !== '' ? $variant['price'] : (isset($item['price']) ? $item['price'] : '');
                    $price_text = html_entity_decode(wp_strip_all_tags((string) $raw_price), ENT_QUOTES, 'UTF-8');
                    $currency = '';
                    if (preg_match('/\b(UAH|USD|EUR|GBP|PLN|CHF|JPY|KZT|MDL|BYN)\b/i', $price_text, $currency_match)) $currency = strtoupper($currency_match[1]);
                    elseif (strpos($price_text, 'грн') !== false || strpos($price_text, '₴') !== false) $currency = 'UAH';
                    elseif (strpos($price_text, '
            $attribute_names = array();
            foreach ($items as $item) {
                foreach ((array) (isset($item['attributes']) ? $item['attributes'] : array()) as $name => $values) {
                    if (strtolower((string) $name) === 'sku') continue;
                    if (!in_array((string) $name, $attribute_names, true) && count($attribute_names) < 10) $attribute_names[] = (string) $name;
                }
            }
            $header = array('Type','SKU','Name','Published','Short description','Description','Regular price','Categories','Tags','Images','Parent');
            foreach ($attribute_names as $index => $name) {
                $n = $index + 1;
                $header[] = 'Attribute ' . $n . ' name';
                $header[] = 'Attribute ' . $n . ' value(s)';
                $header[] = 'Attribute ' . $n . ' visible';
                $header[] = 'Attribute ' . $n . ' global';
                $header[] = 'Attribute ' . $n . ' default';
            }
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=ua-parser-woocommerce.csv');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, $delimiter);
            foreach ($items as $item) {
                $attrs = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
                $sku_values = isset($attrs['sku']) ? (array) $attrs['sku'] : array();
                $parent_sku = !empty($sku_values[0]) ? sanitize_text_field($sku_values[0]) : 'UAP-' . strtoupper(substr(hash('sha256', isset($item['source_url']) ? $item['source_url'] : wp_json_encode($item)), 0, 12));
                $variations = isset($item['variations']) && is_array($item['variations']) ? $item['variations'] : array();
                $image_list = implode(', ', (array) (isset($item['images']) ? $item['images'] : array()));
                $categories = implode(', ', (array) (isset($item['categories']) ? $item['categories'] : array()));
                $tags = implode(', ', (array) (isset($item['tags']) ? $item['tags'] : array()));
                $base = array(
                    count($variations) ? 'variable' : 'simple',
                    $parent_sku,
                    isset($item['title']) ? $item['title'] : '',
                    0,
                    isset($item['short_description']) ? wp_strip_all_tags($item['short_description']) : '',
                    isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                    count($variations) ? '' : (isset($item['price']) ? $item['price'] : ''),
                    $categories,
                    $tags,
                    $image_list,
                    ''
                );
                foreach ($attribute_names as $name) {
                    $values = isset($attrs[$name]) ? (array) $attrs[$name] : array();
                    $base[] = $name;
                    $base[] = implode('|', $values);
                    $base[] = 1;
                    $base[] = 0;
                    $base[] = isset($values[0]) ? $values[0] : '';
                }
                fputcsv($out, $base, $delimiter);
                foreach ($variations as $vindex => $variant) {
                    if (!is_array($variant)) continue;
                    $variant_attrs = isset($variant['attributes']) && is_array($variant['attributes']) ? $variant['attributes'] : array();
                    $variant_sku = !empty($variant['sku']) ? sanitize_text_field($variant['sku']) : $parent_sku . '-' . ($vindex + 1);
                    $row = array('variation', $variant_sku, '', 0, '', '', isset($variant['price']) ? $variant['price'] : '', '', '', !empty($variant['image']) ? $variant['image'] : '', $parent_sku);
                    foreach ($attribute_names as $name) {
                        $value = '';
                        foreach ($variant_attrs as $key => $candidate) if (sanitize_title($key) === sanitize_title($name)) { $value = $candidate; break; }
                        $row[] = $name;
                        $row[] = is_array($value) ? implode('|', $value) : (string) $value;
                        $row[] = 1;
                        $row[] = 0;
                        $row[] = '';
                    }
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-'.$profile.'.csv');
        $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,array_keys($maps[$profile]),$delimiter);
        foreach ($items as $item) {
            $row=array();
            foreach ($maps[$profile] as $field) {
                $v='';
                if ($field==='sku') { $sku=isset($item['attributes']['sku'])?$item['attributes']['sku']:''; $v=is_array($sku)?implode('|',$sku):$sku; }
                elseif ($field==='attributes' || $field==='variations') $v=wp_json_encode(isset($item[$field])?$item[$field]:array(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                elseif ($field==='categories') $v=implode('|',(array)(isset($item['categories'])?$item['categories']:array()));
                elseif ($field==='images') $v=implode('|',(array)(isset($item['images'])?$item['images']:array()));
                elseif ($field==='description') $v=wp_strip_all_tags(isset($item['description'])?$item['description']:'');
                elseif ($field==='type') $v=!empty($item['variations'])?'variable':'simple';
                elseif ($field==='published') $v=0;
                elseif ($field==='status') $v='draft';
                elseif ($field==='source_url') $v=isset($item['source_url'])?$item['source_url']:'';
                elseif (isset($item[$field])) $v=$item[$field];
                $row[]=$v;
            }
            fputcsv($out,$row,$delimiter);
        }
        fclose($out); exit;
    }

    /**
     * Start a resumable publisher. Only the selected IDs are stored; source records
     * remain in the per-user collection transient to keep job state small.
     */
    public function publish_start() {
        $this->auth();
        $items = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($items) || !$items) wp_send_json_error(array('message' => 'Немає зібраних матеріалів.'), 400);
        $selected = isset($_POST['selected_json']) ? json_decode(wp_unslash($_POST['selected_json']), true) : null;
        if (!is_array($selected) || !$selected) wp_send_json_error(array('message' => 'Оберіть хоча б один матеріал для публікації.'), 400);
        $selected = array_values(array_unique(array_map('sanitize_text_field', $selected)));
        $available = array();
        foreach ($items as $item) if (!empty($item['id'])) $available[$item['id']] = true;
        $selected = array_values(array_filter($selected, function($id) use ($available) { return isset($available[$id]); }));
        if (!$selected) wp_send_json_error(array('message' => 'Вибрані матеріали не знайдено. Оновіть результати та спробуйте ще раз.'), 400);
        $type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $status = isset($_POST['post_status']) ? sanitize_key($_POST['post_status']) : 'draft';
        if (!in_array($type, array('product', 'post', 'page'), true)) wp_send_json_error(array('message' => 'Непідтримуваний тип публікації.'), 400);
        if ($type === 'product' && !class_exists('WooCommerce')) wp_send_json_error(array('message' => 'Для публікації товарів потрібен активний WooCommerce.'), 400);
        if (!in_array($status, array('draft', 'publish'), true)) $status = 'draft';
        $job = array(
            'ids' => $selected,
            'index' => 0,
            'type' => $type,
            'status' => $status,
            'created' => array(),
            'duplicates' => 0,
            'errors' => array(),
            'started' => time()
        );
        set_transient(self::PUBLISH . get_current_user_id(), $job, DAY_IN_SECONDS);
        wp_send_json_success(array('started' => true, 'total' => count($selected), 'type' => $type, 'status' => $status));
    }

    /**
     * Process one selected item per AJAX request so large imports do not time out
     * and the UI can display real progress and per-item errors.
     */
    public function publish_step() {
        $this->auth();
        $uid = get_current_user_id();
        $key = self::PUBLISH . $uid;
        $job = get_transient($key);
        if (!is_array($job) || empty($job['ids'])) wp_send_json_error(array('message' => 'Немає активного завдання публікації.'), 400);
        $items = get_transient(self::ITEMS . $uid);
        if (!is_array($items)) $items = array();
        $total = count($job['ids']);
        $last = null;
        if ($job['index'] < $total) {
            $wanted = $job['ids'][$job['index']];
            $item = null;
            foreach ($items as $candidate) if (!empty($candidate['id']) && $candidate['id'] === $wanted) { $item = $candidate; break; }
            if (!$item) {
                $job['errors'][] = array('id' => $wanted, 'title' => '', 'message' => 'Матеріал більше не знайдено у наборі.');
                $last = array('status' => 'error', 'title' => '', 'message' => 'Матеріал не знайдено.');
            } else {
                $result = $this->publish_one($item, $job['type'], $job['status']);
                if (is_wp_error($result)) {
                    $message = $result->get_error_message();
                    $job['errors'][] = array('id' => $wanted, 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                    $last = array('status' => 'error', 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                } elseif (!empty($result['duplicate'])) {
                    $job['duplicates']++;
                    $last = array('status' => 'duplicate', 'title' => isset($item['title']) ? $item['title'] : '');
                } else {
                    $job['created'][] = $result;
                    $last = array('status' => 'created', 'title' => $result['title'], 'id' => $result['id'], 'images' => isset($result['images']) ? $result['images'] : 0, 'variations' => isset($result['variations']) ? $result['variations'] : 0);
                }
            }
            $job['index']++;
            set_transient($key, $job, DAY_IN_SECONDS);
        }
        $done = $job['index'] >= $total;
        if ($done) delete_transient($key);
        wp_send_json_success(array(
            'processed' => $job['index'],
            'total' => $total,
            'percent' => $total ? (int) floor(($job['index'] / $total) * 100) : 100,
            'done' => $done,
            'last' => $last,
            'created' => $done ? $job['created'] : array(),
            'duplicates' => $job['duplicates'],
            'errors' => $done ? $job['errors'] : array(),
            'error_count' => count($job['errors'])
        ));
    }

    private function publish_one($item, $type, $status) {
        if ($type === 'product') {
            $result = UAP50_Data::publish_woocommerce($item, $status);
            if (is_wp_error($result) || !empty($result['duplicate'])) return $result;
            return array('id' => $result['id'], 'title' => $result['title'], 'images' => $result['images'], 'variations' => $result['variations']);
        }
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        if (!$source) return new WP_Error('uap50_source', 'У матеріалу немає коректного URL джерела.');
        $existing = get_posts(array(
            'post_type' => $type,
            'post_status' => 'any',
            'meta_key' => '_uap50_source_url',
            'meta_value' => $source,
            'fields' => 'ids',
            'numberposts' => 1
        ));
        if ($existing) return array('duplicate' => true, 'id' => (int) $existing[0]);
        $title = sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви');
        $post_date = current_time('mysql');
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $post_date = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
        $post_id = wp_insert_post(array(
            'post_type' => $type,
            'post_status' => $status,
            'post_title' => $title,
            'post_content' => wp_kses_post(isset($item['description']) ? $item['description'] : ''),
            'post_excerpt' => wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''),
            'post_date' => $post_date,
            'post_date_gmt' => get_gmt_from_date($post_date),
            'meta_input' => array(
                '_uap50_source_url' => $source,
                '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
            )
        ), true);
        if (is_wp_error($post_id) || !$post_id) return is_wp_error($post_id) ? $post_id : new WP_Error('uap50_insert', 'WordPress не створив матеріал.');
        if (!empty($item['categories']) && is_object_in_taxonomy($type, 'category')) {
            $term_ids = array();
            foreach ((array) $item['categories'] as $name) {
                $name = sanitize_text_field($name);
                if ($name === '') continue;
                $term = term_exists($name, 'category');
                if (!$term) $term = wp_insert_term($name, 'category');
                if (!is_wp_error($term) && $term) $term_ids[] = (int) (is_array($term) ? $term['term_id'] : $term);
            }
            if ($term_ids) wp_set_post_categories($post_id, array_values(array_unique($term_ids)), false);
        }
        if (!empty($item['tags']) && is_object_in_taxonomy($type, 'post_tag')) wp_set_post_tags($post_id, array_map('sanitize_text_field', (array) $item['tags']), false);
        $image_ids = array();
        foreach (array_slice((array) (isset($item['images']) ? $item['images'] : array()), 0, 15) as $image_url) {
            if (!UAP50_Data::is_safe_remote_url($image_url)) continue;
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment = media_sideload_image(esc_url_raw($image_url), $post_id, null, 'id');
            if (!is_wp_error($attachment) && $attachment) $image_ids[] = (int) $attachment;
        }
        $image_count = count($image_ids);
        if ($image_ids) set_post_thumbnail($post_id, array_shift($image_ids));
        return array('id' => (int) $post_id, 'title' => $title, 'images' => $image_count, 'variations' => 0);
    }

    public function publish_advanced() {
        $this->auth();
        $items=get_transient(self::ITEMS.get_current_user_id()); if (!is_array($items)) $items=array();
        $selected=isset($_POST['selected_json'])?json_decode(wp_unslash($_POST['selected_json']),true):(isset($_POST['selected'])?(array)wp_unslash($_POST['selected']):array()); if (!is_array($selected)||!$selected) wp_send_json_error(array('message'=>'Оберіть хоча б один матеріал для публікації.'),400); $items=array_values(array_filter($items,function($it)use($selected){return in_array($it['id'],$selected,true);}));
        $type=isset($_POST['post_type'])?sanitize_key($_POST['post_type']):'product'; $status=isset($_POST['post_status'])?sanitize_key($_POST['post_status']):'draft';
        if (!in_array($type,array('product','post','page'),true)) wp_send_json_error(array('message'=>'Непідтримуваний тип.'),400); if ($type==='product' && !class_exists('WooCommerce')) wp_send_json_error(array('message'=>'Для публікації товарів потрібен WooCommerce.'),400);
        if (!in_array($status,array('draft','publish'),true)) $status='draft';
        $created=array(); $dupes=0;
        if ($type === 'product') {
            foreach ($items as $item) {
                $published = UAP50_Data::publish_woocommerce($item, $status);
                if (is_wp_error($published)) {
                    $created[] = array('id'=>0,'title'=>isset($item['title'])?$item['title']:'','error'=>$published->get_error_message());
                } elseif (!empty($published['duplicate'])) {
                    $dupes++;
                } else {
                    $created[] = array('id'=>$published['id'],'title'=>$published['title'],'images'=>$published['images'],'variations'=>$published['variations']);
                }
            }
            wp_send_json_success(array('created'=>$created,'count'=>count(array_filter($created,function($x){return !empty($x['id']);})),'duplicates'=>$dupes));
        }
        foreach ($items as $item) {
            $source=esc_url_raw(isset($item['source_url'])?$item['source_url']:''); if (!$source) continue;
            $found=get_posts(array('post_type'=>$type==='product'?'product':$type,'post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
            if ($found) {$dupes++;continue;}
            $title=sanitize_text_field(isset($item['title'])?$item['title']:'Без назви'); $desc=wp_kses_post(isset($item['description'])?$item['description']:''); $excerpt=wp_kses_post(isset($item['short_description'])?$item['short_description']:'');
            if ($type==='product') {
                $p=new WC_Product_Simple(); $p->set_name($title); $p->set_status($status); $p->set_description($desc);
                $raw=preg_replace('/[^0-9,.]/u','',isset($item['price'])?$item['price']:''); if (substr_count($raw,',')===1 && strpos($raw,'.')===false) $raw=str_replace(',','.',$raw); else $raw=str_replace(',','',$raw);
                if ($raw!=='' && is_numeric($raw)) $p->set_regular_price(wc_format_decimal($raw));
                $p->update_meta_data('_uap50_source_url',$source);
                if (!empty($item['categories']) && is_array($item['categories'])) { $cat_ids=array(); foreach ($item['categories'] as $cat_name) { $term=term_exists($cat_name,'product_cat'); if (!$term) $term=wp_insert_term($cat_name,'product_cat'); if (!is_wp_error($term)) $cat_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($cat_ids) $p->set_category_ids(array_values(array_unique($cat_ids))); }
                if (!empty($item['tags']) && is_array($item['tags'])) wp_set_object_terms($p->get_id(), array_map('sanitize_text_field', $item['tags']), 'product_tag', false);
                if (!empty($item['attributes']) && is_array($item['attributes'])) {
                    $wcattrs=array(); $pos=0;
                    foreach ($item['attributes'] as $k=>$v) {
                        $k=sanitize_text_field($k); $v=sanitize_text_field($v); $p->update_meta_data('uap50_'.sanitize_key($k),$v); if ($k==='sku') continue;
                        if (class_exists('WC_Product_Attribute')) { $a=new WC_Product_Attribute(); $a->set_id(0); $a->set_name($k); $a->set_options(array($v)); $a->set_position($pos++); $a->set_visible(true); $a->set_variation(false); $wcattrs[]=$a; }
                    }
                    if ($wcattrs) $p->set_attributes($wcattrs);
                    if (!empty($item['attributes']['sku']) && !wc_get_product_id_by_sku($item['attributes']['sku'])) $p->set_sku(sanitize_text_field($item['attributes']['sku']));
                }
                $id=$p->save();
            } else {
                $post_data = array(
                    'post_type' => $type,
                    'post_status' => $status,
                    'post_title' => $title,
                    'post_content' => $desc,
                    'post_excerpt' => $excerpt,
                    'meta_input' => array(
                        '_uap50_source_url' => $source,
                        '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
                    )
                );
                if (!empty($item['published_at']) && strtotime($item['published_at'])) {
                    $post_data['post_date'] = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
                    $post_data['post_date_gmt'] = get_gmt_from_date($post_data['post_date']);
                }
                $id = wp_insert_post($post_data, true);
            }
            if (is_wp_error($id) || !$id) continue;
            if ($type !== 'product' && !empty($item['categories']) && is_array($item['categories'])) { $term_ids=array(); foreach ($item['categories'] as $term_name) { $term=term_exists($term_name,'category'); if (!$term) $term=wp_insert_term($term_name,'category'); if (!is_wp_error($term)) $term_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($term_ids) wp_set_post_categories($id,array_values(array_unique($term_ids)),false); }
            if ($type !== 'product' && !empty($item['tags']) && is_array($item['tags'])) wp_set_post_tags($id,$item['tags'],false);
            $gallery=array(); foreach ((array)(isset($item['images'])?$item['images']:array()) as $idx=>$img) {
                if ($idx>=15) break; if (!UAP50_Data::is_safe_remote_url($img)) continue;
                require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/image.php';
                $att=media_sideload_image(esc_url_raw($img),$id,null,'id'); if (!is_wp_error($att) && $att) $gallery[]=(int)$att;
            }
            $imageCount = count($gallery);
            if ($gallery) { set_post_thumbnail($id,array_shift($gallery)); if ($type==='product' && $gallery) update_post_meta($id,'_product_image_gallery',implode(',',$gallery)); }
            $created[]=array('id'=>(int)$id,'title'=>$title,'images'=>$imageCount);
        }
        wp_send_json_success(array('created'=>$created,'count'=>count($created),'duplicates'=>$dupes));
    }

}
new UAP50_Advanced();
) !== false) $currency = 'USD';
                    elseif (strpos($price_text, '€') !== false) $currency = 'EUR';
                    elseif (strpos($price_text, '£') !== false) $currency = 'GBP';
                    if ($currency === '' && !empty($item['price_currency'])) $currency = sanitize_text_field($item['price_currency']);
                    $numeric_price = preg_replace('/[^0-9,.\-]/u', '', $price_text);
                    $comma_pos = strrpos($numeric_price, ','); $dot_pos = strrpos($numeric_price, '.');
                    if ($comma_pos !== false && $dot_pos !== false) {
                        if ($comma_pos > $dot_pos) $numeric_price = str_replace(',', '.', str_replace('.', '', $numeric_price));
                        else $numeric_price = str_replace(',', '', $numeric_price);
                    } elseif ($comma_pos !== false) {
                        $parts = explode(',', $numeric_price);
                        $numeric_price = count($parts) === 2 && strlen(end($parts)) <= 2 ? str_replace(',', '.', $numeric_price) : str_replace(',', '', $numeric_price);
                    }
                    $brand = isset($attrs['brand']) ? implode('|', (array) $attrs['brand']) : '';
                    $gtin = isset($attrs['gtin13']) ? implode('|', (array) $attrs['gtin13']) : (isset($attrs['gtin']) ? implode('|', (array) $attrs['gtin']) : '');
                    $mpn = isset($attrs['mpn']) ? implode('|', (array) $attrs['mpn']) : '';
                    $images = (array) (isset($item['images']) ? $item['images'] : array());
                    if (is_array($variant) && !empty($variant['image'])) array_unshift($images, $variant['image']);
                    $images = implode(', ', array_values(array_unique($images)));
                    $row = array(
                        $sku,
                        isset($item['title']) ? $item['title'] : '',
                        isset($item['title']) ? $item['title'] : '',
                        isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                        isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                        'r',
                        is_numeric($numeric_price) ? $numeric_price : '',
                        $currency,
                        $images,
                        isset($item['stock_quantity']) && $item['stock_quantity'] !== '' ? (int) $item['stock_quantity'] : '',
                        isset($item['availability']) && $item['availability'] === 'instock' ? '+' : (isset($item['availability']) && $item['availability'] === 'outofstock' ? '-' : ''),
                        $brand,
                        $gtin,
                        $mpn,
                        $product_id . '-' . ($variant_index + 1),
                        '',
                        $group_id,
                        '',
                        !empty($item['categories'][0]) ? $item['categories'][0] : '',
                        ''
                    );
                    foreach ($attribute_names as $name) {
                        $value = isset($attrs[$name]) ? (array) $attrs[$name] : array();
                        if ($variant_attrs) {
                            foreach ($variant_attrs as $variant_name => $variant_value) {
                                if (sanitize_key($variant_name) === sanitize_key($name)) {
                                    $value = (array) $variant_value;
                                    break;
                                }
                            }
                        }
                        $row[] = $name;
                        $row[] = '';
                        $row[] = implode(' | ', $value);
                    }
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        if ($profile === 'woocommerce') {
            $attribute_names = array();
            foreach ($items as $item) {
                foreach ((array) (isset($item['attributes']) ? $item['attributes'] : array()) as $name => $values) {
                    if (strtolower((string) $name) === 'sku') continue;
                    if (!in_array((string) $name, $attribute_names, true) && count($attribute_names) < 10) $attribute_names[] = (string) $name;
                }
            }
            $header = array('Type','SKU','Name','Published','Short description','Description','Regular price','Categories','Tags','Images','Parent');
            foreach ($attribute_names as $index => $name) {
                $n = $index + 1;
                $header[] = 'Attribute ' . $n . ' name';
                $header[] = 'Attribute ' . $n . ' value(s)';
                $header[] = 'Attribute ' . $n . ' visible';
                $header[] = 'Attribute ' . $n . ' global';
                $header[] = 'Attribute ' . $n . ' default';
            }
            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=ua-parser-woocommerce.csv');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, $delimiter);
            foreach ($items as $item) {
                $attrs = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : array();
                $sku_values = isset($attrs['sku']) ? (array) $attrs['sku'] : array();
                $parent_sku = !empty($sku_values[0]) ? sanitize_text_field($sku_values[0]) : 'UAP-' . strtoupper(substr(hash('sha256', isset($item['source_url']) ? $item['source_url'] : wp_json_encode($item)), 0, 12));
                $variations = isset($item['variations']) && is_array($item['variations']) ? $item['variations'] : array();
                $image_list = implode(', ', (array) (isset($item['images']) ? $item['images'] : array()));
                $categories = implode(', ', (array) (isset($item['categories']) ? $item['categories'] : array()));
                $tags = implode(', ', (array) (isset($item['tags']) ? $item['tags'] : array()));
                $base = array(
                    count($variations) ? 'variable' : 'simple',
                    $parent_sku,
                    isset($item['title']) ? $item['title'] : '',
                    0,
                    isset($item['short_description']) ? wp_strip_all_tags($item['short_description']) : '',
                    isset($item['description']) ? wp_strip_all_tags($item['description']) : '',
                    count($variations) ? '' : (isset($item['price']) ? $item['price'] : ''),
                    $categories,
                    $tags,
                    $image_list,
                    ''
                );
                foreach ($attribute_names as $name) {
                    $values = isset($attrs[$name]) ? (array) $attrs[$name] : array();
                    $base[] = $name;
                    $base[] = implode('|', $values);
                    $base[] = 1;
                    $base[] = 0;
                    $base[] = isset($values[0]) ? $values[0] : '';
                }
                fputcsv($out, $base, $delimiter);
                foreach ($variations as $vindex => $variant) {
                    if (!is_array($variant)) continue;
                    $variant_attrs = isset($variant['attributes']) && is_array($variant['attributes']) ? $variant['attributes'] : array();
                    $variant_sku = !empty($variant['sku']) ? sanitize_text_field($variant['sku']) : $parent_sku . '-' . ($vindex + 1);
                    $row = array('variation', $variant_sku, '', 0, '', '', isset($variant['price']) ? $variant['price'] : '', '', '', !empty($variant['image']) ? $variant['image'] : '', $parent_sku);
                    foreach ($attribute_names as $name) {
                        $value = '';
                        foreach ($variant_attrs as $key => $candidate) if (sanitize_title($key) === sanitize_title($name)) { $value = $candidate; break; }
                        $row[] = $name;
                        $row[] = is_array($value) ? implode('|', $value) : (string) $value;
                        $row[] = 1;
                        $row[] = 0;
                        $row[] = '';
                    }
                    fputcsv($out, $row, $delimiter);
                }
            }
            fclose($out);
            exit;
        }
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-parser-'.$profile.'.csv');
        $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF"); fputcsv($out,array_keys($maps[$profile]),$delimiter);
        foreach ($items as $item) {
            $row=array();
            foreach ($maps[$profile] as $field) {
                $v='';
                if ($field==='sku') { $sku=isset($item['attributes']['sku'])?$item['attributes']['sku']:''; $v=is_array($sku)?implode('|',$sku):$sku; }
                elseif ($field==='attributes' || $field==='variations') $v=wp_json_encode(isset($item[$field])?$item[$field]:array(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                elseif ($field==='categories') $v=implode('|',(array)(isset($item['categories'])?$item['categories']:array()));
                elseif ($field==='images') $v=implode('|',(array)(isset($item['images'])?$item['images']:array()));
                elseif ($field==='description') $v=wp_strip_all_tags(isset($item['description'])?$item['description']:'');
                elseif ($field==='type') $v=!empty($item['variations'])?'variable':'simple';
                elseif ($field==='published') $v=0;
                elseif ($field==='status') $v='draft';
                elseif ($field==='source_url') $v=isset($item['source_url'])?$item['source_url']:'';
                elseif (isset($item[$field])) $v=$item[$field];
                $row[]=$v;
            }
            fputcsv($out,$row,$delimiter);
        }
        fclose($out); exit;
    }

    /**
     * Start a resumable publisher. Only the selected IDs are stored; source records
     * remain in the per-user collection transient to keep job state small.
     */
    public function publish_start() {
        $this->auth();
        $items = get_transient(self::ITEMS . get_current_user_id());
        if (!is_array($items) || !$items) wp_send_json_error(array('message' => 'Немає зібраних матеріалів.'), 400);
        $selected = isset($_POST['selected_json']) ? json_decode(wp_unslash($_POST['selected_json']), true) : null;
        if (!is_array($selected) || !$selected) wp_send_json_error(array('message' => 'Оберіть хоча б один матеріал для публікації.'), 400);
        $selected = array_values(array_unique(array_map('sanitize_text_field', $selected)));
        $available = array();
        foreach ($items as $item) if (!empty($item['id'])) $available[$item['id']] = true;
        $selected = array_values(array_filter($selected, function($id) use ($available) { return isset($available[$id]); }));
        if (!$selected) wp_send_json_error(array('message' => 'Вибрані матеріали не знайдено. Оновіть результати та спробуйте ще раз.'), 400);
        $type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $status = isset($_POST['post_status']) ? sanitize_key($_POST['post_status']) : 'draft';
        if (!in_array($type, array('product', 'post', 'page'), true)) wp_send_json_error(array('message' => 'Непідтримуваний тип публікації.'), 400);
        if ($type === 'product' && !class_exists('WooCommerce')) wp_send_json_error(array('message' => 'Для публікації товарів потрібен активний WooCommerce.'), 400);
        if (!in_array($status, array('draft', 'publish'), true)) $status = 'draft';
        $job = array(
            'ids' => $selected,
            'index' => 0,
            'type' => $type,
            'status' => $status,
            'created' => array(),
            'duplicates' => 0,
            'errors' => array(),
            'started' => time()
        );
        set_transient(self::PUBLISH . get_current_user_id(), $job, DAY_IN_SECONDS);
        wp_send_json_success(array('started' => true, 'total' => count($selected), 'type' => $type, 'status' => $status));
    }

    /**
     * Process one selected item per AJAX request so large imports do not time out
     * and the UI can display real progress and per-item errors.
     */
    public function publish_step() {
        $this->auth();
        $uid = get_current_user_id();
        $key = self::PUBLISH . $uid;
        $job = get_transient($key);
        if (!is_array($job) || empty($job['ids'])) wp_send_json_error(array('message' => 'Немає активного завдання публікації.'), 400);
        $items = get_transient(self::ITEMS . $uid);
        if (!is_array($items)) $items = array();
        $total = count($job['ids']);
        $last = null;
        if ($job['index'] < $total) {
            $wanted = $job['ids'][$job['index']];
            $item = null;
            foreach ($items as $candidate) if (!empty($candidate['id']) && $candidate['id'] === $wanted) { $item = $candidate; break; }
            if (!$item) {
                $job['errors'][] = array('id' => $wanted, 'title' => '', 'message' => 'Матеріал більше не знайдено у наборі.');
                $last = array('status' => 'error', 'title' => '', 'message' => 'Матеріал не знайдено.');
            } else {
                $result = $this->publish_one($item, $job['type'], $job['status']);
                if (is_wp_error($result)) {
                    $message = $result->get_error_message();
                    $job['errors'][] = array('id' => $wanted, 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                    $last = array('status' => 'error', 'title' => isset($item['title']) ? $item['title'] : '', 'message' => $message);
                } elseif (!empty($result['duplicate'])) {
                    $job['duplicates']++;
                    $last = array('status' => 'duplicate', 'title' => isset($item['title']) ? $item['title'] : '');
                } else {
                    $job['created'][] = $result;
                    $last = array('status' => 'created', 'title' => $result['title'], 'id' => $result['id'], 'images' => isset($result['images']) ? $result['images'] : 0, 'variations' => isset($result['variations']) ? $result['variations'] : 0);
                }
            }
            $job['index']++;
            set_transient($key, $job, DAY_IN_SECONDS);
        }
        $done = $job['index'] >= $total;
        if ($done) delete_transient($key);
        wp_send_json_success(array(
            'processed' => $job['index'],
            'total' => $total,
            'percent' => $total ? (int) floor(($job['index'] / $total) * 100) : 100,
            'done' => $done,
            'last' => $last,
            'created' => $done ? $job['created'] : array(),
            'duplicates' => $job['duplicates'],
            'errors' => $done ? $job['errors'] : array(),
            'error_count' => count($job['errors'])
        ));
    }

    private function publish_one($item, $type, $status) {
        if ($type === 'product') {
            $result = UAP50_Data::publish_woocommerce($item, $status);
            if (is_wp_error($result) || !empty($result['duplicate'])) return $result;
            return array('id' => $result['id'], 'title' => $result['title'], 'images' => $result['images'], 'variations' => $result['variations']);
        }
        $source = esc_url_raw(isset($item['source_url']) ? $item['source_url'] : '');
        if (!$source) return new WP_Error('uap50_source', 'У матеріалу немає коректного URL джерела.');
        $existing = get_posts(array(
            'post_type' => $type,
            'post_status' => 'any',
            'meta_key' => '_uap50_source_url',
            'meta_value' => $source,
            'fields' => 'ids',
            'numberposts' => 1
        ));
        if ($existing) return array('duplicate' => true, 'id' => (int) $existing[0]);
        $title = sanitize_text_field(isset($item['title']) ? $item['title'] : 'Без назви');
        $post_date = current_time('mysql');
        if (!empty($item['published_at']) && strtotime($item['published_at'])) $post_date = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
        $post_id = wp_insert_post(array(
            'post_type' => $type,
            'post_status' => $status,
            'post_title' => $title,
            'post_content' => wp_kses_post(isset($item['description']) ? $item['description'] : ''),
            'post_excerpt' => wp_kses_post(isset($item['short_description']) ? $item['short_description'] : ''),
            'post_date' => $post_date,
            'post_date_gmt' => get_gmt_from_date($post_date),
            'meta_input' => array(
                '_uap50_source_url' => $source,
                '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
            )
        ), true);
        if (is_wp_error($post_id) || !$post_id) return is_wp_error($post_id) ? $post_id : new WP_Error('uap50_insert', 'WordPress не створив матеріал.');
        if (!empty($item['categories']) && is_object_in_taxonomy($type, 'category')) {
            $term_ids = array();
            foreach ((array) $item['categories'] as $name) {
                $name = sanitize_text_field($name);
                if ($name === '') continue;
                $term = term_exists($name, 'category');
                if (!$term) $term = wp_insert_term($name, 'category');
                if (!is_wp_error($term) && $term) $term_ids[] = (int) (is_array($term) ? $term['term_id'] : $term);
            }
            if ($term_ids) wp_set_post_categories($post_id, array_values(array_unique($term_ids)), false);
        }
        if (!empty($item['tags']) && is_object_in_taxonomy($type, 'post_tag')) wp_set_post_tags($post_id, array_map('sanitize_text_field', (array) $item['tags']), false);
        $image_ids = array();
        foreach (array_slice((array) (isset($item['images']) ? $item['images'] : array()), 0, 15) as $image_url) {
            if (!UAP50_Data::is_safe_remote_url($image_url)) continue;
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment = media_sideload_image(esc_url_raw($image_url), $post_id, null, 'id');
            if (!is_wp_error($attachment) && $attachment) $image_ids[] = (int) $attachment;
        }
        $image_count = count($image_ids);
        if ($image_ids) set_post_thumbnail($post_id, array_shift($image_ids));
        return array('id' => (int) $post_id, 'title' => $title, 'images' => $image_count, 'variations' => 0);
    }

    public function publish_advanced() {
        $this->auth();
        $items=get_transient(self::ITEMS.get_current_user_id()); if (!is_array($items)) $items=array();
        $selected=isset($_POST['selected_json'])?json_decode(wp_unslash($_POST['selected_json']),true):(isset($_POST['selected'])?(array)wp_unslash($_POST['selected']):array()); if (!is_array($selected)||!$selected) wp_send_json_error(array('message'=>'Оберіть хоча б один матеріал для публікації.'),400); $items=array_values(array_filter($items,function($it)use($selected){return in_array($it['id'],$selected,true);}));
        $type=isset($_POST['post_type'])?sanitize_key($_POST['post_type']):'product'; $status=isset($_POST['post_status'])?sanitize_key($_POST['post_status']):'draft';
        if (!in_array($type,array('product','post','page'),true)) wp_send_json_error(array('message'=>'Непідтримуваний тип.'),400); if ($type==='product' && !class_exists('WooCommerce')) wp_send_json_error(array('message'=>'Для публікації товарів потрібен WooCommerce.'),400);
        if (!in_array($status,array('draft','publish'),true)) $status='draft';
        $created=array(); $dupes=0;
        if ($type === 'product') {
            foreach ($items as $item) {
                $published = UAP50_Data::publish_woocommerce($item, $status);
                if (is_wp_error($published)) {
                    $created[] = array('id'=>0,'title'=>isset($item['title'])?$item['title']:'','error'=>$published->get_error_message());
                } elseif (!empty($published['duplicate'])) {
                    $dupes++;
                } else {
                    $created[] = array('id'=>$published['id'],'title'=>$published['title'],'images'=>$published['images'],'variations'=>$published['variations']);
                }
            }
            wp_send_json_success(array('created'=>$created,'count'=>count(array_filter($created,function($x){return !empty($x['id']);})),'duplicates'=>$dupes));
        }
        foreach ($items as $item) {
            $source=esc_url_raw(isset($item['source_url'])?$item['source_url']:''); if (!$source) continue;
            $found=get_posts(array('post_type'=>$type==='product'?'product':$type,'post_status'=>'any','meta_key'=>'_uap50_source_url','meta_value'=>$source,'fields'=>'ids','numberposts'=>1));
            if ($found) {$dupes++;continue;}
            $title=sanitize_text_field(isset($item['title'])?$item['title']:'Без назви'); $desc=wp_kses_post(isset($item['description'])?$item['description']:''); $excerpt=wp_kses_post(isset($item['short_description'])?$item['short_description']:'');
            if ($type==='product') {
                $p=new WC_Product_Simple(); $p->set_name($title); $p->set_status($status); $p->set_description($desc);
                $raw=preg_replace('/[^0-9,.]/u','',isset($item['price'])?$item['price']:''); if (substr_count($raw,',')===1 && strpos($raw,'.')===false) $raw=str_replace(',','.',$raw); else $raw=str_replace(',','',$raw);
                if ($raw!=='' && is_numeric($raw)) $p->set_regular_price(wc_format_decimal($raw));
                $p->update_meta_data('_uap50_source_url',$source);
                if (!empty($item['categories']) && is_array($item['categories'])) { $cat_ids=array(); foreach ($item['categories'] as $cat_name) { $term=term_exists($cat_name,'product_cat'); if (!$term) $term=wp_insert_term($cat_name,'product_cat'); if (!is_wp_error($term)) $cat_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($cat_ids) $p->set_category_ids(array_values(array_unique($cat_ids))); }
                if (!empty($item['tags']) && is_array($item['tags'])) wp_set_object_terms($p->get_id(), array_map('sanitize_text_field', $item['tags']), 'product_tag', false);
                if (!empty($item['attributes']) && is_array($item['attributes'])) {
                    $wcattrs=array(); $pos=0;
                    foreach ($item['attributes'] as $k=>$v) {
                        $k=sanitize_text_field($k); $v=sanitize_text_field($v); $p->update_meta_data('uap50_'.sanitize_key($k),$v); if ($k==='sku') continue;
                        if (class_exists('WC_Product_Attribute')) { $a=new WC_Product_Attribute(); $a->set_id(0); $a->set_name($k); $a->set_options(array($v)); $a->set_position($pos++); $a->set_visible(true); $a->set_variation(false); $wcattrs[]=$a; }
                    }
                    if ($wcattrs) $p->set_attributes($wcattrs);
                    if (!empty($item['attributes']['sku']) && !wc_get_product_id_by_sku($item['attributes']['sku'])) $p->set_sku(sanitize_text_field($item['attributes']['sku']));
                }
                $id=$p->save();
            } else {
                $post_data = array(
                    'post_type' => $type,
                    'post_status' => $status,
                    'post_title' => $title,
                    'post_content' => $desc,
                    'post_excerpt' => $excerpt,
                    'meta_input' => array(
                        '_uap50_source_url' => $source,
                        '_uap50_source_attributes' => wp_json_encode(isset($item['attributes']) ? $item['attributes'] : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        '_uap50_source_price' => sanitize_text_field(isset($item['price']) ? $item['price'] : '')
                    )
                );
                if (!empty($item['published_at']) && strtotime($item['published_at'])) {
                    $post_data['post_date'] = wp_date('Y-m-d H:i:s', strtotime($item['published_at']));
                    $post_data['post_date_gmt'] = get_gmt_from_date($post_data['post_date']);
                }
                $id = wp_insert_post($post_data, true);
            }
            if (is_wp_error($id) || !$id) continue;
            if ($type !== 'product' && !empty($item['categories']) && is_array($item['categories'])) { $term_ids=array(); foreach ($item['categories'] as $term_name) { $term=term_exists($term_name,'category'); if (!$term) $term=wp_insert_term($term_name,'category'); if (!is_wp_error($term)) $term_ids[]=(int)(is_array($term)?$term['term_id']:$term); } if ($term_ids) wp_set_post_categories($id,array_values(array_unique($term_ids)),false); }
            if ($type !== 'product' && !empty($item['tags']) && is_array($item['tags'])) wp_set_post_tags($id,$item['tags'],false);
            $gallery=array(); foreach ((array)(isset($item['images'])?$item['images']:array()) as $idx=>$img) {
                if ($idx>=15) break; if (!UAP50_Data::is_safe_remote_url($img)) continue;
                require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/image.php';
                $att=media_sideload_image(esc_url_raw($img),$id,null,'id'); if (!is_wp_error($att) && $att) $gallery[]=(int)$att;
            }
            $imageCount = count($gallery);
            if ($gallery) { set_post_thumbnail($id,array_shift($gallery)); if ($type==='product' && $gallery) update_post_meta($id,'_product_image_gallery',implode(',',$gallery)); }
            $created[]=array('id'=>(int)$id,'title'=>$title,'images'=>$imageCount);
        }
        wp_send_json_success(array('created'=>$created,'count'=>count($created),'duplicates'=>$dupes));
    }

}
new UAP50_Advanced();
