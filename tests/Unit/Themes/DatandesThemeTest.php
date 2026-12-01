<?php

declare(strict_types=1);

/**
 * ClientFence: the Datandes client area theme (themes/datandes) extends Palisade: it ships only its own
 * templates, stylesheet, fonts and logos; everything else comes from Palisade through the theme chain
 * (Twig\TwigLoader::themeChain(), the asset_url filter, svg_sprite() and the settings page).
 */

use ClientFence\Twig\Enum\AppArea;
use ClientFence\Twig\TwigLoader;
use Symfony\Component\Filesystem\Path;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

function datandesTwig(array $company = []): Environment
{
    // partials/asset_version.html.twig is written by Palisade's build (gitignored): a stand-in, then the theme chain.
    $loader = new ChainLoader([new ArrayLoader(['partials/asset_version.html.twig' => 'v1']), new TwigLoader(AppArea::CLIENT, Path::join(PATH_THEMES, 'datandes'))]);
    $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('trans', static fn (string $text): string => $text));
    $twig->addFilter(new TwigFilter('url', static fn (string $path): string => '/' . ltrim($path, '/')));
    // asset_url as ClientFenceExtension resolves it: the theme that has the file, Datandes or Palisade.
    $twig->addFilter(new TwigFilter('asset_url', static fn (string $asset): string => '/themes/' . (file_exists(Path::join(PATH_THEMES, 'datandes/assets', $asset)) ? 'datandes' : 'palisade') . '/assets/' . $asset));
    $twig->addFilter(new TwigFilter('public_asset_url', static fn (string $asset): string => '/public/assets/' . $asset));
    $twig->addFilter(new TwigFilter('script_tag', static fn (string $url): string => '<script src="' . $url . '"></script>', ['is_safe' => ['html']]));
    $twig->addFilter(new TwigFilter('stylesheet_tag', static fn (string $url): string => '<link rel="stylesheet" href="' . $url . '">', ['is_safe' => ['html']]));
    $twig->addFunction(new TwigFunction('render_widgets', static fn (): string => ''));
    $twig->addGlobal('csp_nonce', 'nonce');
    $twig->addGlobal('settings', ['theme' => 'light']);
    $twig->addGlobal('guest', new class($company) {
        public function __construct(private array $company)
        {
        }

        public function __call(string $name, array $args): mixed
        {
            return match ($name) {
                'system_company' => $this->company + ['name' => 'Datandes SpA', 'logo_url' => '', 'logo_url_dark' => '', 'favicon_url' => ''],
                'extension_is_on' => false,
                default => null,
            };
        }
    });

    return $twig;
}

test('the theme extends Palisade and ships only what it changes', function (): void {
    $theme = Path::join(PATH_THEMES, 'datandes');
    $manifest = json_decode((string) file_get_contents($theme . '/manifest.json'), true);

    expect($manifest['extends'])->toBe('palisade')
        ->and(ClientFence\Mod\Theme\Model\Theme::parentOf($theme))->toBe('palisade')
        ->and(TwigLoader::themeChain($theme))->toBe([$theme, Path::join(PATH_THEMES, 'palisade')])
        ->and(array_map('basename', glob($theme . '/html/*.twig') ?: []))->toBe(['partial_company_logo.html.twig'])
        ->and(array_map('basename', glob($theme . '/html/partials/*.twig') ?: []))->toBe(['head.html.twig'])
        ->and(file_exists($theme . '/html/layout_default.html.twig'))->toBeFalse();
    // The settings page is Palisade's; the defaults are the theme's own (Spanish, the Datandes links).
    $model = new ClientFence\Mod\Theme\Model\Theme('datandes');
    expect($model->getSettingsPageHtml())->toContain('name="footer_signature"')
        ->and($model->getPresetFromSettingsDataFile('Datandes')['footer_link_1_title'])->toBe('Términos del servicio')
        ->and($model->getCurrentPreset())->toBe('Datandes');
});

test('Palisade templates render through the Datandes theme', function (): void {
    $loader = new TwigLoader(AppArea::CLIENT, Path::join(PATH_THEMES, 'datandes'));

    expect($loader->exists('layout_default.html.twig'))->toBeTrue()
        ->and($loader->exists('mod_page_login.html.twig'))->toBeTrue()
        ->and($loader->getSourceContext('partials/head.html.twig')->getPath())->toStartWith(Path::join(PATH_THEMES, 'datandes'))
        ->and($loader->getSourceContext('partials/footer.html.twig')->getPath())->toStartWith(Path::join(PATH_THEMES, 'palisade'));
});

