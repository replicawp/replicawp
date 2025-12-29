<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class Ajax {
  public static function init(): void {
    add_action('wp_ajax_replicawp_start_job', [__CLASS__, 'start_job']);
    add_action('wp_ajax_replicawp_run_step', [__CLASS__, 'run_step']);
    add_action('wp_ajax_replicawp_site_overview', [__CLASS__, 'siteOverview']);
  }

  private static function guard(): void {
    if (!current_user_can('manage_options')) {
      wp_send_json_error(['message' => 'Forbidden'], 403);
    }
    check_ajax_referer('replicawp_nonce', 'nonce');
  }

  public static function start_job(): void {
    self::guard();

    $opts = [
      'export_wpcontent' => !empty($_POST['export_wpcontent']),
      'export_db'        => !empty($_POST['export_db']),
      'scrub_emails'     => !empty($_POST['scrub_emails']),
      'local_port'       => (int) ($_POST['local_port'] ?? 18080),
      'export_wpcontent' => !empty($_POST['export_wpcontent']),
      'wpcontent_mode'   => ($_POST['wpcontent_mode'] === 'all') ? 'all' : 'active',
    ];

    try {
      $store = new JobStore();
      $jobId = $store->create($opts);
      wp_send_json_success(['job_id' => $jobId]);
    } catch (\Throwable $e) {
      wp_send_json_error(['message' => $e->getMessage()]);
    }
  }

  public static function run_step(): void {
    self::guard();

    $jobId = sanitize_text_field($_POST['job_id'] ?? '');
    if (!$jobId) wp_send_json_error(['message' => 'Missing job_id']);

    try {
      $store = new JobStore();
      $job = $store->get($jobId);
      if (!$job) wp_send_json_error(['message' => 'Job not found']);

      $runner = new JobRunner($store);
      $job = $runner->runOneStep($jobId);

      wp_send_json_success([
        'job_id' => $jobId,
        'status' => $job['status'],
        'step' => $job['step'],
        'step_label' => $runner->labelForStep($job['step']),
        'progress_percent' => (int)($job['progress_percent'] ?? 0),
        'log_lines' => $job['log_lines'] ?? [],
        'download_url' => $job['download_url'] ?? null,
        'filename' => $job['filename'] ?? null,
        'error' => $job['error'] ?? null,
      ]);
    } catch (\Throwable $e) {
      wp_send_json_error(['message' => $e->getMessage()]);
    }
  }

  public static function siteOverview(): void {
    if (!current_user_can('manage_options')) {
      wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    check_ajax_referer('replicawp_nonce', 'nonce');

    $manifest = (new \ReplicaWP\Manifest())->build();

    wp_send_json_success([
      'site' => $manifest['site'] ?? [],
      'php'  => $manifest['php'] ?? [],
      'db'   => $manifest['db'] ?? [],
    ]);
  }
}