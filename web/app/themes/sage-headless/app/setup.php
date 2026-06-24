<?php

/**
 * Theme setup.
 */

namespace App;

use function Roots\asset;
use function Roots\bundle;

/**
 * Register the theme assets.
 *
 * @return void
 */
add_action('wp_enqueue_scripts', function () {
    bundle('app')->enqueue();
}, 100);

/**
 * Register the theme assets with the block editor.
 *
 * @return void
 */
add_action('enqueue_block_editor_assets', function () {
    bundle('editor')->enqueueJs();
}, 100);

/**
 * Register the initial theme setup.
 *
 * @return void
 */
add_action('after_setup_theme', function () {
    /**
     * Enable editor styles.
     * Loads frontend CSS into the editor via add_editor_style()
     * so WordPress auto-scopes selectors under .editor-styles-wrapper.
     *
     * @link https://discourse.roots.io/t/sage-and-editor-styles/24371
     */
    add_theme_support('editor-styles');
    add_editor_style(asset('app.css')->relativePath(get_theme_file_path()));

    /**
     * Disable full-site editing support.
     *
     * @link https://wptavern.com/gutenberg-10-5-embeds-pdfs-adds-verse-block-color-options-and-introduces-new-patterns
     */
    remove_theme_support('block-templates');

    /**
     * Register the navigation menus.
     *
     * @link https://developer.wordpress.org/reference/functions/register_nav_menus/
     */
    register_nav_menus([
        'primary_navigation' => __('Primary Navigation', 'sage'),
    ]);

    /**
     * Disable the default block patterns.
     *
     * @link https://developer.wordpress.org/block-editor/developers/themes/theme-support/#disabling-the-default-block-patterns
     */
    remove_theme_support('core-block-patterns');

    /**
     * Enable plugins to manage the document title.
     *
     * @link https://developer.wordpress.org/reference/functions/add_theme_support/#title-tag
     */
    add_theme_support('title-tag');

    /**
     * Enable post thumbnail support.
     *
     * @link https://developer.wordpress.org/themes/functionality/featured-images-post-thumbnails/
     */
    add_theme_support('post-thumbnails');

    /**
     * Enable responsive embed support.
     *
     * @link https://developer.wordpress.org/block-editor/how-to-guides/themes/theme-support/#responsive-embedded-content
     */
    add_theme_support('responsive-embeds');
    add_theme_support( 'align-wide' );


    /**
     * Enable HTML5 markup support.
     *
     * @link https://developer.wordpress.org/reference/functions/add_theme_support/#html5
     */
    add_theme_support('html5', [
        'caption',
        'comment-form',
        'comment-list',
        'gallery',
        'search-form',
        'script',
        'style',
    ]);

    /**
     * Enable selective refresh for widgets in customizer.
     *
     * @link https://developer.wordpress.org/reference/functions/add_theme_support/#customize-selective-refresh-widgets
     */
    add_theme_support('customize-selective-refresh-widgets');
}, 20);


/**
 * 
 * Hack ACF/Graphql to allow querying 'align' on 'attributes'.
 * 
 */

// Try to intercept before WPGraphQL processes the block type
add_filter('register_block_type_args', function($args, $name) {
    if (isset($args['attributes']['align'])) {
        $args['attributes']['align'] = [
            'type' => 'string',
            'default' => null,
            '__experimentalRole' => 'content',
            'source' => 'attribute',
            'selector' => '[class*="align"]',
            'extractValue' => function($value) {
                if (preg_match('/align(full|wide|left|right|center)/', $value, $matches)) {
                    return $matches[1];
                }
                return null;
            }
        ];
    }
    return $args;
}, 20, 2);



/**
 * Register the theme sidebars.
 *
 * @return void
 */
add_action('widgets_init', function () {
    $config = [
        'before_widget' => '<section class="widget %1$s %2$s">',
        'after_widget' => '</section>',
        'before_title' => '<h3>',
        'after_title' => '</h3>',
    ];

    register_sidebar([
        'name' => __('Primary', 'sage'),
        'id' => 'sidebar-primary',
    ] + $config);

    register_sidebar([
        'name' => __('Footer', 'sage'),
        'id' => 'sidebar-footer',
    ] + $config);
});


/**
 * Receive the AN webhook for new actions.
 *
 * @return void
 */

