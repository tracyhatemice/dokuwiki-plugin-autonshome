#!/bin/bash
# HTTP checks against the `wiki` service, run as `docker compose run --rm smoke`.
set -uo pipefail

root="${WIKI_URL:-http://wiki}"
protected=/wiki/conf/local.protected.php

failed=0
response=$(mktemp)
headers=$(mktemp)
trap 'rm -f "$response" "$headers" "$protected"' EXIT

write_protected() {
    cat > "$protected"
}

matches() {
    if [ "${1:0:1}" = '!' ]; then
        ! cat "$headers" "$response" | grep -qiE "${1:1}"
    else
        cat "$headers" "$response" | grep -qiE "$1"
    fi
}

# expect <status> <label> <query> [<pattern>] [curl args...]
expect() {
    local status=$1 label=$2 query=$3 pattern=${4:-} url got
    shift 4 2>/dev/null || shift $#
    url="$root/doku.php?$query"
    got=$(curl -gsS -o "$response" -D "$headers" -w '%{http_code}' "$@" "$url")
    if [ "$got" != "$status" ]; then
        echo "FAIL $label ($query): status $got, expected $status"
        failed=1
    elif [ -n "$pattern" ] && ! matches "$pattern"; then
        echo "FAIL $label ($query): no match for /$pattern/"
        failed=1
    else
        echo "ok   $status $label ($query)${pattern:+  /$pattern/}"
    fi
}

echo "== anonymous & admin (no redirect)"
expect 200 'anon'  'id=start' 'autonshome dev'
expect 200 'admin' 'id=start' 'autonshome dev' -u admin:admin

echo "== group exclusions (@ALL = shared, clients:internal)"
write_protected <<'EOF'
<?php
$conf['plugin']['autonshome']['excluded_namespaces'] = '@ALL = shared, clients:internal';
EOF

expect 302 'alphauser start'        'id=start'            '^Location: .*id=alpha:start'        -u alphauser:alphauser
expect 302 'alphauser zh:start'     'id=zh:start'         '^Location: .*id=zh:alpha:start'     -u alphauser:alphauser
expect 200 'alphauser shared:start' 'id=shared:start'     'Shared Home'                        -u alphauser:alphauser
expect 200 'alphauser do=profile'   'id=start&do=profile' 'id="dw__register"'                  -u alphauser:alphauser
expect 302 'nesteduser start'      'id=start'            '^Location: .*id=clients:acme:start' -u nesteduser:nesteduser
expect 302 'nesteduser zh:start'   'id=zh:start'         '^Location: .*id=clients:acme:start' -u nesteduser:nesteduser
expect 200 'multiuser start'       'id=start'            'autonshome dev'                   -u multiuser:multiuser
expect 200 'multiuser zh:start'    'id=zh:start'         'autonshome dev'                   -u multiuser:multiuser
expect 200 'sharedonly start'      'id=start'            'autonshome dev'                   -u sharedonly:sharedonly
rm -f "$protected"

echo "== per-user exclusion override (multiuser excludes team_b)"
write_protected <<'EOF'
<?php
$conf['plugin']['autonshome']['excluded_namespaces'] = "@ALL = shared, clients:internal\nmultiuser = team_b";
EOF

expect 302 'multiuser start override' 'id=start' '^Location: .*id=alpha:start' -u multiuser:multiuser

[ "$failed" = 0 ] && echo "all checks passed"
exit "$failed"
