<?php

namespace App\Services\Documents;

use App\Support\Legacy\LegacyPage;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * The PHPRunner voucher pages of v_transfers as PDFs:
 * - Voucher: lease contract (own IKE vehicles)
 * - Voucher1: transfer voucher (DXF vehicles)
 * - VoucherOLP: Piraeus port (OLP) entry request
 * - Voucher_assistant: tour guide assignment
 */
class Vouchers
{
    public const PAGES = [
        'Voucher' => 'Lease contract',
        'Voucher1' => 'Transfer voucher',
        'VoucherOLP' => 'OLP entry request',
        'Voucher_assistant' => 'Tour guide assignment',
    ];

    /** Which voucher a dispatch row prints (PHPRunner: IKE → Voucher, DXF → Voucher1, none for taxis/partners). */
    public static function forLicence(?string $licence): ?string
    {
        return match ($licence) {
            'IKE' => 'Voucher',
            'DXF' => 'Voucher1',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $record  a v_transfers row
     * @param  string|null  $pdfUrl  set = a page for the screen (phone width, a «PDF» button), not for Dompdf
     */
    public function html(string $page, array $record, ?string $pdfUrl = null, int $fit = 0): string
    {
        return view('documents.legacy-page', [
            'title' => self::PAGES[$page] ?? $page,
            'body' => LegacyPage::load('v_transfers', $page)->render($record),
            'pdfUrl' => $pdfUrl,
            'pdfName' => self::filename($page, $record),
            'fit' => $pdfUrl === null ? self::FIT[$fit] ?? null : null,
        ])->render();
    }

    /**
     * Tighter settings tried in turn until the voucher fits on one A4 page (George, 2026-11-30: a
     * lease contract with six passengers spilled its signature block onto a second page).
     * [font pt, cell padding pt, image max height mm, page margin mm, spacer pt, title pt]
     *
     * @var list<array{0: float, 1: float, 2: int, 3: int, 4: float, 5: float}>
     */
    public const FIT = [
        [8.5, 1.5, 22, 10, 4, 13],
        [7.8, 1.0, 18, 8, 2.5, 12],
        [7.2, 0.6, 15, 6, 1.5, 11],
        [6.6, 0.3, 12, 5, 1, 10],
        [6.0, 0.1, 10, 4, 0.5, 9],
    ];

    /** @param  array<string, mixed>  $record */
    public function pdf(string $page, array $record): string
    {
        // Every voucher on one page, as PHPRunner printed them: render, and while it runs onto a
        // second page try the next, tighter step; the last step is kept whatever it gives.
        foreach (array_keys(self::FIT) as $fit) {
            $dompdf = $this->render($page, $record, $fit);

            if ($dompdf->getCanvas()->get_page_count() <= 1) {
                break;
            }
        }

        return (string) $dompdf->output();
    }

    /** @param  array<string, mixed>  $record */
    private function render(string $page, array $record, int $fit): Dompdf
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot(resource_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($page, $record, null, $fit), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf;
    }

    public static function filename(string $page, array $record): string
    {
        return match ($page) {
            'VoucherOLP' => 'ΑΙΤΗΣΗ',
            'Voucher_assistant' => 'ΕΝΤΟΛΗ',
            default => 'Voucher',
        }.'-'.($record['TransferID'] ?? '').'.pdf';
    }
}
