<?php

/**
 * WP All Import (PMXI) + WPML синхронізація:
 * - Атрибути (таксономічні pa_*)
 * - Таксономії: product_cat, product_brand
 * - Ціни: regular, sale, дати sale, _price
 * - Склад: manage_stock, stock, stock_status, backorders...
 *
 * Важливо:
 * - Українська мова у проєкті: 'ua'
 * - pa_brand не використовуємо
 */

add_action('init', function () {
    add_action('pmxi_saved_post', 'my_saved_post_by_create', 10, 3);
    add_action('pmxi_saved_post', 'my_saved_post_by_update', 11, 3);
});

function ns_target_lang()
{
    return 'ua';
}

/**
 * Синхронізація атрибутів (як у твоєму коді: _product_attributes + терміни атрибутів)
 */
function ns_sync_attributes_from_source($source_product_id, $target_product_id, $target_lang = 'ua')
{
    // Отримуємо атрибути з їх значеннями по id товару
    $attributes = get_post_meta($source_product_id, '_product_attributes', true);
    if (!is_array($attributes) || empty($attributes)) {
        return;
    }

    $new_attributes = [];

    foreach ($attributes as $attr_arr) {
        if (empty($attr_arr['name'])) {
            continue;
        }

        $attr_tax_slug = wc_attribute_taxonomy_name($attr_arr['name']);
        // Робимо заміну в слагові "pa_pa_" на "pa_"
        if (strpos($attr_tax_slug, 'pa_pa') === 0) {
            $attr_tax_slug = str_replace('pa_pa_', 'pa_', $attr_tax_slug);
        }

        if (!taxonomy_exists($attr_tax_slug)) {
            $new_attributes[$attr_tax_slug] = $attr_arr;
            continue;
        }

        $terms = wp_get_object_terms($source_product_id, $attr_tax_slug);
        $term_ids = [];

        if (!is_wp_error($terms) && !empty($terms)) {
            foreach ($terms as $term) {
                $translated_id = apply_filters('wpml_object_id', (int)$term->term_id, $attr_tax_slug, false, $target_lang);
                if ($translated_id) {
                    $term_ids[] = (int)$translated_id;
                }
            }
        }

        // Якщо перекладених термінів немає — не затираємо терміни порожнім масивом
        if (!empty($term_ids)) {
            wp_set_object_terms($target_product_id, $term_ids, $attr_tax_slug);
        }

        $new_attributes[$attr_tax_slug] = $attr_arr;
    }

    update_post_meta($target_product_id, '_product_attributes', $new_attributes);
}

/**
 * Синхронізація таксономій (категорії/бренди)
 */
function ns_sync_taxonomy_terms($source_product_id, $target_product_id, $taxonomy, $target_lang = 'ua')
{
    if (!taxonomy_exists($taxonomy)) {
        return;
    }

    $terms = wp_get_object_terms($source_product_id, $taxonomy);
    if (is_wp_error($terms)) {
        return;
    }

    $term_ids = [];

    if (!empty($terms)) {
        foreach ($terms as $term) {
            $translated_id = apply_filters('wpml_object_id', (int)$term->term_id, $taxonomy, false, $target_lang);
            if ($translated_id) {
                $term_ids[] = (int)$translated_id;
            }
        }
    }

// Якщо перекладів немає — не чистимо терміни (бо у тебе це часто “виглядає як не синхронізувалось”)
    if (!empty($term_ids)) {
        wp_set_object_terms($target_product_id, $term_ids, $taxonomy);
    }
}

/**
 * Синхронізація цін (regular/sale + дати + формування _price)
 */
function ns_sync_prices($source_product_id, $target_product_id)
{
    $keys = [
        '_regular_price',
        '_sale_price',
        '_sale_price_dates_from',
        '_sale_price_dates_to',
    ];

    foreach ($keys as $key) {
        $val = get_post_meta($source_product_id, $key, true);
        if ($val === '' || $val === null) {
            delete_post_meta($target_product_id, $key);
        } else {
            update_post_meta($target_product_id, $key, $val);
        }
    }

    $regular = get_post_meta($target_product_id, '_regular_price', true);
    $sale = get_post_meta($target_product_id, '_sale_price', true);
    $from = (int)get_post_meta($target_product_id, '_sale_price_dates_from', true);
    $to = (int)get_post_meta($target_product_id, '_sale_price_dates_to', true);

    $now = time();
    $sale_active = ($sale !== '' && $sale !== null);

    if ($sale_active) {
        if ($from && $now < $from) $sale_active = false;
        if ($to && $now > $to) $sale_active = false;
    }

    $price = ($sale_active && $sale !== '') ? $sale : $regular;
    update_post_meta($target_product_id, '_price', $price);
}

/**
 * Встановлює SKU для RU товару:
 * SKU = ID самого RU товару
 */
