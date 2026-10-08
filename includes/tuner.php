<?php
/**
 * Optional, reversible site tuning controls.
 */
defined('ABSPATH') || exit;

function mozzy_assistance_tuner_settings()
{
    $saved = (array) get_option('mozzy_assistance_tuner', []);
    $settings = wp_parse_args($saved, [
        'close_comments' => 'no',
        'block_xmlrpc_pingbacks' => 'no',
        'disable_emoji' => 'no',
        'clean_head' => 'no',
        'limit_revisions' => 'no',
    ]);

    foreach (array_keys($settings) as $key) {
        $settings[$key] = mozzy_assistance_license_module_allowed('tuner') && $settings[$key] === 'yes' ? 'yes' : 'no';
    }

    return $settings;
}

add_action('admin_menu', function () {
    add_submenu_page(
        'mozzy-assistance',
        __('Site Tuner', 'mozzy-assistance'),
        __('Tuner', 'mozzy-assistance'),
        'mozzy_access_tuner',
        'mozzy-assistance-tuner',
        'mozzy_assistance_render_tuner_page'
    );
}, 20);

function mozzy_assistance_render_tuner_page()
{
    if (! mozzy_assistance_access_allowed('tuner')) {
        wp_die(esc_html__('You are not allowed to manage site tuning.', 'mozzy-assistance'));
    }

    $settings = mozzy_assistance_tuner_settings();
    $controls = [
        'close_comments' => [
            __('Close comments on posts and pages', 'mozzy-assistance'),
            __('Closes comments and pingbacks on all posts and pages, and hides Comments from the admin menu and toolbar. Existing comments stay accessible; product reviews and custom post types are unaffected.', 'mozzy-assistance'),
        ],
        'block_xmlrpc_pingbacks' => [
            __('Block XML-RPC pingbacks', 'mozzy-assistance'),
            __('Removes the public pingback methods from XML-RPC without disabling authenticated publishing integrations.', 'mozzy-assistance'),
        ],
        'disable_emoji' => [
            __('Disable WordPress emoji assets', 'mozzy-assistance'),
            __('Stops WordPress emoji scripts and styles on the site, admin, and embeds. Emoji characters still display using the visitor’s device fonts.', 'mozzy-assistance'),
        ],
        'clean_head' => [
            __('Remove legacy head tags', 'mozzy-assistance'),
            __('Removes the RSD, Windows Live Writer, and WordPress generator tags from public pages. RSS feeds, REST API, and oEmbed remain available.', 'mozzy-assistance'),
        ],
        'limit_revisions' => [
            __('Keep at most 10 revisions per post', 'mozzy-assistance'),
            __('Limits future stored revisions. Existing revisions are not deleted; a stricter site setting still takes precedence.', 'mozzy-assistance'),
        ],
    ];
    ?>
    <div class="wrap mozzy-tuner-settings">
        <h1><?php esc_html_e('Site Tuner', 'mozzy-assistance'); ?></h1>
        <p><?php esc_html_e('Choose only the changes that fit this website. All controls start off and can be reversed.', 'mozzy-assistance'); ?></p>
        <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This read-only flag displays a save confirmation. ?>
        <?php if (isset($_GET['updated']) && is_string($_GET['updated']) && sanitize_text_field(wp_unslash($_GET['updated'])) === '1') : ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Tuner settings saved.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="mozzy_assistance_save_tuner">
            <?php wp_nonce_field('mozzy_assistance_save_tuner'); ?>
            <table class="form-table" role="presentation">
                <?php foreach ($controls as $key => $control) : ?>
                    <tr><th scope="row"><?php echo esc_html($control[0]); ?></th><td>
                        <label class="mozzy-setting-switch"><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="yes" role="switch" aria-label="<?php echo esc_attr($control[0]); ?>" <?php checked($settings[$key], 'yes'); ?>><span class="mozzy-switch-track" aria-hidden="true"></span><span data-mozzy-tuner-switch-state data-on="<?php esc_attr_e('Enable', 'mozzy-assistance'); ?>" data-off="<?php esc_attr_e('Disable', 'mozzy-assistance'); ?>"><?php echo esc_html($settings[$key] === 'yes' ? __('Enable', 'mozzy-assistance') : __('Disable', 'mozzy-assistance')); ?></span></label>
                        <p class="description"><?php echo esc_html($control[1]); ?></p>
                    </td></tr>
                <?php endforeach; ?>
            </table>
            <?php submit_button(__('Save Tuner', 'mozzy-assistance')); ?>
        </form>
        <div class="mozzy-tuner-audit">
            <h2><?php esc_html_e('Site health checks', 'mozzy-assistance'); ?></h2>
            <p><?php esc_html_e('Review autoloaded options, cache, scheduled tasks, and the latest 200 image uploads. These checks do not change site data.', 'mozzy-assistance'); ?></p>
            <button type="button" class="button" data-mozzy-tuner-checks data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-site-health-url="<?php echo esc_url(admin_url('site-health.php')); ?>" data-media-url="<?php echo esc_url(admin_url('upload.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_tuner_checks')); ?>"><?php esc_html_e('Run checks', 'mozzy-assistance'); ?></button>
            <p class="description screen-reader-text" data-mozzy-tuner-status role="status" aria-live="polite"></p>
            <div class="mozzy-tuner-results" data-mozzy-tuner-results hidden></div>
        </div>
    </div>
    <?php
}

