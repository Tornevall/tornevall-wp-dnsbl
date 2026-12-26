<?php

namespace Tornevall\Networks\DNSBL;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Collect newly verified spam decisions; never infer a verdict from spam status alone.
 *
 * Akismet 5.7.2 and 5.7.3a16 record positive checks in akismet_history after
 * matching the saved comment. Rechecks record their own events; cron retries
 * can write the history before changing the status. Observe only new events,
 * and resolve the final saved status before enqueueing any write.
 */
class CommentSpamReporter
{
    private const REPORT_META = '_tornevall_dnsbl_spam_report';
    private const UNSAFE_ORIGIN_META = '_tornevall_dnsbl_spam_unsafe_origin';
    private const LAST_STATUS_OPTION = 'tornevall_dnsbl_spam_report_last_state';
    private const MAX_LOOKUPS = 20;
    private const MAX_LOOKUP_SECONDS = 8;
    private const RECENT_QUEUE_TTL = 600;

    private static bool $positiveInitialCheck = false;
    private static array $candidates = [];

    public static function registerHooks(): void
    {
        add_action('akismet_comment_check_response', [self::class, 'resetInitialCheck']);
        add_action('akismet_spam_caught', [self::class, 'handleAkismetSpamCaught']);
        add_action('added_comment_meta', [self::class, 'handleAkismetHistory'], 10, 4);
        add_action('wp_insert_comment', [self::class, 'noteUnsafeOrigin'], 5, 2);
        add_action('transition_comment_status', [self::class, 'handleStatusTransition'], 20, 3);
        add_action('shutdown', [self::class, 'enqueueCandidates'], 100);
    }

    public static function originConfirmed(): bool
    {
        return get_option('tornevall_dnsbl_confirm_spam_origin', '0') === '1';
    }

    public static function akismetConfigured(): bool
    {
        return class_exists('\Akismet', false)
            && is_callable(['\Akismet', 'get_api_key'])
            && has_filter('preprocess_comment', ['Akismet', 'auto_check_comment']) !== false
            && (string)\Akismet::get_api_key() !== ''
            && !(is_callable(['\Akismet', 'is_test_mode']) && \Akismet::is_test_mode());
    }

    private static function siteContextSupported(): bool
    {
        return !is_multisite() || !ms_is_switched();
    }

    private static function sourceEnabled(string $source): bool
    {
        if (!self::siteContextSupported() || !self::originConfirmed() || !Plugin::writeTokenSet()
            || Plugin::isDevModeEnabled() || Plugin::isFrontendDryRunEnabled()) {
            return false;
        }

        return $source === 'moderator'
            ? get_option('tornevall_dnsbl_report_manual_spam', '0') === '1'
            : Plugin::autoReportSpamEnabled() && self::akismetConfigured();
    }

    public static function resetInitialCheck(): void
    {
        self::$positiveInitialCheck = false;
    }

    public static function handleAkismetSpamCaught($discard): void
    {
        // Akismet may discard obvious spam without creating a stored comment.
        self::$positiveInitialCheck = !$discard && self::sourceEnabled('akismet');
    }

    public static function handleAkismetHistory($metaId, $commentId, $metaKey, $value): void
    {
        if ($metaKey !== 'akismet_history' || !is_array($value)
            || !self::sourceEnabled('akismet')) {
            return;
        }

        $event = $value['event'] ?? '';
        if ($event === 'check-spam') {
            if (!self::$positiveInitialCheck) {
                return;
            }
            self::$positiveInitialCheck = false;
            self::remember((int)$commentId, 'akismet');
        } elseif (in_array($event, ['recheck-spam', 'cron-retry-spam'], true)
            && get_comment_meta((int)$commentId, 'akismet_rechecking', true)) {
            self::remember((int)$commentId, 'akismet_recheck');
        }
    }

    /**
     * Native row, AJAX, bulk and edit moderation only. The core transition is
     * not sufficient evidence by itself: another plugin may set the status.
     */
    public static function handleStatusTransition(string $newStatus, string $oldStatus, \WP_Comment $comment): void
    {
        $id = (int)$comment->comment_ID;
        if ($newStatus !== 'spam' || $oldStatus === 'spam'
            || !self::sourceEnabled('moderator')
            || !is_admin() || !current_user_can('moderate_comments')
            || !current_user_can('edit_comment', $id)
            || get_comment_meta($id, 'akismet_rechecking', true)
            || !self::isNativeSpamRequest($id)) {
            return;
        }

        self::remember($id, 'moderator');
    }

    private static function requestValue(string $key): string
    {
        return isset($_REQUEST[$key]) && is_string($_REQUEST[$key])
            ? sanitize_text_field(wp_unslash($_REQUEST[$key])) : '';
    }

