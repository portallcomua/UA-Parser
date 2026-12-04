<?php
/**
 * Plugin Name: UA Parser
 * Description: Візуальний збір вебконтенту, черга сторінок, CMS-профілі та публікація у WordPress/WooCommerce.
 * Version: 5.2.0
 * Author: portallcomua
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: ua-parser
 */
if (!defined('ABSPATH')) exit;

final class UA_Parser_50 {
    const VERSION = '5.2.0';
    const NONCE = 'uap50_nonce';
    const STORE = 'uap50_items_';

    public function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('wp_ajax_uap50_scan', array($this, 'scan'));
        add_action('wp_ajax_uap50_collect', array($this, 'collect'));
        add_action('wp_ajax_uap50_crawl', array($this, 'crawl'));
        add_action('wp_ajax_uap50_publish', array($this, 'publish'));
        add_action('admin_post_uap50_export', array($this, 'export'));
    }

    public function menu() {
        add_menu_page('UA Parser', 'UA Parser', 'manage_options', 'ua-parser', array($this, 'page'), 'dashicons-search', 58);
    }

    public function assets($hook) {
        if ($hook !== 'toplevel_page_ua-parser') return;
        wp_enqueue_style('uap50', plugin_dir_url(__FILE__) . 'assets/admin.css', array(), self::VERSION);
        wp_enqueue_script('uap50', plugin_dir_url(__FILE__) . 'assets/admin.js', array('jquery'), self::VERSION, true);
        wp_localize_script('uap50', 'UAP50', array(
            'ajax' => admin_url('admin-ajax.php'),
            'export' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'exportNonce' => wp_create_nonce('uap50_export'),
            'language' => strpos(get_locale(), 'uk') === 0 ? 'uk' : 'en',
            'isPro' => class_exists('UAP50_PayBox') && UAP50_PayBox::is_pro()
        ));
    }

    public function page() {
        if (!current_user_can('manage_options')) return;
        ob_start();
        ?>
        <div class="wrap uap50">
            <h1>UA Parser <small>5.2.0</small></h1>
            <p>Збір даних з публічної сторінки та публікація результатів на цьому WordPress-сайті.</p>
            <section class="uap50-card">
                <label for="uap50-url"><b>Посилання на сторінку-зразок</b></label>
                <div class="uap50-row">
                    <input id="uap50-url" type="url" placeholder="https://example.com/product/example">
                    <button class="button" id="uap50-scan">Аналізувати</button>
                    <button class="button button-primary" id="uap50-collect">Зібрати сторінку</button>
                    <button class="button" id="uap50-crawl">Зібрати пов’язані сторінки</button><button class="button" id="uap50-resume-queue" style="display:none">Продовжити чергу</button>
                </div>
                <div class="uap50-row uap50-source-scope">
                    <label><b>Головний домен</b><input id="uap50-domain" type="url" placeholder="https://example.com"></label>
                    <label><b>Конкретна категорія (необов'язково)</b><input id="uap50-category-url" type="url" placeholder="https://example.com/category"></label>
                    <button class="button" type="button" id="uap50-discover-categories">Знайти категорії</button>
                </div>
                <div id="uap50-category-list" class="uap50-category-list" hidden></div>
                <p class="description">Сторінка-зразок визначає тип матеріалу та поля. Для збору виберіть категорії або вкажіть одну конкретну категорію. Повний sitemap підключається окремо.</p>
            </section>
            <section class="uap50-card uap50-visual">
                <h2>Візуальний конструктор</h2>
                <p>Завантажте попередній перегляд та натисніть на елементи сторінки. Вибрані поля можна зберегти як профіль.</p>
                <div class="uap50-row">
                    <button class="button" id="uap50-preview">Завантажити попередній перегляд</button>
                    <button class="button button-primary" id="uap50-save-profile">Зберегти профіль</button>
                    <select id="uap50-profile-list"><option value="">Виберіть профіль</option></select>
                </div>
                <div id="uap50-selector-fields"></div>
                <iframe id="uap50-preview-frame" title="Попередній перегляд джерела" sandbox="allow-scripts"></iframe>
                <div id="uap50-advanced-results"></div>
            </section>
            <section class="uap50-card">
                <div class="uap50-progress-label"><b id="uap50-status">Очікування</b><span id="uap50-percent">0%</span></div>
                <div class="uap50-progress"><span id="uap50-bar"></span></div>
                <div id="uap50-fields"></div>
            </section>
            <section class="uap50-card">
                <h2>Зібрані дані</h2>
                <label for="uap50-source-filter">Тип джерела <select id="uap50-source-filter"><option value="all">Усі типи</option><option value="product">Товари</option><option value="article">Статті та новини</option><option value="business">Бізнеси й послуги</option><option value="ad">Оголошення</option><option value="listing">Інші списки</option></select></label>
                <details class="uap50-results-toggle"><summary>Результати збору — показати / сховати</summary><div id="uap50-results"><p>Поки немає результатів.</p></div></details>
                <div class="uap50-row uap50-actions">
                    <button class="button" id="uap50-export" disabled>Експорт CSV</button><label>Роздільник CSV <select id="uap50-delimiter-mode"><option value=";">;</option><option value=",">,</option><option value="custom">Власний</option></select><input id="uap50-delimiter" type="text" value=";" maxlength="1" style="width:42px" aria-label="Власний роздільник"></label><select id="uap50-export-profile"><option value="prom">Prom</option><option value="rozetka">Rozetka</option><option value="opencart">OpenCart</option><option value="virtuemart">VirtueMart</option><option value="joomshopping">JoomShopping</option><option value="woocommerce">WooCommerce</option><option value="wordpress">WordPress</option></select><button class="button" id="uap50-export-profile-btn" disabled>Експорт за профілем</button>
                    <p class="description">Prom і WooCommerce мають спеціальні CSV-схеми. Rozetka експортується як зовнішній CSV і потребує зіставлення полів та категорії в кабінеті продавця. OpenCart і Joomla — універсальні CSV для імпортера, встановленого на вашому сайті.</p>
                    <select id="uap50-type">
                        <option value="post">Записи WordPress</option>
                        <option value="page">Сторінки WordPress</option>
                        <option value="product">Товари WooCommerce</option>
                    </select>
                    <select id="uap50-post-status">
                        <option value="draft">Чернетка</option>
                        <option value="publish">Опублікувати одразу</option>
                    </select>
                    <button class="button button-primary" id="uap50-publish" disabled>Опублікувати на цьому сайті</button>
                </div>
            </section>
            <section class="uap50-card"><h2>Журнал</h2><pre id="uap50-log">UA Parser готовий.</pre></section>
            <p class="description">Універсальний збір публічних сторінок, візуальний вибір полів, профілі та імпорт у WordPress/WooCommerce.</p>
        </div>
        <?php
        $html = ob_get_clean();
        if (strpos(get_locale(), 'uk') !== 0) {
            $translations = array(
                'Збір даних з публічної сторінки та публікація результатів на цьому WordPress-сайті.' => 'Collect data from a public page and publish results on this WordPress site.',
                'URL сайту або сторінки' => 'Source website or page URL',
                'Посилання на сторінку-зразок' => 'Sample page URL',
                'Головний домен' => 'Main domain',
                "Конкретна категорія (необов'язково)" => 'Specific category (optional)',
                'Знайти категорії' => 'Discover categories',
                'Вибрати всі' => 'Select all',
                'Додати sitemap для повного обходу сайту' => 'Include sitemap for a full-site crawl',
                'Аналізувати' => 'Analyze',
                'Зібрати сторінку' => 'Collect page',
                'Зібрати пов’язані сторінки' => 'Collect related pages',
                'Продовжити чергу' => 'Resume queue',
                'Візуальний конструктор' => 'Visual selector',
                'Завантажте попередній перегляд та натисніть на елементи сторінки. Вибрані поля можна зберегти як профіль.' => 'Load the preview and click page elements to select fields. Save the selected fields as a reusable profile.',
                'Завантажити попередній перегляд' => 'Load page preview',
                'Зберегти профіль' => 'Save profile',
                'Виберіть профіль' => 'Select a profile',
                'Очікування' => 'Waiting',
                'Зібрані дані' => 'Collected data',
                'Тип джерела' => 'Source type',
                'Усі типи' => 'All types',
                'Товари' => 'Products',
                'Статті та новини' => 'Articles and news',
                'Бізнеси й послуги' => 'Businesses and services',
                'Оголошення' => 'Ads',
                'Інші списки' => 'Other listings',
                'Результати збору — показати / сховати' => 'Collection results — show / hide',
                'Prom і WooCommerce мають спеціальні CSV-схеми. Rozetka експортується як зовнішній CSV і потребує зіставлення полів та категорії в кабінеті продавця. OpenCart і Joomla — універсальні CSV для імпортера, встановленого на вашому сайті.' => 'Prom and WooCommerce use dedicated CSV schemas. Rozetka is exported as an external CSV and requires field/category mapping in the seller cabinet. OpenCart and Joomla exports are generic CSV files for the importer installed on your site.',
                'Поки немає результатів.' => 'No results yet.',
                'Експорт CSV' => 'Export CSV',
                'Роздільник CSV' => 'CSV delimiter',
                'Записи WordPress' => 'WordPress posts',
                'Сторінки WordPress' => 'WordPress pages',
                'Товари WooCommerce' => 'WooCommerce products',
                'Чернетка' => 'Draft',
                'Опублікувати одразу' => 'Publish immediately',
                'Опублікувати на цьому сайті' => 'Publish to this site',
                'Журнал' => 'Activity log',
                'UA Parser готовий.' => 'UA Parser is ready.',
                'Універсальний збір публічних сторінок, візуальний вибір полів, профілі та імпорт у WordPress/WooCommerce.' => 'Universal public-page collection, visual field selection, reusable profiles and WordPress/WooCommerce import.'
            );
            $html = strtr($html, $translations);
        }
        echo $html;
        echo '<div class="uap50-footer" style="text-align:center;padding:18px 0;color:#687386"><a href="https://uaserver.pp.ua/" target="_blank" rel="noopener noreferrer">UAServer</a> — ' . esc_html(strpos(get_locale(), 'uk') === 0 ? 'Інструменти для WordPress та автоматизації сайтів' : 'Tools for WordPress and website automation') . '</div>';
    }

    private function auth() {
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        check_ajax_referer(self::NONCE, 'nonce');
    }

    private function safe_url($url) {
        $url = esc_url_raw(trim((string) $url), array('http', 'https'));
        if (!$url || !UAP50_Data::is_safe_remote_url($url)) {
            return new WP_Error('uap_url', 'Некоректна адреса або доступ до приватної/зарезервованої мережі заборонено.');
        }
        return $url;
    }

    private function get_html($url) {
        $target = $url;
        $visited = array();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $safe = $this->safe_url($target);
            if (is_wp_error($safe)) return $safe;
            if (isset($visited[$safe])) return new WP_Error('uap_redirect_loop', 'Виявлено цикл перенаправлень.');
            $visited[$safe] = true;
            $response = wp_safe_remote_get($safe, array(
                'timeout' => 20,
                'redirection' => 0,
                'limit_response_size' => 2500000,
                'headers' => array('User-Agent' => 'UA-Parser/5.0 WordPress plugin')
            ));
            if (is_wp_error($response)) return $response;
            $code = (int) wp_remote_retrieve_response_code($response);
            if (in_array($code, array(301, 302, 303, 307, 308), true)) {
                $location = wp_remote_retrieve_header($response, 'location');
                if (!$location) return new WP_Error('uap_redirect', 'Перенаправлення не містить адреси.');
                $target = $this->absolute_url($location, $safe);
                if (!$target) return new WP_Error('uap_redirect', 'Некоректна адреса перенаправлення.');
                continue;
            }
            if ($code < 200 || $code > 299) return new WP_Error('uap_http', 'Сайт повернув HTTP ' . $code . '.');
            $html = (string) wp_remote_retrieve_body($response);
            if ($html === '') return new WP_Error('uap_empty', 'Отримано порожню відповідь.');
            return $html;
        }
        return new WP_Error('uap_redirect_limit', 'Перевищено ліміт перенаправлень (4).');
    }

    private function absolute_url($value, $base) {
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

    private function extract($html, $url) {
        $old = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $ok = $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($old);
        if (!$ok) return new WP_Error('uap_html', 'Не вдалося розібрати HTML.');
        $xp = new DOMXPath($dom);

        $titleNode = $xp->query('//h1')->item(0);
        if (!$titleNode) $titleNode = $xp->query('//title')->item(0);
        $title = $titleNode ? trim(preg_replace('/\s+/u', ' ', $titleNode->textContent)) : '';

        $descNode = $xp->query('//meta[translate(@name,"DESCRIPTION","description")="description"]/@content')->item(0);
        $description = $descNode ? trim($descNode->nodeValue) : '';
        if (!$description) {
            $main = $xp->query('//article | //main | //*[@role="main"]')->item(0);
            if ($main) $description = trim(preg_replace('/\s+/u', ' ', $main->textContent));
        }

        $price = '';
        foreach (array('//*[@itemprop="price"]/@content', '//*[@itemprop="price"]', '//*[contains(@class,"price") or contains(@class,"Price")]') as $query) {
            $node = $xp->query($query)->item(0);
            if ($node) {
                $price = trim($node instanceof DOMAttr ? $node->value : $node->textContent);
                if ($price !== '') break;
            }
        }

        $images = array();
        $links = array();
        foreach ($xp->query('//a[@href]/@href') as $linkNode) {
            $link = $this->absolute_url($linkNode->nodeValue, $url);
            if ($link && wp_parse_url($link, PHP_URL_HOST) === wp_parse_url($url, PHP_URL_HOST) && !in_array($link, $links, true)) $links[] = esc_url_raw($link);
            if (count($links) >= 40) break;
        }
        foreach ($xp->query('//meta[@property="og:image"]/@content | //img[@src]/@src') as $node) {
            $src = $this->absolute_url($node->nodeValue, $url);
            if ($src && !in_array($src, $images, true)) $images[] = esc_url_raw($src);
            if (count($images) >= 10) break;
        }

        $canonical = $xp->query('//link[@rel="canonical"]/@href')->item(0);
        $source = $canonical ? $this->absolute_url($canonical->nodeValue, $url) : $url;
        return array(
            'id' => wp_generate_uuid4(),
            'source_url' => esc_url_raw($source),
            'title' => sanitize_text_field($title),
            'description' => wp_kses_post($description),
            'price' => sanitize_text_field($price),
            'images' => $images,
            'links' => $links
        );
    }

    public function scan() {
        $this->auth();
        $url = isset($_POST['url']) ? wp_unslash($_POST['url']) : '';
        $html = $this->get_html($url);
        if (is_wp_error($html)) wp_send_json_error(array('message' => $html->get_error_message()), 400);
        $item = UAP50_Data::extract($html, $url);
        if (is_wp_error($item)) wp_send_json_error(array('message' => $item->get_error_message()), 400);
        $is_english = strpos(get_locale(), 'uk') !== 0;
        wp_send_json_success(array('fields' => array(
            array('label' => $is_english ? 'Detected content type' : 'Визначений тип контенту', 'value' => isset($item['content_type']) ? $item['content_type'] : 'page'),
            array('label' => $is_english ? 'Title' : 'Заголовок', 'value' => $item['title']),
            array('label' => $is_english ? 'Description' : 'Опис', 'value' => wp_strip_all_tags($item['description'])),
            array('label' => $is_english ? 'Price' : 'Ціна', 'value' => $item['price']),
            array('label' => $is_english ? 'Images found' : 'Зображень знайдено', 'value' => count($item['images'])),
            array('label' => $is_english ? 'Attribute groups' : 'Груп характеристик', 'value' => count(isset($item['attributes']) ? $item['attributes'] : array())),
            array('label' => $is_english ? 'Variants found' : 'Знайдено варіантів', 'value' => count(isset($item['variations']) ? $item['variations'] : array())),
            array('label' => $is_english ? 'Categories found' : 'Знайдено категорій', 'value' => count(isset($item['categories']) ? $item['categories'] : array()))
        )));
    }

    public function collect() {
        $this->auth();
        $url = isset($_POST['url']) ? wp_unslash($_POST['url']) : '';
        $html = $this->get_html($url);
        if (is_wp_error($html)) wp_send_json_error(array('message' => $html->get_error_message()), 400);
        $item = UAP50_Data::extract($html, $url);
        if (is_wp_error($item)) wp_send_json_error(array('message' => $item->get_error_message()), 400);
        $key = self::STORE . get_current_user_id();
        $items = get_transient($key);
        if (!is_array($items)) $items = array();
        $source = untrailingslashit($item['source_url']);
        $found = false;
        foreach ($items as $index => $existing) {
            if (!empty($existing['source_url']) && untrailingslashit($existing['source_url']) === $source) {
                $item['id'] = isset($existing['id']) ? $existing['id'] : $item['id'];
                $items[$index] = $item;
                $found = true;
                break;
            }
        }
        if (!$found) $items[] = $item;
        set_transient($key, $items, DAY_IN_SECONDS);
        wp_send_json_success(array('items' => $items, 'count' => count($items), 'updated' => $found));
    }

    public function crawl() {
        $this->auth();
        $url = isset($_POST['url']) ? wp_unslash($_POST['url']) : '';
        $html = $this->get_html($url);
        if (is_wp_error($html)) wp_send_json_error(array('message' => $html->get_error_message()), 400);
        $seed = $this->extract($html, $url);
        if (is_wp_error($seed)) wp_send_json_error(array('message' => $seed->get_error_message()), 400);
        $items = array($seed);
        $links = array_slice(isset($seed['links']) ? $seed['links'] : array(), 0, 20);
        foreach ($links as $link) {
            if (count($items) >= 21) break;
            $page = $this->get_html($link);
            if (is_wp_error($page)) continue;
            $entry = $this->extract($page, $link);
            if (!is_wp_error($entry) && !empty($entry['title'])) $items[] = $entry;
        }
        $key = self::STORE . get_current_user_id();
        $existing = get_transient($key);
        if (!is_array($existing)) $existing = array();
        $seen = array();
        foreach ($existing as $old) $seen[$old['source_url']] = true;
        $added = 0;
        foreach ($items as $entry) {
            if (empty($seen[$entry['source_url']])) { $existing[] = $entry; $seen[$entry['source_url']] = true; $added++; }
        }
        set_transient($key, $existing, DAY_IN_SECONDS);
        wp_send_json_success(array('items' => $existing, 'count' => count($existing), 'added' => $added, 'scanned' => count($items)));
    }

    private function results() {
        $items = get_transient(self::STORE . get_current_user_id());
        return is_array($items) ? $items : array();
    }

    private function price_value($raw) {
        $value = preg_replace('/[^0-9,.]/u', '', html_entity_decode(wp_strip_all_tags((string) $raw), ENT_QUOTES, 'UTF-8'));
        if (substr_count($value, ',') === 1 && strpos($value, '.') === false) $value = str_replace(',', '.', $value);
        else $value = str_replace(',', '', $value);
        return is_numeric($value) ? wc_format_decimal($value) : '';
    }

    private function image_id($url, $post_id) {
        if (!UAP50_Data::is_safe_remote_url($url)) return 0;
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $id = media_sideload_image(esc_url_raw($url), $post_id, null, 'id');
        return is_wp_error($id) ? 0 : (int) $id;
    }

    public function publish() {
        $this->auth();
        $items = $this->results();
        if (!$items) wp_send_json_error(array('message' => 'Немає зібраних даних.'), 400);
        $selected = isset($_POST['selected_json']) ? json_decode(wp_unslash($_POST['selected_json']), true) : (isset($_POST['selected']) ? (array) wp_unslash($_POST['selected']) : array());
        if (!is_array($selected) || !$selected) wp_send_json_error(array('message' => 'Оберіть хоча б один матеріал для публікації.'), 400);
        if ($selected) $items = array_values(array_filter($items, function($item) use ($selected) { return in_array($item['id'], $selected, true); }));
        $type = isset($_POST['post_type']) ? sanitize_key($_POST['post_type']) : 'post';
        $status = isset($_POST['post_status']) ? sanitize_key($_POST['post_status']) : 'draft';
        if (!in_array($type, array('post', 'page', 'product'), true)) wp_send_json_error(array('message' => 'Непідтримуваний тип.'), 400);
        if (!in_array($status, array('draft', 'publish'), true)) $status = 'draft';
        if ($type === 'product' && !class_exists('WooCommerce')) wp_send_json_error(array('message' => 'WooCommerce не активований.'), 400);

        $created = array();
        $duplicates = 0;
        foreach ($items as $item) {
            $source = isset($item['source_url']) ? esc_url_raw($item['source_url']) : '';
            $existing = get_posts(array(
                'post_type' => $type === 'product' ? 'product' : $type,
                'post_status' => array('publish', 'draft', 'pending', 'private'),
                'meta_key' => '_uap50_source_url',
                'meta_value' => $source,
                'fields' => 'ids',
                'numberposts' => 1
            ));
            if ($existing) { $duplicates++; continue; }

            $title = !empty($item['title']) ? sanitize_text_field($item['title']) : 'Матеріал без назви';
            $description = !empty($item['description']) ? wp_kses_post($item['description']) : '';
            if ($type === 'product') {
                $product = new WC_Product_Simple();
                $product->set_name($title);
                $product->set_status($status);
                $product->set_description($description);
                $price = $this->price_value(isset($item['price']) ? $item['price'] : '');
                if ($price !== '') $product->set_regular_price($price);
                $product->update_meta_data('_uap50_source_url', $source);
                $post_id = $product->save();
            } else {
                $post_id = wp_insert_post(array(
                    'post_type' => $type,
                    'post_status' => $status,
                    'post_title' => $title,
                    'post_content' => $description,
                    'meta_input' => array('_uap50_source_url' => $source)
                ), true);
                if (is_wp_error($post_id)) continue;
            }

            if ($post_id && !empty($item['images'][0])) {
                $attachment = $this->image_id($item['images'][0], $post_id);
                if ($attachment) set_post_thumbnail($post_id, $attachment);
            }
            if ($post_id) $created[] = array('id' => (int) $post_id, 'title' => $title);
        }
        wp_send_json_success(array('created' => $created, 'count' => count($created), 'duplicates' => $duplicates));
    }

    public function export() {
        if (!current_user_can('manage_options')) wp_die('Недостатньо прав.');
        check_admin_referer('uap50_export');
        $items = $this->results();
        if (isset($_POST['selected_json'])) {
            $selected = json_decode(wp_unslash($_POST['selected_json']), true);
            if (!is_array($selected) || !$selected) wp_die('Оберіть хоча б один матеріал для експорту.');
            $items = array_values(array_filter($items, function($item) use ($selected) { return !empty($item['id']) && in_array($item['id'], $selected, true); }));
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=ua-parser-export.csv');
        $out = fopen('php://output', 'w');
        $delimiter = isset($_POST['delimiter']) ? substr(sanitize_text_field(wp_unslash($_POST['delimiter'])), 0, 1) : ';';
        if ($delimiter === '') $delimiter = ';';
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array('source_url', 'title', 'description', 'price', 'images'), $delimiter);
        foreach ($items as $item) {
            fputcsv($out, array($item['source_url'], $item['title'], wp_strip_all_tags($item['description']), $item['price'], implode('|', $item['images'])), $delimiter);
        }
        fclose($out);
        exit;
    }
}
new UA_Parser_50();

