<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class FileCopier {
  private array $excludeTop = [
    'cache', 'w3tc-cache', 'wp-rocket-cache', 'litespeed', 'updraft', 'backup', 'backups',
    'ai1wm-backups', 'wpvividbackups', 'backwpup', 'logs', 'replicawp',
  ];

  private array $excludeExt = [
    'zip', 'tar', 'gz', 'rar',
  ];

  public function scan(string $srcBase): array {
    $srcBase = rtrim($srcBase, DIRECTORY_SEPARATOR);
    $list = [];

    $it = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($srcBase, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($it as $file) {
      if ($file->isDir()) continue;

      $path = $file->getPathname();
      $rel = ltrim(str_replace($srcBase, '', $path), DIRECTORY_SEPARATOR);

      $parts = explode(DIRECTORY_SEPARATOR, $rel);
      if (!empty($parts[0]) && in_array($parts[0], $this->excludeTop, true)) continue;

      $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
      if ($ext && in_array($ext, $this->excludeExt, true)) continue;

      $list[] = $rel;
    }

    return $list;
  }

  public function scanActiveThemePluginsUploads(array $manifest = []): array {
    $base = rtrim(WP_CONTENT_DIR, DIRECTORY_SEPARATOR);

    $list = [];

    // uploads
    if (is_dir($base . DIRECTORY_SEPARATOR . 'uploads')) {
      $u = $this->scan($base . DIRECTORY_SEPARATOR . 'uploads');
      foreach ($u as $rel) $list[] = 'uploads' . DIRECTORY_SEPARATOR . $rel;
    }

    // themes (active + parent)
    $stylesheet = (string)($manifest['site']['theme_stylesheet'] ?? '');
    $template   = (string)($manifest['site']['theme_template'] ?? '');

    if ($stylesheet && is_dir($base . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $stylesheet)) {
      $t = $this->scan($base . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $stylesheet);
      foreach ($t as $rel) $list[] = 'themes' . DIRECTORY_SEPARATOR . $stylesheet . DIRECTORY_SEPARATOR . $rel;
    }

    if ($template && $template !== $stylesheet && is_dir($base . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $template)) {
      $pt = $this->scan($base . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $template);
      foreach ($pt as $rel) $list[] = 'themes' . DIRECTORY_SEPARATOR . $template . DIRECTORY_SEPARATOR . $rel;
    }

    // active plugins only
    $active = (array) get_option('active_plugins', []);
    $pluginDirs = [];

    foreach ($active as $pluginFile) {
      $dir = dirname((string)$pluginFile);
      if ($dir === '.' || $dir === '') continue; // single-file plugin: handle below
      $pluginDirs[$dir] = true;
    }

    // folders
    foreach (array_keys($pluginDirs) as $dir) {
      $abs = $base . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . $dir;
      if (!is_dir($abs)) continue;
      $p = $this->scan($abs);
      foreach ($p as $rel) $list[] = 'plugins' . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $rel;
    }

    // single-file plugins directly under wp-content/plugins
    foreach ($active as $pluginFile) {
      $pluginFile = (string)$pluginFile;
      if (dirname($pluginFile) !== '.') continue;
      $abs = $base . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . $pluginFile;
      if (is_file($abs)) $list[] = 'plugins' . DIRECTORY_SEPARATOR . $pluginFile;
    }

    return array_values(array_unique($list));
  }

  public function copyChunk(array $relPaths, string $srcBase, string $destBase): int {
    $srcBase = rtrim($srcBase, DIRECTORY_SEPARATOR);
    $destBase = rtrim($destBase, DIRECTORY_SEPARATOR);
    wp_mkdir_p($destBase);

    $copied = 0;
    foreach ($relPaths as $rel) {
      $src = $srcBase . DIRECTORY_SEPARATOR . $rel;
      $dest = $destBase . DIRECTORY_SEPARATOR . $rel;

      if (!file_exists($src) || !is_file($src)) continue;

      $dir = dirname($dest);
      if (!is_dir($dir)) wp_mkdir_p($dir);

      if (@copy($src, $dest)) $copied++;
    }

    return $copied;
  }
}