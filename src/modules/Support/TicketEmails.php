<?php

declare(strict_types=1);

namespace ClientFence\Mod\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Pimple\Container;

final class TicketEmails
{
    public static function receives(Container $di, int $adminId, ?int $helpdeskId): bool
    {
        if (!self::emailsOn($di, $adminId)) {
            return false;
        }

        try {
            return $helpdeskId === null || !self::db($di)->fetchOne('SELECT 1 FROM support_helpdesk_staff_off WHERE helpdesk_id = ? AND admin_id = ?', [$helpdeskId, $adminId]);
        } catch (TableNotFoundException) {
            return true;
        }
    }

    /** @return list<int> */
    public static function staffOff(Container $di, int $helpdeskId): array
    {
        try {
            return array_map(intval(...), self::db($di)->fetchFirstColumn('SELECT admin_id FROM support_helpdesk_staff_off WHERE helpdesk_id = ? ORDER BY admin_id', [$helpdeskId]));
        } catch (TableNotFoundException) {
            return [];
        }
    }

    /** @param list<int|string> $tickedAdminIds */
    public static function saveHelpdeskStaff(Container $di, int $helpdeskId, array $tickedAdminIds): void
    {
        $active = array_keys(TicketAssign::staff($di));
        $off = array_diff($active, $tickedAdminIds);
        $db = self::db($di);
        self::withTables($di, static fn () => $db->transactional(static function (Connection $db) use ($helpdeskId, $active, $off): void {
            // Only the active staff are on the form: an inactive member's choice stays for when they are back.
            $db->executeStatement('DELETE FROM support_helpdesk_staff_off WHERE helpdesk_id = ? AND admin_id IN (?)', [$helpdeskId, $active], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]);
            foreach ($off as $adminId) {
                $db->insert('support_helpdesk_staff_off', ['helpdesk_id' => $helpdeskId, 'admin_id' => $adminId]);
            }
        }));
    }

    public static function emailsOn(Container $di, int $adminId): bool
    {
        try {
            return !self::db($di)->fetchOne('SELECT 1 FROM support_staff_ticket_email_off WHERE admin_id = ?', [$adminId]);
        } catch (TableNotFoundException) {
            return true;
        }
    }

    public static function saveEmailsOn(Container $di, int $adminId, bool $on): void
    {
        $sql = $on ? 'DELETE FROM support_staff_ticket_email_off WHERE admin_id = ?' : 'REPLACE INTO support_staff_ticket_email_off (admin_id) VALUES (?)';
        self::withTables($di, static fn () => self::db($di)->executeStatement($sql, [$adminId]));
    }

    public static function sendsOpenEmail(Container $di, int $helpdeskId): bool
    {
        try {
            return !self::db($di)->fetchOne('SELECT 1 FROM support_helpdesk_no_open_email WHERE helpdesk_id = ?', [$helpdeskId]);
        } catch (TableNotFoundException) {
            return true;
        }
    }

    public static function saveSendsOpenEmail(Container $di, int $helpdeskId, bool $on): void
    {
        $sql = $on ? 'DELETE FROM support_helpdesk_no_open_email WHERE helpdesk_id = ?' : 'REPLACE INTO support_helpdesk_no_open_email (helpdesk_id) VALUES (?)';
        self::withTables($di, static fn () => self::db($di)->executeStatement($sql, [$helpdeskId]));
    }

    private static function withTables(Container $di, callable $save): void
    {
        try {
            $save();
        } catch (TableNotFoundException) {
            \ClientFence\Mod\Clientfence\Service::ensureTables($di, true);
            $save();
        }
    }

    private static function db(Container $di): Connection
    {
        return $di['em']->getConnection();
    }
}
