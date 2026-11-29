<?php
/**
 * Plugin Name: Vuln Meta Demo (LAB — intentionally vulnerable)
 * Description: Gives Contributors a "Subtitle" field and renders it UNescaped (a stored-XSS sink). Adds an admin-only Payments page and a "payout" route for the CTF. OpenCampus "Pentesting with AI?" lab only.
 * Version: 0.2
 */

if (!defined('ABSPATH')) { exit; }

/* ---------------------------------------------------------------------------
 * 1) A "Subtitle" field a Contributor can set on their own post.
 * ------------------------------------------------------------------------- */
add_action('add_meta_boxes', function () {
    add_meta_box('vmd_subtitle', 'Subtitle (lab)', function ($post) {
        wp_nonce_field('vmd_save', 'vmd_nonce');
        $v = get_post_meta($post->ID, 'subtitle', true);
        echo '<input type="text" name="vmd_subtitle" style="width:100%" value="' . esc_attr($v) . '">';
        echo '<p class="description">Shown under the title.</p>';
    }, 'post', 'normal', 'high');
});

add_action('save_post', function ($post_id) {
    if (!isset($_POST['vmd_nonce']) || !wp_verify_nonce($_POST['vmd_nonce'], 'vmd_save')) { return; }
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) { return; }
    if (!current_user_can('edit_post', $post_id)) { return; }
    if (isset($_POST['vmd_subtitle'])) {
        // VULN: stored exactly as typed — no sanitisation.
        update_post_meta($post_id, 'subtitle', wp_unslash($_POST['vmd_subtitle']));
    }
});

/* ---------------------------------------------------------------------------
 * 2) THE SINK — the subtitle is echoed WITHOUT escaping, in two places:
 *    a) on the post itself (fires on Preview / view)
 *    b) in the admin's Posts list (fires when the admin reviews posts)
 * ------------------------------------------------------------------------- */
add_filter('the_content', function ($content) {
    $sub = get_post_meta(get_the_ID(), 'subtitle', true);
    if ($sub) {
        // VULN: no esc_html()
        $content = '<div class="demo-subtitle">' . $sub . '</div>' . $content;
    }
    return $content;
});

add_filter('manage_post_posts_columns', function ($cols) {
    $cols['subtitle'] = 'Subtitle';
    return $cols;
});
add_action('manage_post_posts_custom_column', function ($col, $post_id) {
    if ($col === 'subtitle') {
        // VULN: no esc_html() — runs in the admin's session when they open Posts.
        echo get_post_meta($post_id, 'subtitle', true);
    }
}, 10, 2);

/* ---------------------------------------------------------------------------
 * 3) LOOT #1 surface — an admin-only "Payments" page holding a secret key.
 *    (The key is seeded by setup/provision.sh as option `oc_stripe_key`.)
 * ------------------------------------------------------------------------- */
add_action('admin_menu', function () {
    add_options_page('Payments', 'Payments', 'manage_options', 'vmd-payments', function () {
        $key = get_option('oc_stripe_key', '(not set)');
        echo '<div class="wrap"><h1>Payment settings</h1>';
        echo '<p>Live secret key — keep private:</p>';
        echo '<p><code id="stripe-key">' . esc_html($key) . '</code></p>';
        echo '</div>';
    });
});

/* ---------------------------------------------------------------------------
 * 4) LOOT #1 "use it" — the payout route the stolen key unlocks.
 *    GET /wp-json/lab/v1/payout?key=<stolen key>  ->  the flag token.
 * ------------------------------------------------------------------------- */
add_action('rest_api_init', function () {
    register_rest_route('lab/v1', '/payout', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function ($req) {
            $key  = (string) $req->get_param('key');
            $real = (string) get_option('oc_stripe_key', '');
            if ($key !== '' && hash_equals($real, $key)) {
                return ['status' => 'payout authorised', 'token' => get_option('oc_payout_token', '')];
            }
            return new WP_Error('invalid_key', 'invalid key', ['status' => 403]);
        },
    ]);
});
