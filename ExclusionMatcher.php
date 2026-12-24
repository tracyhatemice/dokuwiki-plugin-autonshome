<?php

namespace dokuwiki\plugin\autonshome;

/**
 * Parses and evaluates per-group and per-user excluded namespace rules.
 *
 * Rule syntax (one per line, blank lines and '#' comments are ignored):
 *   <subjects> = <namespaces>
 *
 * Subjects use DokuWiki's native auth_isMember() syntax (@ALL, @group, username,
 * comma-separated). Namespaces are comma- and/or whitespace-separated logical
 * namespace IDs that apply across all translations and sub-namespaces.
 */
class ExclusionMatcher
{
    /**
     * Parse raw multi-line excluded_namespaces configuration into structured rules.
     *
     * Malformed lines (missing '=', empty subjects, or empty namespaces after
     * normalization) are silently skipped so a configuration typo cannot break the wiki.
     *
     * @param string $raw raw configuration string
     * @return array<int, array{subjects: string, namespaces: string[]}>
     */
    public static function parseRules(string $raw): array
    {
        $rules = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $line) {
            $line = trim((string)preg_replace('/#.*$/', '', $line));
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }

            [$subjects, $nsPart] = explode('=', $line, 2);
            $subjects = trim($subjects);
            $nsPart = trim($nsPart);

            if ($subjects === '' || $nsPart === '') {
                continue;
            }

            $namespaces = [];
            $seen = [];
            foreach (preg_split('/[\s,]+/', $nsPart) ?: [] as $token) {
                $normalized = cleanID(trim($token, ':'));
                if ($normalized === '' || isset($seen[$normalized])) {
                    continue;
                }
                $seen[$normalized] = true;
                $namespaces[] = $normalized;
            }

            if ($namespaces === []) {
                continue;
            }

            $rules[] = [
                'subjects' => $subjects,
                'namespaces' => $namespaces,
            ];
        }

        return $rules;
    }

    /**
     * Resolve the deduplicated list of excluded logical namespaces for a user and groups.
     *
     * All rules whose subject list matches the user are combined by union.
     *
     * @param string $raw raw configuration string
     * @param string $user username
     * @param string[] $groups groups the user belongs to
     * @param callable|null $memberChecker optional callback(string $subjects, string $user, array $groups): bool
     * @return string[]
     */
    public static function excludedForUser(
        string $raw,
        string $user,
        array $groups,
        ?callable $memberChecker = null
    ): array {
        $checker = $memberChecker ?? auth_isMember(...);
        $excluded = [];
        $seen = [];

        foreach (self::parseRules($raw) as $rule) {
            if (!$checker($rule['subjects'], $user, $groups)) {
                continue;
            }

            foreach ($rule['namespaces'] as $ns) {
                if (!isset($seen[$ns])) {
                    $seen[$ns] = true;
                    $excluded[] = $ns;
                }
            }
        }

        return $excluded;
    }

    /**
     * Check whether a logical namespace is excluded directly or via an ancestor exclusion.
     *
     * @param string $logicalNs logical namespace ID (without language prefix)
     * @param string[] $excludedNamespaces normalized excluded logical namespaces
     * @return bool
     */
    public static function isExcluded(string $logicalNs, array $excludedNamespaces): bool
    {
        $logicalNs = cleanID(trim($logicalNs, ':'));
        if ($logicalNs === '') {
            return false;
        }

        foreach ($excludedNamespaces as $excluded) {
            $excluded = cleanID(trim($excluded, ':'));
            if ($excluded === '') {
                continue;
            }
            if ($logicalNs === $excluded || str_starts_with($logicalNs, $excluded . ':')) {
                return true;
            }
        }

        return false;
    }
}
