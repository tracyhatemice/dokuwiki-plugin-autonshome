#!/bin/bash
# Entry point of the `wiki` service: a throwaway DokuWiki with multi-group ACL
# and translation fixtures for autonshome, served by Apache on port 80.
set -euo pipefail

wiki=/var/www/html
export DOKUWIKI_DIR=$wiki
bash "$wiki/lib/plugins/autonshome/docker/seed-dokuwiki.sh" true

cat > "$wiki/conf/local.php" <<'EOC'
<?php
$conf['title'] = 'autonshome dev';
$conf['lang'] = 'en';
$conf['license'] = 'cc-by-sa';
$conf['useacl'] = 1;
$conf['superuser'] = '@admin';
$conf['send404'] = 1;
$conf['plugin']['translation']['translations'] = 'zh';
$conf['plugin']['autonshome']['excluded_namespaces'] = '@ALL = shared, clients:internal';
EOC

# Loopback-only throwaway test users (password matches username).
make_user() {
    local user=$1 name=$2 groups=$3 hash
    hash=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$user")
    printf '%s:%s:%s:%s@example.com:%s\n' "$user" "$hash" "$name" "$user" "$groups"
}

{
    make_user admin      'Admin'       'admin,user'
    make_user alphauser  'Alpha User'  'user,alpha'
    make_user multiuser  'Multi User'  'user,alpha,team_b'
    make_user nesteduser 'Nested User' 'user,acme'
    make_user sharedonly 'Shared Only' 'user'
} > "$wiki/conf/users.auth.php"

# Note: DokuWiki auth_nameencode() encodes '_' as '%5f' in acl.auth.php group names.
cat > "$wiki/conf/acl.auth.php" <<'EOA'
*                    @ALL       0
start                @ALL       1
zh:start             @ALL       1
shared:*             @user      1
zh:shared:*          @user      1
alpha:*              @alpha     1
zh:alpha:*           @alpha     1
team_b:*             @team%5fb  1
clients:acme:*       @acme      1
clients:internal:*   @user      1
EOA

mkdir -p \
    "$wiki/data/pages/shared" \
    "$wiki/data/pages/alpha" \
    "$wiki/data/pages/team_b" \
    "$wiki/data/pages/clients/acme" \
    "$wiki/data/pages/clients/internal" \
    "$wiki/data/pages/zh/shared" \
    "$wiki/data/pages/zh/alpha"

echo '====== autonshome dev ======' > "$wiki/data/pages/start.txt"
echo '====== autonshome dev (ZH) ======' > "$wiki/data/pages/zh/start.txt"
echo '====== Shared Home ======' > "$wiki/data/pages/shared/start.txt"
echo '====== Shared Home (ZH) ======' > "$wiki/data/pages/zh/shared/start.txt"
echo '====== Alpha Home ======' > "$wiki/data/pages/alpha/start.txt"
echo '====== Alpha Home (ZH) ======' > "$wiki/data/pages/zh/alpha/start.txt"
echo '====== Team B Home ======' > "$wiki/data/pages/team_b/start.txt"
echo '====== Clients Acme Home ======' > "$wiki/data/pages/clients/acme/start.txt"
echo '====== Clients Internal Home ======' > "$wiki/data/pages/clients/internal/start.txt"

chown -R www-data:www-data "$wiki/conf" "$wiki/data"

exec apache2-foreground
