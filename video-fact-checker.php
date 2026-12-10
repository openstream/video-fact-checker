<?php
/**
 * Plugin Name: Video Fact Checker
 * Plugin URI: https://github.com/nickweisser/video-fact-checker
 * Description: Transcribe and fact-check videos from social media
 * Version: 0.32.0
 * Author: Nick Weisser
 * Author URI: https://gravatar.com/nickweisser
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * 
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 * 
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA 02110-1301 USA
 */

if (!defined('ABSPATH')) {
    exit;
}

define('VFC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('VFC_PLUGIN_URL', plugin_dir_url(__FILE__));
// Keep in sync with the "Version:" plugin header above (single source for display).
define('VFC_VERSION', '0.32.0');
// Bump when the DB schema changes so existing installs migrate on the next load.
define('VFC_DB_VERSION', 13);

// Autoloader fallback if Composer is not installed
spl_autoload_register(function ($class) {
    static $loaded_classes = [];
    
    // Skip if we've already tried to load this class
    if (isset($loaded_classes[$class])) {
        return;
    }
    
    // Mark this class as processed
    $loaded_classes[$class] = true;
    
    $prefix = 'VideoFactChecker\\';
    $base_dir = VFC_PLUGIN_DIR . 'includes/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);
    
    // Convert camelCase to hyphenated (VideoProcessor -> video-processor)
    $class_name = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $relative_class));
    
    $file = $base_dir . 'class-' . $class_name . '.php';
    
    if (file_exists($file)) {
        require_once $file;
    }
});

// Initialize plugin
function vfc_init() {
    if (file_exists(VFC_PLUGIN_DIR . 'vendor/autoload.php')) {
        require_once VFC_PLUGIN_DIR . 'vendor/autoload.php';
    }
    
    new VideoFactChecker\Admin();
    new VideoFactChecker\Ajax();  // Initialize the new Ajax handler
    
    // Register shortcode and scripts
    add_shortcode('video_fact_checker', 'vfc_render_form');
    add_action('wp_enqueue_scripts', 'vfc_enqueue_scripts');
}
add_action('plugins_loaded', 'vfc_init');

// Shortcode render function
function vfc_render_form() {
    ob_start();
    include VFC_PLUGIN_DIR . 'templates/frontend-form.php';

    // The "Recently fact-checked" list that used to sit under the form is gone —
    // the front page is just the form again. templates/recent-checks.php and
    // CacheManager::get_recent_transcriptions() are kept: the crawler-facing
    // internal links they provided also come from the XML sitemap
    // (class-sitemap-provider.php), and the template is cheap to re-include.

    return ob_get_clean();
}

// Enqueue scripts and styles
function vfc_enqueue_scripts() {
    // Use file modification time as the asset version so browsers pick up
    // CSS/JS changes immediately instead of serving a stale cached copy.
    $css_path = VFC_PLUGIN_DIR . 'assets/css/style.css';
    $js_path  = VFC_PLUGIN_DIR . 'js/video-fact-checker.js';
    $css_ver  = file_exists($css_path) ? filemtime($css_path) : '1.0.0';
    $js_ver   = file_exists($js_path) ? filemtime($js_path) : '1.0.0';

    wp_enqueue_style(
        'video-fact-checker',
        VFC_PLUGIN_URL . 'assets/css/style.css',
        [],
        $css_ver
    );

    wp_enqueue_script(
        'video-fact-checker',
        VFC_PLUGIN_URL . 'js/video-fact-checker.js',
        ['jquery'],
        $js_ver,
        true
    );
    
    wp_localize_script('video-fact-checker', 'vfc_ajax', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('vfc_nonce')
    ]);
}
add_action('wp_enqueue_scripts', 'vfc_enqueue_scripts');

