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
            'support_ticket_merge', 'support_task_complete', 'support_batch_delete', 'support_batch_ticket_close', 'support_batch_ticket_pin',
            'support_batch_ticket_unpin'],
    ];

    /**
     * Calls whose `id` (and `ids`) are rows of another table: [table, column, RECORDS type] checks each as the record in
     * that column, or (a fourth column) by its client's own site when it has none; a null type checks the row's own `site` column
     * (a sent email).
     */
    private const array ROWS = [
        'order_cancel_request_accept' => ['client_order_cancel_request', 'client_order_id', 'order'],
        'order_cancel_request_stop' => ['client_order_cancel_request', 'client_order_id', 'order'],
        'order_hold_approve' => ['client_order_hold', 'client_order_id', 'order'], 'order_hold_refuse' => ['client_order_hold', 'client_order_id', 'order'],
        'order_failed_action_retry' => ['client_order_action_failure', 'client_order_id', 'order'],
        'order_failed_action_dismiss' => ['client_order_action_failure', 'client_order_id', 'order'],
        'order_status_history_delete' => ['client_order_status', 'client_order_id', 'order'],
        'invoice_item_delete' => ['invoice_item', 'invoice_id', 'invoice'], 'invoice_item_requeue' => ['invoice_item', 'invoice_id', 'invoice'],
        // A subscription's rel_id is its invoice (rel_type 'invoice'); one staff made without an invoice goes by its client.
        'invoice_subscription_get' => ['subscription', 'rel_id', 'invoice', 'client_id'], 'invoice_subscription_update' => ['subscription', 'rel_id', 'invoice', 'client_id'],
        'invoice_subscription_delete' => ['subscription', 'rel_id', 'invoice', 'client_id'],
        'invoice_transaction_get' => ['transaction', 'invoice_id', 'invoice'], 'invoice_transaction_update' => ['transaction', 'invoice_id', 'invoice'],
        'invoice_transaction_delete' => ['transaction', 'invoice_id', 'invoice'], 'invoice_transaction_process' => ['transaction', 'invoice_id', 'invoice'],
        'support_ticket_message_update' => ['support_ticket_message', 'support_ticket_id', 'ticket'],
        'support_ticket_message_history_get_list' => ['support_ticket_message', 'support_ticket_id', 'ticket'],
        'support_note_delete' => ['support_ticket_note', 'support_ticket_id', 'ticket'],
        'support_ticket_secret_open' => ['support_ticket_secret', 'ticket_id', 'ticket'], 'support_ticket_secret_delete' => ['support_ticket_secret', 'ticket_id', 'ticket'],
        'email_email_get' => ['activity_client_email', 'site', null], 'email_email_resend' => ['activity_client_email', 'site', null],
        'email_email_delete' => ['activity_client_email', 'site', null], 'email_batch_delete' => ['activity_client_email', 'site', null],
    ];

    /**
     * Calls of another module that change the client `client_id` names or act as its site (act on the client, not only
     * view its shared profile): moving a service in, sending mail with its site's sender.
     */
    private const array CLIENT_CHANGES = ['order_move_client', 'email_send'];

    /** Parameters that name a record in any admin call. */
    private const array PARAMS = ['order_id' => 'order', 'invoice_id' => 'invoice', 'ticket_id' => 'ticket', 'support_ticket_id' => 'ticket', 'quote_id' => 'quote', 'client_id' => 'client'];

    /** Calls that make a record for `client_id` (with no `id`): on the chosen `site`, else on the client's own site. */
    private const array CREATES = ['order_create', 'order_create_many', 'support_ticket_create', 'invoice_prepare', 'invoice_funds_invoice', 'invoice_quote_save',
        'invoice_subscription_create'];

    /**
     * Calls that work on every site at once unless they name a client, invoice or order (then checked as such): for
     * staff whom no site is closed to. So are the invoice module's other transaction calls, and the four modules' batch calls
     * not in IDS (jobs over every record, or rows of no site's).
     */
    private const array EVERY_SITE = ['order_export_csv', 'invoice_export_csv', 'client_export_csv', 'invoice_report', 'invoice_report_csv',
        'order_bulk_price_preview', 'order_bulk_price_apply', 'order_move_services_preview', 'order_move_services', 'order_hold_list',
        'order_cancel_request_list', 'order_failed_action_get_list', 'client_balance_get_list', 'client_login_history_get_list',
        'client_affiliate_get_list', 'client_affiliate_payout_get_list', 'client_affiliate_get_pairs', 'support_mail_log_get_list',
        'support_mail_log_import', 'product_promo_redemption_get_list', 'servicehosting_account_get_list', 'invoice_get_failed_items',
        'email_get_queue', 'activity_log_get_list', 'activity_api_log_get_list', 'cart_get_list', 'cart_get', 'cart_batch_expire'];

    /**
     * Calls over a client's whole account (every site's records), refused to staff with a site closed to them even for
     * one client; so are the accounting sync and mass mail, which work on every site's records.
     */
    private const array WHOLE_ACCOUNT = ['invoice_statement_pdf'];

    /**
     * @throws InformationException when the call is for a site the staff member may not work on
     */
    public static function check(\Pimple\Container $di, string $mod, string $method, array $data): void
    {
        $operation = preg_match('/(^|_)(get|list|pdf|history|targets|offers|summary|page|score|network|service|addons|options|period_end|statuses|pairs)$/', $method) === 1 ? 'view' : 'act';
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
        // The transaction list and its counts keep to the staff member's sites in their own SQL; its rows are checked as their invoices.
        // The names of statuses and types are no records.
        $transactions = $mod === 'invoice' && str_starts_with($method, 'transaction_') && !isset(self::ROWS[$call]) && !in_array($method, ['transaction_get_list',
            'transaction_get_statuses', 'transaction_get_statuses_pairs', 'transaction_statuses', 'transaction_gateway_statuses', 'transaction_types'], true);
        if ((!$scoped && (in_array($call, self::EVERY_SITE, true) || $transactions))
            || ($idType === null && !isset(self::ROWS[$call]) && in_array($mod, ['order', 'invoice', 'client', 'support'], true) && str_starts_with($method, 'batch_'))
            || in_array($call, self::WHOLE_ACCOUNT, true) || $mod === 'massmailer' || ($mod === 'invoice' && str_starts_with($method, 'accounting_'))) {
            throw $refused;
        }
        $ids = $data['ids'] ?? [];
        $ids = is_array($ids) ? $ids : (preg_split('/[^0-9]+/', is_scalar($ids) ? (string) $ids : '', -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $ids = array_map(intval(...), array_filter([$data['id'] ?? null, ...$ids], static fn (mixed $id): bool => is_scalar($id) && (int) $id > 0));

        $named = [];
        foreach (self::PARAMS as $param => $type) {
            if (isset($data[$param]) && is_scalar($data[$param])) {
                // Another module's call names a client as a reference: its shared profile.
                $named[] = [$type, (int) $data[$param], $type === 'client' && $mod !== 'client' && !in_array($call, self::CLIENT_CHANGES, true) ? 'view' : $operation];
            }
        }
        foreach ($idType === null ? [] : $ids as $id) {
            $named[] = [$idType, $id, $operation];
        }
        if (isset(self::ROWS[$call])) {
            [$table, $column, $type] = self::ROWS[$call];
            $client = self::ROWS[$call][3] ?? null;
            // A row named another way (a subscription by its sid) is not checked here: refused.
            if ($ids === []) {
                throw $refused;
            }
            foreach ($ids as $id) {
                $row = $di['dbal']->fetchAssociative("SELECT `{$column}` AS parent" . ($client === null ? '' : ", `{$client}` AS client") . " FROM `{$table}` WHERE id = ?", [$id]);
                if ($row === false) {
                    // A row that does not exist: its own lookup says so.
                    continue;
                }
                $parent = $row['parent'];
                if ($parent === null && ($row['client'] ?? null) !== null) {
                    // On its client's own site, as the list counts it (not the shared profile's wider view).
                    $home = $di['dbal']->fetchOne('SELECT site FROM client WHERE id = ?', [(int) $row['client']]);
                    if ($home !== false && !in_array($home === '' ? null : $home, $sites, true)) {
                        throw $refused;
                    }

                    continue;
                }
                // A row of no record (a payment matched to no invoice) is the primary site's, as the lists count it.
                if (($type === null || $parent === null) && !in_array($parent === '' ? null : $parent, $sites, true)) {
                    throw $refused;
                }
                if ($type !== null && $parent !== null) {
                    $named[] = [$type, (int) $parent, $operation];
                }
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
