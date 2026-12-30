<?php

use dokuwiki\Cache\Cache;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\plugin\autonshome\ExclusionMatcher;
use dokuwiki\plugin\autonshome\NamespaceDiscovery;

/**
 * DokuWiki Plugin autonshome (Action Component)
 *
 * Redirects logged-in non-admin users from the wiki root start page (or its
 * translated equivalent) to their sole ACL-accessible namespace start page
 * after subtracting configured per-group/per-user excluded namespaces.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  tracyhatemice <tracyhatemice@users.noreply.github.com>
 */
class action_plugin_autonshome extends ActionPlugin
{
    /** Cache TTL in seconds for per-user namespace discovery results */
    private const DISCOVERY_CACHE_TTL = 60;

    /** Cache file extension registered with DokuWiki's Cache class */
    private const DISCOVERY_CACHE_EXT = '.autonshome';

    /** @var object|false|null cached translation helper (false = not loaded yet) */
    protected $translationHelper = false;

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleActPreprocess', null, 200);
        $controller->register_hook('ACTION_HEADERS_SEND', 'BEFORE', $this, 'handleHeadersSend');
    }

    /**
     * Inject a translation helper instance (mainly for testing).
     *
     * @param object|null $helper
     * @return void
     */
    public function setTranslationHelper(?object $helper): void
    {
        $this->translationHelper = $helper;
    }

    /**
     * Redirect eligible users landing on the root start page to their sole accessible namespace.
     *
     * Runs BEFORE ActionRouter::checkAction() so even users denied root '*' are redirected
     * cleanly instead of hitting Permission Denied, and sets HTTP 302 to override any 404
     * status emitted when root start does not exist with $conf['send404'] enabled.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_ACT_PREPROCESS
     * @param Event $event Event object whose data is the current action name
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleActPreprocess(Event $event, $param): void
    {
        if (act_clean($event->data) !== 'show') {
            return;
        }

        $targetPage = $this->resolveRedirectTarget();
        if ($targetPage === null) {
            return;
        }

        $this->sendVaryHeader(['Cookie', 'Authorization']);
        $this->sendHeader('Cache-Control: private, no-store');
        $this->sendHeader('Pragma: no-cache');
        $this->sendStatus(302);
        $event->preventDefault();
        $event->stopPropagation();
        $this->redirect(wl($targetPage, '', true, '&'));
    }

    /**
     * Merge Vary: Cookie, Authorization on non-redirected root start-page responses
     * when ACLs are enabled so shared caches never serve an anonymous 200 to an authenticated user.
     *
     * @see https://www.dokuwiki.org/devel:events:ACTION_HEADERS_SEND
     * @param Event $event Event object, data is the outgoing header list
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleHeadersSend(Event $event, $param): void
    {
        global $conf, $ID;

        if (empty($conf['useacl']) || !is_array($event->data)) {
            return;
        }

        $start = cleanID((string)($conf['start'] ?? 'start')) ?: 'start';
        $currentId = cleanID((string)$ID);
        if ($currentId !== $start && noNS($currentId) !== $start) {
            return;
        }

        $helper = $this->getConf('use_translation') ? $this->getTranslationHelper() : null;
        $rootTranslation = $this->isRootTranslation($helper, $start);

        if ($this->matchRootStartLang($currentId, $start, $helper, $rootTranslation) === null) {
            return;
        }

        $event->data = $this->mergeVaryInHeaderList(
            $event->data,
            ['Cookie', 'Authorization'],
            $this->getSentHeaders()
        );
    }

    /**
     * Resolve the redirect target page ID for the current request, or null if no redirect applies.
     *
     * @return string|null
     */
    public function resolveRedirectTarget(): ?string
    {
        global $conf, $ID, $INPUT, $USERINFO, $REV;

        if (empty($conf['useacl']) || !empty($REV)) {
            return null;
        }

        $user = $INPUT->server->str('REMOTE_USER');
        if ($user === '' || auth_isadmin()) {
            return null;
        }

        $start = cleanID((string)($conf['start'] ?? 'start')) ?: 'start';
        $currentId = cleanID((string)$ID);

        $helper = $this->getConf('use_translation') ? $this->getTranslationHelper() : null;
        $rootTranslation = $this->isRootTranslation($helper, $start);

        $currentLang = $this->matchRootStartLang($currentId, $start, $helper, $rootTranslation);
        if ($currentLang === null) {
            return null;
        }

        $dataDir = (string)($conf['datadir'] ?? '');
        $languageRoots = $rootTranslation ? $this->collectLanguageRoots($helper, $dataDir, $start) : [];
        $activeLangPrefix = ($rootTranslation && $currentLang !== '')
            ? $this->resolveLanguagePrefix($helper, $currentLang, $start)
            : '';
        $defaultLang = $rootTranslation ? $this->resolveMethod2DefaultLang($helper, $start) : '';
        $fallbackLangPrefix = $defaultLang !== ''
            ? $this->resolveLanguagePrefix($helper, $defaultLang, $start)
            : '';

        $groups = is_array($USERINFO) ? array_values((array)($USERINFO['grps'] ?? [])) : [];
        $excluded = ExclusionMatcher::excludedForUser(
            (string)$this->getConf('excluded_namespaces'),
            $user,
            $groups
        );
        $maxDepth = NamespaceDiscovery::normalizeMaxDepth((int)$this->getConf('max_depth'));

        $targetNs = $this->findCachedSingleNamespace(
            $dataDir,
            $user,
            $groups,
            $excluded,
            $languageRoots,
            $activeLangPrefix,
            $fallbackLangPrefix,
            $maxDepth
        );
        if ($targetNs === null) {
            return null;
        }

        $targetPage = $this->resolveTargetStartPage(
            $targetNs,
            $start,
            $currentLang,
            $defaultLang,
            $helper,
            $rootTranslation
        );
        if ($targetPage === null || $targetPage === $currentId) {
            return null;
        }

        return $targetPage;
    }

    /**
     * Check whether the Translation helper operates at the wiki root (tns === '').
     *
     * @param object|null $helper
     * @param string $start normalized start page name
     * @return bool
     */
    protected function isRootTranslation(?object $helper, string $start): bool
    {
        if ($helper === null || !method_exists($helper, 'buildTransID')) {
            return false;
        }

        [$defaultProbe] = $helper->buildTransID('', $start);
        return cleanID((string)$defaultProbe) === $start;
    }

    /**
     * Match whether $currentId is the wiki's root start page (or a root-level translation of it).
     *
     * @param string $currentId cleaned current page ID
     * @param string $start normalized start page name
     * @param object|null $helper
     * @param bool $rootTranslation
     * @return string|null language code ('' for default language), or null if not a root start page
     */
    protected function matchRootStartLang(
        string $currentId,
        string $start,
        ?object $helper,
        bool $rootTranslation
    ): ?string {
        if ($currentId === $start) {
            return '';
        }

        if (
            !$rootTranslation ||
            $helper === null ||
            !method_exists($helper, 'getTransParts') ||
            !method_exists($helper, 'buildTransID')
        ) {
            return null;
        }

        [$lang, $idPart] = $helper->getTransParts($currentId);
        $lang = (string)$lang;
        if ($lang === '' || cleanID((string)$idPart) !== $start) {
            return null;
        }

        [$expectedId] = $helper->buildTransID($lang, $start);
        return cleanID((string)$expectedId) === $currentId ? $lang : null;
    }

    /**
     * Collect top-level Translation language container directory names to skip when scanning root.
     *
     * @param object|null $helper
     * @param string $dataDir
     * @param string $start
     * @return string[]
     */
    protected function collectLanguageRoots(?object $helper, string $dataDir, string $start): array
    {
        if ($helper === null) {
            return [];
        }

        $roots = [];
        $seen = [];

        if (isset($helper->translations) && is_array($helper->translations) && method_exists($helper, 'buildTransID')) {
            foreach ($helper->translations as $lc) {
                $prefix = $this->resolveLanguagePrefix($helper, (string)$lc, $start);
                if ($prefix !== '' && !str_contains($prefix, ':') && !isset($seen[$prefix])) {
                    $seen[$prefix] = true;
                    $roots[] = $prefix;
                }
            }

            $defaultLang = $this->resolveMethod2DefaultLang($helper, $start);
            if ($defaultLang !== '') {
                $prefix = $this->resolveLanguagePrefix($helper, $defaultLang, $start);
                if ($prefix !== '' && !str_contains($prefix, ':') && !isset($seen[$prefix])) {
                    $seen[$prefix] = true;
                    $roots[] = $prefix;
                }
            }

            return $roots;
        }

        if (method_exists($helper, 'getLangPart') && $dataDir !== '' && is_dir($dataDir)) {
            $dh = @opendir($dataDir);
            if ($dh !== false) {
                while (($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..' || $entry[0] === '.' || $entry[0] === '_') {
                        continue;
                    }
                    $path = $dataDir . '/' . $entry;
                    if (is_link($path) || !is_dir($path)) {
                        continue;
                    }
                    $segment = utf8_decodeFN($entry);
                    if (
                        $segment !== '' &&
                        !isset($seen[$segment]) &&
                        (string)$helper->getLangPart($segment . ':' . $start) === $segment
                    ) {
                        $seen[$segment] = true;
                        $roots[] = $segment;
                    }
                }
                closedir($dh);
            }
        }

        return $roots;
    }

    /**
     * Resolve the namespace prefix used by the Translation plugin for a given language code.
     *
     * @param object $helper
     * @param string $lang
     * @param string $start
     * @return string
     */
    protected function resolveLanguagePrefix(object $helper, string $lang, string $start): string
    {
        if ($lang === '' || !method_exists($helper, 'buildTransID')) {
            return '';
        }

        [$probe] = $helper->buildTransID($lang, $start);
        return getNS(cleanID((string)$probe));
    }

    /**
     * Detect the default language code when Translation uses Method 2 (all languages,
     * including the default language, stored in their own language sub-namespaces).
     *
     * Returns '' for Method 1 (default language lives unprefixed at root).
     *
     * @param object|null $helper
     * @param string $start
     * @return string
     */
    protected function resolveMethod2DefaultLang(?object $helper, string $start): string
    {
        global $conf;

        if ($helper === null || !method_exists($helper, 'buildTransID')) {
            return '';
        }

        $defaultLang = isset($helper->defaultlang) && is_string($helper->defaultlang) && $helper->defaultlang !== ''
            ? $helper->defaultlang
            : (string)($conf['lang'] ?? '');

        if ($defaultLang === '') {
            return '';
        }

        return $this->resolveLanguagePrefix($helper, $defaultLang, $start) !== '' ? $defaultLang : '';
    }

    /**
     * Resolve the readable target start page ID, strictly obeying the current page's translation
     * language and falling back to the default language if the translated start page is missing.
     *
     * @param string $targetNs single accessible logical namespace
     * @param string $start normalized start page name
     * @param string $currentLang current page language ('' for default)
     * @param string $defaultLang Method 2 default language code ('' for Method 1)
     * @param object|null $helper
     * @param bool $rootTranslation
     * @return string|null
     */
    protected function resolveTargetStartPage(
        string $targetNs,
        string $start,
        string $currentLang,
        string $defaultLang,
        ?object $helper,
        bool $rootTranslation
    ): ?string {
        $baseStart = cleanID($targetNs . ':' . $start);
        if ($baseStart === '') {
            return null;
        }

        if (!$rootTranslation || $helper === null || !method_exists($helper, 'buildTransID')) {
            return auth_quickaclcheck($baseStart) >= AUTH_READ ? $baseStart : null;
        }

        $candidates = [];
        $append = static function (string $id) use (&$candidates): void {
            $id = cleanID($id);
            if ($id !== '' && !in_array($id, $candidates, true)) {
                $candidates[] = $id;
            }
        };

        if ($currentLang !== '') {
            [$translatedRaw] = $helper->buildTransID($currentLang, $baseStart);
            $append((string)$translatedRaw);
            if ($defaultLang !== '' && $defaultLang !== $currentLang) {
                [$defaultLangRaw] = $helper->buildTransID($defaultLang, $baseStart);
                $append((string)$defaultLangRaw);
            }
            [$rootRaw] = $helper->buildTransID('', $baseStart);
            $append((string)$rootRaw ?: $baseStart);
        } elseif ($defaultLang !== '') {
            $append($baseStart);
            [$defaultLangRaw] = $helper->buildTransID($defaultLang, $baseStart);
            $append((string)$defaultLangRaw);
        } else {
            return auth_quickaclcheck($baseStart) >= AUTH_READ ? $baseStart : null;
        }

        foreach ($candidates as $candidate) {
            if (page_exists($candidate) && auth_quickaclcheck($candidate) >= AUTH_READ) {
                return $candidate;
            }
        }

        foreach ($candidates as $candidate) {
            if (auth_quickaclcheck($candidate) >= AUTH_READ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Retrieve or compute the user's sole accessible logical namespace using DokuWiki's native Cache.
     *
     * Caches both single-namespace hits and null (0 or 2+ namespaces) results per user, groups,
     * exclusions, language context, max_depth, and ACL rules, invalidated by changelog/datadir/ACL
     * mtimes, TTL, and ?purge=true.
     *
     * @param string $dataDir
     * @param string $user
     * @param string[] $groups
     * @param string[] $excluded
     * @param string[] $languageRoots
     * @param string $activeLangPrefix
     * @param string $fallbackLangPrefix
     * @param int $maxDepth
     * @return string|null
     */
    protected function findCachedSingleNamespace(
        string $dataDir,
        string $user,
        array $groups,
        array $excluded,
        array $languageRoots,
        string $activeLangPrefix,
        string $fallbackLangPrefix,
        int $maxDepth
    ): ?string {
        global $AUTH_ACL;

        $sortedGroups = array_values(array_unique(array_map(strval(...), $groups)));
        sort($sortedGroups, SORT_STRING);

        $sortedExcluded = array_values(array_unique($excluded));
        sort($sortedExcluded, SORT_STRING);

        $sortedLangRoots = array_values(array_unique($languageRoots));
        sort($sortedLangRoots, SORT_STRING);

        $aclLines = is_array($AUTH_ACL) ? array_map(strval(...), $AUTH_ACL) : [];
        $aclHash = hash('sha256', (string)json_encode($aclLines));

        $keyPayload = json_encode([
            'v' => 1,
            'datadir' => $dataDir,
            'user' => $user,
            'groups' => $sortedGroups,
            'excluded' => $sortedExcluded,
            'lang_roots' => $sortedLangRoots,
            'active_lang' => $activeLangPrefix,
            'fallback_lang' => $fallbackLangPrefix,
            'max_depth' => $maxDepth,
            'acl_hash' => $aclHash,
        ]);

        if (!is_string($keyPayload)) {
            return $this->discoverSingleAccessibleNamespace(
                $dataDir,
                $excluded,
                $languageRoots,
                $activeLangPrefix,
                $fallbackLangPrefix,
                $maxDepth
            );
        }

        $cacheKey = 'autonshome:' . hash('sha256', $keyPayload);
        $cache = $this->createDiscoveryCache($cacheKey);
        $depends = [
            'age' => self::DISCOVERY_CACHE_TTL,
            'files' => $this->getDiscoveryCacheDependencyFiles($dataDir),
        ];

        if ($cache->useCache($depends)) {
            $raw = $cache->retrieveCache(false);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (
                is_array($decoded) &&
                array_key_exists('ns', $decoded) &&
                (
                    $decoded['ns'] === null ||
                    (is_string($decoded['ns']) && $decoded['ns'] !== '' && cleanID($decoded['ns']) === $decoded['ns'])
                )
            ) {
                return $decoded['ns'];
            }
        }

        $targetNs = $this->discoverSingleAccessibleNamespace(
            $dataDir,
            $excluded,
            $languageRoots,
            $activeLangPrefix,
            $fallbackLangPrefix,
            $maxDepth
        );

        $encoded = json_encode(['ns' => $targetNs]);
        if (is_string($encoded)) {
            $cache->storeCache($encoded);
        }

        return $targetNs;
    }

    /**
     * Collect existing dependency file paths whose mtime invalidates cached namespace discovery.
     *
     * @param string $dataDir
     * @return string[]
     */
    protected function getDiscoveryCacheDependencyFiles(string $dataDir): array
    {
        global $conf, $config_cascade;

        $files = [];
        if ($dataDir !== '' && file_exists($dataDir)) {
            $files[] = $dataDir;
        }
        if (!empty($conf['changelog']) && is_string($conf['changelog']) && file_exists($conf['changelog'])) {
            $files[] = $conf['changelog'];
        }

        $aclCascade = $config_cascade['acl'] ?? [];
        if (is_array($aclCascade)) {
            foreach ($aclCascade as $entry) {
                if (is_string($entry) && $entry !== '' && file_exists($entry)) {
                    $files[] = $entry;
                } elseif (is_array($entry)) {
                    foreach ($entry as $path) {
                        if (is_string($path) && $path !== '' && file_exists($path)) {
                            $files[] = $path;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Instantiate DokuWiki's native Cache object for discovery results.
     *
     * @param string $cacheKey
     * @return Cache
     */
    protected function createDiscoveryCache(string $cacheKey): Cache
    {
        return new Cache($cacheKey, self::DISCOVERY_CACHE_EXT);
    }

    /**
     * Execute live namespace discovery (protected seam for testing cache behavior).
     *
     * @param string $dataDir
     * @param string[] $excluded
     * @param string[] $languageRoots
     * @param string $activeLangPrefix
     * @param string $fallbackLangPrefix
     * @param int $maxDepth
     * @return string|null
     */
    protected function discoverSingleAccessibleNamespace(
        string $dataDir,
        array $excluded,
        array $languageRoots,
        string $activeLangPrefix,
        string $fallbackLangPrefix,
        int $maxDepth
    ): ?string {
        return NamespaceDiscovery::findSingleAccessibleNamespace(
            $dataDir,
            $excluded,
            $languageRoots,
            $activeLangPrefix,
            null,
            $fallbackLangPrefix,
            $maxDepth
        );
    }

    /**
     * Merge required Vary tokens with any existing Vary headers in a header list.
     *
     * @param string[] $existingHeaders
     * @param string[] $requiredTokens
     * @return string merged Vary header value
     */
    protected function mergeVaryTokens(array $existingHeaders, array $requiredTokens): string
    {
        $tokens = [];
        $seen = [];

        foreach ($existingHeaders as $header) {
            if (!is_string($header) || !preg_match('/^Vary\s*:(.*)$/i', $header, $match)) {
                continue;
            }
            foreach (explode(',', $match[1]) as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                if ($token === '*') {
                    return '*';
                }
                $key = strtolower($token);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $tokens[] = $token;
                }
            }
        }

        foreach ($requiredTokens as $token) {
            $key = strtolower($token);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $tokens[] = $token;
            }
        }

        return implode(', ', $tokens);
    }

    /**
     * Merge required Vary tokens into an ACTION_HEADERS_SEND header list, also preserving
     * any Vary headers already queued directly via PHP header().
     *
     * @param string[] $headers
     * @param string[] $requiredTokens
     * @param string[] $alreadySentHeaders headers previously queued via PHP header()
     * @return string[]
     */
    protected function mergeVaryInHeaderList(
        array $headers,
        array $requiredTokens,
        array $alreadySentHeaders = []
    ): array {
        $mergedValue = $this->mergeVaryTokens(array_merge($alreadySentHeaders, $headers), $requiredTokens);
        $result = [];
        $replaced = false;

        foreach ($headers as $header) {
            if (is_string($header) && preg_match('/^Vary\s*:/i', $header)) {
                if (!$replaced) {
                    $result[] = 'Vary: ' . $mergedValue;
                    $replaced = true;
                }
                continue;
            }
            $result[] = $header;
        }

        if (!$replaced) {
            $result[] = 'Vary: ' . $mergedValue;
        }

        return $result;
    }

    /**
     * Emit a merged Vary response header combining any previously queued Vary headers.
     *
     * @param string[] $tokens
     * @return void
     */
    protected function sendVaryHeader(array $tokens): void
    {
        $merged = $this->mergeVaryTokens($this->getSentHeaders(), $tokens);
        $this->sendHeader('Vary: ' . $merged, true);
    }

    /**
     * Send an HTTP response header when headers have not yet been sent.
     *
     * @param string $header
     * @param bool $replace
     * @return void
     */
    protected function sendHeader(string $header, bool $replace = true): void
    {
        if (!headers_sent()) {
            header($header, $replace);
        }
    }

    /**
     * Send an HTTP response status code when headers have not yet been sent.
     *
     * @param int $status
     * @return void
     */
    protected function sendStatus(int $status): void
    {
        if (!headers_sent()) {
            http_status($status);
        }
    }

    /**
     * Send an HTTP redirect via DokuWiki core.
     *
     * @param string $url
     * @return void
     */
    protected function redirect(string $url): void
    {
        send_redirect($url);
    }

    /**
     * Return the list of response headers already queued by PHP.
     *
     * @return string[]
     */
    protected function getSentHeaders(): array
    {
        return headers_list();
    }

    /**
     * Load the optional Translation helper plugin on demand.
     *
     * @return object|null
     */
    protected function getTranslationHelper(): ?object
    {
        if ($this->translationHelper === false) {
            $helper = plugin_load('helper', 'translation');
            $this->translationHelper = is_object($helper) ? $helper : null;
        }

        return $this->translationHelper;
    }
}
