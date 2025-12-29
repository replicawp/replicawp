<?php
namespace ReplicaWP;

if (!defined('ABSPATH')) exit;

class Zipper {
  public function zipDir(string $srcDir, string $zipPath): void {
    if (!class_exists('ZipArchive')) {
      throw new \RuntimeException('ZipArchive is not available on this server.');
    }

    $zip = new \ZipArchive();
    if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
      throw new \RuntimeException('Could not create ZIP archive.');
    }

    $srcDir = rtrim($srcDir, DIRECTORY_SEPARATOR);

    $it = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($it as $file) {
      $path = $file->getPathname();
      $rel = ltrim(str_replace($srcDir, '', $path), DIRECTORY_SEPARATOR);

      if ($file->isDir()) {
        $zip->addEmptyDir($rel);
      } else {
        $zip->addFile($path, $rel);
      }
    }

    $zip->close();
  }
}