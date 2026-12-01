<?php

declare(strict_types=1);

namespace ClientFence\Mod\Product;

use ClientFence\Config;
use ClientFence\i18n;
use ClientFence\InformationException;
use ClientFence\Mod\Product\Entity\Product;
use ClientFence\RequestCache;

/**
 * ClientFence: names and descriptions of products, add-ons (`product`) and categories (`category`),
 * order form questions (`field`: label as title, description), help desk names (`helpdesk`) and tax rule names (`tax`, on
 * the client's invoices: Invoice\ServiceTax)
 * per language, as WHMCS's Dynamic Field Translation. The store, cart and client area show the
 * page language's text (Product\Service), the order title is written in it at checkout, and a
 * blank text or a language that is turned off shows the default text. Staff pages show the
 * default texts. Saved with the item's form (`translations[lang][title|description]`) and dropped
 * with the item. Reads never fail: before the table exists every text is the default one.
 *
 * Rows: product_translation (kind, ref_id, lang, title, description); null for a blank field.
 */
final class Translations
{
    public const TABLE = 'product_translation';
    public const KINDS = ['product', 'category', 'field', 'helpdesk', 'tax'];

    /** The language a client's texts are written in: theirs when it is turned on, else the default one. */
    public static function locale(?string $lang): string
    {
        return in_array($lang, i18n::getLocales(), true) ? $lang : (string) Config::getProperty('i18n.locale', 'en_US');
    }

    /**
     * $field (title or description) of an item in $locale (the page language when null) when that
     * language is turned on and the text is not blank, else $default.
     */
    public static function text(\Pimple\Container $di, string $kind, int $refId, string $field, ?string $default, ?string $locale = null): ?string
    {
        $locale ??= \Locale::getDefault();
        if (!in_array($locale, i18n::getLocales(), true)) {
            return $default;
        }

        return self::forLocale($di, $locale)[$kind][$refId][$field] ?? $default;
    }

    /** A product's name in $locale (the page language when null). */
    public static function title(\Pimple\Container $di, Product $product, ?string $locale = null): string
    {
        return (string) self::text($di, 'product', (int) $product->getId(), 'title', $product->getTitle(), $locale);
    }

    /** @return array{headline?: ?string, tagline?: ?string, features?: list<string>} */
    public static function categoryStoreFields(array $data): array
    {
        $fields = [];
        foreach (['headline', 'tagline'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                if ($value !== null && (!is_string($value) || mb_strlen(trim($value)) > 255)) {
                    throw new InformationException(__trans('The category headline and tagline must each be at most 255 characters.'));
                }
                $fields[$field] = trim($value ?? '') === '' ? null : trim($value);
            }
        }
        if (array_key_exists('features', $data)) {
            $features = $data['features'] ?? [];
            if (!is_array($features) || !array_is_list($features)) {
                throw new InformationException(__trans('Category features must be a list of labels.'));
            }
            $labels = [];
            foreach ($features as $label) {
                if (!is_string($label) || mb_strlen(trim($label)) > 255) {
                    throw new InformationException(__trans('Each category feature must be a text label of at most 255 characters.'));
                }
                if (trim($label) !== '') {
                    $labels[] = trim($label);
                }
            }
            if (count($labels) > 50) {
                throw new InformationException(__trans('A category can have at most 50 features.'));
            }
            $fields['features'] = $labels;
        }

        return $fields;
    }

    /**
     * An API array (with `id`, `title`, `description`) with the page language's texts.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function overlay(\Pimple\Container $di, string $kind, array $row): array
    {
        foreach (['title', 'description'] as $field) {
            $row[$field] = self::text($di, $kind, (int) $row['id'], $field, $row[$field]);
        }

        if ($kind === 'category') {
            foreach (['headline', 'tagline'] as $field) {
                $row[$field] = self::text($di, $kind, (int) $row['id'], $field, $row[$field] ?? null);
            }
            $features = self::text($di, $kind, (int) $row['id'], 'features', null);
            if ($features !== null) {
                $row['features'] = json_decode($features, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    /**
     * Staff view of an item's texts by language.
     *
     * @return array<string, array{title: ?string, description: ?string, headline?: ?string, tagline?: ?string, features?: ?array}>
     */
    public static function forItem(\Pimple\Container $di, string $kind, int $refId): array
    {
        try {
            $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT * FROM ' . self::TABLE . ' WHERE kind = ? AND ref_id = ? ORDER BY lang', [$kind, $refId]);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $texts = ['title' => $row['title'], 'description' => $row['description']];
            if ($kind === 'category') {
                $texts += array_intersect_key($row, array_flip(['headline', 'tagline', 'features']));
                if (isset($texts['features'])) {
                    $texts['features'] = json_decode($texts['features'], true, flags: JSON_THROW_ON_ERROR);
                }
            }
            $out[(string) $row['lang']] = $texts;
        }

        return $out;
    }

