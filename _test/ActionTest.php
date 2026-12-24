<?php

namespace dokuwiki\plugin\autonshome\test;

use action_plugin_autonshome;
use DokuWikiTest;
use TestRequest;
use TestResponse;

/**
 * Integration tests for the action component of the autonshome plugin.
 *
 * @group plugin_autonshome
 * @group plugins
 */
class ActionTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['autonshome'];

    private string $origDataDir = '';
    private string $testDataDir = '';

    /** @inheritDoc */
    public function setUp(): void
    {
        parent::setUp();

        global $conf, $cache_wikifn;
        $cache_wikifn = [];
        $this->origDataDir = (string)$conf['datadir'];
        $this->testDataDir = TMP_DIR . '/autonshome_act_' . bin2hex(random_bytes(6));
        io_mkdir_p($this->testDataDir);
        $conf['datadir'] = $this->testDataDir;
        $conf['useacl'] = 1;
        $conf['start'] = 'start';
    }

    /** @inheritDoc */
    public function tearDown(): void
    {
        global $conf, $cache_wikifn;
        $conf['datadir'] = $this->origDataDir;
        $cache_wikifn = [];
        if ($this->testDataDir !== '' && is_dir($this->testDataDir)) {
            io_rmdir($this->testDataDir, true);
        }

        parent::tearDown();
    }

    /**
     * Execute a simulated request against doku.php with configured ACL, user, plugin settings,
     * and optional Translation helper stub.
     *
     * @param string $query query string without leading '?'
     * @param string|null $user REMOTE_USER value, or null for anonymous
     * @param string[] $groups user groups
     * @param string[] $aclLines raw $AUTH_ACL entries
     * @param array<string, mixed> $config plugin config overrides
     * @param object|null $translationHelper optional Translation helper stub
     * @return TestResponse
     */
    protected function request(
        string $query,
        ?string $user,
        array $groups,
        array $aclLines,
        array $config = [],
        ?object $translationHelper = null
    ): TestResponse {
        global $conf, $AUTH_ACL, $USERINFO;

        $conf['plugin']['autonshome'] = $config;
        $AUTH_ACL = $aclLines;

        /** @var action_plugin_autonshome $plugin */
        $plugin = plugin_load('action', 'autonshome');
        $plugin->loadConfig();
        $plugin->setTranslationHelper($translationHelper);

        $request = new TestRequest();
        if ($user !== null) {
            $USERINFO = [
                'name' => $user,
                'mail' => $user . '@example.com',
                'grps' => $groups,
            ];
            $request->setServer('REMOTE_USER', $user);
        } else {
            $USERINFO = null;
        }

        return $request->get([], '/doku.php?' . $query);
    }

    /**
     * Create a stub matching splitbrain/dokuwiki-plugin-translation's helper API.
     *
     * getBrowserLang() intentionally returns 'zh' so tests verify browser language is ignored.
     *
     * @param string[] $translations configured language codes
     * @param string $defaultLang default language code (unprefixed)
     * @param string $tns translation namespace prefix (e.g. '' or 'docs:')
     * @return object
     */
    protected function makeTranslationStub(
        array $translations = ['zh', 'ja'],
        string $defaultLang = 'en',
        string $tns = ''
    ): object {
        return new class ($translations, $defaultLang, $tns) {
            /** @var string[] */
            public array $translations;
            public string $defaultlang;
            public string $tns;

            /**
             * @param string[] $translations
             * @param string $defaultLang
             * @param string $tns
             */
            public function __construct(array $translations, string $defaultLang, string $tns)
            {
                $this->translations = $translations;
                $this->defaultlang = $defaultLang;
                $this->tns = $tns;
            }

            /** @return string */
            public function getBrowserLang(): string
            {
                return 'zh';
            }

            /**
             * @param string $id
             * @return string
             */
            public function getLangPart(string $id): string
            {
                return $this->getTransParts($id)[0];
            }

            /**
             * @param string $id
             * @return array{0: string, 1: string}
             */
            public function getTransParts(string $id): array
            {
                if ($this->tns !== '') {
                    if (!str_starts_with($id, $this->tns)) {
                        return ['', $id];
                    }
                    $id = substr($id, strlen($this->tns));
                }

                $parts = explode(':', $id, 2);
                if (count($parts) === 2 && in_array($parts[0], $this->translations, true)) {
                    return [$parts[0], $parts[1]];
                }

                return ['', $id];
            }

            /**
             * @param string $lng
             * @param string $idpart
             * @return array{0: string, 1: string}
             */
            public function buildTransID(string $lng, string $idpart): array
            {
                if ($lng !== '' && in_array($lng, $this->translations, true)) {
                    return [':' . $this->tns . $lng . ':' . $idpart, $lng];
                }

                return [':' . $this->tns . $idpart, ''];
            }
        };
    }

    /**
     * Single accessible namespace after exclusion redirects from root start page.
     */
    public function testSingleAccessibleNamespaceRedirectsFromRootStart(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
            "team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];

        $response = $this->request(
            'id=start',
            'bob',
            ['user', 'alpha'],
            $acl,
            ['excluded_namespaces' => '@ALL = shared']
        );

        $this->assertSame([wl('alpha:start', '', true, '&')], $response->getData('send_redirect'));
    }

    /**
     * Users with two or more non-excluded accessible namespaces stay on root start.
     */
    public function testMultipleAccessibleNamespacesDoNotRedirect(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
            "team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];

        $response = $this->request(
            'id=start',
            'multi',
            ['user', 'alpha', 'team_b'],
            $acl,
            ['excluded_namespaces' => '@ALL = shared']
        );

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Users with zero accessible namespaces left after exclusion stay on root start.
     */
    public function testZeroAccessibleNamespacesAfterExclusionDoNotRedirect(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
        ];

        $response = $this->request(
            'id=start',
            'plain',
            ['user'],
            $acl,
            ['excluded_namespaces' => '@ALL = shared']
        );

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Per-group and per-user exclusion rules differentiate users cleanly.
     */
    public function testPerGroupAndPerUserExclusionsDifferentiateUsers(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('public:start', 'Public', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $config = [
            'excluded_namespaces' => implode("\n", [
                '@ALL = shared',
                '@alpha = public',
                'alice = team_b',
            ]),
        ];

        $aclBob = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "public:*\t@alpha\t1",
            "alpha:*\t@alpha\t1",
        ];
        $bobResp = $this->request('id=start', 'bob', ['user', 'alpha'], $aclBob, $config);
        $this->assertSame([wl('alpha:start', '', true, '&')], $bobResp->getData('send_redirect'));

        $aclUsers = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "team_b:*\t@user\t1",
            "alpha:*\t@user\t1",
        ];
        $aliceResp = $this->request('id=start', 'alice', ['user'], $aclUsers, $config);
        $this->assertSame([wl('alpha:start', '', true, '&')], $aliceResp->getData('send_redirect'));

        $charlieResp = $this->request('id=start', 'charlie', ['user'], $aclUsers, $config);
        $this->assertSame([], $charlieResp->getData('send_redirect'));
    }

    /**
     * Non-start pages, excluded namespaces, and deep links are never redirected.
     */
    public function testNonStartPagesAndSharedNamespaceNeverRedirect(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('shared:faq', 'FAQ', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('alpha:guide', 'Guide', 'test');
        saveWikiText('other:page', 'Other', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
        ];
        $config = ['excluded_namespaces' => '@ALL = shared'];

        foreach (['shared:start', 'shared:faq', 'alpha:guide', 'other:page'] as $pageId) {
            $resp = $this->request('id=' . $pageId, 'bob', ['user', 'alpha'], $acl, $config);
            $this->assertSame([], $resp->getData('send_redirect'), 'Unexpected redirect on ' . $pageId);
        }
    }

    /**
     * Non-show actions, anonymous visitors, admins, and disabled ACL never redirect.
     */
    public function testNonShowActionsAnonymousAdminAndDisabledAclNeverRedirect(): void
    {
        global $conf;

        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
        ];

        foreach (['profile', 'edit', 'admin', 'revisions', 'index'] as $action) {
            $resp = $this->request('id=start&do=' . $action, 'bob', ['user', 'alpha'], $acl);
            $this->assertSame([], $resp->getData('send_redirect'), 'Unexpected redirect on do=' . $action);
        }

        $searchResp = $this->request('id=start&do=search&q=alpha', 'bob', ['user', 'alpha'], $acl);
        $this->assertSame([], $searchResp->getData('send_redirect'), 'Unexpected redirect on do=search');

        // Anonymous visitor on start and ?do=login never redirects
        $anonAcl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@ALL\t1",
        ];
        $anonResp = $this->request('id=start', null, [], $anonAcl);
        $this->assertSame([], $anonResp->getData('send_redirect'));
        $anonLoginResp = $this->request('id=start&do=login', null, [], $anonAcl);
        $this->assertSame([], $anonLoginResp->getData('send_redirect'));

        // Authenticated GET ?do=login transitions to 'show' via Login::checkPreconditions() and redirects home
        $authedLoginResp = $this->request('id=start&do=login', 'bob', ['user', 'alpha'], $acl);
        $this->assertSame([wl('alpha:start', '', true, '&')], $authedLoginResp->getData('send_redirect'));

        // Logged-in administrator ('testuser' / '@admin' is superuser in test config)
        $adminResp = $this->request('id=start', 'testuser', ['admin', 'user'], $acl);
        $this->assertSame([], $adminResp->getData('send_redirect'));

        // ACL disabled globally
        $conf['useacl'] = 0;
        $noAclResp = $this->request('id=start', 'bob', ['user', 'alpha'], $acl);
        $this->assertSame([], $noAclResp->getData('send_redirect'));
    }

    /**
     * Denied and missing root start still redirects with HTTP 302 when send404 is enabled.
     *
     * @requires function xdebug_get_headers
     */
    public function testDeniedMissingRootStartStillRedirectsWith302(): void
    {
        global $conf;
        $conf['send404'] = 1;

        saveWikiText('alpha:start', 'Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "alpha:*\t@alpha\t1",
        ];

        $response = $this->request('id=start', 'bob', ['user', 'alpha'], $acl);

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertSame([wl('alpha:start', '', true, '&')], $response->getData('send_redirect'));
    }

    /**
     * Page-level denial on the target namespace start page suppresses redirection.
     */
    public function testPageLevelDeniedTargetStartSuppressesRedirect(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Denied Start', 'test');
        saveWikiText('alpha:guide', 'Readable Guide', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "alpha:start\t@alpha\t0",
        ];

        $response = $this->request('id=start', 'bob', ['user', 'alpha'], $acl);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Translation strictly obeys the current page's language and ignores browser language.
     */
    public function testTranslationObeysCurrentPageLanguageAndIgnoresBrowserLang(): void
    {
        saveWikiText('start', 'Start', 'test');
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('zh:shared:start', 'ZH Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "zh:start\t@ALL\t1",
            "shared:*\t@user\t1",
            "zh:shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $config = ['excluded_namespaces' => '@ALL = shared'];
        $stub = $this->makeTranslationStub();

        $zhResp = $this->request('id=zh:start', 'bob', ['user', 'alpha'], $acl, $config, $stub);
        $this->assertSame([wl('zh:alpha:start', '', true, '&')], $zhResp->getData('send_redirect'));

        // Default start must stay default language even though stub::getBrowserLang() returns 'zh'
        $defaultResp = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, $config, $stub);
        $this->assertSame([wl('alpha:start', '', true, '&')], $defaultResp->getData('send_redirect'));
    }

    /**
     * When the translated target start page does not exist, falls back to the default-language start page.
     */
    public function testTranslationFallsBackToDefaultStartWhenTranslatedStartMissing(): void
    {
        saveWikiText('start', 'Start', 'test');
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "zh:start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $stub = $this->makeTranslationStub();

        $response = $this->request('id=zh:start', 'bob', ['user', 'alpha'], $acl, [], $stub);

        $this->assertSame([wl('alpha:start', '', true, '&')], $response->getData('send_redirect'));
    }

    /**
     * Translated-only namespace redirects to the translated start page when default-language pages are absent.
     */
    public function testTranslationRedirectsToTranslatedStartWhenOnlyTranslatedExists(): void
    {
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "zh:start\t@ALL\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $stub = $this->makeTranslationStub();

        $response = $this->request('id=zh:start', 'bob', ['user', 'alpha'], $acl, [], $stub);

        $this->assertSame([wl('zh:alpha:start', '', true, '&')], $response->getData('send_redirect'));
    }

    /**
     * On zh:start, a second untranslated namespace in the default tree suppresses redirection.
     */
    public function testTranslatedStartDoesNotRedirectWhenSecondUntranslatedNamespaceExists(): void
    {
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "zh:start\t@ALL\t1",
            "zh:alpha:*\t@alpha\t1",
            "team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];
        $stub = $this->makeTranslationStub();

        $response = $this->request('id=zh:start', 'multi', ['user', 'alpha', 'team_b'], $acl, [], $stub);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Disabling use_translation treats zh:start as a normal sub-namespace page without redirecting.
     */
    public function testUseTranslationDisabledTreatsZhStartAsNormalPage(): void
    {
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "zh:start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $stub = $this->makeTranslationStub();

        $response = $this->request(
            'id=zh:start',
            'bob',
            ['user', 'alpha'],
            $acl,
            ['use_translation' => 0],
            $stub
        );

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Custom $conf['start'] page name is honored for both trigger matching and redirect target.
     */
    public function testCustomStartPageName(): void
    {
        global $conf;
        $conf['start'] = 'home';

        saveWikiText('home', 'Home', 'test');
        saveWikiText('zh:home', 'ZH Home', 'test');
        saveWikiText('start', 'Not Start', 'test');
        saveWikiText('alpha:home', 'Alpha Home', 'test');
        saveWikiText('zh:alpha:home', 'ZH Alpha Home', 'test');

        $acl = [
            "*\t@ALL\t0",
            "home\t@ALL\t1",
            "zh:home\t@ALL\t1",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $stub = $this->makeTranslationStub();

        $defaultResp = $this->request('id=home', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([wl('alpha:home', '', true, '&')], $defaultResp->getData('send_redirect'));

        $zhResp = $this->request('id=zh:home', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([wl('zh:alpha:home', '', true, '&')], $zhResp->getData('send_redirect'));

        $nonStartResp = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([], $nonStartResp->getData('send_redirect'));
    }

    /**
     * When Translation is scoped to a sub-namespace (tns = 'docs:'), docs:start and docs:zh:start
     * do not trigger root-start redirection while root start still works normally.
     */
    public function testNonRootTranslationNamespaceDoesNotTriggerOnSubNamespaceStart(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('docs:start', 'Docs Start', 'test');
        saveWikiText('docs:zh:start', 'Docs ZH Start', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "docs:start\t@ALL\t1",
            "docs:zh:start\t@ALL\t1",
        ];
        $stub = $this->makeTranslationStub(['zh', 'ja'], 'en', 'docs:');

        $docsStart = $this->request('id=docs:start', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([], $docsStart->getData('send_redirect'));

        $docsZhStart = $this->request('id=docs:zh:start', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([], $docsZhStart->getData('send_redirect'));

        $rootStart = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, [], $stub);
        $this->assertSame([wl('alpha:start', '', true, '&')], $rootStart->getData('send_redirect'));
    }

    /**
     * Explicit historical revision requests (?rev=...) on root start must not redirect away.
     */
    public function testHistoricalRevisionOfRootStartDoesNotRedirect(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
        ];

        $response = $this->request('id=start&rev=1234567890', 'bob', ['user', 'alpha'], $acl);

        $this->assertSame([], $response->getData('send_redirect'));
    }

    /**
     * Translation Method 2 (all languages including default lang in sub-namespaces, e.g. en:* and zh:*)
     * discovers untranslated default-language namespaces and falls back to en:<ns>:start.
     */
    public function testTranslationMethod2FallsBackToDefaultLangNamespace(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('en:start', 'EN Start', 'test');
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('en:shared:start', 'EN Shared', 'test');
        saveWikiText('zh:shared:start', 'ZH Shared', 'test');
        saveWikiText('en:alpha:start', 'EN Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "en:start\t@ALL\t1",
            "zh:start\t@ALL\t1",
            "en:shared:*\t@user\t1",
            "zh:shared:*\t@user\t1",
            "en:alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
        ];
        $config = ['excluded_namespaces' => '@ALL = shared'];
        $stub = $this->makeTranslationStub(['en', 'zh'], 'en');

        // zh:start falls back to en:alpha:start when zh:alpha:start does not exist
        $zhResp = $this->request('id=zh:start', 'bob', ['user', 'alpha'], $acl, $config, $stub);
        $this->assertSame([wl('en:alpha:start', '', true, '&')], $zhResp->getData('send_redirect'));

        // en:start redirects to en:alpha:start
        $enResp = $this->request('id=en:start', 'bob', ['user', 'alpha'], $acl, $config, $stub);
        $this->assertSame([wl('en:alpha:start', '', true, '&')], $enResp->getData('send_redirect'));

        // root start redirects to en:alpha:start when default-language pages live under en:
        $rootResp = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, $config, $stub);
        $this->assertSame([wl('en:alpha:start', '', true, '&')], $rootResp->getData('send_redirect'));
    }

    /**
     * In Translation Method 2, an untranslated namespace in the default language (en:team_b)
     * counts as a second accessible namespace when visiting zh:start.
     */
    public function testTranslationMethod2CountsUntranslatedDefaultLangNamespaceAsSecond(): void
    {
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');
        saveWikiText('en:team_b:start', 'EN Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "zh:start\t@ALL\t1",
            "zh:alpha:*\t@alpha\t1",
            "en:team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];
        $stub = $this->makeTranslationStub(['en', 'zh'], 'en');

        $response = $this->request('id=zh:start', 'multi', ['user', 'alpha', 'team_b'], $acl, [], $stub);

        $this->assertSame([], $response->getData('send_redirect'));
    }
}
