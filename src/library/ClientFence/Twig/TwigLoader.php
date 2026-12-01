<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling.
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Twig;

use ClientFence\Twig\Enum\AppArea;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Twig\Loader\FilesystemLoader;

class TwigLoader extends FilesystemLoader
{
    private readonly Filesystem $filesystem;

    /**
     * Create new TwigLoader with FOSSBilling-specific path configuration.
     *
     * @param AppArea $appArea   either 'admin' or 'client'
     * @param string  $themePath path to the theme directory
     */
    public function __construct(AppArea $appArea, string $themePath)
    {
        parent::__construct();

        $this->filesystem = new Filesystem();

        // Load path in priority order: custom theme files, default theme, module templates.
        // ClientFence: a theme that extends another (manifest "extends") comes first, its parent after it, so the
        // child keeps only the templates it changes (Mod\Theme\Model\Theme::parentOf()).
        $paths = [];
        foreach (self::themeChain($themePath) as $path) {
            $customPath = Path::join($path, 'html_custom');
            if ($this->filesystem->exists($customPath)) {
                $paths[] = $customPath;
            }
            $defaultPath = Path::join($path, 'html');
            if ($this->filesystem->exists($defaultPath)) {
                $paths[] = $defaultPath;
            }
        }
        $paths = array_merge($paths, $this->getModuleTemplatePaths($appArea));

        $this->setPaths($paths);

        // Add additional path to load symbols if they exist (the parent theme's when the child has none).
        foreach (self::themeChain($themePath) as $path) {
            $symbolPath = Path::join($path, 'assets', 'build', 'symbol');
            if ($this->filesystem->exists($symbolPath)) {
                $this->prependPath($symbolPath, 'symbol');

                break;
            }
        }
    }

    /**
     * ClientFence: the theme folder and the folders of the themes it extends, child first.
     *
     * @return list<string>
     */
    public static function themeChain(string $themePath): array
    {
        $chain = [$themePath];
        // At most a few steps: a manifest cycle (a extends b extends a) stops here.
        for ($i = 0; $i < 5; ++$i) {
            $parent = \ClientFence\Mod\Theme\Model\Theme::parentOf(end($chain));
            if ($parent === null || in_array(Path::join(PATH_THEMES, $parent), $chain, true)) {
                break;
            }
            $chain[] = Path::join(PATH_THEMES, $parent);
        }

        return $chain;
    }

    /**
     * Override findTemplate to handle module icon naming convention.
     * Handles module icon naming convention for icon.svg files.
     */
    #[\Override]
    protected function findTemplate(string $name, bool $throw = true)
    {
        // Normalize name (same as parent's private normalizeName)
        $name = preg_replace('#/{2,}#', '/', str_replace('\\', '/', $name));

        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        // Handle module icons: mod_ModuleName_icon.svg -> PATH_MODS/ModuleName/icon.svg
        // Also handles mod_ModuleName_filename.svg -> PATH_MODS/ModuleName/filename.svg
        if (preg_match('/^mod_([A-Za-z0-9]+)_(.+\.svg)$/', (string) $name, $matches)) {
            $moduleName = $matches[1];
            $iconFile = $matches[2];
            $iconPath = Path::join(PATH_MODS, $moduleName, $iconFile);
            if ($this->filesystem->exists($iconPath)) {
                return $this->cache[$name] = $iconPath;
            }
        }

        return parent::findTemplate($name, $throw);
    }

    /**
     * Get module template paths for the specified app area.
     *
     * @param AppArea $appArea the application area as an AppArea enum value
     *
     * @return string[] array of module template paths
     */
    private function getModuleTemplatePaths(AppArea $appArea): array
    {
        // ClientFence core patch: one glob instead of a Finder walk of every module folder (about
        // 10 ms on each page); no two modules share a template name, so the order does not matter.
        return glob(Path::join(PATH_MODS, '*', 'templates', $appArea->value), GLOB_ONLYDIR) ?: [];
    }
}
