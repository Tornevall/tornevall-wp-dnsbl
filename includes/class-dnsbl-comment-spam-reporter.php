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
 * and resolve the final saved status before checking reporting eligibility.
 */
class CommentSpamReporter
{
    private const REPORT_META = '_tornevall_dnsbl_spam_report';
    private const UNSAFE_ORIGIN_META = '_tornevall_dnsbl_spam_unsafe_origin';
    private const LAST_STATUS_OPTION = 'tornevall_dnsbl_spam_report_last_state';
    private const MAX_LOOKUPS = 20;
    private const MAX_DELIVERY_ATTEMPTS = 3;
    private const DELIVERY_SECRET_OPTION = 'tornevall_dnsbl_comment_delivery_key';
    private const MAX_LOOKUP_SECONDS = 8;
    private const MAX_EXPLICIT_COMMENTS = 50;
    private const EXPLICIT_ACTION = 'tornevall_dnsbl_report_comment';
    private const NOTICE_QUERY = 'tornevall_dnsbl_report_notice';
    private static array $cachedWarnings = [];
    private static ?bool $cacheTableAvailable = null;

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
        if (is_admin()) {
            add_filter('comment_row_actions', [self::class, 'rowActions'], 10, 2);
            add_filter('bulk_actions-edit-comments', [self::class, 'bulkActions']);
            add_filter('handle_bulk_actions-edit-comments', [self::class, 'handleBulkAction'], 10, 3);
            add_action('admin_post_' . self::EXPLICIT_ACTION, [self::class, 'handleRowAction']);
            add_filter('manage_edit-comments_columns', [self::class, 'commentColumns']);
            add_action('manage_comments_custom_column', [self::class, 'renderCommentColumn'], 10, 2);
            add_action('admin_notices', [self::class, 'renderReportNotice']);
        }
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
            || Plugin::isDevModeEnabled() || Plugin::isFrontendDryRunEnabled() || Plugin::isToolsDevMode()) {
            return false;
        }

        if ($source === 'explicit_moderator') {
            return self::explicitReportsEnabled();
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
        self::processCandidates($candidates);
    }

    /** @return array<int,string> Decision states, not transport acknowledgements. */
    private static function processCandidates(array $candidates, bool $explicit = false): array
    {
        $decisions = [];
        if (!self::siteContextSupported()) {
            return array_fill_keys(array_keys($candidates), 'permission_unavailable');
        }
        $permissions = null;
        $client = null;
        $results = [];
        $lookups = 0;
        $started = microtime(true);
        // Handle pending candidates first so shared addresses remain pending
        // unless an authoritative positive listing reconciles them.
        if ($explicit) {
            $pending = [];
            foreach ($candidates as $id => $source) {
                if (current_user_can('edit_comment', $id)) {
                    $previous = self::reportState((int)$id);
                    if (self::isPendingState($previous) || $previous === 'already_classified') {
                        $pending[$id] = $source;
                    }
                }
            }
            $candidates = $pending + $candidates;
        }
        foreach ($candidates as $id => $source) {
            if (!self::sourceEnabled($source) || ($explicit && !current_user_can('edit_comment', $id))) {
                $decisions[$id] = 'permission_unavailable';
                continue;
            }
            $comment = get_comment($id);
            if (!$comment || $comment->comment_approved !== 'spam') {
                $decisions[$id] = 'not_spam';
                continue;
            }
            if (!in_array($source, ['moderator', 'explicit_moderator'], true)
                && get_comment_meta($id, 'akismet_result', true) !== 'true') {
                continue;
            }

            $previous = self::reportState((int)$id);
            $pending = self::isPendingState($previous);
            $originalSource = $source;
            if ($pending) {
                $record = get_comment_meta($id, self::REPORT_META, true);
                if (is_array($record) && in_array($record['source'] ?? '', ['moderator', 'explicit_moderator', 'akismet', 'akismet_recheck'], true)) {
                    $originalSource = $record['source'];
                }
            }
            if (in_array($previous, ['already_classified', 'atomic_applied', 'atomic_already_present', 'atomic_previously_applied'], true) || ($pending && !$explicit)) {
                $decisions[$id] = $previous;
                continue;
            }

            $ip = self::eligibleIp($comment);
            if ($ip === '') {
                if (!$pending) {
                    self::recordState($id, $source, 'protected_or_unverified');
                }
                $decisions[$id] = 'protected_or_unverified';
                continue;
            }
            if (isset($results[$ip])) {
                $state = $results[$ip];
                if (!$pending || $state === 'already_classified') {
                    self::recordState($id, $originalSource, $state);
                }
                $decisions[$id] = $state;
                continue;
            }

            $recentKey = 'tornevall_dnsbl_spam_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
            if (get_transient($recentKey) === 'queued') {
                if (!$pending) {
                    self::recordState($id, $source, 'recently_queued');
                }
                $decisions[$id] = $results[$ip] = 'recently_queued';
                continue;
            }

            if ($permissions === null) {
                $client = ApiClient::fromPluginOptions();
                // A fresh capability response is needed before any conditional
                // mutation; a cached legacy/old-capability response is unsafe.
                $permissions = self::atomicDeliveryEnabled() && $client
                    ? $client->getTokenPermissionSummary(8) : Plugin::getWritePermissionSummary();
            }
            if (!$client || empty($permissions['is_active']) || empty($permissions['can_add'])) {
                if (!$pending) {
                    self::recordState($id, $source, 'permission_unavailable');
                }
                $decisions[$id] = $results[$ip] = 'permission_unavailable';
                continue;
            }

            if ($lookups >= self::MAX_LOOKUPS || microtime(true) - $started >= self::MAX_LOOKUP_SECONDS) {
                if (!$pending) {
                    self::recordState($id, $source, 'lookup_budget_exhausted');
                }
                $decisions[$id] = $results[$ip] = 'lookup_budget_exhausted';
                continue;
            }

            ++$lookups;
            // Require explicit strict-response evidence. A legacy server may
            // ignore the new request parameter and return ordinary lookup data.
            $check = $client->checkIp($ip, ['strict_authoritative' => true, 'omit_site_source' => true, 'timeout' => 8]);
            $current = self::currentDnsblMask($check, $ip);
            if ($current !== null && ($current & Integration::DEFAULT_WEB_ABUSE_BITMASK) !== 0) {
                $state = 'already_classified';
            } elseif ($pending) {
                // Absence or an ambiguous lookup cannot prove delivery failed.
                // A previously uncertain mutation is never reissued.
                $state = $previous;
            } elseif ($current === null) {
                $state = 'lookup_unavailable';
            } elseif (($current & (4 | 8)) !== 0) {
                // These bits can cause ADD to mirror across fraud/commerce zones.
                // Do not widen unrelated publication scope through a spam report.
                $state = 'mixed_publication_scope';
            } else {
                if (!self::atomicDeliveryEnabled() || !ApiClient::supportsAtomicFlagMerge($permissions)) {
                    $state = 'atomic_write_unavailable';
                } elseif (microtime(true) - $started >= self::MAX_LOOKUP_SECONDS) {
                    $state = 'lookup_budget_exhausted';
                } else {
                    $state = self::deliverAtomic($client, $permissions, $ip, $explicit);
                }
            }
            $results[$ip] = $state;
            $decisions[$id] = $state;
            self::recordState($id, $originalSource, $state);
        }
        return $decisions;
    }

    public static function atomicDeliveryEnabled(): bool
    {
        return get_option('tornevall_dnsbl_enable_atomic_comment_reports', '0') === '1';
    }

    /**
     * Durable per-site address identity. Never persist raw addresses, tokens,
     * or comment content in the delivery ledger. A stable random site secret
     * keeps address identities independent of rotating WordPress nonce salts.
     */
    private static function deliveryKey(string $ip): ?array
    {
        global $wpdb;
        $secret = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::DELIVERY_SECRET_OPTION));
        if ($wpdb->last_error !== '') {
            return null;
        }
        if ($secret === null) {
            try {
                $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                    self::DELIVERY_SECRET_OPTION, bin2hex(random_bytes(32))
                ));
            } catch (\Throwable $error) {
                return null;
            }
            $secret = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::DELIVERY_SECRET_OPTION));
        }
        if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            return null;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        return [
            'name' => 'tornevall_dnsbl_comment_delivery_' . hash_hmac('sha256', $packed, $secret),
            'credential' => hash_hmac('sha256', Plugin::toolsBaseUrl() . '|' . Plugin::apiToken(), $secret),
        ];
    }

    /**
     * Compare-and-swap the non-autoloaded option row. A durable claim precedes
     * every attempt. Read the DB row directly so a stale persistent object
     * cache cannot make two concurrent moderators believe they own a retry.
     */
    private static function replaceDelivery(string $name, string $previous, array $next): bool
    {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
            wp_json_encode($next), $name, $previous
        ));
        if ($updated === 1) {
            wp_cache_delete($name, 'options');
        }
        return $updated === 1;
    }

    private static function deliverAtomic(ApiClient $client, array $permissions, string $ip, bool $explicit): string
    {
        global $wpdb;
        if (!$client->matchesConfiguredEndpoint()) {
            return 'delivery_unavailable';
        }
        $identity = self::deliveryKey($ip);
        if ($identity === null) {
            return 'delivery_unavailable';
        }
        $name = $identity['name'];
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
        if ($wpdb->last_error !== '') {
            return 'delivery_unavailable';
        }
        if ($raw === null) {
            $claim = ['id' => wp_generate_uuid4(), 'credential' => $identity['credential'],
                'state' => 'atomic_sending', 'attempts' => 1, 'time' => time()];
            $claimRaw = wp_json_encode($claim);
            if (!is_string($claimRaw) || $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name, $claimRaw
            )) !== 1) {
                // Another request may have acquired the address. Do not send.
                return 'atomic_unconfirmed';
            }
            // Verify our durable exact claim before sending, even if a
            // concurrent insert hit the option's unique constraint.
            $observed = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
            if ($observed !== $claimRaw) {
                return 'atomic_unconfirmed';
            }
        } else {
            $record = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($record) || !is_string($record['id'] ?? null)
                || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $record['id'])
                || !is_string($record['credential'] ?? null)
                || !hash_equals($identity['credential'], $record['credential'])
                || !is_int($record['attempts'] ?? null) || $record['attempts'] < 1
                || !is_int($record['time'] ?? null)
                || !is_string($record['state'] ?? null)) {
                // A credential change, corrupt ledger or unknown delivery does
                // not authorize creating a replacement request ID.
                return 'atomic_unconfirmed';
            }
            if ($record['state'] !== 'atomic_retryable') {
                return in_array($record['state'], [
                    'atomic_already_present', 'atomic_rejected',
                    'atomic_delivery_failed', 'atomic_processing', 'atomic_dry_run',
                ], true) ? $record['state'] : ($record['state'] === 'atomic_applied' ? 'atomic_previously_applied' : 'atomic_unconfirmed');
            }
            if (!$explicit || $record['attempts'] >= self::MAX_DELIVERY_ATTEMPTS
                || time() < $record['time'] + 60 * $record['attempts']) {
                return 'atomic_retryable';
            }
            $claim = $record;
            $claim['state'] = 'atomic_sending';
            $claim['attempts']++;
            $claim['time'] = time();
            $claimRaw = wp_json_encode($claim);
            if (!is_string($claimRaw) || !self::replaceDelivery($name, $raw, $claim)) {
                return 'atomic_unconfirmed';
            }
        }

        // Only send while the same local configuration still applies.
        if (!self::atomicDeliveryEnabled() || !$client->matchesConfiguredEndpoint() || Plugin::isDevModeEnabled()
            || Plugin::isToolsDevMode() || Plugin::isFrontendDryRunEnabled()) {
            $state = 'atomic_delivery_failed';
        } else {
            try {
                $response = $client->mergeCommentAbuseFlag($ip, $claim['id'], $permissions);
                $state = self::atomicOutcome($response, $claim['id'], $claim['attempts']);
            } catch (\Throwable $error) {
                $state = 'atomic_unconfirmed';
            }
        }
        $final = $claim;
        $final['state'] = $state;
        $final['time'] = time();
        // A crash/DB failure leaves a sending claim, never an automatic retry.
        return self::replaceDelivery($name, $claimRaw, $final) ? $state : 'atomic_unconfirmed';
    }

    private static function atomicOutcome(array $response, string $requestId, int $attempt): string
    {
        $body = $response['body'] ?? null;
        $status = $response['status'] ?? null;
        if (!is_array($body) || ($body['mutation_mode'] ?? null) !== 'merge_flags'
            || ($body['request_id'] ?? null) !== $requestId
            || !is_bool($body['ok'] ?? null) || !is_bool($body['retryable'] ?? null)) {
            return 'atomic_unconfirmed';
        }
        $outcome = $body['outcome'] ?? null;
        if ($status === 200 && $body['ok'] === true && $body['retryable'] === false) {
            if (($body['verified'] ?? null) === true && ($body['dry_run'] ?? null) === false
                && in_array($outcome, ['applied', 'already_present'], true)) {
                return $outcome === 'applied' ? 'atomic_applied' : 'atomic_already_present';
            }
            if ($outcome === 'dry_run' && ($body['verified'] ?? null) === false) {
                return 'atomic_dry_run';
            }
        }
        if ($status === 202 && $body['ok'] === false && $body['retryable'] === false && $outcome === 'processing') {
            return 'atomic_processing';
        }
        if ($status === 503 && $body['ok'] === false && $outcome === 'unavailable') {
            return $body['retryable'] === true && $attempt < self::MAX_DELIVERY_ATTEMPTS
                ? 'atomic_retryable' : 'atomic_delivery_failed';
        }
        if (in_array($status, [401, 403, 409, 422], true) && $body['ok'] === false
            && $body['retryable'] === false && $outcome === 'rejected') {
            return 'atomic_rejected';
        }
        // Unconfirmed, malformed, timed-out, legacy and mismatched responses
        // are not evidence of failure. Never replay under any request ID.
        return 'atomic_unconfirmed';
    }

    /**
     * Preserve the masks of both standard DNSBL zones only. Other zones
     * can have distinct publication owners; do not copy their flags.
     */
    private static function currentDnsblMask(array $response, string $ip): ?int
    {
        $body = $response['body'] ?? null;
        $lookup = is_array($body) ? ($body['lookup'] ?? null) : null;
        if (empty($response['ok']) || ($response['status'] ?? null) !== 200
            || !is_array($body) || ($body['ok'] ?? null) !== true
            || !is_string($body['ip'] ?? null) || !self::sameIp($body['ip'], $ip)
            || !is_array($lookup) || ($lookup['lookup_mode'] ?? null) !== 'strict_authoritative'
            || ($lookup['checked'] ?? null) !== true
            || !is_bool($lookup['listed'] ?? null)
            || ($lookup['status'] ?? null) !== ($lookup['listed'] ? 'listed' : 'unlisted')
            || !is_array($lookup['zones'] ?? null)) {
            return null;
        }

        $expected = [
            'dnsbl.tornevall.org' => 'dnsbl',
            'opm.tornevall.org' => 'dnsbl',
            'bl.fraudbl.org' => 'fraudbl',
            'ecom.fraudbl.org' => 'commerce',
        ];
        $zones = [];
        $aggregate = 0;
        foreach ($lookup['zones'] as $entry) {
            if (!is_array($entry) || !is_string($entry['zone'] ?? null)) {
                return null;
            }
            $zone = $entry['zone'];
            if (!isset($expected[$zone]) || isset($zones[$zone])
                || ($entry['publication_type'] ?? null) !== $expected[$zone]
                || ($entry['checked'] ?? null) !== true
                || ($entry['checked_via'] ?? null) !== 'authoritative'
                || !is_array($entry['records'] ?? null)) {
                return null;
            }

            $mask = $entry['bitmask'] ?? null;
            $listed = $entry['listed'] ?? null;
            if (!is_int($mask) || $mask < 0 || $mask > 255 || !is_bool($listed)
                || ($entry['status'] ?? null) !== ($listed ? 'listed' : 'unlisted')
                || ($listed && ($mask === 0 || $entry['records'] === []))
                || (!$listed && ($mask !== 0 || $entry['records'] !== []))) {
                return null;
            }
            // Validate that the explicit A-record evidence agrees with each mask.
            $observed = 0;
            foreach ($entry['records'] as $record) {
                if (!is_string($record) || !preg_match('/^127\\.0\\.0\\.([1-9][0-9]{0,2})$/D', $record, $match)
                    || (int)$match[1] > 255) {
                    return null;
                }
                $observed |= (int)$match[1];
            }
            if ($observed !== $mask) {
                return null;
            }
            $zones[$zone] = $mask;
            $aggregate |= $mask;
        }

        if (count($zones) !== count($expected)
            || ($lookup['combined_bitmask'] ?? null) !== $aggregate
            || $lookup['listed'] !== ($aggregate !== 0)) {
            return null;
        }
        // Do not infer success from a flag present in only one standard zone.
        $combined = $zones['dnsbl.tornevall.org'] | $zones['opm.tornevall.org'];
        if (($combined & Integration::DEFAULT_WEB_ABUSE_BITMASK) !== 0
            && $zones['dnsbl.tornevall.org'] !== $zones['opm.tornevall.org']) {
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

    public static function explicitReportsEnabled(): bool
    {
        return get_option('tornevall_dnsbl_explicit_comment_reports', '0') === '1';
    }

    private static function warningsEnabled(): bool
    {
        return get_option('tornevall_dnsbl_comment_warnings', '0') === '1';
    }

    private static function reportState(int $id): string
    {
        $record = get_comment_meta($id, self::REPORT_META, true);
        return is_array($record) && is_string($record['state'] ?? null) ? $record['state'] : '';
    }

    private static function isPendingState(string $state): bool
    {
        return in_array($state, ['queued_unconfirmed', 'recently_queued', 'atomic_processing', 'atomic_unconfirmed'], true);
    }

    private static function canModerateComments(): bool
    {
        return self::siteContextSupported() && current_user_can('moderate_comments');
    }

    private static function reportingBlockReason(): string
    {
        if (!self::originConfirmed()) {
            return __('Confirm trusted stored commenter IPs in DNSBL settings before reporting.', 'tornevall-networks-dnsbl-implementation');
        }
        if (Plugin::isDevModeEnabled() || Plugin::isFrontendDryRunEnabled() || Plugin::isToolsDevMode()) {
            return __('Explicit comment reporting is unavailable in development or dry-run mode.', 'tornevall-networks-dnsbl-implementation');
        }
        if (!Plugin::writeTokenSet()) {
            return __('Configure a DNSBL write token in DNSBL settings.', 'tornevall-networks-dnsbl-implementation');
        }
        $permissions = Plugin::getWritePermissionSummary();
        if (empty($permissions['is_active']) || empty($permissions['can_add'])) {
            return __('Check that the configured DNSBL token is active and has add permission.', 'tornevall-networks-dnsbl-implementation');
        }
        return '';
    }

    public static function rowActions(array $actions, \WP_Comment $comment): array
    {
        $id = (int)$comment->comment_ID;
        if (!self::explicitReportsEnabled() || !self::canModerateComments()
            || !current_user_can('edit_comment', $id) || $comment->comment_approved !== 'spam'
            || self::eligibleIp($comment) === '' || self::reportingBlockReason() !== ''
            || in_array(self::reportState($id), ['already_classified', 'atomic_applied', 'atomic_already_present', 'atomic_previously_applied'], true)) {
            return $actions;
        }
        $label = self::isPendingState(self::reportState($id))
            ? __('Check DNSBL report status', 'tornevall-networks-dnsbl-implementation')
            : (self::atomicDeliveryEnabled() ? __('Send/check DNSBL report', 'tornevall-networks-dnsbl-implementation') : __('Check DNSBL report eligibility', 'tornevall-networks-dnsbl-implementation'));
        $url = wp_nonce_url(add_query_arg(['action' => self::EXPLICIT_ACTION, 'comment_id' => $id],
            admin_url('admin-post.php')), self::EXPLICIT_ACTION . '_' . $id);
        $actions[self::EXPLICIT_ACTION] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        return $actions;
    }

    public static function bulkActions(array $actions): array
    {
        if (self::explicitReportsEnabled() && self::canModerateComments()
            && self::reportingBlockReason() === '') {
            $actions[self::EXPLICIT_ACTION] = self::atomicDeliveryEnabled()
                ? __('Send/check DNSBL reports (spam only)', 'tornevall-networks-dnsbl-implementation')
                : __('Check DNSBL report eligibility (spam only)', 'tornevall-networks-dnsbl-implementation');
        }
        return $actions;
    }

    public static function handleRowAction(): void
    {
        $id = isset($_GET['comment_id']) && is_scalar($_GET['comment_id'])
            ? absint($_GET['comment_id']) : 0;
        if (!self::explicitReportsEnabled() || !self::canModerateComments()
            || !$id || !current_user_can('edit_comment', $id)) {
            wp_die(esc_html__('You are not allowed to report this comment.', 'tornevall-networks-dnsbl-implementation'), '', ['response' => 403]);
        }
        check_admin_referer(self::EXPLICIT_ACTION . '_' . $id);
        $url = self::reportExplicit([ $id ], add_query_arg('comment_status', 'spam', admin_url('edit-comments.php')));
        wp_safe_redirect($url);
        exit;
    }

    public static function handleBulkAction(string $redirect, string $action, array $ids): string
    {
        if ($action !== self::EXPLICIT_ACTION) {
            return $redirect;
        }
        if (!self::explicitReportsEnabled() || !self::canModerateComments()) {
            wp_die(esc_html__('You are not allowed to report these comments.', 'tornevall-networks-dnsbl-implementation'), '', ['response' => 403]);
        }
        check_admin_referer('bulk-comments');
        return self::reportExplicit($ids, $redirect);
    }

    private static function reportExplicit(array $ids, string $redirect): string
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', array_filter($ids, 'is_scalar')))));
        $selected = array_slice($ids, 0, self::MAX_EXPLICIT_COMMENTS);
        $counts = ['applied' => 0, 'already' => 0, 'previous' => 0, 'retryable' => 0, 'delivery_failed' => 0, 'pending' => 0, 'failed' => 0, 'unavailable' => 0, 'skipped' => count($ids) - count($selected)];
        if (self::reportingBlockReason() !== '') {
            $counts['skipped'] += count($selected);
        } else {
            $decisions = self::processCandidates(array_fill_keys($selected, 'explicit_moderator'), true);
            foreach ($selected as $id) {
                $state = $decisions[$id] ?? 'permission_unavailable';
                if ($state === 'atomic_applied') {
                    ++$counts['applied'];
                } elseif (in_array($state, ['already_classified', 'atomic_already_present'], true)) {
                    ++$counts['already'];
                } elseif ($state === 'atomic_previously_applied') {
                    ++$counts['previous'];
                } elseif ($state === 'atomic_retryable') {
                    ++$counts['retryable'];
                } elseif (in_array($state, ['atomic_rejected', 'atomic_delivery_failed', 'atomic_dry_run', 'delivery_unavailable'], true)) {
                    ++$counts['delivery_failed'];
                } elseif (self::isPendingState($state)) {
                    ++$counts['pending'];
                } elseif ($state === 'lookup_unavailable') {
                    ++$counts['failed'];
                } elseif ($state === 'atomic_write_unavailable') {
                    ++$counts['unavailable'];
                } else {
                    ++$counts['skipped'];
                }
            }
        }
        // Keep counts server-side and tied to the initiating moderator. No IP
        // addresses, comment contents, or tokens in the redirect.
        $key = wp_generate_uuid4();
        set_transient('tornevall_dnsbl_notice_' . get_current_user_id() . '_' . $key, $counts, 5 * MINUTE_IN_SECONDS);
        return add_query_arg(self::NOTICE_QUERY, $key, remove_query_arg(self::NOTICE_QUERY, $redirect));
    }

    public static function renderReportNotice(): void
    {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'edit-comments' || !self::canModerateComments()) {
            return;
        }
        if (self::explicitReportsEnabled()) {
            $reason = self::reportingBlockReason();
            if ($reason !== '') {
                echo '<div class="notice notice-warning"><p>' . esc_html($reason) . '</p></div>';
            }
        }
        $key = isset($_GET[self::NOTICE_QUERY]) && is_string($_GET[self::NOTICE_QUERY])
            ? sanitize_key(wp_unslash($_GET[self::NOTICE_QUERY])) : '';
        if (!preg_match('/^[a-f0-9-]{36}$/D', $key)) {
            return;
        }
        $cacheKey = 'tornevall_dnsbl_notice_' . get_current_user_id() . '_' . $key;
        $counts = get_transient($cacheKey);
        if (!is_array($counts)) {
            return;
        }
        delete_transient($cacheKey);
        /* translators: 1: Applied, 2: Already listed, 3: Previously verified, 4: Pending, 5: Retryable, 6: Delivery failed, 7: Strict lookup failed, 8: Atomic writes unavailable, 9: Skipped. */
        $message = sprintf(__('DNSBL selected comments: %1$d verified applied, %2$d already listed, %3$d previously verified (not resent), %4$d pending/unconfirmed, %5$d retryable, %6$d delivery not confirmed or rejected, %7$d strict lookup failed, %8$d atomic writes unavailable, %9$d skipped. Pending is not successful delivery. Select up to 50 comments per action.', 'tornevall-networks-dnsbl-implementation'),
            $counts['applied'] ?? 0, $counts['already'], $counts['previous'] ?? 0, $counts['pending'], $counts['retryable'] ?? 0, $counts['delivery_failed'] ?? 0, $counts['failed'], $counts['unavailable'] ?? 0, $counts['skipped']);
        echo '<div class="notice notice-info is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    public static function commentColumns(array $columns): array
    {
        if (self::canModerateComments() && (self::explicitReportsEnabled() || self::warningsEnabled())) {
            $columns['tornevall_dnsbl_reputation'] = __('DNSBL', 'tornevall-networks-dnsbl-implementation');
        }
        return $columns;
    }

    public static function renderCommentColumn(string $column, int $id): void
    {
        if ($column !== 'tornevall_dnsbl_reputation' || !self::canModerateComments()
            || !current_user_can('edit_comment', $id)) {
            return;
        }
        $comment = get_comment($id);
        if (!$comment) {
            return;
        }
        if (self::warningsEnabled()) {
            $warning = self::cachedWarning((string)$comment->comment_author_IP);
            echo '<div>' . esc_html($warning) . '</div>';
        }
        if (self::explicitReportsEnabled() && $comment->comment_approved === 'spam') {
            $state = self::reportState($id);
            if ($state === 'atomic_applied') {
                $label = __('Verified atomic delivery: web-abuse flag applied.', 'tornevall-networks-dnsbl-implementation');
            } elseif (in_array($state, ['already_classified', 'atomic_already_present', 'atomic_previously_applied'], true)) {
                $label = $state === 'atomic_previously_applied'
                    ? __('Previously verified atomic delivery; not resent.', 'tornevall-networks-dnsbl-implementation')
                    : __('Already listed: web-abuse flag', 'tornevall-networks-dnsbl-implementation');
            } elseif (self::isPendingState($state)) {
                $label = __('Pending: delivery unconfirmed; check status rather than resend.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'atomic_retryable') {
                $label = __('Definitive retryable failure: retry explicitly after the backoff.', 'tornevall-networks-dnsbl-implementation');
            } elseif (in_array($state, ['atomic_rejected', 'atomic_delivery_failed', 'atomic_dry_run', 'delivery_unavailable'], true)) {
                $label = __('No confirmed delivery: rejected, unavailable or dry-run.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'atomic_write_unavailable') {
                $label = __('No report sent: atomic server-side delivery is unavailable.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'lookup_unavailable') {
                $label = __('Strict lookup failed; retry explicitly.', 'tornevall-networks-dnsbl-implementation');
            } elseif (self::eligibleIp($comment) === '') {
                $label = __('Reporting skipped: protected or unverified stored IP.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'mixed_publication_scope') {
                $label = __('Reporting skipped: existing fraud or commerce flags.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'lookup_budget_exhausted') {
                $label = __('Reporting skipped: request lookup budget exhausted.', 'tornevall-networks-dnsbl-implementation');
            } elseif ($state === 'permission_unavailable') {
                $label = __('Reporting skipped: permission unavailable.', 'tornevall-networks-dnsbl-implementation');
            } else {
                $label = __('No report recorded.', 'tornevall-networks-dnsbl-implementation');
            }
            echo '<div>' . esc_html($label) . '</div>';
            $record = get_comment_meta($id, self::REPORT_META, true);
            $sources = [
                'moderator' => __('Native WordPress moderation', 'tornevall-networks-dnsbl-implementation'),
                'explicit_moderator' => __('Explicit moderator DNSBL report', 'tornevall-networks-dnsbl-implementation'),
                'akismet' => __('Verified Akismet initial check', 'tornevall-networks-dnsbl-implementation'),
                'akismet_recheck' => __('Verified Akismet recheck', 'tornevall-networks-dnsbl-implementation'),
            ];
            $storedSource = is_array($record) && is_string($record['source'] ?? null) ? $record['source'] : '';
            if (isset($sources[$storedSource])) {
                echo '<div class="description">' . esc_html($sources[$storedSource]) . '</div>';
            }
        }
    }

    /**
     * Only display an unexpired positive result from the normal DNSBL cache.
     * The legacy cache conflates zero and failed DNS resolution, so do not
     * imply that an address is confirmed clear. Never resolve a row on render.
     */
    private static function cachedWarning(string $ip): string
    {
        if (!self::isPublicIp($ip)) {
            return __('No valid public stored IP.', 'tornevall-networks-dnsbl-implementation');
        }
        if (isset(self::$cachedWarnings[$ip])) {
            return self::$cachedWarnings[$ip];
        }
        global $wpdb;
        $table = Plugin::getCacheTableName($wpdb);
        if (self::$cacheTableAvailable === null) {
            self::$cacheTableAvailable = Plugin::tableExists($wpdb, $table);
        }
        $result = null;
        if (self::$cacheTableAvailable) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress cache table name.
            $result = $wpdb->get_row($wpdb->prepare("SELECT lastResponse, lastResolve FROM {$table} WHERE ipAddr = %s", $ip));
        }
        if (!$result || (int)$result->lastResolve <= 0
            || time() - (int)$result->lastResolve >= Plugin::getCacheTtl()) {
            $label = __('Lookup unavailable: no current cached result.', 'tornevall-networks-dnsbl-implementation');
        } elseif ((int)$result->lastResponse <= 0) {
            $label = __('No positive cached listing; lookup failure cannot be excluded.', 'tornevall-networks-dnsbl-implementation');
        } elseif (Plugin::matchesSelectedFlags((int)$result->lastResponse)) {
            $label = __('DNSBL warning: cached listing matches selected flags.', 'tornevall-networks-dnsbl-implementation');
        } else {
            $label = __('Cached listing does not match selected flags.', 'tornevall-networks-dnsbl-implementation');
        }
        return self::$cachedWarnings[$ip] = $label;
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
        if (!self::atomicDeliveryEnabled() || !ApiClient::supportsAtomicFlagMerge($permissions)) {
            return $akismet . ' ' . __('New comment reports are paused: enable atomic delivery only when the server advertises the required capability.', 'tornevall-networks-dnsbl-implementation');
        }
        return $akismet . ' ' . __('Atomic comment reporting is enabled. Every write is checked against the live capability and durable request identity.', 'tornevall-networks-dnsbl-implementation');
    }

    public static function lastStatusLabel(): string
    {
        $last = get_option(self::LAST_STATUS_OPTION, []);
        if (!is_array($last) || empty($last['state'])) {
            return __('No comment spam reporting decision recorded yet.', 'tornevall-networks-dnsbl-implementation');
        }
        $sources = [
            'moderator' => __('WordPress moderation', 'tornevall-networks-dnsbl-implementation'),
            'explicit_moderator' => __('Explicit moderator DNSBL report', 'tornevall-networks-dnsbl-implementation'),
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
            'atomic_applied' => __('verified atomic report applied', 'tornevall-networks-dnsbl-implementation'),
            'atomic_previously_applied' => __('previous atomic delivery verified; not resent', 'tornevall-networks-dnsbl-implementation'),
            'atomic_already_present' => __('atomic report verified already present', 'tornevall-networks-dnsbl-implementation'),
            'atomic_processing' => __('pending: server processing; read-only reconciliation', 'tornevall-networks-dnsbl-implementation'),
            'atomic_unconfirmed' => __('unconfirmed delivery: do not resend', 'tornevall-networks-dnsbl-implementation'),
            'atomic_retryable' => __('definitive retryable failure; explicit retry after backoff only', 'tornevall-networks-dnsbl-implementation'),
            'atomic_rejected' => __('rejected: no new request identity', 'tornevall-networks-dnsbl-implementation'),
            'atomic_delivery_failed' => __('unavailable: no automatic retry', 'tornevall-networks-dnsbl-implementation'),
            'atomic_dry_run' => __('dry-run only: no confirmed write', 'tornevall-networks-dnsbl-implementation'),
            'delivery_unavailable' => __('local delivery ledger unavailable; not sent', 'tornevall-networks-dnsbl-implementation'),
            'atomic_write_unavailable' => __('not sent: atomic server-side delivery unavailable', 'tornevall-networks-dnsbl-implementation'),
            'lookup_unavailable' => __('not sent: strict lookup could not verify current flags', 'tornevall-networks-dnsbl-implementation'),
            'lookup_budget_exhausted' => __('not queued: request lookup budget exhausted', 'tornevall-networks-dnsbl-implementation'),
        ];
        /* translators: 1: Spam decision source, 2: Reporting status, 3: Date and time. */
        return sprintf(__('Last reporting decision: %1$s, %2$s (%3$s).', 'tornevall-networks-dnsbl-implementation'),
            $sources[$last['source'] ?? ''] ?? __('unknown source', 'tornevall-networks-dnsbl-implementation'),
            $states[$last['state']] ?? __('unknown status', 'tornevall-networks-dnsbl-implementation'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int)($last['time'] ?? 0)));
    }
}
