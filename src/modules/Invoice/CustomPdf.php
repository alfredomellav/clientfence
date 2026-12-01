<?php

declare(strict_types=1);

namespace ClientFence\Mod\Invoice;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Loader\FilesystemLoader;

/**
 * ClientFence: a quote or statement PDF from the admin's own layout, as invoices have one. When
 * templates/pdf/custom-quote.twig (or custom-statement.twig) exists, it is rendered with Dompdf, styled by
 * custom-quote.css, else default-quote.css. default-quote.twig and default-statement.twig are the starting
 * files to copy; they lay out what the built-in QuotePdf and StatementPdf print.
 */
final class CustomPdf
{
    public const DIR = __DIR__ . '/templates/pdf';

    /** Whether `$document` (quote, statement) uses its custom layout: the site's answer, else whether one is installed. */
    public static function wanted(string $document, array $presentation): bool
    {
        return ($presentation['template'] ?? 'custom') === 'custom' && PdfPresentation::allowsTemplate($document, 'custom');
    }

    /** custom-{$document}.twig with `$vars` and its CSS as `css`, in the current language. */
    public static function render(\Pimple\Container $di, string $document, array $vars): string
    {
        $css = is_file(self::DIR . "/custom-{$document}.css") ? (string) file_get_contents(self::DIR . "/custom-{$document}.css") : '';
        $vars['css'] = $css !== '' ? $css : (string) file_get_contents(self::DIR . "/default-{$document}.css");

        $fonts = PATH_CACHE . '/dompdf';
        (new Filesystem())->mkdir($fonts);
        $options = new Options();
        $options->setFontDir($fonts);
        $options->setFontCache($fonts);
        $options->setChroot(PATH_ROOT);
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        // The paper size of the built-in quote and statement PDFs (RtlPdf::document()).
        $format = strtoupper((string) $di['mod_service']('system')->getParamValue('invoice_document_format', 'A4'));
        $pdf->setPaper(in_array($format, ['A4', 'LETTER', 'LEGAL'], true) ? $format : 'A4', 'portrait');
        $pdf->setBasePath(self::DIR);

        $twig = $di['twig_factory']->createBaseEnvironment();
        $twig->setLoader(new FilesystemLoader(self::DIR));
        $pdf->loadHtml($twig->render("custom-{$document}.twig", $vars));
        $pdf->render();

        return (string) $pdf->output();
    }
}
