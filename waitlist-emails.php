<?php
/**
 * Plugin Name: Waitlist Emails (CF7)
 * Description: Stores unique waitlist emails from Contact Form 7 and shows them in WP admin.
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) exit;

class Waitlist_Emails_CF7 {
  const TABLE = 'waitlist_emails';

  public static function init() {
    register_activation_hook(__FILE__, [__CLASS__, 'activate']);
    add_action('admin_menu', [__CLASS__, 'admin_menu']);
    add_action('wpcf7_before_send_mail', [__CLASS__, 'capture_cf7_email']);
    add_action('admin_post_waitlist_emails_export', [__CLASS__, 'export_csv']);
  }

  public static function table_name() {
    global $wpdb;
    return $wpdb->prefix . self::TABLE;
  }

  public static function activate() {
    global $wpdb;
    $table = self::table_name();
    $charset = $wpdb->get_charset_collate();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = "CREATE TABLE $table (
      id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
      email VARCHAR(255) NOT NULL,
      source VARCHAR(255) NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY  (id),
      UNIQUE KEY email (email)
    ) $charset;";

    dbDelta($sql);
  }

  public static function capture_cf7_email($contact_form) {

    $submission = WPCF7_Submission::get_instance();
    if (!$submission) return;

    $data = $submission->get_posted_data();
    if (!$data) return;

    $email = '';
    foreach ($data as $key => $value) {
      if (is_string($value) && preg_match('/^email/i', (string)$key)) {
        $email = trim((string)$value);
        break;
      }
    }
    if (!$email) return;

    $email = sanitize_email($email);
    if (!is_email($email)) return;

    global $wpdb;
    $table = self::table_name();

    $wpdb->query(
      $wpdb->prepare(
        "INSERT IGNORE INTO $table (email, source) VALUES (%s, %s)",
        $email,
        'CF7'
      )
    );
  }

  public static function admin_menu() {
    add_menu_page(
      'Waitlist Emails',
      'Waitlist Emails',
      'manage_options',
      'waitlist-emails',
      [__CLASS__, 'admin_page'],
      'dashicons-email',
      26
    );
  }

  public static function admin_page() {
    if (!current_user_can('manage_options')) return;

    global $wpdb;
    $table = self::table_name();

    $q = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $page = isset($_GET['paged']) ? max(1, (int)$_GET['paged']) : 1;
    $per_page = 50;
    $offset = ($page - 1) * $per_page;

    $where = "1=1";
    $params = [];
    if ($q !== '') {
      $where .= " AND email LIKE %s";
      $params[] = '%' . $wpdb->esc_like($q) . '%';
    }

    $count_sql = "SELECT COUNT(*) FROM $table WHERE $where";
    $total = (int) $wpdb->get_var($params ? $wpdb->prepare($count_sql, ...$params) : $count_sql);

    $rows_sql = "SELECT id, email, source, created_at FROM $table WHERE $where ORDER BY created_at DESC LIMIT %d OFFSET %d";
    if ($params) {
      $rows = $wpdb->get_results($wpdb->prepare($rows_sql, ...array_merge($params, [$per_page, $offset])));
    } else {
      $rows = $wpdb->get_results($wpdb->prepare($rows_sql, $per_page, $offset));
    }

    $total_pages = max(1, (int)ceil($total / $per_page));

    $export_url = wp_nonce_url(
      admin_url('admin-post.php?action=waitlist_emails_export'),
      'waitlist_emails_export'
    );

    ?>
    <div class="wrap">
      <h1>Waitlist Emails</h1>

      <form method="get" style="margin: 12px 0;">
        <input type="hidden" name="page" value="waitlist-emails" />
        <input type="search" name="s" value="<?php echo esc_attr($q); ?>" placeholder="Search email..." />
        <button class="button">Search</button>
        <a class="button button-primary" href="<?php echo esc_url($export_url); ?>" style="margin-left:8px;">Export CSV</a>
      </form>

      <p>Total: <strong><?php echo (int)$total; ?></strong></p>

      <table class="widefat fixed striped">
        <thead>
          <tr>
            <th style="width:80px;">ID</th>
            <th>Email</th>
            <th style="width:120px;">Source</th>
            <th style="width:200px;">Created</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="4">No emails yet.</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td><?php echo (int)$r->id; ?></td>
                <td><?php echo esc_html($r->email); ?></td>
                <td><?php echo esc_html($r->source ?: ''); ?></td>
                <td><?php echo esc_html($r->created_at); ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>

      <?php if ($total_pages > 1): ?>
        <div style="margin-top:12px;">
          <?php
            $base = add_query_arg(['page' => 'waitlist-emails', 's' => $q, 'paged' => '%#%'], admin_url('admin.php'));
            echo paginate_links([
              'base' => $base,
              'format' => '',
              'current' => $page,
              'total' => $total_pages,
              'prev_text' => '«',
              'next_text' => '»',
            ]);
          ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
  }

  public static function export_csv() {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('waitlist_emails_export');

    global $wpdb;
    $table = self::table_name();
    $rows = $wpdb->get_results("SELECT email, created_at FROM $table ORDER BY created_at DESC", ARRAY_A);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=waitlist-emails.csv');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['email', 'created_at']);
    foreach ($rows as $r) {
      fputcsv($out, [$r['email'], $r['created_at']]);
    }
    fclose($out);
    exit;
  }
}

Waitlist_Emails_CF7::init();
