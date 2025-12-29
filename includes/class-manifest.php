<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class Manifest {
  public function build(): array {
    global $wpdb;

    $dbVersion = $wpdb->get_var('SELECT VERSION()');
    $serverSoftware = $_SERVER['SERVER_SOFTWARE'] ?? '';
    $theme = wp_get_theme();

    // DB size (bytes) + table count for current database
    $dbName = (string) $wpdb->dbname;
    $sizeRow = $wpdb->get_row(
      $wpdb->prepare(
        "SELECT
            SUM(data_length + index_length) AS bytes,
            COUNT(*) AS tables
         FROM information_schema.tables
         WHERE table_schema = %s",
        $dbName
      ),
      ARRAY_A
    );

    return [
      'replicawp' => [
        'version' => REPLICAWP_VERSION,
        'generated_at_utc' => gmdate('c'),
      ],
      'site' => [
        'home' => home_url(),
        'siteurl' => site_url(),
        'wp_version' => get_bloginfo('version'),
        'is_multisite' => is_multisite(),
        'theme_stylesheet' => $theme->get_stylesheet(),
        'theme_template' => $theme->get_template(),
        'theme_name' => $theme->get('Name'),
        'theme_version' => $theme->get('Version'),
      ],
      'php' => [
        'version' => PHP_VERSION,
        'extensions' => array_values(array_unique(get_loaded_extensions())),
        'ini' => [
          'memory_limit' => ini_get('memory_limit'),
          'max_execution_time' => ini_get('max_execution_time'),
          'upload_max_filesize' => ini_get('upload_max_filesize'),
          'post_max_size' => ini_get('post_max_size'),
        ],
      ],
      'server' => [
        'server_software' => $serverSoftware,
      ],
      'db' => [
        'name' => $dbName,
        'version' => $dbVersion,
        'prefix' => $wpdb->prefix,
        'charset' => $wpdb->charset,
        'collate' => $wpdb->collate,
        'tables' => (int) ($sizeRow['tables'] ?? 0),
        'size_bytes' => (int) ($sizeRow['bytes'] ?? 0),
      ],
      'wp' => [
        'active_theme' => $theme->get('Name'),
        'active_plugins' => array_values((array) get_option('active_plugins', [])),
        'mu_plugins' => array_values(array_keys(get_mu_plugins())),
      ],
    ];
  }
}