// FOUC guard: set <html data-vfc-theme> from the saved preference as early as
// possible (before the browser paints), so a manually-chosen theme doesn't flash
// the other one on load. No saved value => attribute stays unset => the CSS
// prefers-color-scheme media query decides (follow the system).
add_action('wp_head', function() {
    ?>
<script>(function(){try{var t=localStorage.getItem('vfc-theme');if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-vfc-theme',t);}}catch(e){}})();</script>
    <?php
}, 0);

/**
 * Partner links in the footer (v0.32.0). Edited in Appearance → Menus as a
 * menu assigned to the location "Footer partner links":
 *   - Navigation Label  = title ("Web hosting with an MCP server")
 *   - Description       = subtitle (enable "Description" in Screen Options)
 *   - Title Attribute   = partner name, used as the logo's alt text
 *   - CSS Classes       = vfc-logo-<file>, picks assets/img/partners/<file>.svg|png
 * Each page load shows 2 random entries; links get rel="sponsored noopener".
 */
add_action('after_setup_theme', function() {
    register_nav_menus(['vfc_partners' => __('Footer partner links', 'video-fact-checker')]);
}, 20);

function vfc_footer_partners_html($count = 2) {
    $locations = get_nav_menu_locations();
    if (empty($locations['vfc_partners'])) {
        return '';
    }
    $items = array_values(array_filter((array) wp_get_nav_menu_items($locations['vfc_partners']), function($item) {
        return (int) $item->menu_item_parent === 0 && !empty($item->url);
    }));
    if (!$items) {
        return '';
    }
    shuffle($items);
    $items = array_slice($items, 0, $count);

    $html = '<div class="vfc-partners">';
    foreach ($items as $item) {
        $logo = '';
        $slug = '';
        foreach ((array) $item->classes as $class) {
            if (preg_match('/^vfc-logo-([a-z0-9-]+)$/', (string) $class, $m)) {
                $slug = $m[1];
            }
        }
        if ($slug !== '') {
            foreach (['svg', 'png'] as $ext) {
                if (file_exists(VFC_PLUGIN_DIR . "assets/img/partners/{$slug}.{$ext}")) {
                    $alt = $item->attr_title !== '' ? $item->attr_title : ucfirst($slug);
                    $logo = '<span class="vfc-partner-logo vfc-partner-logo--' . esc_attr($slug) . '">'
                        . '<img src="' . esc_url(plugins_url("assets/img/partners/{$slug}.{$ext}", __FILE__)) . '" alt="' . esc_attr($alt) . '" loading="lazy"></span>';
                    break;
                }
            }
        }
        $html .= '<a class="vfc-partner" href="' . esc_url($item->url) . '" rel="sponsored noopener" target="_blank">'
            . $logo
            . '<span class="vfc-partner-text"><strong>' . esc_html($item->title) . '</strong>'
            . ($item->description !== '' ? '<span>' . esc_html($item->description) . '</span>' : '')
            . '</span></a>';
    }
    $html .= '</div><p class="vfc-partners-note">'
        . esc_html__('Partner links: if you sign up through one, Openstream earns a commission. It costs you nothing extra.', 'video-fact-checker')
        . '</p>';
    return $html;
}

/**
 * Footer (v0.31.0): three columns plus a small bottom bar, replacing the two
 * dot-separated text lines. Desktop:
 *
 *   VIDEO FACT CHECKER        PAGES             OPENSTREAM
 *   What the tool does.       Home              Want an AI tool like this?
 *                             Blog              [Talk to Openstream →]
 *                             How It Works
 *                             Privacy Policy
 *   ─────────────────────────────────────────────────────────────────
 *   v0.31.0 (Beta)   Analysis: <model>, knowledge until <cutoff>   Built with WordPress & Claude <model>   Dark mode
 *
 * On phones the columns stack. Everything is printed from the theme's
 * `twentysixteen_credits` hook; the rest of the theme's .site-info (site title,
 * privacy link, "Proudly powered by WordPress") is hidden via CSS, so the theme
 * itself stays untouched.
 *
 * The page links come from the menu in the theme's "Primary Menu" location
 * (Appearance → Menus, the same menu as in the header), plus the privacy page
 * from Settings → Privacy. Nothing is hard-coded.
 */
function vfc_footer_html() {
    // Pages: top-level items of the primary menu, then the privacy page.
    $links = [];
    $locations = get_nav_menu_locations();
    $menu_items = !empty($locations['primary']) ? wp_get_nav_menu_items($locations['primary']) : [];
    foreach ((array) $menu_items as $item) {
        if ((int) $item->menu_item_parent === 0) {
            $links[] = '<a href="' . esc_url($item->url) . '">' . esc_html($item->title) . '</a>';
        }
    }
    if (!$links) {
        $links[] = '<a href="' . esc_url(home_url('/')) . '">' . esc_html__('Home', 'video-fact-checker') . '</a>';
    }
    $privacy_url = function_exists('get_privacy_policy_url') ? get_privacy_policy_url() : '';
    if ($privacy_url !== '') {
        $links[] = '<a href="' . esc_url($privacy_url) . '">' . esc_html(get_the_title((int) get_option('wp_page_for_privacy_policy'))) . '</a>';
    }
    // Sitemap (Rank Math's index, rendered readable in the browser by its XSL).
    // Footer only, not in the menu, so it doesn't show up in the header.
    if (class_exists('RankMath')) {
        $links[] = '<a href="' . esc_url(home_url('/sitemap_index.xml')) . '">' . esc_html__('Sitemap', 'video-fact-checker') . '</a>';
    }
    $pages = '<ul class="vfc-footer-links"><li>' . implode('</li><li>', $links) . '</li></ul>';

    // The site's business value is leads for Openstream (AdSense was ruled out
    // on 2026-12-10). The UTM tag makes these visits visible in openstream.ch's
    // analytics.
    $contact = 'https://www.openstream.ch/kontakt?utm_source=video-fact-checker&utm_medium=referral&utm_campaign=footer';

    // Bottom bar: version (→ GitHub release tag), the OpenAI model that writes
    // the analyses, the Claude model that built the plugin (set on deploy by
    // bin/set-claude-model.sh), and the dark-mode switch.
    $version = defined('VFC_VERSION') ? VFC_VERSION : '';
    $release = 'https://github.com/openstream/video-fact-checker/releases/tag/v' . rawurlencode($version);
    $model = get_option('vfc_openai_model', 'gpt-4o-mini');
    $cutoff = VideoFactChecker\CostCalculator::cutoff_for($model);
    $claude_model = get_option('vfc_claude_model', '');
    $claude = $claude_model !== '' ? 'Claude ' . $claude_model : 'Claude';

    // Dark-mode switch: both labels are in the HTML and CSS shows the one that
    // matches the active theme (system preference or the visitor's saved choice,
    // which the server can't know). A real <button> with a moon/sun icon; the
    // click handler in video-fact-checker.js binds on .vfc-theme-toggle.
    $moon = '<svg class="vfc-theme-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z" fill="currentColor"/></svg>';
    $sun = '<svg class="vfc-theme-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><g stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></g></svg>';
    $toggle = '<button type="button" class="vfc-theme-toggle">'
        . '<span class="vfc-theme-label-dark">' . $moon . esc_html__('Dark mode', 'video-fact-checker') . '</span>'
        . '<span class="vfc-theme-label-light">' . $sun . esc_html__('Light mode', 'video-fact-checker') . '</span>'
        . '</button>';

    ob_start();
    ?>
<div class="vfc-footer">
    <div class="vfc-footer-cols">
        <div class="vfc-footer-col">
            <p class="vfc-footer-heading"><?php echo esc_html(get_bloginfo('name')); ?></p>
            <p><?php esc_html_e('AI fact checks for videos from YouTube, TikTok, Instagram, X and more. Free, no sign-up.', 'video-fact-checker'); ?></p>
        </div>
        <nav class="vfc-footer-col" aria-label="<?php esc_attr_e('Footer', 'video-fact-checker'); ?>">
            <p class="vfc-footer-heading"><?php esc_html_e('Pages', 'video-fact-checker'); ?></p>
            <?php echo $pages; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?>
        </nav>
        <?php $partners = vfc_footer_partners_html(2); ?>
        <?php if ($partners !== '') : ?>
        <div class="vfc-footer-col vfc-footer-col--partners">
            <p class="vfc-footer-heading"><?php esc_html_e('Recommended', 'video-fact-checker'); ?></p>
            <?php echo $partners; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?>
        </div>
        <?php else : ?>
        <div class="vfc-footer-col">
            <p class="vfc-footer-heading">Openstream</p>
            <p><?php esc_html_e('Want an AI tool like this for your organization?', 'video-fact-checker'); ?></p>
            <p><a class="vfc-footer-button" href="<?php echo esc_url($contact); ?>"><?php esc_html_e('Talk to Openstream', 'video-fact-checker'); ?> &rarr;</a></p>
        </div>
        <?php endif; ?>
    </div>
    <div class="vfc-footer-bottom">
        <div class="vfc-footer-meta">
            <span><a href="<?php echo esc_url($release); ?>"><?php echo esc_html(sprintf('v%s (Beta)', $version)); ?></a></span>
            <span><?php echo esc_html('Analysis: ' . $model . ($cutoff ? ', knowledge until ' . $cutoff : '')); ?></span>
            <span><?php echo 'Made by <a href="' . esc_url($contact) . '">Openstream</a> with WordPress &amp; ' . esc_html($claude); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts ?></span>
        </div>
        <span class="vfc-footer-toggle"><?php echo $toggle; // phpcs:ignore WordPress.Security.EscapeOutput -- static markup ?></span>
    </div>
</div>
    <?php
    return ob_get_clean();
}

// Print the footer from the theme's credits hook (inside .site-info, before the
// theme's own site title / privacy link / "Proudly powered by", which the CSS
// hides).
add_action('twentysixteen_credits', function() {
    echo vfc_footer_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
});

/**
 * Blog overview (posts page, v0.31.0): a compact list instead of the full posts.
 * Twenty Sixteen prints the whole post on the index, so with one post the
 * overview looked exactly like the post itself. On the posts page each entry now
 * shows title, excerpt, date and a "Read the full roundup" link; no featured
 * image, no body. The page heading "Blog" is made visible (the theme renders it
 * screen-reader-only, see CSS) and gets an intro from the Blog page's excerpt
 * (Pages → Blog → Excerpt), so it stays editable in the admin.
 */
function vfc_is_blog_index_loop() {
    return is_home() && !is_front_page() && in_the_loop() && is_main_query();
}

add_filter('the_content', function($content) {
    if (!vfc_is_blog_index_loop()) {
        return $content;
    }
    // Teaser: the theme already prints the post excerpt (entry-summary) when one
    // is set. Without one, fall back to the start of the post's own text.
    $teaser = '';
    if (!has_excerpt()) {
        $teaser = '<p class="vfc-blog-teaser">'
            . esc_html(wp_trim_words(wp_strip_all_tags(strip_shortcodes($content)), 40)) . '</p>';
    }
    return $teaser . '<p class="vfc-blog-more"><a href="' . esc_url(get_permalink()) . '">'
        . esc_html__('Read the full roundup', 'video-fact-checker') . ' &rarr;</a></p>';
}, 20);

add_filter('has_post_thumbnail', function($has) {
    return vfc_is_blog_index_loop() ? false : $has;
});

add_action('loop_start', function($query) {
    if (!is_home() || is_front_page() || !$query->is_main_query()) {
        return;
    }
    $page_id = (int) get_option('page_for_posts');
    $intro = $page_id ? trim((string) get_post_field('post_excerpt', $page_id)) : '';
    if ($intro !== '') {
        echo '<p class="vfc-blog-intro">' . esc_html($intro) . '</p>';
    }
});

/**
 * Stats graphics of the monthly roundups (v0.31.0): a transparent PNG with
 * light text, drawn for the dark theme and flush with the text column (no
 * margin). Attachments flagged with the meta `_vfc_stats_graphic` = 1 get the
 * class "vfc-stats-graphic"; the CSS inverts them in light mode, so the same
 * image works on both backgrounds. Social previews use a separate boxed version
 * (Rank Math → Social → Facebook image), since transparent images look
 * unpredictable there.
 */
add_filter('wp_get_attachment_image_attributes', function($attr, $attachment) {
    if ($attachment && get_post_meta($attachment->ID, '_vfc_stats_graphic', true)) {
        $attr['class'] = trim((isset($attr['class']) ? $attr['class'] : '') . ' vfc-stats-graphic');
    }
    return $attr;
}, 10, 2);

// Activation hook
register_activation_hook(__FILE__, function() {
    global $wpdb;
    
    // Create/upgrade the fact check cache table (includes cost columns).
    VideoFactChecker\CacheManager::ensure_schema();
    VideoFactChecker\UsageLog::ensure_schema();
    update_option('vfc_db_version', VFC_DB_VERSION);
    VideoFactChecker\PrivateStorage::migrate_legacy_files();

    // Create upload directory
    $upload_dir = wp_upload_dir();
    $vfc_dir = $upload_dir['basedir'] . '/video-fact-checker';
    if (!file_exists($vfc_dir)) {
        wp_mkdir_p($vfc_dir);
    }

    // Add rewrite rules
    vfc_add_rewrite_rules();

    // Flush rewrite rules
    flush_rewrite_rules();

    // Schedule the daily log email (roughly 03:00 site time on first run).
    if (!wp_next_scheduled('vfc_daily_log_email')) {
        $first = strtotime('tomorrow 03:00');
        wp_schedule_event($first ?: time() + DAY_IN_SECONDS, 'daily', 'vfc_daily_log_email');
    }

    // Schedule the weekly OpenAI-model watcher (Mondays ~04:00 site time).
    if (!wp_next_scheduled('vfc_weekly_model_check')) {
        $first = strtotime('next monday 04:00');
        wp_schedule_event($first ?: time() + WEEK_IN_SECONDS, 'weekly', 'vfc_weekly_model_check');
    }

    // Hourly check that the proxy still reaches YouTube.
    if (!wp_next_scheduled('vfc_hourly_proxy_check')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'vfc_hourly_proxy_check');
    }
});

// Also flush rules on deactivation
register_deactivation_hook(__FILE__, function() {
    flush_rewrite_rules();

    // Remove the scheduled daily log email.
    $timestamp = wp_next_scheduled('vfc_daily_log_email');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'vfc_daily_log_email');
    }

    // Remove the scheduled weekly model check.
    $model_ts = wp_next_scheduled('vfc_weekly_model_check');
    if ($model_ts) {
        wp_unschedule_event($model_ts, 'vfc_weekly_model_check');
    }

    wp_clear_scheduled_hook('vfc_hourly_proxy_check');
});

