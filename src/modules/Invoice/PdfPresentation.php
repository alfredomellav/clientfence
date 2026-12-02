<?php

declare(strict_types=1);

namespace ClientFence\Mod\Invoice;

use ClientFence\Mod\Clientfence\Branding;
use ClientFence\Site;

/**
 * A site module may offer pdfPresentation(Site $site, string $document, string $locale): ?array.
 * The renderers ask on the document's site, with invoice, credit_note, quote or statement.
 * Omitted keys or a null answer keep the renderer's normal layout and logo. Template IDs are
 * default, or custom when the document's custom layout is installed: custom-invoice.twig for invoices
 * and credit notes, custom-quote.twig, custom-statement.twig (CustomPdf). A logo ID names a PNG uploaded for this site.
 * An invalid answer or unavailable asset fails PDF generation.
 */
final class PdfPresentation
{
    public static function resolve(\Pimple\Container $di, string $document, string $locale): array
    {
        $site = Site::current($di);
        $answer = Site::capability($di, $site->key, 'pdfPresentation')?->pdfPresentation($site, $document, $locale) ?? [];
        if (!is_array($answer) || array_diff_key($answer, ['template' => true, 'logo' => true]) !== []) {
            throw new \UnexpectedValueException(__trans('Invalid PDF presentation settings.'));
        }
        if (array_key_exists('template', $answer) && !self::allowsTemplate($document, $answer['template'])) {
            throw new \UnexpectedValueException(__trans('The selected PDF layout is unavailable for this document.'));
        }
        if (array_key_exists('logo', $answer)) {
            $id = $answer['logo'];
            $dir = realpath(PATH_ROOT . '/' . Branding::DIR);
            if ($site->key === null || !is_string($id) || !self::ownsAsset($site->key, $id) || $dir === false
                || ($logo = realpath($dir . '/' . $id)) !== $dir . '/' . $id || !is_file($logo) || ((@getimagesize($logo) ?: [])[2] ?? null) !== IMAGETYPE_PNG) {
                throw new \UnexpectedValueException(__trans('The selected PDF logo is unavailable for this site.'));
            }
            $answer['logo'] = $logo;
        }

        return $answer;
    }

    public static function allowsTemplate(string $document, mixed $template): bool
    {
        $layout = ['invoice' => 'invoice', 'credit_note' => 'invoice', 'quote' => 'quote', 'statement' => 'statement'][$document] ?? null;

        return $template === 'default'
            || ($template === 'custom' && $layout !== null && is_file(__DIR__ . "/templates/pdf/custom-{$layout}.twig"));
    }

    public static function assetPrefix(string $siteKey): string
    {
        return explode('/', $siteKey, 2)[0] . '-pdf-' . hash('sha256', $siteKey) . '-';
    }

    public static function ownsAsset(string $siteKey, string $id): bool
    {
        return preg_match('/\A' . preg_quote(self::assetPrefix($siteKey), '/') . '[a-f0-9]{16}\.png\z/', $id) === 1;
    }
}
