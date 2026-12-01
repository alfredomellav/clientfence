<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use ClientFence\Twig\Enum\AppArea;
use ClientFence\Twig\TwigLoader;
use Twig\Error\LoaderError;

test('templates', function (): void {
    $loader = new TwigLoader(AppArea::CLIENT, PATH_THEMES . DIRECTORY_SEPARATOR . 'palisade');
    $test = $loader->getSourceContext('mod_page_login.html.twig');
    $test2 = $loader->getSourceContext('error.html.twig');

    expect($test)->toBeObject();
    expect($test2)->toBeObject();
});

test('exception', function (): void {
    $loader = new TwigLoader(AppArea::CLIENT, PATH_THEMES . DIRECTORY_SEPARATOR . 'palisade');

    expect(fn (): Twig\Source => $loader->getSourceContext('mod_non_existing_settings.html.twig'))
        ->toThrow(LoaderError::class);
});

test('no two modules ship a template of the same name, so module path order cannot change a page', function (): void {
    foreach (AppArea::cases() as $area) {
        $names = [];
        foreach (glob(PATH_MODS . '/*/templates/' . $area->value, GLOB_ONLYDIR) ?: [] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $names[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }

        expect(array_keys(array_filter(array_count_values($names), static fn (int $n): bool => $n > 1)))->toBe([], $area->value);
    }
});

// ClientFence: a theme that extends another (manifest "extends") keeps only the templates it changes.
test('a theme that extends another finds its own templates first and the parent\'s after them', function (): void {
    $themes = PATH_THEMES . DIRECTORY_SEPARATOR;
    $child = $themes . 'test_child_theme';
    $parent = $themes . 'test_parent_theme';
    $filesystem = new Symfony\Component\Filesystem\Filesystem();
    $filesystem->dumpFile($parent . '/html/layout.html.twig', 'parent layout');
    $filesystem->dumpFile($parent . '/html/partials/footer.html.twig', 'parent footer');
    $filesystem->dumpFile($parent . '/assets/build/symbol/icons-sprite.svg', '<svg/>');
    $filesystem->dumpFile($child . '/html/partials/footer.html.twig', 'child footer');
    $filesystem->dumpFile($child . '/manifest.json', json_encode(['name' => 'Child', 'extends' => 'test_parent_theme']));

    try {
        expect(TwigLoader::themeChain($child))->toBe([$child, $parent])
            ->and(TwigLoader::themeChain($parent))->toBe([$parent]);
        $loader = new TwigLoader(AppArea::CLIENT, $child);
        expect($loader->getSourceContext('partials/footer.html.twig')->getCode())->toBe('child footer')
            ->and($loader->getSourceContext('layout.html.twig')->getCode())->toBe('parent layout')
            ->and($loader->exists('@symbol/icons-sprite.svg'))->toBeTrue();

        // A parent that is not installed, a path, or the theme itself: no parent.
        foreach (['../palisade', 'missing_theme', 'test_child_theme'] as $bad) {
            $filesystem->dumpFile($child . '/manifest.json', json_encode(['extends' => $bad]));
            expect(TwigLoader::themeChain($child))->toBe([$child], $bad);
        }
    } finally {
        $filesystem->remove([$child, $parent]);
    }
});