// Daily cron: run the health-check smoke test, check the Decodo proxy and the
// budget, then rotate the log (and mail yesterday's when no Slack webhook is set). Health check runs first so any failure lands in the same day's log.
add_action('vfc_daily_log_email', function() {
    try {
        (new VideoFactChecker\HealthCheck())->run();
    } catch (\Throwable $e) {
        // Never let the smoke test break the rest of the daily job.
        (new VideoFactChecker\Logger())->log("Health check threw: " . $e->getMessage(), 'error');
    }
    try {
        (new VideoFactChecker\DecodoMonitor())->run();
    } catch (\Throwable $e) {
        (new VideoFactChecker\Logger())->log("Decodo monitor threw: " . $e->getMessage(), 'error');
    }
    $notifier = new VideoFactChecker\Notifier();
    $notifier->check_daily_budget();
    $notifier->send_daily_log();
});

// Weekly cron: model status check (new / unpriced OpenAI models, cheaper-or-equal model with a newer cutoff) → Slack.
add_action('vfc_weekly_model_check', function() {
    try {
        (new VideoFactChecker\ModelWatcher())->check();
    } catch (\Throwable $e) {
        (new VideoFactChecker\Logger())->log("Model watcher threw: " . $e->getMessage(), 'error');
    }
});

// Hourly cron: can the Decodo proxy reach YouTube? (Slack after 2 failures in a row.)
add_action('vfc_hourly_proxy_check', function() {
    try {
        (new VideoFactChecker\DecodoMonitor())->probe_youtube();
    } catch (\Throwable $e) {
        (new VideoFactChecker\Logger())->log("Decodo YouTube probe threw: " . $e->getMessage(), 'error');
    }
});

