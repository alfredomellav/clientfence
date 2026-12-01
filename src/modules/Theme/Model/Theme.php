<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Theme\Model;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

class Theme
{
    private static ?Filesystem $filesystem = null;

    private static function getFilesystem(): Filesystem
    {
        return self::$filesystem ??= new Filesystem();
    }

    public function __construct(private $name)
    {
        // ClientFence core patch: a theme is a folder name in the themes folder, never a path (../ probed any file).
        if (!is_string($name) || preg_match('/^[a-z0-9_-]+$/i', $name) !== 1 || !self::getFilesystem()->exists($this->getPath())) {
            // ClientFence core patch: a theme that is not installed is "not found" (404), not a server error page.
            throw new \ClientFence\InformationException("Theme ':name' does not exist.", [':name' => $name], 404);
        }
    }

    public function getName()
    {
        return $this->name;
    }

    /**
     * ClientFence: the theme this one extends (manifest.json "extends", a folder name in the themes folder), or null.
     * A child theme keeps only the templates, assets and settings it changes; the rest come from the parent
     * (Twig\TwigLoader, the asset_url filter, svg_sprite() and the settings page).
     */
    public function getParentName(): ?string
    {
        return self::parentOf($this->getPath());
    }

    /**
     * The parent theme of the theme in $themePath, or null when it extends none or names one that is not installed.
     */
    public static function parentOf(string $themePath): ?string
    {
        $manifest = Path::join($themePath, 'manifest.json');
        if (!self::getFilesystem()->exists($manifest)) {
            return null;
        }
        $config = json_decode((string) self::getFilesystem()->readFile($manifest), true);
        $parent = is_array($config) && is_string($config['extends'] ?? null) ? trim($config['extends']) : '';
        if ($parent === '' || preg_match('/^[a-z0-9_-]+$/i', $parent) !== 1 || $parent === basename($themePath) || !self::getFilesystem()->exists(Path::join(PATH_THEMES, $parent))) {
            return null;
        }

        return $parent;
    }

    public function isAdminAreaTheme(): bool
    {
        return str_contains((string) $this->name, 'admin_');
    }

    public function isAssetsPathWritable(): bool
    {
        return is_writable($this->getPathAssets());
    }

    /**
     * @return array<mixed, array<'name'|'url', mixed>>
     */
    public function getUploadedAssets(): array
    {
        $assets_folder = $this->getPathAssets();
        $files = $this->getSettingsPageFiles();
        $uploaded = [];
        foreach ($files as $file) {
            if (self::getFilesystem()->exists(Path::join($assets_folder, $file))) {
                $uploaded[] = [
                    'name' => $file,
                    'url' => $this->getUrl() . "/assets/{$file}",
                ];
            }
        }

        return $uploaded;
    }

    /**
     * @return mixed[]
     */
    private function getSettingsPageFiles(): array
    {
        $str = $this->getSettingsPageHtml();
        if (empty($str)) {
            return [];
        }

        $dom = new \DOMDocument();
        $previousLibxmlErrorsSetting = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><html><body>' . $str . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlErrorsSetting);
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query("//input[@type='file']/@name");
        $files = [];
        foreach ($nodes as $node) {
            $files[] = $node->textContent;
        }

        return $files;
    }

    /**
     * @return string
     */
    public function getSettingsPageHtml()
    {
        $spp = Path::join($this->getPathConfig(), 'settings.html.twig');
        // ClientFence: a theme that extends another (manifest "extends") shares its settings page.
        $parent = self::parentOf($this->getPath());
        if (!self::getFilesystem()->exists($spp) && $parent !== null) {
            $spp = Path::join(PATH_THEMES, $parent, 'config', 'settings.html.twig');
        }
        if (!self::getFilesystem()->exists($spp)) {
            error_log('Theme ' . $this->getName() . ' does not have settings page');

            return '';
        }

        $settings_page = self::getFilesystem()->readFile($spp);
        $settings_page = $this->strip_tags_content($settings_page, '<script><style>');

        // remove style attributes
        $settings_page = preg_replace('/(<[^>]+) style=".*?"/i', '$1', (string) $settings_page);

        // fix unclosed text area
        $settings_page = preg_replace('/<textarea (.*)\/>/i', '<textarea $1></textarea>', (string) $settings_page);

        return $settings_page;
    }

    private function getSettingsData()
    {
        $cp = $this->getPathSettingsDataFile();
        if (!self::getFilesystem()->exists($cp)) {
            // Fall back to the shipped template (see install.php) rather than an empty array,
            // which every template rendering `settings.*` would otherwise crash on.
            $cp .= '.example';
            if (!self::getFilesystem()->exists($cp)) {
                return [];
            }
        }

        $json = self::getFilesystem()->readFile($cp);

        return json_decode($json, true) ?? [];
    }

    public function getPresetsFromSettingsDataFile()
    {
        $array = $this->getSettingsData();

        return $array['presets'] ?? [];
    }

    public function getCurrentPreset()
    {
        $array = $this->getSettingsData();

        return $array['current'] ?? 'Default';
    }

    public function getPresetFromSettingsDataFile($preset)
    {
        $array = $this->getPresetsFromSettingsDataFile();

        return (is_array($array) && isset($array[$preset])) ? $array[$preset] : [];
    }

    public function getUrl(): string
    {
        return SYSTEM_URL . "themes/{$this->name}";
    }

    public function getPath(): string
    {
        return Path::join(PATH_THEMES, $this->name);
    }

    public function getPathConfig(): string
    {
        return Path::join($this->getPath(), 'config');
    }

    public function getPathAssets(): string
    {
        return Path::join($this->getPath(), 'assets');
    }

    public function getPathHtml(): string
    {
        return Path::join($this->getPath(), 'html');
    }

    public function getPathSettingsDataFile(): string
    {
        return Path::join($this->getPathConfig(), 'settings_data.json');
    }

    /**
     * @param string $text
     */
    private function strip_tags_content($text, $tags = '', $invert = true)
    {
        preg_match_all('/<(.+?)[\s]*\/?[\s]*>/si', trim((string) $tags), $tags);
        $tags = array_unique($tags[1]);

        if (!empty($tags)) {
            if ($invert === false) {
                return preg_replace('@<(?!(?:' . implode('|', $tags) . ')\b)(\w+)\b.*?>.*?</\1>@si', '', $text);
            }

            return preg_replace('@<(' . implode('|', $tags) . ')\b.*?>.*?</\1>@si', '', $text);
        } elseif ($invert === false) {
            return preg_replace('@<(\w+)\b.*?>.*?</\1>@si', '', $text);
        }

        return $text;
    }
}
