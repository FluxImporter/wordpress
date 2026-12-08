<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * A provider that describes its config for the admin (EmDash `SourceProvider.form`, `sources/provider.ts:88-119`).
 * Optional: a `SourceProviderInterface` without it is listed by `GET sources/kinds` with `form: null`, and the admin
 * can't create or edit its sources. Pro's connectors implement it; the registry checks the form once when it loads
 * the provider (`ProviderForm::problem()`), and a malformed one is listed as `null` too.
 *
 * The form is EmDash's `ProviderForm`, as a PHP array:
 *
 * - `label`: the kind as the admin names it ("FTP");
 * - `notice` (optional): a warning shown above the fields (plain FTP's clear-text password);
 * - `fields`: a list of fields, each with `name` (a config key, or a secret's name for a secret field), `label` and
 *   `type`, one of `text`, `number` (a whole number, such as a port), `boolean`, `textarea`, `secret` and
 *   `secret-textarea`; and optionally `required`, `default`, `help` and `readOnly` (shown with "Forget", which clears
 *   it: a value a fetch stores, such as SFTP's host key).
 *
 * Every string is plain text: the admin never renders it as markup. Translate it with the provider's text domain.
 */
interface DescribesForm
{
    /**
     * @return array<string, mixed> `{label, notice?, fields: list<{name, label, type, required?, default?, help?,
     *                              readOnly?}>}`.
     */
    public function form(): array;
}
