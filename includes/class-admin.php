<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class Admin {
  public static function init(): void {
    add_action('admin_menu', [__CLASS__, 'menu']);
    add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
  }

  public static function menu(): void {
    add_management_page(
      'ReplicaWP',
      'ReplicaWP',
      'manage_options',
      REPLICAWP_SLUG,
      [__CLASS__, 'render']
    );
  }

  public static function assets(string $hook): void {
    if ($hook !== 'tools_page_' . REPLICAWP_SLUG) return;

    wp_enqueue_style('replicawp-admin', REPLICAWP_URL . 'assets/admin.css', [], REPLICAWP_VERSION);
    wp_enqueue_script('replicawp-admin', REPLICAWP_URL . 'assets/admin.js', ['jquery'], REPLICAWP_VERSION, true);

    wp_localize_script('replicawp-admin', 'ReplicaWP', [
      'ajaxUrl' => admin_url('admin-ajax.php'),
      'nonce'   => wp_create_nonce('replicawp_nonce'),
    ]);
  }

  private static function renderExportsTab(): void {
    if (!current_user_can('manage_options')) {
      wp_die('Unauthorized');
    }

    $exports = self::listExports();

    echo '<table class="widefat striped" style="max-width:1100px;margin-top:12px">';
    echo '<thead><tr>';
    echo '<th>Job ID</th>';
    echo '<th>Created</th>';
    echo '<th>Size</th>';
    echo '<th>Download</th>';
    echo '<th>Actions</th>';
    echo '</tr></thead><tbody>';

    if (empty($exports)) {
      echo '<tr><td colspan="5">No exports found.</td></tr>';
    } else {
      foreach ($exports as $e) {
        $deleteUrl = wp_nonce_url(
          admin_url('admin-post.php?action=replicawp_delete_export&job_id=' . urlencode($e['job_id'])),
          'replicawp_delete_export_' . $e['job_id']
        );

        echo '<tr>';
        echo '<td><code>' . esc_html($e['job_id']) . '</code></td>';
        echo '<td>' . esc_html($e['created_human']) . '</td>';
        echo '<td>' . esc_html($e['size_human']) . '</td>';
        echo '<td><a class="button button-small" href="' . esc_url($e['download_url']) . '" target="_blank" rel="noopener">Download</a></td>';
        echo '<td><a class="button button-small button-link-delete" href="' . esc_url($deleteUrl) . '" onclick="return confirm(\'Delete this export?\')">Delete</a></td>';
        echo '</tr>';
      }
    }

    echo '</tbody></table>';
  }

private static function renderExportTab(): void {
  ?>
  <div class="wrap replicawp">
    <div class="replicawp-layout">

      <!-- LEFT -->
      <div class="replicawp-main">
        <p>Create a downloadable Docker-ready local replica (bundle + environment manifest).</p>


        <div class="replicawp-card">
          <h2>Export options</h2>

          <label class="replicawp-row">
            <input id="replicawp_local_port" value="8080">
            Local port
          </label>

          <label class="replicawp-row">
            <input type="checkbox" id="replicawp_export_wpcontent" checked>
            Export site files
          </label>

          <div id="replicawp_wpcontent_mode" style="margin-left:24px;">
            <label>
              <input type="radio" name="replicawp_wpcontent_mode" value="active" checked>
              Active theme, active plugins & uploads (recommended)
            </label><br>
            <label>
              <input type="radio" name="replicawp_wpcontent_mode" value="all">
              Entire <code>wp-content</code> folder
            </label>
          </div>

          <label class="replicawp-row">
            <input type="checkbox" id="replicawp_export_db" checked>
            Export database
          </label>

          <label class="replicawp-row">
            <input type="checkbox" id="replicawp_scrub_emails" checked>
            Replace user email addresses
          </label>

          <button class="button button-primary" id="replicawp_start">Create export</button>
          <span id="replicawp_status" class="replicawp-status"></span>

          <div id="replicawp_progress" class="replicawp-progress" style="display:none;">
            <div class="replicawp-progressbar">
              <div class="replicawp-progressbar-inner" style="width:0%"></div>
            </div>
            <pre id="replicawp_log" class="replicawp-log"></pre>
          </div>

          <div id="replicawp_result" style="display:none;"></div>

          <div id="replicawp_run_wrap" style="display:none; margin-top:12px;">
            <div style="display:flex; gap:10px; align-items:center; margin-bottom:6px;">
              <strong>Local run</strong>
              <button class="button" id="replicawp_copy_run" type="button">Copy</button>
              <span id="replicawp_copy_run_status" style="opacity:.8;"></span>
            </div>

            <input
              type="text"
              id="replicawp_run_command"
              readonly
              value="chmod +x init.sh && ./init.sh"
              style="width:100%; font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New', monospace;"
            />
          </div>
        </div>
      </div>

    

    </div>
  </div>
  <?php
}

  private static function listExports(): array {
    $upload = wp_upload_dir();
    $baseDir = trailingslashit($upload['basedir']) . 'replicawp/';
    $baseUrl = trailingslashit($upload['baseurl']) . 'replicawp/';

    if (!is_dir($baseDir)) return [];

    $exports = [];
    $jobDirs = glob($baseDir . '*', GLOB_ONLYDIR) ?: [];

    foreach ($jobDirs as $dir) {
      $jobId = basename($dir);
      $zipFiles = glob($dir . '/*.zip') ?: [];
      if (!$zipFiles) continue;

      $zipPath = $zipFiles[0];
      $size = @filesize($zipPath) ?: 0;
      $mtime = @filemtime($zipPath) ?: 0;

      $exports[] = [
        'job_id' => $jobId,
        'created_ts' => $mtime,
        'created_human' => $mtime ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $mtime) : '—',
        'size_human' => size_format($size),
        'download_url' => $baseUrl . rawurlencode($jobId) . '/' . rawurlencode(basename($zipPath)),
      ];
    }

    usort($exports, fn($a, $b) => ($b['created_ts'] <=> $a['created_ts']));
    return $exports;
  }

  public static function handleDeleteExport(): void {
    if (!current_user_can('manage_options')) {
      wp_die('Unauthorized');
    }

    $jobId = sanitize_text_field($_GET['job_id'] ?? '');
    if ($jobId === '') wp_die('Missing job_id');

    check_admin_referer('replicawp_delete_export_' . $jobId);

    $upload = wp_upload_dir();
    $jobDir = trailingslashit($upload['basedir']) . 'replicawp/' . $jobId;

    if (is_dir($jobDir)) {
      self::rrmdir($jobDir);
    }

    wp_safe_redirect(admin_url('tools.php?page=replicawp&tab=exports&deleted=1'));
    exit;
  }

  private static function rrmdir(string $dir): void {
    $items = @scandir($dir);
    if (!$items) return;

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;
      $path = $dir . DIRECTORY_SEPARATOR . $item;

      if (is_dir($path)) self::rrmdir($path);
      else @unlink($path);
    }
    @rmdir($dir);
  }

  public static function render(): void {
    if (!current_user_can('manage_options')) return;

    $tab = sanitize_key($_GET['tab'] ?? 'export'); // export | exports

    echo '<div class="wrap">';
    echo '<h1>ReplicaWP</h1>';

    echo '<h2 class="nav-tab-wrapper">';
    echo '<a class="nav-tab ' . ($tab === 'export' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('tools.php?page=replicawp&tab=export')) . '">Create</a>';
    echo '<a class="nav-tab ' . ($tab === 'exports' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('tools.php?page=replicawp&tab=exports')) . '">Replicas</a>';
    echo '</h2>';

    if (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
      echo '<div class="notice notice-success"><p>Export deleted.</p></div>';
    }

    if ($tab === 'exports') {
      self::renderExportsTab();
      echo '</div>';
      return;
    }

    // default tab = export
    self::renderExportTab(); // <-- move your existing export UI into this method
    echo '</div>';

  }
}