<?php

declare(strict_types=1);

namespace ClientFence\Mod\Support\Commands;

use ClientFence\Mod\Support\Entity\KbArticle;
use ClientFence\Mod\Support\Entity\KbArticleCategory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Datandes: loads the starting knowledge base (kb/datandes.php) into the Support module. Categories and articles
 * are matched by their slug, so running it again only adds what is missing and never changes an edited article.
 */
#[AsCommand(
    name: 'support:kb-import',
    description: 'Loads the starting knowledge base articles; existing ones are left as they are',
    hidden: false
)]
class KbImport extends Command implements \ClientFence\InjectionAwareInterface
{
    protected $di;

    public function setDi($di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'A PHP file returning the categories and their articles', dirname(__DIR__) . '/kb/datandes.php');
        $this->addOption('draft', null, InputOption::VALUE_NONE, 'Add the articles as drafts instead of published');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be added');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getOption('file');
        $data = is_file($file) ? include $file : null;
        if (!is_array($data)) {
            $output->writeln(sprintf('<error>%s does not return a list of categories.</error>', $file));

            return Command::FAILURE;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $status = $input->getOption('draft') ? KbArticle::DRAFT : KbArticle::ACTIVE;

        /** @var \ClientFence\Mod\Support\Service $support */
        $support = $this->di['mod_service']('support');
        $categories = $support->getKbArticleCategoryRepository();
        $articles = $support->getKbArticleRepository();
        $em = $this->di['em'];
        $added = ['categories' => 0, 'articles' => 0];
        $skipped = 0;

        foreach ($data as $entry) {
            $category = $categories->findOneBy(['slug' => $entry['slug']]);
            if ($category instanceof KbArticleCategory) {
                $output->writeln(sprintf('Category "%s" is already there.', $entry['title']));
            } else {
                $output->writeln(sprintf('Adding category "%s".', $entry['title']));
                ++$added['categories'];
                if (!$dryRun) {
                    $category = (new KbArticleCategory())->setTitle($entry['title'])->setDescription($entry['description'] ?? null)->setSlug($entry['slug']);
                    $em->persist($category);
                    $em->flush();
                }
            }

            foreach ($entry['articles'] as $article) {
                if ($articles->findOneBy(['slug' => $article['slug']]) instanceof KbArticle) {
                    $output->writeln(sprintf('  Article "%s" is already there.', $article['title']));
                    ++$skipped;

                    continue;
                }
                $output->writeln(sprintf('  Adding article "%s".', $article['title']));
                ++$added['articles'];
                if (!$dryRun) {
                    // Made here rather than with kbCreateArticle(): its slug drops the accented letters ("c-mo-pagar").
                    $em->persist((new KbArticle())
                        ->setCategory($category)
                        ->setTitle($article['title'])
                        ->setSlug($article['slug'])
                        ->setStatus($status)
                        ->setContent(\ClientFence\Tools::sanitizeMarkdownContent($article['content'])));
                    $em->flush();
                }
            }
        }

        if (!$dryRun && array_sum($added) > 0) {
            $this->di['logger']->info('Loaded %s knowledge base categories and %s articles from the console', $added['categories'], $added['articles']);
        }
        $output->writeln(sprintf(
            '%s %d categories and %d articles%s; %d articles were already there.',
            $dryRun ? 'Would add' : 'Added',
            $added['categories'],
            $added['articles'],
            $status === KbArticle::DRAFT ? ' (as drafts)' : '',
            $skipped
        ));

        return Command::SUCCESS;
    }
}