add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (in_array($hook_suffix, ['geckada_page_mozzy-assistance-tuner', 'mozzy_page_mozzy-assistance-tuner'], true)) {
        wp_enqueue_style('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.css', [], MOZZY_ASSISTANCE_VERSION);
        wp_enqueue_script('mozzy-assistance-tuner', MOZZY_ASSISTANCE_URL.'assets/tuner.js', [], MOZZY_ASSISTANCE_VERSION, true);
    }
});

function mozzy_assistance_tuner_autoload_audit()
{
    $options = wp_load_alloptions();
    $sizes = [];
    $total = 0;
    foreach ($options as $name => $value) {
        $size = strlen(is_scalar($value) ? (string) $value : maybe_serialize($value));
        $total += $size;
        $sizes[] = ['name' => (string) $name, 'bytes' => $size];
    }
    usort($sizes, function ($first, $second) {
        return $second['bytes'] <=> $first['bytes'];
    });

    return [
        'total_bytes' => $total,
        'threshold_bytes' => 800000,
        'count' => count($options),
        'largest' => array_slice($sizes, 0, 5),
    ];
}

function mozzy_assistance_tuner_image_audit()
{
    $ids = get_posts([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'post_mime_type' => 'image',
        'posts_per_page' => 200,
        'orderby' => 'date',
        'order' => 'DESC',
        'fields' => 'ids',
        'no_found_rows' => true,
    ]);
    $large = [];
    $unavailable = 0;
    foreach ($ids as $id) {
        $path = get_attached_file($id);
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            $unavailable++;
            continue;
        }
        $bytes = filesize($path);
        if ($bytes === false) {
            $unavailable++;
            continue;
        }
        $metadata = wp_get_attachment_metadata($id);
        $width = is_array($metadata) ? (int) ($metadata['width'] ?? 0) : 0;
        $height = is_array($metadata) ? (int) ($metadata['height'] ?? 0) : 0;
        if ($bytes < 2 * MB_IN_BYTES && max($width, $height) < 3000) {
            continue;
        }
        $large[] = [
            'title' => get_the_title($id) ?: basename($path),
            'bytes' => $bytes,
            'width' => $width,
            'height' => $height,
            'url' => get_edit_post_link($id, 'raw') ?: '',
        ];
    }
    usort($large, function ($first, $second) {
        return $second['bytes'] <=> $first['bytes'];
    });

    return [
        'scanned' => count($ids),
        'unavailable' => $unavailable,
        'threshold_bytes' => 2 * MB_IN_BYTES,
        'large' => array_slice($large, 0, 10),
        'large_count' => count($large),
    ];
}

