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
    /** Maximum distinct raw rule strings retained in the in-memory parse cache */
    private const MAX_RULES_CACHE_ENTRIES = 32;

    /** @var array<string, array<int, array{subjects: string, namespaces: string[]}>> */
    private static array $parsedRulesCache = [];

    /**
     * Parse raw multi-line excluded_namespaces configuration into structured rules.
     *
     * Malformed lines (missing '=', empty subjects, or empty namespaces after
     * normalization) are silently skipped so a configuration typo cannot break the wiki.
     * Results are memoized per raw config string.
     *
     * @param string $raw raw configuration string
     * @return array<int, array{subjects: string, namespaces: string[]}>
     */
    public static function parseRules(string $raw): array
    {
        global $conf;

        $cacheKey = (string)($conf['sepchar'] ?? '_')
            . "\0" . (string)($conf['deaccent'] ?? 1)
            . "\0" . (string)($conf['useslash'] ?? 0)
            . "\0" . $raw;
        if (isset(self::$parsedRulesCache[$cacheKey])) {
            return self::$parsedRulesCache[$cacheKey];
        }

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

            $namespaces = self::normalizeExcludedNamespaces(preg_split('/[\s,]+/', $nsPart) ?: []);

            if ($namespaces === []) {
                continue;
            }

            $rules[] = [
                'subjects' => $subjects,
                'namespaces' => $namespaces,
            ];
        }

        if (count(self::$parsedRulesCache) >= self::MAX_RULES_CACHE_ENTRIES) {
            $oldestKey = array_key_first(self::$parsedRulesCache);
            if ($oldestKey !== null) {
                unset(self::$parsedRulesCache[$oldestKey]);
            }
        }
        self::$parsedRulesCache[$cacheKey] = $rules;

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
     * Normalize and deduplicate a list of excluded logical namespaces once before scanning.
     *
     * @param string[] $excludedNamespaces raw or partially normalized namespace IDs
     * @return string[]
     */
    public static function normalizeExcludedNamespaces(array $excludedNamespaces): array
    {
        $normalized = [];
        $seen = [];

        foreach ($excludedNamespaces as $excluded) {
            $clean = cleanID(trim((string)$excluded, ':'));
            if ($clean === '' || isset($seen[$clean])) {
                continue;
            }
            $seen[$clean] = true;
            $normalized[] = $clean;
        }

        return $normalized;
    }

    /**
     * Fast exclusion check assuming both inputs are already normalized with cleanID().
     *
     * @param string $normalizedLogicalNs cleaned logical namespace ID
     * @param string[] $normalizedExcluded pre-normalized excluded logical namespaces
     * @return bool
     */
    public static function isExcludedNormalized(string $normalizedLogicalNs, array $normalizedExcluded): bool
    {
        if ($normalizedLogicalNs === '') {
            return false;
        }

        foreach ($normalizedExcluded as $excluded) {
            if ($excluded === '') {
                continue;
            }
            if ($normalizedLogicalNs === $excluded || str_starts_with($normalizedLogicalNs, $excluded . ':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a logical namespace is excluded directly or via an ancestor exclusion.
     *
     * @param string $logicalNs logical namespace ID (without language prefix)
     * @param string[] $excludedNamespaces excluded logical namespaces
     * @return bool
     */
    public static function isExcluded(string $logicalNs, array $excludedNamespaces): bool
    {
        return self::isExcludedNormalized(
            cleanID(trim($logicalNs, ':')),
            self::normalizeExcludedNamespaces($excludedNamespaces)
        );
    }
}
