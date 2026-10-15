<?php
/** Direct support requests use Geckada's server; WordPress does not send email. */
defined('ABSPATH') || exit;

function mozzy_assistance_support_details()
{
    return ['wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION, 'mozzy' => MOZZY_ASSISTANCE_VERSION];
}

function mozzy_assistance_support_send()
{
    if (! current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Administrator access is required.'], 403);
    }
    check_ajax_referer('mozzy_assistance_support', 'nonce');
    $settings = mozzy_assistance_settings();
    if (empty($settings['token'])) {
        wp_send_json_error(['message' => 'Connect this site to Geckada first, or use the support forum.'], 403);
    }
    $email = isset($_POST['email']) && is_string($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $topic = isset($_POST['topic']) && is_string($_POST['topic']) ? sanitize_text_field(wp_unslash($_POST['topic'])) : '';
    $message = isset($_POST['message']) && is_string($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';
    $request_id = isset($_POST['request_id']) && is_string($_POST['request_id']) ? sanitize_text_field(wp_unslash($_POST['request_id'])) : '';
    if (! is_email($email) || ! in_array($topic, ['Support', 'Backup issue', 'Feature request', 'Feedback', 'Other'], true)
        || strlen($message) < 20 || strlen($message) > 20000
        || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $request_id)) {
        wp_send_json_error(['message' => 'Check your email, topic and message (20–5,000 characters).'], 422);
    }
    $payload = ['email' => $email, 'topic' => $topic, 'message' => $message, 'request_id' => $request_id];
    if (isset($_POST['include_details']) && is_string($_POST['include_details']) && sanitize_text_field(wp_unslash($_POST['include_details'])) === 'yes') {
        $payload['technical_details'] = mozzy_assistance_support_details();
    }
    $response = wp_remote_post(preg_replace('~/events$~', '/support', MOZZY_ASSISTANCE_ENDPOINT), [
        'timeout' => 20, 'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer '.$settings['token'], 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body' => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) {
        wp_send_json_error(['message' => 'Geckada could not confirm receipt. Your draft is still here; please try again.'], 502);
    }
    $code = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($code >= 200 && $code < 300 && ! empty($body['accepted']) && ! empty($body['reference'])) {
        wp_send_json_success(['message' => 'Message saved in Geckada. We will reply to your email.', 'reference' => absint($body['reference'])]);
    }
    $error = 'Geckada could not save your message. Your draft is still here; please try again.';
    if ($code === 401 || $code === 403) { $error = 'Check your Geckada connection, or use the support forum. Your draft is still here.'; }
    if ($code === 429) { $error = 'Please wait a minute before trying again. Your draft is still here.'; }
    if ($code === 404) { $error = 'Direct support is not available on your Geckada server yet. Please use the support forum.'; }
    wp_send_json_error(['message' => $error], 502);
}
add_action('wp_ajax_mozzy_assistance_support', 'mozzy_assistance_support_send');

function mozzy_assistance_support_modal()
{
    $connected = ! empty(mozzy_assistance_settings()['token']);
    ?>
    <dialog id="mozzy-support-dialog" class="mozzy-assistance-restore-dialog mozzy-support-dialog" aria-labelledby="mozzy-support-title">
        <button type="button" class="mozzy-support-close" data-close-dialog aria-label="Close Contact Geckada">×</button>
        <h2 id="mozzy-support-title">Contact Geckada</h2>
        <p>Send a private message to Geckada Support. We will reply to your email.</p>
        <?php if (! $connected) { ?><p role="status">Connect this site to Geckada to send a message. You can also <a href="https://wordpress.org/support/plugin/mozzy-assistance/" target="_blank" rel="noopener noreferrer">visit the support forum</a>.</p><?php } ?>
        <form data-mozzy-support-form action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" method="post">
            <input type="hidden" name="action" value="mozzy_assistance_support">
            <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('mozzy_assistance_support')); ?>">
            <input type="hidden" name="request_id" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
            <label for="mozzy-support-email">Reply email</label>
            <input id="mozzy-support-email" name="email" type="email" autocomplete="email" maxlength="255" required value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>">
            <label for="mozzy-support-topic">Topic</label>
            <select id="mozzy-support-topic" name="topic"><?php foreach (['Support', 'Backup issue', 'Feature request', 'Feedback', 'Other'] as $topic) { ?><option><?php echo esc_html($topic); ?></option><?php } ?></select>
            <label for="mozzy-support-message">Message</label>
            <textarea id="mozzy-support-message" name="message" rows="5" minlength="20" maxlength="5000" required placeholder="Tell us what happened or how we can help."></textarea>
            <label class="mozzy-support-consent"><input type="checkbox" name="include_details" value="yes"> Include WordPress, PHP and Geckada versions</label>
            <details><summary>Preview optional details</summary><dl><?php foreach (mozzy_assistance_support_details() as $label => $value) { ?><div><dt><?php echo esc_html(ucfirst($label)); ?></dt><dd><?php echo esc_html($value); ?></dd></div><?php } ?></dl></details>
            <p class="mozzy-support-privacy">Your message and reply email are linked to your connected Geckada project. Optional details are sent only when selected. Do not include passwords or recovery keys.</p>
            <p data-support-status role="status" aria-live="polite" tabindex="-1" hidden></p>
            <button type="submit" class="button button-primary" <?php disabled(! $connected); ?>>Send message</button>
        </form>
    </dialog>
    <?php
}