/** GitHub Releases updater. Expects a release asset named ua-parser.zip. */
final class UAP50_GitHub_Updater {
    const API = 'https://api.github.com/repos/portallcomua/UA-Parser/releases?per_page=10';
    const REPO = 'https://github.com/portallcomua/UA-Parser';
    private $plugin_file;
    public function __construct() {
        $this->plugin_file = plugin_basename(__FILE__);
        add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
        add_filter('plugins_api', array($this, 'plugin_info'), 20, 3);
    }
    private function release() {
        $cached = get_site_transient('uap50_github_release');
        if ($cached !== false) return $cached;
        $response = wp_remote_get(self::API, array('timeout' => 8, 'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Parser-WordPress-Updater')));
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            set_site_transient('uap50_github_release', array(), 15 * MINUTE_IN_SECONDS);
            return array();
        }
        $releases = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($releases)) {
            set_site_transient('uap50_github_release', array(), HOUR_IN_SECONDS);
            return array();
        }
        $data = array();
        foreach ($releases as $candidate) {
            if (is_array($candidate) && !empty($candidate['tag_name']) && empty($candidate['draft'])) { $data = $candidate; break; }
        }
        if (!$data) {
            set_site_transient('uap50_github_release', array(), HOUR_IN_SECONDS);
            return array();
        }
        $package = '';
        if (!empty($data['assets']) && is_array($data['assets'])) {
            foreach ($data['assets'] as $asset) {
                if (!empty($asset['name']) && $asset['name'] === 'ua-parser.zip' && !empty($asset['browser_download_url'])) {
                    $package = esc_url_raw($asset['browser_download_url']);
                    break;
                }
            }
        }
        $release = array('version' => ltrim(sanitize_text_field($data['tag_name']), 'vV'), 'package' => $package, 'html_url' => !empty($data['html_url']) ? esc_url_raw($data['html_url']) : self::REPO, 'body' => !empty($data['body']) ? wp_kses_post($data['body']) : '');
        set_site_transient('uap50_github_release', $release, 6 * HOUR_IN_SECONDS);
        return $release;
    }
    public function inject_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) return $transient;
        $release = $this->release();
        if (empty($release['version']) || empty($release['package'])) return $transient;
        if (version_compare($release['version'], UA_Parser_50::VERSION, '>')) {
            $transient->response[$this->plugin_file] = (object) array('slug' => 'ua-parser', 'plugin' => $this->plugin_file, 'new_version' => $release['version'], 'url' => self::REPO, 'package' => $release['package'], 'tested' => '6.8', 'requires_php' => '7.4');
        }
        return $transient;
    }
    public function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'ua-parser') return $result;
        $release = $this->release();
        $info = new stdClass();
        $info->name = 'UA Parser'; $info->slug = 'ua-parser';
        $info->version = !empty($release['version']) ? $release['version'] : UA_Parser_50::VERSION;
        $info->author = '<a href="https://github.com/portallcomua">portallcomua</a>';
        $info->homepage = self::REPO; $info->download_link = !empty($release['package']) ? $release['package'] : '';
        $info->requires = '6.0'; $info->requires_php = '7.4'; $info->tested = '6.8';
        $info->sections = array('description' => 'Універсальний збір публічного вебконтенту та перенесення даних у WordPress/WooCommerce.', 'changelog' => !empty($release['body']) ? $release['body'] : 'Інформація про зміни доступна у GitHub Releases.');
        return $info;
    }
}
new UAP50_GitHub_Updater();

require_once __DIR__ . '/includes/class-uap50-data.php';
require_once __DIR__ . '/includes/class-uap50-advanced.php';
require_once __DIR__ . '/includes/class-uap50-paybox.php';
