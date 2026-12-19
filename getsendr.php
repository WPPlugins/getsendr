<?php
/**
 * Plugin Name:       GetSendr
 * Plugin URI:        https://getsendr.dev/guides/wordpress
 * Description:       Send all WordPress email through GetSendr's email API, so it reaches the inbox instead of spam. No SMTP settings needed.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            GetSendr
 * Author URI:        https://getsendr.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       getsendr
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GETSENDR_VERSION', '1.0.0');

final class GetSendr_Plugin
{
    const OPTION = 'getsendr_settings';
    const STATUS = 'getsendr_status';
    const API_BASE = 'https://api.getsendr.dev';

    public static function init()
    {
        add_filter('pre_wp_mail', [__CLASS__, 'send'], 10, 2);
        if (is_admin()) {
            add_action('admin_menu', [__CLASS__, 'menu']);
            add_action('admin_init', [__CLASS__, 'register_settings']);
            add_action('admin_post_getsendr_test', [__CLASS__, 'send_test']);
            add_action('admin_notices', [__CLASS__, 'notice']);
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'action_links']);
        }
    }

    // ------------------------------------------------------------ settings

    public static function settings()
    {
        $saved = get_option(self::OPTION, []);
        return wp_parse_args(is_array($saved) ? $saved : [], [
            'api_key' => '',
            'from_email' => '',
            'from_name' => '',
            'force_from' => 1,
        ]);
    }

    /** The key from wp-config.php wins, so it can be kept out of the database. */
    public static function api_key()
    {
        if (defined('GETSENDR_API_KEY') && GETSENDR_API_KEY) {
            return (string) GETSENDR_API_KEY;
        }
        return (string) self::settings()['api_key'];
    }

    public static function api_base()
    {
        return defined('GETSENDR_API_BASE') && GETSENDR_API_BASE ? rtrim((string) GETSENDR_API_BASE, '/') : self::API_BASE;
    }

    // ------------------------------------------------------------ sending

    /**
     * Runs inside wp_mail(). Returning null lets WordPress send the email itself; true or false
     * means GetSendr handled it.
     */
    public static function send($return, $atts)
    {
        if ($return !== null) {
            return $return; // Another plugin already sent it.
        }
        $key = self::api_key();
        if ($key === '') {
            return null; // Not connected yet: leave WordPress's own mail alone.
        }

        $mail = self::build($atts);
        if (is_wp_error($mail)) {
            return self::failed($mail->get_error_message(), $atts);
        }

        $response = wp_remote_post(self::api_base() . '/emails', [
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer ' . $key,
                'Content-Type' => 'application/json',
                'User-Agent' => 'getsendr-wordpress/' . GETSENDR_VERSION,
            ],
            'body' => wp_json_encode($mail),
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            /* translators: %s: the network error */
            return self::failed(sprintf(__('Could not reach GetSendr: %s', 'getsendr'), $response->get_error_message()), $atts);
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($body) && isset($body['message']) ? (string) $body['message'] : sprintf('HTTP %d', $code);
            return self::failed($message, $atts);
        }

        update_option(self::STATUS, [
            'ok' => true,
            'time' => time(),
            'id' => is_array($body) && isset($body['id']) ? (string) $body['id'] : '',
            'message' => '',
        ], false);
        do_action('wp_mail_succeeded', $atts);
        return true;
    }

    private static function failed($message, $atts)
    {
        update_option(self::STATUS, ['ok' => false, 'time' => time(), 'id' => '', 'message' => $message], false);
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'GetSendr: ' . $message, $atts));
        return false;
    }

    /** Turns wp_mail()'s arguments into a GetSendr API request body. */
    public static function build($atts)
    {
        $settings = self::settings();
        $to = self::addresses($atts['to'] ?? []);
        if (!$to) {
            return new WP_Error('getsendr', __('The email has no recipient.', 'getsendr'));
        }

        $headers = $atts['headers'] ?? [];
        if (!is_array($headers)) {
            $headers = explode("\n", str_replace("\r\n", "\n", (string) $headers));
        }
        $from_email = '';
        $from_name = '';
        $content_type = '';
        $cc = [];
        $bcc = [];
        $reply_to = [];
        foreach ($headers as $line) {
            if (strpos((string) $line, ':') === false) {
                continue;
            }
            list($name, $value) = explode(':', (string) $line, 2);
            $name = strtolower(trim($name));
            $value = trim($value);
            switch ($name) {
                case 'from':
                    list($from_email, $from_name) = self::split_address($value);
                    break;
                case 'cc':
                    $cc = array_merge($cc, self::addresses($value));
                    break;
                case 'bcc':
                    $bcc = array_merge($bcc, self::addresses($value));
                    break;
                case 'reply-to':
                    $reply_to = array_merge($reply_to, self::addresses($value));
                    break;
                case 'content-type':
                    $content_type = strtolower(trim(explode(';', $value)[0]));
                    break;
            }
        }

        // The sender: the same order WordPress uses, with the plugin's address as the default.
        $site_from = $settings['from_email'] !== '' ? $settings['from_email'] : self::default_from();
        $site_name = $settings['from_name'] !== '' ? $settings['from_name'] : wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        if ($from_email === '') {
            $from_email = $site_from;
        }
        if ($from_name === '') {
            $from_name = $site_name;
        }
        $from_email = apply_filters('wp_mail_from', $from_email);
        $from_name = apply_filters('wp_mail_from_name', $from_name);

        // Contact forms often send "from" the visitor, which no one can verify. Send from the site's
        // address instead and make replies go to the visitor.
        if (!empty($settings['force_from']) && $settings['from_email'] !== '' && strcasecmp($from_email, $settings['from_email']) !== 0) {
            if (!$reply_to && is_email($from_email)) {
                $reply_to[] = $from_email;
            }
            $from_email = $settings['from_email'];
            $from_name = $site_name;
        }

        if ($content_type === '') {
            $content_type = 'text/plain';
        }
        $content_type = apply_filters('wp_mail_content_type', $content_type);
        $message = (string) ($atts['message'] ?? '');

        $mail = [
            'from' => $from_name !== '' ? self::format_address($from_email, $from_name) : $from_email,
            'to' => $to,
            'subject' => (string) ($atts['subject'] ?? ''),
            'tags' => ['source' => 'wordpress'],
        ];
        if ($content_type === 'text/html') {
            $mail['html'] = $message;
        } else {
            $mail['text'] = $message;
        }
        if ($cc) {
            $mail['cc'] = $cc;
        }
        if ($bcc) {
            $mail['bcc'] = $bcc;
        }
        if ($reply_to) {
            $mail['reply_to'] = $reply_to;
        }

        $files = $atts['attachments'] ?? [];
        if (!is_array($files)) {
            $files = explode("\n", str_replace("\r\n", "\n", (string) $files));
        }
        $attachments = [];
        foreach ($files as $name => $path) {
            $path = trim((string) $path);
            if ($path === '') {
                continue;
            }
            if (!is_readable($path)) {
                /* translators: %s: file name */
                return new WP_Error('getsendr', sprintf(__('Attachment %s could not be read.', 'getsendr'), basename($path)));
            }
            $attachments[] = [
                'filename' => is_string($name) && $name !== '' ? $name : basename($path),
                'content' => base64_encode((string) file_get_contents($path)),
            ];
        }
        if ($attachments) {
            $mail['attachments'] = $attachments;
        }

        return apply_filters('getsendr_email', $mail, $atts);
    }

    private static function default_from()
    {
        $host = wp_parse_url(network_home_url(), PHP_URL_HOST);
        $host = is_string($host) ? preg_replace('/^www\./i', '', $host) : 'localhost';
        return 'wordpress@' . $host;
    }

    /** "a@x.com, Jo <b@y.com>" or an array of them, as a list. Commas inside quotes are kept. */
    public static function addresses($value)
    {
        $list = is_array($value) ? $value : str_getcsv((string) $value, ',', '"', '\\');
        $out = [];
        foreach ($list as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            list($email, $name) = self::split_address($item);
            if ($email !== '') {
                $out[] = $name !== '' ? self::format_address($email, $name) : $email;
            }
        }
        return $out;
    }

    /** "Jo Smith <jo@x.com>" becomes [jo@x.com, Jo Smith]. */
    public static function split_address($value)
    {
        $value = trim((string) $value);
        if (preg_match('/^(.*)<\s*([^<>\s]+@[^<>\s]+)\s*>\s*$/', $value, $m)) {
            return [trim($m[2]), trim(trim($m[1]), "\"' ")];
        }
        return [$value, ''];
    }

    private static function format_address($email, $name)
    {
        $name = str_replace(['"', "\r", "\n"], '', (string) $name);
        return '"' . $name . '" <' . $email . '>';
    }

    // ------------------------------------------------------------ admin

    public static function menu()
    {
        add_options_page(__('GetSendr', 'getsendr'), __('GetSendr', 'getsendr'), 'manage_options', 'getsendr', [__CLASS__, 'page']);
    }

    public static function action_links($links)
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=getsendr')) . '">' . esc_html__('Settings', 'getsendr') . '</a>');
        return $links;
    }

    public static function register_settings()
    {
        register_setting('getsendr', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize'],
            'default' => [],
        ]);
    }

    public static function sanitize($input)
    {
        $old = self::settings();
        $input = is_array($input) ? $input : [];
        $key = isset($input['api_key']) ? trim(sanitize_text_field(wp_unslash($input['api_key']))) : '';
        if ($key === '' && empty($input['clear_key'])) {
            $key = $old['api_key']; // An empty box keeps the saved key: it isn't shown again.
        }
        if ($key !== '' && !preg_match('/^sk_[A-Za-z0-9_]+$/', $key)) {
            add_settings_error(self::OPTION, 'key', __('That doesn\'t look like a GetSendr API key. Keys start with sk_.', 'getsendr'));
            $key = $old['api_key'];
        }
        $from = isset($input['from_email']) ? sanitize_email(wp_unslash($input['from_email'])) : '';
        if (isset($input['from_email']) && trim((string) $input['from_email']) !== '' && !is_email($from)) {
            add_settings_error(self::OPTION, 'from', __('The From email isn\'t a valid email address.', 'getsendr'));
            $from = $old['from_email'];
        }
        return [
            'api_key' => $key,
            'from_email' => $from,
            'from_name' => isset($input['from_name']) ? sanitize_text_field(wp_unslash($input['from_name'])) : '',
            'force_from' => empty($input['force_from']) ? 0 : 1,
        ];
    }

    public static function notice()
    {
        if (!current_user_can('manage_options') || self::api_key() !== '') {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array($screen->id, ['plugins', 'dashboard'], true)) {
            return;
        }
        echo '<div class="notice notice-warning"><p>'
            . esc_html__('GetSendr is installed but not connected, so WordPress is still sending email itself.', 'getsendr')
            . ' <a href="' . esc_url(admin_url('options-general.php?page=getsendr')) . '">' . esc_html__('Add your API key', 'getsendr') . '</a></p></div>';
    }

    public static function page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        $from_config = defined('GETSENDR_API_KEY') && GETSENDR_API_KEY;
        $connected = self::api_key() !== '';
        $status = get_option(self::STATUS);
        $test = isset($_GET['getsendr_test']) ? sanitize_key(wp_unslash($_GET['getsendr_test'])) : '';
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('GetSendr', 'getsendr'); ?></h1>
            <p><?php esc_html_e('Sends all of this site\'s email through GetSendr: contact forms, password resets, WooCommerce orders and everything else.', 'getsendr'); ?></p>

            <?php if ($test === 'sent') : ?>
                <div class="notice notice-success"><p><?php esc_html_e('Test email sent. It\'s also listed under Emails in your GetSendr dashboard.', 'getsendr'); ?></p></div>
            <?php elseif ($test === 'failed') : ?>
                <div class="notice notice-error"><p><?php echo esc_html(sprintf(
                    /* translators: %s: the error */
                    __('The test email wasn\'t sent: %s', 'getsendr'),
                    is_array($status) && !empty($status['message']) ? $status['message'] : __('WordPress gave no reason.', 'getsendr')
                )); ?></p></div>
            <?php elseif ($test === 'bad') : ?>
                <div class="notice notice-error"><p><?php esc_html_e('Enter a valid email address to send the test to.', 'getsendr'); ?></p></div>
            <?php endif; ?>

            <?php if ($connected && is_array($status) && !empty($status['time'])) : ?>
                <p><strong><?php esc_html_e('Last email:', 'getsendr'); ?></strong>
                    <?php echo esc_html(sprintf(
                        /* translators: %s: how long ago */
                        __('%s ago', 'getsendr'),
                        human_time_diff((int) $status['time'])
                    )); ?> &middot;
                    <?php echo $status['ok'] ? esc_html__('sent', 'getsendr') : esc_html(sprintf(
                        /* translators: %s: the error */
                        __('failed: %s', 'getsendr'),
                        $status['message']
                    )); ?>
                </p>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('getsendr'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="getsendr_key"><?php esc_html_e('API key', 'getsendr'); ?></label></th>
                        <td>
                            <?php if ($from_config) : ?>
                                <p><?php esc_html_e('Set in wp-config.php with GETSENDR_API_KEY.', 'getsendr'); ?></p>
                            <?php else : ?>
                                <input type="password" id="getsendr_key" class="regular-text" autocomplete="off"
                                    name="<?php echo esc_attr(self::OPTION); ?>[api_key]"
                                    placeholder="<?php echo $s['api_key'] !== '' ? esc_attr__('Saved. Enter a new key to replace it.', 'getsendr') : 'sk_live_...'; ?>">
                                <?php if ($s['api_key'] !== '') : ?>
                                    <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[clear_key]" value="1"> <?php esc_html_e('Remove the saved key', 'getsendr'); ?></label>
                                <?php endif; ?>
                                <p class="description">
                                    <?php esc_html_e('Create one in the GetSendr dashboard under API keys. A sending-only key is enough.', 'getsendr'); ?>
                                    <?php esc_html_e('To keep it out of the database, add define(\'GETSENDR_API_KEY\', \'sk_live_...\'); to wp-config.php instead.', 'getsendr'); ?>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="getsendr_from"><?php esc_html_e('From email', 'getsendr'); ?></label></th>
                        <td>
                            <input type="email" id="getsendr_from" class="regular-text" name="<?php echo esc_attr(self::OPTION); ?>[from_email]"
                                value="<?php echo esc_attr($s['from_email']); ?>" placeholder="hello@<?php echo esc_attr(preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST))); ?>">
                            <p class="description"><?php esc_html_e('An address at a domain you\'ve verified in GetSendr.', 'getsendr'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="getsendr_name"><?php esc_html_e('From name', 'getsendr'); ?></label></th>
                        <td><input type="text" id="getsendr_name" class="regular-text" name="<?php echo esc_attr(self::OPTION); ?>[from_name]"
                                value="<?php echo esc_attr($s['from_name']); ?>" placeholder="<?php echo esc_attr(get_bloginfo('name')); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Always use this address', 'getsendr'); ?></th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[force_from]" value="1" <?php checked(!empty($s['force_from'])); ?>>
                            <?php esc_html_e('Send every email from the address above, even when a plugin sets another one. Replies still go to the original sender, such as the visitor who filled in a contact form.', 'getsendr'); ?></label></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <?php if ($connected) : ?>
                <h2><?php esc_html_e('Send a test email', 'getsendr'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="getsendr_test">
                    <?php wp_nonce_field('getsendr_test'); ?>
                    <input type="email" name="to" class="regular-text" required value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>">
                    <?php submit_button(__('Send test', 'getsendr'), 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function send_test()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do that.', 'getsendr'), 403);
        }
        check_admin_referer('getsendr_test');
        $to = isset($_POST['to']) ? sanitize_email(wp_unslash($_POST['to'])) : '';
        $result = 'bad';
        if (is_email($to)) {
            $ok = wp_mail(
                $to,
                __('Test email from GetSendr', 'getsendr'),
                '<p>' . esc_html(sprintf(
                    /* translators: %s: site name */
                    __('This test was sent from %s through GetSendr. Your WordPress email is set up.', 'getsendr'),
                    get_bloginfo('name')
                )) . '</p>',
                ['Content-Type: text/html; charset=UTF-8']
            );
            $result = $ok ? 'sent' : 'failed';
        }
        wp_safe_redirect(add_query_arg('getsendr_test', $result, admin_url('options-general.php?page=getsendr')));
        exit;
    }
}

GetSendr_Plugin::init();
