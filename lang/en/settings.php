<?php

/**
 * English language file for the autonshome plugin settings
 */

$lang['excluded_namespaces'] = 'Namespaces to exclude when counting a user\'s ACL-accessible namespaces, one rule per line. Format: <code>&lt;users/groups&gt; = &lt;namespaces&gt;</code> (e.g. <code>@ALL = shared, wiki, playground</code> or <code>alice, @dev = clients:internal</code>). Lines starting with <code>#</code> are ignored. Matching rules are combined; logical namespaces apply across all translations and sub-namespaces.';
$lang['use_translation'] = 'When the Translation plugin is installed, match translated root start pages (e.g. <code>zh:start</code>) and redirect to the same translation of the target namespace\'s start page (falling back to the default language if missing).';
$lang['max_depth'] = 'Maximum logical namespace depth to scan when discovering a user\'s accessible namespaces (1–64, default 16). Translation language prefixes (e.g. <code>en</code>, <code>zh</code>) do not count towards this depth.';
