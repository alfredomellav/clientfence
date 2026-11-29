<?php

declare(strict_types=1);

namespace ClientFence\Api;

use ClientFence\InformationException;
use ClientFence\Site;

/**
 * ClientFence: the sites a staff member works on (Site::staffSites(), "Staff per site" in Site's class comment) for an
 * admin API call, checked before it runs: the records it names, the site a new record goes on, and calls that work on
 * every site at once. Lists and totals are narrowed in their own SQL instead.
 */
final class StaffSiteCheck
{
    /** Calls whose `id` (and `ids`) are records of a Site::RECORDS type; `id` of any other call is another row. */
    private const array IDS = [
        'order' => ['order_get', 'order_update', 'order_activate', 'order_renew', 'order_suspend', 'order_unsuspend', 'order_cancel', 'order_uncancel',
            'order_delete', 'order_update_config', 'order_service', 'order_status_history_get_list', 'order_status_history_add', 'order_addons',
            'order_addon_offers', 'order_promo_set', 'order_can_cancel_at_period_end', 'order_move_targets', 'order_move_product', 'order_move_client',
            'order_options_get', 'order_options_update', 'order_first_payment', 'order_upgrade_history', 'order_cancel_request_get', 'order_batch_delete',
            'invoice_renewal_invoice', 'invoice_batch_renewal_invoice'],
        'invoice' => ['invoice_get', 'invoice_mark_as_paid', 'invoice_approve', 'invoice_reverse_payment', 'invoice_reverse_part_payment', 'invoice_refund',
            'invoice_refund_gateway', 'invoice_update', 'invoice_delete', 'invoice_pay_with_credits', 'invoice_apply_credit', 'invoice_remove_credit',
            'invoice_send_reminder', 'invoice_send_invoice', 'invoice_card_charge', 'invoice_batch_delete', 'invoice_batch_mark_paid', 'invoice_batch_cancel',
            'invoice_batch_mark_unpaid', 'invoice_batch_send_reminder'],
        'quote' => ['invoice_quote_get', 'invoice_quote_save', 'invoice_quote_delete', 'invoice_quote_send', 'invoice_quote_accept', 'invoice_quote_pdf'],
        'client' => ['client_get', 'client_login', 'client_login_link', 'client_update', 'client_delete', 'client_change_password', 'client_privacy_anonymize',
            'client_hosting_network', 'client_balance_add_funds', 'client_balance_deduct', 'client_summary', 'client_trust_score', 'client_close',
            'client_support_pin', 'client_support_pin_new', 'client_balance_alert_get', 'client_batch_delete'],
        'ticket' => ['support_ticket_get', 'support_ticket_update', 'support_ticket_delete', 'support_ticket_reply', 'support_ticket_close',
            'support_ticket_merge', 'support_batch_delete', 'support_batch_ticket_close', 'support_batch_ticket_pin', 'support_batch_ticket_unpin'],
    ];

    /** Calls whose `id` is a row of an order's (its table, with `client_order_id`): checked as that order. */
    private const array ORDER_ROWS = ['order_cancel_request_accept' => 'client_order_cancel_request', 'order_cancel_request_stop' => 'client_order_cancel_request',
        'order_hold_approve' => 'client_order_hold', 'order_hold_refuse' => 'client_order_hold', 'order_failed_action_retry' => 'client_order_action_failure',
        'order_failed_action_dismiss' => 'client_order_action_failure', 'order_status_history_delete' => 'client_order_status'];

    /** Calls of another module that change the client `client_id` names (act on it, not only view its shared profile). */
    private const array CLIENT_CHANGES = ['order_move_client'];

    /** Parameters that name a record in any admin call. */
    private const array PARAMS = ['order_id' => 'order', 'invoice_id' => 'invoice', 'ticket_id' => 'ticket', 'support_ticket_id' => 'ticket', 'quote_id' => 'quote', 'client_id' => 'client'];

    /** Calls that make a record for `client_id` (with no `id`): on the chosen `site`, else on the client's own site. */
    private const array CREATES = ['order_create', 'order_create_many', 'support_ticket_create', 'invoice_prepare', 'invoice_funds_invoice', 'invoice_quote_save'];

