<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class DbDumper {

  public function start(string $gzPath, array $opts = []): array {
    global $wpdb;

    $tables = $wpdb->get_col('SHOW TABLES');
    if (!$tables) {
      throw new \RuntimeException('No database tables found.');
    }

    $gz = gzopen($gzPath, 'wb9');
    if (!$gz) throw new \RuntimeException('Could not open dump file for writing.');

    gzwrite($gz, "-- ReplicaWP DB dump\n");
    gzwrite($gz, "-- Generated: " . gmdate('c') . " UTC\n\n");
    gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\n");
    gzwrite($gz, "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
    gzwrite($gz, "SET NAMES utf8mb4;\n\n");
    gzclose($gz);

    return [
      'tables'        => array_values($tables),
      'table_total'   => count($tables),
      'table_index'   => 0,     // 0-based internal
      'offset'        => 0,
      'schema_done'   => false,
      'done'          => false,
      'rows_dumped'   => 0,

      // display-only, always clamped
      'table_current' => 1,     // 1-based display (clamped)
    ];
  }

  public function step(string $gzPath, array $state, array $opts = []): array {
    global $wpdb;

    $timeBudget = (float)($opts['time_budget'] ?? 1.0);
    $limit      = max(50, (int)($opts['row_limit'] ?? 400));
    $deadline   = microtime(true) + $timeBudget;

    $tables = $state['tables'] ?? [];
    $total  = (int)($state['table_total'] ?? (is_array($tables) ? count($tables) : 0));
    $i      = (int)($state['table_index'] ?? 0);
    $offset = (int)($state['offset'] ?? 0);

    if ($total <= 0 || empty($tables)) {
      $state['done'] = true;
      $state['table_current'] = 0;
      return $state;
    }

    // If already past end -> finalize and mark done
    if ($i >= $total) {
      $gz = gzopen($gzPath, 'ab9');
      if ($gz) {
        gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
      }
      $state['done'] = true;
      $state['table_index'] = $total;     // keep internal consistent
      $state['table_current'] = $total;   // clamp display to total
      return $state;
    }

    $gz = gzopen($gzPath, 'ab9');
    if (!$gz) throw new \RuntimeException('Could not open dump file for appending.');

    while (microtime(true) < $deadline && $i < $total) {
      $table = $tables[$i];

      if (empty($state['schema_done'])) {
        $create = $wpdb->get_row("SHOW CREATE TABLE `$table`", ARRAY_N);
        if ($create && !empty($create[1])) {
          gzwrite($gz, "\nDROP TABLE IF EXISTS `$table`;\n");
          gzwrite($gz, $create[1] . ";\n\n");
        }
        $state['schema_done'] = true;
      }

      $rows = $wpdb->get_results(
        $wpdb->prepare("SELECT * FROM `$table` LIMIT %d OFFSET %d", $limit, $offset),
        ARRAY_A
      );

      if (empty($rows)) {
        // finished this table, move to next
        $i++;
        $offset = 0;
        $state['schema_done'] = false;

        $state['table_index'] = $i;
        $state['offset'] = 0;

        // If we just moved past last table, finalize immediately (no extra "one past" state)
        if ($i >= $total) {
          gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
          $state['done'] = true;
          $state['table_current'] = $total;
          break;
        }

        $state['table_current'] = min($i + 1, $total);
        continue;
      }

      $processed = 0;
      foreach ($rows as $row) {
        if (!empty($opts['scrub_emails']) && isset($row['user_email'])) {
          $row['user_email'] = 'dev@local.test';
        }

        $cols = array_map(fn($c) => "`" . str_replace("`", "``", $c) . "`", array_keys($row));
        $vals = array_map([$this, 'sqlValue'], array_values($row));

        gzwrite($gz, "INSERT INTO `$table` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");

        $processed++;
        $state['rows_dumped'] = (int)($state['rows_dumped'] ?? 0) + 1;

        if (microtime(true) >= $deadline) break;
      }

      $offset += $processed;
      $state['offset'] = $offset;
      $state['table_index'] = $i;
      $state['table_current'] = min($i + 1, $total);
    }

    gzclose($gz);

    // Always clamp display index
    $state['table_total'] = $total;
    $state['table_current'] = ($total > 0) ? min(max(1, (int)($state['table_current'] ?? 1)), $total) : 0;

    return $state;
  }

  private function sqlValue($v): string {
    if ($v === null) return "NULL";
    if (is_bool($v)) return $v ? "1" : "0";
    if (is_numeric($v) && !preg_match('/^0\d+/', (string)$v)) return (string)$v;

    $s = (string)$v;
    $s = str_replace(
      ["\\", "\0", "\n", "\r", "\x1a", "'"],
      ["\\\\", "\\0", "\\n", "\\r", "\\Z", "\\'"],
      $s
    );
    return "'" . $s . "'";
  }
}