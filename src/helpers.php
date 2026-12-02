<?php
/** Presentation helpers: escaping, URLs, formatting, flash messages, toolbar buttons. */

function u($path) { return BASE_URL . ltrim($path, '/'); }

function e($v)    { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function redirect($url) { header('Location: ' . $url); exit; }

function badge($status): string {
    $map = [
        'Present'=>'success','Late'=>'warning','Excused'=>'secondary','Absent'=>'danger',
        'Verified'=>'success','Submitted'=>'info','Draft'=>'secondary','Rejected'=>'danger','Pending'=>'warning',
        'Approved'=>'success','Superseded'=>'secondary',
        'Upcoming'=>'info','Ongoing'=>'primary','Completed'=>'secondary','Cancelled'=>'danger',
        'Active'=>'success','Inactive'=>'secondary','Archived'=>'dark',
        'Registered'=>'success','Income'=>'success','Expense'=>'danger','Paid'=>'success',
    ];
    $cls = $map[$status] ?? 'secondary';
    return '<span class="badge badge-soft-' . $cls . ' rounded-pill">' . e($status) . '</span>';
}


function event_image_url($file): string {
    $file = basename((string)$file);

    if ($file === '') {
        return '';
    }

    // Physical location of the image inside htdocs
    $imagePath = __DIR__ . '/../public/assets/uploads/events/' . $file;

    if (!is_file($imagePath)) {
        return '';
    }

    // Public URL of the image
    return u('assets/uploads/events/' . rawurlencode($file));
}


function money($n): string { return '&#8369; ' . number_format((float)$n, 2); }

function rate($part, $total): string { return $total > 0 ? round($part / $total * 100, 1) . '%' : '&mdash;'; }

function d_fmt($v): string  { return $v ? date('M j, Y', strtotime($v)) : '&mdash;'; }

function t_fmt($v): string  { return $v ? date('g:i A', strtotime($v)) : '&mdash;'; }

function dt_fmt($v): string { return $v ? date('M j, Y g:i A', strtotime($v)) : '&mdash;'; }

function student_label(array $r): string { return $r['last_name'] . ', ' . $r['first_name']; }

function time_ago(?string $datetime): string {
    if (!$datetime) return '';
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hr ago';
    if ($diff < 604800) return floor($diff / 86400) . ' day' . (floor($diff / 86400) > 1 ? 's' : '') . ' ago';
    return date('M j, Y', strtotime($datetime));
}

function flash(string $type, string $msg) { $_SESSION['_flash'][] = [$type, $msg]; }

function render_flashes() {
    foreach (($_SESSION['_flash'] ?? []) as [$t, $m]) {
        echo '<div class="alert alert-' . e($t) . ' alert-dismissible fade show alert-auto" role="alert">'
           . e($m) . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    }
    unset($_SESSION['_flash']);
}

function add_chart(string $canvasId, array $config) { $GLOBALS['_charts'][] = [$canvasId, $config]; }

function month_labels(int $n = 6): array {
    $l = [];
    for ($i = $n - 1; $i >= 0; $i--) $l[] = date('Y-m', strtotime("first day of -$i months"));
    return $l;
}

function tool_print(string $label = 'Print / PDF', string $onclick = 'window.print()'): string {
    return '<button type="button" class="btn btn-outline-navy btn-sm btn-tool" onclick="' . e($onclick) . '" title="Print or save as PDF"><i class="bi bi-printer"></i><span>' . e($label) . '</span></button>';
}

function tool_link(string $href, string $label = 'Export CSV', string $icon = 'bi-download', string $title = '', bool $newTab = false, bool $withPdf = true): string {
    $html = '<a class="btn btn-outline-navy btn-sm btn-tool" href="' . e($href) . '"' . ($title !== '' ? ' title="' . e($title) . '"' : '') . ($newTab ? ' target="_blank" rel="noopener"' : '') . '><i class="bi ' . e($icon) . '"></i><span>' . e($label) . '</span></a>';
    /* Every CSV export automatically gets a matching native PDF export. */
    if ($withPdf && preg_match('/[?&]export=csv(&|$)/', $href)) {
        $pdfLabel = stripos($label, 'CSV') !== false ? str_ireplace('CSV', 'PDF / Print', $label) : $label . ' (PDF / Print)';
        return '<span class="tool-pair">' . $html . tool_pdf_print($href . '&format=pdf', $pdfLabel) . '</span>';
    }
    return $html;
}

function tool_pdf_print(string $pdfHref, string $label = 'PDF / Print'): string {
    return '<div class="btn-group tool-split">'
        . '<button type="button" class="btn btn-outline-navy btn-sm btn-tool dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="Download as PDF or print"><i class="bi bi-file-earmark-pdf"></i><span>' . e($label) . '</span></button>'
        . '<ul class="dropdown-menu dropdown-menu-end">'
        . '<li><a class="dropdown-item" href="' . e($pdfHref) . '"><i class="bi bi-download me-2"></i>Download PDF</a></li>'
        . '<li><button type="button" class="dropdown-item" onclick="window.print()"><i class="bi bi-printer me-2"></i>Print</button></li>'
        . '</ul></div>';
}

function remarks_problem($value, int $max = 255): ?string {
    $v = trim((string)$value);
    if ($v === '') return 'Remarks are required.';
    if (mb_strlen($v) > $max) return 'Remarks must not exceed ' . $max . ' characters.';
    return null;
}

function student_registration_block(array $ev): ?string {
    if (($ev['status'] ?? '') === 'Ongoing') {
        return '"' . ($ev['event_name'] ?? 'This event') . '" is happening now, so online registration is closed.';
    }
    return null;
}
