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
        'disable_wpcom_sso' => 'no',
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
        'geckada',
        __('Site Tuner', 'mozzy-assistance'),
        __('Tuner', 'mozzy-assistance'),
        'mozzy_access_tuner',
        'geckada-tuner',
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
            __('Close comments on posts, pages and media', 'mozzy-assistance'),
            __('Blocks new comments and pingbacks; hides Comments. Existing comments, product reviews and custom post types are unchanged.', 'mozzy-assistance'),
        ],
        'disable_wpcom_sso' => [
            __('Disable WordPress.com sign-in', 'mozzy-assistance'),
            __('Turns off Jetpack sign-in. Make sure your WordPress username and password work first.', 'mozzy-assistance'),
        ],
        'block_xmlrpc_pingbacks' => [
            __('Block XML-RPC pingbacks', 'mozzy-assistance'),
            __('Blocks XML-RPC pingbacks. Publishing integrations still work.', 'mozzy-assistance'),
        ],
        'disable_emoji' => [
            __('Disable WordPress emoji assets', 'mozzy-assistance'),
            __('Removes WordPress emoji scripts and styles. Device emoji still display.', 'mozzy-assistance'),
        ],
        'clean_head' => [
            __('Remove legacy head tags', 'mozzy-assistance'),
            __('Removes legacy metadata tags. RSS, REST API and embeds still work.', 'mozzy-assistance'),
        ],
        'limit_revisions' => [
            __('Keep at most 10 revisions per post', 'mozzy-assistance'),
            __('Limits new revisions; keeps existing ones. Lower site limits still apply.', 'mozzy-assistance'),
        ],
    ];
    ?>
    <div class="wrap mozzy-tuner-settings">
        <div class="mozzy-tool-brand-heading"><span class="mozzy-assistance-mark" aria-hidden="true"><img src="<?php echo esc_url(MOZZY_ASSISTANCE_URL.'assets/geckada-icon.webp'); ?>" alt="" width="36" height="36"></span><div><span class="mozzy-backups-brand-label">Geckada</span>
        <h1><?php esc_html_e('Site Tuner', 'mozzy-assistance'); ?></h1></div></div>
        <p><?php esc_html_e('Choose only the changes that fit this website. All controls start off and can be reversed.', 'mozzy-assistance'); ?></p>
        <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- This read-only flag displays a save confirmation. ?>
        <?php if (isset($_GET['updated']) && is_string($_GET['updated']) && sanitize_text_field(wp_unslash($_GET['updated'])) === '1') : ?>
            <div data-geckada-toast role="status"><p><?php esc_html_e('Tuner settings saved.', 'mozzy-assistance'); ?></p></div>
        <?php endif; ?>
        <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
        <section class="mozzy-tuner-audit" aria-labelledby="geckada-tuner-health-heading">
            <div class="mozzy-tuner-audit-heading"><h2 id="geckada-tuner-health-heading"><?php esc_html_e('Site health', 'mozzy-assistance'); ?></h2>
            <button type="button" class="button button-secondary mozzy-action-neutral" data-mozzy-tuner-checks data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-site-health-url="<?php echo esc_url(admin_url('site-health.php')); ?>" data-media-url="<?php echo esc_url(admin_url('upload.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_tuner_checks')); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg><span data-mozzy-tuner-checks-label><?php esc_html_e('Run checks', 'mozzy-assistance'); ?></span></button></div>
            <p class="description screen-reader-text" data-mozzy-tuner-status role="status" aria-live="polite"></p>
            <div class="mozzy-tuner-results" data-mozzy-tuner-results hidden></div>
        </section>
        <hr class="mozzy-tuner-section-divider">
        <h2 class="mozzy-tuner-settings-heading"><?php esc_html_e('Site settings', 'mozzy-assistance'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="mozzy_assistance_save_tuner">
            <?php wp_nonce_field('mozzy_assistance_save_tuner'); ?>
            <table class="form-table" role="presentation">
                <?php foreach ($controls as $key => $control) : ?>
                    <tr><th scope="row"><?php echo esc_html($control[0]); ?></th><td>
                        <label class="mozzy-setting-switch"><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="yes" role="switch" aria-label="<?php echo esc_attr($control[0]); ?>" <?php checked($settings[$key], 'yes'); ?>><span class="mozzy-switch-track" aria-hidden="true"></span></label>
                        <p class="description"><?php echo esc_html($control[1]); ?></p>
                    </td></tr>
                <?php endforeach; ?>
            </table>
            <?php submit_button(__('Save Tuner', 'mozzy-assistance')); ?>
        </form>

    </div>
    <?php
}

