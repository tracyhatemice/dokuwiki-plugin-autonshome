<?php

namespace dokuwiki\plugin\autonshome\test;

use action_plugin_autonshome;
use dokuwiki\Cache\Cache;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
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
    /** @var array<string, mixed> */
    private array $savedServer = [];
    /** @var mixed */
    private $savedId;
    /** @var mixed */
    private $savedAct;
    /** @var mixed */
    private $savedUserinfo;
    /** @var mixed */
    private $savedAuthAcl;
    /** @var mixed */
    private $savedRev;

    /** @inheritDoc */
    public function setUp(): void
    {
        parent::setUp();

        global $conf, $cache_wikifn, $ID, $ACT, $USERINFO, $AUTH_ACL, $REV;
        $this->savedServer = $_SERVER;
        $this->savedId = $ID;
        $this->savedAct = $ACT;
        $this->savedUserinfo = $USERINFO;
        $this->savedAuthAcl = $AUTH_ACL;
        $this->savedRev = $REV;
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
        global $conf, $cache_wikifn, $ID, $ACT, $USERINFO, $AUTH_ACL, $REV;
        $conf['datadir'] = $this->origDataDir;
        $cache_wikifn = [];
        $_SERVER = $this->savedServer;
        $ID = $this->savedId;
        $ACT = $this->savedAct;
        $USERINFO = $this->savedUserinfo;
        $AUTH_ACL = $this->savedAuthAcl;
        $REV = $this->savedRev;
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

    /**
     * Native Cache caches both 1-namespace hits and null misses, invalidates on ACL/config changes,
     * and recovers cleanly from corrupted cache files.
     */
    public function testDiscoveryResultIsCachedAcrossRequestsAndInvalidatesOnAclOrConfigChange(): void
    {
        global $conf, $ID, $INPUT, $USERINFO, $AUTH_ACL, $REV, $config_cascade;

        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('shared:start', 'Shared', 'test');

        // Backdate dependency mtimes so native Cache::useCache() hits deterministically without sleeping
        $past = time() - 10;
        @touch($this->testDataDir, $past);
        if (!empty($conf['changelog']) && file_exists($conf['changelog'])) {
            @touch($conf['changelog'], $past);
        }
        foreach ((array)($config_cascade['acl'] ?? []) as $aclFile) {
            if (is_string($aclFile) && file_exists($aclFile)) {
                @touch($aclFile, $past);
            }
        }

        $plugin = new class extends action_plugin_autonshome {
            public int $discoveryCalls = 0;
            public string $lastCacheFile = '';

            public function getPluginName()
            {
                return 'autonshome';
            }

            protected function discoverSingleAccessibleNamespace(
                string $dataDir,
                array $excluded,
                array $languageRoots,
                string $activeLangPrefix,
                string $fallbackLangPrefix,
                int $maxDepth
            ): ?string {
                $this->discoveryCalls++;
                return parent::discoverSingleAccessibleNamespace(
                    $dataDir,
                    $excluded,
                    $languageRoots,
                    $activeLangPrefix,
                    $fallbackLangPrefix,
                    $maxDepth
                );
            }

            protected function createDiscoveryCache(string $cacheKey): Cache
            {
                $cache = parent::createDiscoveryCache($cacheKey);
                $this->lastCacheFile = $cache->cache;
                return $cache;
            }
        };

        $ID = 'start';
        $REV = null;
        $conf['plugin']['autonshome'] = ['excluded_namespaces' => '@ALL = shared', 'max_depth' => 16];
        $plugin->loadConfig();
        $plugin->setTranslationHelper(null);

        $AUTH_ACL = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
        ];
        $INPUT->server->set('REMOTE_USER', 'bob');
        $USERINFO = ['name' => 'bob', 'mail' => 'bob@example.com', 'grps' => ['user', 'alpha']];

        // 1st call misses and populates cache
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(1, $plugin->discoveryCalls);
        $this->assertFileExists($plugin->lastCacheFile);

        // 2nd call hits cache with zero new directory scans
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(1, $plugin->discoveryCalls);

        // 0-namespace user (null result) is also cached
        $INPUT->server->set('REMOTE_USER', 'plain');
        $USERINFO = ['name' => 'plain', 'mail' => 'plain@example.com', 'grps' => ['user']];
        $this->assertNull($plugin->resolveRedirectTarget());
        $this->assertSame(2, $plugin->discoveryCalls);
        $this->assertNull($plugin->resolveRedirectTarget());
        $this->assertSame(2, $plugin->discoveryCalls);

        // Mutating $AUTH_ACL invalidates immediately
        $INPUT->server->set('REMOTE_USER', 'bob');
        $USERINFO = ['name' => 'bob', 'mail' => 'bob@example.com', 'grps' => ['user', 'alpha']];
        $AUTH_ACL[] = "extra:*\t@alpha\t1";
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(3, $plugin->discoveryCalls);

        // Changing max_depth invalidates immediately
        $conf['plugin']['autonshome']['max_depth'] = 8;
        $plugin->loadConfig();
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(4, $plugin->discoveryCalls);

        // Corrupted cache file (invalid JSON) recovers cleanly without error
        file_put_contents($plugin->lastCacheFile, '{not-valid-json');
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(5, $plugin->discoveryCalls);

        // Corrupted cache file with empty or uncleaned ns string falls back to live discovery
        file_put_contents($plugin->lastCacheFile, json_encode(['ns' => '']));
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(6, $plugin->discoveryCalls);

        file_put_contents($plugin->lastCacheFile, json_encode(['ns' => '../bad']));
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(7, $plugin->discoveryCalls);

        // Direct ?purge=true bypasses cache
        $INPUT->set('purge', 'true');
        $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
        $this->assertSame(8, $plugin->discoveryCalls);
        $INPUT->remove('purge');

        // Updating changelog mtime invalidates cache
        if (!empty($conf['changelog']) && file_exists($conf['changelog'])) {
            @touch($conf['changelog'], time() + 2);
            $this->assertSame('alpha:start', $plugin->resolveRedirectTarget());
            $this->assertSame(9, $plugin->discoveryCalls);
        }
    }

    /**
     * collectLanguageRoots() skips redundant opendir($dataDir) when $helper->translations is declared,
     * still covers Method 2 defaultlang, and falls back safely for minimal helpers without $translations.
     */
    public function testCollectLanguageRootsSkipsDatadirScanWhenTranslationsDeclared(): void
    {
        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');

        $acl = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
            "zh:start\t@ALL\t1",
            "zh:alpha:*\t@alpha\t1",
        ];

        $strictStub = new class {
            /** @var string[] */
            public array $translations = ['zh', 'ja'];
            public string $defaultlang = 'en';

            public function getLangPart(string $id): string
            {
                throw new \RuntimeException('getLangPart must not scan datadir when $translations is declared');
            }

            public function getTransParts(string $id): array
            {
                $parts = explode(':', $id, 2);
                if (count($parts) === 2 && in_array($parts[0], $this->translations, true)) {
                    return [$parts[0], $parts[1]];
                }
                return ['', $id];
            }

            public function buildTransID(string $lng, string $idpart): array
            {
                if ($lng !== '' && in_array($lng, $this->translations, true)) {
                    return [':' . $lng . ':' . $idpart, $lng];
                }
                return [':' . $idpart, ''];
            }
        };

        $resp = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, [], $strictStub);
        $this->assertSame([wl('alpha:start', '', true, '&')], $resp->getData('send_redirect'));

        // Method 2 stub where defaultlang ('en') is not duplicated inside $translations (['zh'])
        saveWikiText('en:alpha:start', 'EN Alpha', 'test');
        $aclMethod2 = array_merge($acl, ["en:alpha:*\t@alpha\t1"]);
        $method2Stub = new class {
            /** @var string[] */
            public array $translations = ['zh'];
            public string $defaultlang = 'en';

            public function getLangPart(string $id): string
            {
                throw new \RuntimeException('getLangPart must not scan datadir when $translations is declared');
            }

            public function getTransParts(string $id): array
            {
                $parts = explode(':', $id, 2);
                if (count($parts) === 2 && in_array($parts[0], ['en', 'zh'], true)) {
                    return [$parts[0], $parts[1]];
                }
                return ['', $id];
            }

            public function buildTransID(string $lng, string $idpart): array
            {
                if ($lng !== '' && in_array($lng, ['en', 'zh'], true)) {
                    return [':' . $lng . ':' . $idpart, $lng];
                }
                return [':' . $idpart, ''];
            }
        };

        $respMethod2 = $this->request('id=start', 'bob', ['user', 'alpha'], $aclMethod2, [], $method2Stub);
        $this->assertSame([wl('alpha:start', '', true, '&')], $respMethod2->getData('send_redirect'));

        // Minimal helper without $translations property falls back to scanning $dataDir and skips symlinks
        symlink($this->testDataDir . '/zh', $this->testDataDir . '/zh_link');
        try {
            $minimalStub = new class {
                public bool $sawSymlink = false;

                public function getLangPart(string $id): string
                {
                    if (str_starts_with($id, 'zh_link:')) {
                        $this->sawSymlink = true;
                        return 'zh_link';
                    }
                    return str_starts_with($id, 'zh:') ? 'zh' : '';
                }

                public function getTransParts(string $id): array
                {
                    return str_starts_with($id, 'zh:') ? ['zh', substr($id, 3)] : ['', $id];
                }

                public function buildTransID(string $lng, string $idpart): array
                {
                    return $lng === 'zh' ? [':zh:' . $idpart, 'zh'] : [':' . $idpart, ''];
                }
            };

            $respMinimal = $this->request('id=start', 'bob', ['user', 'alpha'], $acl, [], $minimalStub);
            $this->assertSame([wl('alpha:start', '', true, '&')], $respMinimal->getData('send_redirect'));
            $this->assertFalse($minimalStub->sawSymlink);
        } finally {
            @unlink($this->testDataDir . '/zh_link');
        }
    }

    /**
     * Personalized 302 redirect emits Cache-Control: private, no-store, Pragma: no-cache,
     * merged Vary: Cookie, Authorization, and stops event propagation.
     */
    public function testRedirectEmitsNoStoreAndMergedVaryHeaders(): void
    {
        global $conf, $ID, $INPUT, $USERINFO, $AUTH_ACL, $REV;

        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $plugin = new class extends action_plugin_autonshome {
            /** @var string[] */
            public array $sentHeaders = [];
            /** @var string[] */
            public array $existingHeaders = [];
            public ?int $sentStatus = null;
            public ?string $redirectedTo = null;

            public function getPluginName()
            {
                return 'autonshome';
            }

            protected function sendHeader(string $header, bool $replace = true): void
            {
                $this->sentHeaders[] = $header;
            }

            protected function sendStatus(int $status): void
            {
                $this->sentStatus = $status;
            }

            protected function redirect(string $url): void
            {
                $this->redirectedTo = $url;
            }

            protected function getSentHeaders(): array
            {
                return $this->existingHeaders;
            }
        };

        $ID = 'start';
        $REV = null;
        $conf['plugin']['autonshome'] = [];
        $plugin->loadConfig();
        $plugin->setTranslationHelper(null);
        $AUTH_ACL = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
        ];
        $INPUT->server->set('REMOTE_USER', 'bob');
        $USERINFO = ['name' => 'bob', 'mail' => 'bob@example.com', 'grps' => ['user', 'alpha']];

        // Case 1: Merges Cookie and Authorization into existing Vary
        $plugin->existingHeaders = ['Vary: Accept-Encoding'];
        $act = 'show';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $plugin->handleActPreprocess($event, null);

        $this->assertSame(302, $plugin->sentStatus);
        $this->assertSame(wl('alpha:start', '', true, '&'), $plugin->redirectedTo);
        $this->assertContains('Cache-Control: private, no-store', $plugin->sentHeaders);
        $this->assertContains('Pragma: no-cache', $plugin->sentHeaders);
        $this->assertContains('Vary: Accept-Encoding, Cookie, Authorization', $plugin->sentHeaders);
        $this->assertFalse($event->mayRunDefault());
        $this->assertFalse($event->mayPropagate());

        // Case 2: Preserves Vary: *
        $plugin->existingHeaders = ['Vary: *'];
        $plugin->sentHeaders = [];
        $event2 = new Event('ACTION_ACT_PREPROCESS', $act);
        $plugin->handleActPreprocess($event2, null);

        $this->assertContains('Vary: *', $plugin->sentHeaders);
    }

    /**
     * ACTION_HEADERS_SEND merges Vary: Cookie, Authorization only on root start pages when useacl is enabled.
     */
    public function testActionHeadersSendMergesVaryOnlyOnRootStartWithAclEnabled(): void
    {
        global $conf, $ID;

        /** @var action_plugin_autonshome $plugin */
        $plugin = plugin_load('action', 'autonshome');
        $plugin->loadConfig();
        $plugin->setTranslationHelper($this->makeTranslationStub());

        // Root start with useacl=1 merges Cookie, Authorization without duplicates
        $conf['useacl'] = 1;
        $ID = 'start';
        $headers = ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding', 'Vary: cookie'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding, cookie, Authorization'],
            $headers
        );

        // Translated root start also merges Vary
        $ID = 'zh:start';
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: Cookie, Authorization'],
            $headers
        );

        // Vary: * is preserved intact
        $headers = ['Content-Type: text/html; charset=utf-8', 'Vary: Accept-Encoding, *'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8', 'Vary: *'], $headers);

        // Non-start page leaves headers untouched
        $ID = 'alpha:guide';
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8'], $headers);

        // Disabled ACL leaves headers untouched even on root start
        $conf['useacl'] = 0;
        $ID = 'start';
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $plugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8'], $headers);

        // Preserves Vary headers already queued via PHP header() (e.g. Vary: User-Agent or Vary: *)
        $conf['useacl'] = 1;
        $ID = 'start';
        $seamPlugin = new class extends action_plugin_autonshome {
            /** @var string[] */
            public array $queuedHeaders = [];
            public int $helperLoads = 0;

            public function getPluginName()
            {
                return 'autonshome';
            }

            protected function getSentHeaders(): array
            {
                return $this->queuedHeaders;
            }

            protected function getTranslationHelper(): ?object
            {
                $this->helperLoads++;
                return parent::getTranslationHelper();
            }
        };
        $seamPlugin->loadConfig();
        $seamPlugin->setTranslationHelper(null);

        $seamPlugin->queuedHeaders = ['Vary: User-Agent'];
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $seamPlugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(
            ['Content-Type: text/html; charset=utf-8', 'Vary: User-Agent, Cookie, Authorization'],
            $headers
        );

        $seamPlugin->queuedHeaders = ['Vary: *'];
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $seamPlugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(['Content-Type: text/html; charset=utf-8', 'Vary: *'], $headers);

        // Non-start page short-circuits before loading Translation helper
        $ID = 'alpha:guide';
        $seamPlugin->helperLoads = 0;
        $headers = ['Content-Type: text/html; charset=utf-8'];
        $seamPlugin->handleHeadersSend(new Event('ACTION_HEADERS_SEND', $headers), null);
        $this->assertSame(0, $seamPlugin->helperLoads);
        $this->assertSame(['Content-Type: text/html; charset=utf-8'], $headers);
    }

    /**
     * Hook runs on ACTION_ACT_PREPROCESS BEFORE at sequence 200 so seq=0 (robot404) and seq=100 (noagent) run first.
     */
    public function testHookRunsOnActionActPreprocessAfterLowerSequenceHooks(): void
    {
        global $conf, $ID, $INPUT, $USERINFO, $AUTH_ACL, $REV;

        saveWikiText('start', 'Root Start', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $ID = 'start';
        $REV = null;
        $conf['plugin']['autonshome'] = [];
        $AUTH_ACL = [
            "*\t@ALL\t0",
            "start\t@ALL\t1",
            "alpha:*\t@alpha\t1",
        ];
        $INPUT->server->set('REMOTE_USER', 'bob');
        $USERINFO = ['name' => 'bob', 'mail' => 'bob@example.com', 'grps' => ['user', 'alpha']];

        $plugin = new class extends action_plugin_autonshome {
            public bool $redirected = false;

            public function getPluginName()
            {
                return 'autonshome';
            }

            protected function sendHeader(string $header, bool $replace = true): void
            {
            }

            protected function sendStatus(int $status): void
            {
            }

            protected function redirect(string $url): void
            {
                $this->redirected = true;
            }

            protected function getSentHeaders(): array
            {
                return [];
            }
        };
        $plugin->loadConfig();
        $plugin->setTranslationHelper(null);

        $controller = new class extends EventHandler {
            public function __construct()
            {
            }
        };

        // Register autonshome FIRST (mimicking alphabetical order 'autonshome' < 'noagent' < 'robot404')
        $plugin->register($controller);
        $this->assertTrue($controller->hasHandlerForEvent('ACTION_ACT_PREPROCESS', 'BEFORE'));
        $this->assertTrue($controller->hasHandlerForEvent('ACTION_HEADERS_SEND', 'BEFORE'));

        // Register a seq=100 hook AFTER autonshome
        $order = [];
        $stop = true;
        $controller->register_hook(
            'ACTION_ACT_PREPROCESS',
            'BEFORE',
            null,
            static function (Event $event) use (&$order, &$stop): void {
                $order[] = 'seq100';
                if ($stop) {
                    $event->stopPropagation();
                }
            },
            null,
            100
        );

        $act = 'show';
        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $controller->process_event($event, 'BEFORE');
        $this->assertSame(['seq100'], $order);
        $this->assertFalse($plugin->redirected);

        // When seq=100 hook lets propagation continue, autonshome redirects after it
        $stop = false;
        $order = [];
        $event2 = new Event('ACTION_ACT_PREPROCESS', $act);
        $controller->process_event($event2, 'BEFORE');
        $this->assertSame(['seq100'], $order);
        $this->assertTrue($plugin->redirected);
    }
}
