#!/bin/bash
# Ask Apache's certbot endpoint for a certificate, then move the site's URLs to https.
# The secret of that endpoint comes in the environment (APACHE_RELOAD_SECRET), never as an
# argument: the process list shows those.

while getopts e:d:s:p: option; do
	case "${option}" in
	e) email=${OPTARG} ;;
	d) domain=${OPTARG} ;;
	s) APACHE_RELOAD_SECRET=${OPTARG} ;; # legacy
	p) project_path=${OPTARG} ;;
	*) ;;
	esac
done

echo "generating SSL"
echo "email: $email"
echo "domain: $domain"
echo "project_path: $project_path"

if [[ ! "$domain" =~ ^[A-Za-z0-9.-]+$ || "$email" =~ [[:space:]\&#%] ]]; then
	echo "Wrong domain or email." >&2
	exit 64
fi

printf 'X-Reload-Secret: %s\n' "$APACHE_RELOAD_SECRET" |
	curl -s -H @- "http://apache/internal-certbot?domain=$domain&email=$email"

echo "after curl"

wp_config="$project_path/wp-config.php"
new_url="https://$domain"

# A Laravel app has no wp-config.php: nothing to change there.
if [[ -f "$wp_config" ]]; then
	echo "wp search-replace http://$domain $new_url"
	(cd "$project_path" && wp search-replace "http://$domain" "$new_url")

	sed -i "s|define('WP_HOME'.*);|define('WP_HOME', '$new_url');|" "$wp_config"
	sed -i "s|define('WP_SITEURL'.*);|define('WP_SITEURL', '$new_url');|" "$wp_config"
fi

(cd /var/www/html/Pete && php artisan opcache:refresh) || true