test('the head loads Palisade\'s stylesheet, then the Datandes one, and the Datandes favicon when the company has none', function (): void {
    $head = datandesTwig()->render('partials/head.html.twig', ['page_title' => 'Panel', 'is_rtl' => false, 'guest_gated' => false]);

    expect($head)->toContain('/themes/palisade/assets/build/css/palisade.css')
        ->toContain('/themes/datandes/assets/datandes.css')
        ->toContain('<link rel="icon" href="/themes/datandes/assets/img/favicon.svg">')
        ->and(strpos($head, 'palisade.css'))->toBeLessThan(strpos($head, 'datandes.css'));

    $own = datandesTwig(['favicon_url' => '/uploads/favicon.png'])->render('partials/head.html.twig', ['page_title' => 'Panel', 'is_rtl' => true, 'guest_gated' => false]);
    expect($own)->toContain('<link rel="icon" href="/uploads/favicon.png">')->toContain('palisade.rtl.css');
});

test('the logo is the company\'s when set, else the Datandes logo that ships with the theme', function (): void {
    $fallback = datandesTwig()->render('partial_company_logo.html.twig', ['variant' => 'inverse']);
    expect($fallback)->toContain('src="/themes/datandes/assets/img/datandes-logo-dark.svg"')->toContain('alt="Datandes SpA"');

    $auto = datandesTwig()->render('partial_company_logo.html.twig', []);
    expect($auto)->toContain('class="hide-theme-dark" src="/themes/datandes/assets/img/datandes-logo.svg"')
        ->toContain('class="hide-theme-light" src="/themes/datandes/assets/img/datandes-logo-dark.svg"');

    $company = datandesTwig(['logo_url' => '/uploads/logo.png'])->render('partial_company_logo.html.twig', ['variant' => 'inverse']);
    expect($company)->toContain('src="/uploads/logo.png"')->not->toContain('datandes-logo');

    $text = datandesTwig()->render('partial_company_logo.html.twig', ['show_logo' => '0']);
    expect($text)->toContain('<span class="bf-logo-text">Datandes SpA</span>')->not->toContain('<img');
});

test('the stylesheet sets the Datandes colours and fonts, and every file it names ships with the theme', function (): void {
    $theme = Path::join(PATH_THEMES, 'datandes');
    $css = (string) file_get_contents($theme . '/assets/datandes.css');

    expect($css)->toContain('--dtd-azul: #0b5fff')->toContain('--dtd-azul-osc: #083a9a')->toContain('--dtd-noche: #050e21')
        ->toContain('--bf-sidebar-bg: var(--dtd-noche)')->toContain('font-family: "Plus Jakarta Sans"')->toContain('font-family: "Source Sans 3"');
    preg_match_all('/url\("([^"]+)"\)/', $css, $urls);
    expect($urls[1])->not->toBeEmpty();
    foreach (array_unique($urls[1]) as $url) {
        expect(file_exists(Path::join($theme, 'assets', $url)))->toBeTrue($url);
    }
    foreach (['img/datandes-logo.svg', 'img/datandes-logo-dark.svg', 'img/favicon.svg', 'fonts/plus-jakarta-sans-OFL.txt'] as $file) {
        expect(file_exists(Path::join($theme, 'assets', $file)))->toBeTrue($file);
    }
});

test('the Datandes head keeps every line of Palisade\'s head, so a change there is not lost here', function (): void {
    // The templates without their comments, a trimmed line each; the favicon lines differ on purpose.
    $lines = static fn (string $theme): array => array_values(array_filter(array_map('trim', explode("\n", (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents(Path::join(PATH_THEMES, $theme, 'html/partials/head.html.twig'))))), static fn (string $line): bool => $line !== '' && !str_contains($line, 'rel="icon"') && !str_contains($line, 'favicon_url')));
    $datandes = $lines('datandes');
    foreach ($lines('palisade') as $line) {
        // Palisade's favicon lines are replaced by one with the Datandes fallback; everything else is kept as is.
        expect(in_array($line, $datandes, true))->toBeTrue($line);
    }
});
