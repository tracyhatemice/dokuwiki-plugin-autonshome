<?php

namespace dokuwiki\plugin\autonshome\test;

use dokuwiki\MailUtils;
use dokuwiki\plugin\config\core\ConfigParser;
use DokuWikiTest;

/**
 * General tests for the autonshome plugin
 *
 * @group plugin_autonshome
 * @group plugins
 */
class GeneralTest extends DokuWikiTest
{
    /**
     * Simple test to make sure plugin.info.txt is in the correct format
     */
    public function testPluginInfo(): void
    {
        $file = __DIR__ . '/../plugin.info.txt';
        $this->assertFileExists($file);

        $info = confToHash($file);

        $this->assertArrayHasKey('base', $info);
        $this->assertArrayHasKey('author', $info);
        $this->assertArrayHasKey('email', $info);
        $this->assertArrayHasKey('date', $info);
        $this->assertArrayHasKey('name', $info);
        $this->assertArrayHasKey('desc', $info);
        $this->assertArrayHasKey('url', $info);

        $this->assertEquals('autonshome', $info['base']);
        $this->assertMatchesRegularExpression('/^https?:\/\//', $info['url']);
        $this->assertTrue(MailUtils::isValid($info['email']));
        $this->assertMatchesRegularExpression('/^\d\d\d\d-\d\d-\d\d$/', $info['date']);
        $this->assertTrue(false !== strtotime($info['date']));
    }

    /**
     * Ensure every conf['...'] entry in conf/default.php has a corresponding meta['...'] entry
     * in conf/metadata.php and vice versa, with the expected settings and defaults.
     */
    public function testPluginConf(): void
    {
        $confFile = __DIR__ . '/../conf/default.php';
        $metaFile = __DIR__ . '/../conf/metadata.php';

        $this->assertFileExists($confFile);
        $this->assertFileExists($metaFile);

        $conf = [];
        $meta = [];
        include $confFile;
        include $metaFile;

        $this->assertSame(['excluded_namespaces', 'use_translation', 'max_depth'], array_keys($conf));
        $this->assertSame('', $conf['excluded_namespaces']);
        $this->assertSame(1, $conf['use_translation']);
        $this->assertSame(16, $conf['max_depth']);

        foreach ($conf as $key => $value) {
            $this->assertArrayHasKey(
                $key,
                $meta,
                'Key $meta[\'' . $key . '\'] missing in conf/metadata.php'
            );
        }

        foreach ($meta as $key => $value) {
            $this->assertArrayHasKey(
                $key,
                $conf,
                'Key $conf[\'' . $key . '\'] missing in conf/default.php'
            );
        }
    }

    /**
     * The configuration manager parses conf/default.php as text instead of including it, so it
     * has to produce the same defaults DokuWiki uses.
     */
    public function testPluginConfParsedLikeIncluded(): void
    {
        $conf = [];
        include __DIR__ . '/../conf/default.php';

        $this->assertEquals($conf, (new ConfigParser())->parse(__DIR__ . '/../conf/default.php'));
    }
}