    /**
     * Calls that work on every site at once unless they name a client, invoice or order (then checked as such): for
     * staff whom no site is closed to. So are the invoice module's transaction calls, and the four modules' batch calls
     * not in IDS (jobs over every record, or rows of no site's).
     */
    private const array EVERY_SITE = ['order_export_csv', 'invoice_export_csv', 'client_export_csv', 'invoice_report', 'invoice_report_csv',
        'order_bulk_price_preview', 'order_bulk_price_apply', 'order_move_services_preview', 'order_move_services', 'order_hold_list',
        'order_cancel_request_list', 'order_failed_action_get_list', 'client_balance_get_list'];

    /**
     * @throws InformationException when the call is for a site the staff member may not work on
     */
    public static function check(\Pimple\Container $di, string $mod, string $method, array $data): void
    {
        $operation = preg_match('/(^|_)(get|list|pdf|history|targets|offers|summary|page|score|network|service|addons|options|period_end)$/', $method) === 1 ? 'view' : 'act';
        $sites = Site::staffSites($di, $operation);
        if ($sites === null) {
            return;
        }
        $call = $mod . '_' . $method;
        $refused = new InformationException('You cannot work on this site.', [], 403);
        $idType = null;
        foreach (self::IDS as $type => $calls) {
            $idType = in_array($call, $calls, true) ? $type : $idType;
        }
        $scoped = isset($data['client_id']) || isset($data['invoice_id']) || isset($data['order_id']);
        if ((!$scoped && (in_array($call, self::EVERY_SITE, true) || ($mod === 'invoice' && str_starts_with($method, 'transaction_'))))
            || ($idType === null && in_array($mod, ['order', 'invoice', 'client', 'support'], true) && str_starts_with($method, 'batch_'))) {
            throw $refused;
        }

        $named = [];
        foreach (self::PARAMS as $param => $type) {
            if (isset($data[$param]) && is_scalar($data[$param])) {
                // Another module's call names a client as a reference: its shared profile.
                $named[] = [$type, (int) $data[$param], $type === 'client' && $mod !== 'client' && !in_array($call, self::CLIENT_CHANGES, true) ? 'view' : $operation];
            }
        }
        if ($idType !== null) {
            $ids = $data['ids'] ?? [];
            $ids = is_array($ids) ? $ids : (preg_split('/[^0-9]+/', is_scalar($ids) ? (string) $ids : '', -1, PREG_SPLIT_NO_EMPTY) ?: []);
            foreach ([$data['id'] ?? null, ...$ids] as $id) {
                if (is_scalar($id) && (int) $id > 0) {
                    $named[] = [$idType, (int) $id, $operation];
                }
            }
        }
        if (isset(self::ORDER_ROWS[$call], $data['id']) && is_scalar($data['id'])) {
            // A row that does not exist: its own lookup says so.
            $order = $di['dbal']->fetchOne('SELECT client_order_id FROM `' . self::ORDER_ROWS[$call] . '` WHERE id = ?', [(int) $data['id']]);
            if ($order !== false && $order !== null) {
                $named[] = ['order', (int) $order, $operation];
            }
        }
        foreach ($named as [$type, $id, $op]) {
            if (!Site::staffMayOpen($di, $type, $id, $op)) {
                throw $refused;
            }
        }

        if (!in_array($call, [...self::CREATES, 'client_create'], true) || isset($data['id'])) {
            return;
        }
        // A new record: on the chosen site, else the client's own (a new client: the site staff are on).
        $site = $data['site'] ?? null;
        if (is_string($site) && $site !== '') {
            $allowed = in_array($site === Site::PRIMARY ? null : $site, $sites, true);
        } elseif ($call === 'client_create') {
            $allowed = in_array(Site::current($di)->key, $sites, true);
        } else {
            $allowed = !isset($data['client_id']) || !is_scalar($data['client_id']) || Site::staffMayOpen($di, 'client', (int) $data['client_id'], 'act');
        }
        if (!$allowed) {
            throw $refused;
        }
    }
}
