<?php

namespace App\Support\Shoe;

use App\Models\Shop;

/**
 * New Valance (shoe_quick) — A4 PDFs of the stock page and the sales summary. mPDF, set up exactly like PartyPdf (FreeSerif shapes Bengali properly;
 * its bold face has no Bengali glyphs, so the bold weight is mapped onto the regular file and hierarchy comes from size and shading). The existing
 * dompdf exports and PartyPdf are not touched — this is a copy of the configuration, not a change to theirs.
 *
 * Cost columns appear only when the caller passes $withCost = true (the callers decide by permission).
 */
final class ShoePdf
{
    private static function mpdf(string $title): \Mpdf\Mpdf
    {
        $fontDefaults = (new \Mpdf\Config\FontVariables)->getDefaults();
        $fontdata = $fontDefaults['fontdata'];
        $fontdata['freeserif']['B'] = 'FreeSerif.ttf';
        $fontdata['freeserif']['I'] = 'FreeSerif.ttf';
        $fontdata['freeserif']['BI'] = 'FreeSerif.ttf';
        if (! is_dir(storage_path('app/mpdf'))) {
            @mkdir(storage_path('app/mpdf'), 0775, true);
        }
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => storage_path('app/mpdf'), 'fontdata' => $fontdata, 'default_font' => 'freeserif',
            'margin_top' => 14, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12,
        ]);
        $mpdf->SetTitle($title);

        return $mpdf;
    }

    /** the light-yellow shop's PDFs: dark amber and light yellow where the others are maroon and pink */
    private static function themed(Shop $shop, string $html): string
    {
        if ($shop->hasFeature('shoe_theme_orange')) {
            return str_replace(['#7A1630', '#F6E3E7'], ['#9A3C00', '#FFE7D1'], $html);
        }

        return $shop->hasFeature('shoe_theme_yellow') ? str_replace(['#7A1630', '#F6E3E7'], ['#7A5600', '#FFF3C4'], $html) : $html;
    }

    private static function money(float $n): string
    {
        return '&#2547;'.number_format($n, 2);
    }

    private static function header(Shop $shop, string $title, string $sub): string
    {
        return '<div style="text-align:center;border-bottom:2px solid #7A1630;padding-bottom:8px;margin-bottom:10px">'
            .'<div style="font-size:20px;font-weight:bold;color:#7A1630">'.e($shop->name).'</div>'
            .'<div style="font-size:15px;margin-top:2px">'.e($title).'</div>'
            .'<div style="font-size:11px;color:#555">'.e($sub).'</div></div>';
    }

    private static function table(array $head, array $rows, array $rightFrom = [], ?array $foot = null): string
    {
        $th = '';
        foreach ($head as $i => $h) {
            $th .= '<td style="background:#F6E3E7;font-weight:bold;'.(in_array($i, $rightFrom, true) ? 'text-align:right' : '').'">'.e((string) $h).'</td>';
        }
        $body = '';
        foreach ($rows as $r) {
            $body .= '<tr>';
            foreach (array_values($r) as $i => $c) {
                $body .= '<td style="'.(in_array($i, $rightFrom, true) ? 'text-align:right' : '').'">'.self::cell($c).'</td>';
            }
            $body .= '</tr>';
        }
        $f = '';
        if ($foot) {
            $f = '<tr>';
            foreach (array_values($foot) as $i => $c) {
                $f .= '<td style="background:#F6E3E7;font-weight:bold;'.(in_array($i, $rightFrom, true) ? 'text-align:right' : '').'">'.self::cell($c).'</td>';
            }
            $f .= '</tr>';
        }

        return '<table width="100%" cellpadding="5" border="1" style="border-collapse:collapse;font-size:10.5px;margin-bottom:10px"><tr>'.$th.'</tr>'.$body.$f.'</table>';
    }

    /** marks an already-escaped fragment (a leading NUL byte) */
    private static function raw(string $html): string
    {
        return "\0".$html;
    }

    private static function cell(mixed $c): string
    {
        $c = (string) $c;

        return str_starts_with($c, "\0") ? substr($c, 1) : e($c);
    }

    /** @param array<int,array<string,mixed>> $articles */
    public static function stock(Shop $shop, array $articles, array $summary, bool $withCost, array $filterText = []): string
    {
        $head = ['আর্টিকেল', 'রং', 'সাইজ → জোড়া', 'জোড়া', 'বিক্রয় মূল্যে মোট'];
        if ($withCost) {
            $head[] = 'ক্রয় মূল্যে মোট';
        }
        $rows = [];
        foreach ($articles as $a) {
            if ($a['plain']) {
                $rows[] = array_merge([$a['name'], '', '', $a['pairs'], self::raw(self::money($a['retail_value']))], $withCost ? [self::raw(self::money($a['cost_value'] ?? 0))] : []);

                continue;
            }
            foreach ($a['colors'] as $i => $c) {
                $sizes = implode('  ', array_map(fn ($s) => $s['size'].'→'.$s['stock'], $c['sizes']));
                $rows[] = array_merge([$i === 0 ? $a['name'] : '', $c['color'], $sizes, $c['pairs'], ''], $withCost ? [''] : []);
            }
            $rows[] = array_merge([self::raw('<i>'.e($a['name']).' — মোট</i>'), '', '', $a['pairs'], self::raw(self::money($a['retail_value']))], $withCost ? [self::raw(self::money($a['cost_value'] ?? 0))] : []);
        }
        $foot = array_merge(['সর্বমোট ('.$summary['articles'].' আর্টিকেল)', '', '', $summary['pairs'], self::raw(self::money($summary['retail_value']))], $withCost ? [self::raw(self::money($summary['cost_value']))] : []);
        $sub = 'তারিখ: '.now()->format('d/m/Y').($filterText ? ' · '.implode(' · ', $filterText) : '');
        $html = '<html><body style="font-family:freeserif;font-size:12px;color:#222">'.self::header($shop, 'মজুত স্টক', $sub).self::table($head, $rows, [3, 4, 5], $foot).'</body></html>';

        $mpdf = self::mpdf('Stock');
        $mpdf->WriteHTML(self::themed($shop, $html));

        return $mpdf->Output('', 'S');
    }

    public static function sales(Shop $shop, array $d, bool $withCost): string
    {
        $t = $d['totals'];
        $kv = fn ($label, $val) => '<td style="padding:6px 10px"><div style="font-size:10px;color:#555">'.e($label).'</div><div style="font-size:15px;font-weight:bold">'.$val.'</div></td>';
        $cards = '<table width="100%" style="margin-bottom:10px"><tr>'
            .$kv('নিট বিক্রি', self::money($t['net'])).$kv('বিল', (string) $t['bills']).$kv('বিক্রিত জোড়া', (string) $t['pairs_sold'])
            .$kv('ফেরত', self::money($t['returns'])).($withCost ? $kv('লাভ', self::money($t['profit'])) : '')
            .'</tr></table>';

        $counterHead = array_merge(['কাউন্টার', 'বিল', 'জোড়া', 'মোট', 'ফেরত', 'নিট'], $withCost ? ['লাভ'] : []);
        $counterRows = array_map(fn ($c) => array_merge([$c['name'], $c['bills'], $c['pairs'], self::raw(self::money($c['gross'])), self::raw(self::money($c['returns'])), self::raw(self::money($c['net']))], $withCost ? [self::raw(self::money($c['profit']))] : []), $d['counters']);

        $dayHead = array_merge(['তারিখ', 'বিল', 'মোট', 'ফেরত', 'নিট'], $withCost ? ['লাভ'] : []);
        $dayRows = array_map(fn ($x) => array_merge([date('d/m/Y', strtotime($x['date'])), $x['bills'], self::raw(self::money($x['gross'])), self::raw(self::money($x['returns'])), self::raw(self::money($x['net']))], $withCost ? [self::raw(self::money($x['profit']))] : []), $d['days']);

        $r = $d['reconcile'];
        $artHead = array_merge(['আর্টিকেল', 'জোড়া', 'বিক্রি'], $withCost ? ['লাভ'] : []);
        $artRows = array_map(fn ($a) => array_merge([$a['name'], $a['pairs'], self::raw(self::money($a['revenue']))], $withCost ? [self::raw(self::money($a['profit']))] : []), $d['articles']);
        $pad = $withCost ? [''] : [];
        if ($r['others_pairs'] > 0) {
            $artRows[] = array_merge(['অন্যান্য আর্টিকেল', $r['others_pairs'], self::raw(self::money($r['others_revenue']))], $pad);
        }
        $artRows[] = array_merge(['বিল-পর্যায়ের ছাড়, ভ্যাট ও অন্যান্য', '', self::raw(self::money($r['bill_adjust']))], $pad);
        $artRows[] = array_merge(['ফেরত', '', self::raw(self::money($r['returns']))], $pad);
        $artFoot = array_merge(['নিট বিক্রি', '', self::raw(self::money($r['grand']))], $pad);

        $payHead = ['মাধ্যম', 'বিল', 'মোট'];
        $payRows = array_map(fn ($p) => [$p['mode'], $p['bills'], self::raw(self::money($p['total']))], $d['payments']);

        $sec = fn ($t) => '<div style="font-size:13px;font-weight:bold;margin:8px 0 4px;color:#7A1630">'.e($t).'</div>';
        $html = '<html><body style="font-family:freeserif;font-size:12px;color:#222">'
            .self::header($shop, 'বিক্রির সারাংশ', date('d/m/Y', strtotime($d['from'])).' — '.date('d/m/Y', strtotime($d['to'])))
            .$cards
            // one outlet with no counters has nothing to split
            .(empty($d['single']) ? $sec('কাউন্টারভিত্তিক').self::table($counterHead, $counterRows, [1, 2, 3, 4, 5, 6]) : '')
            .$sec('দিনভিত্তিক').self::table($dayHead, $dayRows, [1, 2, 3, 4, 5])
            .$sec('পেমেন্ট মাধ্যম').self::table($payHead, $payRows, [1, 2])
            .$sec('আর্টিকেলভিত্তিক').self::table($artHead, $artRows, [1, 2, 3], $artFoot)
            .'</body></html>';

        $mpdf = self::mpdf('Sales summary');
        $mpdf->WriteHTML(self::themed($shop, $html));

        return $mpdf->Output('', 'S');
    }
}
