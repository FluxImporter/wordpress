<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use WP_Error;
use WP_Term;

/**
 * Finds, and with `create` makes, the terms a record names (spec S9; EmDash's `matchTerm` and `createPath`,
 * engine/resolve.ts). Each term is a path from the root: `match: "slug"` finds each level by its slug,
 * `"label"` by its name (exactly, then ignoring case; two such terms are `ambiguous_term`), under the level before.
 */
final class TermResolver
{
    /**
     * The term ids for `$paths`, or the first problem.
     *
     * @param  list<list<string>>   $paths
     * @param  array<string, mixed> $mapping The taxonomy mapping: `match`, `create`.
     * @return array{ids: list<int>}|array{code: string, message: string}
     */
    public function resolve(string $taxonomy, array $paths, array $mapping): array
    {
        $bySlug = 'label' !== ($mapping['match'] ?? 'slug');
        $create = true === ($mapping['create'] ?? false);
        $ids = [];
        foreach ($paths as $path) {
            $parent = 0;
            $walked = [];
            foreach ($path as $segment) {
                $walked[] = $segment;
                $found = $bySlug
                    ? $this->bySlug($taxonomy, $segment, $parent)
                    : $this->byLabel($taxonomy, $segment, $parent);
                if (is_array($found)) {
                    return $found;
                }
                if (null === $found) {
                    if (! $create) {
                        return self::problem('term_not_found', sprintf(
                            'No %s term "%s"',
                            $taxonomy,
                            implode(' / ', $walked),
                        ));
                    }
                    $args = ['parent' => $parent];
                    if ($bySlug) {
                        $args['slug'] = $segment;
                    }
                    $made = wp_insert_term($segment, $taxonomy, $args);
                    if ($made instanceof WP_Error) {
                        return self::problem('term_create_failed', sprintf(
                            'The %s term "%s" could not be created: %s',
                            $taxonomy,
                            implode(' / ', $walked),
                            $made->get_error_message(),
                        ));
                    }
                    $found = (int) $made['term_id'];
                }
                $parent = $found;
            }
            if (! in_array($parent, $ids, true)) {
                $ids[] = $parent;
            }
        }

        return ['ids' => $ids];
    }

    /**
     * @return int|null|array{code: string, message: string}
     */
    private function bySlug(string $taxonomy, string $segment, int $parent): int|array|null
    {
        $term = get_term_by('slug', sanitize_title($segment), $taxonomy);
        if (! $term instanceof WP_Term) {
            return null;
        }
        if ($term->parent !== $parent) {
            return self::problem('term_path_mismatch', sprintf(
                'The %s term "%s" exists under another parent',
                $taxonomy,
                $segment,
            ));
        }

        return $term->term_id;
    }

    /**
     * @return int|null|array{code: string, message: string}
     */
    private function byLabel(string $taxonomy, string $segment, int $parent): int|array|null
    {
        $terms = get_terms([
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'parent'     => $parent,
            'name'       => $segment,
        ]);
        if (! is_array($terms) || [] === $terms) {
            $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'parent' => $parent]);
        }
        $terms = is_array($terms) ? array_values($terms) : [];
        foreach ($terms as $term) {
            if (html_entity_decode($term->name, ENT_QUOTES) === $segment) {
                return $term->term_id;
            }
        }
        $folded = mb_strtolower($segment);
        $matches = array_values(array_filter(
            $terms,
            static fn (WP_Term $t): bool => mb_strtolower(html_entity_decode($t->name, ENT_QUOTES)) === $folded,
        ));
        if (count($matches) > 1) {
            return self::problem('ambiguous_term', sprintf(
                'More than one %s term is named "%s"',
                $taxonomy,
                $segment,
            ));
        }

        return 1 === count($matches) ? $matches[0]->term_id : null;
    }

    /**
     * @return array{code: string, message: string}
     */
    private static function problem(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
