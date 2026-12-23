#!/bin/bash
# Create a WordPress site in WEB_ROOT/PROJECT_NAME from Pete's template.
#
# The database password comes in the environment (PETE_SITE_DB_PASSWORD), never as an
# argument: the process list shows those. -z is only read for jobs started before an update.
# Exits 1 when the site's files are not complete.

while getopts v:n:u:p:r:q:m:s:a:x:y:z:j:t:w:h:k: option
do
case "${option}"
	in
	n) project_name=${OPTARG};;
	u) project_url=${OPTARG};;
	r) route=${OPTARG};;
	q) base_path=${OPTARG};;
	m) logs_route=${OPTARG};;
	s) os_distribution=${OPTARG};;
	a) apache_conf=${OPTARG};;
	x) database_name=${OPTARG};;
	y) database_user=${OPTARG};;
	z) password_user=${OPTARG};; # legacy
	t) server=${OPTARG};;
	h) host=${OPTARG};;
	v) cookie_domain=${OPTARG};;
	k) debug=${OPTARG};;
esac
done

password_user="${PETE_SITE_DB_PASSWORD:-$password_user}"
unset PETE_SITE_DB_PASSWORD

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pete_require_site "$route" "$project_name"

if [ -z "$password_user" ] || [ -z "$database_name" ] || [ -z "$database_user" ]; then
	echo "Missing database name, user or password." >&2
	exit 64
fi

wpkey1=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey2=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey3=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey4=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey5=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey6=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey7=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`
wpkey8=`tr -dc A-Za-z0-9 </dev/urandom | head -c 62 ; echo ''`

# DEBUG
if test "$debug" = 'active'; then
	echo "project_name: $project_name"
	echo "project_url: $project_url"
	echo "route: $route"
	echo "apache_conf: $apache_conf"
	echo "database: $database_name"
	echo "user: $database_user"
	echo "server: $server"
	echo "base_path: $base_path"
	echo "logs_route: $logs_route"
	echo "os_distribution: $os_distribution"
fi

crud_route="$base_path/operations/crud/$project_name"

rm -rf "$crud_route"
rm -f "$route/wordpress_template.tar.gz"

mkdir -p "$crud_route"
cp "$base_path/templates/wordpress_template.tar.gz" "$crud_route/wordpress_template.tar.gz"
cd "$crud_route" && gunzip -c "$crud_route/wordpress_template.tar.gz" | tar xopf -
mv "$crud_route/massive_file/filem" "$route/$project_name"

echo "
define('WP_HOME','http://$project_url');
define('WP_SITEURL','http://$project_url');
define('DB_NAME', '$database_name');
define('DB_USER', '$database_user');
define('DB_PASSWORD', '$password_user');
define('DB_HOST', '$host');

define('AUTH_KEY',         '$wpkey1');
define('SECURE_AUTH_KEY',  '$wpkey2');
define('LOGGED_IN_KEY',    '$wpkey3');
define('NONCE_KEY',        '$wpkey4');
define('AUTH_SALT',        '$wpkey5');
define('SECURE_AUTH_SALT', '$wpkey6');
define('LOGGED_IN_SALT',   '$wpkey7');
define('NONCE_SALT',       '$wpkey8');

define('COOKIE_DOMAIN', '.$project_url' );

" > "$crud_route/otemp.txt"

sed "21r $crud_route/otemp.txt" < "$base_path/templates/wp-template.php" > "$route/$project_name/wp-config.php"

if test "$server" = 'apache'; then

	mkdir -p "$logs_route/$project_name"
	touch "$logs_route/$project_name/error.log"
	touch "$logs_route/$project_name/access.log"

	# Security .htaccess best practices
	rm -f "$route/$project_name/.htaccess"
	rm -rf "$route/$project_name/filem"
	cp "$base_path/templates/htaccess_main.txt" "$route/$project_name/.htaccess"

	rm -f "$route/$project_name/wp-content/.htaccess"
	rm -f "$route/$project_name/wp-includes/.htaccess"
fi

# uploads hardening (always apply)
mkdir -p "$route/$project_name/wp-content/uploads"
rm -f "$route/$project_name/wp-content/uploads/.htaccess"

if [ -f "$base_path/templates/htaccess_uploads.txt" ]; then
	cp "$base_path/templates/htaccess_uploads.txt" "$route/$project_name/wp-content/uploads/.htaccess"
	if test "$debug" = 'active'; then
		echo "uploads .htaccess applied: $route/$project_name/wp-content/uploads/.htaccess"
	fi
else
	echo "uploads template missing: $base_path/templates/htaccess_uploads.txt"
fi

# Security files permissions
find "$route/$project_name" -type d -exec chmod 755 {} +
find "$route/$project_name" -type f -exec chmod 644 {} +
# chmod 600 "$route/$project_name/wp-config.php"

rm -rf "$crud_route"

if [ ! -f "$route/$project_name/wp-load.php" ] || ! grep -qF "$database_name" "$route/$project_name/wp-config.php"; then
	echo "The WordPress files are not complete in $route/$project_name (is the disk full?)." >&2
	exit 1
fi

(cd /var/www/html/Pete && php artisan opcache:refresh) || true
