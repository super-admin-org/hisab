<?php

namespace SuperAdmin\Admin\Hisab;

use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/** A print page as a PDF file. Needs the package mpdf/mpdf, which has the fonts for Bangla too. */
final class Pdf
{
    public static function available(): bool
    {
        return class_exists(Mpdf::class);
    }

    public static function make(string $html, string $title, bool $landscape = false): string
    {
        $folder = storage_path('framework/cache/hisab-pdf');
        if (! is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        // The bold version of this font has no Bangla letters. Without it, mPDF takes the normal one for them.
        $fonts = (new FontVariables)->getDefaults()['fontdata'];
        unset($fonts['freeserif']['B'], $fonts['freeserif']['I'], $fonts['freeserif']['BI']);
        // Long reports are more than one pattern match may read at once.
        $limit = ini_set('pcre.backtrack_limit', (string) max(1000000, strlen($html) * 2));
        try {
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => $landscape ? 'A4-L' : 'A4', 'tempDir' => $folder, 'fontdata' => $fonts, 'default_font' => 'freesans', 'default_font_size' => 10,
                'autoScriptToLang' => true, 'autoLangToFont' => true, 'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 14, 'margin_bottom' => 16,
            ]);
            $pdf->SetTitle($title);
            $pdf->SetFooter('{PAGENO} / {nbpg}');
            $pdf->WriteHTML($html);

            return $pdf->Output('', 'S');
        } finally {
            if ($limit !== false) {
                ini_set('pcre.backtrack_limit', $limit);
            }
        }
    }
}