add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (in_array($hook_suffix, ['geckada_page_geckada-tuner', 'mozzy_page_geckada-tuner'], true)) {
        wp_enqueue_style('mozzy-assistance-branding-settings', MOZZY_ASSISTANCE_URL.'assets/branding/settings.css', [], MOZZY_ASSISTANCE_VERSION);
        wp_enqueue_script('mozzy-assistance-tuner', MOZZY_ASSISTANCE_URL.'assets/tuner.js', [], MOZZY_ASSISTANCE_VERSION, true);
    }
});

function mozzy_assistance_tuner_autoload_audit()
{
    $options = wp_load_alloptions();
    if (!is_array($options)) throw new RuntimeException('Autoload data unavailable');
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

function mozzy_assistance_tuner_image_audit($deadline = null)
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
    $checked = 0;
    foreach ($ids as $id) {
        if ($deadline !== null && microtime(true) >= $deadline) break;
        $checked++;
        $path = get_attached_file($id);
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            $unavailable++;
            continue;
        }
        $bytes = @filesize($path);
        if ($bytes === false) {
            $unavailable++;
            continue;
        }
        $metadata = wp_get_attachment_metadata($id);
        $width = is_array($metadata) ? (int) ($metadata['width'] ?? 0) : 0;
        $height = is_array($metadata) ? (int) ($metadata['height'] ?? 0) : 0;
        if ($width <= 0 || $height <= 0) { $unavailable++; continue; }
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
        'scanned' => $checked,
        'sample_count' => count($ids),
        'incomplete' => $checked < count($ids),
        'unavailable' => $unavailable,
        'threshold_bytes' => 2 * MB_IN_BYTES,
        'large' => array_slice($large, 0, 10),
        'large_count' => count($large),
    ];
}

/** Each check has its own request, bounded HTTP calls and an explicit outcome. */
function mozzy_assistance_tuner_run_check($id, $budget = 12)
{
    $deadline = microtime(true) + $budget;
    $outcome = ['id' => $id, 'state' => 'unavailable', 'summary' => 'This check could not finish. Try again.', 'checked_at' => time(), 'data' => new stdClass()];
    $http_budget = function ($args) use ($deadline) {
        $args['timeout'] = min((float) ($args['timeout'] ?? 5), 3, max(0.1, $deadline - microtime(true)));
        $args['redirection'] = min((int) ($args['redirection'] ?? 5), 2);
        return $args;
    };
    $transport_failed = false;
    $observe_http = function ($response) use (&$transport_failed, $id) {
        if ($id === 'page' && (is_wp_error($response) || (is_array($response) && wp_remote_retrieve_response_code($response) !== 200))) $transport_failed = true;
    };
    $http_deadline = function ($response) use ($deadline, $observe_http) {
        if ($response !== false) $observe_http($response);
        return microtime(true) >= $deadline ? new WP_Error('geckada_health_timeout', 'Health check timed out.') : $response;
    };
    add_filter('http_request_args', $http_budget, 999);
    add_filter('pre_http_request', $http_deadline, 999);
    add_action('http_api_debug', $observe_http, 999);
    try {
        if ($id === 'autoload') {
            $data = mozzy_assistance_tuner_autoload_audit();
            if (!is_int($data['total_bytes'] ?? null) || $data['total_bytes'] < 0 || !is_int($data['count'] ?? null) || $data['count'] < 0 || !is_int($data['threshold_bytes'] ?? null) || $data['threshold_bytes'] <= 0) throw new RuntimeException('Invalid autoload result');
            $outcome['data'] = $data;
            $outcome['state'] = $data['total_bytes'] >= $data['threshold_bytes'] ? 'recommended' : 'good';
            $outcome['summary'] = size_format($data['total_bytes']).' across '.$data['count'].' autoloaded options. '.($outcome['state'] === 'good' ? 'Below the review point.' : 'Above the review point.');
        } elseif ($id === 'images') {
            $data = mozzy_assistance_tuner_image_audit($deadline);
            $outcome['data'] = $data;
            $outcome['state'] = $data['incomplete'] || $data['unavailable'] ? 'unavailable' : ($data['sample_count'] === 0 ? 'not_applicable' : ($data['large_count'] ? 'recommended' : 'good'));
            $outcome['summary'] = $data['sample_count'] === 0 ? 'There are no image uploads to check.' : $data['large_count'].' large images found in '.$data['scanned'].' of '.$data['sample_count'].' sampled uploads.';
            if ($data['incomplete']) $outcome['summary'] .= ' The time limit was reached; this scan is incomplete.';
            if ($data['unavailable']) $outcome['summary'] .= ' '.$data['unavailable'].' local files could not be checked.';
        } else {
            $methods = ['page' => 'get_test_page_cache', 'object' => 'get_test_persistent_object_cache', 'scheduled' => 'get_test_scheduled_events'];
            if (!isset($methods[$id])) throw new InvalidArgumentException('Unknown health check');
            require_once ABSPATH.'wp-admin/includes/class-wp-site-health.php';
            $health = WP_Site_Health::get_instance();
            if (!method_exists($health, $methods[$id])) {
                $outcome['state'] = 'unsupported';
                $outcome['summary'] = 'This check is not supported by this WordPress version.';
            } else {
                $result = $health->{$methods[$id]}();
                if (!is_array($result) || !in_array($result['status'] ?? '', ['good', 'recommended', 'critical'], true) || !is_string($result['label'] ?? null)) throw new RuntimeException('Invalid core result');
                $summary = sanitize_text_field(wp_strip_all_tags($result['label']));
                if ($summary === '') throw new RuntimeException('Empty core result');
                $outcome['state'] = $result['status'];
                $outcome['summary'] = $summary;
            }
        }
        if ($transport_failed) {
            $outcome['state'] = 'unavailable';
            $outcome['summary'] = 'The website could not be reached for the page cache check. Try again.';
        }
        if (microtime(true) >= $deadline && $id !== 'images') {
            $outcome['state'] = 'unavailable';
            $outcome['summary'] = 'This check exceeded its time limit. Try again.';
        }
    } catch (Throwable $error) {
        // Never disclose exception details, filesystem paths or credentials in health results.
        $outcome['state'] = 'unavailable';
        $outcome['summary'] = 'This check could not finish. Try again.';
    } finally {
        remove_filter('http_request_args', $http_budget, 999);
        remove_filter('pre_http_request', $http_deadline, 999);
        remove_action('http_api_debug', $observe_http, 999);
    }
    $outcome['checked_at'] = time();
    return $outcome;
}