    private static function isNativeSpamRequest(int $id): bool
    {
        global $pagenow;

        $action = sanitize_key(self::requestValue('action'));
        $nonce = self::requestValue('_wpnonce');

        // The core actions already check capabilities and their corresponding
        // nonces. Match the same operation and target to avoid incidental
        // transitions caused by unrelated processing in an administrator request.
        if (wp_doing_ajax()) {
            $ajaxNonce = self::requestValue('_ajax_nonce');
            return $action === 'delete-comment' && self::requestValue('spam') === '1'
                && absint(self::requestValue('id')) === $id
                && wp_verify_nonce($ajaxNonce !== '' ? $ajaxNonce : $nonce, 'delete-comment_' . $id);
        }

        if ($pagenow === 'comment.php') {
            if ($action === 'spamcomment') {
                return absint(self::requestValue('c')) === $id
                    && wp_verify_nonce($nonce, 'delete-comment_' . $id);
            }
            return $action === 'editedcomment'
                && self::requestValue('comment_status') === 'spam'
                && absint(self::requestValue('comment_ID')) === $id
                && wp_verify_nonce($nonce, 'update-comment_' . $id);
        }

        if ($pagenow !== 'edit-comments.php'
            || ($action !== 'spam' && self::requestValue('action2') !== 'spam')
            || !wp_verify_nonce($nonce, 'bulk-comments')) {
            return false;
        }

        $selected = isset($_REQUEST['delete_comments']) && is_array($_REQUEST['delete_comments'])
            ? wp_unslash($_REQUEST['delete_comments']) : explode(',', self::requestValue('ids'));
        foreach ($selected as $selectedId) {
            if (is_scalar($selectedId) && absint($selectedId) === $id) {
                return true;
            }
        }

        return false;
    }

    private static function remember(int $id, string $source): void
    {
        if ($id <= 0) {
            return;
        }
        $blogId = get_current_blog_id();
        // Prefer a verified Akismet verdict if both callbacks apply.
        if (!isset(self::$candidates[$blogId][$id]) || $source !== 'moderator') {
            self::$candidates[$blogId][$id] = $source;
        }
    }

    private static function sameIp(string $a, string $b): bool
    {
        return filter_var($a, FILTER_VALIDATE_IP) !== false
            && filter_var($b, FILTER_VALIDATE_IP) !== false
            && inet_pton($a) === inet_pton($b);
    }

    private static function proxyEvidence(string $ip): bool
    {
        if (!self::sameIp($ip, Plugin::currentVisitorIp())) {
            return false;
        }
        // Never trust forwarded values supplied by the request. If the stored
        // address is the connecting peer and proxy headers are present, skip it.
        foreach (['HTTP_FORWARDED', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP',
                  'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_CLIENT_IP'] as $header) {
            if (!empty($_SERVER[$header])) {
                return true;
            }
        }
        return false;
    }

    public static function noteUnsafeOrigin($commentId, \WP_Comment $comment): void
    {
        if (self::originConfirmed() && self::proxyEvidence((string)$comment->comment_author_IP)) {
            update_comment_meta((int)$commentId, self::UNSAFE_ORIGIN_META, '1');
        }
    }

