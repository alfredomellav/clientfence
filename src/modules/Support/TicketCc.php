<?php

declare(strict_types=1);

namespace ClientFence\Mod\Support;

use ClientFence\Doctrine\RowLock;
use ClientFence\InformationException;
use ClientFence\Mod\Support\Entity\SupportTicket;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Pimple\Container;

final class TicketCc
{
    public const MAX_RECIPIENTS = 20;

    /** @return list<string> */
    public static function list(Container $di, int $ticketId): array
    {
        try {
            return $di['em']->getConnection()->fetchFirstColumn('SELECT email FROM support_ticket_cc WHERE ticket_id = ? ORDER BY email', [$ticketId]);
        } catch (TableNotFoundException) {
            return [];
        }
    }

    /**
     * The checked, lower-cased, de-duplicated addresses of `$cc` (a list or comma-separated text). The open forms check
     * them before the ticket's transaction, as a refusal inside it closes the entity manager.
     *
     * @return list<string>
     */
    public static function addresses(Container $di, string|array $cc, string $owner = ''): array
    {
        $addresses = [];
        foreach ((array) $cc as $entry) {
            if (!is_string($entry)) {
                throw new InformationException('Enter a valid CC email address.');
            }
            foreach (preg_split('/[,;\s]+/', strtolower($entry), -1, PREG_SPLIT_NO_EMPTY) as $address) {
                $addresses[$address] = $address;
            }
        }
        if (count($addresses) > self::MAX_RECIPIENTS) {
            throw new InformationException('A ticket can have at most 20 CC recipients.');
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new InformationException('Enter a valid CC email address.');
            }
            $ownAddresses ??= MailImport::ownAddresses($di);
            if (in_array($address, $ownAddresses, true)) {
                throw new InformationException('This address belongs to the help desk or a staff member and cannot be a CC recipient.');
            }
            if ($address === strtolower(trim($owner))) {
                throw new InformationException('The ticket owner already receives these emails.');
            }
        }

        return array_values($addresses);
    }

    /** @return list<string> */
    public static function save(Container $di, SupportTicket|int $ticket, string|array $cc): array
    {
        $ticketId = is_int($ticket) ? $ticket : (int) $ticket->getId();
        $replace = static function (Connection $db) use ($di, $ticketId, $cc): array {
            // Lock the ticket so simultaneous edits replace the whole list even when it starts empty.
            $owner = $db->fetchOne("SELECT (SELECT COALESCE(email, '') FROM client WHERE id = t.client_id) FROM support_ticket t WHERE t.id = ?" . RowLock::suffix($db), [$ticketId]);
            if ($owner === false) {
                throw new InformationException('Ticket not found', [], 404);
            }
            if ($owner === null) {
                throw new InformationException('CC recipients can only be added to client tickets.');
            }
            $addresses = self::addresses($di, $cc, (string) $owner);
            sort($addresses, SORT_STRING);
            $db->delete('support_ticket_cc', ['ticket_id' => $ticketId]);
            $now = date('Y-m-d H:i:s');
            foreach ($addresses as $address) {
                $db->insert('support_ticket_cc', ['ticket_id' => $ticketId, 'email' => $address, 'created_at' => $now]);
            }

            return $addresses;
        };
        $db = $di['em']->getConnection();
        try {
            $addresses = $db->transactional($replace);
        } catch (TableNotFoundException $e) {
            // Creating a table would commit the open ticket transaction.
            if ($db->isTransactionActive()) {
                throw $e;
            }
            \ClientFence\Mod\Clientfence\Service::ensureTables($di, true);
            $addresses = $db->transactional($replace);
        }
        $di['logger']->info('Updated CC recipients on ticket #%s', $ticketId);

        return $addresses;
    }
}
