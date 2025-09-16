<?php
/**
 * Plugin Name: Multi RSS Importer
 * Description: 複数のRSS/Atomフィードを定期取得してWordPressに自動投稿。PR TIMESの index.rdf を含む一般的なフィードに対応。
 * Version: 2.0.0
 * Author: 全国企業データベース
 * Text Domain: https://tsujigawa.com/
 */

if (!defined('ABSPATH')) exit;

class Multi_RSS_Importer {
    const OPT_KEY = 'prtimes_rss_importer_options';
    const CRON_HOOK = 'prtimes_rss_importer_cron';
    const NONCE_KEY = 'prtimes_rss_importer_nonce';
    const META_GUID = '_rssimport_guid';
    const META_SOURCE = '_rssimport_source_url';
    const META_FEEDURL = '_rssimport_feed_url';

    public function __construct() {
        add_action('plugins_loaded', [$this, 'maybe_set_defaults']);

        // Admin
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);

        // Lifecycle
        register_activation_hook(__FILE__, [$this, 'on_activate']);
        register_deactivation_hook(__FILE__, [$this, 'on_deactivate']);
        register_uninstall_hook(__FILE__, ['Multi_RSS_Importer', 'on_uninstall']);

        // Cron
        add_filter('cron_schedules', [$this, 'add_cron_schedules']);
        add_action(self::CRON_HOOK, [$this, 'run_import']);

        // Manual run
        add_action('admin_post_prtimes_rss_import_now', [$this, 'handle_manual_import']);

