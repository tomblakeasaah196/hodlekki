<?php

namespace HOD\Mail\Sync;

use HOD\Mail\Clock;
use HOD\Mail\MailSettings;

/**
 * Mailboxes whose password the server refused, and when each may be tried again (docs/MAIL.md §7).
 *
 * A mail server that is restarting refuses good passwords for a minute or two: on 11 Dec 2026 three mailboxes were
 * refused within a minute of an outage and stayed off for eleven days, two of them with a password that still worked.
 * So one refusal is not believed: the mailbox is tried again after 5 minutes, and only a second refusal marks it
 * needs_reset and tells the mail admins. It is then tried twice more (1 h, 6 h), and starts by itself if one works.
 * After that it waits for Reset password: a wrong password tried for ever would get this server blocked.
 *
 * Kept in mail_settings 'sync.refused': {"<account id>": {"tries": 2, "at": "<sql>", "next": "<sql>" | null}}.
 */
final class Refusals
{
    /** Minutes to wait after the 1st, 2nd and 3rd refusal; after the 4th, nothing more. */
    public const WAITS = [5, 60, 360];

    private const KEY = 'sync.refused';

    /**
     * May this mailbox be tried now? One marked needs_reset with nothing kept here (from before this existed) gets
     * one try.
     */
    public static function mayTry(array $account): bool
    {
        $kept = self::all()[(string) $account['id']] ?? null;
        if ($kept === null) {
            return true;
        }

        return ($kept['next'] ?? null) !== null && $kept['next'] <= Clock::sql();
    }

    /** One more refusal; returns how many there have been in a row. */
    public static function record(array $account): int
    {
        $all = self::all();
        $id = (string) $account['id'];
        $last = count(self::WAITS) + 1;
        $tries = isset($all[$id]) ? min($last, (int) $all[$id]['tries'] + 1) : ($account['status'] === 'needs_reset' ? $last : 1);
        $wait = self::WAITS[$tries - 1] ?? null;
        $all[$id] = ['tries' => $tries, 'at' => Clock::sql(), 'next' => $wait !== null ? Clock::sql($wait * 60) : null];
        MailSettings::set(self::KEY, $all);

        return $tries;
    }

    /** It signed in, or has a new password: start afresh. */
    public static function clear(int $accountId): void
    {
        $all = self::all();
        if (!isset($all[(string) $accountId])) {
            return;
        }
        unset($all[(string) $accountId]);
        $all === [] ? MailSettings::forget(self::KEY) : MailSettings::set(self::KEY, $all);
    }

    private static function all(): array
    {
        return (array) MailSettings::get(self::KEY, []);
    }
}