// Create a custom endpoint in WordPress
add_action('rest_api_init', function () {
    $result = register_rest_route('actionnetwork/v1', '/webhook', array(
        'methods' => 'POST',
        'callback' => __NAMESPACE__ . '\\handle_action_network_webhook',
        'permission_callback' => '__return_true',
    ));
    
    // Add a test route for debugging
    register_rest_route('actionnetwork/v1', '/test', array(
        'methods' => 'GET',
        'callback' => function() {
            return new \WP_REST_Response('Webhook endpoint is working!', 200);
        },
        'permission_callback' => '__return_true',
    ));

    // Frontend calls this (with the shared secret) to bump the live count after a
    // confirmed-new signup. The frontend decides new-vs-returning by checking AN
    // before submitting, so this endpoint just applies the increment.
    register_rest_route('actionnetwork/v1', '/count/increment', array(
        'methods' => 'POST',
        'callback' => __NAMESPACE__ . '\\handle_count_increment',
        'permission_callback' => '__return_true',
    ));
    
    // Debug logging
    if ($result) {
        error_log('Action Network webhook route registered successfully');
    } else {
        error_log('Failed to register Action Network webhook route');
    }
}, 99); // Higher priority to ensure it runs after theme setup

function handle_action_network_webhook($request) {
    // Counting now happens in the frontend submit flow, which checks Action Network
    // for an existing subscriber BEFORE submitting and only then bumps the count via
    // /count/increment. Signups through other channels (e.g. the AN-hosted form) are
    // picked up by the hourly reconciliation crawl instead. This endpoint is kept as a
    // harmless 200 so any AN-configured webhook doesn't log delivery failures, but it
    // intentionally does NOT touch the count (doing so would double-count site signups).
    error_log('Action Network webhook received (ignored — counting handled in submit flow): ' . json_encode($request->get_json_params()));
    return new \WP_REST_Response('OK', 200);
}

/**
 * Apply a single increment to the live subscriber count.
 *
 * Called by the frontend after a confirmed-new signup, authenticated with the shared
 * AN_COUNT_SECRET. The frontend has already decided new-vs-returning, so we just add 1.
 */
function handle_count_increment($request) {
    $secret = defined('AN_COUNT_SECRET') ? AN_COUNT_SECRET : '';
    $provided = (string) $request->get_header('X-Count-Secret');

    // Fail closed: no secret configured, or mismatch → reject.
    if ($secret === '' || !hash_equals($secret, $provided)) {
        return new \WP_Error('forbidden', 'Invalid or missing secret', array('status' => 403));
    }

    increment_subscriber_count();

    return new \WP_REST_Response(array('count' => (int) get_option('an_subscriber_count', 0)), 200);
}

/**
 * Counter management
 */
function increment_subscriber_count() {
    $current = get_option('an_subscriber_count', 0);
    update_option('an_subscriber_count', $current + 1);
    update_option('an_subscriber_count_timestamp', time());
    error_log('Subscriber count incremented to: ' . ($current + 1));
}

function decrement_subscriber_count() {
    $current = get_option('an_subscriber_count', 0);
    update_option('an_subscriber_count', max(0, $current - 1));
    update_option('an_subscriber_count_timestamp', time());
    error_log('Subscriber count decremented to: ' . max(0, $current - 1));
}

/**
 * Verify webhook signature from Action Network
 */
function verify_webhook_signature($request) {
    // Action Network webhook signature verification
    // Check if Action Network provides a signature header
    $signature = $request->get_header('X-Action-Network-Signature');
    
    if (!$signature) {
        // If no signature is provided, you might want to verify by other means
        // For now, we'll allow it but log it
        error_log('Action Network webhook received without signature');
        return true; // You may want to change this to false for production
    }
    
    // If Action Network provides a secret for signature verification
    $webhook_secret = defined('AN_WEBHOOK_SECRET') ? AN_WEBHOOK_SECRET : '';
    
    if (!$webhook_secret) {
        error_log('No webhook secret configured for Action Network');
        return true; // Allow for now, but should be false in production
    }
    
    // Verify the signature (implementation depends on Action Network's method)
    $body = $request->get_body();
    $calculated_signature = hash_hmac('sha256', $body, $webhook_secret);
    
    return hash_equals($signature, $calculated_signature);
}

/**
 * Action Network subscriber recount.
 *
 * Counting every subscriber means walking the entire /people collection, which is
 * far too slow to do inside a web request (it used to run inline on the admin page
 * and hang the backend). Instead it runs as a resumable background job: each cron
 * tick fetches a handful of pages, persists a running total + the next page URL, and
 * reschedules itself until the collection is exhausted. No single request runs long.
 */