// Safety net: if the plugin was updated (not reactivated) and the events aren't
// scheduled yet, schedule them on a normal request.
add_action('init', function() {
    if (!wp_next_scheduled('vfc_daily_log_email')) {
        $first = strtotime('tomorrow 03:00');
        wp_schedule_event($first ?: time() + DAY_IN_SECONDS, 'daily', 'vfc_daily_log_email');
    }
    if (!wp_next_scheduled('vfc_weekly_model_check')) {
        $first = strtotime('next monday 04:00');
        wp_schedule_event($first ?: time() + WEEK_IN_SECONDS, 'weekly', 'vfc_weekly_model_check');
    }
    if (!wp_next_scheduled('vfc_hourly_proxy_check')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'vfc_hourly_proxy_check');
    }
});

// DB migration on update: if the plugin was updated (not reactivated), bring the
// schema up to date once when the stored version is behind the code's version.
add_action('init', function() {
    if ((int) get_option('vfc_db_version', 0) < VFC_DB_VERSION) {
        VideoFactChecker\CacheManager::ensure_schema();
        // v13 (0.30.0): usage events for the monthly roundup.
        VideoFactChecker\UsageLog::ensure_schema();
        update_option('vfc_db_version', VFC_DB_VERSION);

        // v12 (0.27.0): move the log (+ .log.1), cookies.txt and temp/ out of
        // their public places into the private folder (GitHub AI Scan #2, #5).
        VideoFactChecker\PrivateStorage::migrate_legacy_files();

        // One-off: estimate costs for historical rows once, after the cost columns
        // exist. Idempotent (only touches rows without total_cost) and guarded by a
        // flag so it never re-runs.
        if (!get_option('vfc_costs_backfilled')) {
            (new VideoFactChecker\CacheManager())->backfill_estimated_costs();
            update_option('vfc_costs_backfilled', 1);
        }

        // One-off: replace coarse youtube/other platform values with real platform
        // names (tiktok, instagram, …) detected from each row's URL.
        if (!get_option('vfc_platforms_redetected')) {
            (new VideoFactChecker\CacheManager())->redetect_platforms();
            update_option('vfc_platforms_redetected', 1);
        }

        // One-off: strip tracking params from stored URLs and recompute hashes so
        // future lookups hit the cache regardless of share/tracking query strings.
        if (!get_option('vfc_urls_normalized')) {
            (new VideoFactChecker\CacheManager())->normalize_stored_urls();
            update_option('vfc_urls_normalized', 1);
        }

        // One-off: the per-user daily rate limits were removed (costs are low even
        // for YouTube). Delete the leftover per-user/per-day counter options that the
        // old RateLimiter wrote (keys like vfc_rl_youtube_YYYYMMDD_<user>), which are
        // date-scoped and never self-delete otherwise.
        if (!get_option('vfc_rate_limit_options_purged')) {
            global $wpdb;
            $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'vfc_rl\\_%'");
            update_option('vfc_rate_limit_options_purged', 1);
        }
    }
});

