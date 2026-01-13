<?php
/*
 * Plugin Name: Missed Schedule Post Publisher
 * Description: Publishes missed scheduled posts automatically.
 * Plugin URI: https://www.zumbo.net/missed-schedule-post-publisher-wordpress-plugin/
 * Version: 1.0.5
 * Author: UfukArt
 * Author URI: https://www.zumbo.net
 * Text Domain: missed-schedule-post-publisher
 * Domain Path: /languages/
 * License: GPL2
 */
namespace MissedSchedulePostPublisher;

defined('ABSPATH') || exit;

final class Missed_Schedule_Post_Publisher {

    const OPTION_EXECUTE_TIME = 'mspp_execute_time';
    const OPTION_LAST_EXECUTE = 'mspp_last_execute_time';
    const DEFAULT_INTERVAL   = 20;
    const CRON_HOOK          = 'mspp_check_posts';
    const CRON_INTERVAL_KEY = 'mspp_custom_interval';

    public function __construct() {
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);

        add_filter('cron_schedules', [$this, 'register_cron_interval']);
        add_action(self::CRON_HOOK, [$this, 'publish_missed_posts']);

        add_action('admin_menu', [$this, 'add_admin_menu']);

        // Fail-safe: cron kaçırılırsa admin girişinde tek seferlik tetikle
        add_action('admin_init', [$this, 'failsafe_cron']);
    }

    /* -------------------------------------------------------------------------
     * Activation / Deactivation
     * ---------------------------------------------------------------------- */

    public function activate() {
        update_option(self::OPTION_EXECUTE_TIME, self::DEFAULT_INTERVAL);
        update_option(self::OPTION_LAST_EXECUTE, time());

        wp_clear_scheduled_hook(self::CRON_HOOK);

        wp_schedule_event(
            time() + 60,
            self::CRON_INTERVAL_KEY,
            self::CRON_HOOK
        );
    }

    public function deactivate() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /* -------------------------------------------------------------------------
     * Cron
     * ---------------------------------------------------------------------- */

    public function register_cron_interval($schedules) {
        $interval = max(1, (int) get_option(self::OPTION_EXECUTE_TIME, self::DEFAULT_INTERVAL));

        $schedules[self::CRON_INTERVAL_KEY] = [
            'interval' => $interval * 60,
            'display'  => sprintf(
                __('Every %d Minutes (MSPP)', 'missed-schedule-post-publisher'),
                $interval
            ),
        ];

        return $schedules;
    }

    public function failsafe_cron() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + 30, self::CRON_HOOK);
        }
    }

    /* -------------------------------------------------------------------------
     * Core Logic
     * ---------------------------------------------------------------------- */

    public function publish_missed_posts() {
        global $wpdb;

        $now = current_time('mysql', true);

        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID
             FROM {$wpdb->posts}
             WHERE post_status = 'future'
             AND post_date_gmt <= %s
             AND post_type IN ('post','page')",
            $now
        ));

        if (!empty($post_ids)) {
            foreach ($post_ids as $post_id) {
                wp_update_post([
                    'ID'          => (int) $post_id,
                    'post_status'=> 'publish',
                ], true);
            }
        }

        update_option(self::OPTION_LAST_EXECUTE, time());
    }

    /* -------------------------------------------------------------------------
     * Admin UI
     * ---------------------------------------------------------------------- */

    public function add_admin_menu() {
        add_options_page(
            __('Missed Schedule Post Publisher', 'missed-schedule-post-publisher'),
            __('Missed Schedule', 'missed-schedule-post-publisher'),
            'manage_options',
            'missed-schedule-post-publisher',
            [$this, 'render_admin_page']
        );
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'missed-schedule-post-publisher'));
        }

        if (isset($_POST['action']) && $_POST['action'] === 'update') {
            $this->handle_settings_update();
        }

        $interval = (int) get_option(self::OPTION_EXECUTE_TIME, self::DEFAULT_INTERVAL);
        $last_run = (int) get_option(self::OPTION_LAST_EXECUTE, time());
        ?>
        <div class="wrap">
            <h1>Missed Schedule Post Publisher</h1>

            <p>
                <?php printf(
                    __('Runs every %d minutes. Last run (GMT): %s', 'missed-schedule-post-publisher'),
                    $interval,
                    gmdate('Y-m-d H:i:s', $last_run)
                ); ?>
            </p>

            <form method="post">
                <?php wp_nonce_field('mspp_settings_update', 'mspp_nonce'); ?>
                <input type="hidden" name="action" value="update">

                <label>
                    <?php esc_html_e('Run interval', 'missed-schedule-post-publisher'); ?>
                    <select name="mspp_execute_time">
                        <?php $this->render_interval_options($interval); ?>
                    </select>
                </label>

                <?php submit_button(__('Save Settings', 'missed-schedule-post-publisher')); ?>
            </form>
        </div>
        <?php
    }

    private function render_interval_options($selected) {
        $options = [5, 10, 15, 20, 30, 60];

        foreach ($options as $value) {
            printf(
                '<option value="%d" %s>%d %s</option>',
                $value,
                selected($value, $selected, false),
                $value,
                __('Minutes', 'missed-schedule-post-publisher')
            );
        }
    }

    private function handle_settings_update() {
        if (
            !isset($_POST['mspp_nonce']) ||
            !wp_verify_nonce($_POST['mspp_nonce'], 'mspp_settings_update')
        ) {
            return;
        }

        $interval = isset($_POST['mspp_execute_time'])
            ? absint($_POST['mspp_execute_time'])
            : self::DEFAULT_INTERVAL;

        update_option(self::OPTION_EXECUTE_TIME, max(1, $interval));

        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_schedule_event(
            time() + 60,
            self::CRON_INTERVAL_KEY,
            self::CRON_HOOK
        );
    }
}

add_action('plugins_loaded', static function () {
    new Missed_Schedule_Post_Publisher();
});