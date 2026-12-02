<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('compliance.view');

function doc_rich_css(): string {
    return '.ql-align-center{text-align:center}.ql-align-right{text-align:right}.ql-align-justify{text-align:justify}'
         . '.ql-indent-1{margin-left:36pt}.ql-indent-2{margin-left:72pt}.ql-indent-3{margin-left:108pt}';
}

function doc_embed_images(string $html, array &$images): string {
    $images = [];
    $seen = [];
    $root = realpath(__DIR__ . '/..');
    $basePath = '/' . trim((string)parse_url(BASE_URL, PHP_URL_PATH), '/');
    $basePath = $basePath === '/' ? '/' : $basePath . '/';
    $mimes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
    return preg_replace_callback('/<img\b[^>]*>/i', function ($m) use (&$images, &$seen, $root, $basePath, $mimes) {
        $tag = $m[0];
        if (!preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $tag, $sm)) {
            return $tag;
        }
        $src = html_entity_decode($sm[2], ENT_QUOTES, 'UTF-8');
        if (stripos($src, 'data:') === 0) {
            return $tag;
        }
        $path = (string)parse_url($src, PHP_URL_PATH);
        if ($root === false || $path === '') {
            return $tag;
        }
        if (strpos($path, $basePath) === 0) {
            $rel = substr($path, strlen($basePath));
        } elseif ($path[0] !== '/') {
            $rel = $path;
        } else {
            return $tag;
        }
        $file = realpath($root . '/' . rawurldecode($rel));
        if ($file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file) || filesize($file) > 3145728) {
            return $tag;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset($mimes[$ext])) {
            return $tag;
        }
        if (!isset($seen[$file])) {
            $loc = 'file:///C:/coinnect/img' . (count($images) + 1) . '.' . $ext;
            $seen[$file] = $loc;
            $images[] = ['loc' => $loc, 'mime' => $mimes[$ext], 'data' => base64_encode((string)file_get_contents($file))];
        }
        $tag = str_replace($sm[0], 'src=' . $sm[1] . $seen[$file] . $sm[1], $tag);
        $dim = @getimagesize($file);
        if ($dim && $dim[1] > 0 && preg_match('/height:\s*([\d.]+)px/i', $tag, $hm)) {
            $h = (float)$hm[1];
            $w = (int)round($h * $dim[0] / $dim[1]);
            $tag = preg_replace('/width:\s*auto/i', 'width:' . $w . 'px', $tag);
            $tag = preg_replace('/<img\b/i', '<img width="' . $w . '" height="' . (int)round($h) . '"', $tag, 1);
        }
        return $tag;
    }, $html);
}

function doc_inline_images(string $html): string {
    $root = realpath(__DIR__ . '/..');
    $basePath = '/' . trim((string)parse_url(BASE_URL, PHP_URL_PATH), '/');
    $basePath = $basePath === '/' ? '/' : $basePath . '/';
    $mimes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'];
    return preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($root, $basePath, $mimes) {
        $tag = $m[0];
        if (!preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $tag, $sm)) {
            return $tag;
        }
        $src = html_entity_decode($sm[2], ENT_QUOTES, 'UTF-8');
        if (stripos($src, 'data:') === 0) {
            return $tag;
        }
        $path = (string)parse_url($src, PHP_URL_PATH);
        if ($root === false || $path === '') {
            return $tag;
        }
        if (strpos($path, $basePath) === 0) {
            $rel = substr($path, strlen($basePath));
        } elseif ($path[0] !== '/') {
            $rel = $path;
        } else {
            return $tag;
        }
        $file = realpath($root . '/' . rawurldecode($rel));
        if ($file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file) || filesize($file) > 3145728) {
            return $tag;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset($mimes[$ext])) {
            return $tag;
        }
        $uri = 'data:' . $mimes[$ext] . ';base64,' . base64_encode((string)file_get_contents($file));
        return str_replace($sm[0], 'src=' . $sm[1] . $uri . $sm[1], $tag);
    }, $html);
}

