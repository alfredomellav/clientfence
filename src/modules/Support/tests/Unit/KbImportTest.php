<?php

declare(strict_types=1);

/**
 * Datandes: console.php support:kb-import loads kb/datandes.php once. The repositories and the entity manager are
 * fakes that keep what is persisted, so a second run can see the first one's work.
 */

use ClientFence\Mod\Support\Commands\KbImport;
use ClientFence\Mod\Support\Entity\KbArticle;
use ClientFence\Mod\Support\Entity\KbArticleCategory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Tests\Helpers\container;

function kbImportWorld(): object
{
    $world = new stdClass();
    $world->saved = [];
    $find = fn (string $class): object => new class($world, $class) {
        public function __construct(private object $world, private string $class)
        {
        }

        public function findOneBy(array $by): ?object
        {
            foreach ($this->world->saved as $entity) {
                if ($entity instanceof $this->class && $entity->getSlug() === $by['slug']) {
                    return $entity;
                }
            }

            return null;
        }
    };
    $support = Mockery::mock();
    $support->allows('getKbArticleCategoryRepository')->andReturn($find(KbArticleCategory::class));
    $support->allows('getKbArticleRepository')->andReturn($find(KbArticle::class));
    $em = Mockery::mock();
    $em->allows('persist')->andReturnUsing(function (object $entity) use ($world): void {
        $world->saved[] = $entity;
    });
    $em->allows('flush');

    $di = container();
    $di['em'] = $em;
    $di['logger'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn (): object => $support);
    $command = new KbImport();
    $command->setDi($di);
    $world->tester = new CommandTester($command);

    return $world;
}

test('the starting articles have unique slugs, a title and content', function (): void {
    $data = include dirname(__DIR__, 2) . '/kb/datandes.php';
    $slugs = [];
    foreach ($data as $category) {
        expect($category['slug'])->toMatch('/^[a-z0-9-]+$/');
        foreach ($category['articles'] as $article) {
            expect($article['slug'])->toMatch('/^[a-z0-9-]+$/')
                ->and($article['title'])->not->toBe('')
                ->and(trim($article['content']))->not->toBe('');
            $slugs[] = $article['slug'];
        }
    }
    expect($slugs)->toBe(array_unique($slugs));
});

test('it adds the categories and published articles, and a second run adds nothing', function (): void {
    $world = kbImportWorld();
    expect($world->tester->execute([]))->toBe(Command::SUCCESS);
    $articles = array_values(array_filter($world->saved, fn (object $e): bool => $e instanceof KbArticle));
    $count = count($articles);
    expect($count)->toBeGreaterThan(10)
        ->and($articles[0]->getStatus())->toBe(KbArticle::ACTIVE)
        ->and($articles[0]->getSlug())->toBe('entrar-y-recuperar-contrasena')
        ->and($articles[0]->getCategory()->getSlug())->toBe('primeros-pasos');

    $saved = count($world->saved);
    $world->tester->execute([]);
    expect(count($world->saved))->toBe($saved)
        ->and($world->tester->getDisplay())->toContain('Added 0 categories and 0 articles');
});

test('a dry run saves nothing and drafts stay drafts', function (): void {
    $world = kbImportWorld();
    $world->tester->execute(['--dry-run' => true]);
    expect($world->saved)->toBe([])
        ->and($world->tester->getDisplay())->toContain('Would add 5 categories');

    $world->tester->execute(['--draft' => true]);
    $article = array_values(array_filter($world->saved, fn (object $e): bool => $e instanceof KbArticle))[0];
    expect($article->getStatus())->toBe(KbArticle::DRAFT);
});
