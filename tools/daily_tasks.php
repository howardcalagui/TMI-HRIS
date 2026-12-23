<?php
/**
 * Daily HR automation (reminders, contract / document / requirement alerts, evaluation scheduling, due salary adjustments
 * and regularizations, job-offer expiry, interview reminders). Command line only.
 *
 * Windows Task Scheduler (recommended, daily at 6:00 AM):
 *   Program:   C:\xampp\php\php.exe
 *   Arguments: C:\xampp\htdocs\hris-php\tools\daily_tasks.php
 * It also runs by itself on the first page visit of each day, so missing a scheduled run is harmless.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/automation_lib.php';
$r = automation_run();
@file_put_contents(rtrim(STORAGE_PATH, '/\\') . '/.automation-' . date('Y-m-d'), (string) time(), LOCK_EX);
foreach ($r as $k => $v) echo str_pad($k, 14), ': ', is_scalar($v) ? $v : json_encode($v), PHP_EOL;
