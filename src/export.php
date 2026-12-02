<?php
/**
 * Export helpers shared by every report page.
 *
 * Pages call export_csv($filename, $headers, $rows) when the user asks for
 * ?export=csv. If the request also carries &format=pdf (the "Export PDF"
 * button) the very same data is returned as a native PDF instead.
 */
require_once __DIR__ . '/pdf.php';

/**
 * Neutralise spreadsheet formula injection: text cells that start with
 * = + - @ (or control characters) are prefixed with an apostrophe.
 * Real numbers such as -500.00 are left untouched.
 */
function csv_safe($value)
{
    if (!is_string($value) || $value === '' || is_numeric($value)) return $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

function export_csv(string $filename, array $headers, array $data) {
    $isPdf = ($_GET['format'] ?? '') === 'pdf';
    if ($isPdf) {
        $filename = preg_replace('/\.csv$/i', '', $filename) . '.pdf';
    }
    log_activity('Exported report', 'Reports', 0, 'Exported ' . $filename);

    $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
    while (ob_get_level()) ob_end_clean();

    if ($isPdf) {
        $title = ucwords(trim(preg_replace('/[_\-]+/', ' ', preg_replace('/\.pdf$/i', '', $safeName))));
        $pdf = SimplePdf::fromTable($title, $headers, $data, setting('org_name', 'COI-Nnect'));
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('csv_safe', $headers));
    foreach ($data as $r) fputcsv($out, array_map('csv_safe', $r));
    fclose($out);
    exit;
}
