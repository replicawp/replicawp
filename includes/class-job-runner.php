<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class JobRunner {
  private JobStore $store;

  public function __construct(JobStore $store) {
    $this->store = $store;
  }

  public function labelForStep(string $step): string {
    return match ($step) {
      'scan' => 'Scanning environment',
      'dump_db' => 'Exporting database',
      'copy_files' => 'Copying wp-content',
      'generate_docker' => 'Generating Docker project',
      'zip' => 'Creating ZIP',
      'done' => 'Done',
      default => $step,
    };
  }

  public function runOneStep(string $jobId): array {
    $job = $this->store->get($jobId);
    if (!$job) throw new \RuntimeException('Job not found.');
    if (($job['status'] ?? '') !== 'running') return $job;

    try {
      $step = $job['step'];

      switch ($step) {
        case 'scan':
          $this->stepScan($job);
          $job['step'] = !empty($job['opts']['export_db']) ? 'dump_db' : 'copy_files';
          $job['progress_percent'] = 10;
          break;

        case 'dump_db':
          $this->stepDumpDbChunk($job);
          // stepDumpDbChunk moves to next step when done
          break;

        case 'copy_files':
          $this->stepCopyFilesChunk($job);
          // stepCopyFilesChunk moves to next step when done
          break;

        case 'generate_docker':
          $this->stepGenerateDocker($job);
          $job['step'] = 'zip';
          $job['progress_percent'] = 85;
          break;

        case 'zip':
          $this->stepZip($job);
          $job['status'] = 'done';
          $job['step'] = 'done';
          $job['progress_percent'] = 100;
          break;

        default:
          throw new \RuntimeException('Unknown step: ' . $step);
      }
    } catch (\Throwable $e) {
      $job['status'] = 'failed';
      $job['error'] = $e->getMessage();
      $this->store->appendLog($job, 'ERROR: ' . $e->getMessage());
    }

    $this->store->save($jobId, $job);
    return $job;
  }

  private function stepScan(array &$job): void {
    $this->store->appendLog($job, 'Scanning environment…');

    $project = rtrim($job['project_dir'], '/');
    wp_mkdir_p($project . '/db');
    wp_mkdir_p($project . '/nginx');
    wp_mkdir_p($project . '/wp');

    $manifest = (new Manifest())->build();
    file_put_contents($project . '/manifest.json', wp_json_encode($manifest, JSON_PRETTY_PRINT));

    $job['payload']['manifest'] = $manifest;
    $this->store->appendLog($job, 'manifest.json written.');
  }

  /**
   * Chunked/resumable DB export (WPvivid-style).
   * Requires DbDumper::start() and DbDumper::step()
   */
  private function stepDumpDbChunk(array &$job): void {
    $project = rtrim($job['project_dir'], '/');
    $gzPath  = $project . '/db/dump.sql.gz';

    $opts = [
      'scrub_emails' => !empty($job['opts']['scrub_emails']),
      'time_budget'  => 1.0,   // seconds of work per tick
      'row_limit'    => 400,
    ];

    $dumper = new DbDumper();

    // First call: initialize dump and store state
    if (empty($job['payload']['db_dump_started'])) {
      $this->store->appendLog($job, 'Dumping database to db/dump.sql.gz…');
      $state = $dumper->start($gzPath, $opts);

      $job['payload']['db_dump_started'] = true;
      $job['payload']['db_dump_state']   = $state;

      $job['progress_percent'] = max((int)($job['progress_percent'] ?? 0), 15);
      return;
    }

    // Subsequent calls: perform one chunk
    $state = $job['payload']['db_dump_state'] ?? [];
    $state = $dumper->step($gzPath, $state, $opts);
    $job['payload']['db_dump_state'] = $state;

    // Progress estimate based on table index (10..35)
    $tables = $state['tables'] ?? [];
    $idx    = (int)($state['table_index'] ?? 0);
    $totalT = max(1, count($tables));
    $pct    = 10 + (int) round(25 * min(1, $idx / $totalT));
    $job['progress_percent'] = max((int)($job['progress_percent'] ?? 0), min(35, $pct));

    $rowsDumped = (int)($state['rows_dumped'] ?? 0);
    $totalT = (int)($state['table_total'] ?? $totalT);
    $curT   = (int)($state['table_current'] ?? ($idx + 1));
    if ($totalT > 0) $curT = min(max(1, $curT), $totalT);

    $this->store->appendLog($job, "DB export progress: table {$curT}/{$totalT}, rows dumped: {$rowsDumped}");

    if (!empty($state['done'])) {
      $this->store->appendLog($job, 'Database dump completed.');
      $job['step'] = 'copy_files';
      $job['progress_percent'] = 35;
    }
  }

  private function stepCopyFilesChunk(array &$job): void {
    if (empty($job['opts']['export_wpcontent'])) {
      $this->store->appendLog($job, 'Skipping site files export.');
      $job['step'] = 'generate_docker';
      $job['progress_percent'] = 60;
      return;
    }

    $copier = new FileCopier();
    $project = rtrim($job['project_dir'], '/');
    $dest = $project . '/wp/wp-content';

    // First call: scan file list
    if (empty($job['payload']['files_scanned'])) {
      $manifest = $job['payload']['manifest'] ?? (new Manifest())->build();

      // NEW: wp-content mode ('active' | 'all')
      $mode = sanitize_key((string)($job['opts']['wpcontent_mode'] ?? 'active'));
      if (!in_array($mode, ['active', 'all'], true)) {
        $mode = 'active';
      }

      $this->store->appendLog($job, 'Scanning wp-content selection…');

      if ($mode === 'all') {
        $this->store->appendLog($job, 'Including: entire wp-content folder.');
        $list = $copier->scan(WP_CONTENT_DIR);
      } else {
        $this->store->appendLog($job, 'Including: active theme, active plugins, and uploads.');
        $list = $copier->scanActiveThemePluginsUploads($manifest);
      }

      $job['payload']['files_list'] = $list;
      $job['payload']['files_total'] = count($list);
      $job['payload']['files_scanned'] = true;
      $job['payload']['files_copied'] = 0;

      $this->store->appendLog($job, 'Files to copy: ' . $job['payload']['files_total']);
    }

    // Copy chunk
    $chunkSize = 250;
    $remaining = $job['payload']['files_list'] ?? [];
    $chunk = array_splice($remaining, 0, $chunkSize);

    $copiedNow = $copier->copyChunk($chunk, WP_CONTENT_DIR, $dest);
    $job['payload']['files_list'] = $remaining;
    $job['payload']['files_copied'] = (int)($job['payload']['files_copied'] ?? 0) + $copiedNow;

    $total = max(1, (int)($job['payload']['files_total'] ?? 1));
    $copied = (int)($job['payload']['files_copied'] ?? 0);
    $pct = 35 + (int) round(40 * ($copied / $total)); // 35..75
    $job['progress_percent'] = min(75, max(35, $pct));

    $this->store->appendLog($job, "Copied {$copied}/{$total}");

    if (empty($job['payload']['files_list'])) {
      $this->store->appendLog($job, 'wp-content copy finished.');
      $job['step'] = 'generate_docker';
      $job['progress_percent'] = 80;
    }
  }


  private function stepGenerateDocker(array &$job): void {
    $this->store->appendLog($job, 'Generating docker-compose.yml, Dockerfile.php, nginx config and scripts…');
    $project = rtrim($job['project_dir'], '/');
    $manifest = $job['payload']['manifest'] ?? (new Manifest())->build();
    (new DockerGenerator())->generate($project, $manifest, $job['opts'] ?? []);
    $this->store->appendLog($job, 'Docker project generated.');
  }

  private function stepZip(array &$job): void {
    $this->store->appendLog($job, 'Creating ZIP…');

    $upload = wp_upload_dir();
    $project = rtrim($job['project_dir'], '/');
    $zipPath = rtrim($job['work_dir'], '/') . '/' . $job['id'] . '.zip';

    (new Zipper())->zipDir($project, $zipPath);

    $zipUrl = trailingslashit($upload['baseurl']) . 'replicawp/' . $job['id'] . '/' . basename($zipPath);
    $job['download_url'] = $zipUrl;
    $job['filename'] = basename($zipPath);

    $this->store->appendLog($job, 'ZIP created: ' . basename($zipPath));
  }
}