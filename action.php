<?php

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
    /** @var object|false|null cached translation helper (false = not loaded yet) */
    protected $translationHelper = false;

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleActPreprocess');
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

        $event->preventDefault();
        http_status(302);
        send_redirect(wl($targetPage, '', true, '&'));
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

        $targetNs = NamespaceDiscovery::findSingleAccessibleNamespace(
            $dataDir,
            $excluded,
            $languageRoots,
            $activeLangPrefix,
            null,
            $fallbackLangPrefix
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
        }

        if (method_exists($helper, 'getLangPart') && $dataDir !== '' && is_dir($dataDir)) {
            $dh = @opendir($dataDir);
            if ($dh !== false) {
                while (($entry = readdir($dh)) !== false) {
                    if ($entry === '.' || $entry === '..' || $entry[0] === '.' || $entry[0] === '_') {
                        continue;
                    }
                    if (!is_dir($dataDir . '/' . $entry)) {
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
