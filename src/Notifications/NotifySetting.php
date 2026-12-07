<?php

declare(strict_types=1);

namespace FluxImporter\Notifications;

/**
 * The schedule setting `notify` (spec "Platform notes", item 1; EmDash `scheduleNotify`): `{ recipients: string[],
 * summary: "always" | "problems" | "off" }`, with 0 to 10 addresses that `is_email()` accepts, none listed twice in
 * any case. Mail goes only to the addresses an administrator entered here (wordpress.org's rule for the free plugin).
 */
final class NotifySetting
{
    public const SUMMARIES = ['always', 'problems', 'off'];

    /**
     * Why `$value` is no `notify` setting, in EmDash's words where it has them; null when it is one.
     */
    public static function problem(mixed $value): ?string
    {
        if (
            ! is_array($value) || ! array_key_exists('recipients', $value) || ! array_key_exists('summary', $value)
            || [] !== array_diff(array_keys($value), ['recipients', 'summary'])
        ) {
            return 'notify is { recipients, summary }';
        }
        $recipients = $value['recipients'];
        if (! is_array($recipients) || ! array_is_list($recipients)) {
            return 'notify.recipients is a list of email addresses';
        }
        if (count($recipients) > Notifier::MAX_RECIPIENTS) {
            return sprintf('List at most %d recipients', Notifier::MAX_RECIPIENTS);
        }
        $seen = [];
        foreach ($recipients as $recipient) {
            $address = is_string($recipient) ? trim($recipient) : null;
            if (null === $address || ! is_email($address)) {
                return sprintf(
                    '%s is not an email address',
                    (string) wp_json_encode(is_string($recipient) ? mb_substr($recipient, 0, 100) : $recipient),
                );
            }
            $key = strtolower($address);
            if (isset($seen[$key])) {
                return sprintf('%s is listed twice', $address);
            }
            $seen[$key] = true;
        }
        if (! in_array($value['summary'], self::SUMMARIES, true)) {
            return 'notify.summary is "always", "problems" or "off"';
        }

        return null;
    }

    /**
     * `$value` as a setting, its addresses trimmed; null when it is none.
     *
     * @return array{recipients: list<string>, summary: string}|null
     */
    public static function of(mixed $value): ?array
    {
        if (null !== self::problem($value) || ! is_array($value)) {
            return null;
        }

        return [
            'recipients' => array_values(
                array_map(static fn (mixed $r): string => trim((string) $r), $value['recipients']),
            ),
            'summary' => (string) $value['summary'],
        ];
    }
}
