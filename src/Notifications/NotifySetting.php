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
     * Why `$value` is no `notify` setting, in EmDash's words where it has them, translated (they show under the
     * dialog's field); null when it is one.
     */
    public static function problem(mixed $value): ?string
    {
        if (
            ! is_array($value) || ! array_key_exists('recipients', $value) || ! array_key_exists('summary', $value)
            || [] !== array_diff(array_keys($value), ['recipients', 'summary'])
        ) {
            return __('notify is { recipients, summary }', 'flux-importer');
        }
        $recipients = $value['recipients'];
        if (! is_array($recipients) || ! array_is_list($recipients)) {
            return __('notify.recipients is a list of email addresses', 'flux-importer');
        }
        if (count($recipients) > Notifier::MAX_RECIPIENTS) {
            /* translators: %d: the most addresses a schedule emails. */
            return sprintf(__('List at most %d recipients', 'flux-importer'), Notifier::MAX_RECIPIENTS);
        }
        $seen = [];
        foreach ($recipients as $recipient) {
            $address = is_string($recipient) ? trim($recipient) : null;
            if (null === $address || ! is_email($address)) {
                return sprintf(
                    /* translators: %s: what was given as an email address, in JSON. */
                    __('%s is not an email address', 'flux-importer'),
                    (string) wp_json_encode(is_string($recipient) ? mb_substr($recipient, 0, 100) : $recipient),
                );
            }
            $key = strtolower($address);
            if (isset($seen[$key])) {
                /* translators: %s: an email address. */
                return sprintf(__('%s is listed twice', 'flux-importer'), $address);
            }
            $seen[$key] = true;
        }
        if (! in_array($value['summary'], self::SUMMARIES, true)) {
            return __('notify.summary is "always", "problems" or "off"', 'flux-importer');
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
