<?php

namespace dokuwiki\plugin\autonshome;

/**
 * Discovers whether the current user has ACL read access to exactly one
 * non-excluded logical namespace via a top-down data/pages directory walk.
 */
class NamespaceDiscovery
{
    /** Default maximum logical namespace depth scanned below each root/language tree */
    public const DEFAULT_MAX_DEPTH = 16;

    /** Hard upper safety clamp for configured maximum recursion depth */
    public const MAX_DEPTH_LIMIT = 64;

    /**
     * Normalize a configured or caller-supplied max depth into [1, MAX_DEPTH_LIMIT].
     *
     * Non-positive or null values fall back to DEFAULT_MAX_DEPTH.
     *
     * @param int|null $maxDepth
     * @return int
     */
    public static function normalizeMaxDepth(?int $maxDepth): int
    {
        if ($maxDepth === null || $maxDepth <= 0) {
            return self::DEFAULT_MAX_DEPTH;
        }

        return min($maxDepth, self::MAX_DEPTH_LIMIT);
    }

    /**
     * Find the single non-excluded logical namespace readable by the current user.
     *
     * Walks the active translation subtree (when non-empty) and the default-language
     * tree (skipping top-level translation language containers), collapsing readable
     * subtrees into their highest readable ancestor and short-circuiting as soon as
     * two distinct logical namespaces are found.
     *
     * Depth is measured from logical namespace depth (translation language prefixes
     * such as 'ja' or 'en' do not count towards $maxDepth).
     *
     * @param string $dataDir path to DokuWiki's pages directory ($conf['datadir'])
     * @param string[] $excludedNamespaces excluded logical namespaces
     * @param string[] $languageRoots top-level translation language dirs to skip in base tree
     * @param string $activeLangPrefix active translation namespace prefix (e.g. 'zh'), or ''
     * @param callable|null $aclChecker optional callback(string $id): int defaulting to auth_quickaclcheck()
     * @param string $fallbackLangPrefix optional default-language namespace prefix (Method 2, e.g. 'en')
     * @param int|null $maxDepth maximum logical namespace depth (defaults to DEFAULT_MAX_DEPTH)
     * @return string|null sole accessible logical namespace, or null when 0 or 2+ exist
     */
    public static function findSingleAccessibleNamespace(
        string $dataDir,
        array $excludedNamespaces,
        array $languageRoots = [],
        string $activeLangPrefix = '',
        ?callable $aclChecker = null,
        string $fallbackLangPrefix = '',
        ?int $maxDepth = null
    ): ?string {
        $checker = $aclChecker ?? auth_quickaclcheck(...);
        $normalizedExcluded = ExclusionMatcher::normalizeExcludedNamespaces($excludedNamespaces);
        $effectiveMaxDepth = self::normalizeMaxDepth($maxDepth);
        $found = [];

        $activeLangPrefix = cleanID(trim($activeLangPrefix, ':'));
        if ($activeLangPrefix !== '') {
            $langDir = $dataDir . '/' . utf8_encodeFN(str_replace(':', '/', $activeLangPrefix));
            self::scanDirectory(
                $langDir,
                '',
                $activeLangPrefix,
                $normalizedExcluded,
                [],
                $checker,
                $found,
                0,
                $effectiveMaxDepth
            );
        }

        $fallbackLangPrefix = cleanID(trim($fallbackLangPrefix, ':'));
        if (count($found) < 2 && $fallbackLangPrefix !== '' && $fallbackLangPrefix !== $activeLangPrefix) {
            $fallbackDir = $dataDir . '/' . utf8_encodeFN(str_replace(':', '/', $fallbackLangPrefix));
            self::scanDirectory(
                $fallbackDir,
                '',
                $fallbackLangPrefix,
                $normalizedExcluded,
                [],
                $checker,
                $found,
                0,
                $effectiveMaxDepth
            );
        }

        if (count($found) < 2) {
            self::scanDirectory(
                $dataDir,
                '',
                '',
                $normalizedExcluded,
                $languageRoots,
                $checker,
                $found,
                0,
                $effectiveMaxDepth
            );
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Recursively inspect subdirectories top-down with ACL pruning and early exit at 2 matches.
     *
     * @param string $dir filesystem path of the directory being scanned
     * @param string $logicalPrefix logical namespace prefix (without language prefix)
     * @param string $aclPrefix concrete ACL namespace prefix (includes language prefix if any)
     * @param string[] $excludedNamespaces pre-normalized excluded logical namespaces
     * @param string[] $skipTopDirs top-level segments to skip when $logicalPrefix === ''
     * @param callable $aclChecker ACL permission evaluator
     * @param string[] $found accumulated distinct accessible logical namespaces
     * @param int $depth current logical depth (0 at root/language container)
     * @param int $maxDepth maximum logical depth to scan
     * @return void
     */
    private static function scanDirectory(
        string $dir,
        string $logicalPrefix,
        string $aclPrefix,
        array $excludedNamespaces,
        array $skipTopDirs,
        callable $aclChecker,
        array &$found,
        int $depth = 0,
        int $maxDepth = self::DEFAULT_MAX_DEPTH
    ): void {
        if ($depth >= $maxDepth || count($found) >= 2 || !is_dir($dir)) {
            return;
        }

        $dh = @opendir($dir);
        if ($dh === false) {
            return;
        }

        $entries = [];
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || $entry[0] === '_') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_link($path) && is_dir($path)) {
                $entries[] = $entry;
            }
        }
        closedir($dh);

