<?php

declare(strict_types = 1);

// Compare raw Clover counts before rounding for display.
function percentage(string $path): float
{
    $xml = new DOMDocument();
    if (!$xml->load($path, LIBXML_NONET)) {
        throw new RuntimeException('Cannot load the coverage report.');
    }

    $metrics = (new DOMXPath($xml))->evaluate('/coverage/project/metrics')->item(0);
    if (!$metrics instanceof DOMElement) {
        throw new RuntimeException('Missing project metrics.');
    }

    $total = filter_var($metrics->getAttribute('statements'), FILTER_VALIDATE_INT);
    $covered = filter_var($metrics->getAttribute('coveredstatements'), FILTER_VALIDATE_INT);
    if ($total === false || $covered === false || $total < 1 || $covered < 0 || $covered > $total) {
        throw new RuntimeException('Invalid coverage counts.');
    }

    return 100 * $covered / $total;
}

$minimum = 80.0;
$tolerance = 0.1;
$actual = percentage($argv[1]);
$base = isset($argv[2]) ? percentage($argv[2]) : null;
$required = max($minimum, ($base ?? 0.0) - $tolerance);
$message = sprintf('PHP line coverage %.3f%%, minimum %.3f%%', $actual, $required);
if ($base !== null) {
    $message .= sprintf(', base %.3f%%, change %+.3f pp', $base, $actual - $base);
}

echo $message . PHP_EOL;
$summary = getenv('GITHUB_STEP_SUMMARY');
if ($summary !== false && $summary !== '') {
    file_put_contents($summary, $message . PHP_EOL, FILE_APPEND);
}

// Allow the exact tolerance boundary despite floating-point subtraction.
if ($actual + 1e-10 < $required) {
    fwrite(STDERR, "PHP coverage is below the required minimum.\n");
    exit(1);
}
