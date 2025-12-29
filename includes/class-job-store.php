<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class JobStore {
  private string $optPrefix = 'replicawp_job_';

  public function create(array $opts): string {
    $jobId = 'rwp_' . gmdate('Ymd_His') . '_' . wp_generate_password(8, false, false);

    $upload = wp_upload_dir();
    $baseDir = trailingslashit($upload['basedir']) . 'replicawp';
    wp_mkdir_p($baseDir);

    $workDir = trailingslashit($baseDir) . $jobId;
    wp_mkdir_p($workDir);

    $job = [
      'id' => $jobId,
      'created_at' => gmdate('c'),
      'status' => 'running',
      'step' => 'scan',
      'progress_percent' => 0,
      'opts' => $opts,
      'work_dir' => $workDir,
      'project_dir' => trailingslashit($workDir) . 'project',
      'log_lines' => ['Job created.'],
      'payload' => [
        'files_scanned' => false,
        'files_list' => [],
        'files_total' => 0,
        'files_copied' => 0,
      ],
    ];

    wp_mkdir_p($job['project_dir']);
    update_option($this->optPrefix . $jobId, $job, false);

    return $jobId;
  }

  public function get(string $jobId): ?array {
    $job = get_option($this->optPrefix . $jobId, null);
    return is_array($job) ? $job : null;
  }

  public function save(string $jobId, array $job): void {
    update_option($this->optPrefix . $jobId, $job, false);
  }

  public function appendLog(array &$job, string $line): void {
    $job['log_lines'] = array_values(array_slice(array_merge($job['log_lines'] ?? [], [$line]), -200));
  }
}