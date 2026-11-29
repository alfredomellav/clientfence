<?php

declare(strict_types=1);

namespace ClientFence\Mod\Email;

use ClientFence\Site;

/**
 * ClientFence: how a client's email looks and leaves on the site it is built for (ClientFence\Site). The site's
 * sender and company values come from its identity (Site::presentation(): `from_email`, `from_name`, `company`; the
 * company values reach the templates through System\Service::getCompany(), and the site's `signature` comes before
 * the Email settings' one). The site module may also offer, as optional capabilities (Site::capability()), on its Service:
 * - mailTemplate(Site $site, string $code, string $locale): ?array, the site's own version of the template with
 *   action code `$code` in language `$locale`: `subject` and `content`, Twig rendered as the template's own text (the
 *   same sandbox, variables and layout); one that fails to render sends the core's text, logged;
 * - mailTransport(Site $site): ?string, a mailer DSN (as the Email settings' Custom transport, with its rules) that
 *   the site's emails leave through, asked when each email is sent.
 * Null, a missing method or an empty value keeps the core's own. Only a non-primary site is asked: the primary site,
 * staff emails (built on the primary site), an email queued before sites or on a site its module no longer serves (the
 * module is switched off, cannot run or does not know the site) use the Email settings. A module that throws or
 * answers with values of the wrong shape fails the email (a queued one is tried again), never sends it as another site's.
 */
final class SiteMail
{
    /**
     * The sender of the site the email is built on (Site::current()), [] on the primary site: its `from_email`, else
     * its company email, and its `from_name`, else its company name, before the Email settings' sender.
     *
     * @return array{from_email?: string, from_name?: string}
     */
    public static function presentation(\Pimple\Container $di): array
    {
        $own = Site::presentation($di);
        $sender = array_filter([
            'from_email' => $own['from_email'] ?? $own['company']['email'] ?? null,
            'from_name' => $own['from_name'] ?? $own['company']['name'] ?? null,
        ], static fn (?string $value): bool => $value !== null && $value !== '');
        if (isset($sender['from_email']) && filter_var($sender['from_email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new \UnexpectedValueException(sprintf('The site %s answered sitePresentation with a sender that is not an address', Site::current($di)->key));
        }

        return $sender;
    }

    /**
     * The site's own subject and content of template `$code` in `$locale`, or null for the core's text.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function template(\Pimple\Container $di, string $code, string $locale): ?array
    {
        $site = Site::current($di);
        if ($site->key === null) {
            return null;
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $answer = Site::capability($di, $site->key, 'mailTemplate')?->mailTemplate($site, $code, $locale);
        if ($answer === null) {
            return null;
        }
        if (!is_array($answer) || !is_string($answer['subject'] ?? null) || !is_string($answer['content'] ?? null)) {
            throw new \UnexpectedValueException(sprintf('The site %s answered mailTemplate for %s with values that are not valid', $site->key, $code));
        }

        return [$answer['subject'], $answer['content']];
    }

    /**
     * The Email settings `$settings` with the transport of the site of queued email `$queueId` (null: an email sent at
     * once, not queued: the site it is built on): `mailer` and `custom_dsn` are the site's when its module gives one.
     */
    public static function transport(\Pimple\Container $di, ?int $queueId, array $settings): array
    {
        if ($queueId === null) {
            $key = Site::current($di)->key;
        } else {
            // Without a site module no queued email has a site: nothing is read.
            $key = Site::active($di) ? $di['dbal']->fetchOne('SELECT site FROM email_queue WHERE id = ?', [$queueId]) : null;
        }
        // byKey() gives the primary site for a key whose module is switched off, cannot run or no longer knows it.
        $site = Site::byKey($di, is_string($key) ? $key : null);
        if ($site->key === null) {
            return $settings;
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $dsn = Site::capability($di, $site->key, 'mailTransport')?->mailTransport($site);
        if ($dsn === null || $dsn === '') {
            return $settings;
        }
        if (!is_string($dsn)) {
            throw new \UnexpectedValueException(sprintf('The site %s answered mailTransport with a value that is not a mailer DSN', $site->key));
        }

        return ['mailer' => 'custom', 'custom_dsn' => $dsn] + $settings;
    }
}
