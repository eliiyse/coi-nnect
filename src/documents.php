<?php
/** Compliance document rendering: letterhead, paper sizes, rich-text sanitising. */

function org_letterhead(): string {
    static $cache = null;
    if ($cache !== null) return $cache;

    $s = settings();

    $found = [];
    foreach (['comsoc', 'logo', 'coi', 'org'] as $name) {
        foreach (['assets/images/', 'assets/'] as $dir) {
            foreach (['png', 'jpg', 'jpeg', 'gif', 'webp'] as $ext) {
                if (file_exists(__DIR__ . '/..//' . $dir . $name . '.' . $ext)) {
                    $found[$name] = u($dir . $name . '.' . $ext);
                    break 2;
                }
            }
        }
    }

    $uni  = (trim($s['university'] ?? '') !== '') ? trim($s['university']) : 'Philippine Christian University – Dasmariñas Campus';
    $org  = (trim($s['org_name'] ?? '') !== '') ? trim($s['org_name']) : 'Computer Society (ComSoc)';
    $coll = trim($s['college'] ?? '');
    $addr = trim($s['address'] ?? '');

    $center =
        '<div style="text-align:center;line-height:1.4;font-family:Georgia,\'Times New Roman\',serif">'
      . '<div style="font-size:14pt;font-weight:bold;color:#0B1F3A;letter-spacing:.4px">' . e(mb_strtoupper($uni)) . '</div>'
      . '<div style="font-size:12.5pt;font-weight:bold;color:#0B1F3A;letter-spacing:.6px">' . e(mb_strtoupper($org)) . '</div>'
      . ($coll !== '' ? '<div style="font-size:11pt">' . e($coll) . '</div>' : '')
      . ($addr !== '' ? '<div style="font-size:9pt;color:#555">' . e($addr) . '</div>' : '')
      . '</div>';

    $img = fn($url, $h = 72) => '<img src="' . e($url) . '" alt="Organization Logo" style="height:' . $h . 'px;width:auto">';

    if (isset($found['coi'], $found['comsoc'])) {
        $head = '<table style="width:100%;border-collapse:collapse;margin-bottom:5pt"><tbody><tr>'
              . '<td style="width:96px;text-align:center;vertical-align:middle">' . $img($found['coi']) . '</td>'
              . '<td style="vertical-align:middle;padding:0 8px">' . $center . '</td>'
              . '<td style="width:96px;text-align:center;vertical-align:middle">' . $img($found['comsoc']) . '</td>'
              . '</tr></tbody></table>';
    } else {
        $single = $found['comsoc'] ?? $found['logo'] ?? $found['coi'] ?? null;
        $head = ($single ? '<div style="text-align:center;margin-bottom:5pt">' . $img($single, 80) . '</div>' : '') . $center;
    }

    $head .= '<hr style="border:none;border-top:2.5px solid #0B1F3A;margin:8pt 0 20pt">';
    $cache = $head;
    return $cache;
}

function paper_sizes(): array {
    return [
        'a4'    => ['label' => 'A4 (210 × 297 mm)',           'page' => 'A4 portrait',            'word' => '595.3pt', 'height' => '841.9pt', 'margin' => '72pt 64pt'],
        'legal' => ['label' => 'Legal / Long (8.5" × 13")',   'page' => 'legal portrait',         'word' => '612pt', 'height' => '936pt', 'margin' => '72pt 64pt'],
        'short' => ['label' => 'Short / Letter (8.5" × 11")', 'page' => 'letter portrait',        'word' => '612pt', 'height' => '792pt', 'margin' => '72pt 64pt'],
        'half'  => ['label' => 'Half Letter (5.5" × 8.5")',   'page' => '5.5in 8.5in portrait',   'word' => '396pt', 'height' => '612pt', 'margin' => '54pt 48pt'],
    ];
}

function paper_css(string $key): string {
    $sizes = paper_sizes();
    $p = $sizes[$key] ?? $sizes['a4'];
    return '@page{ size:' . $p['page'] . '; margin:' . ($key === 'half' ? '54pt 48pt' : '72pt 64pt') . '; }';
}