        // WP-CLI
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('rssimport import', [$this, 'cli_import']);
        }
    }

    public function maybe_set_defaults() {
        $opt = get_option(self::OPT_KEY);
        if (!$opt) {
            $opt = [
                // 複数行に1URL
                'feed_urls'     => "https://prtimes.jp/index.rdf",
                'post_status'   => 'publish',
                'category_id'   => 0,
                'author_id'     => get_current_user_id(),
                'per_run_total' => 30,   // 全フィード合計で今回取り込む上限
                'per_feed_cap'  => 20,   // フィードごとの取得上限（内部キュー用）
                'use_thumb'     => 1,
                'append_source' => 1,
                'cron_schedule' => 'hourly',
            ];
            add_option(self::OPT_KEY, $opt);
        }
    }

    public function add_cron_schedules($schedules) {
        if (!isset($schedules['every_15_minutes'])) {
            $schedules['every_15_minutes'] = [
                'interval' => 15 * 60,
                'display'  => __('Every 15 Minutes', 'prtimes-rss-importer'),
            ];
        }
        return $schedules;
    }

    public function on_activate() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            $opt = get_option(self::OPT_KEY);
            $recurrence = $opt['cron_schedule'] ?? 'hourly';
            if (!in_array($recurrence, ['every_15_minutes','hourly','twicedaily','daily'], true)) {
                $recurrence = 'hourly';
            }
            wp_schedule_event(time() + 60, $recurrence, self::CRON_HOOK);
        }
    }

    public function on_deactivate() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) wp_unschedule_event($timestamp, self::CRON_HOOK);
    }

    public static function on_uninstall() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) wp_unschedule_event($timestamp, self::CRON_HOOK);
        // 設定は残しておく。完全削除したい場合は以下を有効に。
        // delete_option(self::OPT_KEY);
    }

    public function admin_menu() {
        add_options_page(
            'Multi RSS Importer',
            'Multi RSS Importer',
            'manage_options',
            'prtimes-rss-importer',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting(self::OPT_KEY, self::OPT_KEY, [$this, 'sanitize_options']);

        add_settings_section('prtimes_main', __('Main Settings', 'prtimes-rss-importer'), function(){}, self::OPT_KEY);

        add_settings_field('feed_urls', 'Feed URLs (one per line)', [$this, 'field_feed_urls'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('post_status', 'Post Status', [$this, 'field_post_status'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('category_id', 'Category', [$this, 'field_category'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('author_id', 'Author', [$this, 'field_author'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('per_run_total', 'Import Limit (total per run)', [$this, 'field_per_run_total'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('per_feed_cap', 'Per-Feed Fetch Cap', [$this, 'field_per_feed_cap'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('use_thumb', 'Featured Image', [$this, 'field_use_thumb'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('append_source', 'Append Source Link', [$this, 'field_append_source'], self::OPT_KEY, 'prtimes_main');
        add_settings_field('cron_schedule', 'Cron Schedule', [$this, 'field_cron_schedule'], self::OPT_KEY, 'prtimes_main');
    }

    public function sanitize_options($input) {
        $out = [];
        // 旧オプションとの後方互換：feed_urlが来たらfeed_urlsに織り込み
        $raw_urls = $input['feed_urls'] ?? '';
        if (empty($raw_urls) && !empty($input['feed_url'])) {
            $raw_urls = $input['feed_url'];
        }
        $urls = array_filter(array_map('trim', preg_split('/\R+/', (string)$raw_urls)));
        // URLバリデーション
        $urls = array_values(array_unique(array_filter($urls, function ($u) {
            return (bool) filter_var($u, FILTER_VALIDATE_URL);
        })));
        if (empty($urls)) {
            $urls = ['https://prtimes.jp/index.rdf'];
        }
        $out['feed_urls']      = implode("\n", $urls);
        $out['post_status']    = in_array($input['post_status'] ?? 'publish', ['publish','draft','pending','private'], true) ? $input['post_status'] : 'publish';
        $out['category_id']    = absint($input['category_id'] ?? 0);
        $out['author_id']      = absint($input['author_id'] ?? get_current_user_id());
        $out['per_run_total']  = max(1, min(200, absint($input['per_run_total'] ?? 30)));
        $out['per_feed_cap']   = max(1, min(100, absint($input['per_feed_cap'] ?? 20)));
        $out['use_thumb']      = !empty($input['use_thumb']) ? 1 : 0;
        $out['append_source']  = !empty($input['append_source']) ? 1 : 0;
        $out['cron_schedule']  = in_array($input['cron_schedule'] ?? 'hourly', ['every_15_minutes','hourly','twicedaily','daily'], true) ? $input['cron_schedule'] : 'hourly';

        $this->reschedule_cron($out['cron_schedule']);
        return $out;
    }

    private function reschedule_cron($recurrence) {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) wp_unschedule_event($timestamp, self::CRON_HOOK);
        wp_schedule_event(time() + 60, $recurrence, self::CRON_HOOK);
    }

    // ==== Admin UI ====

    public function render_settings_page() {
        if (!current_user_can('manage_options')) return;
        $opt = get_option(self::OPT_KEY);
        ?>
        <div class="wrap">
            <h1>Multi RSS Importer</h1>
            <form method="post" action="options.php">
                <?php
                    settings_fields(self::OPT_KEY);
                    do_settings_sections(self::OPT_KEY);
                    submit_button();
                ?>
            </form>

            <hr>
            <h2><?php esc_html_e('Manual Import', 'prtimes-rss-importer'); ?></h2>
            <p><?php esc_html_e('Click to fetch from all feeds and import now.', 'prtimes-rss-importer'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE_KEY); ?>
                <input type="hidden" name="action" value="prtimes_rss_import_now">
                <?php submit_button(__('Run Import Now', 'prtimes-rss-importer'), 'secondary'); ?>
            </form>
        </div>
        <?php
    }

    public function field_feed_urls() {
        $opt = get_option(self::OPT_KEY);
        $val = $opt['feed_urls'] ?? "https://prtimes.jp/index.rdf";
        printf('<textarea name="%s[feed_urls]" rows="8" class="large-text" placeholder="1行に1つのURL">%s</textarea>',
            esc_attr(self::OPT_KEY),
            esc_textarea($val)
        );
        echo '<p class="description">例: https://prtimes.jp/index.rdf（複数行対応）</p>';
    }

    public function field_post_status() {
        $opt = get_option(self::OPT_KEY);
        $current = $opt['post_status'] ?? 'publish';
        $choices = ['publish'=>'Publish','draft'=>'Draft','pending'=>'Pending','private'=>'Private'];
        echo '<select name="'.esc_attr(self::OPT_KEY).'[post_status]">';
        foreach ($choices as $val=>$label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($val), selected($current, $val, false), esc_html($label));
        }
        echo '</select>';
    }

    public function field_category() {
        $opt = get_option(self::OPT_KEY);
        wp_dropdown_categories([
            'show_option_all' => __('— No specific category —','prtimes-rss-importer'),
            'name'            => self::OPT_KEY.'[category_id]',
            'selected'        => $opt['category_id'] ?? 0,
            'hide_empty'      => 0,
        ]);
    }

    public function field_author() {
        $opt = get_option(self::OPT_KEY);
        wp_dropdown_users([
            'name'     => self::OPT_KEY.'[author_id]',
            'selected' => $opt['author_id'] ?? get_current_user_id(),
            'who'      => 'authors',
        ]);
    }

    public function field_per_run_total() {
        $opt = get_option(self::OPT_KEY);
        printf('<input type="number" min="1" max="200" name="%s[per_run_total]" value="%d" class="small-text"> 件',
            esc_attr(self::OPT_KEY),
            intval($opt['per_run_total'] ?? 30)
        );
        echo '<p class="description">今回の実行で、全フィード合計で取り込む件数の上限です。</p>';
    }

    public function field_per_feed_cap() {
        $opt = get_option(self::OPT_KEY);
        printf('<input type="number" min="1" max="100" name="%s[per_feed_cap]" value="%d" class="small-text"> 件/フィード',
            esc_attr(self::OPT_KEY),
            intval($opt['per_feed_cap'] ?? 20)
        );
        echo '<p class="description">各フィードから仮取得する上限。全体は上の合計上限で最終制御します。</p>';
    }

    public function field_use_thumb() {
        $opt = get_option(self::OPT_KEY);
        printf('<label><input type="checkbox" name="%s[use_thumb]" value="1" %s> %s</label>',
            esc_attr(self::OPT_KEY),
            checked(!empty($opt['use_thumb']), true, false),
            esc_html__('Try to set featured image (if found in feed)', 'prtimes-rss-importer')
        );
    }

    public function field_append_source() {
        $opt = get_option(self::OPT_KEY);
        printf('<label><input type="checkbox" name="%s[append_source]" value="1" %s> %s</label>',
            esc_attr(self::OPT_KEY),
            checked(!empty($opt['append_source']), true, false),
            esc_html__('Append “Source” link to content', 'prtimes-rss-importer')
        );
    }

    public function field_cron_schedule() {
        $opt = get_option(self::OPT_KEY);
        $current = $opt['cron_schedule'] ?? 'hourly';
        $choices = [
            'every_15_minutes' => 'Every 15 Minutes',
            'hourly'           => 'Hourly',
            'twicedaily'       => 'Twice Daily',
            'daily'            => 'Daily',
        ];
        echo '<select name="'.esc_attr(self::OPT_KEY).'[cron_schedule]">';
        foreach ($choices as $val=>$label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($val), selected($current, $val, false), esc_html($label));
        }
        echo '</select>';
    }

    // ===== Manual run handler =====

    public function handle_manual_import() {
        if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
        check_admin_referer(self::NONCE_KEY);
        $result = $this->run_import();
        $redirect = add_query_arg([
            'page' => 'prtimes-rss-importer',
            'imported' => $result['imported'] ?? 0,
            'skipped'  => $result['skipped'] ?? 0,
            'errors'   => $result['errors'] ?? 0,
        ], admin_url('options-general.php'));
        wp_safe_redirect($redirect);
        exit;
    }

    // ===== Import core =====

    public function run_import() {
        $opt = get_option(self::OPT_KEY);
        $urls_text   = $opt['feed_urls'] ?? "https://prtimes.jp/index.rdf";
        $feed_urls   = array_filter(array_map('trim', preg_split('/\R+/', (string)$urls_text)));
        $feed_urls   = array_values(array_unique(array_filter($feed_urls, function($u){ return filter_var($u, FILTER_VALIDATE_URL); })));

        $per_run_total = max(1, min(200, intval($opt['per_run_total'] ?? 30)));
        $per_feed_cap  = max(1, min(100, intval($opt['per_feed_cap'] ?? 20)));

        $post_status = $opt['post_status'] ?? 'publish';
        $category_id = intval($opt['category_id'] ?? 0);
        $author_id   = intval($opt['author_id'] ?? get_current_user_id());
        $use_thumb   = !empty($opt['use_thumb']);
        $append_src  = !empty($opt['append_source']);

        if (!function_exists('fetch_feed')) {
            require_once ABSPATH . WPINC . '/feed.php';
        }

        $queue = []; // 全フィードのアイテムをまとめる
        foreach ($feed_urls as $url) {
            $feed = fetch_feed($url);
            if (is_wp_error($feed)) {
                error_log('[Multi RSS Importer] Feed error: ' . $url . ' / ' . $feed->get_error_message());
                continue;
            }
            $cnt = $feed->get_item_quantity($per_feed_cap);
            $items = $feed->get_items(0, $cnt);
            foreach ($items as $it) {
                $queue[] = [
                    'feed_url' => $url,
                    'item'     => $it,
                    'ts'       => $it->get_date('U') ?: time(),
                ];
            }
            // メモリ開放
            $feed->__destruct();
            unset($feed);
        }

        // 日付降順でソート（新しい順）
        usort($queue, function($a, $b){
            return $b['ts'] <=> $a['ts'];
        });

        $imported = 0; $skipped = 0; $errors = 0;

        foreach ($queue as $row) {
            if ($imported >= $per_run_total) break;

            $item = $row['item'];
            $feed_url = $row['feed_url'];

            try {
                $guid    = $item->get_id();
                $link    = $item->get_link();
                $title   = wp_strip_all_tags($item->get_title(), true);
                $date_ts = $item->get_date('U') ?: time();
                $content = $item->get_content();
                if (empty($content)) $content = $item->get_description();

                // 重複判定（GUID/リンク）
                if ($this->exists_by_meta(self::META_GUID, $guid) || $this->exists_by_meta(self::META_SOURCE, esc_url_raw($link))) {
                    $skipped++;
                    continue;
                }

                $postarr = [
                    'post_title'   => $title ?: '(No title)',
                    'post_content' => $this->build_content($content, $link, $append_src, $feed_url),
                    'post_status'  => $post_status,
                    'post_author'  => $author_id,
                    'post_date'    => get_date_from_gmt(gmdate('Y-m-d H:i:s', $date_ts)),
                ];

                $post_id = wp_insert_post($postarr, true);
                if (is_wp_error($post_id)) {
                    $errors++;
                    continue;
                }

                if ($category_id > 0) {
                    wp_set_post_categories($post_id, [$category_id], false);
                }

                if (!empty($guid)) {
                    update_post_meta($post_id, self::META_GUID, sanitize_text_field($guid));
                }
                if (!empty($link)) {
                    update_post_meta($post_id, self::META_SOURCE, esc_url_raw($link));
                }
                update_post_meta($post_id, self::META_FEEDURL, esc_url_raw($feed_url));

                if ($use_thumb) {
                    $image_url = $this->extract_image_url($item, $content);
                    if ($image_url) {
                        $this->set_featured_image($post_id, $image_url);
                    }
                }

                $imported++;
            } catch (\Throwable $e) {
                $errors++;
                error_log('[Multi RSS Importer] Item error: '.$e->getMessage());
            }
        }

        return compact('imported','skipped','errors');
    }

    private function build_content($content, $source_link, $append_src, $feed_url) {
        $content = wp_kses_post($content);
        if ($append_src) {
            $srcs = [];
            if (!empty($source_link)) {
                $srcs[] = sprintf('<a href="%s" target="_blank" rel="noopener">Source</a>', esc_url($source_link));
            }
            if (!empty($feed_url)) {
                $srcs[] = sprintf('<a href="%s" target="_blank" rel="noopener">Feed</a>', esc_url($feed_url));
            }
            if (!empty($srcs)) {
                $content .= "\n\n<p><em>" . implode(' / ', $srcs) . "</em></p>";
            }
        }
        return $content;
    }

    private function exists_by_meta($meta_key, $value) {
        if (empty($value)) return false;
        global $wpdb;
        $post_id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value=%s LIMIT 1",
            $meta_key, $value
        ));
        return !empty($post_id);
    }

    private function extract_image_url($item, $content_html) {
        // enclosure
        $enclosure = method_exists($item, 'get_enclosure') ? $item->get_enclosure() : null;
        if ($enclosure && $enclosure->get_link()) {
            $url = esc_url_raw($enclosure->get_link());
            if ($this->looks_like_image($url)) return $url;
        }
        // media:thumbnail
        if (method_exists($item, 'get_thumbnail')) {
            $thumb = $item->get_thumbnail();
            if ($thumb && $this->looks_like_image($thumb)) return esc_url_raw($thumb);
        }
        // <img src="">
        if (!empty($content_html)) {
            if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $content_html, $m)) {
                $url = esc_url_raw(html_entity_decode($m[1], ENT_QUOTES));
                if ($this->looks_like_image($url)) return $url;
            }
        }
        return null;
    }

    private function looks_like_image($url) {
        $path = parse_url($url, PHP_URL_PATH) ?? '';
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg','jpeg','png','gif','webp','bmp','svg'], true)) return true;
        // 拡張子なしでも画像の場合があるので軽くMIME推定（HEADは行わず簡易判定）
        return (bool) preg_match('/\.(jpe?g|png|gif|webp|bmp|svg)(\?|#|$)/i', $url);
    }

    private function set_featured_image($post_id, $image_url) {
        if (empty($image_url)) return;
        if (get_post_thumbnail_id($post_id)) return;

        if (!function_exists('media_sideload_image')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $att_id = media_sideload_image($image_url, $post_id, null, 'id');
        if (!is_wp_error($att_id)) {
            set_post_thumbnail($post_id, intval($att_id));
        }
    }

    // WP-CLI
    public function cli_import() {
        $res = $this->run_import();
        \WP_CLI::success(sprintf('Imported: %d, Skipped: %d, Errors: %d', $res['imported'], $res['skipped'], $res['errors']));
    }
}

new Multi_RSS_Importer();
