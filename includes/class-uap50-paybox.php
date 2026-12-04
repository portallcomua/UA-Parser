<?php
if (!defined('ABSPATH')) exit;

/**
 * Freemius integration delegated to UA Project Manager / Pay Box.
 * No SDK, Product Secret Key, or payment credentials are stored in this plugin.
 */
final class UAP50_PayBox {
    const SERVICE_SLUG = 'ua-parser';

    public static function boot() {
        add_action('plugins_loaded', array(__CLASS__, 'register_service'), 30);
        add_action('admin_footer', array(__CLASS__, 'render_admin_panel'));
    }

    public static function manager_available() {
        return class_exists('\\UAPM\\PayBox\\UPB_Services')
            && class_exists('\\UAPM\\PayBox\\UPB_Freemius');
    }

    public static function register_service() {
        if (!self::manager_available()) return;
        $service = \\UAPM\\PayBox\\UPB_Services::by_slug(self::SERVICE_SLUG);
        if (!$service && function_exists('\\UAPM\\PayBox\\upb_register_service')) {
            \\UAPM\\PayBox\\upb_register_service(
                self::SERVICE_SLUG,
                'UA Parser',
                array(
                    'service_type' => 'license',
                    'description' => 'PRO access for UA Parser WordPress plugin.',
                    'enabled' => 0,
                )
            );
        }
    }

    public static function service() {
        if (!self::manager_available()) return null;
        return \\UAPM\\PayBox\\UPB_Services::by_slug(self::SERVICE_SLUG);
    }

    public static function is_pro($user_id = 0) {
        if (!self::manager_available()) return false;
        $user_id = $user_id ? absint($user_id) : get_current_user_id();
        $user = $user_id ? get_userdata($user_id) : false;
        if (!$user || !is_email($user->user_email)) return false;
        $service = self::service();
        if (!$service || empty($service['id']) || empty($service['enabled'])) return false;
        return (bool) \\UAPM\\PayBox\\UPB_Freemius::is_email_active((int) $service['id'], $user->user_email);
    }

    private static function checkout_url($service, $email) {
        if (!$service || empty($service['enabled']) || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return '';
        $url = \\UAPM\\PayBox\\UPB_Freemius::checkout_url($service);
        if (!$url) return '';
        if (is_email($email)) $url = add_query_arg(array('user_email' => $email, 'readonly_user' => 'true'), $url);
        return $url;
    }

    public static function render_admin_panel() {
        if (!is_admin() || !current_user_can('manage_options')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'toplevel_page_ua-parser') return;

        $uk = strpos(strtolower((string) determine_locale()), 'uk') === 0;
        $title = $uk ? 'UA Parser PRO' : 'UA Parser PRO';
        echo '<section class="uap50-card" style="margin:18px 0 0"><h2>' . esc_html($title) . '</h2>';

        if (!self::manager_available()) {
            echo '<p>' . esc_html($uk ? 'Для керування оплатою та PRO-доступом активуйте UA Project Manager із вбудованим Pay Box. Базовий режим UA Parser продовжить працювати.' : 'Activate UA Project Manager with the integrated Pay Box to manage payments and PRO access. UA Parser basic mode will continue to work.') . '</p>';
            echo '</section>';
            return;
        }

        $service = self::service();
        if (!$service) {
            echo '<p>' . esc_html($uk ? 'Не вдалося зареєструвати послугу UA Parser у Pay Box.' : 'Could not register UA Parser as a Pay Box service.') . '</p></section>';
            return;
        }

        $user = wp_get_current_user();
        $email = $user && is_email($user->user_email) ? $user->user_email : '';
        $configured = !empty($service['freemius_product_id']) && !empty($service['freemius_plan_id']) && !empty($service['freemius_secret_key']) && !empty($service['freemius_checkout_url']);
        $active = self::is_pro();
        $edit_url = admin_url('admin.php?page=uapm-paybox-services&action=edit&id=' . absint($service['id']));

        if ($active) {
            echo '<p><strong style="color:#16803c">' . esc_html($uk ? 'PRO активний для поточного облікового запису.' : 'PRO is active for the current account.') . '</strong></p>';
            echo '<p>' . esc_html($uk ? 'Доступ до PRO-конструктора, профілів і розширеної черги відкрито.' : 'Access to the PRO visual selector, profiles and advanced crawl queue is enabled.') . '</p>';
        } elseif (!$configured || empty($service['enabled'])) {
            echo '<p>' . esc_html($uk ? 'Послуга UA Parser створена, але Freemius ще не налаштовано або послугу вимкнено.' : 'The UA Parser service exists, but Freemius is not configured yet or the service is disabled.') . '</p>';
        } else {
            echo '<p>' . esc_html($uk ? 'Для цього облікового запису активної PRO-ліцензії не знайдено.' : 'No active PRO license was found for this account.') . '</p>';
            $checkout = self::checkout_url($service, $email);
            if ($checkout) echo '<p><a class="button button-primary" href="' . esc_url($checkout) . '" target="_blank" rel="noopener noreferrer">' . esc_html($uk ? 'Придбати PRO через Freemius' : 'Purchase PRO via Freemius') . '</a></p>';
        }

        echo '<p><a class="button" href="' . esc_url($edit_url) . '">' . esc_html($uk ? 'Налаштувати оплату в UA Project Manager' : 'Configure payments in UA Project Manager') . '</a></p>';
        echo '<p class="description">' . esc_html($uk ? 'Product ID, Plan ID, Checkout URL і Product Secret Key налаштовуються лише в UA Project Manager → Pay Box → Послуги. Доступ активується тільки після перевірки підписаного webhook; повернення з Checkout не активує PRO.' : 'Product ID, Plan ID, Checkout URL and Product Secret Key are configured only in UA Project Manager → Pay Box → Services. Access is granted only after a verified signed webhook; returning from Checkout does not activate PRO.') . '</p>';
        echo '</section>';
    }
}
UAP50_PayBox::boot();
