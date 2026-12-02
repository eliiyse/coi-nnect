<?php
/**
 * Dependency-free PDF table writer (PDF 1.4, built-in Helvetica font).
 *
 * Used for the native "Export PDF" button on every report. It renders a title,
 * a generated-on line and a paginated table whose header row repeats on every
 * page. Text is converted to Windows-1252, which covers the Latin characters
 * used by the app (the peso sign is printed as "PHP").
 */
final class SimplePdf
{
    private const PAGE_W = 841.89;   // A4 landscape, points
    private const PAGE_H = 595.28;
    private const MARGIN = 36;
    private const ROW_H  = 16;
    private const FONT   = 8;

    /** Approximate Helvetica glyph width as a fraction of the font size. */
    private const AVG_CHAR = 0.52;

    /** @var string[] page content streams */
    private array $pages = [];

    public static function fromTable(string $title, array $headers, array $rows, string $subtitle = ''): string
    {
        $pdf = new self();
        return $pdf->render($title, $headers, $rows, $subtitle);
    }

    public function render(string $title, array $headers, array $rows, string $subtitle = ''): string
    {
        $headers = array_map(fn($h) => $this->clean($h), array_values($headers));
        $rows = array_map(fn($r) => array_map(fn($c) => $this->clean($c), array_values((array)$r)), $rows);

        $cols = max(1, count($headers));
        $usable = self::PAGE_W - 2 * self::MARGIN;
        $widths = $this->columnWidths($headers, $rows, $usable);

        $y = 0;
        $content = '';
        $pageNo = 0;
        $newPage = function () use (&$y, &$content, &$pageNo, $title, $subtitle, $headers, $widths) {
            if ($content !== '') $this->pages[] = $content;
            $content = '';
            $pageNo++;
            $y = self::PAGE_H - self::MARGIN;
            $content .= $this->text(self::MARGIN, $y - 12, $this->clean($title), 14, true);
            $meta = trim($subtitle . ($subtitle !== '' ? '  |  ' : '') . 'Generated ' . date('M j, Y g:i A'));
            $content .= $this->text(self::MARGIN, $y - 28, $this->clean($meta), 8, false, 0.4);
            $y -= 44;
            $content .= $this->row($y, $headers, $widths, true);
            $y -= self::ROW_H;
        };

        $newPage();
        $zebra = false;
        foreach ($rows as $r) {
            if ($y - self::ROW_H < self::MARGIN + 14) $newPage();
            $r = array_pad($r, $cols, '');
            $content .= $this->row($y, $r, $widths, false, $zebra);
            $zebra = !$zebra;
            $y -= self::ROW_H;
        }
        if (!$rows) {
            $content .= $this->text(self::MARGIN, $y - 12, 'No records found.', 9, false, 0.4);
        }
        $this->pages[] = $content;

        $total = count($this->pages);
        foreach ($this->pages as $i => $c) {
            $this->pages[$i] = $c . $this->text(self::PAGE_W - self::MARGIN - 60, 20, 'Page ' . ($i + 1) . ' of ' . $total, 8, false, 0.4);
        }
        return $this->build();
    }

    /** Convert any value to a single-line WinAnsi string. */
    private function clean($v): string
    {
        $s = str_replace(["\u{20B1}", '&#8369;'], 'PHP ', (string)$v);
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8');
        $s = preg_replace('/\s+/u', ' ', $s);
        $w = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', trim($s));
        return $w === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $w;
    }

    private function columnWidths(array $headers, array $rows, float $usable): array
    {
        $n = count($headers);
        $want = [];
        foreach ($headers as $i => $h) {
            $max = strlen($h);
            foreach (array_slice($rows, 0, 200) as $r) $max = max($max, min(60, strlen($r[$i] ?? '')));
            $want[$i] = max(6, min(60, $max));
        }
        $sum = array_sum($want) ?: 1;
        $w = [];
        foreach ($want as $i => $x) $w[$i] = $usable * $x / $sum;
        return $w;
    }

    private function fit(string $s, float $width, float $size): string
    {
        $max = (int)floor(($width - 6) / ($size * self::AVG_CHAR));
        if ($max < 1) return '';
        return strlen($s) > $max ? substr($s, 0, max(1, $max - 2)) . '..' : $s;
    }

    private function row(float $y, array $cells, array $widths, bool $header, bool $shade = false): string
    {
        $x = self::MARGIN;
        $total = array_sum($widths);
        $out = '';
        if ($header) {
            $out .= sprintf("0.075 0.149 0.29 rg %.2f %.2f %.2f %.2f re f\n", $x, $y - self::ROW_H + 3, $total, self::ROW_H);
        } elseif ($shade) {
            $out .= sprintf("0.95 0.96 0.98 rg %.2f %.2f %.2f %.2f re f\n", $x, $y - self::ROW_H + 3, $total, self::ROW_H);
        }
        foreach ($widths as $i => $w) {
            $t = $this->fit((string)($cells[$i] ?? ''), $w, self::FONT);
            $out .= $this->text($x + 3, $y - 8, $t, self::FONT, $header, $header ? -1 : 0);
            $x += $w;
        }
        return $out;
    }

    /** $gray: 0 = black, -1 = white, 0..1 = gray level. */
    private function text(float $x, float $y, string $s, float $size, bool $bold = false, float $gray = 0): string
    {
        $s = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
        $color = $gray < 0 ? '1 1 1 rg' : sprintf('%.2f %.2f %.2f rg', $gray, $gray, $gray);
        return sprintf("BT /%s %.1f Tf %s %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $color, $x, $y, $s);
    }

    private function build(): string
    {
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = count($this->pages);
        for ($i = 0; $i < $n; $i++) $kids[] = (5 + 2 * $i) . ' 0 R';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($this->pages as $i => $stream) {
            $pageId = 5 + 2 * $i;
            $objs[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_W, self::PAGE_H, $pageId + 1
            );
            $objs[$pageId + 1] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }
        ksort($objs);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objs) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($objs as $id => $_) $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
        return $pdf;
    }
}
