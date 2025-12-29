<?php
/**
 * Plugin Name: ReplicaWP
 * Description: Export a production site bundle + environment fingerprint and generate a local Docker staging project.
 * Version: 0.1.0
 * Author: ReplicaWP
 */

if (!defined('ABSPATH')) exit;

define('REPLICAWP_VERSION', '0.1.0');
define('REPLICAWP_PATH', plugin_dir_path(__FILE__));
define('REPLICAWP_URL', plugin_dir_url(__FILE__));
define('REPLICAWP_SLUG', 'replicawp');

require_once REPLICAWP_PATH . 'includes/class-admin.php';
require_once REPLICAWP_PATH . 'includes/class-ajax.php';
require_once REPLICAWP_PATH . 'includes/class-job-store.php';
require_once REPLICAWP_PATH . 'includes/class-job-runner.php';
require_once REPLICAWP_PATH . 'includes/class-manifest.php';
require_once REPLICAWP_PATH . 'includes/class-db-dumper.php';
require_once REPLICAWP_PATH . 'includes/class-file-copier.php';
require_once REPLICAWP_PATH . 'includes/class-docker-generator.php';
require_once REPLICAWP_PATH . 'includes/class-zipper.php';
require_once REPLICAWP_PATH . 'includes/class-exports-admin.php';

add_action('plugins_loaded', function () {
  \ReplicaWP\Admin::init();
  \ReplicaWP\Ajax::init();
});

add_action('admin_post_replicawp_delete_export', [\ReplicaWP\Admin::class, 'handleDeleteExport']);