<?php
/**
 * Plugin Name: KSTNews24 AI Telegram AutoPilot (OpenRouter Edition)
 * Plugin URI:  https://kstnews24.com
 * Description: Fetches public Telegram news & media directly, rewrites articles in Bengali using OpenRouter Free Models (nvidia/nemotron-3.5-super-vl:free), resizes Telegram images to 1200x630 via PHP GD, and publishes to WordPress.
 * Version:     2.0.1
 * Author:      KSTNews24
 * Text Domain: kstnews-ai-autopilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class KSTNews_AI_AutoPilot
{
    private string $option_key = 'kstnews_ai_or_settings';
    private string $log_key = 'kstnews_ai_logs';
    private string $state_key = 'kstnews_ai_last_msg_id';

    private array $defaults = [
        'or_api_key' => '',
        'or_api_keys' => '',
        'or_model' => 'google/gemma-4-31b-it:free',
        'tg_channel' => 'basherkella',
        'post_status' => 'draft',
        'auto_cron' => 1,
        'daily_limit' => 150,
    ];

    public function __construct()
    {
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_init', [$this, 'handle_form_actions']);
        add_action('init', [$this, 'ensure_cron_scheduled']);
        add_action('init', [$this, 'handle_worker_request']);
        add_action('init', [$this, 'heartbeat_cron_check']);
        add_filter('cron_schedules', [$this, 'add_cron_interval']);
        add_action('kstnews_ai_cron_hook', [$this, 'run_cron_job']);

        // Completely disable internal self-pingbacks and pingback comments
        add_action('pre_ping', [$this, 'disable_self_pingbacks']);
        add_filter('preprocess_comment', [$this, 'block_internal_pingbacks']);

        add_action('wp_ajax_kst_run_pipeline_ajax', [$this, 'ajax_run_pipeline']);
        add_action('wp_ajax_kst_test_api_ajax', [$this, 'ajax_test_api']);
    }

    public function run_cron_job(): void
    {
        $this->run_pipeline(false);
    }

    public function handle_worker_request(): void
    {
        if (isset($_GET['kstnews_auto_worker'])) {
            // Bypass page caching plugins (LiteSpeed Cache, Cloudflare, etc.)
            nocache_headers();
            $result = $this->run_pipeline(false);
            delete_transient('kstnews_ai_cron_lock');
            wp_send_json($result);
        }
    }

    public function heartbeat_cron_check(): void
    {
        $settings = $this->get_settings();
        if (empty($settings['auto_cron'])) {
            return;
        }

        if (wp_doing_ajax() || wp_doing_cron() || isset($_GET['kstnews_auto_worker'])) {
            return;
        }

        $last_run = (int) get_option('kstnews_ai_last_cron_run', 0);
        // If 10 minutes (600s) have passed since last automated run
        if ((time() - $last_run) >= 600) {
            if (!get_transient('kstnews_ai_cron_lock')) {
                set_transient('kstnews_ai_cron_lock', 1, 180);

                // Spawn async non-blocking execution to worker endpoint
                $url = add_query_arg('kstnews_auto_worker', '1', home_url('/'));
                wp_remote_get($url, [
                    'timeout' => 2,
                    'blocking' => false,
                ]);
            }
        }
    }

    public function get_24h_post_count(): int
    {
        $history = get_option('kstnews_ai_24h_history', []);
        if (!is_array($history)) {
            $history = [];
        }
        $cutoff = time() - 86400; // 24 hours ago
        $active = array_values(array_filter($history, fn($t) => is_numeric($t) && (int) $t > $cutoff));
        if (count($active) !== count($history)) {
            update_option('kstnews_ai_24h_history', $active);
        }
        return count($active);
    }

    private function record_published_post_timestamp(): void
    {
        $history = get_option('kstnews_ai_24h_history', []);
        if (!is_array($history)) {
            $history = [];
        }
        $history[] = time();
        $cutoff = time() - 86400;
        $history = array_values(array_filter($history, fn($t) => is_numeric($t) && (int) $t > $cutoff));
        update_option('kstnews_ai_24h_history', $history);
    }

    public function get_free_models_list(): array
    {
        return [
            'nvidia/nemotron-3.5-lightning:free' => 'NVIDIA: Nemotron 3.5 Lightning (Free - Fast & High Limit)',
            'google/gemma-4-31b-it:free' => 'Google: Gemma 4 31B (Free - Multilingual)',
            'google/gemma-4-26b-a4b-it:free' => 'Google: Gemma 4 26B A4B (Free - High Quality)',
            'nvidia/nemotron-3-ultra-550b-a55b:free' => 'NVIDIA: Nemotron 3 Ultra 550B (Free - Powerful)',
            'openrouter/free' => 'OpenRouter: Free Auto-Router (Free)',
            'nvidia/nemotron-3.5-super-vl:free' => 'NVIDIA: Nemotron 3.5 Super VL (Free)',
            'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free' => 'NVIDIA: Nemotron 3 Nano Omni (Free)',
            'thinkingmachines/inkling-2-small:free' => 'Thinking Machines: Inkling 2 Small (Free)',
            'dots-studio/dots-3-note-preview:free' => 'Dots Studio: Dots3-Note Preview (Free - Experimental)',
            'liquid/lfm-2.5-2.6b:free' => 'LiquidAI: LFM 2.5-2.6B (Free - Experimental)',
            'liquid/lfm-3-1.7b:free' => 'LiquidAI: LFM 3-1.7B (Free - Experimental)',
        ];
    }

    public function disable_self_pingbacks(&$links): void
    {
        $home = home_url();
        foreach ($links as $l => $link) {
            if (strpos($link, $home) === 0) {
                unset($links[$l]);
            }
        }
    }

    public function block_internal_pingbacks(array $commentdata): array
    {
        if (!empty($commentdata['comment_type']) && in_array($commentdata['comment_type'], ['pingback', 'trackback'], true)) {
            $home = home_url();
            $author_url = $commentdata['comment_author_url'] ?? '';
            if (!empty($author_url) && strpos($author_url, $home) === 0) {
                $commentdata['comment_approved'] = 'trash';
            }
        }
        return $commentdata;
    }

    private function is_post_already_published(int $msg_id): bool
    {
        if ($msg_id <= 0) {
            return false;
        }

        $existing = get_posts([
            'post_type' => 'post',
            'post_status' => ['publish', 'draft', 'pending'],
            'meta_key' => '_kst_telegram_msg_id',
            'meta_value' => (string) $msg_id,
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
        ]);
        if (!empty($existing)) {
            return true;
        }

        $logs = get_option($this->log_key, []);
        if (is_array($logs)) {
            foreach ($logs as $log) {
                if (!empty($log['msg_id']) && (int) $log['msg_id'] === $msg_id && !empty($log['status']) && strpos($log['status'], 'Published') !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    public function ensure_cron_scheduled(): void
    {
        $settings = $this->get_settings();
        if (!empty($settings['auto_cron'])) {
            if (!wp_next_scheduled('kstnews_ai_cron_hook')) {
                wp_schedule_event(time() + 60, 'every_ten_minutes', 'kstnews_ai_cron_hook');
            }
        } else {
            if (wp_next_scheduled('kstnews_ai_cron_hook')) {
                wp_clear_scheduled_hook('kstnews_ai_cron_hook');
            }
        }
    }

    public static function on_activate(): void
    {
        if (!wp_next_scheduled('kstnews_ai_cron_hook')) {
            wp_schedule_event(time() + 60, 'every_ten_minutes', 'kstnews_ai_cron_hook');
        }
    }

    public static function on_deactivate(): void
    {
        wp_clear_scheduled_hook('kstnews_ai_cron_hook');
    }

    private function get_settings(): array
    {
        $saved = get_option($this->option_key, []);
        return wp_parse_args($saved, $this->defaults);
    }

    public function get_api_keys_list(): array
    {
        $settings = $this->get_settings();
        $keys = [];
        if (!empty($settings['or_api_keys'])) {
            $raw = is_array($settings['or_api_keys']) ? implode("\n", $settings['or_api_keys']) : (string) $settings['or_api_keys'];
            $lines = preg_split('/[\r\n,]+/', $raw);
            foreach ($lines as $line) {
                $k = trim($line);
                if ($k !== '') {
                    $keys[] = $k;
                }
            }
        }
        if (empty($keys) && !empty($settings['or_api_key'])) {
            $keys[] = trim($settings['or_api_key']);
        }
        return array_values(array_unique($keys));
    }

    public function get_standard_author_id(): int
    {
        $login = 'web-desk-protinidhi';
        $user = get_user_by('login', $login);
        if ($user && !empty($user->ID)) {
            return (int) $user->ID;
        }

        $name = 'ওয়েব ডেস্ক - প্রতিনিধি';

        // Check if existing user has this display name or nickname
        $users = get_users(['number' => 50]);
        foreach ($users as $u) {
            if (trim($u->display_name) === $name || trim($u->nickname) === $name) {
                return (int) $u->ID;
            }
        }

        // Safely create dedicated author user
        $userdata = [
            'user_login' => $login,
            'user_pass' => wp_generate_password(24, true, true),
            'display_name' => $name,
            'nickname' => $name,
            'first_name' => 'ওয়েব ডেস্ক',
            'last_name' => 'প্রতিনিধি',
            'role' => 'author',
        ];
        $uid = wp_insert_user($userdata);
        if (!is_wp_error($uid) && is_numeric($uid) && (int) $uid > 0) {
            return (int) $uid;
        }

        return get_current_user_id() ?: 1;
    }

    public function add_cron_interval(array $schedules): array
    {
        $schedules['every_ten_minutes'] = [
            'interval' => 600,
            'display' => __('Every 10 Minutes', 'kstnews-ai-autopilot'),
        ];
        return $schedules;
    }

    public function register_admin_menu(): void
    {
        add_menu_page(
            'KSTNews AI Bot',
            'KSTNews AI Bot',
            'manage_options',
            'kstnews-ai-bot',
            [$this, 'render_admin_ui'],
            'dashicons-megaphone',
            25
        );
    }

    public function handle_form_actions(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['kst_save_settings']) && check_admin_referer('kst_ai_nonce')) {
            $submitted_keys = [];
            if (isset($_POST['or_api_keys']) && is_array($_POST['or_api_keys'])) {
                foreach ($_POST['or_api_keys'] as $raw_k) {
                    $clean_k = sanitize_text_field(trim($raw_k));
                    if ($clean_k !== '') {
                        $submitted_keys[] = $clean_k;
                    }
                }
            } elseif (!empty($_POST['or_api_keys'])) {
                $lines = preg_split('/[\r\n,]+/', sanitize_textarea_field($_POST['or_api_keys']));
                foreach ($lines as $line) {
                    $clean_k = sanitize_text_field(trim($line));
                    if ($clean_k !== '') {
                        $submitted_keys[] = $clean_k;
                    }
                }
            } elseif (!empty($_POST['or_api_key'])) {
                $submitted_keys[] = sanitize_text_field(trim($_POST['or_api_key']));
            }

            $submitted_keys = array_values(array_unique($submitted_keys));
            $primary_key = $submitted_keys[0] ?? '';

            $settings = [
                'or_api_key' => $primary_key,
                'or_api_keys' => implode("\n", $submitted_keys),
                'or_model' => sanitize_text_field($_POST['or_model'] ?? 'google/gemma-4-31b-it:free'),
                'tg_channel' => sanitize_text_field($_POST['tg_channel'] ?? 'basherkella'),
                'post_status' => sanitize_text_field($_POST['post_status'] ?? 'draft'),
                'auto_cron' => isset($_POST['auto_cron']) ? 1 : 0,
                'daily_limit' => max(1, absint($_POST['daily_limit'] ?? 150)),
            ];
            update_option($this->option_key, $settings);

            wp_clear_scheduled_hook('kstnews_ai_cron_hook');
            if (!empty($settings['auto_cron'])) {
                wp_schedule_event(time(), 'every_ten_minutes', 'kstnews_ai_cron_hook');
            }
            add_settings_error('kst_msg', 'saved', 'OpenRouter settings saved successfully!', 'updated');
        }

        if (isset($_POST['kst_reset_state']) && check_admin_referer('kst_ai_nonce')) {
            delete_option($this->state_key);
            update_option($this->log_key, []);
            add_settings_error('kst_msg', 'reset', 'State and activity logs reset successfully.', 'updated');
        }
    }

    public function ajax_test_api(): void
    {
        check_ajax_referer('kst_ai_ajax_nonce', 'security');
        if (!current_user_can('manage_options')) {
            if (ob_get_length())
                ob_clean();
            wp_send_json_error(['message' => 'Unauthorized access.']);
        }

        $submitted_keys = [];
        if (isset($_POST['or_api_keys']) && is_array($_POST['or_api_keys'])) {
            foreach ($_POST['or_api_keys'] as $raw_k) {
                $clean_k = sanitize_text_field(trim($raw_k));
                if ($clean_k !== '') {
                    $submitted_keys[] = $clean_k;
                }
            }
        } elseif (!empty($_POST['or_api_key'])) {
            $submitted_keys[] = sanitize_text_field(trim($_POST['or_api_key']));
        }

        if (empty($submitted_keys)) {
            $submitted_keys = $this->get_api_keys_list();
        }

        if (empty($submitted_keys)) {
            if (ob_get_length())
                ob_clean();
            wp_send_json_error(['message' => 'Please enter at least one OpenRouter API Key first.']);
        }

        $settings = $this->get_settings();
        $model = trim($_POST['or_model'] ?? $settings['or_model']);
        $results = [];
        $all_failed = true;

        foreach ($submitted_keys as $idx => $k) {
            $masked = (strlen($k) > 14) ? substr($k, 0, 9) . '...' . substr($k, -4) : 'Key #' . ($idx + 1);
            $start = microtime(true);
            $res = $this->call_openrouter_raw($k, $model, 'Reply with the single word: OK', 300, 25, false);
            $duration = round(microtime(true) - $start, 2);

            if (isset($res['error'])) {
                $results[] = '<strong>' . esc_html($masked) . '</strong>: <span style="color:#b91c1c;">&#10008; FAILED</span> (' . esc_html($res['error']) . ')';
            } else {
                $all_failed = false;
                $used_model = $res['model'] ?? $model;
                $results[] = '<strong>' . esc_html($masked) . '</strong>: <span style="color:#15803d;">&#10004; OK</span> (' . esc_html($used_model) . ' in ' . $duration . 's)';
            }
        }

        if (ob_get_length()) {
            ob_clean();
        }

        $html_msg = implode('<br/>', $results);
        if ($all_failed) {
            wp_send_json_error(['message' => $html_msg]);
        } else {
            wp_send_json_success(['message' => $html_msg]);
        }
    }

    public function ajax_run_pipeline(): void
    {
        check_ajax_referer('kst_ai_ajax_nonce', 'security');
        if (!current_user_can('manage_options')) {
            if (ob_get_length())
                ob_clean();
            wp_send_json_error(['message' => 'Unauthorized access.']);
        }

        $override_model = !empty($_POST['or_model']) ? sanitize_text_field($_POST['or_model']) : null;
        $result = $this->run_pipeline(true, $override_model);

        if (ob_get_length()) {
            ob_clean();
        }

        wp_send_json_success($result);
    }

    private function add_log(int $msg_id, string $status, string $details): void
    {
        $logs = get_option($this->log_key, []);
        array_unshift($logs, [
            'time' => current_time('Y-m-d H:i:s'),
            'msg_id' => $msg_id,
            'status' => $status,
            'details' => $details,
        ]);
        update_option($this->log_key, array_slice($logs, 0, 30));
    }

    public function run_pipeline(bool $is_manual = false, ?string $override_model = null): array
    {
        // Prevent concurrent overlapping runs
        if (!$is_manual) {
            if (get_transient('kstnews_ai_pipeline_lock')) {
                return ['status' => 'locked', 'message' => 'Pipeline is already running in another process.'];
            }
            set_transient('kstnews_ai_pipeline_lock', 1, 180);
        }

        update_option('kstnews_ai_last_cron_run', time());

        $settings = $this->get_settings();
        $api_keys = $this->get_api_keys_list();
        $model = (!empty($override_model) && $override_model !== 'custom')
            ? trim($override_model)
            : trim($settings['or_model']);
        $channel = trim($settings['tg_channel'], '@/ ');
        $status = $settings['post_status'];

        // Enforce daily post limit (default: 150 posts in rolling 24-hour window)
        $daily_limit = (int) ($settings['daily_limit'] ?? 150);
        $count_24h = $this->get_24h_post_count();
        if ($count_24h >= $daily_limit) {
            if (!$is_manual) {
                delete_transient('kstnews_ai_pipeline_lock');
            }
            $limit_msg = "Daily post limit of {$daily_limit} posts reached ({$count_24h} published in last 24h). Autopilot paused.";
            return [
                'status' => 'limit_reached',
                'message' => $limit_msg,
            ];
        }

        if (empty($api_keys)) {
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return ['status' => 'error', 'message' => 'No OpenRouter API Keys configured. Please add an API key in settings.'];
        }

        $url = "https://t.me/s/" . urlencode($channel);
        $response = wp_remote_get($url, [
            'timeout' => 20,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        ]);

        if (is_wp_error($response)) {
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return ['status' => 'error', 'message' => 'Telegram connection error: ' . $response->get_error_message()];
        }

        $html = wp_remote_retrieve_body($response);
        $posts = $this->parse_telegram_html($html);

        if (empty($posts)) {
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return ['status' => 'error', 'message' => 'No public posts found on t.me/s/' . esc_html($channel)];
        }

        // Sort posts ascending by ID (oldest to newest) to process chronologically
        usort($posts, fn($a, $b) => $a['id'] <=> $b['id']);

        $last_id = (int) get_option($this->state_key, 0);

        // Find unposted candidate posts (ID > last_id AND not already published in WordPress)
        $candidates = [];
        foreach ($posts as $p) {
            if ($p['id'] > $last_id && !$this->is_post_already_published($p['id'])) {
                $candidates[] = $p;
            }
        }

        // If no newer post found, check if any post in the fetched batch hasn't been published yet
        if (empty($candidates)) {
            foreach ($posts as $p) {
                if (!$this->is_post_already_published($p['id'])) {
                    $candidates[] = $p;
                }
            }
        }

        // If all fetched posts are already published, channel is 100% up to date
        if (empty($candidates)) {
            $latest_channel_id = end($posts)['id'] ?? $last_id;
            update_option($this->state_key, max($last_id, $latest_channel_id));
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return [
                'status' => 'info',
                'message' => "All recent Telegram posts on @{$channel} have already been published in WordPress! Waiting for new channel updates (Latest: #{$latest_channel_id}).",
            ];
        }

        // Filter candidates: advance past text-only or spam posts and select the first post carrying media
        $tg_post = null;
        foreach ($candidates as $cand) {
            $cand_id = $cand['id'];

            // 1. Text length gate
            if (mb_strlen($cand['text']) < 15) {
                $this->add_log($cand_id, 'Skipped', 'Text too short for news article.');
                update_option($this->state_key, max($last_id, $cand_id));
                $last_id = max($last_id, $cand_id);
                continue;
            }

            // 2. Spam / Promo filter
            if ($this->is_spam_or_ad($cand['text'])) {
                $this->add_log($cand_id, 'Blocked Ad', 'Matched promo/spam keyword filter.');
                update_option($this->state_key, max($last_id, $cand_id));
                $last_id = max($last_id, $cand_id);
                continue;
            }

            // 3. Media-Only Gate: Must have Telegram images or video
            if (empty($cand['images']) && empty($cand['video'])) {
                $this->add_log($cand_id, 'Skipped (No Media)', 'Text-only post ignored. Requires image or video attachment.');
                update_option($this->state_key, max($last_id, $cand_id));
                $last_id = max($last_id, $cand_id);
                continue;
            }

            // Candidate passed all pre-AI gates!
            $tg_post = $cand;
            break;
        }

        if (!$tg_post) {
            $latest_channel_id = end($posts)['id'] ?? $last_id;
            update_option($this->state_key, max($last_id, $latest_channel_id));
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return [
                'status' => 'info',
                'message' => "All recent posts on @{$channel} checked. No unposted items with media (photo/video) found. Waiting for new channel updates.",
            ];
        }

        $msg_id = $tg_post['id'];
        $published_posts = [];

        $news = $this->polish_with_openrouter($tg_post['text'], $api_keys, $model, $is_manual);
        if (!$news || isset($news['error'])) {
            $err = $news['error'] ?? 'Invalid AI response';
            $this->add_log($msg_id, 'AI Error', $err);
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return ['status' => 'error', 'message' => "AI Error on #{$msg_id}: " . $err];
        }

        if (empty($news['isGenuineNews']) || empty($news['isAdSenseSafe'])) {
            $reason = $news['skipReason'] ?? 'Non-news or AdSense policy violation';
            $this->add_log($msg_id, 'Rejected by AI', $reason);
            update_option($this->state_key, max($last_id, $msg_id));
            if (!$is_manual)
                delete_transient('kstnews_ai_pipeline_lock');
            return ['status' => 'rejected', 'message' => "Post #{$msg_id} rejected by AI: " . $reason];
        }

        $uploaded_images = [];
        foreach ($tg_post['images'] as $idx => $img_url) {
            $is_featured = ($idx === 0);
            $att_id = $this->download_and_resize_image($img_url, $news['title'], $is_featured);
            if ($att_id) {
                $uploaded_images[] = [
                    'id' => $att_id,
                    'url' => wp_get_attachment_url($att_id),
                ];
            }
        }

        $featured_id = !empty($uploaded_images) ? $uploaded_images[0]['id'] : 0;

        $cat_ids = [];
        foreach (($news['categories'] ?? ['জাতীয়']) as $cat_name) {
            $term = term_exists($cat_name, 'category');
            if (!$term) {
                $term = wp_insert_term($cat_name, 'category');
            }
            if (!is_wp_error($term)) {
                $cat_ids[] = (int) $term['term_id'];
            }
        }

        // Standardized Author Byline
        $author_name = 'ওয়েব ডেস্ক - প্রতিনিধি';
        $author_id = $this->get_standard_author_id();
        $byline_html = '<p class="kst-byline" style="color:#64748b; font-size:13px; margin:4px 0 16px 0; border-bottom:1px solid #e2e8f0; padding-bottom:8px;"><strong>প্রতিবেদক:</strong> ' . esc_html($author_name) . ' | <strong>প্রকাশিত:</strong> ' . esc_html(current_time('d F, Y, h:i A')) . '</p>';

        $content = '<p><strong>ক্যাটাগরি:</strong> ' . esc_html(implode(' / ', $news['categories'] ?? ['জাতীয়'])) . '</p>';
        $content .= $byline_html;
        $content .= '<h3><strong>বিস্তারিত সংবাদ:</strong></h3>';
        $content .= $news['articleHtml'];

        if (!empty($tg_post['video'])) {
            $content .= '<figure class="wp-block-video"><video controls src="' . esc_url($tg_post['video']) . '" style="max-width:100%;height:auto;"></video></figure>';
        }

        if (count($uploaded_images) > 1) {
            for ($i = 1; $i < count($uploaded_images); $i++) {
                $content .= '<figure class="wp-block-image size-large"><img src="' . esc_url($uploaded_images[$i]['url']) . '" alt="' . esc_attr($news['title']) . '"/></figure>';
            }
        }

        $related_html = !empty($cat_ids) ? $this->get_related_posts_html($cat_ids[0]) : '';
        if ($related_html) {
            $content .= $related_html;
        }

        // Clean, validate, and ensure 5-8 rich SEO tags
        $raw_tags = is_array($news['tags'] ?? null) ? $news['tags'] : [];
        $cleaned_tags = [];
        foreach ($raw_tags as $t) {
            $t = trim(strip_tags((string) $t));
            $t = ltrim($t, '#');
            if ($t !== '' && mb_strlen($t) >= 2 && mb_strlen($t) <= 60) {
                $cleaned_tags[] = $t;
            }
        }

        // Fallback: if AI provided fewer than 3 tags, augment with categories
        if (count($cleaned_tags) < 3 && !empty($news['categories'])) {
            foreach ((array) $news['categories'] as $cat) {
                $cleaned_tags[] = trim($cat);
            }
        }

        if (!in_array('kstnews24', $cleaned_tags, true)) {
            $cleaned_tags[] = 'kstnews24';
        }
        $tags = array_values(array_unique($cleaned_tags));

        $content .= '<hr/><p><strong>ট্যাগসমূহ:</strong><br/>' . esc_html(implode(', ', $tags)) . '</p>';

        $post_id = wp_insert_post([
            'post_title' => wp_strip_all_tags($news['title']),
            'post_name' => sanitize_title($news['englishSlug'] ?? $news['title']),
            'post_excerpt' => sanitize_text_field($news['metaDescription'] ?? ''),
            'post_content' => $content,
            'post_status' => $status,
            'post_author' => $author_id,
            'post_category' => $cat_ids,
            'tags_input' => $tags,
            'ping_status' => 'closed',
            'comment_status' => 'closed',
        ]);

        if ($post_id && !is_wp_error($post_id)) {
            // Explicitly assign tags using wp_set_post_tags to bypass unauthenticated cron context permissions
            wp_set_post_tags($post_id, $tags, false);

            if ($featured_id) {
                set_post_thumbnail($post_id, $featured_id);
            }

            update_post_meta($post_id, '_kst_telegram_msg_id', $msg_id);
            update_option($this->state_key, max($last_id, $msg_id));
            $this->record_published_post_timestamp();

            $used_model = $news['used_model'] ?? $model;
            $model_note = ($used_model !== $model) ? " (fallback: " . esc_html($used_model) . ")" : "";
            $key_note = (!empty($news['used_key_index']) && $news['used_key_index'] > 1) ? " [Key #" . $news['used_key_index'] . "]" : "";

            $permalink = get_permalink($post_id);
            $this->add_log($msg_id, 'Published' . $model_note . $key_note, '<a href="' . esc_url($permalink) . '" target="_blank">' . esc_html($news['title']) . '</a>');
            $published_posts[] = [
                'id' => $post_id,
                'title' => $news['title'],
                'link' => $permalink,
                'msg' => $msg_id,
                'model' => $used_model,
            ];
        }

        if (!$is_manual) {
            delete_transient('kstnews_ai_pipeline_lock');
        }

        $used_model = $news['used_model'] ?? $model;
        $key_msg = (!empty($news['used_key_index']) && $news['used_key_index'] > 1) ? " (Used API Key #{$news['used_key_index']})" : "";
        $success_msg = 'Article generated and saved successfully via OpenRouter!' . (($used_model !== $model) ? " (Used fallback model: {$used_model})" : "") . $key_msg;

        return [
            'status' => 'success',
            'message' => $success_msg,
            'published' => $published_posts,
            'last_id' => max($last_id, $msg_id ?? $last_id),
        ];
    }

    private function detect_foreign_scripts(string $text): ?string
    {
        // 1. Devanagari (Hindi, Sanskrit, Marathi) - excluding Bengali/Devanagari shared Danda U+0964 & U+0965
        if (preg_match('/[\x{0900}-\x{0963}\x{0966}-\x{097F}]/u', $text, $m)) {
            return "Devanagari/Hindi script detected ('{$m[0]}'). Pure Bengali required.";
        }
        // 2. CJK & Japanese Kana (Kanji, Hanzi, Hiragana, Katakana)
        if (preg_match('/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{31F0}-\x{31FF}\x{FF00}-\x{FFEF}]/u', $text, $m)) {
            return "Japanese/Chinese script detected ('{$m[0]}'). Pure Bengali required.";
        }
        // 3. Cyrillic (Russian, Ukrainian, etc.)
        if (preg_match('/[\x{0400}-\x{04FF}\x{0500}-\x{052F}]/u', $text, $m)) {
            return "Cyrillic/Russian script detected ('{$m[0]}'). Pure Bengali required.";
        }
        // 4. Arabic / Persian / Urdu
        if (preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}]/u', $text, $m)) {
            return "Arabic/Urdu script detected ('{$m[0]}'). Pure Bengali required.";
        }
        // 5. Other non-Bengali Asian/Indic scripts (Thai, Hangul, Greek, Tamil, Telugu, Gujarati, Gurmukhi, Kannada, Malayalam, Odia, Burmese)
        if (preg_match('/[\x{0E00}-\x{0E7F}\x{AC00}-\x{D7AF}\x{1100}-\x{11FF}\x{0370}-\x{03FF}\x{0A00}-\x{0D7F}\x{1000}-\x{109F}]/u', $text, $m)) {
            return "Unsupported foreign script detected ('{$m[0]}'). Pure Bengali required.";
        }
        return null;
    }

    private function detect_unauthorized_latin_words(string $text, int $max_allowed = 0): ?string
    {
        $clean = wp_strip_all_tags(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
        $clean = preg_replace('/https?:\/\/\S+/i', '', $clean);

        // Allowed brand names and common institutional Bangladeshi news abbreviations
        $allowed_terms = [
            'kstnews24',
            'kstnews',
            'dohs',
            'igp',
            'db',
            'sb',
            'rab',
            'bnp',
            'al',
            'buet',
            'du',
            'ru',
            'acc',
            'bgb',
            'un',
            'usa',
            'uk',
            'eu',
            'fifa',
            'icc',
            'covid',
            'id',
            'nid',
            'ssc',
            'hsc',
            'gdp',
            'nato',
        ];
        $clean = preg_replace('/\b(' . implode('|', $allowed_terms) . ')\b/i', '', $clean);

        preg_match_all('/\b[a-zA-Z]{2,}\b/', $clean, $matches);
        $words = $matches[0] ?? [];
        if (count($words) > $max_allowed) {
            $sample = implode(', ', array_slice($words, 0, 4));
            return "Unauthorized English/Latin words found ({$sample}). Pure Bangla required.";
        }
        return null;
    }

    private function detect_repetition_loops(string $text): ?string
    {
        $clean = wp_strip_all_tags(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
        $clean = preg_replace('/https?:\/\/\S+/i', '', $clean);

        // Split into tokens/words
        $raw_words = preg_split('/[\s,\.\!\?\"\'\<\>\:\;\(\)\[\]\{\}‘’।—–-]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($raw_words)) {
            return null;
        }

        // Check 1: Consecutive identical word loops (>= 4 times)
        $repeat_count = 1;
        $prev_word = '';
        foreach ($raw_words as $w) {
            if ($w === $prev_word && mb_strlen($w) >= 1) {
                $repeat_count++;
                if ($repeat_count >= 4) {
                    return "Repetition loop detected: word '{$w}' repeated {$repeat_count} times consecutively.";
                }
            } else {
                $prev_word = $w;
                $repeat_count = 1;
            }
        }

        // Check 2: Consecutive repeating n-grams (phrases of length 2, 3, or 4)
        $n = count($raw_words);
        for ($k = 2; $k <= 4; $k++) {
            for ($i = 0; $i <= $n - ($k * 3); $i++) {
                $p1 = array_slice($raw_words, $i, $k);
                $p2 = array_slice($raw_words, $i + $k, $k);
                $p3 = array_slice($raw_words, $i + (2 * $k), $k);
                if ($p1 === $p2 && $p2 === $p3) {
                    $phrase_str = implode(' ', $p1);
                    return "Repetition loop detected: phrase '{$phrase_str}' repeated consecutively.";
                }
            }
        }

        // Check 3: Lexical diversity (entropy) on articles >= 40 words
        $total_words = count($raw_words);
        if ($total_words >= 40) {
            $unique_words = count(array_unique($raw_words));
            $diversity_ratio = $unique_words / $total_words;
            if ($diversity_ratio < 0.35) {
                return "Repetition degeneration detected: vocabulary diversity ratio is " . round($diversity_ratio, 2) . " (minimum 0.35 required).";
            }
        }

        return null;
    }

    private function clean_and_complete_html(string $html): string
    {
        $trimmed = trim($html);
        if ($trimmed === '') {
            return $trimmed;
        }

        // 1. If HTML does not end with closing tag, or was cut off mid-tag
        if (substr($trimmed, -4) !== '</p>' && substr($trimmed, -5) !== '</h2>' && substr($trimmed, -5) !== '</h3>') {
            $last_open_p = strrpos($trimmed, '<p');
            $last_close_p = strrpos($trimmed, '</p>');
            if ($last_open_p !== false && ($last_close_p === false || $last_open_p > $last_close_p)) {
                $p_content = substr($trimmed, $last_open_p);
                $last_dari = mb_strrpos($p_content, '।');
                $last_q = mb_strrpos($p_content, '?');
                $last_ex = mb_strrpos($p_content, '!');
                $last_punct = max($last_dari !== false ? $last_dari : -1, $last_q !== false ? $last_q : -1, $last_ex !== false ? $last_ex : -1);

                if ($last_punct !== -1) {
                    $clean_p = mb_substr($p_content, 0, $last_punct + 1) . '</p>';
                    $trimmed = substr($trimmed, 0, $last_open_p) . $clean_p;
                } else {
                    $trimmed = rtrim(substr($trimmed, 0, $last_open_p));
                }
            }
        } else {
            // 2. Check if the last paragraph ended abruptly without punctuation
            if (preg_match('/<p>(.*?)<\/p>\s*$/us', $trimmed, $m)) {
                $last_p_inner = $m[1];
                $stripped_inner = trim(wp_strip_all_tags($last_p_inner));
                $last_char = mb_substr($stripped_inner, -1);
                if (!in_array($last_char, ['।', '?', '!', '’', '”', '"', '\''], true)) {
                    $last_dari = mb_strrpos($last_p_inner, '।');
                    $last_q = mb_strrpos($last_p_inner, '?');
                    $last_ex = mb_strrpos($last_p_inner, '!');
                    $last_punct = max($last_dari !== false ? $last_dari : -1, $last_q !== false ? $last_q : -1, $last_ex !== false ? $last_ex : -1);
                    if ($last_punct !== -1) {
                        $clean_inner = mb_substr($last_p_inner, 0, $last_punct + 1);
                        $trimmed = preg_replace('/<p>(.*?)<\/p>\s*$/us', '<p>' . $clean_inner . '</p>', $trimmed);
                    }
                }
            }
        }

        return $trimmed;
    }

    private function has_excessive_latin_text(string $text, int $max_allowed_latin = 4): bool
    {
        return ($this->detect_unauthorized_latin_words($text, $max_allowed_latin) !== null);
    }

    private function validate_news_quality(array &$news): ?string
    {
        $raw_title = (string) ($news['title'] ?? '');
        $title = trim(wp_strip_all_tags(html_entity_decode($raw_title, ENT_QUOTES, 'UTF-8')));

        // 1. Title presence & length
        if ($title === '') {
            return 'Title is blank or empty.';
        }
        if (mb_strlen($title) < 12) {
            return 'Title too short (' . mb_strlen($title) . ' characters, minimum 12 required).';
        }

        // 2. Title must not contain ellipses
        if (strpos($title, '...') !== false || strpos($title, '…') !== false) {
            return 'Title contains incomplete ellipses (...).';
        }

        // 3. Template and placeholder blacklist for title
        $title_blacklist = [
            'specific bengali headline',
            'bengali headline',
            'headline based on post',
            'headline here',
            'আকর্ষণীয় বাংলা শিরোনাম',
            'ঘটনার মূল বিষয়ের ওপর',
            'ঘটনার মূল বিষয়',
            'বাংলা শিরোনাম',
            'ঢাকা: ...',
            'ঢাকা:...',
            'placeholder',
            'untitled',
            '[title]',
            'title:',
        ];
        $lower_title = mb_strtolower($title);
        foreach ($title_blacklist as $bl) {
            if (mb_strpos($lower_title, mb_strtolower($bl)) !== false) {
                return "Title matched template/placeholder phrase: '{$bl}'.";
            }
        }

        // 4. Title must contain Bengali characters
        if (!preg_match('/[\x{0980}-\x{09FF}]/u', $title)) {
            return 'Title does not contain any Bengali characters.';
        }

        // 5. Title foreign script check (Devanagari, CJK, Cyrillic, Arabic)
        $title_foreign = $this->detect_foreign_scripts($title);
        if ($title_foreign) {
            return "Title quality failed: {$title_foreign}";
        }

        // 6. Title must not contain unauthorized Latin words (Pure Bangla required)
        $title_latin = $this->detect_unauthorized_latin_words($title, 0);
        if ($title_latin) {
            return "Title quality failed: {$title_latin}";
        }

        // 7. Body validation & Auto-healing of trailing incomplete sentences
        $raw_body = (string) ($news['articleHtml'] ?? '');
        $healed_body = $this->clean_and_complete_html($raw_body);
        $news['articleHtml'] = $healed_body;

        $clean_body = trim(wp_strip_all_tags(html_entity_decode($healed_body, ENT_QUOTES, 'UTF-8')));
        $clean_body = preg_replace('/https?:\/\/\S+/i', '', $clean_body);

        // Check for placeholder patterns in body
        $body_blacklist = [
            '[full bengali',
            '[subheading',
            '[paragraph',
            'full bengali news content',
            'news content...]',
            '[বিস্তারিত সংবাদ',
            'lorem ipsum',
        ];
        $lower_body = mb_strtolower($clean_body);
        foreach ($body_blacklist as $bbl) {
            if (mb_strpos($lower_body, mb_strtolower($bbl)) !== false) {
                return "Article body matched template/placeholder phrase: '{$bbl}'.";
            }
        }

        // 8. Body foreign script check (Devanagari, CJK, Cyrillic, Arabic, etc.)
        $body_foreign = $this->detect_foreign_scripts($clean_body);
        if ($body_foreign) {
            return "Article body quality failed: {$body_foreign}";
        }

        // 9. Body repetition / token degeneration loops check
        $body_loop = $this->detect_repetition_loops($clean_body);
        if ($body_loop) {
            return "Article body quality failed: {$body_loop}";
        }

        // 10. Check for unauthorized English/Latin words in body (Allow at most 1 isolated term)
        $body_latin = $this->detect_unauthorized_latin_words($clean_body, 1);
        if ($body_latin) {
            return "Article body quality failed: {$body_latin}";
        }

        // 11. Count real Bengali characters in body
        preg_match_all('/[\x{0980}-\x{09FF}]/u', $clean_body, $bengali_body_chars);
        $bengali_char_count = count($bengali_body_chars[0] ?? []);
        if ($bengali_char_count < 120) {
            return "Article body contains insufficient Bengali text ({$bengali_char_count} chars, minimum 120 required).";
        }

        return null;
    }

    private function call_openrouter_raw($api_key, string $model, string $prompt, int $max_tokens = 2200, int $timeout = 45, bool $allow_fallback = true, bool $validate_as_news = false, bool $is_manual = false): array
    {
        $keys = [];
        if (is_array($api_key)) {
            $keys = array_values(array_filter(array_map('trim', $api_key)));
        } elseif (!empty($api_key)) {
            $keys = [trim($api_key)];
        }
        if (empty($keys)) {
            $keys = $this->get_api_keys_list();
        }

        if (empty($keys)) {
            return ['error' => 'No OpenRouter API key configured.'];
        }

        $clean_model = trim($model) ?: 'nvidia/nemotron-3.5-lightning:free';
        $endpoint = 'https://openrouter.ai/api/v1/chat/completions';

        if ($allow_fallback) {
            $free_pool = array_keys($this->get_free_models_list());
            $free_pool = array_filter($free_pool, fn($m) => $m !== 'custom');
            $candidate_models = array_values(array_filter(array_unique(array_merge(
                [$clean_model],
                $free_pool
            ))));
        } else {
            $candidate_models = [$clean_model];
        }

        $last_error = 'All candidate models and API keys were exhausted without a valid response.';
        $key_count = count($keys);
        $any_key_attempted = false;

        // Key-rotation loop: iterate through available API keys on rate limit/quota errors
        foreach ($keys as $k_idx => $current_key) {
            if (!$is_manual && $key_count > 1 && get_transient('kst_key_rl_' . md5($current_key))) {
                continue;
            }

            $any_key_attempted = true;
            $key_failed_account_level = false;

            foreach ($candidate_models as $try_model) {
                if (!$is_manual && $try_model !== $clean_model && get_transient('kst_rl_' . md5($try_model))) {
                    continue;
                }

                $payload = [
                    'model' => $try_model,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'You are a professional Bengali news editor API that outputs only valid raw JSON objects without markdown formatting or explanations. You write in 100% pure standard Bengali (প্রমিত বাংলা). You must never output any foreign script (Devanagari, Hindi, Japanese, Chinese, Cyrillic) or untranslated English words. You must never repeat words or phrases in loops.',
                        ],
                        [
                            'role' => 'user',
                            'content' => $prompt,
                        ],
                    ],
                    'temperature' => 0.2,
                    'max_tokens' => $max_tokens,
                    'frequency_penalty' => 0.3,
                    'presence_penalty' => 0.2,
                ];

                if (strpos($try_model, 'reasoning') !== false || strpos($try_model, 'r1') !== false) {
                    $payload['reasoning'] = [
                        'max_tokens' => 350,
                    ];
                }

                $json_payload = wp_json_encode($payload);

                $response = wp_remote_post($endpoint, [
                    'headers' => [
                        'Content-Type' => 'application/json; charset=utf-8',
                        'Authorization' => 'Bearer ' . trim($current_key),
                        'HTTP-Referer' => home_url('/'),
                        'X-Title' => 'KSTNews24 AI AutoPilot',
                    ],
                    'body' => $json_payload,
                    'timeout' => $timeout,
                    'data_format' => 'body',
                ]);

                if (is_wp_error($response)) {
                    $last_error = "HTTP error on {$try_model}: " . $response->get_error_message();
                    continue;
                }

                $http_code = (int) wp_remote_retrieve_response_code($response);
                $raw_body = wp_remote_retrieve_body($response);
                $data = json_decode($raw_body, true);

                if ($http_code !== 200 || isset($data['error']) || isset($data['choices'][0]['error'])) {
                    $err_msg = $data['error']['message']
                        ?? $data['choices'][0]['error']['message']
                        ?? ($data['error'] ?? "HTTP {$http_code}");
                    if (is_array($err_msg)) {
                        $err_msg = wp_json_encode($err_msg);
                    }
                    $last_error = "OpenRouter ({$try_model} - {$http_code}): {$err_msg}";

                    // Check for account-level quota or key exhaustion (401, 402, 403, or quota exhausted)
                    $is_account_limit = (
                        $http_code === 401 ||
                        $http_code === 402 ||
                        $http_code === 403 ||
                        stripos((string) $err_msg, 'quota') !== false ||
                        stripos((string) $err_msg, 'credit') !== false ||
                        stripos((string) $err_msg, 'insufficient') !== false ||
                        stripos((string) $err_msg, 'balance') !== false
                    );

                    if ($is_account_limit) {
                        $cooldown_ttl = ($http_code === 401) ? 3600 : 900;
                        set_transient('kst_key_rl_' . md5($current_key), 1, $cooldown_ttl);
                        $key_failed_account_level = true;
                        break; // Switch to next API key immediately
                    }

                    if ($http_code === 429 || stripos((string) $err_msg, 'rate limit') !== false) {
                        set_transient('kst_rl_' . md5($try_model), 1, 90);
                        // Do NOT break out of candidate models loop on a per-model 429!
                        // Immediately cascade to the next candidate model on this key.
                        continue;
                    }

                    continue;
                }

                $msg_obj = $data['choices'][0]['message'] ?? [];
                $text = trim((string) ($msg_obj['content'] ?? ''));

                if ($text === '') {
                    $text = trim((string) ($data['output_text'] ?? ($data['output'][0]['content'][0]['text'] ?? '')));
                }

                // Fallback: extract JSON from reasoning chain if model put answer there
                if ($text === '') {
                    $reasoning_candidates = [];
                    if (!empty($msg_obj['reasoning'])) {
                        $reasoning_candidates[] = (string) $msg_obj['reasoning'];
                    }
                    if (!empty($msg_obj['reasoning_details'])) {
                        foreach ((array) $msg_obj['reasoning_details'] as $rd) {
                            if (!empty($rd['text'])) {
                                $reasoning_candidates[] = (string) $rd['text'];
                            }
                        }
                    }
                    foreach ($reasoning_candidates as $rc) {
                        $rc = trim($rc);
                        if (strpos($rc, '{') !== false && strpos($rc, '}') !== false) {
                            $text = $rc;
                            break;
                        }
                    }
                }

                if ($text !== '') {
                    // Deep validation: verify JSON validity and quality BEFORE accepting this model
                    if ($validate_as_news) {
                        $parsed = $this->extract_clean_json($text);
                        if (!$parsed) {
                            $last_error = "Model {$try_model} returned invalid JSON formatting. Rotating to next model...";
                            set_transient('kst_rl_' . md5($try_model), 1, 60);
                            continue; // Rotate to next candidate model!
                        }

                        // If flagged as non-news or AdSense violation, return cleanly
                        if (
                            (isset($parsed['isGenuineNews']) && empty($parsed['isGenuineNews'])) ||
                            (isset($parsed['isAdSenseSafe']) && empty($parsed['isAdSenseSafe']))
                        ) {
                            $parsed['used_model'] = $data['model'] ?? $try_model;
                            $parsed['used_key_index'] = $k_idx + 1;
                            return [
                                'text' => $text,
                                'parsed' => $parsed,
                                'model' => $data['model'] ?? $try_model,
                                'key_index' => $k_idx + 1,
                            ];
                        }

                        // Quality Gate check
                        $gate_err = $this->validate_news_quality($parsed);
                        if ($gate_err) {
                            $last_error = "Model {$try_model} quality check failed ({$gate_err}). Rotating to next model...";
                            set_transient('kst_rl_' . md5($try_model), 1, 60);
                            continue; // Rotate to next candidate model!
                        }

                        $parsed['used_model'] = $data['model'] ?? $try_model;
                        $parsed['used_key_index'] = $k_idx + 1;
                        return [
                            'text' => $text,
                            'parsed' => $parsed,
                            'model' => $data['model'] ?? $try_model,
                            'key_index' => $k_idx + 1,
                        ];
                    }

                    return [
                        'text' => $text,
                        'model' => $data['model'] ?? $try_model,
                        'key_index' => $k_idx + 1,
                    ];
                }

                $finish_reason = $data['choices'][0]['finish_reason'] ?? 'unknown';
                $last_error = "Empty output from {$try_model} (finish_reason: {$finish_reason})";
                if ($finish_reason === 'length') {
                    set_transient('kst_rl_' . md5($try_model), 1, 60);
                }
            } // End candidate_models loop

            if ($key_failed_account_level && ($k_idx + 1) < $key_count) {
                continue;
            }
        } // End keys loop

        if (!$any_key_attempted) {
            $last_error = 'All configured OpenRouter API keys are currently in cooldown from previous rate limits. Cooldown expires in ~60 seconds.';
        }

        return ['error' => $last_error];
    }

    private function polish_with_openrouter(string $raw_text, $api_key, string $model, bool $is_manual = false): ?array
    {
        $safe_text = mb_substr(trim($raw_text), 0, 3500);

        $prompt = "You are the Senior Chief Bengali News Editor for kstnews24.com.\n"
            . "Read the following raw Telegram post and rewrite it into a real, professional 250-300 word Bengali news article.\n\n"
            . "CRITICAL EDITORIAL RULES:\n"
            . "1. 100% PURE STANDARD BENGALI (প্রমিত বাংলা): The headline (title) and full article body (articleHtml) must be written entirely in pure standard Bengali. Absolutely ZERO foreign characters or words are allowed: NO Hindi/Devanagari letters, NO Japanese/Chinese characters, NO Cyrillic/Russian letters, NO English words (e.g. do NOT write 'injured', 'boldly', 'kind of', 'seen', 'primary' - write 'আহত', 'সাহসের সাথে', 'দেখা গেছে', 'প্রধান'). All foreign names and technical terms must be transliterated into natural Bengali phonetics.\n"
            . "2. NO REPETITION LOOPS: Never repeat words or syllables in a loop (e.g. no loops like 'বর বর...' or repeating phrases). Write diverse, articulate, natural sentences.\n"
            . "3. COMPLETE SENTENCES: Every sentence and paragraph must be grammatically complete and end with a Bengali Dari (।). Never end mid-sentence.\n"
            . "4. ZERO PLACEHOLDERS: Generate real news reporting based on the actual facts in the post. NEVER output placeholders or brackets like [Subheading] or [Paragraph].\n"
            . "5. ANTI-CENSORSHIP NORMALIZATION: The raw post may contain anti-censorship apostrophes (e.g. আ'গুন, দু'র্বৃ'ত্তরা). Normalize these words into correct standard Bengali (e.g. আগুন, দুর্বৃত্তরা).\n"
            . "6. SPAM / AD FILTER: If the post is an advertisement, promotion, betting/gambling link, or spam: set isGenuineNews to false and provide skipReason.\n"
            . "7. ADSENSE POLICY: If the post contains graphic blood, dead bodies, or severe hate speech violating Google AdSense policies: set isAdSenseSafe to false and provide skipReason.\n"
            . "8. SEO TAGS: Generate 5 to 8 specific, highly relevant Bengali tags for SEO (people, places, organizations, topic keywords). Always include 'kstnews24' as one of the tags.\n\n"
            . "RAW TELEGRAM POST TO REWRITE:\n\"\"\"\n" . $safe_text . "\n\"\"\"\n\n"
            . "OUTPUT FORMAT REQUIREMENT:\n"
            . "Return ONLY one valid raw JSON object. Do not wrap in markdown fences. Keep all HTML tags inside articleHtml on a single line with double quotes escaped as \\\" or use single quotes for HTML attributes.\n"
            . "CRITICAL JSON SYNTAX RULE: Inside articleHtml, NEVER use unescaped double quotes (\"). Instead of double quotes in text quotes, use single quotes (') or Bengali quotation marks (‘...’ / “...”) so the JSON syntax remains 100% valid.\n"
            . "JSON Schema:\n"
            . "{\n"
            . "  \"isGenuineNews\": true,\n"
            . "  \"isAdSenseSafe\": true,\n"
            . "  \"skipReason\": \"\",\n"
            . "  \"title\": \"ঘটনাভিত্তিক পূর্ণাঙ্গ ও আকর্ষণীয় প্রমিত বাংলা শিরোনাম\",\n"
            . "  \"englishSlug\": \"english-slug-from-news\",\n"
            . "  \"metaDescription\": \"সংবাদের মূল সারসংক্ষেপ প্রমিত বাংলায়\",\n"
            . "  \"categories\": [\"জাতীয়\"],\n"
            . "  \"articleHtml\": \"<p>ঢাকা: ঘটনার সম্পূর্ণ বিস্তারিত বিবরণ প্রমিত বাংলায়...</p><h2>ঘটনার প্রেক্ষাপট</h2><p>বিস্তারিত তথ্য...</p>\",\n"
            . "  \"tags\": [\"ট্যাগ১\", \"ট্যাগ২\", \"ট্যাগ৩\", \"ট্যাগ৪\", \"ট্যাগ৫\", \"kstnews24\"]\n"
            . "}";

        // Use validate_as_news = true so the model loop automatically cascades on JSON or Quality Gate errors
        $res = $this->call_openrouter_raw($api_key, $model, $prompt, 2800, 45, true, true, $is_manual);
        if (isset($res['error'])) {
            return ['error' => $res['error']];
        }

        if (!empty($res['parsed']) && is_array($res['parsed'])) {
            return $res['parsed'];
        }

        $parsed = $this->extract_clean_json($res['text'] ?? '');

        if (!$parsed) {
            return ['error' => 'AI returned invalid JSON formatting. Try again or check post text.'];
        }

        // If flagged as not genuine news or not AdSense safe, return cleanly for proper logging
        if (
            (isset($parsed['isGenuineNews']) && empty($parsed['isGenuineNews'])) ||
            (isset($parsed['isAdSenseSafe']) && empty($parsed['isAdSenseSafe']))
        ) {
            return $parsed;
        }

        // Strict Quality Gate Validation
        $gate_error = $this->validate_news_quality($parsed);
        if ($gate_error) {
            return ['error' => 'Quality Gate Failed: ' . $gate_error];
        }

        $parsed['used_model'] = $res['model'] ?? $model;
        if (!empty($res['key_index'])) {
            $parsed['used_key_index'] = $res['key_index'];
        }
        return $parsed;
    }

    private function extract_clean_json(string $raw): ?array
    {
        // 1. Direct decode attempt
        $decoded = json_decode(trim($raw), true);
        if (is_array($decoded) && (isset($decoded['isGenuineNews']) || isset($decoded['title']))) {
            return $decoded;
        }

        // 2. Strip think tags and code blocks
        $cleaned = preg_replace('/<think>.*?<\/think>/is', '', $raw);
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/im', '', trim($cleaned));
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded) && (isset($decoded['isGenuineNews']) || isset($decoded['title']))) {
            return $decoded;
        }

        // 3. Locate outer braces
        $first_brace = strpos($cleaned, '{');
        $last_brace = strrpos($cleaned, '}');

        if ($first_brace !== false) {
            $json_str = ($last_brace !== false && $last_brace > $first_brace)
                ? substr($cleaned, $first_brace, $last_brace - $first_brace + 1)
                : substr($cleaned, $first_brace);

            // 3a. Remove trailing commas before } or ]
            $fixed_commas = preg_replace('/,\s*([\]}])/m', '$1', $json_str);
            $decoded = json_decode($fixed_commas, true);
            if (is_array($decoded) && (isset($decoded['isGenuineNews']) || isset($decoded['title']))) {
                return $decoded;
            }

            // 3b. If truncated, try closing open quotes, brackets, and braces
            $open_braces = substr_count($json_str, '{') - substr_count($json_str, '}');
            $open_brackets = substr_count($json_str, '[') - substr_count($json_str, ']');
            $patched = rtrim($json_str, " \t\n\r,");

            preg_match_all('/(?<!\\\\)"/', $patched, $quote_matches);
            if (count($quote_matches[0] ?? []) % 2 !== 0) {
                $patched .= '"';
            }
            if ($open_brackets > 0) {
                $patched .= str_repeat(']', $open_brackets);
            }
            if ($open_braces > 0) {
                $patched .= str_repeat('}', $open_braces);
            }
            $patched = preg_replace('/,\s*([\]}])/m', '$1', $patched);
            $decoded = json_decode($patched, true);
            if (is_array($decoded) && (isset($decoded['isGenuineNews']) || isset($decoded['title']))) {
                return $decoded;
            }

            // 3c. Control characters / unescaped newlines inside strings
            $sanitized = preg_replace('/[[:cntrl:]]/u', ' ', $fixed_commas);
            $decoded = json_decode($sanitized, true);
            if (is_array($decoded) && (isset($decoded['isGenuineNews']) || isset($decoded['title']))) {
                return $decoded;
            }
        }

        // 4. Regex Field Extractor Fallback (recovers unescaped quotes in articleHtml, etc.)
        return $this->extract_fields_fallback($cleaned);
    }

    private function extract_fields_fallback(string $text): ?array
    {
        $result = [
            'isGenuineNews' => true,
            'isAdSenseSafe' => true,
            'skipReason' => '',
            'title' => '',
            'englishSlug' => '',
            'metaDescription' => '',
            'categories' => ['জাতীয়'],
            'articleHtml' => '',
            'tags' => [],
        ];

        // Check isGenuineNews & isAdSenseSafe
        if (preg_match('/"isGenuineNews"\s*:\s*(false|true)/i', $text, $m)) {
            $result['isGenuineNews'] = (strtolower($m[1]) === 'true');
        }
        if (preg_match('/"isAdSenseSafe"\s*:\s*(false|true)/i', $text, $m)) {
            $result['isAdSenseSafe'] = (strtolower($m[1]) === 'true');
        }
        if (preg_match('/"skipReason"\s*:\s*"([^"]*)"/i', $text, $m)) {
            $result['skipReason'] = trim($m[1]);
        }

        // Extract title
        if (preg_match('/"title"\s*:\s*"([^"\r\n]+)"/i', $text, $m)) {
            $result['title'] = trim($m[1]);
        } elseif (preg_match('/"title"\s*:\s*"(.*?)(?="[\s,\r\n]*"(?:englishSlug|metaDescription|categories|articleHtml|tags))/is', $text, $m)) {
            $result['title'] = trim($m[1]);
        }

        // Extract englishSlug
        if (preg_match('/"englishSlug"\s*:\s*"([^"\r\n]+)"/i', $text, $m)) {
            $result['englishSlug'] = trim($m[1]);
        }

        // Extract metaDescription
        if (preg_match('/"metaDescription"\s*:\s*"([^"\r\n]+)"/i', $text, $m)) {
            $result['metaDescription'] = trim($m[1]);
        } elseif (preg_match('/"metaDescription"\s*:\s*"(.*?)(?="[\s,\r\n]*"(?:categories|articleHtml|tags))/is', $text, $m)) {
            $result['metaDescription'] = trim($m[1]);
        }

        // Extract categories
        if (preg_match('/"categories"\s*:\s*\[(.*?)\]/is', $text, $m)) {
            preg_match_all('/"([^"]+)"/', $m[1], $cat_matches);
            if (!empty($cat_matches[1])) {
                $result['categories'] = array_values(array_filter(array_map('trim', $cat_matches[1])));
            }
        }

        // Extract articleHtml - match from "articleHtml": " up to next field or end of object
        if (preg_match('/"articleHtml"\s*:\s*"(.*?)(?="[\s,\r\n]*"tags"[\s,\r\n]*:|\s*"\s*\}\s*$)/is', $text, $m)) {
            $body = $m[1];
            $body = rtrim($body, "\" \t\r\n");
            $result['articleHtml'] = $body;
        } elseif (preg_match('/"articleHtml"\s*:\s*"([^"]+)"/is', $text, $m)) {
            $result['articleHtml'] = trim($m[1]);
        }

        // Extract tags
        if (preg_match('/"tags"\s*:\s*\[(.*?)\]/is', $text, $m)) {
            preg_match_all('/"([^"]+)"/', $m[1], $tag_matches);
            if (!empty($tag_matches[1])) {
                $result['tags'] = array_values(array_filter(array_map('trim', $tag_matches[1])));
            }
        }

        // Clean slashes
        $result['title'] = stripslashes($result['title']);
        $result['articleHtml'] = stripslashes($result['articleHtml']);
        $result['metaDescription'] = stripslashes($result['metaDescription']);

        if (!empty($result['title']) && (!empty($result['articleHtml']) || !empty($result['skipReason']))) {
            return $result;
        }

        return null;
    }

    private function parse_telegram_html(string $html): array
    {
        $results = [];
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>');
        $xpath = new DOMXPath($dom);

        $nodes = $xpath->query("//div[contains(@class, 'tgme_widget_message') and @data-post]");
        foreach ($nodes as $node) {
            $data_post = $node->getAttribute('data-post');
            $parts = explode('/', $data_post);
            $msg_id = isset($parts[1]) ? (int) $parts[1] : 0;
            if (!$msg_id)
                continue;

            $text_nodes = $xpath->query(".//div[contains(@class, 'tgme_widget_message_text')]", $node);
            $text = '';
            if ($text_nodes->length > 0) {
                $text = trim($text_nodes->item(0)->textContent);
            }

            $images = [];
            $photo_nodes = $xpath->query(".//a[contains(@class, 'tgme_widget_message_photo_wrap')]", $node);
            foreach ($photo_nodes as $p_node) {
                $style = $p_node->getAttribute('style');
                if (preg_match('/background-image:\s*url\([\'"]?([^\'"\)]+)[\'"]?\)/i', $style, $m)) {
                    $images[] = $m[1];
                }
            }

            if (empty($images)) {
                $vthumb_nodes = $xpath->query(".//i[contains(@class, 'tgme_widget_message_video_thumb')]", $node);
                foreach ($vthumb_nodes as $vt) {
                    $style = $vt->getAttribute('style');
                    if (preg_match('/background-image:\s*url\([\'"]?([^\'"\)]+)[\'"]?\)/i', $style, $m)) {
                        $images[] = $m[1];
                    }
                }
            }

            $video_url = '';
            $video_nodes = $xpath->query(".//video[@src]", $node);
            if ($video_nodes->length > 0) {
                $video_url = $video_nodes->item(0)->getAttribute('src');
            }

            $results[] = [
                'id' => $msg_id,
                'text' => $text,
                'images' => $images,
                'video' => $video_url,
            ];
        }
        return $results;
    }

    private function is_spam_or_ad(string $text): bool
    {
        $keywords = ['#বিজ্ঞাপন', '#ad', '#sponsored', 'প্রমোশন', 'ইনবক্স করুন', 'অর্ডার করতে', '1xbet', 'melbet', 'বেকআপ চ্যানেল'];
        $lower = mb_strtolower($text);
        foreach ($keywords as $kw) {
            if (mb_strpos($lower, mb_strtolower($kw)) !== false) {
                return true;
            }
        }
        return false;
    }

    private function download_and_resize_image(string $img_url, string $title, bool $is_featured = true): int
    {
        $res = wp_remote_get($img_url, ['timeout' => 25]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return 0;
        }

        $raw_bytes = wp_remote_retrieve_body($res);
        $src = @imagecreatefromstring($raw_bytes);
        if (!$src)
            return 0;

        $src_w = imagesx($src);
        $src_h = imagesy($src);

        if ($is_featured) {
            $dst_w = 1200;
            $dst_h = 630;
            $canvas = imagecreatetruecolor($dst_w, $dst_h);
            $bg = imagecolorallocate($canvas, 18, 24, 38);
            imagefill($canvas, 0, 0, $bg);

            $src_ratio = $src_w / max($src_h, 1);

            if ($src_ratio > 1.25) {
                $scale = max($dst_w / $src_w, $dst_h / $src_h);
                $new_w = (int) ($src_w * $scale);
                $new_h = (int) ($src_h * $scale);
                $offset_x = (int) (($dst_w - $new_w) / 2);
                $offset_y = (int) (($dst_h - $new_h) / 2);
                imagecopyresampled($canvas, $src, $offset_x, $offset_y, 0, 0, $new_w, $new_h, $src_w, $src_h);
            } else {
                imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dst_w, $dst_h, $src_w, $src_h);
                for ($i = 0; $i < 12; $i++) {
                    imagefilter($canvas, IMG_FILTER_GAUSSIAN_BLUR);
                }
                imagefilter($canvas, IMG_FILTER_BRIGHTNESS, -35);

                $scale_contain = min($dst_w / $src_w, $dst_h / $src_h);
                $fg_w = (int) ($src_w * $scale_contain);
                $fg_h = (int) ($src_h * $scale_contain);
                $fg_x = (int) (($dst_w - $fg_w) / 2);
                $fg_y = (int) (($dst_h - $fg_h) / 2);
                imagecopyresampled($canvas, $src, $fg_x, $fg_y, 0, 0, $fg_w, $fg_h, $src_w, $src_h);
            }
        } else {
            $max_w = 1200;
            $ratio = $src_w > $max_w ? ($max_w / $src_w) : 1;
            $dst_w = (int) ($src_w * $ratio);
            $dst_h = (int) ($src_h * $ratio);
            $canvas = imagecreatetruecolor($dst_w, $dst_h);
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dst_w, $dst_h, $src_w, $src_h);
        }

        ob_start();
        imagejpeg($canvas, null, 85);
        $jpeg_data = ob_get_clean();
        imagedestroy($src);
        imagedestroy($canvas);

        return $this->save_to_media_library($jpeg_data, 'kstnews24-' . time() . '-' . wp_rand(100, 999) . '.jpg', $title);
    }

    private function generate_fallback_banner(string $title): int
    {
        $canvas = imagecreatetruecolor(1200, 630);
        $bg = imagecolorallocate($canvas, 139, 0, 0);
        imagefill($canvas, 0, 0, $bg);
        ob_start();
        imagejpeg($canvas, null, 85);
        $jpeg_data = ob_get_clean();
        imagedestroy($canvas);
        return $this->save_to_media_library($jpeg_data, 'kstnews24-breaking-' . time() . '.jpg', $title);
    }

    private function save_to_media_library(string $buffer, string $filename, string $alt_title): int
    {
        $upload = wp_upload_bits($filename, null, $buffer);
        if (!empty($upload['error']))
            return 0;

        $attachment = [
            'post_mime_type' => 'image/jpeg',
            'post_title' => sanitize_text_field($alt_title),
            'post_content' => '',
            'post_status' => 'inherit',
        ];
        $attach_id = wp_insert_attachment($attachment, $upload['file']);
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);
        update_post_meta($attach_id, '_wp_attachment_image_alt', sanitize_text_field($alt_title));
        return $attach_id;
    }

    private function get_related_posts_html(int $cat_id): string
    {
        $q = get_posts(['category' => $cat_id, 'numberposts' => 2, 'post_status' => 'publish']);
        if (empty($q))
            return '';
        $items = '';
        foreach ($q as $p) {
            $items .= '<li><a href="' . esc_url(get_permalink($p->ID)) . '"><strong>' . esc_html($p->post_title) . '</strong></a></li>';
        }
        return '<div style="background:#f8f9fa;border-left:4px solid #e63946;padding:12px 16px;margin:20px 0;"><p style="margin:0 0 6px 0;"><strong>আরও পড়ুন:</strong></p><ul style="margin:0;padding-left:20px;">' . $items . '</ul></div>';
    }

    public function render_admin_ui(): void
    {
        $settings = $this->get_settings();
        $logs = get_option($this->log_key, []);
        $last_id = get_option($this->state_key, 0);
        $ajax_nonce = wp_create_nonce('kst_ai_ajax_nonce');
        $count_24h = $this->get_24h_post_count();
        $limit_24h = (int) ($settings['daily_limit'] ?? 150);
        $last_cron = (int) get_option('kstnews_ai_last_cron_run', 0);
        $worker_url = add_query_arg('kstnews_auto_worker', '1', home_url('/'));
        ?>
        <div class="wrap">
            <h1>KSTNews24 AI Telegram AutoPilot (OpenRouter Edition)</h1>
            <?php settings_errors('kst_msg'); ?>

            <div style="display:flex; gap:24px; flex-wrap:wrap; margin-top:20px;">
                <div
                    style="background:#fff; padding:20px; border:1px solid #ccd0d4; border-radius:6px; flex:1; min-width:340px;">
                    <h2>1. OpenRouter & Telegram Configuration</h2>
                    <form method="post">
                        <?php wp_nonce_field('kst_ai_nonce'); ?>
                        <table class="form-table">
                            <tr>
                                <th>OpenRouter API Key(s)</th>
                                <td>
                                    <div id="kst-keys-container"
                                        style="display:flex; flex-direction:column; gap:8px; margin-bottom:8px;">
                                        <?php
                                        $configured_keys = $this->get_api_keys_list();
                                        if (empty($configured_keys)) {
                                            $configured_keys = [''];
                                        }
                                        foreach ($configured_keys as $idx => $k):
                                            ?>
                                            <div class="kst-key-row" style="display:flex; gap:8px; align-items:center;">
                                                <input type="password" name="or_api_keys[]" value="<?php echo esc_attr($k); ?>"
                                                    class="regular-text kst-api-key-input"
                                                    style="flex:1; max-width:420px; font-family:monospace;"
                                                    placeholder="sk-or-v1-..." autocomplete="off" />
                                                <button type="button" class="button kst-toggle-visibility-btn"
                                                    aria-label="Show API key">Show</button>
                                                <button type="button" class="button kst-remove-key-btn" title="Remove this key"
                                                    style="<?php echo (count($configured_keys) === 1) ? 'display:none;' : ''; ?> color:#ef4444;"
                                                    aria-label="Remove API key">&times;</button>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <button type="button" id="kst-add-key-btn" class="button button-secondary"
                                        style="margin-bottom:8px;">+ Add Another API Key</button>
                                    <p class="description" style="margin-top:2px;">
                                        <strong>Multi-Key Failover Pool:</strong> Add multiple OpenRouter API keys. AutoPilot
                                        will automatically rotate to the next key if one key exhausts credits or hits rate
                                        limits (429/402).
                                    </p>
                                    <button type="button" id="kst-test-api-btn" class="button"
                                        style="margin-top:6px; display:inline-block;">Test OpenRouter Connection</button>
                                    <span id="kst-test-api-result"
                                        style="display:block; margin-top:6px; font-size:13px; font-weight:600;"></span>
                                </td>
                            </tr>
                            <tr>
                                <th>Free Text Model</th>
                                <td>
                                    <?php
                                    $free_models = $this->get_free_models_list();
                                    $current_model = !empty($settings['or_model']) ? $settings['or_model'] : 'google/gemma-4-31b-it:free';
                                    $is_predefined = array_key_exists($current_model, $free_models);
                                    ?>
                                    <select id="kst-or-model-select" class="regular-text"
                                        style="max-width:420px; display:block; margin-bottom:8px;">
                                        <?php foreach ($free_models as $slug => $label): ?>
                                            <option value="<?php echo esc_attr($slug); ?>" <?php selected($is_predefined && $current_model === $slug); ?>>
                                                <?php echo esc_html($label); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="custom" <?php selected(!$is_predefined); ?>>Custom / Other Model Slug...
                                        </option>
                                    </select>

                                    <div id="kst-custom-model-wrap"
                                        style="<?php echo $is_predefined ? 'display:none;' : 'display:block;'; ?> margin-bottom:8px;">
                                        <input type="text" id="kst-or-model" name="or_model"
                                            value="<?php echo esc_attr($current_model); ?>" class="regular-text"
                                            placeholder="e.g. google/gemma-4-31b-it:free" />
                                        <span class="description"
                                            style="display:block; font-size:12px; color:#64748b; margin-top:4px;">Enter any
                                            valid OpenRouter model slug.</span>
                                    </div>

                                    <p class="description">
                                        <strong>Smart Token Auto-Cascade:</strong> If this model reaches its rate/token limit
                                        after 4-5 posts, the plugin automatically rotates through the other free models (Gemma
                                        4, Nemotron Lightning/Ultra, Dots3-Note, LiquidAI, etc.) so publishing never stops!
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th>Telegram Channel</th>
                                <td>
                                    <input type="text" name="tg_channel"
                                        value="<?php echo esc_attr($settings['tg_channel']); ?>" class="regular-text" />
                                    <p class="description">Public channel without @ (e.g., <code>basherkella</code>)</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Daily Post Limit (24h)</th>
                                <td>
                                    <input type="number" name="daily_limit" min="1" max="1000"
                                        value="<?php echo esc_attr($settings['daily_limit'] ?? 150); ?>" class="small-text" />
                                    <p class="description">Maximum posts to publish in a 24-hour window (Default:
                                        <code>150</code>). Autopilot pauses automatically when this limit is reached.
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th>Default Post Status</th>
                                <td>
                                    <select name="post_status">
                                        <option value="draft" <?php selected($settings['post_status'], 'draft'); ?>>Save as
                                            Draft (Review First)</option>
                                        <option value="publish" <?php selected($settings['post_status'], 'publish'); ?>>Publish
                                            Immediately</option>
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <th>Auto-Check</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="auto_cron" value="1" <?php checked($settings['auto_cron'], 1); ?> />
                                        Check channel automatically every 10 minutes in the background
                                    </label>
                                </td>
                            </tr>
                        </table>
                        <p class="submit">
                            <button type="submit" name="kst_save_settings" class="button button-primary">Save Settings</button>
                        </p>
                    </form>
                </div>

                <div
                    style="background:#fff; padding:20px; border:1px solid #ccd0d4; border-radius:6px; flex:1; min-width:340px;">
                    <h2>2. Manual Trigger & State</h2>
                    <p><strong>Last Processed Telegram ID:</strong> <code><?php echo esc_html($last_id ?: 'None yet'); ?></code>
                    </p>
                    <p><strong>24-Hour Published Count:</strong>
                        <code><?php echo esc_html($count_24h); ?> / <?php echo esc_html($limit_24h); ?> posts</code>
                    </p>
                    <p><strong>Configured API Keys:</strong>
                        <code><?php echo count($configured_keys); ?> active key(s) in pool</code>
                    </p>
                    <p><strong>Standard Post Author:</strong> <code>ওয়েব ডেস্ক - প্রতিনিধি</code></p>
                    <p><strong>Last Automated Run:</strong>
                        <code><?php
                        echo $last_cron ? esc_html(human_time_diff($last_cron, time()) . ' ago (' . date_i18n('Y-m-d H:i:s', $last_cron) . ')') : 'None recorded yet';
                        ?></code>
                    </p>
                    <p><strong>Scheduler Status:</strong>
                        <code><?php
                        $next = wp_next_scheduled('kstnews_ai_cron_hook');
                        echo $next ? 'Active (Next WP-Cron check: ' . date_i18n('Y-m-d H:i:s', $next) . ')' : 'Manual Mode Only';
                        ?></code>
                    </p>
                    <div
                        style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:12px; margin-top:14px;">
                        <strong style="display:block; margin-bottom:4px; font-size:13px; color:#1e293b;">Guaranteed 10-Min
                            Execution (External Webhook / Cron):</strong>
                        <p style="margin:0 0 6px; font-size:12px; color:#64748b;">If LiteSpeed Cache prevents WordPress internal
                            cron from triggering, set an external cron (cPanel Cron, Cron-Job.org, or UptimeRobot) every 10
                            minutes requesting this URL:</p>
                        <input type="text" readonly id="kst-worker-url-input" value="<?php echo esc_url($worker_url); ?>"
                            style="width:100%; font-family:monospace; font-size:12px; background:#fff;" />
                        <p style="margin:6px 0 0; font-size:11px; color:#64748b;">Schedule: Every 10 minutes.</p>
                    </div>
                    <div style="margin-top:20px; display:flex; gap:12px;">
                        <button type="button" id="kst-open-modal-btn" class="button button-secondary button-hero">Fetch &
                            Publish Now</button>
                        <form method="post" style="display:inline;">
                            <?php wp_nonce_field('kst_ai_nonce'); ?>
                            <button type="submit" id="kst-reset-state-btn" name="kst_reset_state" class="button">Reset
                                State</button>
                        </form>
                    </div>
                </div>
            </div>

            <div style="background:#fff; padding:20px; border:1px solid #ccd0d4; border-radius:6px; margin-top:24px;">
                <h2>3. Recent Activity Log</h2>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>Telegram Msg ID</th>
                            <th>Status</th>
                            <th>Article / Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="4">No activity recorded yet. Click "Fetch & Publish Now" above to test.</td>
                            </tr>
                        <?php else:
                            foreach ($logs as $row): ?>
                                <tr>
                                    <td><?php echo esc_html($row['time']); ?></td>
                                    <td><code>#<?php echo esc_html($row['msg_id']); ?></code></td>
                                    <td><strong><?php echo esc_html($row['status']); ?></strong></td>
                                    <td><?php echo wp_kses_post($row['details']); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="kst-modal"
            style="display:none; position:fixed; z-index:999999; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.7); backdrop-filter:blur(3px); align-items:center; justify-content:center;">
            <div
                style="background:#fff; border-radius:12px; width:520px; max-width:92%; padding:32px 36px; box-shadow:0 25px 50px -12px rgba(0,0,0,0.35); text-align:center;">
                <h3 id="kst-modal-title" style="margin:0 0 12px; font-size:22px; font-weight:700; color:#0f172a;">Processing
                    News Article</h3>

                <div
                    style="display:flex; justify-content:space-between; align-items:center; font-size:14px; font-weight:600; color:#475569; margin-bottom:8px;">
                    <span id="kst-modal-pct">0%</span>
                    <span id="kst-modal-timer" style="color:#0284c7;">Estimated time remaining: 18s</span>
                </div>

                <div
                    style="width:100%; background:#e2e8f0; height:12px; border-radius:6px; overflow:hidden; margin-bottom:18px;">
                    <div id="kst-modal-bar"
                        style="width:0%; height:100%; background:linear-gradient(90deg, #3b82f6, #06b6d4); transition:width 0.3s ease, background-color 0.3s ease;">
                    </div>
                </div>

                <p id="kst-modal-desc" style="color:#64748b; font-size:14px; min-height:22px; margin:0 0 24px;">
                    Connecting to Telegram feed...
                </p>

                <div id="kst-modal-result"
                    style="display:none; margin-bottom:24px; text-align:left; background:#f8fafc; border:1px solid #e2e8f0; padding:14px 18px; border-radius:8px; font-size:14px; color:#1e293b;">
                </div>

                <div style="display:flex; gap:12px; justify-content:center;">
                    <button type="button" id="kst-modal-cancel" class="button button-secondary"
                        style="padding:4px 20px; font-size:14px; border-color:#cbd5e1; color:#475569;">Cancel</button>
                    <button type="button" id="kst-modal-close" class="button button-primary"
                        style="display:none; padding:4px 24px; font-size:14px;">Done & Refresh Log</button>
                </div>
            </div>
        </div>

        <script>
            (function () {
                const ajaxNonce = '<?php echo esc_js($ajax_nonce); ?>';

                const workerInput = document.getElementById('kst-worker-url-input');
                if (workerInput) {
                    workerInput.addEventListener('click', function () { this.select(); });
                }
                const resetBtn = document.getElementById('kst-reset-state-btn');
                if (resetBtn) {
                    resetBtn.addEventListener('click', function (e) {
                        if (!confirm('Reset state and clear logs?')) { e.preventDefault(); }
                    });
                }
                const modalClose = document.getElementById('kst-modal-close');
                if (modalClose) {
                    modalClose.addEventListener('click', function () { location.reload(); });
                }

                function parseSafeJson(rawText) {
                    try {
                        return JSON.parse(rawText);
                    } catch (e) {
                        const firstBrace = rawText.indexOf('{');
                        const lastBrace = rawText.lastIndexOf('}');
                        if (firstBrace !== -1 && lastBrace > firstBrace) {
                            return JSON.parse(rawText.substring(firstBrace, lastBrace + 1));
                        }
                        throw new Error('Server returned invalid response: ' + rawText.replace(/<[^>]*>?/gm, '').trim().substring(0, 140));
                    }
                }

                const modelSelect = document.getElementById('kst-or-model-select');
                const modelWrap = document.getElementById('kst-custom-model-wrap');
                const modelInput = document.getElementById('kst-or-model');

                if (modelSelect && modelInput) {
                    modelSelect.addEventListener('change', function () {
                        if (this.value === 'custom') {
                            if (modelWrap) modelWrap.style.display = 'block';
                            modelInput.focus();
                        } else {
                            if (modelWrap) modelWrap.style.display = 'none';
                            modelInput.value = this.value;
                        }
                    });
                }

                // Multi-Key Show/Hide toggle and row deletion
                document.addEventListener('click', function (e) {
                    if (e.target && e.target.classList.contains('kst-toggle-visibility-btn')) {
                        const row = e.target.closest('.kst-key-row');
                        if (row) {
                            const input = row.querySelector('.kst-api-key-input');
                            if (input) {
                                if (input.type === 'password') {
                                    input.type = 'text';
                                    e.target.innerText = 'Hide';
                                    e.target.setAttribute('aria-label', 'Hide API key');
                                } else {
                                    input.type = 'password';
                                    e.target.innerText = 'Show';
                                    e.target.setAttribute('aria-label', 'Show API key');
                                }
                            }
                        }
                    }

                    if (e.target && e.target.classList.contains('kst-remove-key-btn')) {
                        const row = e.target.closest('.kst-key-row');
                        const container = document.getElementById('kst-keys-container');
                        if (row && container) {
                            row.remove();
                            const rows = container.querySelectorAll('.kst-key-row');
                            if (rows.length === 1) {
                                const rem = rows[0].querySelector('.kst-remove-key-btn');
                                if (rem) rem.style.display = 'none';
                            }
                        }
                    }
                });

                const addKeyBtn = document.getElementById('kst-add-key-btn');
                if (addKeyBtn) {
                    addKeyBtn.addEventListener('click', function () {
                        const container = document.getElementById('kst-keys-container');
                        if (!container) return;

                        const newRow = document.createElement('div');
                        newRow.className = 'kst-key-row';
                        newRow.style.cssText = 'display:flex; gap:8px; align-items:center;';

                        const input = document.createElement('input');
                        input.type = 'password';
                        input.name = 'or_api_keys[]';
                        input.value = '';
                        input.className = 'regular-text kst-api-key-input';
                        input.style.cssText = 'flex:1; max-width:420px; font-family:monospace;';
                        input.placeholder = 'sk-or-v1-...';
                        input.autocomplete = 'off';

                        const togBtn = document.createElement('button');
                        togBtn.type = 'button';
                        togBtn.className = 'button kst-toggle-visibility-btn';
                        togBtn.setAttribute('aria-label', 'Show API key');
                        togBtn.innerText = 'Show';

                        const remBtn = document.createElement('button');
                        remBtn.type = 'button';
                        remBtn.className = 'button kst-remove-key-btn';
                        remBtn.title = 'Remove this key';
                        remBtn.style.color = '#ef4444';
                        remBtn.setAttribute('aria-label', 'Remove API key');
                        remBtn.innerHTML = '&times;';

                        newRow.appendChild(input);
                        newRow.appendChild(togBtn);
                        newRow.appendChild(remBtn);

                        container.appendChild(newRow);

                        const rows = container.querySelectorAll('.kst-key-row');
                        rows.forEach(function (r) {
                            const rem = r.querySelector('.kst-remove-key-btn');
                            if (rem) rem.style.display = 'inline-block';
                        });

                        input.focus();
                    });
                }

                const testBtn = document.getElementById('kst-test-api-btn');
                const testRes = document.getElementById('kst-test-api-result');
                testBtn.addEventListener('click', function () {
                    testBtn.disabled = true;
                    testBtn.innerText = 'Testing OpenRouter Pool...';
                    testRes.innerText = '';

                    const formData = new FormData();
                    formData.append('action', 'kst_test_api_ajax');
                    formData.append('security', ajaxNonce);
                    formData.append('or_model', document.getElementById('kst-or-model').value);

                    const keyInputs = document.querySelectorAll('.kst-api-key-input');
                    let foundKeys = false;
                    keyInputs.forEach(function (inp) {
                        if (inp.value.trim() !== '') {
                            formData.append('or_api_keys[]', inp.value.trim());
                            foundKeys = true;
                        }
                    });

                    fetch(ajaxurl, { method: 'POST', body: formData })
                        .then(r => r.text())
                        .then(raw => {
                            const data = parseSafeJson(raw);
                            testBtn.disabled = false;
                            testBtn.innerText = 'Test OpenRouter Connection';
                            if (data.success) {
                                testRes.style.color = '#15803d';
                                testRes.innerHTML = data.data.message;
                            } else {
                                testRes.style.color = '#b91c1c';
                                testRes.innerHTML = (data.data && data.data.message ? data.data.message : 'Test failed');
                            }
                        })
                        .catch(err => {
                            testBtn.disabled = false;
                            testBtn.innerText = 'Test OpenRouter Connection';
                            testRes.style.color = '#b91c1c';
                            testRes.innerHTML = err.message;
                        });
                });

                let abortController = null;
                let progressInterval = null;
                let currentPct = 0;
                let secondsRemaining = 18;

                const modal = document.getElementById('kst-modal');
                const bar = document.getElementById('kst-modal-bar');
                const pctLabel = document.getElementById('kst-modal-pct');
                const timerLabel = document.getElementById('kst-modal-timer');
                const desc = document.getElementById('kst-modal-desc');
                const resultBox = document.getElementById('kst-modal-result');
                const cancelBtn = document.getElementById('kst-modal-cancel');
                const closeBtn = document.getElementById('kst-modal-close');
                const title = document.getElementById('kst-modal-title');

                document.getElementById('kst-open-modal-btn').addEventListener('click', function () {
                    modal.style.display = 'flex';
                    currentPct = 0;
                    secondsRemaining = 18;
                    bar.style.width = '0%';
                    bar.style.background = 'linear-gradient(90deg, #3b82f6, #06b6d4)';
                    pctLabel.innerText = '0%';
                    timerLabel.innerText = 'Estimated time remaining: 18s';
                    timerLabel.style.display = 'inline';
                    desc.innerText = 'Scraping Telegram channel post & media...';
                    resultBox.style.display = 'none';
                    cancelBtn.style.display = 'inline-block';
                    cancelBtn.disabled = false;
                    cancelBtn.innerText = 'Cancel';
                    closeBtn.style.display = 'none';
                    title.innerText = 'AutoPilot In Progress';

                    abortController = new AbortController();

                    progressInterval = setInterval(() => {
                        if (secondsRemaining > 1) {
                            secondsRemaining--;
                            timerLabel.innerText = 'Estimated time remaining: ' + secondsRemaining + 's';
                        } else {
                            timerLabel.innerText = 'Finalizing WordPress post...';
                        }

                        if (currentPct < 90) {
                            currentPct += (currentPct < 40) ? 10 : (currentPct < 75 ? 6 : 3);
                            if (currentPct > 90) currentPct = 90;
                            bar.style.width = currentPct + '%';
                            pctLabel.innerText = currentPct + '%';

                            if (currentPct > 20 && currentPct <= 55) {
                                desc.innerText = 'Rewriting Bengali article with OpenRouter AI...';
                            } else if (currentPct > 55 && currentPct <= 80) {
                                desc.innerText = 'Downloading Telegram media & resizing to 1200x630...';
                            } else if (currentPct > 80) {
                                desc.innerText = 'Saving post & attaching Featured Thumbnail...';
                            }
                        }
                    }, 1000);

                    const formData = new FormData();
                    formData.append('action', 'kst_run_pipeline_ajax');
                    formData.append('security', ajaxNonce);

                    const selModelInput = document.getElementById('kst-or-model');
                    if (selModelInput && selModelInput.value.trim() !== '') {
                        formData.append('or_model', selModelInput.value.trim());
                    }

                    fetch(ajaxurl, {
                        method: 'POST',
                        body: formData,
                        signal: abortController.signal
                    })
                        .then(res => res.text())
                        .then(raw => {
                            const data = parseSafeJson(raw);
                            clearInterval(progressInterval);
                            timerLabel.style.display = 'none';
                            cancelBtn.style.display = 'none';

                            if (data.success && data.data.status === 'success') {
                                currentPct = 100;
                                bar.style.width = '100%';
                                pctLabel.innerText = '100%';
                                bar.style.background = '#10b981';
                                title.innerText = 'Article Published Successfully!';
                                desc.innerText = data.data.message;

                                if (data.data.published && data.data.published.length > 0) {
                                    const p = data.data.published[0];
                                    resultBox.innerHTML = '<strong>Headline:</strong> ' + p.title + '<br/><a href="' + p.link + '" target="_blank" style="display:inline-block; margin-top:8px; color:#2563eb; font-weight:600;">View Published Draft &rarr;</a>';
                                    resultBox.style.display = 'block';
                                }
                            } else if (data.success && data.data.status === 'info') {
                                currentPct = 100;
                                bar.style.width = '100%';
                                pctLabel.innerText = '100%';
                                bar.style.background = '#3b82f6';
                                title.innerText = 'All Caught Up!';
                                desc.innerText = data.data.message;
                            } else {
                                bar.style.background = '#ef4444';
                                title.innerText = 'Pipeline Stopped';
                                const msg = (data.data && data.data.message) ? data.data.message : 'Unknown response from server.';
                                desc.innerText = msg;
                            }
                            closeBtn.style.display = 'inline-block';
                        })
                        .catch(err => {
                            clearInterval(progressInterval);
                            timerLabel.style.display = 'none';
                            cancelBtn.style.display = 'none';
                            closeBtn.style.display = 'inline-block';

                            if (err.name === 'AbortError') {
                                bar.style.background = '#94a3b8';
                                title.innerText = 'Execution Canceled';
                                desc.innerText = 'Operation was stopped by user.';
                            } else {
                                bar.style.background = '#ef4444';
                                title.innerText = 'Error';
                                desc.innerText = err.message;
                            }
                        });
                });

                cancelBtn.addEventListener('click', function () {
                    if (abortController) {
                        abortController.abort();
                        cancelBtn.disabled = true;
                        cancelBtn.innerText = 'Canceling...';
                    }
                });
            })();
        </script>
        <?php
    }
}

register_activation_hook(__FILE__, ['KSTNews_AI_AutoPilot', 'on_activate']);
register_deactivation_hook(__FILE__, ['KSTNews_AI_AutoPilot', 'on_deactivate']);

new KSTNews_AI_AutoPilot();