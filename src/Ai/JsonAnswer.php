<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;

/**
 * Turns a model's answer into the JSON object it was asked for, tolerating a code
 * fence or a sentence of prose around it.
 */
final class JsonAnswer
{
    /**
     * @return array<string, mixed>
     * @throws AiBadResponseException When the text is not, and does not contain, a JSON object.
     */
    public static function parse(string $text): array
    {
        $candidate = trim($text);
        if (1 === preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $candidate, $matches)) {
            $candidate = $matches[1];
        }
        $decoded = self::decodeObject($candidate);
        if (null === $decoded) {
            $start = strpos($candidate, '{');
            $end   = strrpos($candidate, '}');
            if (false !== $start && false !== $end && $end > $start) {
                $decoded = self::decodeObject(substr($candidate, $start, $end - $start + 1));
            }
        }
        if (null === $decoded) {
            throw new AiBadResponseException('The AI provider did not return a JSON object.');
        }
        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeObject(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
