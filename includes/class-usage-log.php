<?php
namespace VideoFactChecker;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Durable usage events for the monthly roundup (DB version 13, v0.30.0).
 *
 * The cache table only holds fresh checks, and the text log is rotated daily.
 * Cache hits, declines, errors and share-page views were therefore lost. This
 * table keeps one row per event, forever (it stays small: a few thousand rows a
 * month at most).
 *
 * Privacy: no IP address, no user agent and no video URL are stored. A row has
 * only the event type, the platform, the visitor's country, the share code (which
 * points to the public result) and a short reason or referrer domain.
 *
 * Events:
 *   fresh        new fact check, stored in the cache   (short_url)
 *   cache_hit    video was already checked             (short_url)
 *   declined     preflight: YouTube video too long     (detail = reason)
 *   too_long     run stopped: over the length limit
 *   no_speech    run stopped: music or silence
 *   rate_limited BotGuard limit reached
 *   invalid_url  URL not on the platform allowlist     (detail = host)
 *   error        any other failure                     (detail = stage)
 *   share_view   human view of a /share/ page           (short_url, detail = referrer domain)
 */
class UsageLog {
    const TABLE = 'vfc_events';

    /** User agents that are never counted as share-page views. */
    const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|facebookexternalhit|embedly|whatsapp|telegram|discord|curl|wget|python|go-http|java\/|headless|lighthouse|uptime|monitor|scan|fetch/i';

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function ensure_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            event varchar(20) NOT NULL,
            platform varchar(20) NOT NULL DEFAULT '',
            country_code varchar(2) NOT NULL DEFAULT '',
            short_url varchar(10) NOT NULL DEFAULT '',
            detail varchar(100) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY event_created (event,created_at),
            KEY short_url (short_url)
        ) {$charset_collate};");
    }

    /**
     * Record one event. Never throws: statistics must not break a fact check.
     */
    public static function record($event, array $data = []) {
        try {
            global $wpdb;
            $wpdb->insert(self::table_name(), [
                'created_at'   => current_time('mysql'),
                'event'        => substr((string) $event, 0, 20),
                'platform'     => substr((string) ($data['platform'] ?? ''), 0, 20),
                'country_code' => strtoupper(substr((string) ($data['country'] ?? ''), 0, 2)),
                'short_url'    => substr((string) ($data['short_url'] ?? ''), 0, 10),
                'detail'       => substr((string) ($data['detail'] ?? ''), 0, 100),
            ]);
        } catch (\Throwable $e) {
            // Ignore: losing one statistics row is better than failing the request.
        }
    }

    /**
     * Count a /share/ page view if it looks like a person: a GET request from a
     * browser user agent, not a known bot, not a logged-in admin. The referrer is
     * reduced to its domain ('' for direct visits or our own pages).
     */
    public static function record_share_view($short_url, $platform) {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        if ($method !== 'GET' || stripos($ua, 'Mozilla/') !== 0 || preg_match(self::BOT_PATTERN, $ua)
            || current_user_can('manage_options')) {
            return;
        }
        self::record('share_view', [
            'platform'  => $platform,
            'country'   => Geo::current_country_code(),
            'short_url' => $short_url,
            'detail'    => self::referrer_domain(),
        ]);
    }

    /** Referrer host without "www.", '' for none or for this site. */
    public static function referrer_domain() {
        $ref = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        $host = $ref !== '' ? strtolower((string) wp_parse_url($ref, PHP_URL_HOST)) : '';
        $own = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($host === '' || $host === $own) {
            return '';
        }
        return preg_replace('/^www\./', '', $host);
    }

    /** Host of a URL, for invalid_url events (the full URL is not stored). */
    public static function host_of($url) {
        $host = strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST));
        return preg_replace('/^www\./', '', $host);
    }

    /**
     * Event counts for a period, e.g. ['fresh' => 86, 'cache_hit' => 40, …].
     * $from inclusive, $to exclusive, both 'Y-m-d H:i:s' in site time.
     */
    public static function counts($from, $to) {
        global $wpdb;
        $table = self::table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT event, COUNT(*) AS n FROM {$table} WHERE created_at >= %s AND created_at < %s GROUP BY event",
            $from, $to
        ));
        $out = [];
        foreach ((array) $rows as $row) {
            $out[$row->event] = (int) $row->n;
        }
        return $out;
    }

    /** Most viewed share pages in a period: [short_url => views]. */
    public static function top_shared($from, $to, $limit = 10) {
        global $wpdb;
        $table = self::table_name();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT short_url, COUNT(*) AS n FROM {$table}
             WHERE event = 'share_view' AND created_at >= %s AND created_at < %s
             GROUP BY short_url ORDER BY n DESC LIMIT %d",
            $from, $to, max(1, (int) $limit)
        ));
        $out = [];
        foreach ((array) $rows as $row) {
            $out[$row->short_url] = (int) $row->n;
        }
        return $out;
    }
}