function ns_set_ru_sku($product_id)
{
    $product_id = (int)$product_id;

    if ($product_id <= 0) {
        return;
    }

    $new_sku = (string)$product_id;
    $current_sku = (string)get_post_meta($product_id, '_sku', true);

    if ($current_sku === $new_sku) {
        return;
    }

    update_post_meta($product_id, '_sku', $new_sku);
    ns_refresh_lookup_tables($product_id);
}

/**
 * Синхронізація SKU:
 * - для RU товару SKU = ID цього RU товару
 * - для UA товару SKU = ID RU версії
 *
 * У поточній логіці $source_product_id тут завжди RU товар.
 */
function ns_sync_sku($source_product_id, $target_product_id)
{
    $source_product_id = (int)$source_product_id;
    $target_product_id = (int)$target_product_id;

    if ($source_product_id <= 0 || $target_product_id <= 0) {
        return;
    }

    // Гарантуємо, що у RU товару SKU = його ID
    ns_set_ru_sku($source_product_id);

    // Для UA товару SKU = ID RU версії
    $new_sku = (string)$source_product_id;
    $current_sku = (string)get_post_meta($target_product_id, '_sku', true);

    if ($current_sku === $new_sku) {
        return;
    }

    update_post_meta($target_product_id, '_sku', $new_sku);
}

/**
 * Синхронізація складу
 */
function ns_sync_stock($source_product_id, $target_product_id)
{
    $keys = [
        '_manage_stock',
        '_stock',
        '_stock_status',
        '_backorders',
        '_sold_individually',
        '_low_stock_amount',
    ];

    foreach ($keys as $key) {
        $val = get_post_meta($source_product_id, $key, true);
        if ($val === '' || $val === null) {
            delete_post_meta($target_product_id, $key);
        } else {
            update_post_meta($target_product_id, $key, $val);
        }
    }

    $manage_stock = get_post_meta($target_product_id, '_manage_stock', true);
    if ($manage_stock !== 'yes') {
        delete_post_meta($target_product_id, '_stock');
    }
}

/**
 * Оновлення lookup-таблиці WooCommerce (штатно + fallback на твій SQL)
 */
function ns_refresh_lookup_tables($product_id)
{
    $product_id = (int)$product_id;

    if (function_exists('wc_delete_product_transients')) {
        wc_delete_product_transients($product_id);
    }

    if (function_exists('wc_update_product_lookup_tables')) {
        wc_update_product_lookup_tables($product_id);
        return;
    }

// Fallback: як у твоєму коді, якщо штатної функції нема/вимкнена
    global $wpdb;
    $tablename = $wpdb->prefix . 'wc_product_meta_lookup';

    $sku = (string)get_post_meta($product_id, '_sku', true);
    $price = (float)get_post_meta($product_id, '_price', true);

    $sql = $wpdb->prepare(
        "UPDATE $tablename SET sku = %s, min_price = %f, max_price = %f WHERE product_id = %d",
        $sku,
        $price,
        $price,
        $product_id
    );
    $wpdb->query($sql);
}

/**
 * Захист від повторного входу, щоб не ловити “кругові” оновлення
 */
function ns_reentry_guard($key)
{
    static $running = [];
    if (!empty($running[$key])) return false;
    $running[$key] = true;
    return true;
}

function ns_reentry_guard_end($key)
{
    static $running = [];
    unset($running[$key]);
}

/**
 * RU -> UA під час імпорту UA (створення/оновлення UA товару)
 */
function my_saved_post_by_create($post_id)
{
    if (get_post_type($post_id) !== 'product') return;
    //ns_import_images_from_description_current($post_id);
    $guard_key = 'create_' . (int)$post_id;
    if (!ns_reentry_guard($guard_key)) return;

    $post_lang_details = apply_filters('wpml_post_language_details', null, $post_id);
    $lang = strtolower((string)($post_lang_details['language_code'] ?? ''));

    if ($lang !== 'ua') {
        update_post_meta($post_id, '_sku', $post_id);
        ns_reentry_guard_end($guard_key);
        return;
    }

    $ru_ver = apply_filters('wpml_object_id', $post_id, 'product', false, 'ru');
    if (!$ru_ver) {
        ns_reentry_guard_end($guard_key);
        return;
    }

    $target_lang = ns_target_lang();

// Атрибути
    ns_sync_attributes_from_source((int)$ru_ver, (int)$post_id, $target_lang);

// Категорії та бренди (таксономії)
    ns_sync_taxonomy_terms((int)$ru_ver, (int)$post_id, 'product_cat', $target_lang);
    ns_sync_taxonomy_terms((int)$ru_ver, (int)$post_id, 'product_brand', $target_lang);

// SKU, ціни, склад
    ns_sync_sku((int)$ru_ver, (int)$post_id);
    ns_sync_prices((int)$ru_ver, (int)$post_id);
    ns_sync_stock((int)$ru_ver, (int)$post_id);

    ns_refresh_lookup_tables((int)$post_id);

    ns_reentry_guard_end($guard_key);

}

