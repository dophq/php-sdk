<?php

declare(strict_types=1);

// Fails when line coverage is below a minimum, which PHPUnit has no option for.
//
//   php scripts/coverage.php coverage.xml 90

$report = simplexml_load_file($argv[1] ?? 'coverage.xml');
if ($report === false || !isset($report->project->metrics)) {
    fwrite(\STDERR, "No coverage report. Is pcov or Xdebug installed?\n");

    exit(1);
}
$minimum = (float) ($argv[2] ?? 90);
$covered = (int) $report->project->metrics['coveredstatements'];
$percent = 100 * $covered / max(1, (int) $report->project->metrics['statements']);
printf("Line coverage: %.1f%% (at least %g%% needed)\n", $percent, $minimum);

exit($percent < $minimum ? 1 : 0);
