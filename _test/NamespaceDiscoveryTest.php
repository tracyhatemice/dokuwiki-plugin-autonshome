<?php

namespace dokuwiki\plugin\autonshome\test;

use dokuwiki\plugin\autonshome\NamespaceDiscovery;
use DokuWikiTest;

/**
 * Tests for top-down ACL-based namespace discovery.
 *
 * @group plugin_autonshome
 * @group plugins
 */
class NamespaceDiscoveryTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['autonshome'];

    private string $origDataDir = '';
    private string $testDataDir = '';

    /** @inheritDoc */
    public function setUp(): void
    {
        parent::setUp();

        global $conf;
        $this->origDataDir = (string)$conf['datadir'];
        $this->testDataDir = TMP_DIR . '/autonshome_ns_' . bin2hex(random_bytes(6));
        io_mkdir_p($this->testDataDir);
        $conf['datadir'] = $this->testDataDir;
        $conf['useacl'] = 1;
    }

    /** @inheritDoc */
    public function tearDown(): void
    {
        global $conf;
        $conf['datadir'] = $this->origDataDir;
        if ($this->testDataDir !== '' && is_dir($this->testDataDir)) {
            io_rmdir($this->testDataDir, true);
        }

        parent::tearDown();
    }

    /**
     * Configure current logged-in user, groups, and raw $AUTH_ACL lines for auth_quickaclcheck().
     *
     * @param string $user
     * @param string[] $groups
     * @param string[] $aclLines
     * @return void
     */
    private function setUserAndAcl(string $user, array $groups, array $aclLines): void
    {
        global $AUTH_ACL, $USERINFO, $INPUT, $conf;

        $conf['useacl'] = 1;
        $INPUT->server->set('REMOTE_USER', $user);
        $USERINFO = [
            'name' => $user,
            'mail' => $user . '@example.com',
            'grps' => $groups,
        ];
        $AUTH_ACL = $aclLines;
    }

    /**
     * Deny-by-default ACL resolves to the single remaining namespace after exclusions.
     */
    public function testDenyByDefaultSingleAccessibleNamespaceAfterExclusion(): void
    {
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
            "team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];

        $this->setUserAndAcl('bob', ['user', 'alpha'], $acl);
        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
        );

        $this->setUserAndAcl('multi', ['user', 'alpha', 'team_b'], $acl);
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
        );

        $this->setUserAndAcl('plain', ['user'], $acl);
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
        );
    }

    /**
     * Allow-by-default ACL with selective denials discovers the sole remaining accessible namespace.
     */
    public function testAllowByDefaultWithSelectiveDenials(): void
    {
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('private:start', 'Private', 'test');

        $this->setUserAndAcl('bob', ['user'], [
            "*\t@user\t1",
            "private:*\t@user\t0",
        ]);

        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
        );
    }

    /**
     * Wildcard ACL rules (%GROUP% and %USER%) expanded by auth_loadACL() are honored.
     */
    public function testAclUserAndGroupWildcards(): void
    {
        global $AUTH_ACL, $config_cascade;

        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('beta:start', 'Beta', 'test');
        saveWikiText('users:alice:start', 'Alice Home', 'test');
        saveWikiText('users:bob:start', 'Bob Home', 'test');

        $aclFile = TMP_DIR . '/autonshome_acl_' . bin2hex(random_bytes(6)) . '.php';
        $origAclFile = $config_cascade['acl']['default'];

        try {
            io_saveFile(
                $aclFile,
                implode("\n", [
                    "* @ALL 0",
                    "shared:* @user 1",
                    "%GROUP%:* %GROUP% 1",
                    "users:%USER%:* %USER% 8",
                ]) . "\n"
            );
            $config_cascade['acl']['default'] = $aclFile;

            // Group wildcard alone (alice has no users:bob access, bob has no users:bob if not created)
            $this->setUserAndAcl('charlie', ['user', 'alpha'], []);
            $AUTH_ACL = auth_loadACL();
            $this->assertSame(
                'alpha',
                NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
            );

            // User wildcard alone (group 'user' has no 'user' directory on disk)
            $this->setUserAndAcl('alice', ['user'], []);
            $AUTH_ACL = auth_loadACL();
            $this->assertSame(
                'users:alice',
                NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
            );
        } finally {
            $config_cascade['acl']['default'] = $origAclFile;
            @unlink($aclFile);
        }
    }

    /**
     * Readable sub-namespaces under an already readable parent collapse into a single namespace.
     */
    public function testReadableSubNamespacesCollapseIntoSingleParent(): void
    {
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('alpha:guides:intro', 'Intro', 'test');
        saveWikiText('alpha:guides:advanced:tips', 'Tips', 'test');

        $this->setUserAndAcl('bob', ['user', 'alpha'], [
            "*\t@ALL\t0",
            "alpha:*\t@alpha\t1",
        ]);

        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [])
        );
    }

    /**
     * Sibling namespaces sharing a string prefix (team vs team_b) remain distinct namespaces.
     */
    public function testSiblingPrefixDoesNotCollapseDistinctNamespaces(): void
    {
        saveWikiText('team:start', 'Team', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $this->setUserAndAcl('bob', ['user'], [
            "*\t@ALL\t0",
            "team:*\t@user\t1",
            "team_b:*\t@user\t1",
        ]);

        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [])
        );
    }

    /**
     * Recursing through a denied parent discovers a nested readable namespace while respecting exclusions.
     */
    public function testNestedReadableRootUnderDeniedParent(): void
    {
        saveWikiText('clients:acme:start', 'Acme', 'test');
        saveWikiText('clients:beta:start', 'Beta', 'test');
        saveWikiText('clients:internal:start', 'Internal', 'test');

        $this->setUserAndAcl('acmeuser', ['user', 'acme'], [
            "*\t@ALL\t0",
            "clients:*\t@user\t0",
            "clients:acme:*\t@acme\t1",
            "clients:internal:*\t@user\t1",
        ]);

        $this->assertSame(
            'clients:acme',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['clients:internal'])
        );
    }

    /**
     * Empty directories and parents whose only pages are ACL-denied or excluded do not count.
     */
    public function testIgnoresEmptyDeniedOnlyAndExcludedOnlyDirectories(): void
    {
        io_mkdir_p($this->testDataDir . '/empty_ns');
        saveWikiText('clients:secret:doc', 'Secret', 'test');
        saveWikiText('wrapper:internal:doc', 'Internal', 'test');
        saveWikiText('onlydeniedpage:doc', 'Denied Page', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');

        $this->setUserAndAcl('bob', ['user'], [
            "*\t@user\t1",
            "clients:secret:*\t@user\t0",
            "onlydeniedpage:doc\t@user\t0",
        ]);

        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['wrapper:internal'])
        );
    }

    /**
     * UTF-8 non-ASCII namespace names encoded on disk via utf8_encodeFN() decode cleanly.
     */
    public function testUtf8EncodedNamespaces(): void
    {
        saveWikiText('项目:start', 'Project', 'test');
        saveWikiText('shared:start', 'Shared', 'test');

        $this->setUserAndAcl('bob', ['user'], [
            "*\t@ALL\t0",
            "项目:*\t@user\t1",
            "shared:*\t@user\t1",
        ]);

        $this->assertSame(
            '项目',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'])
        );
    }

    /**
     * Translation scanning skips language roots, merges active and default trees, and collapses ancestors.
     */
    public function testTranslationDualTreeFindsUntranslatedSecondNamespaceAndSkipsLanguageRoots(): void
    {
        saveWikiText('zh:start', 'ZH Start', 'test');
        saveWikiText('zh:shared:start', 'ZH Shared', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');
        saveWikiText('shared:start', 'Shared', 'test');
        saveWikiText('alpha:start', 'Alpha', 'test');
        saveWikiText('team_b:start', 'Team B', 'test');

        $acl = [
            "*\t@ALL\t0",
            "zh:start\t@user\t1",
            "zh:shared:*\t@user\t1",
            "zh:alpha:*\t@alpha\t1",
            "shared:*\t@user\t1",
            "alpha:*\t@alpha\t1",
            "team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];

        // Single logical namespace on default tree: 'zh' container skipped
        $this->setUserAndAcl('bob', ['user', 'alpha'], $acl);
        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'], ['zh'], '')
        );

        // Single logical namespace on zh tree: zh:alpha and alpha collapse to 1
        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'], ['zh'], 'zh')
        );

        // Second untranslated default-language namespace prevents redirect on zh:start
        $this->setUserAndAcl('multi', ['user', 'alpha', 'team_b'], $acl);
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'], ['zh'], 'zh')
        );

        // Translated-only namespace (no default data/pages/onlyzh) is still discovered on zh
        saveWikiText('zh:onlyzh:start', 'Only ZH', 'test');
        $this->setUserAndAcl('zhonly', ['user', 'onlyzh'], [
            "*\t@ALL\t0",
            "zh:shared:*\t@user\t1",
            "shared:*\t@user\t1",
            "zh:onlyzh:*\t@onlyzh\t1",
        ]);
        $this->assertSame(
            'onlyzh',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'], ['zh'], 'zh')
        );

        // Cross-tree ancestor collapsing: zh:alpha:sub + default alpha collapses to 'alpha'
        saveWikiText('zh:alpha:sub:start', 'ZH Alpha Sub', 'test');
        $this->setUserAndAcl('subuser', ['user', 'sub'], [
            "*\t@ALL\t0",
            "zh:shared:*\t@user\t1",
            "shared:*\t@user\t1",
            "zh:alpha:*\t@sub\t0",
            "zh:alpha:sub:*\t@sub\t1",
            "alpha:*\t@sub\t1",
        ]);
        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, ['shared'], ['zh'], 'zh')
        );
    }

    /**
     * Discovery short-circuits immediately once two distinct accessible namespaces are found.
     */
    public function testShortCircuitsImmediatelyAtTwoNamespaces(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            saveWikiText(sprintf('ns%02d:start', $i), 'Page ' . $i, 'test');
        }

        $calls = 0;
        $checker = static function (string $id) use (&$calls): int {
            $calls++;
            return AUTH_READ;
        };

        $result = NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], [], '', $checker);

        $this->assertNull($result);
        $this->assertLessThanOrEqual(4, $calls);
    }

    /**
     * Method 2 translation layout (default language inside its own prefix, e.g. en:)
     * scans active, fallback default-language, and root trees cleanly.
     */
    public function testFallbackLangPrefixScansMethod2DefaultLanguageTree(): void
    {
        saveWikiText('en:alpha:start', 'EN Alpha', 'test');
        saveWikiText('en:team_b:start', 'EN Team B', 'test');
        saveWikiText('en:shared:start', 'EN Shared', 'test');
        saveWikiText('zh:alpha:start', 'ZH Alpha', 'test');
        saveWikiText('zh:shared:start', 'ZH Shared', 'test');

        $acl = [
            "*\t@ALL\t0",
            "en:shared:*\t@user\t1",
            "zh:shared:*\t@user\t1",
            "en:alpha:*\t@alpha\t1",
            "zh:alpha:*\t@alpha\t1",
            "en:team_b:*\t@" . auth_nameencode('team_b') . "\t1",
        ];

        // Single logical namespace via fallback 'en' tree when on 'zh'
        $this->setUserAndAcl('bob', ['user', 'alpha'], $acl);
        $this->assertSame(
            'alpha',
            NamespaceDiscovery::findSingleAccessibleNamespace(
                $this->testDataDir,
                ['shared'],
                ['en', 'zh'],
                'zh',
                null,
                'en'
            )
        );

        // Untranslated en:team_b is detected as a 2nd namespace when on 'zh'
        $this->setUserAndAcl('multi', ['user', 'alpha', 'team_b'], $acl);
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace(
                $this->testDataDir,
                ['shared'],
                ['en', 'zh'],
                'zh',
                null,
                'en'
            )
        );
    }

    /**
     * Circular directory symlinks, symlinked namespaces, and symlinked .txt files are skipped
     * safely, while accessing $dataDir itself through a symlink still works.
     */
    public function testSymlinkLoopsAndSymlinkedPagesAreSkippedSafely(): void
    {
        saveWikiText('alpha:start', 'Alpha', 'test');
        io_mkdir_p($this->testDataDir . '/onlysym');
        io_mkdir_p($this->testDataDir . '/denied_parent');
        io_mkdir_p($this->testDataDir . '/readable_only_loop');

        // Circular symlink inside a readable namespace (both with and without direct pages) and inside a denied parent
        symlink('..', $this->testDataDir . '/alpha/loop');
        symlink('..', $this->testDataDir . '/readable_only_loop/loop');
        symlink('..', $this->testDataDir . '/denied_parent/loop');
        // Symlinked top-level namespace pointing at alpha (would appear as a 2nd namespace if followed)
        symlink($this->testDataDir . '/alpha', $this->testDataDir . '/sym_ns');
        // Symlinked .txt file inside an otherwise empty namespace
        symlink($this->testDataDir . '/alpha/start.txt', $this->testDataDir . '/onlysym/doc.txt');

        $dataDirLink = TMP_DIR . '/autonshome_link_' . bin2hex(random_bytes(6));
        symlink($this->testDataDir, $dataDirLink);

        try {
            $this->setUserAndAcl('bob', ['user'], [
                "*\t@user\t1",
                "denied_parent:*\t@user\t0",
            ]);

            $this->assertSame(
                'alpha',
                NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [])
            );

            // Accessing $dataDir itself via a symlink still discovers 'alpha'
            $this->assertSame(
                'alpha',
                NamespaceDiscovery::findSingleAccessibleNamespace($dataDirLink, [])
            );
        } finally {
            @unlink($this->testDataDir . '/alpha/loop');
            @unlink($this->testDataDir . '/readable_only_loop/loop');
            @unlink($this->testDataDir . '/denied_parent/loop');
            @unlink($this->testDataDir . '/sym_ns');
            @unlink($this->testDataDir . '/onlysym/doc.txt');
            @unlink($dataDirLink);
        }
    }

    /**
     * Recursion respects maxDepth on logical namespace depth and does not count translation prefixes.
     */
    public function testRecursionRespectsMaxDepthAndExcludesTranslationPrefixFromDepth(): void
    {
        // Normalization bounds
        $this->assertSame(NamespaceDiscovery::DEFAULT_MAX_DEPTH, NamespaceDiscovery::normalizeMaxDepth(null));
        $this->assertSame(NamespaceDiscovery::DEFAULT_MAX_DEPTH, NamespaceDiscovery::normalizeMaxDepth(0));
        $this->assertSame(NamespaceDiscovery::DEFAULT_MAX_DEPTH, NamespaceDiscovery::normalizeMaxDepth(-5));
        $this->assertSame(NamespaceDiscovery::MAX_DEPTH_LIMIT, NamespaceDiscovery::normalizeMaxDepth(999));
        $this->assertSame(4, NamespaceDiscovery::normalizeMaxDepth(4));

        // Logical depth 4 under root and under translation prefix 'ja'
        saveWikiText('d1:d2:d3:d4:start', 'Deep Root', 'test');
        saveWikiText('ja:d1:d2:d3:d4:start', 'Deep JA', 'test');

        $acl = [
            "*\t@ALL\t0",
            "d1:d2:d3:d4:*\t@user\t1",
            "ja:d1:d2:d3:d4:*\t@user\t1",
        ];
        $this->setUserAndAcl('bob', ['user'], $acl);

        // At maxDepth=3, logical depth 4 is beyond the cap on both root and translated trees
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], '', null, '', 3)
        );
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], 'ja', null, '', 3)
        );

        // At maxDepth=4, logical depth 4 is discovered on both root and translated 'ja' tree
        $this->assertSame(
            'd1:d2:d3:d4',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], '', null, '', 4)
        );
        $this->assertSame(
            'd1:d2:d3:d4',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], 'ja', null, '', 4)
        );

        // hasReadableNonExcludedPage() also honors maxDepth when a readable parent only has a deeper page
        $calls = 0;
        $countingChecker = static function (string $id) use (&$calls): int {
            $calls++;
            return str_starts_with($id, 'd1:d2:d3:') ? AUTH_READ : AUTH_NONE;
        };
        $this->assertNull(
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], '', $countingChecker, '', 3)
        );
        $this->assertLessThanOrEqual(4, $calls);
        $this->assertSame(
            'd1:d2:d3',
            NamespaceDiscovery::findSingleAccessibleNamespace($this->testDataDir, [], ['ja'], '', $countingChecker, '', 4)
        );
    }
}
