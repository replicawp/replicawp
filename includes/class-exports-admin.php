<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class ExportsAdmin {

  const SLUG = 'replicawp-exports';

  public function hooks(): void {
    add_action('admin_menu', [$this, 'adminMenu']);
    add_action('admin_post_replicawp_delete_export', [$this, 'handleDelete']);
  }

  public function adminMenu(): void {
    // Change parent slug if yours differs (e.g. 'replicawp')
    add_submenu_page(
      'tools.php',                 // parent
      'ReplicaWP Exports',
      'ReplicaWP Exports',
      'manage_options',
      self::SLUG,
      [$this, 'render']
    );
  }

  public function render(): void {
    if (!current_user_can('manage_options')) {
      wp_die('Unauthorized');
    }

    $exports = $this->listExports();

    echo '<div class="wrap">';
    echo '<h1>ReplicaWP Exports</h1>';

    if (isset($_GET['deleted']) && $_GET['deleted'] === '1') {
      echo '<div class="notice notice-success"><p>Export deleted.</p></div>';
    }

    echo '<table class="widefat striped" style="max-width: 1100px;">';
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
    echo '</div>';
  }

  public function handleDelete(): void {
    if (!current_user_can('manage_options')) {
      wp_die('Unauthorized');
    }

    $jobId = sanitize_text_field($_GET['job_id'] ?? '');
    if ($jobId === '') {
      wp_die('Missing job_id');
    }

    check_admin_referer('replicawp_delete_export_' . $jobId);

    $upload = wp_upload_dir();
    $baseDir = trailingslashit($upload['basedir']) . 'replicawp/';
    $jobDir  = $baseDir . $jobId;

    if (is_dir($jobDir)) {
      $this->rrmdir($jobDir);
    }

    wp_safe_redirect(admin_url('tools.php?page=' . self::SLUG . '&deleted=1'));
    exit;
  }

  private function listExports(): array {
    $upload = wp_upload_dir();
    $baseDir = trailingslashit($upload['basedir']) . 'replicawp/';
    $baseUrl = trailingslashit($upload['baseurl']) . 'replicawp/';

    if (!is_dir($baseDir)) return [];

    $exports = [];
    $jobDirs = glob($baseDir . '*', GLOB_ONLYDIR) ?: [];

    foreach ($jobDirs as $dir) {
      $jobId = basename($dir);
      $zipFiles = glob($dir . '/*.zip') ?: [];
      if (empty($zipFiles)) continue;

      // pick the first zip (your naming is {jobId}.zip)
      $zipPath = $zipFiles[0];
      $size = @filesize($zipPath) ?: 0;
      $mtime = @filemtime($zipPath) ?: 0;

      $exports[] = [
        'job_id' => $jobId,
        'zip_path' => $zipPath,
        'created_ts' => $mtime,
        'created_human' => $mtime ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $mtime) : '—',
        'size_bytes' => $size,
        'size_human' => size_format($size),
        'download_url' => $baseUrl . rawurlencode($jobId) . '/' . rawurlencode(basename($zipPath)),
      ];
    }

    // newest first
    usort($exports, fn($a, $b) => ($b['created_ts'] <=> $a['created_ts']));
    return $exports;
  }

  private function rrmdir(string $dir): void {
    $items = @scandir($dir);
    if (!$items) return;

    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;
      $path = $dir . DIRECTORY_SEPARATOR . $item;

      if (is_dir($path)) {
        $this->rrmdir($path);
      } else {
        @unlink($path);
      }
    }
    @rmdir($dir);
  }
}