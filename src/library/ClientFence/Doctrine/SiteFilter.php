<?php

declare(strict_types=1);

namespace ClientFence\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * ClientFence: narrows a staff list of clients or tickets to one site (ClientFence\Site::filtered(), which enables it
 * only around that list's query). The `site` column is not mapped in the entities, so the condition is added in SQL.
 * Only the table in the `table` parameter is narrowed (a client subquery of the ticket search is not); a ticket
 * without its own site is on its client's, or with `apart` (the primary site keeps its records apart) on the primary
 * site, as ClientFence\Site::keySql(). `site` is the stored key; without it the primary site (no key).
 */
final class SiteFilter extends SQLFilter
{
    public const string NAME = 'clientfence_site';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        $table = $targetEntity->getTableName();
        if (!in_array($table, ['client', 'support_ticket'], true) || "'" . $table . "'" !== $this->getParameter('table')) {
            return '';
        }
        $site = $table === 'client' || $this->hasParameter('apart') ? $targetTableAlias . '.site'
            : "COALESCE({$targetTableAlias}.site, (SELECT cf_c.site FROM client cf_c WHERE cf_c.id = {$targetTableAlias}.client_id))";

        // ClientFence core patch: an explicitly primary ticket also matches the primary staff filter.
        return $this->hasParameter('site') ? $site . ' = ' . $this->getParameter('site') : "NULLIF({$site}, '') IS NULL";
    }
}