function paper_word_style(string $key): string {
    $sizes = paper_sizes();
    $p = $sizes[$key] ?? $sizes['a4'];
    return '@page WordSection1{ size:' . $p['word'] . ' ' . $p['height'] . '; margin:' . $p['margin'] . '; mso-page-orientation:portrait; }'
         . 'div.WordSection1{ page:WordSection1; }';
}

function doc_fonts(): array {
    return [
        'georgia'  => ['Georgia', "Georgia, 'Times New Roman', serif"],
        'times'    => ['Times New Roman', "'Times New Roman', Times, serif"],
        'arial'    => ['Arial', 'Arial, Helvetica, sans-serif'],
        'calibri'  => ['Calibri', "Calibri, Candara, 'Segoe UI', Arial, sans-serif"],
        'courier'  => ['Courier New', "'Courier New', Courier, monospace"],
        'garamond' => ['Garamond', "Garamond, 'Times New Roman', serif"],
        'verdana'  => ['Verdana', 'Verdana, Geneva, sans-serif'],
        'tahoma'   => ['Tahoma', 'Tahoma, Verdana, sans-serif'],
    ];
}

function sanitize_rich(?string $html): string {
    if ($html === null || trim($html) === '') return '';
    if (!preg_match('/<[a-z][\s\S]*>/i', $html)) return nl2br(e(trim($html)));
    $clean = strip_tags($html, '<p><br><b><strong><i><em><u><s><strike><ol><ul><li><h1><h2><h3><h4><blockquote><span><a><img>');
    $clean = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    $clean = preg_replace('/(href|src)\s*=\s*(["\']?)\s*javascript:[^"\'>\s]*\2/i', '$1="#"', $clean);
    if (class_exists('DOMDocument')) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $ok = $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $clean . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        if ($ok) {
            $body = $dom->getElementsByTagName('body')->item(0);
            foreach (iterator_to_array($body->getElementsByTagName('ol')) as $ol) {
                $kind = strtolower(trim((string)$ol->getAttribute('data-list')));
                if ($kind === '' || $kind === 'ordered') continue;
                $ul = $dom->createElement('ul');
                while ($ol->firstChild) $ul->appendChild($ol->firstChild);
                $ol->parentNode->replaceChild($ul, $ol);
            }
            foreach (iterator_to_array($body->getElementsByTagName('*')) as $el) {
                $el->removeAttribute('data-list');
                $el->removeAttribute('contenteditable');
            }
            foreach (iterator_to_array($body->getElementsByTagName('span')) as $span) {
                if (trim((string)$span->getAttribute('class')) === 'ql-ui' && $span->parentNode) {
                    $span->parentNode->removeChild($span);
                }
            }
            $out = '';
            foreach (iterator_to_array($body->childNodes) as $child) $out .= $dom->saveHTML($child);
            $clean = $out;
        }
    }
    return trim($clean);
}

function render_document(string $body, array $f): string {
    $s = settings();
    $f += [
        'date' => date('F j, Y'),
        'recipient' => '', 'position' => '', 'department' => $s['college'] ?? 'College of Informatics',
        'organization' => $s['org_name'] ?? 'Computer Society (ComSoc)',
        'subject' => '', 'body' => '',
        'event_name' => '', 'event_date' => '', 'event_time' => '', 'venue' => '',
        'academic_year' => ($s['academic_year'] ?? '') !== '' ? $s['academic_year'] : (date('Y') . '-' . (date('Y') + 1)),
        'signatory' => $s['signatory_name'] ?? '', 'signatory_position' => $s['signatory_position'] ?? '',
        'signatory2' => '', 'signatory_position2' => '',
        'adviser' => $s['adviser_name'] ?? '',
        'adviser_position' => ($s['org_name'] ?? '') !== '' ? 'Adviser, ' . $s['org_name'] : 'Adviser',
    ];
    $bodyHtml = sanitize_rich((string)$f['body']);
    unset($f['body']);
    $map = [];
    foreach ($f as $k => $v) $map['{{' . $k . '}}'] = e($v);
    $text = strtr(nl2br(e($body)), $map);
    $text = str_replace('{{body}}', $bodyHtml, $text);
    $text = preg_replace('/\{\{[a-z0-9_]+\}\}/i', '', $text);
    return org_letterhead() . trim($text);
}

