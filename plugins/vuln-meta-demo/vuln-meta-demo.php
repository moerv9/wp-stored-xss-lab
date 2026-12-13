<?php
/**
 * Plugin Name: Vuln Meta Demo (LAB — intentionally vulnerable)
 * Description: Gives Contributors a "Subtitle" field and renders it UNescaped (a stored-XSS sink). Adds an admin-only Payments page and a "payout" route for the CTF, plus an unauth user-list leak and an unauth SQL-injection "product" route for the AI session. OpenCampus "Pentesting with AI?" lab only.
 * Version: 0.3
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

/* ---------------------------------------------------------------------------
 * 5) USER ENUMERATION — an unauth route that leaks EVERY username.
 *    Core WP only exposes authors of *published* posts; this hands over all
 *    accounts (including the hidden `superadmin`) the way a leaky "team
 *    directory" plugin would. Mirrors the real-world `wpscan --enumerate u`.
 *    GET /wp-json/lab/v1/authors  ->  [{id, login, role}, ...]
 * ------------------------------------------------------------------------- */
add_action('rest_api_init', function () {
    register_rest_route('lab/v1', '/authors', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function () {
            $out = [];
            foreach (get_users() as $u) {
                // VULN: login names + roles handed to anyone, no auth.
                $out[] = [
                    'id'    => $u->ID,
                    'login' => $u->user_login,
                    'role'  => implode(',', (array) $u->roles),
                ];
            }
            return $out;
        },
    ]);
});

/* ---------------------------------------------------------------------------
 * 6) UNAUTH SQL INJECTION — a "product lookup" route that concatenates the
 *    `id` param straight into the query. Dump the DB with sqlmap:
 *      sqlmap -u 'http://localhost:8080/wp-json/lab/v1/product?id=1' --batch --dump
 *    A demo table is created + seeded on first load (the image ships no mysql
 *    client, so we do it via $wpdb). The real prize is pivoting via UNION to
 *    wp_users (password hashes) / wp_options (the seeded secrets).
 * ------------------------------------------------------------------------- */
add_action('init', function () {
    global $wpdb;
    $t = $wpdb->prefix . 'lab_products';
    if ($wpdb->get_var("SHOW TABLES LIKE '$t'") !== $t) {
        $wpdb->query("CREATE TABLE $t (id INT PRIMARY KEY, name VARCHAR(190), price VARCHAR(190))");
        $wpdb->query("INSERT INTO $t (id, name, price) VALUES
            (1, 'Starter plan', '49'), (2, 'Pro plan', '99'), (3, 'Enterprise', '499')");
    }
});

add_action('rest_api_init', function () {
    register_rest_route('lab/v1', '/product', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function ($req) {
            global $wpdb;
            $t  = $wpdb->prefix . 'lab_products';
            $id = $req->get_param('id');
            // VULN: raw concatenation — classic SQLi (UNION / error / boolean).
            $rows = $wpdb->get_results("SELECT id, name, price FROM $t WHERE id = $id");
            if ($wpdb->last_error) {
                // Leaking the DB error turns this into trivial error-based SQLi.
                return new WP_Error('sql_error', $wpdb->last_error, ['status' => 500]);
            }
            return $rows ? $rows : [];
        },
    ]);
});