const AN_RECOUNT_HOOK = 'an_process_recount_batch';
const AN_RECOUNT_BATCH_PAGES = 10;    // pages fetched per background tick
const AN_RECOUNT_MAX_PAGES = 10000;   // hard safety bound against runaway pagination

/**
 * Begin (or restart) a full subscriber recount in the background.
 *
 * @param bool $force Start even if a crawl appears to be running.
 * @return bool Whether a new crawl was started.
 */
function start_subscriber_recount($force = false) {
    if (!defined('AN_KEY') || !AN_KEY) {
        error_log('No Action Network API key configured');
        return false;
    }

    $state = get_option('an_recount_state', []);

    // Don't stack crawls: if one is genuinely active (touched in the last 10 min), skip.
    if (!$force && !empty($state['running']) && (time() - ($state['updated'] ?? 0) < 600)) {
        return false;
    }

    update_option('an_recount_state', [
        'running'  => true,
        'next_url' => 'https://actionnetwork.org/api/v2/people',
        'total'    => 0,
        'pages'    => 0,
        'started'  => time(),
        'updated'  => time(),
        'finished' => 0,
        'error'    => '',
    ], false);

    schedule_recount_tick();
    return true;
}

/**
 * Ensure a background tick is queued and nudge WP-Cron to run it now.
 */
function schedule_recount_tick($delay = 0) {
    if (!wp_next_scheduled(AN_RECOUNT_HOOK)) {
        wp_schedule_single_event(time() + $delay, AN_RECOUNT_HOOK);
    }
    spawn_cron();
}

/**
 * Process one batch of pages, then reschedule until the collection is exhausted.
 */
add_action(AN_RECOUNT_HOOK, __NAMESPACE__ . '\\process_recount_batch');
function process_recount_batch() {
    $state = get_option('an_recount_state', []);
    if (empty($state['running'])) {
        return;
    }

    $an_key = defined('AN_KEY') ? AN_KEY : '';
    if (!$an_key) {
        $state['running'] = false;
        $state['error'] = 'No Action Network API key configured';
        update_option('an_recount_state', $state, false);
        return;
    }

    @set_time_limit(120);
    $pages_this_run = 0;

    while (!empty($state['next_url'])
        && $pages_this_run < AN_RECOUNT_BATCH_PAGES
        && $state['pages'] < AN_RECOUNT_MAX_PAGES) {

        $response = wp_remote_get($state['next_url'], [
            'headers' => [
                'OSDI-API-Token' => $an_key,
                'Content-Type'   => 'application/json',
            ],
            'timeout' => 30,
        ]);

        // Transient network error: keep state, retry shortly without losing progress.
        if (is_wp_error($response)) {
            error_log('AN recount network error: ' . $response->get_error_message());
            $state['updated'] = time();
            update_option('an_recount_state', $state, false);
            schedule_recount_tick(60);
            return;
        }

        $status_code = wp_remote_retrieve_response_code($response);

        // Rate limited: back off and resume from the same page.
        if ($status_code === 429) {
            error_log('AN recount rate limited; backing off');
            $state['updated'] = time();
            update_option('an_recount_state', $state, false);
            schedule_recount_tick(120);
            return;
        }

        if ($status_code !== 200) {
            $state['running'] = false;
            $state['error'] = 'Action Network API returned status ' . $status_code;
            update_option('an_recount_state', $state, false);
            error_log('AN recount aborted: ' . $state['error']);
            return;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!$data || !isset($data['_embedded']['osdi:people'])) {
            $state['next_url'] = null;
            break;
        }

        // Count each person once if any of their emails is subscribed.
        foreach ($data['_embedded']['osdi:people'] as $person) {
            if (!empty($person['email_addresses']) && is_array($person['email_addresses'])) {
                foreach ($person['email_addresses'] as $email) {
                    if (($email['status'] ?? '') === 'subscribed') {
                        $state['total']++;
                        break;
                    }
                }
            }
        }

        $state['next_url'] = $data['_links']['next']['href'] ?? null;
        $state['pages']++;
        $state['updated'] = time();
        $pages_this_run++;

        usleep(250000); // 0.25s — stay under Action Network's 4 calls/sec limit
    }

    update_option('an_recount_state', $state, false);

    if (empty($state['next_url']) || $state['pages'] >= AN_RECOUNT_MAX_PAGES) {
        // Done — publish the final count.
        $state['running'] = false;
        $state['finished'] = time();
        update_option('an_recount_state', $state, false);
        update_option('an_subscriber_count', $state['total']);
        update_option('an_subscriber_count_timestamp', time());
        update_option('an_last_verify', time());
        error_log('AN recount complete: ' . $state['total'] . ' subscribers across ' . $state['pages'] . ' pages');
    } else {
        // More pages remain — continue on the next tick.
        schedule_recount_tick();
    }
}