/**
 * RU -> UA під час імпорту RU (оновлення RU товару, дотягуємо в UA)
 */
function my_saved_post_by_update($post_id)
{
    if (get_post_type($post_id) !== 'product') return;
    //ns_import_images_from_description_current($post_id);
    $guard_key = 'update_' . (int)$post_id;
    if (!ns_reentry_guard($guard_key)) return;

    $post_lang_details = apply_filters('wpml_post_language_details', null, $post_id);
    $lang = strtolower((string)($post_lang_details['language_code'] ?? ''));

    if ($lang !== 'ru') {
        ns_reentry_guard_end($guard_key);
        return;
    }

    // SKU при апдейті не оновлюємо
    // ns_set_ru_sku((int)$post_id);

    $ua_ver = apply_filters('wpml_object_id', $post_id, 'product', false, 'ua');
    if (!$ua_ver) {
        ns_reentry_guard_end($guard_key);
        return;
    }

    $target_lang = ns_target_lang();

// Атрибути (як у твоєму коді)
    ns_sync_attributes_from_source((int)$post_id, (int)$ua_ver, $target_lang);

// Категорії та бренди
    ns_sync_taxonomy_terms((int)$post_id, (int)$ua_ver, 'product_cat', $target_lang);
    ns_sync_taxonomy_terms((int)$post_id, (int)$ua_ver, 'product_brand', $target_lang);

// SKU, ціни, склад
    ns_sync_sku((int)$post_id, (int)$ua_ver);
    ns_sync_prices((int)$post_id, (int)$ua_ver);
    ns_sync_stock((int)$post_id, (int)$ua_ver);
    ns_sync_images((int)$post_id, (int)$ua_ver);
    ns_refresh_lookup_tables((int)$ua_ver);

    ns_reentry_guard_end($guard_key);
}

/**
 * Після імпорту: оновити lookup для товарів, імпортованих сьогодні
 */
add_action('pmxi_after_xml_import', 'custom_pmxi_after_xml_import', 10, 2);
function custom_pmxi_after_xml_import()
{
    $args = [
        'post_type' => 'product',
        'posts_per_page' => -1,
        'date_query' => [
            [
                'after' => date('Y-m-d'),
                'before' => date('Y-m-d', strtotime('+1 day')),
                'inclusive' => true,
            ],
        ],
        'fields' => 'ids',
    ];

    $query = new WP_Query($args);

    if (!empty($query->posts)) {
        foreach ($query->posts as $product_id) {
            ns_refresh_lookup_tables((int)$product_id);
        }
    }
}

add_action('pmxi_gallery_image', function ($att_id, $post_id) {

// якщо немає featured image → ставимо це фото
    if (!has_post_thumbnail($post_id)) {
        set_post_thumbnail($post_id, $att_id);
    }

// додаємо в галерею, якщо фото ще там немає
    $gallery = get_post_meta($post_id, '_product_image_gallery', true);
    $ids = $gallery ? explode(',', $gallery) : [];

    if (!in_array($att_id, $ids)) {
        $ids[] = $att_id;
        update_post_meta($post_id, '_product_image_gallery', implode(',', $ids));
    }

}, 10, 2);

/**
 * Імпорт зображень з опису в поточний товар
 */
function ns_import_images_from_description_current($post_id)
{
    $content = get_post_field('post_content', $post_id);
    if (empty($content)) return;

    // 〰 Замінюємо всі посилання на новий домен
    $updated_content = str_replace(
        'https://brend-podshipnik.com.ua/',
        'https://brandbearing.ninesquares.studio/',
        $content
    );

    // Оновлюємо контент і галерею
    wp_update_post([
        'ID' => $post_id,
        'post_content' => $updated_content,
    ]);
}

/**
 * Синхронізація головного зображення та галереї
 */
function ns_sync_images($source_product_id, $target_product_id) {
    // 1. Синхронізуємо головне зображення (Thumbnail)
    $thumb_id = get_post_thumbnail_id($source_product_id);
    if ($thumb_id) {
        // Шукаємо переклад цього зображення через WPML
        $translated_thumb_id = apply_filters('wpml_object_id', $thumb_id, 'attachment', false, 'ua');
        // Якщо перекладу немає, використовуємо оригінал (залежить від налаштувань WPML)
        $final_thumb_id = $translated_thumb_id ? $translated_thumb_id : $thumb_id;
        set_post_thumbnail($target_product_id, $final_thumb_id);
    }

    // 2. Синхронізуємо галерею
    $gallery = get_post_meta($source_product_id, '_product_image_gallery', true);
    if ($gallery) {
        update_post_meta($target_product_id, '_product_image_gallery', $gallery);
    }
}