function doc_word_package(string $page, array $images): array {
    if (!$images) {
        return ['application/msword; charset=utf-8', $page];
    }
    $b = '----=_NextPart_' . md5($page);
    $eol = "\r\n";
    $out = 'MIME-Version: 1.0' . $eol
         . 'Content-Type: multipart/related; type="text/html"; boundary="' . $b . '"' . $eol . $eol
         . '--' . $b . $eol
         . 'Content-Type: text/html; charset="utf-8"' . $eol
         . 'Content-Transfer-Encoding: base64' . $eol
         . 'Content-Location: file:///C:/coinnect/document.htm' . $eol . $eol
         . chunk_split(base64_encode($page), 76, $eol) . $eol;
    foreach ($images as $im) {
        $out .= '--' . $b . $eol
              . 'Content-Type: ' . $im['mime'] . $eol
              . 'Content-Transfer-Encoding: base64' . $eol
              . 'Content-Location: ' . $im['loc'] . $eol . $eol
              . chunk_split($im['data'], 76, $eol) . $eol;
    }
    return ['application/msword', $out . '--' . $b . '--' . $eol];
}

if (($_GET['download'] ?? '') !== '') {
    $d = row('SELECT g.*, t.template_name, v.body_template FROM generated_documents g
              JOIN compliance_templates t ON t.id=g.template_id JOIN template_versions v ON v.id=g.version_id WHERE g.id=?', [(int)$_GET['download']]);
    if ($d) {
        log_activity('Downloaded document', 'Compliance', (int)$d['id'], $d['title']);
        $f = json_decode($d['fields'], true) ?: [];
        $paperKey = $f['paper_size'] ?? 'a4';
        $fontKey = array_key_exists($f['doc_font'] ?? '', doc_fonts()) ? $f['doc_font'] : 'georgia';
        $p = paper_sizes()[$paperKey] ?? paper_sizes()['a4'];
        $stack = doc_fonts()[$fontKey][1];
        $html = render_document($d['body_template'], $f);
        foreach (doc_fonts() as $fk => $fv) {
            $html = preg_replace('/class="([^"]*\bql-font-' . $fk . '\b[^"]*)"/i', 'style="font-family:' . $fv[1] . '"', $html);
        }
        $images = [];
        $html = doc_embed_images($html, $images);
        $safe = preg_replace('/[^A-Za-z0-9_\-]/', '_', $d['title']);
        $page = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">'
           . '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"><meta name="ProgId" content="Word.Document">'
           . '<title>' . e($d['title']) . '</title>'
           . '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom></w:WordDocument></xml><![endif]-->'
           . '<style>' . paper_word_style($paperKey) . doc_rich_css() . ' body{ font-family:' . $stack . '; font-size:12pt; line-height:1.75; }</style>'
           . '</head><body><div class="WordSection1">' . $html . '</div></body></html>';
        [$ctype, $payload] = doc_word_package($page, $images);
        header('Content-Type: ' . $ctype);
        header('Content-Disposition: attachment; filename="' . $safe . '.doc"');
        header('Content-Length: ' . strlen($payload));
        echo $payload;
        exit;
    }
    flash('warning', 'Document not found.'); redirect(u('compliance/generated.php'));
}

 $view = null;
 $viewPaper = 'a4';
 $viewFont = 'georgia';
if (($_GET['view'] ?? '') !== '') {
    $view = row('SELECT g.*, t.template_name, v.body_template, u.username gen FROM generated_documents g
                 JOIN compliance_templates t ON t.id=g.template_id JOIN template_versions v ON v.id=g.version_id
                 LEFT JOIN users u ON u.id=g.generated_by WHERE g.id=?', [(int)$_GET['view']]);
    if ($view) {
        $vf = json_decode($view['fields'], true) ?: [];
        $viewPaper = $vf['paper_size'] ?? 'a4';
        $viewFont = array_key_exists($vf['doc_font'] ?? '', doc_fonts()) ? $vf['doc_font'] : 'georgia';
    }
}

 $q = trim($_GET['q'] ?? ''); $tplF = (int)($_GET['tpl'] ?? 0);
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(g.title LIKE ? OR t.template_name LIKE ?)'; array_push($p, $like, $like); }
if ($tplF) { $w[] = 'g.template_id=?'; $p[] = $tplF; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['id'], $r['title'], $r['template_name'], $r['gen'], $r['created_at']],
        rows("SELECT g.id, g.title, t.template_name, u.username gen, g.created_at FROM generated_documents g
              JOIN compliance_templates t ON t.id=g.template_id LEFT JOIN users u ON u.id=g.generated_by $where ORDER BY g.created_at DESC", $p));
    export_csv('generated_documents.csv', ['ID','Document','Template','Generated By','Date'], $data);
}

 $per = 12;
 $total = (int)scalar("SELECT COUNT(*) FROM generated_documents g JOIN compliance_templates t ON t.id=g.template_id $where", $p);
 $list = rows("SELECT g.*, t.template_name, u.username gen, s.student_id sid, s.first_name, s.last_name
              FROM generated_documents g JOIN compliance_templates t ON t.id=g.template_id
              LEFT JOIN users u ON u.id=g.generated_by LEFT JOIN students s ON s.id=g.student_id
              $where ORDER BY g.created_at DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $tplList = rows('SELECT id, template_name FROM compliance_templates ORDER BY template_name');
 $page_title = 'Generated Documents';
require_once __DIR__ . '/../../src/header.php';
?>

<?php if ($view):
    $vp = paper_sizes()[$viewPaper] ?? paper_sizes()['a4'];
    $vw = (float)$vp['word'];
    $vh = (float)$vp['height'];
    $vm = preg_split('/\s+/', trim($vp['margin']));
    $mv = (float)$vm[0];
    $mh = (float)($vm[1] ?? $vm[0]);
    $area = $vh - 2 * $mv;
    $fileTitle = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$view['title']);
?>
<style><?= paper_css($viewPaper) ?>

<?= doc_rich_css() ?>

.doc-desk { background: #e9ecf1; border-radius: 12px; padding: 18px; }
.doc-fit { position: relative; overflow: hidden; }
.doc-fit .doc-preview {
  position: relative; box-sizing: border-box; transform-origin: 0 0; margin: 0 auto; max-width: none !important;
  width: <?= $vw ?>pt !important; min-height: <?= $vh ?>pt; padding: <?= $mv ?>pt <?= $mh ?>pt !important;
  background: #fff; color: #000; border: 1px solid #d9dde5; box-shadow: 0 10px 30px rgba(11, 31, 58, .12);
  font-size: 12pt; line-height: 1.75;
}
.doc-fit .doc-preview::after {
  content: ""; position: absolute; left: 0; right: 0; top: <?= $mv ?>pt; bottom: 0; pointer-events: none;
  background-image: repeating-linear-gradient(to bottom, transparent 0, transparent calc(<?= $area ?>pt - 1px), rgba(245, 130, 31, .55) calc(<?= $area ?>pt - 1px), rgba(245, 130, 31, .55) <?= $area ?>pt);
}
@media print {
  html, body { background: #fff !important; margin: 0 !important; padding: 0 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .app-sidebar, .sidebar-backdrop, .content-topbar, .no-print, .alert { display: none !important; }
  .app-wrapper { margin: 0 !important; padding: 0 !important; width: auto !important; max-width: none !important; }
  .app-wrapper > main { margin: 0 !important; padding: 0 !important; max-width: none !important; }
  .card, .card-body { border: 0 !important; box-shadow: none !important; padding: 0 !important; background: #fff !important; }
  .doc-desk { background: none !important; padding: 0 !important; border-radius: 0 !important; }
  .doc-fit { height: auto !important; overflow: visible !important; }
  .doc-fit .doc-preview { width: auto !important; min-height: 0 !important; padding: 0 !important; margin: 0 !important; border: 0 !important; box-shadow: none !important; transform: none !important; }
  .doc-fit .doc-preview::after { display: none !important; }
  .doc-preview p, .doc-preview li { orphans: 3; widows: 3; }
  .doc-preview img, .doc-preview table, .doc-preview tr { page-break-inside: avoid; }
  .doc-preview, .doc-preview * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .doc-preview img { visibility: visible !important; opacity: 1 !important; }
}
</style>
<div class="d-flex flex-wrap gap-2 mb-3 no-print">
  <a class="btn btn-outline-navy btn-sm" href="<?= u('compliance/generated.php') ?>"><i class="bi bi-arrow-left"></i> Back to list</a>
  <span class="badge badge-soft-primary rounded-pill align-self-center"><?= e($vp['label'] ?? 'A4') ?></span>
  <span class="badge badge-soft-secondary rounded-pill align-self-center"><?= e(doc_fonts()[$viewFont][0] ?? 'Georgia') ?></span>
  <span class="badge badge-soft-secondary rounded-pill align-self-center" id="pageCount">1 page</span>
  <div class="tool-group ms-auto">
    <?= tool_link(u('compliance/generated.php?download=' . $view['id']), 'Download .doc') ?>
    <?= tool_print('Print / PDF', 'printDoc()') ?>
  </div>
</div>
<div class="card section-card"><div class="card-body">
  <div class="small text-muted mb-3 no-print"><?= e($view['template_name']) ?> &middot; generated by <?= e($view['gen'] ?: '—') ?> on <?= dt_fmt($view['created_at']) ?></div>
  <div class="doc-desk"><div class="doc-fit" id="docFit"><div class="doc-preview" id="docSheet" data-h="<?= $vh ?>" data-mv="<?= $mv ?>" style="font-family:<?= e(doc_fonts()[$viewFont][1]) ?>"><div style="position:relative"><?= doc_inline_images(render_document($view['body_template'], json_decode($view['fields'], true) ?: [])) ?></div></div></div></div>
  <div class="small text-muted mt-2 no-print"><i class="bi bi-info-circle text-orange me-1"></i>The sheet is shown at the real <?= e($vp['label'] ?? 'A4') ?> size and margins. Orange lines mark where each page ends. Print, PDF and Word use the same paper size.</div>
</div></div>
<script>
function printDoc() {
  var old = document.title;
  document.title = <?= json_encode($fileTitle, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function restore() { document.title = old; window.removeEventListener('afterprint', restore); }
  window.addEventListener('afterprint', restore);
  var imgs = Array.prototype.slice.call(document.querySelectorAll('#docSheet img'));
  imgs.forEach(function (img) {
    img.loading = 'eager';
    img.style.visibility = 'visible';
  });
  Promise.all(imgs.map(function (img) {
    return img.decode ? img.decode().catch(function () {}) : Promise.resolve();
  })).then(function () { window.print(); });
}
(function () {
  var fit = document.getElementById('docFit'),
      sheet = document.getElementById('docSheet'),
      inner = sheet.firstElementChild,
      badge = document.getElementById('pageCount'),
      H = parseFloat(sheet.getAttribute('data-h')) * 4 / 3,
      MV = parseFloat(sheet.getAttribute('data-mv')) * 4 / 3;
  function pages() {
    var area = H - 2 * MV;
    var n = Math.max(1, Math.ceil(inner.offsetHeight / area - 0.001));
    sheet.style.minHeight = (n * area + 2 * MV) + 'px';
    if (badge) { badge.textContent = n + (n === 1 ? ' page' : ' pages'); }
  }
  function scale() {
    sheet.style.transform = '';
    fit.style.height = '';
    pages();
    var cw = fit.clientWidth, w = sheet.offsetWidth;
    if (!cw || !w || w <= cw) { return; }
    var s = cw / w;
    sheet.style.transform = 'scale(' + s + ')';
    fit.style.height = sheet.offsetHeight * s + 'px';
  }
  window.addEventListener('resize', scale);
  window.addEventListener('load', scale);
  window.addEventListener('beforeprint', function () { sheet.style.transform = ''; fit.style.height = ''; });
  window.addEventListener('afterprint', scale);
  if (window.ResizeObserver) { new ResizeObserver(scale).observe(inner); }
  scale();
})();
</script>
<?php else: ?>
<style>
.docs-table td { vertical-align: middle; }
.doc-actions { display: inline-flex; gap: .4rem; }
.doc-actions .btn { display: inline-flex; align-items: center; justify-content: center; gap: .3rem; min-width: 6.5rem; white-space: nowrap; }
@media (min-width: 1200px) and (max-width: 1599.98px) {
  .doc-actions .btn { min-width: 0; }
  .docs-table th, .docs-table td { padding-left: .6rem; padding-right: .6rem; }
}
@media (max-width: 1199.98px) {
  .doc-actions .btn { min-width: 0; }
  .docs-table, .docs-table thead, .docs-table tbody { display: block; width: 100%; }
  .docs-table thead { display: none; }
  .docs-table tbody { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .8rem; padding: 1rem; }
  .docs-table tr { display: flex; flex-direction: column; min-width: 0; padding: .85rem 1rem; background: #fff; border: 1px solid var(--border); border-radius: 10px; }
  .docs-table td { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; width: 100%; padding: .25rem 0; border: 0; text-align: right; background: transparent; box-shadow: none; white-space: normal; overflow-wrap: anywhere; }
  .docs-table td::before { content: attr(data-label); flex-shrink: 0; font-size: .7rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); text-align: left; }
  .docs-table td.doc-title { display: block; text-align: left; padding-bottom: .5rem; margin-bottom: .3rem; border-bottom: 1px dashed var(--border); font-size: .95rem; }
  .docs-table td.doc-title::before, .docs-table td[colspan]::before { content: none; }
  .docs-table tr:has(> td[colspan]) { grid-column: 1 / -1; }
  .docs-table td[colspan] { display: block; text-align: center; }
  .docs-table td.doc-actions-cell { display: block; margin-top: auto; padding-top: .6rem; }
  .docs-table td.doc-actions-cell::before { content: none; }
  .doc-actions { display: flex; width: 100%; }
  .doc-actions .btn { flex: 1 1 0; min-height: 2.5rem; }
}
@media (max-width: 767.98px) {
  .docs-table tbody { grid-template-columns: minmax(0, 1fr); padding: .75rem; }
}
</style>

<div class="card section-card mb-3"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-md-4"><label class="form-label small fw-semibold">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Document title or template" value="<?= e($q) ?>"></div>
    <div class="col-md-4"><label class="form-label small fw-semibold">Template</label>
      <select name="tpl" class="form-select form-select-sm"><option value="0">All templates</option>
        <?php foreach ($tplList as $t): ?><option value="<?= $t['id'] ?>" <?= $tplF === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['template_name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-4 d-flex flex-wrap gap-2">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Filter</button>
      <?= tool_link(u('compliance/generated.php?export=csv'), 'Export CSV') ?>
    </div>
  </form>
</div></div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-file-earmark-word me-2 text-orange"></i><strong>Generated Documents</strong><span class="text-muted small ms-2"><?= $total ?> total</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0 docs-table">
    <thead><tr><th>Document</th><th>Template</th><th>Linked Student</th><th>Generated By</th><th>Date</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="6" class="text-center text-muted small py-4">No documents generated yet.</td></tr><?php endif; ?>
    <?php foreach ($list as $d): $df = json_decode($d['fields'], true) ?: []; $dk = $df['paper_size'] ?? 'a4'; $dfk = array_key_exists($df['doc_font'] ?? '', doc_fonts()) ? $df['doc_font'] : 'georgia'; ?>
      <tr>
        <td class="small fw-semibold text-navy doc-title"><?= e($d['title']) ?>
          <div class="xsmall text-muted fw-normal"><?= e((paper_sizes()[$dk]['label'] ?? 'A4') . ' · ' . doc_fonts()[$dfk][0]) ?></div></td>
        <td class="small" data-label="Template"><?= e($d['template_name']) ?></td>
        <td class="small" data-label="Linked Student"><?= $d['sid'] ? e($d['sid'] . ' — ' . $d['last_name'] . ', ' . $d['first_name']) : '—' ?></td>
        <td class="small text-muted" data-label="Generated By"><?= e($d['gen'] ?: '—') ?></td>
        <td class="small text-nowrap" data-label="Date"><?= dt_fmt($d['created_at']) ?></td>
        <td class="text-end doc-actions-cell"><div class="doc-actions">
          <a class="btn btn-sm btn-light border" href="<?= u('compliance/generated.php?view=' . $d['id']) ?>"><i class="bi bi-eye"></i> View</a>
          <?= tool_link(u('compliance/generated.php?download=' . $d['id']), 'Download', 'bi-download', 'Download as .doc') ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2 bg-white">
    <span class="small text-muted"><?= $total ?> document(s)</span>
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'tpl'=>$tplF ?: ''])) ?>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>