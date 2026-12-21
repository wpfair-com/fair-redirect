#!/usr/bin/env bash
# Checks the server export (#45) against a real Apache and Nginx: creates the redirects of cases.php on
# the local site, exports them, serves the rules from httpd:2.4 and nginx in Docker and compares every
# test URL of compare.py with what wpfair Redirect itself answers. Removes the redirects and containers
# afterwards. Needs the local site (`docker compose up -d`) and Python 3.
#
#   tests/server/check.sh          rules for a site at the root
#   tests/server/check.sh /sub     rules as for a site in the folder /sub (expected answers from PHP)
set -euo pipefail
cd "$(dirname "$0")/../.."
base="${1:-}"
work="$(mktemp -d)"
wp() { docker compose run --rm -T cli wp "$@" 2>/dev/null; }
cleanup() {
	docker rm -f wpfair-redirect-check-apache wpfair-redirect-check-nginx >/dev/null 2>&1 || true
	wp eval-file wp-content/plugins/wpfair-redirect/tests/server/cases.php remove >/dev/null || true
	rm -rf "$work"
}
trap cleanup EXIT

ids="$(wp eval-file wp-content/plugins/wpfair-redirect/tests/server/cases.php add | tail -1)"
export_rules() {
	if [ -z "$base" ]; then
		wp wpfair-redirect export --format="$1" --ids="$ids"
	else
		# The same export as on a site whose home URL ends in $base.
		wp eval "add_filter( 'home_url', fn( \$url, \$path ) => untrailingslashit( 'http://localhost:8480$base' ) . ( \$path ? '/' . ltrim( \$path, '/' ) : '' ), 10, 2 ); echo Wpfair\Redirect\Import\Exporter::export( '$1', array_map( 'intval', explode( ',', '$ids' ) ) )['content'];"
	fi
}
mkdir -p "$work/apache$base" "$work/nginx"
export_rules htaccess > "$work/apache$base/.htaccess"
export_rules nginx > "$work/nginx/rules.conf"
cat > "$work/nginx/default.conf" <<'CONF'
server {
	listen 80;
	include /etc/nginx/fair/rules.conf;
	location / { return 404; }
}
CONF

docker run -d --name wpfair-redirect-check-apache -p 8491:80 -v "$work/apache:/usr/local/apache2/htdocs:ro" httpd:2.4 \
	sh -c "sed -i -e 's/^#LoadModule rewrite_module/LoadModule rewrite_module/' -e 's/AllowOverride None/AllowOverride All/' conf/httpd.conf && httpd-foreground" >/dev/null
docker run -d --name wpfair-redirect-check-nginx -p 8492:80 -v "$work/nginx/default.conf:/etc/nginx/conf.d/default.conf:ro" -v "$work/nginx/rules.conf:/etc/nginx/fair/rules.conf:ro" nginx:1.27-alpine >/dev/null
sleep 3
docker exec wpfair-redirect-check-nginx nginx -t 2>&1 | tail -1

expected=""
if [ -n "$base" ]; then
	expected="$work/expected.json"
	wp eval "add_filter( 'home_url', fn( \$url, \$path ) => untrailingslashit( 'http://localhost:8480$base' ) . ( \$path ? '/' . ltrim( \$path, '/' ) : '' ), 10, 2 ); \$out = array(); foreach ( json_decode( file_get_contents( 'wp-content/plugins/wpfair-redirect/tests/server/urls.json' ), true ) as \$e ) { \$u = is_array( \$e ) ? \$e[0] : \$e; \$m = Wpfair\Redirect\Matcher::find( \$u, Wpfair\Redirect\Health::visitor( array( 'not_found' => true ) ) ); \$out[ \$u ] = \$m && in_array( \$m['redirect']['id'], array_map( 'intval', explode( ',', '$ids' ) ), true ) ? array( \$m['code'], \$m['url'] ? wp_sanitize_redirect( \$m['url'] ) : '' ) : null; } echo wp_json_encode( \$out );" > "$expected"
fi
python3 tests/server/compare.py "$base" "$expected" "$work"