// Daily verification cron
add_action('verify_subscriber_count', __NAMESPACE__ . '\\verify_count_with_api');

function verify_count_with_api() {
    // Only run this once per day to avoid rate limiting
    $last_verify = get_option('an_last_verify', 0);
    if (time() - $last_verify < 86400) return; // 24 hours

    // Under WP-CLI / system cron there's no web-request timeout, so crawl the whole
    // collection in one pass. In a web context fall back to the batched background job.
    if (defined('WP_CLI') && WP_CLI) {
        run_full_recount_blocking();
    } else {
        start_subscriber_recount();
    }
}

/**
 * Crawl the entire /people collection synchronously and publish the count.
 *
 * Safe to run from WP-CLI or a system cron (no web-request timeout). The batched
 * background job (start_subscriber_recount) exists for the web/admin path instead.
 *
 * @return int|false Total subscribers, or false on failure.
 */
function run_full_recount_blocking() {
    $an_key = defined('AN_KEY') ? AN_KEY : '';
    if (!$an_key) {
        error_log('AN recount: no API key configured');
        return false;
    }

    @set_time_limit(0);

    $total = 0;
    $pages = 0;
    $url = 'https://actionnetwork.org/api/v2/people';

    while ($url && $pages < AN_RECOUNT_MAX_PAGES) {
        $response = wp_remote_get($url, [
            'headers' => [
                'OSDI-API-Token' => $an_key,
                'Content-Type'   => 'application/json',
            ],
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            error_log('AN recount network error: ' . $response->get_error_message());
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code === 429) {
            // Rate limited — back off and retry the same page.
            sleep(2);
            continue;
        }
        if ($status_code !== 200) {
            error_log('AN recount: API returned status ' . $status_code);
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!$data || !isset($data['_embedded']['osdi:people'])) {
            break;
        }

        foreach ($data['_embedded']['osdi:people'] as $person) {
            if (!empty($person['email_addresses']) && is_array($person['email_addresses'])) {
                foreach ($person['email_addresses'] as $email) {
                    if (($email['status'] ?? '') === 'subscribed') {
                        $total++;
                        break;
                    }
                }
            }
        }

        $url = $data['_links']['next']['href'] ?? null;
        $pages++;
        usleep(250000); // stay under Action Network's 4 calls/sec limit
    }

    update_option('an_subscriber_count', $total);
    update_option('an_subscriber_count_timestamp', time());
    update_option('an_last_verify', time());
    error_log("AN recount complete: $total subscribers across $pages pages");

    return $total;
}

/**
 * Schedule the verification cron job.
 *
 * Hooked to `init` (not `wp`) so it registers under WP-CLI, admin, and cron — a
 * headless site gets little front-end traffic, where the `wp` hook would fire.
 */
function schedule_subscriber_count_verification() {
    if (!wp_next_scheduled('verify_subscriber_count')) {
        wp_schedule_event(time(), 'daily', 'verify_subscriber_count');
    }
}
add_action('init', __NAMESPACE__ . '\\schedule_subscriber_count_verification');

/**
 * WP-CLI: `wp heatstrike recount` — force a full subscriber recount now.
 *
 * The robust trigger for a headless site: put this on a system cron and it never
 * depends on WP-Cron events being scheduled or loopback requests succeeding.
 */
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('heatstrike recount', function () {
        \WP_CLI::log('Starting full Action Network subscriber recount…');
        $count = run_full_recount_blocking();
        if ($count === false) {
            \WP_CLI::error('Recount failed — see the PHP error log for details.');
        }
        \WP_CLI::success("Subscriber count updated to {$count}.");
    });
}

/**
 * Initialize subscriber count if it doesn't exist
 */
function initialize_subscriber_count() {
    if (get_option('an_subscriber_count', false) === false) {
        // Seed with 0 immediately, then populate via the background recount so the
        // first request that hits this never blocks on a full API crawl.
        update_option('an_subscriber_count', 0);
        update_option('an_subscriber_count_timestamp', time());
        start_subscriber_recount();
    }
}
add_action('after_setup_theme', __NAMESPACE__ . '\\initialize_subscriber_count');

/**
 * Add GraphQL field for subscriber count
 */