// Add these new functions
function vfc_shared_result($atts) {
    $url_id = isset($atts['url_id']) ? sanitize_text_field($atts['url_id']) : '';
    if (!$url_id) {
        return '<p>Invalid fact check URL.</p>';
    }

    $cache_manager = new VideoFactChecker\CacheManager();
    $result = $cache_manager->get_by_short_url($url_id);

    if (!$result) {
        return '<p>Fact check not found.</p>';
    }

    ob_start();
    include VFC_PLUGIN_DIR . 'templates/shared-result.php';
    return ob_get_clean();
}
add_shortcode('video_fact_checker_result', 'vfc_shared_result');

/**
 * Render the shared-result template from a result object (stdClass or array),
 * so the inline result shown right after a fact-check is IDENTICAL to the
 * /share/ page — same table of contents, same transcript-at-the-end layout.
 * One rendering source, no JS/PHP duplication.
 */
function vfc_render_result_html($result) {
    if (is_array($result)) {
        $result = (object) $result;
    }
    if (!is_object($result) || empty($result->analysis)) {
        return '';
    }
    ob_start();
    include VFC_PLUGIN_DIR . 'templates/shared-result.php';
    return ob_get_clean();
}

function vfc_add_rewrite_rules() {
    add_rewrite_rule(
        'share/([A-Za-z0-9]+)/?$',
        'index.php?vfc_short_url=$matches[1]',
        'top'
    );
}
add_action('init', 'vfc_add_rewrite_rules');

