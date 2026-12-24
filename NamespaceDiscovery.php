<?php

namespace dokuwiki\plugin\autonshome;

/**
 * Discovers whether the current user has ACL read access to exactly one
 * non-excluded logical namespace via a top-down data/pages directory walk.
 */
class NamespaceDiscovery
{
    /**
     * Find the single non-excluded logical namespace readable by the current user.
     *
     * Walks the active translation subtree (when non-empty) and the default-language
     * tree (skipping top-level translation language containers), collapsing readable
     * subtrees into their highest readable ancestor and short-circuiting as soon as
     * two distinct logical namespaces are found.
     *
     * @param string $dataDir path to DokuWiki's pages directory ($conf['datadir'])
     * @param string[] $excludedNamespaces normalized excluded logical namespaces
     * @param string[] $languageRoots top-level translation language dirs to skip in base tree
     * @param string $activeLangPrefix active translation namespace prefix (e.g. 'zh'), or ''
     * @param callable|null $aclChecker optional callback(string $id): int defaulting to auth_quickaclcheck()
     * @param string $fallbackLangPrefix optional default-language namespace prefix (Method 2, e.g. 'en')
     * @return string|null sole accessible logical namespace, or null when 0 or 2+ exist
     */
    public static function findSingleAccessibleNamespace(
        string $dataDir,
        array $excludedNamespaces,
        array $languageRoots = [],
        string $activeLangPrefix = '',
        ?callable $aclChecker = null,
        string $fallbackLangPrefix = ''
    ): ?string {
        $checker = $aclChecker ?? auth_quickaclcheck(...);
        $found = [];

        $activeLangPrefix = cleanID(trim($activeLangPrefix, ':'));
        if ($activeLangPrefix !== '') {
            $langDir = $dataDir . '/' . utf8_encodeFN(str_replace(':', '/', $activeLangPrefix));
            self::scanDirectory(
                $langDir,
                '',
                $activeLangPrefix,
                $excludedNamespaces,
                [],
                $checker,
                $found
            );
        }

        $fallbackLangPrefix = cleanID(trim($fallbackLangPrefix, ':'));
        if (count($found) < 2 && $fallbackLangPrefix !== '' && $fallbackLangPrefix !== $activeLangPrefix) {
            $fallbackDir = $dataDir . '/' . utf8_encodeFN(str_replace(':', '/', $fallbackLangPrefix));
            self::scanDirectory(
                $fallbackDir,
                '',
                $fallbackLangPrefix,
                $excludedNamespaces,
                [],
                $checker,
                $found
            );
        }

        if (count($found) < 2) {
            self::scanDirectory(
                $dataDir,
                '',
                '',
                $excludedNamespaces,
                $languageRoots,
                $checker,
                $found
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
     * @param string[] $excludedNamespaces normalized excluded logical namespaces
     * @param string[] $skipTopDirs top-level segments to skip when $logicalPrefix === ''
     * @param callable $aclChecker ACL permission evaluator
     * @param string[] $found accumulated distinct accessible logical namespaces
     * @return void
     */
    private static function scanDirectory(
        string $dir,
        string $logicalPrefix,
        string $aclPrefix,
        array $excludedNamespaces,
        array $skipTopDirs,
        callable $aclChecker,
        array &$found
    ): void {
        if (count($found) >= 2 || !is_dir($dir)) {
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
            if (is_dir($dir . '/' . $entry)) {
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

            if (ExclusionMatcher::isExcluded($logicalNs, $excludedNamespaces)) {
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
                        $aclChecker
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
                $found
            );
        }
    }

    /**
     * Check whether a readable namespace directory contains at least one readable, non-excluded page.
     *
     * Inspects direct .txt files first (exiting on the first readable page) before recursing into
     * non-excluded subdirectories.
     *
     * @param string $dir filesystem path
     * @param string $logicalNs logical namespace of $dir
     * @param string $aclNs concrete ACL namespace of $dir
     * @param string[] $excludedNamespaces normalized excluded logical namespaces
     * @param callable $aclChecker ACL permission evaluator
     * @return bool
     */
    private static function hasReadableNonExcludedPage(
        string $dir,
        string $logicalNs,
        string $aclNs,
        array $excludedNamespaces,
        callable $aclChecker
    ): bool {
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

        sort($dirs, SORT_STRING);
        foreach ($dirs as $sub) {
            $segment = utf8_decodeFN($sub);
            $childLogicalNs = $logicalNs . ':' . $segment;
            if ($segment === '' || $childLogicalNs !== cleanID($childLogicalNs)) {
                continue;
            }
            if (ExclusionMatcher::isExcluded($childLogicalNs, $excludedNamespaces)) {
                continue;
            }
            $childAclNs = $aclNs . ':' . $segment;
            if (
                self::hasReadableNonExcludedPage(
                    $dir . '/' . $sub,
                    $childLogicalNs,
                    $childAclNs,
                    $excludedNamespaces,
                    $aclChecker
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