add_action('wp_ajax_mozzy_assistance_tuner_checks', function () {
    if (! mozzy_assistance_access_allowed('tuner')) {
        wp_send_json_error(['message' => __('You are not allowed to run site checks.', 'mozzy-assistance')], 403);
    }
    check_ajax_referer('mozzy_assistance_tuner_checks', 'nonce');
    $id = isset($_POST['check']) && is_string($_POST['check']) ? sanitize_key(wp_unslash($_POST['check'])) : '';
    if (!in_array($id, ['autoload', 'page', 'object', 'scheduled', 'images'], true)) {
        wp_send_json_error(['message' => 'Choose a supported health check.'], 400);
    }
    wp_send_json_success(['schema_version' => 1, 'result' => mozzy_assistance_tuner_run_check($id)]);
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

    wp_safe_redirect(add_query_arg('updated', '1', admin_url('admin.php?page=geckada-tuner')));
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
        return in_array(get_post_type($post_id), ['post', 'page', 'attachment'], true) ? false : $open;
    };
    add_filter('comments_open', $mozzy_close_post_comments, 100, 2);
    add_filter('pings_open', $mozzy_close_post_comments, 100, 2);
    // Reject submission through wp_new_comment too, even when an integration skips comments_open.
    add_filter('pre_comment_approved', function ($approved, $comment) {
        if (in_array(get_post_type((int) ($comment['comment_post_ID'] ?? 0)), ['post', 'page', 'attachment'], true)) {
            return new WP_Error('comment_closed', __('Comments are closed for this item.', 'mozzy-assistance'), ['status' => 403]);
        }
        return $approved;
    }, 100, 2);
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

if ($mozzy_tuner['disable_wpcom_sso'] === 'yes') {
    $mozzy_without_sso = function ($modules) {
        return is_array($modules) ? array_values(array_diff($modules, ['sso'])) : $modules;
    };
    add_filter('option_jetpack_active_modules', $mozzy_without_sso, 100);
    add_filter('jetpack_get_default_modules', $mozzy_without_sso, 100);
}
