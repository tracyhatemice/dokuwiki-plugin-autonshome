<?php

use dokuwiki\Extension\Plugin;

/**
 * Minimal offline stub of splitbrain/dokuwiki-plugin-translation's helper component
 * for local Docker wiki/smoke testing of autonshome.
 */
class helper_plugin_translation extends Plugin
{
    /** @var string[] configured language codes */
    public array $translations = [];

    /** @var string default language code (unprefixed) */
    public string $defaultlang = 'en';

    /** @var string optional translation namespace prefix */
    public string $tns = '';

    /**
     * Initialize language configuration from DokuWiki globals.
     */
    public function __construct()
    {
        global $conf;

        $this->defaultlang = (string)($conf['lang'] ?? 'en');
        $raw = (string)($conf['plugin']['translation']['translations'] ?? 'zh');
        $this->translations = array_values(array_filter(preg_split('/[\s,]+/', trim($raw)) ?: []));
    }

    /**
     * Split a page ID into [language, logical idpart].
     *
     * @param string $id
     * @return array{0: string, 1: string}
     */
    public function getTransParts(string $id): array
    {
        $id = cleanID($id);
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
     * Return the language code prefix of a page ID, or '' for the default language.
     *
     * @param string $id
     * @return string
     */
    public function getLangPart(string $id): string
    {
        return $this->getTransParts($id)[0];
    }

    /**
     * Build the translated page ID for a given language and logical idpart.
     *
     * @param string $lng target language code
     * @param string $idpart logical page ID without language prefix
     * @return array{0: string, 1: string}
     */
    public function buildTransID(string $lng, string $idpart): array
    {
        if ($lng !== '' && in_array($lng, $this->translations, true)) {
            return [':' . $this->tns . $lng . ':' . $idpart, $lng];
        }

        return [':' . $this->tns . $idpart, ''];
    }
}