function vfc_add_query_vars($vars) {
    $vars[] = 'vfc_short_url';
    return $vars;
}
add_filter('query_vars', 'vfc_add_query_vars');

/**
 * Permanent (301) redirects between share codes. Used when a fact-check was
 * regenerated under a new short URL (e.g. an old result in the wrong language)
 * and we want existing links + search engines to follow to the correct one.
 * Map: old short code => new short code.
 */
function vfc_share_redirects() {
    return [
        // Regenerated to fix a wrong-language analysis (EN video → DE analysis).
        'bdWIuG' => 'ZTwg4N', // CAR-T cell therapy (Instagram)
    ];
}

function vfc_template_redirect() {
    $short_url = get_query_var('vfc_short_url');
    if ($short_url) {
        // 301 old → new share codes before doing anything else.
        $redirects = vfc_share_redirects();
        if (isset($redirects[$short_url])) {
            wp_safe_redirect(home_url('/share/' . $redirects[$short_url] . '/'), 301);
            exit;
        }

        $logger = new VideoFactChecker\Logger();

        // Look the result up first. An unknown/deleted code must serve a real 404
        // (so search engines deindex it), not a 200 "not found" page. vfc_short_url
        // is a public query var (?vfc_short_url=…), so anything that isn't a short
        // code shape is a 404 straight away and never reaches the log (GitHub AI Scan #21).
        $valid_code = is_string($short_url) && preg_match('/^[A-Za-z0-9_]{1,32}$/', $short_url) === 1;
        $vfc_meta_result = $valid_code ? (new VideoFactChecker\CacheManager())->get_by_short_url($short_url) : null;
        if (!$vfc_meta_result) {
            if ($valid_code) {
                $logger->log("Share URL not found, serving 404: '" . $short_url . "'");
            }
            global $wp_query;
            status_header(404);
            nocache_headers();
            if ($wp_query instanceof \WP_Query) {
                $wp_query->set_404();
            }
            require get_query_template('404');
            exit;
        }

        // This is a real, resolvable page — serve 200, not the default 404 that the
        // (unmatched) main query would otherwise imply, and give it a proper title.
        status_header(200);
        global $wp_query;
        if ($wp_query instanceof \WP_Query) {
            $wp_query->is_404 = false;
            // The /share/ route matches no posts, so WordPress treats it as the
            // blog index (is_home): the body got the "blog" class and the menu
            // marked "Blog" as current. A share page is its own thing.
            $wp_query->is_home = false;
        }
        add_filter('body_class', function($classes) {
            $classes = array_diff($classes, ['blog', 'hfeed']);
            $classes[] = 'vfc-share-page';
            return $classes;
        });
        // WordPress marks the posts page ("Blog") as current_page_parent for
        // anything that isn't a page; a share page doesn't belong to the blog.
        add_filter('nav_menu_css_class', function($classes) {
            return array_values(array_diff((array) $classes, ['current_page_parent', 'current-menu-parent']));
        });
        add_filter('pre_get_document_title', function() {
            return 'Video Fact Check Results · ' . get_bloginfo('name');
        });

        vfc_emit_share_meta_tags($vfc_meta_result, home_url('/share/' . $short_url . '/'));

        // Count human views (bots, admins and HEAD requests are skipped).
        VideoFactChecker\UsageLog::record_share_view(
            $short_url,
            isset($vfc_meta_result->platform) ? (string) $vfc_meta_result->platform : ''
        );

        // Load the shared result
        $content = do_shortcode("[video_fact_checker_result url_id='" . esc_attr($short_url) . "']");

        // Render inside the site theme (header nav + footer credit).
        require plugin_dir_path(__FILE__) . 'templates/shared-page.php';
        exit;
    }
}
add_action('template_redirect', 'vfc_template_redirect');