    /**
     * ClientFence core patch: partial category translations leave the fields absent from a submitted language intact.
     *
     * @param array<mixed> $translations
     */
    public static function save(\Pimple\Container $di, string $kind, int $refId, array $translations): void
    {
        $installed = array_merge(i18n::getLocales(), i18n::getLocales(false, true));
        $rows = [];
        foreach ($translations as $lang => $texts) {
            $lang = (string) $lang;
            if (!in_array($lang, $installed, true)) {
                throw new InformationException('Invalid locale code: :code', [':code' => $lang]);
            }
            $row = [];
            foreach (['title', 'description'] as $field) {
                if ($kind === 'category' && is_array($texts) && !array_key_exists($field, $texts)) {
                    continue;
                }
                $value = is_array($texts) && is_string($texts[$field] ?? null) ? trim($texts[$field]) : '';
                $row[$field] = $value === '' ? null : $value;
            }
            if ($kind === 'category' && is_array($texts)) {
                $extra = self::categoryStoreFields($texts);
                if (isset($extra['features'])) {
                    $extra['features'] = $extra['features'] === [] ? null : json_encode($extra['features'], JSON_THROW_ON_ERROR);
                }
                $row += $extra;
            }
            $rows[$lang] = $row;
        }

        $now = date('Y-m-d H:i:s');
        $di['em']->getConnection()->transactional(function ($db) use ($kind, $refId, $rows, $now): void {
            $saved = $kind === 'category' && $rows !== []
                ? $db->fetchAllAssociativeIndexed('SELECT lang, title, description, headline, tagline, features FROM ' . self::TABLE . ' WHERE kind = ? AND ref_id = ?', [$kind, $refId])
                : [];
            $db->delete(self::TABLE, ['kind' => $kind, 'ref_id' => $refId]);
            foreach ($rows as $lang => $row) {
                $row += $saved[$lang] ?? [];
                if (array_filter($row, static fn (?string $value): bool => $value !== null) === []) {
                    continue;
                }
                $db->insert(self::TABLE, ['kind' => $kind, 'ref_id' => $refId, 'lang' => $lang] + $row + ['created_at' => $now, 'updated_at' => $now]);
            }
        });
        RequestCache::forget($di, 'product_translation.');
    }

    /** Drops an item's texts (the item was deleted). */
    public static function forget(\Pimple\Container $di, string $kind, int $refId): void
    {
        try {
            $di['em']->getConnection()->delete(self::TABLE, ['kind' => $kind, 'ref_id' => $refId]);
        } catch (\Throwable) {
            // No table yet: nothing to drop.
        }
    }

    /**
     * Every item's texts in one language, read once per request.
     *
     * @return array<string, array<int, array{title: ?string, description: ?string}>>
     */
    private static function forLocale(\Pimple\Container $di, string $locale): array
    {
        return RequestCache::remember($di, 'product_translation.' . $locale, static function () use ($di, $locale): array {
            try {
                $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT * FROM ' . self::TABLE . ' WHERE lang = ?', [$locale]);
            } catch (\Throwable) {
                return [];
            }
            $out = [];
            foreach ($rows as $row) {
                $fields = ['title', 'description'];
                if ($row['kind'] === 'category') {
                    array_push($fields, 'headline', 'tagline', 'features');
                }
                $out[(string) $row['kind']][(int) $row['ref_id']] = array_intersect_key($row, array_flip($fields));
            }

            return $out;
        });
    }
}