        sort($entries, SORT_STRING);

        foreach ($entries as $entry) {
            if (count($found) >= 2) {
                return;
            }

            $segment = utf8_decodeFN($entry);
            $logicalNs = $logicalPrefix === '' ? $segment : $logicalPrefix . ':' . $segment;
            if ($logicalNs === '' || $logicalNs !== cleanID($logicalNs)) {
                continue;
            }

            if ($logicalPrefix === '' && in_array($segment, $skipTopDirs, true)) {
                continue;
            }

            if (ExclusionMatcher::isExcludedNormalized($logicalNs, $excludedNamespaces)) {
                continue;
            }

            $aclNs = $aclPrefix === '' ? $logicalNs : $aclPrefix . ':' . $logicalNs;
            $subDir = $dir . '/' . $entry;

            if ($aclChecker($aclNs . ':*') >= AUTH_READ) {
                if (
                    self::hasReadableNonExcludedPage(
                        $subDir,
                        $logicalNs,
                        $aclNs,
                        $excludedNamespaces,
                        $aclChecker,
                        $depth + 1,
                        $maxDepth
                    )
                ) {
                    self::recordNamespace($found, $logicalNs);
                    if (count($found) >= 2) {
                        return;
                    }
                }
                continue;
            }

            self::scanDirectory(
                $subDir,
                $logicalNs,
                $aclPrefix,
                $excludedNamespaces,
                [],
                $aclChecker,
                $found,
                $depth + 1,
                $maxDepth
            );
        }
    }

    /**
     * Check whether a readable namespace directory contains at least one readable, non-excluded page.
     *
     * Inspects direct .txt files first (exiting on the first readable page) before recursing into
     * non-excluded subdirectories up to $maxDepth.
     *
     * @param string $dir filesystem path
     * @param string $logicalNs logical namespace of $dir
     * @param string $aclNs concrete ACL namespace of $dir
     * @param string[] $excludedNamespaces pre-normalized excluded logical namespaces
     * @param callable $aclChecker ACL permission evaluator
     * @param int $depth current logical depth of $dir (1 for top-level namespace)
     * @param int $maxDepth maximum logical depth to inspect
     * @return bool
     */
    private static function hasReadableNonExcludedPage(
        string $dir,
        string $logicalNs,
        string $aclNs,
        array $excludedNamespaces,
        callable $aclChecker,
        int $depth = 1,
        int $maxDepth = self::DEFAULT_MAX_DEPTH
    ): bool {
        if ($depth > $maxDepth) {
            return false;
        }

        $dh = @opendir($dir);
        if ($dh === false) {
            return false;
        }

        $files = [];
        $dirs = [];
        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || $entry[0] === '_') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $dirs[] = $entry;
            } elseif (str_ends_with($entry, '.txt') && is_file($path)) {
                $files[] = $entry;
            }
        }
        closedir($dh);

        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $pageName = utf8_decodeFN(substr($file, 0, -4));
            if ($pageName === '') {
                continue;
            }
            $pageId = $aclNs . ':' . $pageName;
            if ($pageId !== cleanID($pageId)) {
                continue;
            }
            if ($aclChecker($pageId) >= AUTH_READ) {
                return true;
            }
        }

        if ($depth >= $maxDepth) {
            return false;
        }

        sort($dirs, SORT_STRING);
        foreach ($dirs as $sub) {
            $segment = utf8_decodeFN($sub);
            $childLogicalNs = $logicalNs . ':' . $segment;
            if ($segment === '' || $childLogicalNs !== cleanID($childLogicalNs)) {
                continue;
            }
            if (ExclusionMatcher::isExcludedNormalized($childLogicalNs, $excludedNamespaces)) {
                continue;
            }
            $childAclNs = $aclNs . ':' . $segment;
            if (
                self::hasReadableNonExcludedPage(
                    $dir . '/' . $sub,
                    $childLogicalNs,
                    $childAclNs,
                    $excludedNamespaces,
                    $aclChecker,
                    $depth + 1,
                    $maxDepth
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a logical namespace while collapsing ancestor/descendant duplicates across trees.
     *
     * @param string[] $found accumulated logical namespaces
     * @param string $logicalNs candidate logical namespace
     * @return void
     */
    private static function recordNamespace(array &$found, string $logicalNs): void
    {
        foreach ($found as $existing) {
            if ($existing === $logicalNs || str_starts_with($logicalNs, $existing . ':')) {
                return;
            }
        }

        $filtered = [];
        foreach ($found as $existing) {
            if (!str_starts_with($existing, $logicalNs . ':')) {
                $filtered[] = $existing;
            }
        }
        $filtered[] = $logicalNs;
        $found = $filtered;
    }
}