add_action('wp_ajax_mozzy_assistance_tuner_checks', function () {
    if (! mozzy_assistance_access_allowed('tuner')) {
        wp_send_json_error(['message' => __('You are not allowed to run site checks.', 'mozzy-assistance')], 403);
    }
    check_ajax_referer('mozzy_assistance_tuner_checks', 'nonce');

    require_once ABSPATH.'wp-admin/includes/class-wp-site-health.php';
    $health = WP_Site_Health::get_instance();
    $summarize = function ($result) {
        return [
            'status' => in_array($result['status'] ?? '', ['good', 'recommended', 'critical'], true) ? $result['status'] : 'recommended',
            'label' => sanitize_text_field(wp_strip_all_tags($result['label'] ?? '')),
        ];
    };

    $test = function ($method) use ($health, $summarize) {
        if (! method_exists($health, $method)) {
            return ['status' => 'recommended', 'label' => __('This check requires a newer WordPress version.', 'mozzy-assistance')];
        }

        return $summarize($health->{$method}());
    };

    wp_send_json_success([
        'autoload' => mozzy_assistance_tuner_autoload_audit(),
        'cache' => [
            'page' => $test('get_test_page_cache'),
            'object' => $test('get_test_persistent_object_cache'),
            'scheduled' => $test('get_test_scheduled_events'),
        ],
        'images' => mozzy_assistance_tuner_image_audit(),
    ]);
});

add_action('admin_post_mozzy_assistance_save_tuner', function () {
    if (! mozzy_assistance_access_allowed('tuner')) {
        wp_die(esc_html__('You are not allowed to manage site tuning.', 'mozzy-assistance'));
    }
    check_admin_referer('mozzy_assistance_save_tuner');

    $settings = [];
    foreach (array_keys(mozzy_assistance_tuner_settings()) as $key) {
        $settings[$key] = isset($_POST[$key]) && is_string($_POST[$key]) && sanitize_text_field(wp_unslash($_POST[$key])) === 'yes' ? 'yes' : 'no';
    }
    update_option('mozzy_assistance_tuner', $settings, false);

    wp_safe_redirect(add_query_arg('updated', '1', admin_url('admin.php?page=mozzy-assistance-tuner')));
    exit;
});

$mozzy_tuner = mozzy_assistance_tuner_settings();

if ($mozzy_tuner['close_comments'] === 'yes') {
    add_action('admin_menu', function () {
        remove_menu_page('edit-comments.php');
    }, 999);
    add_action('admin_bar_menu', function ($admin_bar) {
        $admin_bar->remove_node('comments');
    }, 999);

    $mozzy_close_post_comments = function ($open, $post_id) {
        return in_array(get_post_type($post_id), ['post', 'page'], true) ? false : $open;
    };
    add_filter('comments_open', $mozzy_close_post_comments, 100, 2);
    add_filter('pings_open', $mozzy_close_post_comments, 100, 2);
}

if ($mozzy_tuner['block_xmlrpc_pingbacks'] === 'yes') {
    add_filter('xmlrpc_methods', function ($methods) {
        unset($methods['pingback.ping'], $methods['pingback.extensions.getPingbacks']);
        return $methods;
    });
    add_filter('wp_headers', function ($headers) {
        unset($headers['X-Pingback']);
        return $headers;
    });
}

if ($mozzy_tuner['disable_emoji'] === 'yes') {
    add_action('init', function () {
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('admin_print_scripts', 'print_emoji_detection_script');
        remove_action('embed_head', 'print_emoji_detection_script');
        remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
        remove_action('enqueue_embed_scripts', 'wp_enqueue_emoji_styles');
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_action('admin_print_styles', 'print_emoji_styles');
        remove_filter('the_content_feed', 'wp_staticize_emoji');
        remove_filter('comment_text_rss', 'wp_staticize_emoji');
        remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
    });
    add_filter('emoji_svg_url', '__return_false');
    add_filter('tiny_mce_plugins', function ($plugins) {
        return is_array($plugins) ? array_values(array_diff($plugins, ['wpemoji'])) : $plugins;
    });
}

if ($mozzy_tuner['clean_head'] === 'yes') {
    add_action('init', function () {
        remove_action('wp_head', 'rsd_link');
        remove_action('wp_head', 'wlwmanifest_link');
        remove_action('wp_head', 'wp_generator');
    });
}

if ($mozzy_tuner['limit_revisions'] === 'yes') {
    add_filter('wp_revisions_to_keep', function ($number) {
        return $number < 0 ? 10 : min((int) $number, 10);
    }, 100);
}
