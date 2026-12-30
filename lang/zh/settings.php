<?php

/**
 * Chinese language file for the autonshome plugin settings
 */

$lang['excluded_namespaces'] = '统计用户 ACL 可访问命名空间时要排除的命名空间，每行一条规则。格式：<code>&lt;用户/组&gt; = &lt;命名空间&gt;</code>（例如 <code>@ALL = shared, wiki, playground</code> 或 <code>alice, @dev = clients:internal</code>）。以 <code>#</code> 开头的行会被忽略。匹配到的多条规则会合并生效；逻辑命名空间同时适用于所有翻译语言及其子命名空间。';
$lang['use_translation'] = '安装 Translation 插件时，匹配已翻译的根首页（如 <code>zh:start</code>）并重定向到对应语言的目标命名空间首页（翻译页不存在时回退到默认语言）。';
$lang['max_depth'] = '查找用户可访问命名空间时递归扫描的最大逻辑命名空间深度（1–64，默认 16）。Translation 插件的语言前缀（如 <code>en</code>、<code>zh</code>）不计入此深度。';
