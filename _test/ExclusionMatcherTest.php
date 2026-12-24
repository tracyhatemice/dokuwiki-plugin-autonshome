<?php

namespace dokuwiki\plugin\autonshome\test;

use dokuwiki\plugin\autonshome\ExclusionMatcher;
use DokuWikiTest;

/**
 * Tests for per-group and per-user excluded namespace rule parsing and matching.
 *
 * @group plugin_autonshome
 * @group plugins
 */
class ExclusionMatcherTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['autonshome'];

    /**
     * Parsing supports multiple subjects, group names with spaces, comma/whitespace delimiters, and comments.
     */
    public function testParseRulesSupportsMultipleSubjectsSpacesAndDelimiters(): void
    {
        $raw = implode("\n", [
            '',
            '# Global exclusions',
            '@ALL = shared, wiki, playground',
            '   @alpha = public announcements   ',
            'alice, @dev, @Domain Users = sandbox, clients:internal',
        ]);

        $expected = [
            [
                'subjects' => '@ALL',
                'namespaces' => ['shared', 'wiki', 'playground'],
            ],
            [
                'subjects' => '@alpha',
                'namespaces' => ['public', 'announcements'],
            ],
            [
                'subjects' => 'alice, @dev, @Domain Users',
                'namespaces' => ['sandbox', 'clients:internal'],
            ],
        ];

        $this->assertSame($expected, ExclusionMatcher::parseRules($raw));
    }

    /**
     * CRLF, stray colons, uppercase, inline comments, and malformed lines normalize cleanly without empty entries.
     */
    public function testNormalizationAndMalformedLinesNeverYieldEmptyExclusion(): void
    {
        $raw = implode("\r\n", [
            '@ALL = :Shared:, :WIKI:, shared # common namespaces',
            'line without equals sign',
            '= shared',
            '@ALL =   ',
            '@ALL = :::',
            'bob = :Clients:Internal: # trailing comment',
        ]);

        $expected = [
            [
                'subjects' => '@ALL',
                'namespaces' => ['shared', 'wiki'],
            ],
            [
                'subjects' => 'bob',
                'namespaces' => ['clients:internal'],
            ],
        ];

        $parsed = ExclusionMatcher::parseRules($raw);
        $this->assertSame($expected, $parsed);

        foreach ($parsed as $rule) {
            $this->assertNotContains('', $rule['namespaces']);
        }

        $this->assertFalse(ExclusionMatcher::isExcluded('alpha', ['']));
        $this->assertFalse(ExclusionMatcher::isExcluded('', ['shared']));
    }

    /**
     * Matching rules for a user and their groups are combined by union using DokuWiki's auth_isMember().
     */
    public function testExcludedForUserCombinesMatchingRulesByUnion(): void
    {
        $raw = implode("\n", [
            '@ALL = shared',
            '@alpha = public, shared',
            'alice, @dev = clients:internal',
            '@Domain Users = corp',
            '@other = otherns',
        ]);

        $this->assertSame(
            ['shared', 'public'],
            ExclusionMatcher::excludedForUser($raw, 'bob', ['user', 'alpha'])
        );

        $this->assertSame(
            ['shared', 'clients:internal'],
            ExclusionMatcher::excludedForUser($raw, 'alice', ['user'])
        );

        $this->assertSame(
            ['shared', 'public', 'clients:internal'],
            ExclusionMatcher::excludedForUser($raw, 'charlie', ['user', 'dev', 'alpha'])
        );

        $this->assertSame(
            ['shared', 'corp'],
            ExclusionMatcher::excludedForUser($raw, 'dave', ['user', 'Domain Users'])
        );
    }

    /**
     * Excluding a namespace excludes itself and its descendants, without excluding parents or siblings.
     */
    public function testSubtreeExclusionSemantics(): void
    {
        $this->assertTrue(ExclusionMatcher::isExcluded('shared', ['shared']));
        $this->assertTrue(ExclusionMatcher::isExcluded('shared:docs:faq', ['shared']));
        $this->assertTrue(ExclusionMatcher::isExcluded('clients:internal', ['clients:internal']));
        $this->assertTrue(ExclusionMatcher::isExcluded('clients:internal:sub', ['clients:internal']));
        $this->assertFalse(ExclusionMatcher::isExcluded('clients', ['clients:internal']));
        $this->assertFalse(ExclusionMatcher::isExcluded('clients:acme', ['clients:internal']));
    }

    /**
     * Prefix boundaries respect DokuWiki's ':' separator so similarly prefixed namespaces are not excluded.
     */
    public function testPrefixBoundaryDoesNotMatchSiblingNamespace(): void
    {
        $this->assertFalse(ExclusionMatcher::isExcluded('shared_docs', ['shared']));
        $this->assertFalse(ExclusionMatcher::isExcluded('shared2', ['shared']));
        $this->assertFalse(ExclusionMatcher::isExcluded('clients:internal_v2', ['clients:internal']));
    }
}