/**
 * Register the fact-check share pages as a sub-sitemap inside Rank Math's
 * /sitemap_index.xml. Guarded so it only runs when Rank Math's sitemap provider
 * interface is available (referencing it otherwise would fatal on class load).
 */
add_filter('rank_math/sitemap/providers', function ($providers) {
    if (interface_exists('\\RankMath\\Sitemap\\Providers\\Provider')) {
        $providers[] = new VideoFactChecker\SitemapProvider();
    }
    return $providers;
});

/**
 * Feed the share page's title + descriptions to the SEO/meta layer.
 *
 * The /share/ route resolves to no WP post, so an SEO plugin would otherwise
 * emit a generic site-wide description. Rank Math is active here; we hook its
 * filters so tags render once, with no duplicates. If Rank Math is absent we
 * echo the tags ourselves on wp_head.
 *
 * Two descriptions, on purpose:
 *  - SEO (<meta name="description">, ≤160): derived from the analysis text —
 *    a fuller, informative snippet reads better in Google results.
 *  - Social (og:/twitter:description, ≤120): the short model-written
 *    meta_description, so messengers show it in full without truncating.
 */
function vfc_emit_share_meta_tags($result, $canonical_url) {
    $descriptor = \VideoFactChecker\PlatformIcon::describe(
        isset($result->video_title) ? $result->video_title : '',
        isset($result->analysis) ? $result->analysis : '',
        90
    );
    $title = ($descriptor !== '')
        ? ('Fact check: ' . $descriptor)
        : 'Video Fact Check Results';

    // Set <html lang> to the content's language (SEO + accessibility) instead of
    // the site default. Prefer the stored language; else detect it from the
    // analysis (or transcript) for rows saved before we recorded it.
    $lang = isset($result->lang) ? strtolower(substr((string) $result->lang, 0, 5)) : '';
    if ($lang === '') {
        $lang = \VideoFactChecker\FactChecker::detect_language(
            (string) ($result->analysis ?? '') . ' ' . (string) ($result->transcription ?? '')
        );
    }
    if ($lang !== '') {
        add_filter('language_attributes', function ($output) use ($lang) {
            // Replace the lang="…" attribute; leave dir/other attrs intact.
            if (preg_match('/lang=/i', $output)) {
                return preg_replace('/lang="[^"]*"/i', 'lang="' . esc_attr($lang) . '"', $output);
            }
            return $output . ' lang="' . esc_attr($lang) . '"';
        });
    }

    // Clean, plain-text rendering of the analysis (used for the SEO description
    // and as the fallback social description). Repairs the legacy "&039;"
    // entity corruption and decodes entities before measuring length.
    $analysis_text = wp_strip_all_tags((string) ($result->analysis ?? ''));
    $analysis_text = preg_replace('/&(\d+);/', '&#$1;', $analysis_text);
    $analysis_text = html_entity_decode($analysis_text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $analysis_text = trim(preg_replace('/\s+/u', ' ', $analysis_text));

    // Social: the short model summary, else the analysis text — both trimmed to
    // the short social length.
    $social_source = isset($result->meta_description) ? trim((string) $result->meta_description) : '';
    if ($social_source === '') {
        $social_source = $analysis_text;
    }
    $social_desc = \VideoFactChecker\FactChecker::truncate_meta(
        $social_source, \VideoFactChecker\FactChecker::META_MAX_LEN
    );

    // SEO: the longer, analysis-derived description (falls back to the social
    // text if there's no analysis for some reason).
    $seo_source = $analysis_text !== '' ? $analysis_text : $social_source;
    $seo_desc = \VideoFactChecker\FactChecker::truncate_meta(
        $seo_source, \VideoFactChecker\FactChecker::SEO_MAX_LEN
    );

    // Preferred path: let the SEO plugin render the tags from our values.
    // frontend/description feeds <meta name="description"> (SEO); the per-network
    // og_description / twitter_description filters override just the social tags.
    if (defined('RANK_MATH_VERSION') || class_exists('RankMath\\Helper')) {
        add_filter('rank_math/frontend/title', function () use ($title) { return $title; });
        add_filter('rank_math/frontend/description', function () use ($seo_desc) { return $seo_desc; });
        add_filter('rank_math/opengraph/type', function () { return 'article'; });
        add_filter('rank_math/opengraph/facebook/og_description', function () use ($social_desc) { return $social_desc; });
        add_filter('rank_math/opengraph/twitter/twitter_description', function () use ($social_desc) { return $social_desc; });
        return;
    }

    // Fallback: no SEO plugin — emit the tags directly (SEO desc on the meta
    // description, social desc on og:/twitter:).
    add_action('wp_head', function () use ($title, $seo_desc, $social_desc, $canonical_url) {
        $out  = '<meta name="description" content="' . esc_attr($seo_desc) . '">' . "\n";
        $out .= '<meta property="og:type" content="article">' . "\n";
        $out .= '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
        $out .= '<meta property="og:description" content="' . esc_attr($social_desc) . '">' . "\n";
        $out .= '<meta property="og:url" content="' . esc_url($canonical_url) . '">' . "\n";
        $out .= '<meta name="twitter:card" content="summary">' . "\n";
        $out .= '<meta name="twitter:title" content="' . esc_attr($title) . '">' . "\n";
        $out .= '<meta name="twitter:description" content="' . esc_attr($social_desc) . '">' . "\n";
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value above is esc_attr/esc_url'd
    }, 1);
}

// Add shortcode handler if it doesn't exist
function vfc_shared_result_shortcode($atts) {
    $logger = new VideoFactChecker\Logger();
    
    $url_id = isset($atts['url_id']) ? trim($atts['url_id']) : '';
    $logger->log("Processing shortcode for URL ID: '" . $url_id . "'");
    
    if (!$url_id) {
        $logger->log("No URL ID provided");
        return '<p>Invalid fact check URL.</p>';
    }

    try {
        $cache_manager = new VideoFactChecker\CacheManager();
        $result = $cache_manager->get_by_short_url($url_id);

        if (!$result) {
            $logger->log("No result found for URL ID: '" . $url_id . "'");
            return '<p>Fact check not found.</p>';
        }

        $logger->log("Found result, rendering template");
        ob_start();
        include plugin_dir_path(__FILE__) . 'templates/shared-result.php';
        return ob_get_clean();
        
    } catch (\Exception $e) {
        $logger->log("Error processing shortcode: " . $e->getMessage());
        return '<p>Error retrieving fact check results.</p>';
    }
}
add_shortcode('video_fact_checker_result', 'vfc_shared_result_shortcode');