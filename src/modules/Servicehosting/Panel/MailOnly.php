<?php

declare(strict_types=1);

/**
 * Datandes: a hosting product sold as email only ("Solo correo"). Its product config carries
 * `mail_only` (1) and `mailbox_quota_gb` (the size every mailbox gets, and the most a client may
 * set). Nothing changes on the panel: the order is still an Enhance organization, subscription and
 * website with the client's domain, and the plan's mailbox limit (Mailboxes::allowance()) still
 * holds. What changes is what the client area offers for the order (Panels::orderFeatures() keeps
 * FEATURES only, so the account page shows the Email tab and no control panel sign-in) and the
 * mailbox size (Api\Client::mailboxQuota(): the product's size by default, never more).
 *
 * The product's current config is read, not the order's copy (attachOrderConfig()), so a change to
 * the product reaches every account at once, as the backups permission does.
 */

namespace ClientFence\Mod\Servicehosting\Panel;

use ClientFence\InformationException;

final class MailOnly
{
    public const CONFIG_MAIL_ONLY = 'mail_only';
    public const CONFIG_QUOTA_GB = 'mailbox_quota_gb';

    /** The client features a mail-only order keeps (Panels::PANELS[...]['features'] and `login`): its mailboxes and the
     * "Mail DNS" tab (the records to add at the client's DNS provider and whether they are there). */
    public const FEATURES = ['email', 'dns'];

    /** Enhance\Mail speaks decimal MB (1 MB = 1 000 000 bytes), so 1 GB = 1 000 MB. */
    public const MB_PER_GB = 1000;

    public const MAX_QUOTA_GB = 1000;

    /**
     * What a product's config says: whether it is mail only and the mailbox size in MB (null: none set).
     *
     * @param array<string, mixed>|string|null $config the product's config (decoded or its JSON)
     *
     * @return array{mail_only: bool, quota_mb: ?int}
     */
    public static function fromConfig(array|string|null $config): array
    {
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config)) {
            $config = [];
        }
        $mailOnly = (string) ($config[self::CONFIG_MAIL_ONLY] ?? '0') === '1';
        $gb = trim((string) ($config[self::CONFIG_QUOTA_GB] ?? ''));
        $quota = $mailOnly && ctype_digit($gb) && (int) $gb >= 1 && (int) $gb <= self::MAX_QUOTA_GB ? (int) $gb * self::MB_PER_GB : null;

        return ['mail_only' => $mailOnly, 'quota_mb' => $quota];
    }

    /**
     * The mail-only settings of the product of a hosting order (not mail only when the order or its product is gone).
     *
     * @return array{mail_only: bool, quota_mb: ?int}
     */
    public static function forOrder(\Pimple\Container $di, int $orderId): array
    {
        return \ClientFence\RequestCache::remember($di, 'servicehosting.mail_only.order.' . $orderId, static fn (): array => self::fromConfig(self::config($di, 'o.id = ?', $orderId)));
    }

    /**
     * The mail-only settings of the product of the hosting order a hosting service belongs to.
     *
     * @return array{mail_only: bool, quota_mb: ?int}
     */
    public static function forService(\Pimple\Container $di, int $serviceId): array
    {
        return self::fromConfig(self::config($di, "o.service_type = 'hosting' AND o.service_id = ?", $serviceId));
    }

    /**
     * The client features of a hosting order after its product's say: a mail-only product keeps FEATURES only.
     *
     * @param list<string> $features
     *
     * @return list<string>
     */
    public static function features(\Pimple\Container $di, int $orderId, array $features): array
    {
        return self::forOrder($di, $orderId)['mail_only'] ? array_values(array_intersect($features, self::FEATURES)) : $features;
    }

    /**
     * The size a client mailbox of an order gets: on a mail-only product with a size, that size when
     * none (or no limit) is asked, and never more than it; elsewhere what was asked.
     *
     * @param ?int $requestedMb null: no limit
     */
    public static function quota(\Pimple\Container $di, int $orderId, ?int $requestedMb): ?int
    {
        $max = self::forOrder($di, $orderId)['quota_mb'];
        if ($max === null) {
            return $requestedMb;
        }
        if ($requestedMb !== null && $requestedMb > $max) {
            throw new InformationException('Mailboxes on your plan are up to :size GB each.', [':size' => self::gb($max)]);
        }

        return $requestedMb ?? $max;
    }

    /** A size in MB as whole GB when it is one (10 000 MB: 10), else with a decimal (1 500 MB: 1,5). */
    public static function gb(int $mb): string
    {
        return $mb % self::MB_PER_GB === 0 ? (string) intdiv($mb, self::MB_PER_GB) : rtrim(rtrim(number_format($mb / self::MB_PER_GB, 1, ',', ''), '0'), ',');
    }

    private static function config(\Pimple\Container $di, string $where, int $id): ?string
    {
        $config = $di['em']->getConnection()->fetchOne("SELECT p.config FROM client_order o INNER JOIN product p ON p.id = o.product_id WHERE {$where}", [$id]);

        return is_string($config) ? $config : null;
    }
}