    /**
     * PHP 8.1 fallback is deliberately conservative for non-global ranges.
     */
    private static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (defined('FILTER_FLAG_GLOBAL_RANGE') && !filter_var($ip, FILTER_VALIDATE_IP, constant('FILTER_FLAG_GLOBAL_RANGE'))) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if (!Plugin::ipMatchesCidr($ip, '2000::/3')) {
                return false;
            }
            $excluded = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
        } else {
            $excluded = ['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
                '224.0.0.0/4', '240.0.0.0/4'];
        }
        foreach ($excluded as $range) {
            if (Plugin::ipMatchesCidr($ip, $range)) {
                return false;
            }
        }
        return true;
    }

    private static function eligibleIp(\WP_Comment $comment): string
    {
        $ip = (string)$comment->comment_author_IP;
        if (!in_array($comment->comment_type, ['', 'comment'], true)
            || !self::isPublicIp($ip) || Plugin::isWhitelistedIp($ip)
            || get_comment_meta((int)$comment->comment_ID, self::UNSAFE_ORIGIN_META, true)
            || self::proxyEvidence($ip)) {
            return '';
        }

        // Compare packed IPv6 addresses as well as CIDRs handled by the whitelist.
        foreach (Plugin::getWhitelistEntries() as $entry) {
            if (self::sameIp($ip, (string)$entry)) {
                return '';
            }
        }
        $authorId = (int)$comment->user_id;
        if ($authorId > 0 && (user_can($authorId, 'moderate_comments') || user_can($authorId, 'manage_options')
                || (is_multisite() && is_super_admin($authorId)))) {
            return '';
        }
        if ((current_user_can('moderate_comments') || current_user_can('manage_options'))
            && self::sameIp($ip, Plugin::currentVisitorIp())) {
            return '';
        }
        foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $key) {
            $server = isset($_SERVER[$key]) && is_string($_SERVER[$key])
                ? sanitize_text_field(wp_unslash($_SERVER[$key])) : '';
            if (self::sameIp($ip, $server)) {
                return '';
            }
        }

        // Canonicalize equivalent IPv6 spellings for request-local deduplication.
        return (string)inet_ntop(inet_pton($ip));
    }

    public static function enqueueCandidates(): void
    {
        $blogId = get_current_blog_id();
        $candidates = self::$candidates[$blogId] ?? [];
        self::$candidates = [];
        if (!$candidates || !self::siteContextSupported()) {
            return;
        }

        $permissions = null;
        $client = null;
        $results = [];
        $lookups = 0;
        $started = microtime(true);
        foreach ($candidates as $id => $source) {
            if (!self::sourceEnabled($source)) {
                continue;
            }
            $comment = get_comment($id);
            if (!$comment || $comment->comment_approved !== 'spam') {
                continue;
            }
            if ($source !== 'moderator' && get_comment_meta($id, 'akismet_result', true) !== 'true') {
                continue;
            }

            $previous = get_comment_meta($id, self::REPORT_META, true);
            if (is_array($previous) && in_array($previous['state'] ?? '', ['queued_unconfirmed', 'already_classified'], true)) {
                // A recheck or duplicate callback must not resend a previous report.
                // Explicit retry/delivery reconciliation belongs to the moderation UI.
                continue;
            }

            $ip = self::eligibleIp($comment);
            if ($ip === '') {
                self::recordState($id, $source, 'protected_or_unverified');
                continue;
            }
            if (isset($results[$ip])) {
                self::recordState($id, $source, $results[$ip]);
                continue;
            }

            $recentKey = 'tornevall_dnsbl_spam_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
            if (get_transient($recentKey) === 'queued') {
                self::recordState($id, $source, 'recently_queued');
                continue;
            }

            if ($permissions === null) {
                $permissions = Plugin::getWritePermissionSummary();
                $client = ApiClient::fromPluginOptions();
            }
            if (!$client || empty($permissions['is_active']) || empty($permissions['can_add'])) {
                self::recordState($id, $source, 'permission_unavailable');
                continue;
            }

            if ($lookups >= self::MAX_LOOKUPS || microtime(true) - $started >= self::MAX_LOOKUP_SECONDS) {
                self::recordState($id, $source, 'lookup_budget_exhausted');
                continue;
            }

            ++$lookups;
            // The server's upgrade-only guard compares numeric masks, not bits.
            // Never replace an unrelated flag or assume a failed lookup is clear.
            $check = $client->checkIp($ip, ['authoritative' => true, 'omit_site_source' => true]);
            $current = self::currentDnsblMask($check);
            if ($current === null) {
                $state = 'lookup_unavailable';
            } elseif (($current & Integration::DEFAULT_WEB_ABUSE_BITMASK) !== 0) {
                $state = 'already_classified';
            } elseif (($current & (4 | 8)) !== 0) {
                // These bits can cause ADD to mirror across fraud/commerce zones.
                // Do not widen unrelated publication scope through a spam report.
                $state = 'mixed_publication_scope';
            } else {
                $mask = ($current | Integration::DEFAULT_WEB_ABUSE_BITMASK) & ~1;
                // The queue's current transport does not confirm individual delivery.
                // Do not store "reported" or pretend that enqueueing means publication.
                WriteQueue::getInstance()->queueAdd($ip, $mask, 'dnsbl', 300, true);
                // Suppress repeated decisions for the same address during DNS
                // propagation without treating this marker as confirmed success.
                set_transient($recentKey, 'queued', self::RECENT_QUEUE_TTL);
                $state = 'queued_unconfirmed';
            }
            $results[$ip] = $state;
            self::recordState($id, $source, $state);
        }
    }

    /**
     * Preserve the masks of both standard DNSBL zones only. Other zones
     * can have distinct publication owners; do not copy their flags.
     */
    private static function currentDnsblMask(array $response): ?int
    {
        if (empty($response['ok']) || ($response['body']['ok'] ?? null) !== true
            || !is_array($response['body']['lookup']['zones'] ?? null)) {
            return null;
        }
        $zones = [];
        foreach ($response['body']['lookup']['zones'] as $entry) {
            if (!is_array($entry) || !in_array($entry['zone'] ?? '', ['dnsbl.tornevall.org', 'opm.tornevall.org'], true)) {
                continue;
            }
            $mask = $entry['bitmask'] ?? null;
            $listed = $entry['listed'] ?? null;
            if (!is_int($mask) || $mask < 0 || $mask > 255 || !is_bool($listed)
                || ($listed && $mask === 0) || (!$listed && $mask !== 0)
                || isset($zones[$entry['zone']])) {
                return null;
            }
            $zones[$entry['zone']] = $mask;
        }

        if (count($zones) !== 2) {
            return null;
        }
        // Already-present is valid only when both published DNSBL zones carry
        // the flag. Otherwise the existing combined mask needs a safe upgrade.
        $combined = $zones['dnsbl.tornevall.org'] | $zones['opm.tornevall.org'];
        if (($combined & Integration::DEFAULT_WEB_ABUSE_BITMASK) !== 0
            && $zones['dnsbl.tornevall.org'] !== $zones['opm.tornevall.org']) {
            // A difference between zones may be an in-progress publication.
            // Avoid reporting a false success or attempting to overwrite it.
            return null;
        }
        return $combined;
    }

    private static function recordState(int $id, string $source, string $state): void
    {
        $record = ['source' => $source, 'state' => $state, 'time' => time()];
        update_comment_meta($id, self::REPORT_META, $record);
        update_option(self::LAST_STATUS_OPTION, $record, false);
    }

    public static function settingsStatus(array $permissions): string
    {
        $akismet = self::akismetConfigured()
            ? __('Akismet is loaded and has a key; only a verified positive response is reportable.', 'tornevall-networks-dnsbl-implementation')
            : __('Akismet is not available for live verified spam checks.', 'tornevall-networks-dnsbl-implementation');
        if (!self::originConfirmed()) {
            return $akismet . ' ' . __('Reporting is paused until stored commenter IPs are confirmed.', 'tornevall-networks-dnsbl-implementation');
        }
        if (Plugin::isDevModeEnabled()) {
            return $akismet . ' ' . __('Reporting is paused in development mode.', 'tornevall-networks-dnsbl-implementation');
        }
        if (empty($permissions['is_active']) || empty($permissions['can_add'])) {
            return $akismet . ' ' . __('Reporting requires an active token with add permission.', 'tornevall-networks-dnsbl-implementation');
        }
        return $akismet . ' ' . __('The configured token permits add operations.', 'tornevall-networks-dnsbl-implementation');
    }

    public static function lastStatusLabel(): string
    {
        $last = get_option(self::LAST_STATUS_OPTION, []);
        if (!is_array($last) || empty($last['state'])) {
            return __('No comment spam reporting decision recorded yet.', 'tornevall-networks-dnsbl-implementation');
        }
        $sources = [
            'moderator' => __('WordPress moderation', 'tornevall-networks-dnsbl-implementation'),
            'akismet' => __('Akismet initial check', 'tornevall-networks-dnsbl-implementation'),
            'akismet_recheck' => __('Akismet recheck', 'tornevall-networks-dnsbl-implementation'),
        ];
        $states = [
            'queued_unconfirmed' => __('queued; delivery not confirmed', 'tornevall-networks-dnsbl-implementation'),
            'recently_queued' => __('recently queued for this address; delivery not confirmed', 'tornevall-networks-dnsbl-implementation'),
            'already_classified' => __('web-abuse flag already present', 'tornevall-networks-dnsbl-implementation'),
            'protected_or_unverified' => __('skipped: protected or unverified address', 'tornevall-networks-dnsbl-implementation'),
            'permission_unavailable' => __('skipped: add permission unavailable', 'tornevall-networks-dnsbl-implementation'),
            'mixed_publication_scope' => __('not queued: existing flags require separate fraud or commerce scope handling', 'tornevall-networks-dnsbl-implementation'),
            'lookup_unavailable' => __('not queued: current flags could not be verified', 'tornevall-networks-dnsbl-implementation'),
            'lookup_budget_exhausted' => __('not queued: request lookup budget exhausted', 'tornevall-networks-dnsbl-implementation'),
        ];
        /* translators: 1: Spam decision source, 2: Reporting status, 3: Date and time. */
        return sprintf(__('Last reporting decision: %1$s, %2$s (%3$s).', 'tornevall-networks-dnsbl-implementation'),
            $sources[$last['source'] ?? ''] ?? __('unknown source', 'tornevall-networks-dnsbl-implementation'),
            $states[$last['state']] ?? __('unknown status', 'tornevall-networks-dnsbl-implementation'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int)($last['time'] ?? 0)));
    }
}