add_action('graphql_register_types', function() {
    register_graphql_field('RootQuery', 'subscriberCount', [
        'type' => 'Int',
        'description' => 'Total number of Action Network subscribers',
        'resolve' => function() {
            return (int) get_option('an_subscriber_count', 0);
        }
    ]);
    
    register_graphql_field('RootQuery', 'subscriberCountTimestamp', [
        'type' => 'String',
        'description' => 'Last updated timestamp for subscriber count',
        'resolve' => function() {
            return get_option('an_subscriber_count_timestamp', '');
        }
    ]);
});

/**
 * Add admin interface for monitoring
 */
add_action('admin_menu', function() {
    add_options_page(
        'Action Network Stats',
        'AN Stats',
        'manage_options',
        'an-stats',
        __NAMESPACE__ . '\\render_an_stats_page'
    );
});

function render_an_stats_page() {
    $count = get_option('an_subscriber_count', 0);
    $timestamp = get_option('an_subscriber_count_timestamp', '');
    $last_verify = get_option('an_last_verify', 0);
    
    echo '<div class="wrap">';
    echo '<h1>Action Network Statistics</h1>';
    echo '<table class="form-table">';
    echo '<tr><th>Current Subscriber Count</th><td>' . number_format($count) . '</td></tr>';
    echo '<tr><th>Last Updated</th><td>' . ($timestamp ? date('Y-m-d H:i:s', $timestamp) : 'Never') . '</td></tr>';
    echo '<tr><th>Last Verification</th><td>' . ($last_verify ? date('Y-m-d H:i:s', $last_verify) : 'Never') . '</td></tr>';
    echo '</table>';
    
    if (current_user_can('manage_options')) {
        // Starting force_verify kicks off the background recount, then redirects to a
        // clean URL so refreshing the progress view doesn't keep restarting the crawl.
        if (isset($_GET['force_verify'])) {
            start_subscriber_recount(true);
            echo '<div class="notice notice-info"><p>Subscriber recount started in the background.</p></div>';
            echo '<meta http-equiv="refresh" content="3; url=' . esc_url(admin_url('options-general.php?page=an-stats')) . '">';
        }

        $state = get_option('an_recount_state', []);

        if (!empty($state['running'])) {
            // Still crawling — show progress and auto-refresh; nudge cron each view.
            schedule_recount_tick();
            echo '<div class="notice notice-info"><p><strong>Recount in progress…</strong> '
                . number_format($state['total'] ?? 0) . ' subscribers counted so far across '
                . number_format($state['pages'] ?? 0) . ' pages.</p></div>';
            echo '<p><em>This page refreshes automatically. You can safely navigate away — it keeps running in the background.</em></p>';
            echo '<meta http-equiv="refresh" content="5">';
        } else {
            if (!empty($state['error'])) {
                echo '<div class="notice notice-error"><p>Last recount failed: ' . esc_html($state['error']) . '</p></div>';
            } elseif (!empty($state['finished'])) {
                echo '<div class="notice notice-success"><p>Last recount finished '
                    . esc_html(date('Y-m-d H:i:s', $state['finished'])) . ' — '
                    . number_format($state['total'] ?? 0) . ' subscribers.</p></div>';
            }
            echo '<p><a href="' . esc_url(admin_url('options-general.php?page=an-stats&force_verify=1')) . '" class="button button-primary">Force Full Recount</a></p>';
        }
    }

    echo '</div>';
}

/**
 * Register custom GraphQL fields for ticker number block.
 */
add_action('graphql_register_types', function () {
    // Add current count field (base subscriber count only, no increment)
    register_graphql_field('AcfTickerNumber', 'currentCount', [
        'type' => 'Int',
        'description' => 'The current base subscriber count from Action Network',
        'resolve' => function ($root, $args, $context, $info) {
            // Return just the base count from WordPress options
            return (int) get_option('an_subscriber_count', 0);
        }
    ]);
    
    // Add last updated timestamp field
    register_graphql_field('AcfTickerNumber', 'lastUpdated', [
        'type' => 'String',
        'description' => 'When the subscriber count was last updated (ISO 8601 format)',
        'resolve' => function ($root, $args, $context, $info) {
            $timestamp = get_option('an_subscriber_count_timestamp', '');
            
            if ($timestamp) {
                return date('c', $timestamp); // ISO 8601 format
            }
            
            return null;
        }
    ]);
});

/**
 * Fix FaustWP media redirect issue.
 * Disable media URL redirects so images serve from backend.
 */
add_filter('faustwp_rewrite_image_url', '__return_false');
add_filter('faustwp_rewrite_media_url', '__return_false');